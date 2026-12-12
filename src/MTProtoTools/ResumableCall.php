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

namespace danog\MadelineProto\MTProtoTools;

/**
 * A call interrupted by a restart, saved to be made again.
 *
 * @internal
 */
final class ResumableCall
{
    /**
     * @param 'method'|'sendMedia' $kind Either an API method, or a call to sendMedia().
     * @param string               $args The arguments, serialized when the call is made, before its streams are read.
     * @param int                  $time Unix time of the last time it was seen running.
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $method,
        public readonly string $args,
        public int $time,
    ) {
    }

    /**
     * Convert a call saved by MadelineProto 8.23 and older.
     *
     * @param array{kind: 'method'|'sendMedia', method: string, args: string, time: int} $call
     */
    public static function fromArray(array $call): self
    {
        return new self($call['kind'], $call['method'], $call['args'], $call['time']);
    }
}
