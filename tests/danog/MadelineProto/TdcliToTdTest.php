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

use danog\MadelineProto\MTProto;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * tdcliToTd() returns the scalars it reaches as they are (it was declared to return an array, so any object with a
 * scalar field threw a TypeError), and converts the objects nested under any key, not only under the keys it renames.
 * tdToTdcli() had the same TypeError.
 */
final class TdcliToTdTest extends TestCase
{
    public function testConvertsNestedObjectsAndKeepsScalars(): void
    {
        $api = (new ReflectionClass(MTProto::class))->newInstanceWithoutConstructor();

        $params = [
            'ID' => 'message',
            'text_' => 'hi',
            'list' => [1, ['ID' => 'X', 'a_' => 2]],
            'obj_' => ['ID' => 'Y', 'b' => 3],
        ];
        $this->assertSame(
            ['list' => [1, ['a' => 2, '_' => 'x']], 'text' => 'hi', 'obj' => ['b' => 3, '_' => 'y'], '_' => 'message'],
            $api->tdcliToTd($params),
        );

        $list = [['ID' => 'Z'], 's'];
        $api->tdcliToTd($list);
        $this->assertSame([['_' => 'z'], 's'], $list);

        $scalar = 'plain';
        $this->assertSame('plain', $api->tdcliToTd($scalar));
    }

    public function testTdToTdcliKeepsScalars(): void
    {
        $api = (new ReflectionClass(MTProto::class))->newInstanceWithoutConstructor();

        $this->assertSame(
            ['ID' => 'Message', 'text_' => 'hi', 'list_' => [1, ['ID' => 'X', 'a_' => 2]], 'done_' => 'x'],
            $api->tdToTdcli(['_' => 'message', 'text' => 'hi', 'list' => [1, ['_' => 'x', 'a' => 2]], 'done_' => 'x']),
        );
        $this->assertSame(3, $api->tdToTdcli(3));
    }
}
