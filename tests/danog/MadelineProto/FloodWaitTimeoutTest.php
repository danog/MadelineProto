<?php

declare(strict_types=1);

/**
 * This file is part of MadelineProto.
 * MadelineProto is free software: you can redistribute it and/or modify it under the terms of the GNU Affero General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version.
 * MadelineProto is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU Affero General Public License for more details.
 * You should have received a copy of the GNU General Public License along with MadelineProto.
 * If not, see <http://www.gnu.org/licenses/>.
 *
 * @author    Daniil Gentili <daniil@daniil.it>
 * @copyright 2016-2026 Daniil Gentili <daniil@daniil.it>
 * @license   https://opensource.org/licenses/AGPL-3.0 AGPLv3
 * @link https://docs.madelineproto.xyz MadelineProto documentation
 */

namespace danog\MadelineProto\Test;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Amp\TimeoutException;
use danog\MadelineProto\Connection;
use danog\MadelineProto\Logger;
use danog\MadelineProto\MTProto;
use danog\MadelineProto\MTProto\MTProtoOutgoingMessage;
use danog\MadelineProto\MTProtoSession\CallTimeout;
use danog\MadelineProto\ReferencedTimeoutCancellation;
use DG\BypassFinals;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Revolt\EventLoop;

use function Amp\delay;

/**
 * The time spent waiting for a FLOOD_WAIT allowed by the floodWaitLimit of a call isn't part of its timeout: with the
 * default timeout of 60 seconds, a FLOOD_WAIT_60 was waited for and then always failed with a CancelledException.
 */
final class FloodWaitTimeoutTest extends TestCase
{
    /**
     * @return array{MTProtoOutgoingMessage, DeferredFuture}
     */
    private function call(float $timeout): array
    {
        BypassFinals::enable();

        $API = (new ReflectionClass(MTProto::class))->newInstanceWithoutConstructor();
        $API->logger = $this->createMock(Logger::class);

        $connection = $this->createPartialMock(Connection::class, ['methodRecall']);
        $connection->API = $API;
        (new ReflectionProperty(Connection::class, 'datacenter'))->setValue($connection, 2);

        $cancellation = new CallTimeout($timeout, 'Timeout while waiting for channels.createChannel');
        $deferred = new DeferredFuture;
        $request = new MTProtoOutgoingMessage(
            connection: $connection,
            body: [],
            constructor: 'channels.createChannel',
            type: 'Updates',
            isMethod: true,
            unencrypted: false,
            specialMethodType: null,
            cancellation: $cancellation,
            floodWaitLimit: 10,
            resultDeferred: $deferred,
            timeout: $timeout,
            callTimeout: $cancellation,
        );
        return [$request, $deferred];
    }

    public function testFloodWaitIsNotPartOfTheTimeout(): void
    {
        [$request, $deferred] = $this->call(0.2);
        self::assertNull((new ReflectionMethod(Connection::class, 'handleRpcError'))->invoke(
            $request->connection,
            $request,
            ['error_message' => 'FLOOD_WAIT_1', 'error_code' => 420],
        ));
        delay(0.8);
        self::assertFalse($deferred->isComplete(), 'The call timed out while waiting for the FLOOD_WAIT');

        // The remaining timeout still applies after the wait.
        delay(0.8);
        self::assertTrue($deferred->isComplete());
        $this->expectException(CancelledException::class);
        $deferred->getFuture()->await()();
    }

    public function testTimeoutWithoutFloodWait(): void
    {
        [$request, $deferred] = $this->call(0.2);
        delay(0.5);
        self::assertTrue($request->hasReply());
        self::assertTrue($deferred->isComplete());
        $this->expectException(CancelledException::class);
        $deferred->getFuture()->await()();
    }

    public function testExpiredTimeoutIsNotExtended(): void
    {
        $timeout = new CallTimeout(0.05, 'Timeout');
        delay(0.1);
        $timeout->extend(10.0);
        self::assertTrue($timeout->isRequested());
    }

    /**
     * Apart from extend(), and the referenced timer of ReferencedTimeoutCancellation, they must behave like
     * TimeoutCancellation.
     */
    public function testBehavesLikeTimeoutCancellation(): void
    {
        foreach ([
            'TimeoutCancellation' => static fn (float $timeout): TimeoutCancellation => new TimeoutCancellation($timeout, 'Timeout'),
            'ReferencedTimeoutCancellation' => static fn (float $timeout): ReferencedTimeoutCancellation => new ReferencedTimeoutCancellation($timeout, 'Timeout'),
            'CallTimeout' => static fn (float $timeout): CallTimeout => new CallTimeout($timeout, 'Timeout'),
            'extended CallTimeout' => static function (float $timeout): CallTimeout {
                $cancellation = new CallTimeout($timeout / 2, 'Timeout');
                $cancellation->extend($timeout / 2);
                return $cancellation;
            },
        ] as $name => $create) {
            $before = EventLoop::getIdentifiers();
            $called = [];
            $subscribe = static function (Cancellation $cancellation) use (&$called): void {
                $cancellation->subscribe(static function (CancelledException $e) use (&$called): void {
                    $called[] = $e->getPrevious();
                });
                $cancellation->unsubscribe($cancellation->subscribe(static function () use (&$called): void {
                    $called[] = 'unsubscribed';
                }));
            };

            // Only the timer of ReferencedTimeoutCancellation keeps the event loop alive.
            $cancellation = $create(5.0);
            $timers = array_values(array_diff(EventLoop::getIdentifiers(), $before));
            self::assertCount(1, $timers, $name);
            self::assertSame($name === 'ReferencedTimeoutCancellation', EventLoop::isReferenced($timers[0]), $name);

            // Nothing is cancelled when it's destroyed before the timeout, and the timer is removed.
            $subscribe($cancellation);
            unset($cancellation);
            delay(0.01);
            self::assertSame([], $called, $name);
            self::assertSame([], array_diff(EventLoop::getIdentifiers(), $before), $name);

            $cancellation = $create(0.1);
            $subscribe($cancellation);
            delay(0.03);
            self::assertFalse($cancellation->isRequested(), $name);
            delay(0.2);
            self::assertTrue($cancellation->isRequested(), $name);
            self::assertCount(1, $called, $name);
            self::assertInstanceOf(TimeoutException::class, $called[0], $name);
        }
    }
}
