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

namespace danog\MadelineProto\Test;

use Amp\ByteStream\ReadableBuffer;
use Amp\Cancellation;
use danog\DialogId\DialogId;
use danog\MadelineProto\APIWrapper;
use danog\MadelineProto\EventHandler\Media\Document;
use danog\MadelineProto\EventHandler\Message;
use danog\MadelineProto\EventHandler\Message\Entities\Bold;
use danog\MadelineProto\EventHandler\Message\Entities\CustomEmoji;
use danog\MadelineProto\EventHandler\Message\SecretMessage;
use danog\MadelineProto\MTProto;
use danog\MadelineProto\MTProtoTools\FilesAbstraction;
use danog\MadelineProto\ParseMode;
use danog\MadelineProto\SecretChats\SecretChat;
use danog\MadelineProto\SecretChats\SecretChatController;
use danog\MadelineProto\SessionPaths;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * Official clients send secret media with an empty message, the caption in the media and its entities in the
 * message: like TDLib, the text of a secret message is its message followed by the media caption.
 *
 * @internal
 */
final class SecretMessageCaptionTest extends TestCase
{
    private const CHAT_ID = 5;

    private static function makeApi(): MTProto
    {
        $API = (new ReflectionClass(MTProto::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($API, 'wrapper'))->setValue($API, new APIWrapper(new SessionPaths(sys_get_temp_dir().'/caption.madeline')));
        $controller = (new ReflectionClass(SecretChatController::class))->newInstanceWithoutConstructor();
        $chat = (new ReflectionClass(SecretChat::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($chat, 'chatId'))->setValue($chat, DialogId::fromSecretChatId(self::CHAT_ID));
        (new ReflectionProperty($chat, 'otherID'))->setValue($chat, 101374607);
        (new ReflectionProperty($controller, 'public'))->setValue($controller, $chat);
        $API->secretChats[self::CHAT_ID] = $controller;
        return $API;
    }

    /**
     * @param list<array<string, mixed>> $entities
     */
    private static function message(string $message, string $caption, array $entities = [['_' => 'messageEntityBold', 'offset' => 0, 'length' => 4]]): SecretMessage
    {
        return new SecretMessage(self::makeApi(), [
            '_' => 'encryptedMessage',
            'chat_id' => self::CHAT_ID,
            'decrypted_message' => [
                '_' => 'decryptedMessage',
                'chat_id' => self::CHAT_ID,
                'random_id' => 1,
                'date' => 1,
                'ttl' => 0,
                'message' => $message,
                'entities' => $entities,
                'media' => [
                    '_' => 'decryptedMessageMediaDocument',
                    'thumb' => '',
                    'thumb_w' => 0,
                    'thumb_h' => 0,
                    'mime_type' => 'text/plain',
                    'size' => 3,
                    'key' => str_repeat('k', 32),
                    'iv' => str_repeat('i', 32),
                    'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => 'a.txt']],
                    'caption' => $caption,
                    'date' => 1,
                    'ttl_seconds' => 0,
                    'file' => ['_' => 'encryptedFile', 'id' => 1, 'access_hash' => 2, 'size' => 3, 'dc_id' => 2, 'key_fingerprint' => 4],
                ],
            ],
        ], [], false);
    }

    /**
     * Build a sender harness using FilesAbstraction without BotAPI (like Ipc\Client).
     *
     * @return array{method: string, params: array<string, mixed>, message: SecretMessage}
     */
    private static function sendSecretDocument(string $caption, ParseMode $parseMode): array
    {
        $API = self::makeApi();
        $sender = new class($API, self::CHAT_ID) {
            use FilesAbstraction;

            public string $capturedMethod = '';

            /** @var array<string, mixed> */
            public array $capturedParams = [];

            public function __construct(private readonly MTProto $API, private readonly int $chatId)
            {
            }

            public function getId(int|string $peer): int
            {
                return (int) $peer;
            }

            /** @return array<string, mixed> */
            public function uploadEncrypted(mixed $file, string $fileName, ?callable $callback, ?Cancellation $cancellation): array
            {
                return [
                    '_' => 'inputEncryptedFileUploaded',
                    'id' => 1,
                    'parts' => 1,
                    'md5_checksum' => '',
                    'key_fingerprint' => 4,
                    'key' => str_repeat('k', 32),
                    'iv' => str_repeat('i', 32),
                    'size' => 3,
                ];
            }

            /**
             * @param array<string, mixed> $params
             *
             * @return array<string, mixed>
             */
            public function methodCallAsyncRead(string $method, array $params): array
            {
                $this->capturedMethod = $method;
                $this->capturedParams = $params;
                $decrypted = $params['message'];
                $decrypted['chat_id'] = $this->chatId;
                $decrypted['random_id'] = 1;
                $decrypted['date'] = 1;
                $decrypted['ttl'] ??= 0;
                $decrypted['media']['date'] = 1;
                $decrypted['media']['ttl_seconds'] = $decrypted['ttl'];
                $decrypted['media']['file'] = ['_' => 'encryptedFile', 'id' => 1, 'access_hash' => 2, 'size' => 3, 'dc_id' => 2, 'key_fingerprint' => 4];
                return [
                    '_' => 'encryptedMessage',
                    'chat_id' => $this->chatId,
                    'decrypted_message' => $decrypted,
                ];
            }

            /**
             * @param array<string, mixed> $result
             *
             * @return array<string, mixed>
             */
            public function extractMessage(array $result): array
            {
                return $result;
            }

            /** @param array<string, mixed> $message */
            public function wrapMessage(array $message): Message
            {
                return new SecretMessage($this->API, $message, [], false);
            }
        };

        $res = $sender->sendMediaInternal(
            type: Document::class,
            peer: DialogId::fromSecretChatId(self::CHAT_ID),
            mimeType: 'text/plain',
            file: new ReadableBuffer('abc'),
            thumb: null,
            attributesOrig: [],
            caption: $caption,
            parseMode: $parseMode,
            callback: null,
            fileName: 'a.txt',
            ttl: 0,
            spoiler: false,
            replyToMsgId: null,
            topMsgId: null,
            replyMarkup: null,
            sendAs: null,
            scheduleDate: null,
            silent: false,
            noForwards: false,
            background: false,
            clearDraft: false,
            updateStickersetsOrder: false,
            forceResend: false,
            cancellation: null,
            uploadOnly: false,
        );
        self::assertInstanceOf(SecretMessage::class, $res);

        return [
            'method' => $sender->capturedMethod,
            'params' => $sender->capturedParams,
            'message' => $res,
        ];
    }

    public function testCaptionOnly(): void
    {
        $message = self::message('', 'bold text');
        $this->assertSame('bold text', $message->message);
        $this->assertEquals([new Bold(0, 4)], $message->entities);
    }

    public function testMessageAndCaption(): void
    {
        $this->assertSame("text\n\ncaption", self::message('text', 'caption')->message);
        $this->assertSame('text', self::message('text', '')->message);
    }

    public function testSendMediaHtmlCaption(): void
    {
        $sent = self::sendSecretDocument('<emoji id="5368324170671202286">👍</emoji> Hey <b>there</b>', ParseMode::HTML);
        $this->assertSame('messages.sendEncryptedFile', $sent['method']);

        $decrypted = $sent['params']['message'];
        $this->assertSame('', $decrypted['message']);
        $this->assertArrayNotHasKey('parse_mode', $decrypted);
        $this->assertSame('👍 Hey there', $decrypted['media']['caption']);
        $this->assertEquals([
            new CustomEmoji(0, 2, 5368324170671202286),
            new Bold(7, 5),
        ], $decrypted['entities']);

        $this->assertSame('👍 Hey there', $sent['message']->message);
        $this->assertEquals([
            new CustomEmoji(0, 2, 5368324170671202286),
            new Bold(7, 5),
        ], $sent['message']->entities);
    }

    public function testSendMediaMarkdownCaption(): void
    {
        $sent = self::sendSecretDocument('Hey *there*', ParseMode::MARKDOWN);
        $decrypted = $sent['params']['message'];

        $this->assertSame('', $decrypted['message']);
        $this->assertSame('Hey there', $decrypted['media']['caption']);
        $this->assertEquals([new Bold(4, 5)], $decrypted['entities']);
        $this->assertSame('Hey there', $sent['message']->message);
        $this->assertEquals([new Bold(4, 5)], $sent['message']->entities);
    }

    public function testSendMediaPlainCaption(): void
    {
        $sent = self::sendSecretDocument('<b>literal</b>', ParseMode::TEXT);
        $decrypted = $sent['params']['message'];

        $this->assertSame('', $decrypted['message']);
        $this->assertSame('<b>literal</b>', $decrypted['media']['caption']);
        $this->assertNull($decrypted['entities']);
        $this->assertSame('<b>literal</b>', $sent['message']->message);
        $this->assertSame([], $sent['message']->entities);
    }
}
