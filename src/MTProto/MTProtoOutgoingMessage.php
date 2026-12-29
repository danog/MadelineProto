<?php

declare(strict_types=1);

/**
 * Outgoing message.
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

namespace danog\MadelineProto\MTProto;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\Future;
use Closure;
use danog\MadelineProto\Connection;
use danog\MadelineProto\Exception;
use danog\MadelineProto\Logger;
use danog\MadelineProto\MTProtoSession\CallTimeout;
use danog\MadelineProto\RPCErrorException;
use Revolt\EventLoop;
use Throwable;

use function Amp\async;
use function time;

/**
 * Outgoing message.
 *
 * @internal
 */
class MTProtoOutgoingMessage extends MTProtoMessage
{
    public self|LinkedList $next;
    public self|LinkedList $prev;
    protected ?Container $container = null;

    /**
     * The message was created.
     */
    private const STATE_PENDING = 0;
    /**
     * The message was sent.
     */
    private const STATE_SENT = 1;
    /**
     * The message was acked.
     */
    private const STATE_ACKED = 2;
    /**
     * We got a reply to the message.
     */
    private const STATE_REPLIED = self::STATE_ACKED | 4;

    /**
     * State of message.
     *
     * @var self::STATE_*
     */
    private int $state = self::STATE_PENDING;

    /**
     * Send deferred.
     *
     * @var ?DeferredFuture<null>
     */
    private ?DeferredFuture $sendDeferred = null;

    /**
     * Serialized body.
     */
    private ?string $serializedBody = null;

    /**
     * When was this message sent.
     */
    private ?int $sent = null;

    /**
     * Number of times this message was sent.
     */
    private int $tries = 0;

    private ?string $checkTimer = null;
    /**
     * The socket whose room in the file window of its DC this file request holds until it is answered (see
     * DataCenterConnection::waitGetFileConnection()), and whether it was written already.
     */
    private ?Connection $fileRoom = null;
    private bool $fileRoomWritten = false;
    private readonly ?string $cancelSubscription;

    /**
     * Whether its file references were already refreshed once: a second FILE_REFERENCE_* error is not retried.
     */
    public bool $refreshedFileReferences = false;
    /**
     * The file references sent by the last serialization, by FileId key.
     *
     * @var array<string, string>
     */
    public array $sentFileReferences = [];

    /**
     * Seconds to wait before resending the message after the next server-side error.
     */
    private float $serverErrorDelay = 1.0;
    /**
     * Seconds waited so far before resends after server-side errors.
     */
    private float $serverErrorWait = 0.0;

    /**
     * Create outgoing message.
     *
     * @param array $body        Body
     * @param string                  $constructor Constructor name
     * @param string                  $type        Constructor type
     * @param boolean                 $isMethod    Is this a method?
     * @param boolean                 $unencrypted Is this an unencrypted message?
     */
    public function __construct(
        public Connection $connection,
        private ?array $body,
        public readonly string $constructor,
        public readonly string $type,
        public readonly bool $isMethod,
        public readonly bool $unencrypted,
        public ?SpecialMethodType $specialMethodType,
        public readonly ?Cancellation $cancellation,
        public readonly ?string $subtype = null,
        /**
         * Custom flood wait limit for this message.
         */
        public readonly ?int $floodWaitLimit = null,
        public readonly ?int $takeoutId = null,
        public readonly ?string $businessConnectionId = null,
        private ?DeferredFuture $resultDeferred = null,
        /**
         * Whether the body embeds the message ID and session ID it is sent with (auth.bindTempAuthKey):
         * it can't be sent again with another message ID or in another session.
         */
        public readonly bool $sessionBound = false,
        /**
         * The timeout of the call in seconds, if any: resends after server-side errors stop at half of it.
         */
        public readonly ?float $timeout = null,
        /**
         * The running timeout of the call, if any: postponed by the FLOOD_WAITs waited out.
         */
        public readonly ?CallTimeout $callTimeout = null,
    ) {
        parent::__construct(!isset(MTProtoMessage::NOT_CONTENT_RELATED[$constructor]));

        $weak = \WeakReference::create($this);
        $this->cancelSubscription = $cancellation?->subscribe(static function (CancelledException $e) use ($weak): void {
            $self = $weak->get();
            if ($self == null || $self->hasReply()) {
                return;
            }
            if (!$self->wasSent()) {
                $self->reply(static fn (): never => throw $e);
                return;
            }
            $self->reply(static fn (): never => throw $e);

            $self->connection->requestResponse?->inc([
                'method' => $self->constructor,
                'error_message' => 'Request Timeout',
                'error_code' => '408',
            ]);

            if ($self->hasMsgId() && $self->constructor !== 'rpc_drop_answer') {
                $self->connection->API->logger("Cancelling $self...");
                try {
                    $self->connection->API->logger($self->connection->methodCallAsyncRead(
                        'rpc_drop_answer',
                        ['req_msg_id' => $self->getMsgId()]
                    ));
                } catch (CancelledException) {
                }
            }
        });
    }

    /**
     * @psalm-mutation-free
     */
    #[\Override]
    public function __debugInfo(): array
    {
        if (!isset($this->next)) {
            $next = null;
        } elseif ($this->next instanceof MTProtoOutgoingMessage) {
            $next = $this->next;
        } else {
            $next = 'head|tail';
        }
        if (!isset($this->prev)) {
            $prev = null;
        } elseif ($this->prev instanceof MTProtoOutgoingMessage) {
            $prev = $this->prev;
        } else {
            $prev = 'head|tail';
        }
        return [(string) $this, 'objId' => spl_object_id($this), 'prev' => $prev, 'next' => $next];
    }

    /**
     * Signal that we're trying to send the message.
     */
    public function trySend(): void
    {
        if (!isset($this->sendDeferred)) {
            $this->sendDeferred = new DeferredFuture;
        }
        $this->tries++;
    }
    /**
     * Hold the room of this file request in the file window of the DC of $connection until it is answered.
     */
    public function holdFileRoom(Connection $connection): void
    {
        $this->fileRoom = $connection;
    }
    /**
     * Move the room this file request holds to $connection, which it is sent on now (instead of the socket it got room
     * on: a socket closed for good, or replaced by a reconnection of the whole DC).
     *
     * Left on the previous socket, it was counted on a socket no longer of the DC, letting more requests in than the
     * file window of the DC while it is in flight.
     */
    public function moveFileRoom(Connection $connection): void
    {
        $room = $this->fileRoom;
        if ($room === null || $room === $connection) {
            return;
        }
        $shared = $room->getShared();
        if ($shared === $connection->getShared()) {
            $room->fileRequests--;
            $connection->fileRequests++;
            $this->fileRoom = $connection;
            return;
        }
        // Sent to another DC: the room was in the window of the previous one.
        $this->fileRoom = null;
        if (!$this->fileRoomWritten) {
            $shared->fileRequestSent();
        }
        $shared->fileRequestDone($room, false);
    }
    /**
     * Signal that the message was sent.
     */
    public function sent(bool $pending = true): void
    {
        if ($this->fileRoom !== null && !$this->fileRoomWritten) {
            $this->fileRoomWritten = true;
            $this->fileRoom->getShared()->fileRequestSent();
        }
        if ($pending) {
            if ($this->unencrypted) {
                $this->connection->unencrypted_new_outgoing[$this->getMsgId()] = $this;
            } else {
                $this->connection->new_outgoing[$this->getMsgId()] = $this;
            }
        }
        if ($this->sent === null && $this->isMethod) {
            $this->connection->inFlightGauge?->inc([
                'method' => $this->constructor,
            ]);
        }
        $this->state |= self::STATE_SENT;
        if (!$this instanceof Container) {
            $this->unlink();
        }
        $this->sent = hrtime(true);
        if ($this->contentRelated && $pending) {
            $self = \WeakReference::create($this);
            $this->checkTimer = EventLoop::delay(
                $this->connection->API->getSettings()->getConnection()->getTimeout(),
                static function () use ($self): void {
                    $self->get()?->check();
                }
            );
        }
        if (isset($this->sendDeferred)) {
            $sendDeferred = $this->sendDeferred;
            $this->sendDeferred = null;
            $sendDeferred->complete();
        }
    }
    public function unlink(): void
    {
        if (isset($this->next)) {
            $this->next->prev = $this->prev;
            $this->prev->next = $this->next;
            unset($this->next, $this->prev);

            if ($this->unencrypted) {
                unset($this->connection->unencryptedPendingOutgoing->check_queue[$this]);
            } elseif ($this->specialMethodType === SpecialMethodType::UNAUTHED_METHOD) {
                unset($this->connection->uninitedPendingOutgoing->check_queue[$this]);
            } else {
                unset($this->connection->mainPendingOutgoing->check_queue[$this]);
            }
            $this->connection->pendingOutgoingGauge?->dec();
        }
        if ($this->checkTimer !== null) {
            EventLoop::cancel($this->checkTimer);
            $this->checkTimer = null;
        }
    }
    /**
     * Prepare the message to be sent again with a new message ID (in a new session, or on another connection).
     *
     * A session-bound message can't be: it fails instead, so that its caller builds it again.
     *
     * @return bool Whether the message can be sent again.
     */
    public function resetForResend(): bool
    {
        if ($this->sessionBound) {
            $constructor = $this->constructor;
            $this->reply(static fn (): Exception => new Exception("$constructor can't be sent again with a new message ID"));
            return false;
        }
        $this->setMsgId(null);
        $this->setSeqNo(null);
        $this->container = null;
        return true;
    }
    private function check(): void
    {
        if ($this->state & self::STATE_REPLIED) {
            return;
        }
        $shared = $this->connection->getShared();
        $settings = $shared->getSettings();
        $timeout = $settings->getTimeout();
        $self = \WeakReference::create($this);
        $this->checkTimer = EventLoop::delay(
            $timeout,
            static function () use ($self): void {
                $self->get()?->check();
            }
        );
        $this->requestState();
    }
    /**
     * Ask the server for the state of this message with the next msgs_state_req.
     */
    public function requestState(): void
    {
        if ($this->state & self::STATE_REPLIED || $this->msgId === null) {
            return;
        }
        if ($this->unencrypted) {
            $this->connection->unencryptedPendingOutgoing->check_queue[$this] = true;
        } elseif ($this->specialMethodType === SpecialMethodType::UNAUTHED_METHOD) {
            $this->connection->uninitedPendingOutgoing->check_queue[$this] = true;
        } else {
            $this->connection->mainPendingOutgoing->check_queue[$this] = true;
        }
        $this->connection->flush(true);
    }
    /**
     * Set reply to message.
     *
     * @param mixed|(callable(): Throwable) $result
     */
    public function reply($result): void
    {
        if ($this->state & self::STATE_REPLIED) {
            //throw new Exception("Trying to double reply to message $this!");
            // It can happen, no big deal
            return;
        }
        $this->sent(false);
        if ($this->checkTimer !== null) {
            EventLoop::cancel($this->checkTimer);
            $this->checkTimer = null;
        }

        if ($this->isMethod) {
            $this->connection->inFlightGauge?->dec([
                'method' => $this->constructor,
            ]);
            if (!\is_callable($result)) {
                $this->connection->requestLatencies?->observe(
                    hrtime(true) - $this->sent,
                    ['method' => $this->constructor]
                );
            }
        }
        if ($this->msgId !== null) {
            if ($this->unencrypted) {
                unset($this->connection->unencrypted_new_outgoing[$this->msgId]);
            } else {
                unset($this->connection->new_outgoing[$this->msgId]);
            }
        }
        if ($this->container !== null) {
            if ($this->unencrypted) {
                unset($this->connection->unencrypted_new_outgoing[$this->container->msgId]);
            } else {
                unset($this->connection->new_outgoing[$this->container->msgId]);
            }
        }

        $this->serializedBody = null;
        $this->body = null;

        $this->state |= self::STATE_REPLIED;
        if ($this->fileRoom !== null) {
            $room = $this->fileRoom;
            $this->fileRoom = null;
            // Errors (FLOOD_WAITs included) are closures returning the exception.
            $room->getShared()->fileRequestDone($room, !$result instanceof Closure);
        }
        $this->cancellation?->unsubscribe($this->cancelSubscription);
        if ($this->resultDeferred) { // Sometimes can get an RPC error for constructors
            $promise = $this->resultDeferred;
            $this->resultDeferred = null;
            EventLoop::queue($promise->complete(...), $result);
        }
    }

    /**
     * ACK message.
     */
    public function ack(): void
    {
        $this->state |= self::STATE_ACKED;
        if (!$this->resultDeferred) {
            $this->reply(null);
        }
    }

    /**
     * Get message body.
     */
    public function getBody()
    {
        return $this->body;
    }

    /**
     * Get message body or empty array.
     *
     * @psalm-mutation-free
     */
    public function getBodyOrEmpty(): array
    {
        return (array) $this->body;
    }
    /**
     * Check if we have a body.
     *
     * @psalm-mutation-free
     */
    public function hasBody(): bool
    {
        return $this->body !== null;
    }

    /**
     * Get serialized body.
     */
    public function getSerializedBody(): ?string
    {
        return $this->serializedBody;
    }
    /**
     * Check if we have a serialized body.
     *
     * @psalm-mutation-free
     */
    public function hasSerializedBody(): bool
    {
        return $this->serializedBody !== null;
    }

    /**
     * Get number of times this message was sent.
     */
    public function getTries(): int
    {
        return $this->tries;
    }

    /**
     * Get how long to wait before resending the message after a server-side error (500, -503), or null if it
     * shouldn't be resent anymore.
     *
     * As in TDLib, the delay doubles from 1 second after each error. The waits add up to at most half of the timeout of
     * the call: a call the server always fails then gets the error, instead of being resent until it times out.
     */
    public function getServerErrorDelay(): ?float
    {
        $delay = $this->serverErrorDelay;
        if ($this->timeout !== null && $this->serverErrorWait + $delay > $this->timeout / 2) {
            return null;
        }
        $this->serverErrorWait += $delay;
        $this->serverErrorDelay = min($delay * 2, 60.0);
        return $delay;
    }

    /**
     * Set serialized body.
     *
     * @param string $serializedBody Serialized body.
     * @param ?array $sentBody       The arguments as serialized, with the values sent (see TL::serializeMethod):
     *                               they replace the ones passed, for the handlers of the response.
     *
     * @psalm-external-mutation-free
     */
    public function setSerializedBody(string $serializedBody, ?array $sentBody = null): self
    {
        $this->serializedBody = $serializedBody;
        // Unless replied to (cancelled) while serializing, which freed the body.
        if ($sentBody !== null && $this->body !== null) {
            $this->body = $sentBody;
        }

        return $this;
    }

    /**
     * Refresh the file references of the arguments, after the call failed with a FILE_REFERENCE_* error.
     *
     * @param string $error The error
     * @param int    $code  Its code
     *
     * @return Future<?Closure(): Throwable> Resolves to null if the call can be repeated, to the error otherwise.
     */
    public function refreshReferences(string $error, int $code): Future
    {
        $this->serializedBody = null;
        // Refreshed at most once.
        $this->refreshedFileReferences = true;
        $API = $this->connection->API;
        $method = $this->constructor;

        // Never fails: methodRecall() only handles futures resolving to null or to a closure.
        return async(function () use ($API, $method, $error, $code): ?Closure {
            try {
                $body = $this->body === null
                    ? null
                    : $API->referenceDatabase?->refreshMethodCall($method, $this->body, $error, $this->sentFileReferences);
            } catch (Throwable $e) {
                $API->logger("Could not refresh the file references of $method: $e", Logger::ERROR);
                $body = null;
            }
            if ($body === null) {
                return static fn (): Throwable => RPCErrorException::make($error, $code, $method);
            }
            $this->body = $body;
            return null;
        });
    }

    /**
     * Get when was this message sent.
     */
    public function getSent(): ?int
    {
        return $this->sent;
    }

    /**
     * Check if the message was sent.
     *
     * @psalm-mutation-free
     */
    public function wasSent(): bool
    {
        return (bool) ($this->state & self::STATE_SENT);
    }
    /**
     * Check if the message has a reply.
     *
     * @psalm-mutation-free
     */
    public function hasReply(): bool
    {
        return (bool) ($this->state & self::STATE_REPLIED);
    }
    /**
     * For logging.
     *
     * @psalm-mutation-free
     */
    public function __toString(): string
    {
        if ($this->state & self::STATE_REPLIED) {
            $state = 'acked (by reply)';
        } elseif ($this->state & self::STATE_ACKED) {
            $state = 'acked';
        } elseif ($this->state & self::STATE_SENT) {
            $state = 'sent '.((hrtime(true) - $this->sent) / 1_000_000_000).' seconds ago';
        } else {
            $state = 'pending';
        }
        if ($this->msgId) {
            return "{$this->constructor} with message ID {$this->msgId} $state";
        }
        return "{$this->constructor} $state";
    }

    /**
     * Wait for message to be sent.
     *
     * Completes immediately if the message was already sent, or replied to (for example, if it was cancelled before being sent).
     *
     * @return Future<null>
     */
    public function getSendPromise(): Future
    {
        return $this->sendDeferred?->getFuture() ?? Future::complete();
    }

    /**
     * Check if we have a promise.
     *
     * @psalm-mutation-free
     */
    public function hasPromise(): bool
    {
        return $this->resultDeferred !== null;
    }

    /**
     * Get the promise.
     *
     * @psalm-mutation-free
     */
    public function getResultPromise(): Future
    {
        \assert($this->resultDeferred !== null);
        return $this->resultDeferred->getFuture();
    }

    /**
     * Reset sent time to trigger resending.
     *
     * @psalm-external-mutation-free
     */
    public function resetSent(): self
    {
        $this->sent = 0;

        return $this;
    }

    /**
     * Set when was this message sent.
     *
     * @param int $sent When was this message sent.
     *
     * @psalm-external-mutation-free
     */
    public function setSent(int $sent): self
    {
        $this->sent = $sent;

        return $this;
    }
}
