<?php

declare(strict_types=1);

/**
 * This file is part of MadelineProto.
 * MadelineProto is free software: you can redistribute it and/or modify it under the terms of the GNU Affero General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version.
 * MadelineProto is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU Affero General Public License for more details.
 * You should have received a copy of the GNU Affero General Public License along with MadelineProto.
 * If not, see <http://www.gnu.org/licenses/>.
 *
 * @author    Daniil Gentili <daniil@daniil.it>
 * @copyright 2016-2025 Daniil Gentili <daniil@daniil.it>
 * @license   https://opensource.org/licenses/AGPL-3.0 AGPLv3
 * @link https://docs.madelineproto.xyz MadelineProto documentation
 */

/*
 * Runs one phase of ParallelSessionsLiveTest in a full MadelineProto instance living in this process, so it can
 * inspect the DataCenterConnection sessions and auth keys directly and test a full serialize/restart cycle.
 *
 * Usage: php parallel_sessions_child.php <session> <log> <phase1|phase2> <result.json>
 */

use danog\MadelineProto\API;
use danog\MadelineProto\DataCenterConnection;
use danog\MadelineProto\Ipc\Client;
use danog\MadelineProto\Logger;
use danog\MadelineProto\Magic;
use danog\MadelineProto\MTProto;
use danog\MadelineProto\MTProto\ConnectionState;
use danog\MadelineProto\Settings\Ipc as IpcSettings;
use danog\MadelineProto\Settings\Logger as LoggerSettings;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;

require __DIR__.'/../vendor/autoload.php';

[, $session, $log, $phase, $resultPath] = $argv;

Magic::start(light: false);
Magic::$isIpcWorker = true;

$API = new API($session, new IpcSettings);
$API->updateSettings((new LoggerSettings)->setType(Logger::FILE_LOGGER)->setExtra($log)->setLevel(Logger::NOTICE)->setMaxSize(100 * 1024 * 1024));

/** @var MTProto $mtproto */
$mtproto = (static fn (API $API): Client|MTProto|null => $API->wrapper->getAPI())->bindTo(null, API::class)($API);
$loginState = $mtproto->loginState->getState();
assert($loginState->state === API::LOGGED_IN && $loginState->authorizedDc !== null);
$dc = $loginState->authorizedDc;
$dcc = $mtproto->datacenter->getDataCenterConnection($dc);

$waitReady = static function (int $expectedCount, float $timeout = 30.0) use ($dcc): array {
    $deadline = microtime(true) + $timeout;
    while (true) {
        $sessions = $dcc->getSessions();
        $ready = count($sessions) === $expectedCount;
        if ($ready) {
            foreach ($sessions as $s) {
                if ($s->auth->connectionState->getState() !== ConnectionState::ENCRYPTED) {
                    $ready = false;
                    break;
                }
            }
        }
        if ($ready) {
            return $sessions;
        }
        if (microtime(true) > $deadline) {
            $states = array_map(
                static fn (DataCenterConnection $s): string => $s->getLabel().':'.$s->auth->connectionState->getState()->name,
                $sessions,
            );
            throw new RuntimeException("Timed out waiting for $expectedCount ready sessions: ".implode(', ', $states));
        }
        delay(0.1);
    }
};

$snapshot = static fn (array $sessions): array => [
    'count' => count($sessions),
    'labels' => array_map(static fn (DataCenterConnection $s): string => $s->getLabel(), $sessions),
    'permIds' => array_map(static fn (DataCenterConnection $s): string => bin2hex((string) $s->auth->getID()), $sessions),
    'tempIds' => array_map(static fn (DataCenterConnection $s): string => bin2hex((string) $s->auth->getTempID()), $sessions),
];

$runCalls = static function () use ($API): void {
    $futures = [];
    for ($i = 0; $i < 8; $i++) {
        $futures[] = async(static fn (): array => $API->help->getNearestDc());
    }
    $results = await($futures);
    assert(count($results) === 8);
    foreach ($results as $res) {
        assert(($res['_'] ?? null) === 'nearestDc');
    }
    for ($i = 0; $i < 3; $i++) {
        $history = $API->messages->getHistory(peer: 'me', limit: 1);
        assert(isset($history['messages']));
    }
};

$initialCount = count($dcc->getSessions());

if ($phase === 'phase1') {
    $config = $API->help->getConfig();
    $tmpSessions = $config['tmp_sessions'] ?? null;
    $allowed = max(1, min((int) ($tmpSessions ?? 1), DataCenterConnection::MAX_SESSIONS));

    // Never exceed what the server allows: opening more than tmp_sessions risks AUTH_KEY_DUPLICATED.
    $sessions = $waitReady($allowed);
    $before = $snapshot($sessions);
    $runCalls();

    $scaledDownClosed = null;
    $afterScaleUp = $before;
    if ($allowed > 1) {
        // Scaling down to 1 closes the extra sessions for good and keeps calls working on session 0.
        $extra = array_slice($sessions, 1);
        $mtproto->datacenter->setMainSessionCount(1);
        $waitReady(1);
        $scaledDownClosed = true;
        foreach ($extra as $closed) {
            if (!$closed->isClosed() || $closed->hasConnection() !== 0) {
                $scaledDownClosed = false;
            }
        }
        $runCalls();

        // Scale back up to what the server allows before saving, so phase 2 verifies restart reuse.
        $mtproto->datacenter->setMainSessionCount($allowed);
        $sessions = $waitReady($allowed);
        $afterScaleUp = $snapshot($sessions);
        $runCalls();
    }

    (static fn (API $API) => $API->wrapper->serialize())->bindTo(null, API::class)($API);
    $output = [
        'dc' => $dc,
        'testMode' => $mtproto->isTestMode(),
        'tmpSessions' => $tmpSessions,
        'allowed' => $allowed,
        'initialCount' => $initialCount,
        'before' => $before,
        'scaledDownClosed' => $scaledDownClosed,
        'saved' => $afterScaleUp,
    ];
} elseif ($phase === 'phase2') {
    $cachedConfig = $mtproto->getCachedConfig();
    $tmpSessions = $cachedConfig['tmp_sessions'] ?? null;
    $allowed = max(1, min((int) ($tmpSessions ?? 1), DataCenterConnection::MAX_SESSIONS));

    $sessions = $waitReady($allowed);
    $restored = $snapshot($sessions);
    $runCalls();

    $config = $API->help->getConfig();
    $allowedAfterConfig = max(1, min((int) ($config['tmp_sessions'] ?? 1), DataCenterConnection::MAX_SESSIONS));
    $waitReady($allowedAfterConfig);

    $output = [
        'dc' => $dc,
        'testMode' => $mtproto->isTestMode(),
        'tmpSessions' => $config['tmp_sessions'] ?? null,
        'allowed' => $allowedAfterConfig,
        'initialCount' => $initialCount,
        'restored' => $restored,
    ];
} else {
    throw new InvalidArgumentException("Unknown phase: $phase");
}

file_put_contents($resultPath, json_encode($output, JSON_THROW_ON_ERROR));

$API = null;
$mtproto = null;
$dcc = null;
while (gc_collect_cycles()) {
}
API::finalize();
exit(0);
