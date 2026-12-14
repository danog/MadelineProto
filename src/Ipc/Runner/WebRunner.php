<?php declare(strict_types=1);

/**
 * This file is part of MadelineProto.
 * MadelineProto is free software: you can redistribute it and/or modify it under the terms of the GNU Affero General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version.
 * MadelineProto is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU Affero General Public License for more details.
 * You should have received a copy of the GNU General Public License along with MadelineProto.
 * If not, see <http://www.gnu.org/licenses/>.
 *
 * @author    Daniil Gentili <daniil@daniil.it>
 * @copyright 2016-2025 Daniil Gentili <daniil@daniil.it>
 * @license   https://opensource.org/licenses/AGPL-3.0 AGPLv3
 * @link https://docs.madelineproto.xyz MadelineProto documentation
 */

namespace danog\MadelineProto\Ipc\Runner;

use Amp\ByteStream\ResourceStream;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\CompositeException;
use Amp\Future;
use Amp\Parallel\Context\ContextException;
use Amp\Socket\ClientTlsContext;
use Amp\Socket\ConnectContext;
use Amp\Socket\Socket;
use Amp\TimeoutCancellation;
use AssertionError;
use danog\MadelineProto\Exception;
use danog\MadelineProto\Logger;
use danog\MadelineProto\Magic;
use danog\MadelineProto\Tools;
use Revolt\EventLoop;
use Throwable;

use const DIRECTORY_SEPARATOR;
use const PHP_URL_PATH;

use function Amp\async;
use function Amp\Future\awaitAny;
use function Amp\Socket\connect;
use function Amp\Socket\connectTls;

/**
 * @internal
 */
final class WebRunner extends RunnerAbstract
{
    /** @var string|null Cached path to the runner script. */
    private static ?string $runPath = null;

    /**
     * Header for the web-runner startup token file, preventing direct HTTP execution or disclosure.
     */
    public const TOKEN_HEADER = '<?php __HALT_COMPILER();';
    /**
     * Filename of the one-time startup token inside the session directory.
     */
    public const TOKEN_FILE = 'ipcStart.php';
    /**
     * Maximum age of a web-runner startup token, in seconds.
     */
    public const TOKEN_TTL = 60;

    /**
     * Start.
     *
     * @param string $session Session path
     */
    #[\Override]
    public static function start(string $session, int $startupId): bool
    {
        if (!isset($_SERVER['SERVER_NAME']) || $_SERVER['SERVER_NAME'] === '') {
            return false;
        }
        Tools::validateServerName($_SERVER['SERVER_NAME']);

        $params = [
            'argv' => ['madeline-ipc', $session, $startupId],
            'token' => self::createStartupToken($session, $startupId),
            'MadelineSelfRestart' => 1,
        ];
        if (\function_exists('memprof_enabled') && memprof_enabled()) {
            $params['MEMPROF_PROFILE'] = '1';
        }

        self::selfStart(self::getRunPath().'?'.http_build_query($params));

        return true;
    }

    /**
     * Get the URI path of the entry script ({@see entry.php}), to start workers with {@see selfStart()}.
     */
    public static function getRunPath(): string
    {
        if (!self::$runPath) {
            $absoluteRootDir = self::getAbsoluteRootDir();
            $runPath = self::getScriptPath($absoluteRootDir);

            if (substr($runPath, 0, \strlen($absoluteRootDir)) === $absoluteRootDir) { // Process runner is within readable document root
                self::$runPath = substr($runPath, \strlen($absoluteRootDir)-1);
            } else {
                throw new AssertionError("$runPath is not within absolute document root $absoluteRootDir!");
            }

            self::$runPath = str_replace(DIRECTORY_SEPARATOR, '/', self::$runPath);
            self::$runPath = str_replace('//', '/', self::$runPath);
        }

        return self::$runPath;
    }

    /**
     * Startup tokens by session and startup ID: the runners of a startup share one, so a runner doesn't replace the
     * token of the worker of the other.
     *
     * @var array<string, string>
     */
    private static array $startupTokens = [];
    /**
     * Get the one-time token that lets entry.php start a worker that didn't get its arguments from the command line
     * of the CLI binary: one started over HTTP, a CGI binary started by the process runner, a self-restart.
     *
     * It's stored in the session directory with the working directory of the worker, which a request can't choose.
     *
     * @internal
     */
    public static function createStartupToken(string $session, int $startupId): string
    {
        $key = "$session\0$startupId";
        if (isset(self::$startupTokens[$key])) {
            return self::$startupTokens[$key];
        }
        $token = bin2hex(random_bytes(32));
        $payload = self::TOKEN_HEADER.json_encode([
            'token' => $token,
            // Not necessarily UTF-8
            'cwd' => base64_encode(Magic::getcwd()),
            'startupId' => $startupId,
            'time' => time(),
        ], JSON_THROW_ON_ERROR);
        // Renamed into place: entry.php never reads a partially written file
        $temp = $session.DIRECTORY_SEPARATOR.'ipcStart.'.bin2hex(random_bytes(8)).'.php';
        file_put_contents($temp, $payload);
        rename($temp, $session.DIRECTORY_SEPARATOR.self::TOKEN_FILE);
        return self::$startupTokens[$key] = $token;
    }

    private static ?string $absoluteRootDir = null;
    public static function getAbsoluteRootDir(): string
    {
        if (self::$absoluteRootDir) {
            return self::$absoluteRootDir;
        }

        // Only the path of the request: the host is a placeholder
        $uri = parse_url('tcp://localhost'.($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (substr($uri, -1) === '/') { // http://example.com/path/ (assumed index.php)
            $uri .= 'index'; // Add fake file name
        }
        $uri = str_replace('//', '/', $uri);

        // The script the webserver runs: not the last frame of the backtrace, which has no file in a fiber resumed
        // by a shutdown function (where Revolt runs the event loop of a script that never awaited)
        $rootDir = $_SERVER['SCRIPT_FILENAME'] ?? '';
        if ($rootDir === '') {
            $rootDir = get_included_files()[0] ?? '';
        }
        if (!$rootDir) {
            throw new ContextException('Could not get entry file!');
        }
        // Resolved, like the paths it's compared with (the entry script of MadelineProto, the files FileServer
        // serves): SCRIPT_FILENAME keeps the symlinks of the document root (a symlinked release directory).
        try {
            $rootDir = realpath($rootDir) ?: $rootDir;
        } catch (Throwable) {
        }
        $rootDir = \dirname($rootDir).DIRECTORY_SEPARATOR;
        $uriDir = str_replace('/', DIRECTORY_SEPARATOR, \dirname($uri));
        if ($uriDir !== '/' && $uriDir !== '\\') {
            $uriDir .= DIRECTORY_SEPARATOR;
        }

        if (substr($rootDir, -\strlen($uriDir)) !== $uriDir) {
            throw new ContextException("Mismatch between absolute root dir ($rootDir) and URI dir ($uriDir)");
        }

        // Absolute root of (presumably) readable document root
        return self::$absoluteRootDir = substr($rootDir, 0, \strlen($rootDir)-\strlen($uriDir)).DIRECTORY_SEPARATOR;
    }

    /**
     * The endpoints where the webserver may be listening: the scheme and port of the current request first.
     *
     * All of them are tried on purpose, plain HTTP on the HTTPS port and TLS on the plain one included: on some hosts
     * only one of them reaches the webserver.
     *
     * @return list<array{'tcp'|'tls', int}>
     */
    public static function getSelfStartEndpoints(): array
    {
        $endpoints = [];
        foreach (($_SERVER['HTTPS'] ?? 'off') === 'on' ? ['tls', 'tcp'] : ['tcp', 'tls'] as $proto) {
            foreach (array_unique([(int) $_SERVER['SERVER_PORT'], ($proto === 'tls' ? 443 : 80)]) as $port) {
                $endpoints []= [$proto, $port];
            }
        }
        return $endpoints;
    }

    /**
     * Send a request for $uri to every endpoint of the webserver (see {@see getSelfStartEndpoints()}), to run a
     * script in a request of its own.
     *
     * Returns once the request was sent to one endpoint, while it's sent to the others in the background.
     *
     * @param bool $blocking Whether to send the requests without the event loop, one after the other: for shutdown
     *                       functions, where it can't run after a fatal error (the time limit) or an exit() in a fiber.
     *
     * @throws Exception If no endpoint could be sent the request.
     */
    public static function selfStart(string $uri, bool $blocking = false): void
    {
        // Reported as such, not as a failure to connect
        Tools::validateServerName($_SERVER['SERVER_NAME'] ?? '');
        self::validateUri($uri);
        if ($blocking) {
            $sent = false;
            foreach (self::getSelfStartEndpoints() as [$proto, $port]) {
                $sent = self::sendSelfRequest($proto, $port, $uri, blocking: true) || $sent;
            }
        } else {
            // The first endpoint the request is sent to: the others keep going in the background
            $requests = array_map(
                static fn (array $endpoint): Future => async(static function () use ($endpoint, $uri): void {
                    if (!self::sendSelfRequest($endpoint[0], $endpoint[1], $uri)) {
                        throw new Exception("Could not send the request to {$endpoint[0]}://{$endpoint[1]}");
                    }
                })->ignore(),
                self::getSelfStartEndpoints(),
            );
            try {
                awaitAny($requests);
                $sent = true;
            } catch (CompositeException) {
                $sent = false;
            }
        }
        if (!$sent) {
            throw new Exception('Could not connect to ourselves, please check the server configuration!');
        }
    }

    /**
     * Refuse a URI that would inject headers in the request.
     */
    private static function validateUri(string $uri): void
    {
        if (preg_match('/[\r\n\0]/', $uri)) {
            throw new AssertionError('Invalid self-start URI!');
        }
    }

    /** @var list<resource> Connections of the requests sent without the event loop, kept until exit. */
    private static array $blockingRequests = [];

    /**
     * Send a request for $uri to an endpoint of the webserver.
     *
     * Without $blocking, the event loop keeps running meanwhile: the webserver may only answer (a TLS handshake with
     * its plain HTTP port, for example) once one of its workers is free, and all of them may be busy with requests
     * waiting for this process.
     *
     * The connection is closed once the response ends (the script exited, or ended the request), not before: closing
     * it could abort the request.
     *
     * @param 'tcp'|'tls'    $proto
     * @param float         $timeout      Seconds to connect and send the request.
     * @param ?Cancellation $cancellation Cancels connecting (not without the event loop).
     *
     * @return bool Whether the request was sent.
     *
     * @throws CancelledException If $cancellation is cancelled while connecting.
     */
    public static function sendSelfRequest(string $proto, int $port, string $uri, bool $blocking = false, float $timeout = 5, ?Cancellation $cancellation = null): bool
    {
        $serverName = Tools::validateServerName($_SERVER['SERVER_NAME'] ?? '');
        self::validateUri($uri);
        if (preg_match('/^(\[[^\]]+\]|[^:]+):(\d+)$/', $serverName, $matches) === 1) {
            // SERVER_NAME already has a port: the one to connect to
            $host = $matches[1];
            $port = (int) $matches[2];
            $hostHeader = $serverName;
        } else {
            $host = $serverName;
            // With the port, unless it's the default one: Caddy (and Apache, by default) take SERVER_PORT from the
            // Host header, and the worker connects to itself there to restart.
            $hostHeader = $port === ($proto === 'tls' ? 443 : 80) ? $serverName : "$serverName:$port";
        }
        $address = "$proto://$host:$port";
        // Without Connection: close, the server keeps the connection open after the response, until its idle timeout
        $payload = "GET $uri HTTP/1.1\r\nHost: $hostHeader\r\nConnection: close\r\n\r\n";
        if ($blocking) {
            try {
                $socket = stream_socket_client(
                    $address,
                    $errno,
                    $errstr,
                    $timeout,
                    STREAM_CLIENT_CONNECT,
                    stream_context_create(['ssl' => ['peer_name' => $host]]),
                );
                if ($socket === false) {
                    throw new Exception("($errno) $errstr");
                }
                stream_set_timeout($socket, (int) ceil($timeout));
                $written = fwrite($socket, $payload);
                if ($written !== \strlen($payload)) {
                    throw new Exception('Wrote '.var_export($written, true).' of '.\strlen($payload).' bytes');
                }
            } catch (Throwable $e) {
                Logger::log("Could not send the request to $address: {$e->getMessage()}");
                if (isset($socket) && \is_resource($socket)) {
                    fclose($socket);
                }
                return false;
            }
            // Closed on exit: this is only used in shutdown functions
            self::$blockingRequests []= $socket;
            Logger::log("Sent the request to $address: $payload");
            return true;
        }
        $context = (new ConnectContext)->withConnectTimeout($timeout);
        $timeoutCancellation = new TimeoutCancellation($timeout);
        $connectCancellation = $cancellation ? new CompositeCancellation($cancellation, $timeoutCancellation) : $timeoutCancellation;
        try {
            $socket = $proto === 'tls'
                ? connectTls("tcp://$host:$port", $context->withTlsContext(new ClientTlsContext($host)), $connectCancellation)
                : connect("tcp://$host:$port", $context, $connectCancellation);
        } catch (CancelledException $e) {
            $cancellation?->throwIfRequested();
            Logger::log("Could not connect to $address: {$e->getMessage()}");
            return false;
        } catch (Throwable $e) {
            Logger::log("Could not connect to $address: {$e->getMessage()}");
            return false;
        }
        try {
            $socket->write($payload);
        } catch (Throwable $e) {
            Logger::log("Could not send the request to $address: {$e->getMessage()}");
            $socket->close();
            return false;
        }
        Logger::log("Sent the request to $address: $payload");
        EventLoop::queue(self::drain(...), $socket);
        return true;
    }

    /**
     * Read the response to a self-request until it ends without keeping the loop alive, then close it.
     */
    private static function drain(Socket $socket): void
    {
        if ($socket instanceof ResourceStream) {
            $socket->unreference();
        }
        try {
            while ($socket->read() !== null);
        } catch (Throwable $e) {
            Logger::log("An error occurred while reading the response to a self-request: {$e->getMessage()}");
        } finally {
            $socket->close();
        }
    }
}
