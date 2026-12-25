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

use ArrayAccess;
use danog\MadelineProto\Logger;
use danog\MadelineProto\MTProto;
use danog\MadelineProto\PeerNotInDbException;
use danog\MadelineProto\Settings\Logger as LoggerSettings;
use DG\BypassFinals;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * A member of a channel that Telegram sends as userEmpty (no access hash, so the peer database doesn't store it)
 * failed getPwrChat with PeerNotInDbException, discarding all the participants fetched until then.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 *
 * @internal
 */
final class EmptyParticipantTest extends TestCase
{
    private const CHANNEL = -1001234567890;
    private const EMPTY_USER = 42;

    private function api(): MTProto
    {
        BypassFinals::enable();
        $API = $this->getMockBuilder(MTProto::class)->disableOriginalConstructor()->onlyMethods(['methodCallAsyncRead', 'getPwrChat', 'getIdInternal'])->getMock();
        $API->method('methodCallAsyncRead')->willReturnCallback(function (string $method, array $args): array {
            $this->assertSame('channels.getParticipants', $method);
            $participants = $args['offset'] === 0 ? [
                ['_' => 'channelParticipant', 'user_id' => 101374607, 'date' => 1],
                ['_' => 'channelParticipant', 'user_id' => self::EMPTY_USER, 'date' => 2],
                ['_' => 'channelParticipantBanned', 'peer' => ['_' => 'peerUser', 'user_id' => 783732906], 'kicked_by' => self::EMPTY_USER, 'date' => 3],
            ] : [];
            return ['_' => 'channels.channelParticipants', 'count' => 3, 'participants' => $participants, 'chats' => [], 'users' => []];
        });
        $API->method('getPwrChat')->willReturnCallback(static function (mixed $id, bool $fullfetch): array {
            $id = \is_array($id) ? $id['user_id'] : $id;
            if ($id === self::EMPTY_USER) {
                throw new PeerNotInDbException();
            }
            return ['id' => $id, 'type' => 'user', 'first_name' => "User $id"];
        });
        $API->method('getIdInternal')->willReturnCallback(static fn (mixed $id): ?int => \is_array($id) ? $id['user_id'] : $id);
        (new ReflectionProperty(MTProto::class, 'logger'))->setValue($API, new Logger(new LoggerSettings));
        // Like the database arrays: null for a missing key.
        $API->channelParticipants = new class implements ArrayAccess {
            private array $values = [];
            public function offsetExists(mixed $offset): bool
            {
                return isset($this->values[$offset]);
            }
            public function offsetGet(mixed $offset): mixed
            {
                return $this->values[$offset] ?? null;
            }
            public function offsetSet(mixed $offset, mixed $value): void
            {
                $this->values[$offset] = $value;
            }
            public function offsetUnset(mixed $offset): void
            {
                unset($this->values[$offset]);
            }
        };
        return $API;
    }

    public function testAnUnstorableMemberDoesNotFailTheParticipantList(): void
    {
        $API = $this->api();
        $res = ['participants' => []];
        $fetch = new ReflectionMethod(MTProto::class, 'fetchParticipants');
        $fetch->invokeArgs($API, [self::CHANNEL, 'channelParticipantsRecent', '', 3, &$res]);

        $this->assertSame([101374607, self::EMPTY_USER, 783732906], array_keys($res['participants']));
        $this->assertSame(['id' => self::EMPTY_USER, 'type' => 'user'], $res['participants'][self::EMPTY_USER]['user']);
        $this->assertSame(['id' => self::EMPTY_USER, 'type' => 'user'], $res['participants'][783732906]['kicked_by']);
        $this->assertSame('User 101374607', $res['participants'][101374607]['user']['first_name']);
    }
}
