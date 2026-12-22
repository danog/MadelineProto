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

use Amp\CancelledException;
use Amp\DeferredFuture;
use danog\MadelineProto\Connection;
use danog\MadelineProto\Logger;
use danog\MadelineProto\MTProto;
use danog\MadelineProto\MTProto\MTProtoOutgoingMessage;
use danog\MadelineProto\MTProtoSession\CallTimeout;
use DG\BypassFinals;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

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
}
