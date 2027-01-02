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

use danog\MadelineProto\Exception;
use danog\MadelineProto\MTProto;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Expired self-destructing media is received without its photo or document: downloading it failed with
 * 'Undefined array key "photo"'.
 *
 * @internal
 */
final class UnavailableMediaTest extends TestCase
{
    private static function API(): MTProto
    {
        return (new ReflectionClass(MTProto::class))->newInstanceWithoutConstructor();
    }

    public static function unavailableMedia(): iterable
    {
        yield 'no photo' => [['_' => 'messageMediaPhoto', 'ttl_seconds' => 10], 'photo'];
        yield 'empty photo' => [['_' => 'messageMediaPhoto', 'photo' => ['_' => 'photoEmpty', 'id' => 1]], 'photo'];
        yield 'no document' => [['_' => 'messageMediaDocument', 'ttl_seconds' => 10], 'document'];
        yield 'empty document' => [['_' => 'messageMediaDocument', 'document' => ['_' => 'documentEmpty', 'id' => 1]], 'document'];
    }

    /**
     * @dataProvider unavailableMedia
     */
    public function testDownloadInfo(array $media, string $type): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("The $type has no file");
        self::API()->getDownloadInfo($media);
    }

    /**
     * @dataProvider unavailableMedia
     */
    public function testBotAPI(array $media): void
    {
        self::assertSame([], self::API()->MTProtoToBotAPI($media));
    }

    /**
     * @dataProvider unavailableMedia
     */
    public function testWrapMedia(array $media): void
    {
        self::assertNull(self::API()->wrapMedia($media));
    }
}
