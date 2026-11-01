<?php

declare(strict_types=1);

/**
 * DataCenter module.
 *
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

namespace danog\MadelineProto;

use Amp\Dns\DnsResolver;
use Amp\Http\Client\HttpClient;
use Amp\Socket\ConnectContext;
use Amp\Socket\InternetAddress;
use Amp\Socket\InternetAddressVersion;
use Amp\Sync\LocalKeyedMutex;
use AssertionError;
use danog\MadelineProto\MTProto\LoginState;
use danog\MadelineProto\Reactive\SimpleSubscriber;
use danog\MadelineProto\Stream\Common\BufferedRawStream;
use danog\MadelineProto\Stream\Common\UdpBufferedStream;
use danog\MadelineProto\Stream\ConnectionContext;
use danog\MadelineProto\Stream\ContextIterator;
use danog\MadelineProto\Stream\MTProtoTransport\AbridgedStream;
use danog\MadelineProto\Stream\MTProtoTransport\FakeTlsStream;
use danog\MadelineProto\Stream\MTProtoTransport\FullStream;
use danog\MadelineProto\Stream\MTProtoTransport\HttpsStream;
use danog\MadelineProto\Stream\MTProtoTransport\HttpStream;
use danog\MadelineProto\Stream\MTProtoTransport\IntermediatePaddedStream;
use danog\MadelineProto\Stream\MTProtoTransport\IntermediateStream;
use danog\MadelineProto\Stream\MTProtoTransport\ObfuscatedStream;
use danog\MadelineProto\Stream\Transport\DefaultStream;
use danog\MadelineProto\Stream\Transport\WssStream;
use danog\MadelineProto\Stream\Transport\WsStream;
use Revolt\EventLoop;

/**
 * @psalm-type TDcOption=array{
 *      _: 'dcOption',
 *      cdn: bool,
 *      this_port_only: bool,
 *      tcpo_only: bool,
 *      ip_address: string,
 *      port: int,
 *      secret?: string
 * }
 * @psalm-type TDcList=array{
 *      test: array{
 *          ipv4: non-empty-array<int, TDcOption>,
 *          ipv6: non-empty-array<int, TDcOption>,
 *      },
 *      main: array{
 *          ipv4: non-empty-array<int, TDcOption>,
 *          ipv6: non-empty-array<int, TDcOption>,
 *      },
 * }
 * @internal Manages datacenters.
 *
 * @implements SimpleSubscriber<LoginState>
 */
final class DataCenter implements SimpleSubscriber
{
    /**
     * @deprecated
     * @var array<int, DataCenterConnection>
     */
    private array $sockets = [];

    /**
     * All socket connections to DCs.
     *
     * @var array<int, DataCenterConnection>
     */
    private array $list = [];
    /**
     * Current DC ID.
     */
    public int $currentDatacenter = 1;
    /**
     * Number of sessions to the main DC of the logged in account allowed by the server (tmp_sessions).
     */
    private int $mainSessionCount = 1;
    private DoHWrapper $dohWrapper;

    private LocalKeyedMutex $connectMutex;
    /**
     * Constructor function.
     */
    public function __construct(private readonly MTProto $API)
    {
        $this->__wakeup();
        $this->applySettings();
    }

    /**
     * @psalm-pure
     */
    public function __sleep()
    {
        return ['API', 'list', 'currentDatacenter', 'mainSessionCount'];
    }

    /**
     * Runs during unserialize(), before MTProto itself is woken up: must not connect or log.
     */
    public function __wakeup(): void
    {
        $this->connectMutex = new LocalKeyedMutex;
        $this->dohWrapper = new DoHWrapper($this->API);
    }

    #[\Override]
    public function onSimpleStateChange($state): void
    {
        $this->applySessionCounts();
    }

    /**
     * Set the number of sessions to the main DC allowed by the server, from the tmp_sessions field of the config
     * or of the authorization (absent: one).
     *
     * @internal
     */
    public function setMainSessionCount(?int $count): void
    {
        $count = max(1, min($count ?? 1, DataCenterConnection::MAX_SESSIONS));
        if ($count === $this->mainSessionCount) {
            return;
        }
        $this->API->logger("The server allows $count sessions to the main DC", Logger::NOTICE);
        $this->mainSessionCount = $count;
        // Not from this fiber: called while deserializing a response, in the read loop of a connection that may be
        // one of the sessions to close, whose loops wait for it to return.
        EventLoop::queue($this->applySessionCounts(...));
    }

    /**
     * Number of sessions to open to a DC: more than one only to the main DC of the logged in account.
     */
    private function getSessionCount(int $dc): int
    {
        $state = $this->API->loginState->getState();
        return $state->state === API::LOGGED_IN && $state->authorizedDc === $dc
            ? $this->mainSessionCount
            : 1;
    }

    /**
     * Open or close the parallel sessions of the DCs (see DataCenterConnection::setSessionCount()).
     */
    private function applySessionCounts(): void
    {
        foreach ($this->list as $dc => $socket) {
            if (\is_int($dc) && !$socket->auth->isMedia && !$socket->auth->isCdn) {
                $socket->setSessionCount($this->getSessionCount($dc));
            }
        }
    }

    /**
     * Apply changed connection settings to the existing connections.
     *
     * @internal
     */
    public function applySettings(): void
    {
        if (!$this->getSettings()->hasChanged()) {
            return;
        }
        $this->dohWrapper = new DoHWrapper($this->API);
        foreach ($this->list as $dc => $socket) {
            if (\is_string($dc)) {
                continue;
            }
            if (!$this->has($dc)) {
                // Switching to a different initial DC list: the DC isn't in it yet (until help.getConfig runs).
                foreach ($socket->getSessions() as $session) {
                    $session->disconnect();
                }
                continue;
            }
            $ctxs = $this->generateContexts($dc);
            foreach ($socket->getSessions() as $session) {
                $session->setCtx($ctxs);
                $session->reconnect();
            }
        }
        $this->getSettings()->applyChanges();
    }
    /**
     * @return array<int, DataCenterConnection>
     */
    public function getLegacy(): array
    {
        return $this->sockets;
    }

    /**
     * @psalm-pure
     */
    public static function isTest(int $dc): bool
    {
        return abs($dc) > 10000;
    }
    /**
     * @psalm-pure
     */
    public static function isMedia(int $dc): bool
    {
        return $dc < 0;
    }
    /**
     * @psalm-mutation-free
     */
    private function getSettings(): \danog\MadelineProto\Settings\Connection
    {
        return $this->API->getSettings()->getConnection();
    }
    /**
     * @psalm-mutation-free
     */
    public function getHTTPClient(): HttpClient
    {
        return $this->dohWrapper->HTTPClient;
    }

    /**
     * @psalm-mutation-free
     */
    public function getDNSClient(): DnsResolver
    {
        return $this->dohWrapper->DoHClient;
    }

    /**
     * Normalizes "bindto" options to add a ":0" in case no port is present, otherwise PHP will silently ignore those.
     *
     * @throws \Error If an invalid option has been passed.
     *
     * @internal
     *
     * @psalm-pure
     */
    private static function normalizeBindToOption(?string $bindTo = null): ?string
    {
        if ($bindTo === null) {
            return null;
        }

        if (preg_match("/\\[(?P<ip>[0-9a-f:]+)](:(?P<port>\\d+))?$/", $bindTo, $match)) {
            $ip = $match['ip'];
            $port = (int) ($match['port'] ?? 0);

            if (inet_pton($ip) === false) {
                throw new \Error("Invalid IPv6 address: $ip");
            }

            if ($port < 0 || $port > 65535) {
                throw new \Error("Invalid port: $port");
            }

            return "[$ip]:$port";
        }

        if (preg_match("/(?P<ip>\\d+\\.\\d+\\.\\d+\\.\\d+)(:(?P<port>\\d+))?$/", $bindTo, $match)) {
            $ip = $match['ip'];
            $port = (int) ($match['port'] ?? 0);

            if (inet_pton($ip) === false) {
                throw new \Error("Invalid IPv4 address: $ip");
            }

            if ($port < 0 || $port > 65535) {
                throw new \Error("Invalid port: $port");
            }

            return "$ip:$port";
        }

        throw new \Error("Invalid bindTo value: $bindTo");
    }

    /**
     * @param integer $dc_number DC ID to generate contexts for
     */
    private function generateContexts(int $dc_number): ContextIterator
    {
        $settings = $this->getSettings();
        $ipv6 = $settings->getIpv6() ? 'ipv6' : 'ipv4';
        $other = $settings->getIpv6() ? 'ipv4' : 'ipv6';
        $dcInfo = $this->getDcOption($dc_number, $ipv6) ?? $this->getDcOption($dc_number, $other);
        if ($dcInfo === null) {
            throw new AssertionError("No info for DC $dc_number!");
        }

        $ctxs = [];
        $combos = [];
        $default = match ($settings->getProtocol()) {
            AbridgedStream::class =>
                [[DefaultStream::class, []], [BufferedRawStream::class, []], [AbridgedStream::class, []]],
            IntermediateStream::class =>
                [[DefaultStream::class, []], [BufferedRawStream::class, []], [IntermediateStream::class, []]],
            IntermediatePaddedStream::class =>
                [[DefaultStream::class, []], [BufferedRawStream::class, []], [IntermediatePaddedStream::class, []]],
            FullStream::class =>
                [[DefaultStream::class, []], [BufferedRawStream::class, []], [FullStream::class, []]],
            HttpStream::class =>
                [[DefaultStream::class, []], [BufferedRawStream::class, []], [HttpStream::class, []]],
            HttpsStream::class =>
                [[DefaultStream::class, []], [BufferedRawStream::class, []], [HttpsStream::class, []]],
            UdpBufferedStream::class =>
                [[DefaultStream::class, []], [UdpBufferedStream::class, []]],
        };
        if ($settings->getObfuscated() && !\in_array($default[2][0], [HttpsStream::class, HttpStream::class], true)) {
            $default = [[DefaultStream::class, []], [BufferedRawStream::class, []], [ObfuscatedStream::class, []], end($default)];
        }
        if (!\in_array($default[2][0], [HttpsStream::class, HttpStream::class], true)) {
            switch ($settings->getTransport()) {
                case DefaultStream::class:
                    if ($settings->getObfuscated()) {
                        $default = [[DefaultStream::class, []], [BufferedRawStream::class, []], [ObfuscatedStream::class, []], end($default)];
                    }
                    break;
                case WssStream::class:
                    $default = [[DefaultStream::class, []], [WssStream::class, []], [BufferedRawStream::class, []], [ObfuscatedStream::class, []], end($default)];
                    break;
                case WsStream::class:
                    $default = [[DefaultStream::class, []], [WsStream::class, []], [BufferedRawStream::class, []], [ObfuscatedStream::class, []], end($default)];
                    break;
            }
        }
        $combos[] = $default;

        $only = $dcInfo['tcpo_only'];
        if ($only || isset($dcInfo['secret'])) {
            $extra = isset($dcInfo['secret']) ? ['secret' => $dcInfo['secret']] : [];
            $combo = [[DefaultStream::class, []], [BufferedRawStream::class, []], [ObfuscatedStream::class, $extra], [IntermediatePaddedStream::class, []]];
            if ($only) {
                array_unshift($combos, $combo);
            } else {
                $combos []= $combo;
            }
        }
        $proxyCombos = [];
        foreach ($settings->getProxies() as $proxy => $extras) {
            foreach ($extras as $extra) {
                if ($proxy === ObfuscatedStream::class && isset($extra['secret'])) {
                    $secret = ObfuscatedStream::decodeSecret($extra['secret']);
                    if ($secret['domain'] !== null) {
                        // Fake TLS only carries the padded intermediate transport, as in TDLib.
                        $proxyCombos []= [[DefaultStream::class, []], [BufferedRawStream::class, []], [FakeTlsStream::class, $extra], [$proxy, $extra], [IntermediatePaddedStream::class, []]];
                        continue;
                    }
                    if ($secret['padded']) {
                        $combos[] = [[DefaultStream::class, []], [BufferedRawStream::class, []], [$proxy, $extra], [IntermediatePaddedStream::class, []]];
                    }
                }
                foreach ($combos as $orig) {
                    $combo = [];
                    if ($proxy === ObfuscatedStream::class) {
                        $combo = $orig;
                        if ($combo[\count($combo) - 2][0] === ObfuscatedStream::class) {
                            $combo[\count($combo) - 2][1] = $extra;
                        } else {
                            $mtproto = end($combo);
                            $combo[\count($combo) - 1] = [$proxy, $extra];
                            $combo[] = $mtproto;
                        }
                    } else {
                        if ($orig[1][0] === BufferedRawStream::class) {
                            [$first, $second] = [\array_slice($orig, 0, 2), \array_slice($orig, 2)];
                            $first[] = [$proxy, $extra];
                            $combo = array_merge($first, $second);
                        } elseif (\in_array($orig[1][0], [WsStream::class, WssStream::class], true)) {
                            [$first, $second] = [\array_slice($orig, 0, 1), \array_slice($orig, 1)];
                            $first[] = [BufferedRawStream::class, []];
                            $first[] = [$proxy, $extra];
                            $combo = array_merge($first, $second);
                        }
                    }
                    $proxyCombos []= $combo;
                }
            }
        }
        if ($proxyCombos) {
            // Only through the proxies unless allowed: a direct connection would bypass them.
            $combos = $settings->getDirectFallback() ? array_merge($proxyCombos, $combos) : $proxyCombos;
        }
        if ($settings->getRetry() && (!$proxyCombos || $settings->getDirectFallback())) {
            $combos[] = [[DefaultStream::class, []], [BufferedRawStream::class, []], [HttpsStream::class, []]];
        }
        $combos = array_unique($combos, SORT_REGULAR);

        $bind = self::normalizeBindToOption($settings->getBindTo());
        $onlyIPv6 = null;
        if ($bind !== null) {
            $onlyIPv6 = InternetAddress::fromString($bind)->getVersion() === InternetAddressVersion::IPv6
                ? 'ipv6'
                : 'ipv4';
        }
        $context = (new ConnectContext())->withConnectTimeout($settings->getTimeout())->withBindTo($bind);
        foreach ($combos as $combo) {
            foreach ([true, false] as $useDoH) {
                $ipv6Combos = [
                    $settings->getIpv6() ? 'ipv6' : 'ipv4',
                    $settings->getIpv6() ? 'ipv4' : 'ipv6',
                ];
                foreach ($ipv6Combos as $ipv6) {
                    if ($onlyIPv6 !== null && $onlyIPv6 !== $ipv6) {
                        continue;
                    }
                    $dcInfo = $this->getDcOption($dc_number, $ipv6);
                    if (!isset($dcInfo['ip_address'])) {
                        continue;
                    }
                    // A dcOption, or one of the initial DC list of the settings.
                    $address = $dcInfo['ip_address'];
                    \assert(\is_string($address));
                    if ($ipv6 === 'ipv6') {
                        $address = "[$address]";
                    }
                    $port = $dcInfo['port'];
                    \assert(\is_int($port));
                    foreach (array_unique([$port, 443, 80, 88, 5222]) as $port) {
                        $stream = end($combo)[0];
                        if ($stream === HttpsStream::class) {
                            $subdomain = $settings->getSslSubdomains()[abs($dc_number)] ?? null;
                            if (!$subdomain) {
                                continue;
                            }
                            if (DataCenter::isMedia($dc_number)) {
                                $subdomain .= '-1';
                            }
                            $path = $settings->getTestMode() ? 'apiw_test1' : 'apiw1';
                            $uri = 'tcp://'.$subdomain.'.'.$settings->getSslDomain().':'.$port.'/'.$path;
                        } elseif ($stream === HttpStream::class) {
                            $uri = 'tcp://'.$address.':'.$port.'/api';
                        } else {
                            $uri = 'tcp://'.$address.':'.$port;
                        }
                        $ctx = (new ConnectionContext())
                            ->setDc($dc_number)
                            ->setSocketContext($context)
                            ->setUri($uri)
                            ->setIpv6($ipv6 === 'ipv6');
                        foreach ($combo as $stream) {
                            if ($stream[0] === DefaultStream::class && $stream[1] === []) {
                                $stream[1] = $useDoH ? new DoHConnector($this->dohWrapper, $ctx) : $this->dohWrapper->dnsConnector;
                            }
                            if (\in_array($stream[0], [WsStream::class, WssStream::class], true) && $stream[1] === []) {
                                $stream[1] = $this->dohWrapper->webSocketConnector;
                                if ($stream[0] === WssStream::class) {
                                    $subdomain = $settings->getSslSubdomains()[abs($dc_number)] ?? null;
                                    if (!$subdomain) {
                                        continue;
                                    }
                                    if (DataCenter::isMedia($dc_number)) {
                                        $subdomain .= '-1';
                                    }
                                    $path = $settings->getTestMode() ? 'apiws_test' : 'apiws';
                                    $uri = 'tcp://'.$subdomain.'.'.$settings->getSslDomain().':'.$port.'/'.$path;
                                } else {
                                    $path = $settings->getTestMode() ? 'apiws_test' : 'apiws';
                                    $uri = 'tcp://'.$address.':'.$port.'/'.$path;
                                }
                                $ctx->setUri($uri);
                            }
                            /** @var array{0: class-string, 1: mixed} $stream */
                            /** @psalm-suppress TooFewArguments Psalm bug */
                            $ctx->addStream(...$stream);
                        }
                        $ctxs[] = $ctx;
                    }
                }
            }
        }
        if (empty($ctxs)) {
            throw new AssertionError("No info for DC $dc_number!");
        }
        return new ContextIterator($ctxs);
    }
    /**
     * @param ?string $affinity Calls with the same affinity (the same peer) are sent through the same session
     */
    public function waitGetConnection(int $dc, ?string $affinity = null): Connection
    {
        return $this->getDataCenterConnection($dc)->waitGetConnection($affinity);
    }
    /**
     * Get DataCenterConnection instance.
     *
     * @param int $dc DC ID
     */
    public function getDataCenterConnection(int $dc, ?DataCenterConnection $legacy = null): DataCenterConnection
    {
        if (!isset($this->list[$dc]) || !$this->list[$dc]->hasCtx()) {
            $this->API->logger("Acquiring connect lock for $dc!", Logger::VERBOSE);
            $lock = $this->connectMutex->acquire((string) $dc);
            try {
                if (isset($this->list[$dc]) && $this->list[$dc]->hasCtx()) {
                    return $this->list[$dc];
                }
                $ctxs = $this->generateContexts($dc);

                $this->API->logger("Connecting to DC {$dc}", Logger::WARNING);
                $this->list[$dc] ??= new DataCenterConnection($this->API, $dc);
                if ($legacy) {
                    $this->list[$dc]->importFromLegacy($legacy);
                }
                if (!$this->list[$dc]->auth->isMedia && !$this->list[$dc]->auth->isCdn) {
                    $this->list[$dc]->setSessionCount($this->getSessionCount($dc));
                }
                foreach ($this->list[$dc]->getSessions() as $session) {
                    $session->setCtx($ctxs);
                    $session->connect();
                    $session->auth->connectionState->wakeup();
                }
            } finally {
                EventLoop::queue($lock->release(...));
            }
        }
        return $this->list[$dc];
    }
    /**
     * Whether this DC has a configured endpoint, even before its first connection.
     *
     * @psalm-mutation-free
     */
    public function has(int $dc): bool
    {
        $ipv6 = $this->getSettings()->getIpv6() ? 'ipv6' : 'ipv4';
        $other = $this->getSettings()->getIpv6() ? 'ipv4' : 'ipv6';
        return $this->getDcOption($dc, $ipv6) !== null || $this->getDcOption($dc, $other) !== null;
    }
    /**
     * Prefer media-only endpoints, with regular DC addresses as a fallback.
     * This also supports media sessions restored from an older configuration.
     *
     * @psalm-mutation-free
     */
    private function getDcOption(int $dc, string $family): ?array
    {
        $test = $this->getSettings()->getTestMode() ? 'test' : 'main';
        $options = $this->API->dcList[$test][$family] ?? [];
        if (isset($options[$dc])) {
            return $options[$dc];
        }
        // A media DC (negative ID) without media options of its own uses those of the main DC, unless they're of a CDN.
        $main = -$dc;
        if ($dc < 0 && isset($options[$main]) && \is_array($options[$main]) && !($options[$main]['cdn'] ?? false)) {
            return $options[$main];
        }
        return null;
    }
    /**
     * Get all DataCenterConnection instances, the parallel sessions included.
     *
     * @return list<DataCenterConnection>
     */
    public function getDataCenterConnections(): array
    {
        $result = [];
        foreach ($this->list as $socket) {
            foreach ($socket->getSessions() as $session) {
                $result[] = $session;
            }
        }
        return $result;
    }
}
