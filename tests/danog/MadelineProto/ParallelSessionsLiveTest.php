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

namespace danog\MadelineProto\Test;

use Amp\Process\Process;
use danog\MadelineProto\API;
use danog\MadelineProto\Ipc\Client;
use danog\MadelineProto\Logger;
use danog\MadelineProto\MTProto;
use danog\MadelineProto\Settings\Logger as LoggerSettings;
use PHPUnit\Framework\TestCase;

use function Amp\async;
use function Amp\ByteStream\buffer;
use function Amp\delay;

/**
 * Live test of parallel sessions (tmp_sessions) using the CI user session on Telegram's test servers.
 *
 * Needs USER_SESSION (created on the test servers by tests/ci_sessions.php). Never opens more sessions than the
 * server advertises in config.tmp_sessions, as exceeding the limit triggers AUTH_KEY_DUPLICATED and invalidates the
 * auth key. When tmp_sessions > 1, exercises parallel temp keys, concurrent and peer-affinity calls, scaling down
 * and back up, and reusing the saved temporary keys across a full restart.
 *
 * @group session
 * @internal
 */
final class ParallelSessionsLiveTest extends TestCase
{
    private static string $session;
    private static string $dir;
    private static string $log;

    public static function setUpBeforeClass(): void
    {
        $session = getenv('USER_SESSION');
        if (!$session) {
            self::markTestSkipped('USER_SESSION is not set');
        }
        self::$session = $session;
        self::$dir = sys_get_temp_dir().'/madeline-parallel-live-'.bin2hex(random_bytes(8));
        mkdir(self::$dir);
        self::$log = sys_get_temp_dir().'/madeline-parallel-live.log';

        // Stop any IPC worker left running by an earlier test in the user lane so only one process uses the session.
        if (file_exists(self::$session.'/ipc')) {
            $logger = (new LoggerSettings)->setType(Logger::FILE_LOGGER)->setExtra(self::$log)->setLevel(Logger::NOTICE);
            $API = new API(self::$session, $logger);
            $inner = (static fn (API $API): Client|MTProto|null => $API->wrapper->getAPI())->bindTo(null, API::class)($API);
            if ($inner instanceof Client) {
                $inner->stopIpcServer();
            }
            $API = null;
            $inner = null;
            while (gc_collect_cycles()) {
            }
            $deadline = microtime(true) + 30.0;
            while (file_exists(self::$session.'/ipc') && microtime(true) < $deadline) {
                delay(0.1);
            }
            delay(1.0);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$dir)) {
            exec('rm -rf '.escapeshellarg(self::$dir));
        }
    }

    private function runPhase(string $phase): array
    {
        $resultFile = self::$dir."/$phase.json";
        $process = Process::start([
            PHP_BINARY,
            '-dzend.assertions=1',
            __DIR__.'/../../parallel_sessions_child.php',
            self::$session,
            self::$log,
            $phase,
            $resultFile,
        ]);
        $output = async(static fn (): string => buffer($process->getStdout()).buffer($process->getStderr()));
        $code = $process->join();
        $out = $output->await();
        self::assertSame(0, $code, "Phase $phase failed (exit $code):\n$out");
        self::assertFileExists($resultFile, "Phase $phase produced no result:\n$out");
        $data = json_decode((string) file_get_contents($resultFile), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        return $data;
    }

    public function testParallelSessionsWithUserSession(): void
    {
        $phase1 = $this->runPhase('phase1');
        $allowed = $phase1['allowed'];

        // Session count matches what the server allows (never exceeds tmp_sessions).
        self::assertSame($allowed, $phase1['before']['count']);
        // All sessions share the permanent auth key and have distinct temporary auth keys.
        self::assertCount(1, array_unique($phase1['before']['permIds']));
        self::assertCount($allowed, array_unique($phase1['before']['tempIds']));
        if ($allowed > 1) {
            self::assertTrue($phase1['scaledDownClosed'], 'Extra parallel sessions must close cleanly when scaling down');
            self::assertSame($allowed, $phase1['saved']['count']);
            self::assertCount($allowed, array_unique($phase1['saved']['tempIds']));
        }

        // Restart from the serialized session: parallel sessions and their temporary keys are preserved and reused.
        $phase2 = $this->runPhase('phase2');
        self::assertSame($allowed, $phase2['initialCount']);
        self::assertSame($allowed, $phase2['restored']['count']);
        self::assertSame($phase1['saved']['permIds'], $phase2['restored']['permIds']);
        self::assertSame($phase1['saved']['tempIds'], $phase2['restored']['tempIds']);
    }
}
