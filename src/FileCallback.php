<?php

declare(strict_types=1);

/**
 * FileCallback module.
 *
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

namespace danog\MadelineProto;

/**
 * File callback interface.
 *
 * @template TT
 *
 * @implements FileCallbackInterface<TT>
 */
final class FileCallback implements FileCallbackInterface
{
    /**
     * Callback.
     *
     * @var callable(float, float, float)
     */
    public readonly mixed $callback;
    /**
     * Construct file callback.
     *
     * @param TT                            $file     File to download/upload
     * @param callable(float, float, float) $callback Callback
     *
     * @psalm-mutation-free
     */
    public function __construct(public readonly mixed $file, callable $callback)
    {
        $this->callback = $callback;
    }
    /**
     * Another file, with the progress callback of a file callback.
     *
     * @internal
     *
     * @template T
     *
     * @param T $file
     *
     * @return self<T>
     *
     * @psalm-mutation-free
     */
    public static function replaceFile(FileCallbackInterface $original, mixed $file): self
    {
        /**
         * An object of the application, not a function name sent by Telegram, whose data is only deserialized to
         * scalars, arrays and Bytes.
         *
         * @psalm-taint-escape callable
         */
        $callback = $original;
        return new self($file, $callback);
    }
    /**
     * Get file.
     *
     * @return TT
     */
    #[\Override]
    public function getFile(): mixed
    {
        return $this->file;
    }
    #[\Override]
    public function __invoke(float $percent, float $speed, float $time): void
    {
        $callback = $this->callback;
        $callback($percent, $speed, $time);
    }
}
