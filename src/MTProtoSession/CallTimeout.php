<?php

declare(strict_types=1);

/**
 * Extendable timeout of a method call.
 *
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

namespace danog\MadelineProto\MTProtoSession;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\ForbidCloning;
use Amp\ForbidSerialization;
use Amp\TimeoutException;
use Revolt\EventLoop;

/**
 * Timeout of a method call, that can be extended while the call deliberately waits (i.e. for a FLOOD_WAIT).
 *
 * Otherwise behaves like Amp\TimeoutCancellation: the timer is unreferenced, and nothing is cancelled
 * if this object is destroyed before the timeout expires.
 *
 * @internal
 */
final class CallTimeout implements Cancellation
{
    use ForbidCloning;
    use ForbidSerialization;

    private readonly DeferredCancellation $deferred;
    private string $watcher;
    private float $deadline;

    public function __construct(float $timeout, private readonly string $message)
    {
        $this->deferred = new DeferredCancellation;
        $this->deadline = (float) hrtime(true) / 1e9 + $timeout;
        $this->watcher = $this->schedule($timeout);
    }

    private function schedule(float $timeout): string
    {
        $deferred = $this->deferred;
        $message = $this->message;
        return EventLoop::unreference(EventLoop::delay(
            $timeout,
            static fn () => $deferred->cancel(new TimeoutException($message)),
        ));
    }

    /**
     * Postpone the timeout by the specified number of seconds, if it hasn't expired yet.
     */
    public function extend(float $seconds): void
    {
        if ($this->deferred->isCancelled()) {
            return;
        }
        EventLoop::cancel($this->watcher);
        $this->deadline += $seconds;
        $this->watcher = $this->schedule(max(0.0, $this->deadline - (float) hrtime(true) / 1e9));
    }

    public function __destruct()
    {
        EventLoop::cancel($this->watcher);
    }

    #[\Override]
    public function subscribe(\Closure $callback): string
    {
        return $this->deferred->getCancellation()->subscribe(static function (CancelledException $e) use ($callback): void {
            // DeferredCancellation also cancels, without a previous exception, when it's destroyed.
            if ($e->getPrevious() !== null) {
                $callback($e);
            }
        });
    }

    #[\Override]
    public function unsubscribe(string $id): void
    {
        $this->deferred->getCancellation()->unsubscribe($id);
    }

    #[\Override]
    public function isRequested(): bool
    {
        return $this->deferred->isCancelled();
    }

    #[\Override]
    public function throwIfRequested(): void
    {
        $this->deferred->getCancellation()->throwIfRequested();
    }
}
