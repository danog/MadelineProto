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
 * @copyright 2016-2025 Daniil Gentili <daniil@daniil.it>
 * @license   https://opensource.org/licenses/AGPL-3.0 AGPLv3
 * @link https://docs.madelineproto.xyz MadelineProto documentation
 */

namespace danog\MadelineProto\Test;

use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Sync\LocalMutex;
use danog\MadelineProto\MTProto;
use danog\MadelineProto\SecretChats\SecretChat;
use danog\MadelineProto\SecretChats\SecretChatController;
use danog\MadelineProto\SecurityException;
use danog\MadelineProto\TL\TLInterface;
use DG\BypassFinals;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * A message whose send was cancelled after it got its sequence number (or timed out before being sent) leaves a
 * gap the peer asks to fill with decryptedMessageActionResend: the stored message is sent again as it is.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class SecretChatResendTest extends TestCase
{
    /** @var list<array{string, array}> */
    private array $calls = [];
    /** @var list<int> */
    private array $discarded = [];

    private function chat(): SecretChatController
    {
        BypassFinals::enable();
        $tl = $this->createMock(TLInterface::class);
        $tl->method('serializeObject')->willReturn(str_repeat('b', 64));
        $api = $this->getMockBuilder(MTProto::class)->disableOriginalConstructor()
            ->onlyMethods(['getTL', '__destruct', 'logger', 'methodCallAsyncRead', 'discardSecretChat'])->getMock();
        $api->method('discardSecretChat')->willReturnCallback(function (int $id): void {
            $this->discarded[] = $id;
        });
        $api->method('getTL')->willReturn($tl);
        $api->method('methodCallAsyncRead')->willReturnCallback(function (string $method, array $args): array {
            $this->calls[] = [$method, $args];
            return [];
        });
        $public = (new ReflectionClass(SecretChat::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(SecretChat::class, 'creator'))->setValue($public, true);
        $reflection = new ReflectionClass(SecretChatController::class);
        $chat = $reflection->newInstanceWithoutConstructor();
        foreach ([
            'API' => $api, 'public' => $public, 'id' => 123,
            'key' => ['auth_key' => random_bytes(256), 'fingerprint' => random_bytes(8)],
            'inputChat' => ['_' => 'inputEncryptedChat', 'chat_id' => 123, 'access_hash' => 1],
            'remoteLayer' => 73, 'mtproto' => 2, 'updated' => time(),
            'in_seq_no_base' => 0, 'out_seq_no_base' => 1,
            'outgoing' => [], 'randomIdMap' => [], 'encryptMutex' => new LocalMutex,
        ] as $property => $value) {
            $reflection->getProperty($property)->setValue($chat, $value);
        }
        return $chat;
    }

    private static function encrypt(SecretChatController $chat, string $text, mixed $cancellation = null): array
    {
        $sent = new DeferredFuture;
        $body = $chat->encryptSecretMessage([
            'method' => 'messages.sendEncrypted',
            'message' => ['_' => 'decryptedMessage', 'message' => $text],
            'cancellation' => $cancellation,
        ], $sent->getFuture());
        $sent->complete();
        return $body;
    }

    /** The action the peer sends, with the sequence numbers as they are on the wire (out_seq_no_base is 1). */
    private static function resend(SecretChatController $chat, int $start, int $end): void
    {
        $action = ['_' => 'decryptedMessageActionResend', 'start_seq_no' => $start * 2 + 1, 'end_seq_no' => $end * 2 + 1];
        (new ReflectionClass(SecretChatController::class))->getMethod('handleResend')->invokeArgs($chat, [&$action]);
    }

    public function testACancelledMessageIsResentAsItWasEncrypted(): void
    {
        $chat = $this->chat();
        $cancelled = new DeferredCancellation;
        $cancelled->cancel();
        $first = self::encrypt($chat, 'cancelled before it was sent', $cancelled->getCancellation());
        $second = self::encrypt($chat, 'sent');

        self::resend($chat, 0, 1);

        unset($first['cancellation'], $second['cancellation']);
        self::assertSame([['messages.sendEncrypted', $first], ['messages.sendEncrypted', $second]], $this->calls);
        // The same ciphertext: encrypting it again would take a new sequence number.
        self::assertSame(0, $this->calls[0][1]['seq']);
        self::assertSame(1, $this->calls[1][1]['seq']);
    }

    public static function invalidRanges(): iterable
    {
        yield 'a message never sent' => [0, 1];
        yield 'an inverted range' => [0, -1];
        yield 'a negative start' => [-1, 0];
    }

    /**
     * Like the other violations of the protocol by the peer, the chat is discarded.
     *
     * @dataProvider invalidRanges
     */
    public function testAnInvalidResendRequestDiscardsTheChat(int $start, int $end): void
    {
        $chat = $this->chat();
        self::encrypt($chat, 'sent');

        try {
            self::resend($chat, $start, $end);
            self::fail('No exception');
        } catch (SecurityException) {
        }
        self::assertSame([], $this->calls);
        self::assertSame([123], $this->discarded);
    }
}
