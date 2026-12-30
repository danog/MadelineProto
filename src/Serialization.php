<?php

declare(strict_types=1);

/**
 * Serialization module.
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

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Future;
use Amp\Ipc\Sync\ChannelledSocket;
use Amp\TimeoutException;
use AssertionError;
use danog\AsyncOrm\DbArray;
use danog\AsyncOrm\DbArrayBuilder;
use danog\AsyncOrm\Driver\DriverArray;
use danog\AsyncOrm\KeyType;
use danog\AsyncOrm\Serializer;
use danog\AsyncOrm\Serializer\Igbinary;
use danog\AsyncOrm\Settings as OrmSettings;
use danog\AsyncOrm\Settings\DriverSettings;
use danog\AsyncOrm\ValueType;
use danog\MadelineProto\Db\RawSerializer;
use danog\MadelineProto\Ipc\AlreadyServedException;
use danog\MadelineProto\Ipc\Server;
use danog\MadelineProto\Settings\Database\DriverDatabaseAbstract;
use danog\MadelineProto\Settings\DatabaseAbstract;
use Revolt\EventLoop;
use Throwable;

use const LOCK_EX;
use const LOCK_NB;
use const LOCK_SH;
use const LOCK_UN;

use function Amp\async;
use function Amp\delay;
use function Amp\File\exists;
use function Amp\Ipc\connect;

/**
 * Manages serialization of the MadelineProto instance.
 *
 * @internal
 */
abstract class Serialization
{
    /**
     * How long an IPC worker waits for the process holding the session lock to serve the session, in seconds.
     */
    private const WORKER_LOCK_TIMEOUT = 60;
    /**
     * How long to wait for a server to answer, in seconds.
     */
    private const SERVED_TIMEOUT = 10;
    /**
     * How long a script that lacks the class of the session's event handler waits for the event handler to listen,
     * in seconds, while another process (the event handler loading the session) holds the session lock.
     *
     * @internal Shortened by the tests
     */
    public static float $eventHandlerLoadTimeout = 60.0;
    /**
     * How long a script that lacks the class of the session's event handler waits for the event handler to listen,
     * in seconds, while nobody holds the session lock (the event handler isn't running, or it's restarting).
     *
     * @internal Shortened by the tests
     */
    public static float $eventHandlerStartTimeout = 25.0;
    /**
     * Unserialize session.
     *
     * Logic for deserialization is as follows.
     * - If the session is unlocked
     *   - Try starting IPC server:
     *     - Fetch light state
     *     - If don't need event handler
     *       - Unlock
     *       - Fork
     *       - Lock (fork)
     *       - Deserialize full (fork)
     *       - Start IPC server (fork)
     *       - Store IPC state (fork)
     *     - If need event handler
     *       - If have event handler class
     *         - Deserialize full
     *         - Start IPC server
     *         - Store IPC state
     *     - Else Fallthrough
     *   - Wait for a new IPC state for a maximum of 30 seconds, then throw
     *   - Execute original request via IPC
     *
     * - If the session is locked
     *   - In parallel (concurrent):
     *     - The IPC server should be running, connect
     *     - Try starting full session
     *       - Fetch light state
     *       - If don't need event handler
     *         - Wait lock
     *         - Unlock
     *         - Fork
     *         - Lock (fork)
     *         - Deserialize full (fork)
     *         - Start IPC server (fork)
     *         - Store IPC state (fork)
     *       - If need event handler and have event handler class
     *         - Wait lock
     *         - Deserialize full
     *         - Start IPC server
     *         - Store IPC state
     *   - Wait for a new IPC session for a maximum of 30 seconds, then throw
     *   - Execute original request via IPC
     *
     *
     *
     * - If receiving a startAndLoop or setEventHandler request on an IPC session:
     *   - Shutdown remote IPC server
     *   - Deserialize full
     *   - Start IPC server
     *   - Store IPC state
     *
     * @param SessionPaths     $session   Session name
     * @param SettingsAbstract $settings  Settings
     * @param bool             $forceFull Whether to force full session deserialization
     * @param bool             $selfRestart Whether full deserialization is only forced by a self-restart, which waits for its predecessor to release the lock: connect to a live server instead, which won't release it
     * @internal
     * @return array{0: (ChannelledSocket|APIWrapper|Throwable|null|0), 1: (callable|null)} A connection to the IPC server, or (with the lock) the session, null if there's none yet; a Throwable or 0 if the IPC server couldn't be started or connected to
     */
    public static function unserialize(SessionPaths $session, SettingsAbstract $settings, bool $forceFull = false, bool $selfRestart = false): array
    {
        //Logger::log('Waiting for exclusive session lock...');
        $warningId = EventLoop::delay(1, static function () use (&$warningId): void {
            if (isset($_GET['MadelineSelfRestart'])) {
                Logger::log("MadelineProto self-restarted successfully!");
            } else {
                Logger::log('It seems like the session is busy.');
                Logger::log('Telegram does not support starting multiple instances of the same session, make sure no other instance of the session is running.');
                $warningId = EventLoop::repeat(5, static fn () => Logger::log('Still waiting for exclusive session lock...'));
                EventLoop::unreference($warningId);
            }
        });
        EventLoop::unreference($warningId);

        $cancelFlock = new DeferredCancellation;
        // Cancelled once we stop waiting for the lock
        $lockWait = new DeferredCancellation;
        $ipcSocket = null;
        // The class of the session's event handler, if this script lacks it
        $missingClass = null;
        // For IPC workers: true if the lock holder serves the session, false if it didn't for WORKER_LOCK_TIMEOUT seconds
        $alreadyServed = null;
        $cancelFull = static function () use (&$cancelFlock): void {
            if ($cancelFlock !== null) {
                $copy = $cancelFlock;
                $cancelFlock = null;
                $copy->cancel();
            }
        };
        if (!$forceFull) {
            // The lock holder is an instance that serves (or will serve) the session once it's loaded, or a client
            // that releases the lock in a moment: connect as soon as the holder listens, however long it takes to
            // load the session, unless we get the lock first.
            // A script that lacks the class of the session's event handler can't load the session: the holder is the
            // event handler, and connectToEventHandler() waits for it, but not forever.
            $failureCb = static function () use ($session, $cancelFull, $lockWait, &$ipcSocket, &$missingClass): void {
                while (!$lockWait->isCancelled()) {
                    Logger::log('MadelineProto is starting, please wait...');
                    if ($socket = self::connectIfListening($session->getIpcPath())) {
                        $ipcSocket = [$socket, null];
                        $cancelFull();
                        return;
                    }
                    if (($class = self::getMissingEventHandler($session)) !== null) {
                        $missingClass = $class;
                        $cancelFull();
                        return;
                    }
                    try {
                        delay(1.0, true, $lockWait->getCancellation());
                    } catch (CancelledException) {
                    }
                }
            };
        } elseif (Magic::$isIpcWorker) {
            // An IPC worker that doesn't get the lock was started concurrently with another one (by concurrent
            // clients, or by the process and the web runner of the same client): if the lock holder serves the
            // session, this worker is redundant and must exit, without reporting an error.
            // Only a server that answers counts: one that is shutting down may still have its socket bound.
            // A holder that never serves (it drops connections, or it's stuck) must not keep the worker (a process,
            // or a web server worker) around forever: if the holder serves the session eventually (it's still
            // loading it), its clients connect to it anyway.
            $failureCb = static function () use ($session, $cancelFull, $lockWait, &$alreadyServed): void {
                $deadline = hrtime(true) + self::WORKER_LOCK_TIMEOUT * 1_000_000_000;
                while (!$lockWait->isCancelled()) {
                    if (self::isServed($session->getIpcPath(), $lockWait->getCancellation())) {
                        $alreadyServed = true;
                        $cancelFull();
                        return;
                    }
                    if (hrtime(true) >= $deadline) {
                        $alreadyServed = false;
                        $cancelFull();
                        return;
                    }
                    try {
                        delay(1.0, true, $lockWait->getCancellation());
                    } catch (CancelledException) {
                    }
                }
            };
        } elseif ($selfRestart) {
            // A self-restarted request forces full instances to take over the session of the request it replaces,
            // which releases the lock as it exits; but the script may also open other sessions, served by an IPC
            // worker that never releases the lock: a live server answers, so connect to it instead of waiting
            // forever. If it's the event handler's session, startAndLoop() then stops the server and takes over.
            $failureCb = static function () use ($session, $cancelFull, $lockWait, &$ipcSocket): void {
                while (!$lockWait->isCancelled()) {
                    if (self::isServed($session->getIpcPath(), $lockWait->getCancellation())) {
                        try {
                            $socket = connect($session->getIpcPath());
                            Logger::log('Connected to IPC socket!');
                            $ipcSocket = [$socket, null];
                            $cancelFull();
                            return;
                        } catch (Throwable) {
                        }
                    }
                    try {
                        delay(1.0, true, $lockWait->getCancellation());
                    } catch (CancelledException) {
                    }
                }
            };
        } else {
            $failureCb = null;
        }
        // Awaited once we stop waiting for the lock, so that it doesn't outlive this call
        $failure = null;
        try {
            $unlock = Tools::flock(
                $session->getLockPath(),
                LOCK_EX,
                1,
                $cancelFlock->getCancellation(),
                $failureCb ? static function () use ($failureCb, &$failure): void {
                    $failure = async($failureCb);
                } : null,
            );
        } finally {
            $lockWait->cancel();
            EventLoop::cancel($warningId);
            $failure?->await();
        }

        if (!$unlock) { // Canceled, don't have lock
            if ($alreadyServed) {
                throw new AlreadyServedException("Another process is already serving the session {$session->getSessionDirectoryPath()}");
            }
            if ($alreadyServed === false) {
                throw new AlreadyServedException("Another process holds the lock of the session {$session->getSessionDirectoryPath()} without serving it for ".self::WORKER_LOCK_TIMEOUT." seconds");
            }
            if ($ipcSocket !== null) {
                return $ipcSocket;
            }
            if ($missingClass !== null) {
                return self::connectToEventHandler($session, $missingClass);
            }
            throw new AssertionError("Stopped waiting for the lock of the session {$session->getSessionDirectoryPath()} without connecting to its IPC server");
        }

        try {
            $lightState = $session->getLightState();
        } catch (Throwable) {
            $lightState = null;
        }

        \assert($lightState === null || $lightState instanceof LightState);

        $exists = exists($session->getSessionPath());

        if ($lightState && !$forceFull) {
            if (!$class = $lightState->getEventHandler()) {
                // Unlock and fork
                $unlock();
                return self::startServerAndConnect($session, $ipcSocket);
            } elseif (!class_exists($class)) {
                // Have lock, can't use it: the event handler isn't running (or it's restarting)
                $unlock();
                return $ipcSocket ?? self::connectToEventHandler($session, $class);
            } elseif (is_subclass_of($class, EventHandler::class)) {
                EventHandler::cachePlugins($class);
            }
        } elseif ($lightState) {
            $class = $lightState->getEventHandler();
            if ($class && !class_exists($class)) {
                // Have lock, can't use it
                $unlock();
                Logger::log("Session has event handler, but it's not started.", Logger::ERROR);
                Logger::log("We don't have access to the event handler class, so we can't start it.", Logger::ERROR);
                Logger::log('Please start the event handler or unset it to use the IPC server.', Logger::ERROR);
                throw new AssertionError("Please make sure the $class class is in scope, or that the event handler is running (in a separate process or in the current process).");
            } elseif ($class && is_subclass_of($class, EventHandler::class)) {
                EventHandler::cachePlugins($class);
            }
        } elseif ($exists) {
            throw new AssertionError("Could not read the lightstate file, check logs!");
        }

        $tempId = Shutdown::addCallback($unlock = static function () use ($unlock): void {
            Logger::log('Unlocking exclusive session lock!');
            $unlock();
            Logger::log('Unlocked exclusive session lock!');
        });
        Logger::log('Got exclusive session lock!');

        if ($exists) {
            $unserialized = $session->unserialize();
        } else {
            $unserialized = null;
        }
        if ($settings instanceof Settings) {
            $settings = $settings->getDb();
        }
        // The database settings given now, which may differ from the ones the session file points to.
        $newSettings = $settings;
        $prefix = null;
        if ($unserialized instanceof DriverArray
            || $unserialized instanceof DbArrayBuilder
            || (
                !$exists
                && $settings instanceof DriverDatabaseAbstract
                && $prefix = $settings->getEphemeralFilesystemPrefix()
            )
        ) {
            // Where the session is saved.
            $location = null;
            if ($prefix !== null) {
                \assert($settings instanceof DriverDatabaseAbstract);
                $location = self::sessionLocation("{$prefix}_MTProto_session", $settings->getOrmSettings());
            } elseif ($unserialized instanceof DriverArray) {
                $unserialized = (array) $unserialized;
                $settings = $unserialized["\0*\0dbSettings"];
                if ($settings instanceof DriverDatabaseAbstract) {
                    Logger::log('Extracting session from database...');
                    $location = self::sessionLocation((string) $unserialized["\0*\0table"], $settings->getOrmSettings());
                }
            } else {
                \assert($unserialized instanceof DbArrayBuilder);
                $location = $unserialized;
            }
            \assert($location !== null);
            $unserialized = self::readSessionRow($location, $newSettings, $exists);
        }
        \assert($unserialized instanceof APIWrapper || $unserialized === null);

        Shutdown::removeCallback($tempId);
        return [$unserialized, $unlock];
    }

    /**
     * Read the session from the session row the session file points to.
     *
     * @param DbArrayBuilder   $location    Where the session file points to
     * @param SettingsAbstract $newSettings The database settings given now
     * @param bool             $exists      Whether the session file exists
     *
     * @internal
     */
    public static function readSessionRow(DbArrayBuilder $location, SettingsAbstract $newSettings, bool $exists): ?object
    {
        $unserialized = self::sessionRow($location)->get('data');
        // When the database settings change, initDb() moves the session to the new database before it points the
        // session file to it (older versions only did at the next save): if the process stopped in between, the
        // session is only in the database given now.
        if (!$unserialized && $exists
            && $location->settings instanceof DriverSettings
            && $newSettings instanceof DatabaseAbstract
            && ($newOrmSettings = $newSettings->getOrmSettings()) instanceof DriverSettings
            && $newOrmSettings->getDbIdentifier() !== $location->settings->getDbIdentifier()
        ) {
            Logger::log('The session is not in the database it was saved to, looking for it in the configured one...', Logger::WARNING);
            $location = self::sessionLocation($location->table, $newOrmSettings);
            $unserialized = self::sessionRow($location)->get('data');
        }
        if (!$unserialized && $exists) {
            throw new Exception('Could not extract session from database!');
        }
        if (\is_string($unserialized)) {
            return SessionPaths::unserializeFromString($unserialized);
        }
        if (\is_object($unserialized)) {
            // Saved by an older version.
            self::convertSessionRow($location);
            return $unserialized;
        }
        return null;
    }

    private static function sessionLocation(string $table, OrmSettings $settings): DbArrayBuilder
    {
        return new DbArrayBuilder($table, $settings, KeyType::STRING, ValueType::SCALAR);
    }

    /**
     * The session row: the session, serialized to a string (older versions saved the object itself).
     *
     * @return DbArray<string, string|object>
     */
    private static function sessionRow(DbArrayBuilder $location): DbArray
    {
        /** @var DbArray<string, string|object> */
        return $location->build();
    }

    /**
     * Convert a session row saved by an older version, which holds the session object itself, to a string
     * (see MTProto::serializeSession()): else moving the row to another database (when the database settings
     * change before the session is saved again) would unserialize it, creating a second copy of the instance.
     *
     * The bytes the row was stored as are kept: it's not unserialized again, nor serialized from the session
     * just unserialized, which isn't woken up yet.
     */
    private static function convertSessionRow(DbArrayBuilder $location): void
    {
        $settings = $location->settings;
        \assert($settings instanceof DriverSettings);
        $withSerializer = static fn (Serializer $serializer): DbArray => self::sessionRow(self::sessionLocation(
            $location->table,
            /** @psalm-suppress UnsafeInstantiation The constructor of each driver takes its (public) properties */
            new $settings(...array_merge((array) $settings, ['serializer' => $serializer, 'cacheTtl' => 0])),
        ));

        $raw = $withSerializer(new RawSerializer)->get('data');
        \assert(\is_string($raw));
        $withSerializer($settings->serializer)['data'] = SessionPaths::serializedToString(
            $raw,
            $settings->serializer instanceof Igbinary,
        );
    }

    /**
     * Whether the session lock is held by another process (an instance loading or serving the session, or a client
     * about to start one): the IPC server, if any, can only be started by the lock holder.
     */
    public static function isLockedByAnotherProcess(SessionPaths $session): bool
    {
        try {
            $res = fopen($session->getLockPath(), 'c');
        } catch (Throwable) {
            return false;
        }
        try {
            if (flock($res, LOCK_SH|LOCK_NB)) {
                flock($res, LOCK_UN);
                return false;
            }
            return true;
        } finally {
            fclose($res);
        }
    }

    /**
     * Whether a live server answers on the IPC socket.
     *
     * Connecting is not enough: the socket of a server that is shutting down may still be bound.
     */
    private static function isServed(string $ipcPath, Cancellation $cancellation): bool
    {
        try {
            clearstatcache(true, $ipcPath);
            $socket = connect($ipcPath);
        } catch (Throwable) {
            return false;
        }
        try {
            $socket->send(['isIpcWorker', []]);
            // The server answers once it has loaded the session (it only listens then): one that doesn't answer
            // within a few seconds doesn't serve it, it must not hang the caller.
            $res = async($socket->receive(...))->await(new CompositeCancellation(
                $cancellation,
                Tools::getTimeoutCancellation(self::SERVED_TIMEOUT, "The IPC server didn't answer"),
            ));
            return \is_array($res);
        } catch (Throwable) {
            return false;
        } finally {
            try {
                $socket->disconnect();
            } catch (Throwable) {
            }
        }
    }

    /**
     * Connect to the IPC server of a session if something listens on its socket.
     */
    private static function connectIfListening(string $ipcPath): ?ChannelledSocket
    {
        try {
            clearstatcache(true, $ipcPath);
            $socket = connect($ipcPath);
            Logger::log('Connected to IPC socket!');
            return $socket;
        } catch (Throwable $e) {
            $e = $e->getMessage();
            if ($e !== 'The endpoint does not exist!') {
                Logger::log("$e while connecting to IPC socket");
            }
            return null;
        }
    }

    /**
     * The class of the session's event handler, if this script lacks it: then it can't load the session, nor start
     * a server that could, it can only connect to the event handler.
     *
     * Read from disk, not from the light state cached by SessionPaths: the event handler may have changed since.
     *
     * @internal
     */
    public static function getMissingEventHandler(SessionPaths $session): ?string
    {
        try {
            $lightState = $session->unserialize($session->getLightStatePath());
        } catch (Throwable) {
            return null;
        }
        if (!$lightState instanceof LightState) {
            return null;
        }
        $class = $lightState->getEventHandler();
        return $class !== null && !class_exists($class) ? $class : null;
    }

    /**
     * Connect to the event handler of a session, from a script that lacks its class.
     *
     * While another process holds the session lock, that's the event handler loading the session (it listens once
     * it's done) or restarting; while nobody holds it, the event handler isn't running, or it's between two runs.
     * Either way the wait is bounded: a holder that never listens (its IPC server failed to start, or it's stuck)
     * must not hang the script forever, like every request to the download script of the event handler, piling up
     * web server workers.
     *
     * @return array{0: (ChannelledSocket|AssertionError), 1: null}
     */
    private static function connectToEventHandler(SessionPaths $session, string $class, ?Cancellation $cancellation = null): array
    {
        $ipcPath = $session->getIpcPath();
        $start = hrtime(true);
        $unlockedSince = null;
        Logger::log("The session has an event handler ($class), but this script lacks its class: it can't start it, waiting for the event handler to serve the session...");
        while (true) {
            if ($socket = self::connectIfListening($ipcPath)) {
                return [$socket, null];
            }
            $now = hrtime(true);
            if (self::isLockedByAnotherProcess($session)) {
                $unlockedSince = null;
                if ($now - $start >= self::$eventHandlerLoadTimeout * 1_000_000_000) {
                    Logger::log("The process holding the lock of the session didn't serve it for ".self::$eventHandlerLoadTimeout." seconds", Logger::ERROR);
                    return [new AssertionError("Please make sure the event handler ($class) is running correctly, check its logs: the process holding the lock of the session {$session->getSessionDirectoryPath()} didn't serve it for ".self::$eventHandlerLoadTimeout." seconds. Or make sure the $class class is in scope."), null];
                }
            } else {
                $unlockedSince ??= $now;
                if ($now - $unlockedSince >= self::$eventHandlerStartTimeout * 1_000_000_000) {
                    Logger::log("Session has event handler (class $class), but it's not started.", Logger::ERROR);
                    Logger::log("We don't have access to the event handler class, so we can't start it.", Logger::ERROR);
                    Logger::log('Please start the event handler or unset it to use the IPC server.', Logger::ERROR);
                    return [new AssertionError("Please make sure the $class class is in scope, or that the event handler is running (in a separate process or in the current process)."), null];
                }
            }
            delay(1.0, true, $cancellation);
        }
    }

    /**
     * Connect again to the IPC server of a session, after losing the connection to it.
     *
     * Like unserialize(), only starts a server if nobody can serve the session: if something listens, that's the
     * server (if it drops us, the client backs off and gives up eventually); if another process holds the session
     * lock, it's an instance loading the session (it listens once it's done) or releasing it, so wait for it.
     * Starting a server anyway spawned a worker (and sent requests to the web server) on every attempt, all of them
     * waiting for a lock that the live holder never releases.
     * A script that lacks the class of the session's event handler can't start a server (it couldn't load the
     * session): it can only wait for the event handler, see connectToEventHandler().
     *
     * @internal
     *
     * @param  Cancellation                                      $cancellation Stops waiting for the lock holder
     * @return array{0: (ChannelledSocket|Throwable|0), 1: null}
     */
    public static function reconnect(SessionPaths $session, Cancellation $cancellation): array
    {
        $ipcPath = $session->getIpcPath();
        $waiting = false;
        while (true) {
            if ($socket = self::connectIfListening($ipcPath)) {
                return [$socket, null];
            }
            if (($class = self::getMissingEventHandler($session)) !== null) {
                return self::connectToEventHandler($session, $class, $cancellation);
            }
            if (!self::isLockedByAnotherProcess($session)) {
                return self::startServerAndConnect($session);
            }
            if (!$waiting) {
                Logger::log('The session is locked by another process (loading or releasing it), waiting for it...');
                $waiting = true;
            }
            delay(1.0, true, $cancellation);
        }
    }

    /**
     * Start the IPC server of a session, and connect to it (or to the one another process started concurrently).
     *
     * @internal
     *
     * @param  ?array{0: ChannelledSocket, 1: null}              $connected An existing connection to return instead
     * @return array{0: (ChannelledSocket|Throwable|0), 1: null}
     */
    public static function startServerAndConnect(SessionPaths $session, ?array $connected = null): array
    {
        $stopMonitor = new DeferredCancellation;
        $monitor = Server::startMe($session, $stopMonitor->getCancellation());
        $result = null;
        try {
            return $result = $connected ?? self::tryConnect($session->getIpcPath(), $monitor, waitStartup: true);
        } finally {
            // We're connected (or gave up) before the server reports its startup, possibly: the monitor polls the IPC
            // state file until then, so it must not outlive this call. At shutdown, ext-uv runs the callbacks of the
            // file operations still in flight on its destroyed loop.
            $stopMonitor->cancel();
            try {
                $monitor->await();
            } catch (Throwable $e) {
                // Otherwise tryConnect threw it already
                if ($result !== null) {
                    Logger::log("Error while monitoring the IPC server startup: $e", Logger::ERROR);
                }
            }
        }
    }

    /**
     * Try connecting to IPC socket.
     *
     * @param  string                                            $ipcPath       IPC path
     * @param  Future<(bool|Throwable|null)>                     $cancelConnect Cancelation token (triggers cancellation of connection)
     * @param  null|callable(): void                             $cancelFull    Cancelation token source (can trigger cancellation of full unserialization)
     * @param  bool                                              $waitStartup   Whether $cancelConnect is the monitor of a server startup: the attempts only count once it's resolved, since the server only listens once it has loaded the session, however long that takes
     * @return array{0: (ChannelledSocket|Throwable|0), 1: null}
     */
    public static function tryConnect(string $ipcPath, Future $cancelConnect, ?callable $cancelFull = null, ?Throwable $customE = null, bool $waitStartup = false): array
    {
        $x = 0;
        while ($waitStartup || $x++ < 25) {
            Logger::log('MadelineProto is starting, please wait...');
            try {
                clearstatcache(true, $ipcPath);
                $socket = connect($ipcPath);
                Logger::log('Connected to IPC socket!');
                if ($cancelFull) {
                    $cancelFull();
                }
                return [$socket, null];
            } catch (Throwable $e) {
                $e = $e->getMessage();
                if ($e !== 'The endpoint does not exist!') {
                    Logger::log("$e while connecting to IPC socket");
                }
            }
            try {
                $res = $cancelConnect->await(Tools::getTimeoutCancellation(1.0, "Timeout while connecting to IPC socket"));
                if ($res instanceof Throwable) {
                    return [$res, null];
                }
                // The server started (or the startup is over): it listens now, if it ever will
                $cancelConnect = (new DeferredFuture)->getFuture();
                $waitStartup = false;
            } catch (CancelledException $e) {
                if (!$e->getPrevious() instanceof TimeoutException) {
                    throw $e;
                }
            }
        }
        return [$customE ?? 0, null];
    }
}
