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

use danog\MadelineProto\APIWrapper;
use danog\MadelineProto\EventHandler\Media\Document;
use danog\MadelineProto\Magic;
use danog\MadelineProto\MTProto;
use danog\MadelineProto\MTProtoTools\AuthKeyHandler;
use danog\MadelineProto\SessionPaths;
use danog\MadelineProto\Settings\TLSchema;
use danog\MadelineProto\Tgcalls\PrivateCallController;
use danog\MadelineProto\TL\TL;
use danog\MadelineProto\TL\Types\Bytes;
use danog\MadelineProto\Tools;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * The types of the values received from Telegram, which strict types and strict comparisons depend on: bytes are
 * {@see Bytes} objects, the key fingerprints of chats and calls are 8 raw bytes, the ones of files are integers.
 *
 * @internal
 */
final class DeserializedTypesTest extends TestCase
{
    /** The one of Telegram. */
    private const PRIME = 'c71caeb9c6b1c9048e6c522f70f13f73980d40238e3e21c14934d037563d930f'
        .'48198a0aa7c14058229493d22530f4dbfa336f6e0ac925139543aed44cce7c37'
        .'20fd51f69458705ac68cd4fe6b6b13abdc9746512969328454f18faf8c595f64'
        .'2477fe96bb2a941d5bcd1d4ac8cc49880708fa9b378e3c4f3a9060bee67cf9a4'
        .'a4a695811051907e162753b56b0f6b410dba74d8a84b2a14b3144e0ef1284754'
        .'fd17ed950d5965b4b9dd46582db1178d169c6bc465b0d6ff9ca3928fef5b9ae4'
        .'e418fc15e83ebea0f87fa9ff5eed70050ded2849f47bf959d956850ce929851f'
        .'0d8115f635b105ee2e4e15d04b2454bf6f4fadf034b10403119cd8e3b92fcc5b';
    private const MEDIA = [
        '_' => 'decryptedMessageMediaDocument',
        'thumb' => '',
        'thumb_w' => 0,
        'thumb_h' => 0,
        'mime_type' => 'text/plain',
        'size' => 3,
        'key' => 'kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk',
        'iv' => 'iiiiiiiiiiiiiiiiiiiiiiiiiiiiiiii',
        'attributes' => [['_' => 'documentAttributeFilename', 'file_name' => 'a.txt']],
        'caption' => '',
        'date' => 1,
        'ttl_seconds' => 0,
        'file' => ['_' => 'encryptedFile', 'id' => 1, 'access_hash' => 2, 'size' => 3, 'dc_id' => 2, 'key_fingerprint' => -4],
    ];

    private static function api(): MTProto
    {
        $API = (new ReflectionClass(MTProto::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($API, 'wrapper'))->setValue($API, new APIWrapper(new SessionPaths(sys_get_temp_dir().'/secret-media.madeline')));
        return $API;
    }

    /**
     * As a string, the media of secret messages couldn't be created, and downloads failed with "Fingerprint mismatch!".
     */
    public function testFingerprintOfRawSecretMedia(): void
    {
        $this->assertSame(-4, self::api()->getDownloadInfo(self::MEDIA)['key_fingerprint'] ?? null);
    }

    public function testFingerprintOfSecretMedia(): void
    {
        $API = self::api();
        $media = $API->wrapMedia(self::MEDIA);
        $this->assertInstanceOf(Document::class, $media);
        $this->assertTrue($media->encrypted);
        // What downloads use
        $this->assertSame(-4, $media->getDownloadInfo()['key_fingerprint'] ?? null);
        $this->assertSame(-4, $API->getDownloadInfo($media)['key_fingerprint'] ?? null);
    }

    private static function tl(): TL
    {
        $tl = new TL(null);
        $tl->init(new TLSchema);
        return $tl;
    }

    /**
     * The prime is received as bytes: secret chats and calls couldn't be created.
     */
    public function testDhConfig(): void
    {
        Magic::start(light: false);
        $tl = self::tl();
        $p = hex2bin(self::PRIME);
        // Bytes longer than 253 bytes: 254 and their length in 3 bytes. Then g, the version, and no random bytes.
        $fields = pack('V', 3)."\xfe".substr(pack('V', 256), 0, 3).$p.pack('VV', 1, 0);
        $config = $tl->deserialize(
            $tl->getConstructors()->findByPredicate('messages.dhConfig')['id'].$fields,
            ['type' => '', 'connection' => null, 'encrypted' => true],
        );
        $API = new class($config) {
            use AuthKeyHandler;
            private array $dh_config = ['version' => 0];
            public function __construct(private readonly array $config)
            {
            }
            public function methodCallAsyncRead(string $method, array $args): array
            {
                return $this->config;
            }
        };
        $config = $API->getDhConfig();
        $this->assertSame($p, $config['p']->toBytes());
        $this->assertSame('3', $config['g']->toString());
        $this->assertSame(1, $config['version']);
    }

    /**
     * The key fingerprint of phone.confirmCall is 8 raw bytes: the digits of an integer were sent instead.
     */
    public function testRawLongs(): void
    {
        $tl = self::tl();
        $serialize = static function (mixed $fingerprint) use ($tl): string {
            $arguments = [
                'peer' => ['_' => 'inputPhoneCall', 'id' => 1, 'access_hash' => 2],
                'g_a' => 'abc',
                'key_fingerprint' => $fingerprint,
                'protocol' => PrivateCallController::CALL_PROTOCOL,
            ];
            return $tl->serializeMethod('phone.confirmCall', $arguments);
        };
        $expected = $serialize('12345678');
        $this->assertStringContainsString("\3abc12345678", $expected);
        $this->assertSame($expected, $serialize(Tools::unpackSignedLong('12345678')));
        $this->assertSame($expected, $serialize(new Bytes('12345678')));
        $this->expectExceptionMessage('A raw long (key_fingerprint) must be an integer or 8 bytes');
        $serialize('123');
    }
}
