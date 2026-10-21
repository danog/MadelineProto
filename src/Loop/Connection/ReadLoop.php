<?php

declare(strict_types=1);

/**
 * Socket read loop.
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

namespace danog\MadelineProto\Loop\Connection;

use Amp\ByteStream\PendingReadError;
use Amp\ByteStream\StreamException;
use Amp\Websocket\WebsocketClosedException;
use danog\Loop\Loop;
use danog\MadelineProto\API;
use danog\MadelineProto\Logger;
use danog\MadelineProto\MTProto\MTProtoIncomingMessage;
use danog\MadelineProto\MTProtoTools\Crypt\MessageDecoderFactory;
use danog\MadelineProto\NothingInTheSocketException;
use danog\MadelineProto\SecurityException;
use danog\MadelineProto\Tools;
use Error;
use Revolt\EventLoop;

use function Amp\delay;
use function substr;

/**
 * Socket read loop.
 *
 * @internal
 *
 * @author Daniil Gentili <daniil@daniil.it>
 */
final class ReadLoop extends Loop
{
    use Common;
    /** rpc_result#f35c6d01, little-endian. */
    private const RPC_RESULT = "\x01\x6d\x5c\xf3";
    /** msg_container#73f1f8dc, little-endian. */
    private const MSG_CONTAINER = "\xdc\xf8\xf1\x73";
    /**
     * Main loop.
     */
    #[\Override]
    protected function loop(): ?float
    {
        try {
            $this->API->logger("Reading in $this...", Logger::ULTRA_VERBOSE);
            $error = $this->readMessage();
            $this->API->logger("Finished reading in $this!", Logger::ULTRA_VERBOSE);
        } catch (NothingInTheSocketException|StreamException|PendingReadError|Error $e) {
            if ($this->connection->shouldReconnect()) {
                $this->API->logger("Stopping $this due to reconnect...", Logger::ERROR);
                return self::STOP;
            }
            $stream = $this->connection->stream;
            EventLoop::queue(function () use ($e, $stream): void {
                if ($e instanceof NothingInTheSocketException
                    && !$this->connection->unencrypted_new_outgoing
                    && !$this->connection->new_outgoing
                    && $this->connection->getShared()->auth->isMedia
                    && !$this->connection->isWriting()
                ) {
                    $this->API->logger("Got NothingInTheSocketException in DC {$this->datacenter}, disconnecting because we have nothing to do...", Logger::ERROR);
                    $this->connection->disconnect(true);
                } else {
                    if ($stream !== null && ($e instanceof NothingInTheSocketException || $e instanceof StreamException)) {
                        $this->shared->fileConnectionDropped($this->connection, $stream);
                    }
                    $this->API->logger($e, Logger::ERROR);
                    $this->API->logger("Got exception in DC {$this->datacenter}, reconnecting...", Logger::ERROR);
                    $this->connection->reconnect();
                }
            });
            return self::STOP;
        } catch (SecurityException $e) {
            $this->connection->resetSession("security exception {$e->getMessage()}");
            $this->API->logger($e, Logger::ERROR);
            $this->API->logger("Got security exception in DC {$this->datacenter}, reconnecting...", Logger::ERROR);
            // Not from this fiber: reconnecting restarts this loop, which waits for this loop() to return.
            EventLoop::queue($this->connection->reconnect(...));
            return self::STOP;
        }
        if (\is_int($error)) {
            $stream = $this->connection->stream;
            EventLoop::queue(function () use ($error, $stream): void {
                if ($error === -404) {
                    if ($this->shared->auth->getTempAuthKey() !== null) {
                        $this->API->logger("WARNING: Resetting auth key in DC {$this->datacenter}...", Logger::WARNING);
                        $this->shared->auth->setTempAuthKey(null, null);
                        $this->shared->resetSession("-404");
                        foreach ($this->connection->new_outgoing as $message) {
                            $message->resetSent();
                        }
                        foreach ($this->connection->unencrypted_new_outgoing as $message) {
                            $message->resetSent();
                        }
                        $this->shared->reconnect();
                    } else {
                        $this->connection->reconnect();
                    }
                } elseif ($error === -1) {
                    $this->API->logger("WARNING: Got quick ack from DC {$this->datacenter}", Logger::WARNING);
                    $this->connection->reconnect();
                } elseif ($error === 0) {
                    $this->API->logger("Got NOOP from DC {$this->datacenter}", Logger::WARNING);
                    $this->connection->reconnect();
                } elseif ($error === -429) {
                    $this->API->logger("Got -429 from DC {$this->datacenter}", Logger::WARNING);
                    // Transport flood: too many connections, or a container/service message limit reached.
                    if ($stream !== null) {
                        $this->shared->fileConnectionDropped($this->connection, $stream);
                    }
                    delay(3);
                    $this->connection->reconnect();
                } else {
                    // Not thrown: from the event loop, it killed the event loop of the script.
                    $this->API->logger("Got transport error $error from DC {$this->datacenter}, reconnecting...", Logger::ERROR);
                    $this->connection->reconnect();
                }
            });
            $this->API->logger("Stopping $this due to $error...", Logger::ERROR);
            return self::STOP;
        }
        $this->connection->httpReceived();
        return self::CONTINUE;
    }
    public function readMessage(): ?int
    {
        if ($this->connection->shouldReconnect()) {
            $this->API->logger('Not reading because connection is old');
            throw new NothingInTheSocketException();
        }
        try {
            $buffer = $this->connection->stream->getReadBuffer($payload_length);
        } catch (WebsocketClosedException $e) {
            $this->API->logger($e->getReason());
            if (str_starts_with($e->getReason(), '       ')) {
                $payload = -((int) substr($e->getReason(), 7));
                $this->API->logger("Received {$payload} from DC ".$this->datacenter, Logger::ERROR);
                return $payload;
            }
            throw $e;
        }
        /** @var int $payload_length */
        if ($payload_length & (1 << 31)) {
            $this->API->logger("Received quick ACK $payload_length from DC ".$this->datacenter, Logger::ULTRA_VERBOSE);
            $this->connection->incomingBytesCtr?->incBy(4);
            return null;
        }
        $this->connection->incomingBytesCtr?->incBy(4+$payload_length);
        if ($payload_length <= 16) {
            $code = Tools::unpackSignedInt($buffer->bufferRead(4));
            if ($code === -1 && $payload_length >= 8) {
                $ack = unpack('V', $buffer->bufferRead(4))[1];
                \assert(\is_int($ack));
                $this->API->logger("Received quick ACK $ack (padded) from DC ".$this->datacenter, Logger::ULTRA_VERBOSE);
                if ($payload_length > 8) {
                    $buffer->bufferRead($payload_length-8);
                }
                return null;
            }
            if ($payload_length > 4) {
                $buffer->bufferRead($payload_length-4);
            }
            $this->API->logger("Received {$code} from DC ".$this->datacenter, Logger::ULTRA_VERBOSE);
            return $code;
        }
        $seq_no = null;
        $auth_key_id = $buffer->bufferRead(8);
        $auth = $this->shared->auth;
        // The key this ID belongs to: reading the rest of the message can suspend while the key is replaced.
        $tempId = $auth->getTempID();
        $authKey = $auth->getTempAuthKey();
        if ($unencrypted = $auth_key_id === "\0\0\0\0\0\0\0\0") {
            if ($this->shared->auth->connectionState->getState()->isEncrypted()) {
                // The late answer to an unencrypted request of the key exchange that was sent again by its
                // check timer (MTProtoOutgoingMessage::check) and was answered twice: the key is already
                // generated, nothing unencrypted is accepted anymore, drop it.
                $this->API->logger("Dropping unencrypted message received in DC {$this->datacenter} after generating the auth key", Logger::WARNING);
                $buffer->bufferRead($payload_length - 8);
                return null;
            }
            $message_id = Tools::unpackSignedLong($buffer->bufferRead(8));
            $this->connection->msgIdHandler->checkIncomingMessageId($message_id);
            $message_length = unpack('V', $buffer->bufferRead(4))[1];
            $message_data = $buffer->bufferRead($message_length);
            $left = $payload_length - $message_length - 4 - 8 - 8;
            if ($left) {
                $this->API->logger('Padded unencrypted message', Logger::ULTRA_VERBOSE);
                if ($left < (-$message_length & 15)) {
                    $this->API->logger('Protocol padded unencrypted message', Logger::ULTRA_VERBOSE);
                }
                $this->connection->incomingBytesCtr?->incBy($left);
                $buffer->bufferRead($left);
            }
        } elseif ($auth_key_id === $tempId) {
            \assert($authKey !== null);
            $message_key = $buffer->bufferRead(16);
            $payload_length -= 24;
            $left = $payload_length & 15;
            $ciphertext = $buffer->bufferRead($payload_length - $left);
            if ($left) {
                $this->connection->incomingBytesCtr?->incBy($left);
                $buffer->bufferRead($left);
            }
            // Decoding can suspend, like reading: a message of a previous session is handled the same either way.
            $decoded = MessageDecoderFactory::create()->decode($ciphertext, $authKey, $message_key);
            if ($decoded->sessionId !== $this->connection->session_id) {
                $this->API->logger('Session ID mismatch', Logger::FATAL_ERROR);
                $this->connection->resetSession("session ID mismatch");
                throw new NothingInTheSocketException();
            }
            $message_id = $decoded->messageId;
            if (!$this->connection->msgIdHandler->checkIncomingPacketId($message_id)) {
                // Acknowledged all the same, as TDLib does: the server stops sending it again
                $this->connection->ack_queue []= $message_id;
                $this->connection->flush(true);
                return null;
            }
            $seq_no = $decoded->seqNo;
            $message_data = $decoded->body;
        } else {
            $this->API->logger('Got unknown auth_key id', Logger::ERROR);
            return -404;
        }
        $this->API->logger('Received payload from DC '.$this->datacenter, Logger::ULTRA_VERBOSE);

        try {
            $message = $this->deserialize($message_data, $message_id, !$unencrypted);
            if ($message === null) {
                return null;
            }
        } finally {
            $this->API->minDatabase->reset();
        }

        if (isset($seq_no)) {
            $message->setSeqNo($seq_no);
        }

        $this->connection->wakeupHandler($message);
        $this->connection->incomingCtr?->inc();
        return null;
    }
    /**
     * Deserialize a message, or as much of it as possible if it contains constructors missing from the schema.
     *
     * An undeserializable result fails its request with the deserialization error: had the read loop exited, the
     * request would be resent after reconnecting, and get the same result, forever.
     * The other undeserializable messages are acknowledged (so they aren't resent) and dropped,
     * the rest of their container is still handled.
     *
     * The schema issues are reported in the background: report() sends messages, maybe on this DC, whose answers
     * only this loop reads. Waiting for it here blocked this loop until they timed out, one report after the other
     * (they're serialized), and a reconnection waits for this loop to exit: magnaluna's main DC stayed disconnected
     * for half an hour, its requests unsent.
     *
     * @return ?MTProtoIncomingMessage The message, null if it was dropped.
     */
    private function deserialize(string $data, int $messageId, bool $encrypted, bool $fromContainer = false): ?MTProtoIncomingMessage
    {
        try {
            return new MTProtoIncomingMessage(
                $this->connection,
                $this->API->getTL()->deserialize($data, ['type' => '', 'connection' => $this->connection, 'encrypted' => $encrypted]),
                $messageId,
                !$encrypted,
                $fromContainer,
            );
        } catch (\Throwable $e) {
            Logger::log('Error during deserializing message (base64): ' .  base64_encode($data), Logger::ERROR);
            if (!$encrypted) {
                $this->reportSchemaIssue($e);
                throw $e;
            }
        }
        $constructor = substr($data, 0, 4);
        if ($constructor === self::RPC_RESULT && \strlen($data) >= 12) {
            $reqMsgId = Tools::unpackSignedLong(substr($data, 4, 8));
            if (!isset($this->connection->new_outgoing[$reqMsgId])) {
                // The late answer to a request that was already dropped (it timed out): without it, the type of a
                // bare result (the Vector<int> of phone.checkGroupCall) is unknown, so it can't be deserialized.
                // Not a schema issue, and nothing waits for it: it's acknowledged as an answer to no request.
                $this->API->logger("Could not deserialize the answer to the forgotten request $reqMsgId in DC {$this->datacenter}", Logger::VERBOSE);
            } else {
                $this->reportSchemaIssue($e);
            }
            return new MTProtoIncomingMessage(
                $this->connection,
                ['_' => 'rpc_result', 'req_msg_id' => $reqMsgId],
                $messageId,
                !$encrypted,
                $fromContainer,
                deserializationError: $e,
            );
        }
        if ($constructor === self::MSG_CONTAINER && !$fromContainer && \strlen($data) >= 8) {
            $messages = [];
            $count = unpack('V', substr($data, 4, 4))[1];
            $offset = 8;
            for ($i = 0; $i < $count && \strlen($data) >= $offset + 16; $i++) {
                $innerId = Tools::unpackSignedLong(substr($data, $offset, 8));
                $seqno = unpack('V', substr($data, $offset + 8, 4))[1];
                $length = unpack('V', substr($data, $offset + 12, 4))[1];
                $child = $this->deserialize(substr($data, $offset + 16, $length), $innerId, $encrypted, true);
                $offset += 16 + $length;
                if ($child !== null) {
                    $child->setSeqNo($seqno);
                    $messages []= $child;
                }
            }
            return new MTProtoIncomingMessage(
                $this->connection,
                ['_' => 'msg_container', 'messages' => []],
                $messageId,
                !$encrypted,
                false,
                containerChildren: $messages,
            );
        }
        $this->reportSchemaIssue($e);
        $this->API->logger("Dropping undeserializable message $messageId from DC {$this->datacenter}", Logger::ERROR);
        $this->connection->ack_queue []= $messageId;
        return null;
    }
    private function reportSchemaIssue(\Throwable $e): void
    {
        EventLoop::queue($this->API->report(...), "Schema issues, please report this to @danog_community: ".API::RELEASE.", $e");
    }
    /**
     * Get loop name.
     *
     * @psalm-mutation-free
     */
    public function __toString(): string
    {
        return "read loop in DC {$this->datacenter}";
    }
}
