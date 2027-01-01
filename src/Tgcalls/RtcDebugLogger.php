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

namespace danog\MadelineProto\Tgcalls;

use danog\MadelineProto\Logger;
use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;

/**
 * Forwards php-rtc's PSR debug output (DTLS, SRTP, SCTP and RTP routing diagnostics) into a call's
 * log at VERBOSE level, when the `MP_RTC_DEBUG=1` environment variable asks for it.
 *
 * The PSR-3 context is kept: php-rtc puts the reason of a failure there (for example the DTLS
 * handshake's), not in the message.
 *
 * @internal
 */
final class RtcDebugLogger extends AbstractLogger
{
    public function __construct(private readonly CallControllerInterface $call)
    {
    }

    /**
     * @param string|\Stringable $message
     */
    #[\Override]
    public function log($level, $message, array $context = []): void
    {
        $message = (string) $message;
        $extra = [];
        foreach ($context as $key => $_) {
            $placeholder = '{'.$key.'}';
            $text = self::stringify($context[$key]);
            if (\is_string($key) && str_contains($message, $placeholder)) {
                $message = str_replace($placeholder, $text, $message);
            } else {
                $extra[] = "$key: $text";
            }
        }
        if ($extra !== []) {
            $message .= ' ('.implode(', ', $extra).')';
        }
        $level = \is_string($level) || $level instanceof Stringable ? (string) $level : get_debug_type($level);
        $this->call->log("[rtc $level] $message", Logger::VERBOSE);
    }

    private static function stringify(mixed $value): string
    {
        if ($value instanceof Throwable) {
            return $value::class.': '.$value->getMessage();
        }
        if (\is_string($value) || $value instanceof Stringable) {
            return (string) $value;
        }
        if ($value === null || \is_scalar($value)) {
            return var_export($value, true);
        }
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: get_debug_type($value);
    }
}
