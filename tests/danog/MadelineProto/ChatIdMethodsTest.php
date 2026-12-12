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

use danog\MadelineProto\Connection;
use danog\MadelineProto\Settings\TLSchema;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

/**
 * Every method taking the MTProto ID of a basic group as `chat_id:long` gets it converted from the other kinds of
 * peers (Connection::methodAbstractions()): messages.deleteChat, missing from the list, sent bot API IDs as is.
 *
 * @internal
 */
final class ChatIdMethodsTest extends TestCase
{
    public function testEveryChatIdMethodIsConverted(): void
    {
        $schema = file_get_contents((new TLSchema())->getAPISchema());
        $this->assertIsString($schema);
        [, $functions] = explode('---functions---', $schema, 2);
        preg_match_all('/^([a-zA-Z0-9_.]+)#[0-9a-f]+ [^=]*\bchat_id:long\b/m', $functions, $matches);
        $expected = $matches[1];
        sort($expected);
        $this->assertContains('messages.deleteChat', $expected);

        $actual = (new ReflectionClassConstant(Connection::class, 'CHAT_ID_METHODS'))->getValue();
        sort($actual);
        $this->assertSame($expected, $actual);
    }
}
