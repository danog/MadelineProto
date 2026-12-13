<?php

declare(strict_types=1);

/**
 * AuthKeyHandler module.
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

namespace danog\MadelineProto\VoIP;

use Amp\ByteStream\ReadableStream;
use Amp\ByteStream\WritableStream;
use Amp\Cancellation;
use Amp\DeferredFuture;
use AssertionError;
use danog\MadelineProto\AsyncTools;
use danog\MadelineProto\CallStream;
use danog\MadelineProto\EventHandler\Calls\ConferenceCall;
use danog\MadelineProto\EventHandler\Calls\PrivateCall;
use danog\MadelineProto\LocalDirectory;
use danog\MadelineProto\LocalFile;
use danog\MadelineProto\Logger;
use danog\MadelineProto\Magic;
use danog\MadelineProto\MediaDestination;
use danog\MadelineProto\MTProtoTools\Crypt;
use danog\MadelineProto\RecordingFormat;
use danog\MadelineProto\RemoteUrl;
use danog\MadelineProto\Tgcalls\PrivateCallController;
use phpseclib4\Math\BigInteger;
use Revolt\EventLoop;
use Throwable;

use const STR_PAD_LEFT;

/**
 * Manages the creation of the authorization key.
 *
 * https://core.telegram.org/mtproto/auth_key
 * https://core.telegram.org/mtproto/samples-auth_key
 *
 * @psalm-import-type StreamMask from \danog\MadelineProto\CallStream
 * @internal
 */
trait AuthKeyHandler
{
    /** @var array<int, PrivateCallController> */
    private array $calls = [];
    /** @var array<int, PrivateCallController> */
    private array $callsByPeer = [];
    private array $pendingCalls = [];
    /**
     * The updates of the calls we do not track yet, received while a phone.requestCall is in flight
     * (the call may be the one it creates): call ID => updates, see {@see self::postponeCallUpdate()}.
     *
     * @var array<int, list<array>>
     */
    private array $postponedCallUpdates = [];
    /**
     * Request a one-to-one voice or video call.
     *
     * See [the call documentation »](https://docs.madelineproto.xyz/docs/CALLS.html) for how to play videos into it.
     *
     * @param mixed $user  User
     * @param bool  $video Whether to start a video call.
     */
    public function requestCall(mixed $user, bool $video = false): PrivateCall
    {
        $user = ($this->getInfo($user));
        if ($user['type'] !== 'user') {
            throw new AssertionError("Can only create a call with a user!");
        }
        $user = $user['bot_api_id'];
        if (isset($this->pendingCalls[$user])) {
            return $this->pendingCalls[$user]->await();
        }
        $deferred = new DeferredFuture;
        $this->pendingCalls[$user] = $deferred->getFuture();

        try {
            $this->logger->logger(\sprintf('Calling %s...', $user), Logger::VERBOSE);
            $dh_config = ($this->getDhConfig());
            $this->logger->logger('Generating a...', Logger::VERBOSE);
            $a = BigInteger::randomRange(Magic::$two, $dh_config['p']->subtract(Magic::$two));
            $this->logger->logger('Generating g_a...', Logger::VERBOSE);
            $g_a = Crypt::dhPublicValue($dh_config['g'], $a, $dh_config['p']);
            Crypt::checkG($g_a, $dh_config['p']);
            $res = $this->methodCallAsyncRead('phone.requestCall', [
                'video' => $video,
                'user_id' => $user,
                'g_a_hash' => Crypt::sha256($g_a->toBytes()),
                'protocol' => PrivateCallController::CALL_PROTOCOL,
            ])['phone_call'];
            $res['g_a'] = str_pad($g_a->toBytes(), 256, \chr(0), STR_PAD_LEFT);
            $deferred->complete($this->trackRequestedCall($res, $a)->public);
        } catch (Throwable $e) {
            $deferred->error($e);
        } finally {
            unset($this->pendingCalls[$user]);
            $this->dropPostponedCallUpdates();
        }
        return $deferred->getFuture()->await();
    }

    /**
     * Start tracking the call created by phone.requestCall, and apply the updates it got before.
     *
     * @internal
     */
    public function trackRequestedCall(array $call, #[\SensitiveParameter] BigInteger $a): PrivateCallController
    {
        $this->calls[$call['id']] = $controller = new PrivateCallController($this, $call, $a);
        $this->callsByPeer[$controller->public->otherID] = $controller;
        if (isset($this->postponedCallUpdates[$call['id']])) {
            EventLoop::queue($this->replayPostponedCallUpdates(...), $call['id']);
        }
        return $controller;
    }

    /**
     * Once no phone.requestCall is in flight, drop the postponed updates of the calls we do not track:
     * they are of calls requested by another session of the account.
     *
     * @internal
     */
    public function dropPostponedCallUpdates(): void
    {
        if ($this->pendingCalls) {
            return;
        }
        foreach ($this->postponedCallUpdates as $id => $_) {
            if (!isset($this->calls[$id])) {
                unset($this->postponedCallUpdates[$id]);
            }
        }
    }

    /**
     * Postpone an [updatePhoneCall](https://core.telegram.org/constructor/updatePhoneCall) we cannot
     * apply yet, as TDLib does.
     *
     * The server sends the updates of an outgoing call (its phoneCallWaiting, and the phoneCallAccepted,
     * phoneCall or phoneCallDiscarded that follow if the other party answers or declines right away)
     * independently of the result of phone.requestCall, which is what gives us its ID: they can come
     * first. An update of an untracked call that comes while a phone.requestCall is in flight is
     * postponed until it returns, then replayed if it is the call it created (see
     * {@see self::replayPostponedCallUpdates()}), or dropped otherwise. The later updates of a call whose
     * postponed updates are not replayed yet are postponed too, to apply them in order.
     *
     * @internal
     *
     * @return bool Whether the update was postponed.
     */
    public function postponeCallUpdate(array $update): bool
    {
        /** @var array{_: string, id: int, ...} $phoneCall updatePhoneCall.phone_call:PhoneCall, deserialized according to the schema */
        $phoneCall = $update['phone_call'];
        $id = $phoneCall['id'];
        if (isset($this->postponedCallUpdates[$id])
            || ($this->pendingCalls && !isset($this->calls[$id]) && $phoneCall['_'] !== 'phoneCallRequested')
        ) {
            $this->logger->logger("Postponing {$phoneCall['_']} of untracked call $id until phone.requestCall returns", Logger::VERBOSE);
            $this->postponedCallUpdates[$id][] = $update;
            return true;
        }
        return false;
    }

    /**
     * Apply the updates postponed (see {@see self::postponeCallUpdate()}) for a call we now track, in order.
     */
    private function replayPostponedCallUpdates(int $id): void
    {
        // Updates postponed while one is applied are appended, see postponeCallUpdate().
        while ($this->postponedCallUpdates[$id] ?? null) {
            $update = array_shift($this->postponedCallUpdates[$id]);
            try {
                $this->applyCallUpdate($update);
            } catch (Throwable $e) {
                AsyncTools::rethrow($e);
            }
        }
        unset($this->postponedCallUpdates[$id]);
    }

    /**
     * @internal
     *
     * @psalm-external-mutation-free
     */
    public function cleanupCall(int $id): void
    {
        if (isset($this->calls[$id])) {
            $call = $this->calls[$id];
            unset($this->callsByPeer[$call->public->otherID], $this->calls[$id]);
        }
    }

    /**
     * Get call emojis (will return null if the call is not inited yet).
     *
     * @internal
     *
     * @return ?list{string, string, string, string}
     *
     * @psalm-mutation-free
     */
    public function getCallVisualization(int $id): ?array
    {
        return ($this->calls[$id] ?? null)?->getVisualization();
    }

    /**
     * Accept call.
     */
    public function acceptCall(int $id, ?Cancellation $cancellation = null): void
    {
        ($this->calls[$id] ?? null)?->accept($cancellation);
    }

    /**
     * Discard call.
     *
     * @param int<1, 5> $rating  Call rating in stars
     * @param string    $comment Additional comment on call quality.
     */
    public function discardCall(int $id, DiscardReason $reason = DiscardReason::HANGUP, ?int $rating = null, ?string $comment = null): void
    {
        ($this->calls[$id] ?? null)?->discard($reason, $rating, $comment);
    }

    /**
     * Upgrade a one-to-one call to an [end-to-end encrypted conference call »](https://core.telegram.org/api/group-calls#conference-calls):
     * create a conference, invite the other party to it, and discard the one-to-one call pointing them
     * to the conference (`phoneCallDiscardReasonMigrateConferenceCall`).
     *
     * @param int  $id    ID of the one-to-one call.
     * @param bool $muted Whether to join the conference muted.
     */
    public function migrateCallToConference(int $id, bool $muted = false): ConferenceCall
    {
        $call = $this->calls[$id] ?? throw new AssertionError('Unknown call!');
        $conference = $this->createConferenceCall($muted);
        $link = $conference->exportInvite();
        $slug = substr($link, (int) strrpos($link, '/') + 1);
        $conference->invite($call->public->otherID);
        $call->discard(DiscardReason::MIGRATE_CONFERENCE_CALL, conferenceSlug: $slug);
        return $conference;
    }

    /**
     * Get the phone call with the specified user ID.
     *
     * @psalm-mutation-free
     */
    public function getCallByPeer(int $userId): ?PrivateCall
    {
        return ($this->callsByPeer[$userId] ?? null)?->public;
    }

    /**
     * Get all pending and running calls, indexed by user ID.
     *
     * @return array<int, PrivateCall>
     */
    public function getAllCalls(): array
    {
        return array_map(static fn (PrivateCallController $v): PrivateCall => $v->public, $this->callsByPeer);
    }

    /**
     * Get phone call information.
     *
     * @psalm-mutation-free
     */
    public function getCall(int $id): ?PrivateCall
    {
        return ($this->calls[$id] ?? null)?->public;
    }

    /**
     * Play file in call.
     */
    public function callPlay(int $id, LocalFile|RemoteUrl|ReadableStream $file, MediaDestination $dest = MediaDestination::Camera): void
    {
        ($this->calls[$id] ?? null)?->play($file, $dest);
    }

    /**
     * Record the incoming media of a call into one file (or stream) with a fixed set of tracks, see
     * {@see \danog\MadelineProto\EventHandler\Calls\PrivateCall::setOutput()}.
     *
     * @param ?StreamMask $streams The streams to record, as a bitmask of {@see CallStream} flags, or null for every available one.
     *
     * @return StreamMask The streams the other party currently sends, as a bitmask of {@see CallStream} flags (0 while unknown).
     */
    public function callSetOutput(int $id, LocalFile|WritableStream $file, ?RecordingFormat $format = null, ?int $streams = null): int
    {
        if (!isset($this->calls[$id])) {
            throw new AssertionError('Unknown call!');
        }
        return $this->calls[$id]->setOutput($file, $format, $streams);
    }

    /**
     * Record the incoming media of a call into a directory, one numbered file per combination of
     * streams the other party sends, see {@see \danog\MadelineProto\EventHandler\Calls\PrivateCall::setOutputFolder()}.
     */
    public function callSetOutputFolder(int $id, LocalDirectory $dir, ?RecordingFormat $format = null): void
    {
        if (!isset($this->calls[$id])) {
            throw new AssertionError('Unknown call!');
        }
        $this->calls[$id]->setOutputFolder($dir, $format);
    }

    /**
     * Play file in call, blocking until the file has finished playing if a stream is provided.
     *
     * @internal
     */
    public function callPlayBlocking(int $id, LocalFile|RemoteUrl|ReadableStream $file, MediaDestination $dest = MediaDestination::Camera): void
    {
        if (!isset($this->calls[$id])) {
            return;
        }
        $this->callPlay($id, $file, $dest);
        if ($file instanceof ReadableStream) {
            $deferred = new DeferredFuture;
            $file->onClose($deferred->complete(...));
            $deferred->getFuture()->await();
        }
    }

    /**
     * When called, skips to the next file in the playlist.
     */
    public function skipPlay(int $id, MediaDestination $dest = MediaDestination::Camera): void
    {
        ($this->calls[$id] ?? null)?->skip($dest);
    }

    /**
     * Stops playing all files in the call, clears the main and the hold playlist.
     */
    public function stopPlay(int $id, MediaDestination $dest = MediaDestination::Camera): void
    {
        ($this->calls[$id] ?? null)?->stop($dest);
    }

    /**
     * Pauses playback of the current audio file in the call.
     *
     * @psalm-external-mutation-free
     */
    public function pausePlay(int $id, MediaDestination $dest = MediaDestination::Camera): void
    {
        ($this->calls[$id] ?? null)?->pause($dest);
    }

    /**
     * Resumes playback of the current audio file in the call.
     *
     * @psalm-external-mutation-free
     */
    public function resumePlay(int $id, MediaDestination $dest = MediaDestination::Camera): void
    {
        ($this->calls[$id] ?? null)?->resume($dest);
    }

    /**
     * Whether the currently playing audio file is paused.
     *
     * @psalm-mutation-free
     */
    public function isPlayPaused(int $id, MediaDestination $dest = MediaDestination::Camera): bool
    {
        return ($this->calls[$id] ?? null)?->isPaused($dest) ?? false;
    }

    /**
     * Play files on hold in call.
     */
    public function callPlayOnHold(int $id, MediaDestination $dest = MediaDestination::Camera, LocalFile|RemoteUrl|ReadableStream ...$files): void
    {
        ($this->calls[$id] ?? null)?->playOnHold($dest, ...$files);
    }

    /**
     * Play files on hold in call.
     *
     * @internal
     */
    public function callPlayOnHoldBlocking(int $id, MediaDestination $dest = MediaDestination::Camera, LocalFile|RemoteUrl|ReadableStream ...$files): void
    {
        if (!isset($this->calls[$id])) {
            return;
        }
        $this->callPlayOnHold($id, $dest, ...$files);
    }

    /**
     * Get the file that is currently being played.
     *
     * Will return a string with the object ID of the stream if we're currently playing a stream, otherwise returns the related LocalFile or RemoteUrl.
     *
     * @psalm-mutation-free
     */
    public function callGetCurrent(int $id, MediaDestination $dest = MediaDestination::Camera): RemoteUrl|LocalFile|string|null
    {
        return ($this->calls[$id] ?? null)?->getCurrent($dest);
    }

    /**
     * Get call state.
     *
     * @psalm-mutation-free
     */
    public function getCallState(int $id): ?CallState
    {
        return ($this->calls[$id] ?? null)?->getCallState();
    }

    /**
     * Mute or unmute our own audio stream in a call.
     */
    public function setCallMuted(int $id, bool $muted = true): void
    {
        ($this->calls[$id] ?? null)?->setMuted($muted);
    }

    /**
     * Whether our own audio stream is muted in a call.
     *
     * @psalm-mutation-free
     */
    public function isCallMuted(int $id): bool
    {
        return ($this->calls[$id] ?? null)?->isMuted() ?? true;
    }

    /**
     * Start sharing a screen in a call.
     *
     * @internal
     */
    public function enableCallPresentation(int $id): void
    {
        ($this->calls[$id] ?? null)?->enablePresentation();
    }

    /**
     * Stop sharing the screen in a call.
     *
     * @internal
     */
    public function disableCallPresentation(int $id): void
    {
        ($this->calls[$id] ?? null)?->disablePresentation();
    }

    /**
     * Whether a screencast is currently being transmitted in a call.
     *
     * @internal
     *
     * @psalm-mutation-free
     */
    public function isCallSharingScreen(int $id): bool
    {
        return ($this->calls[$id] ?? null)?->isSharingScreen() ?? false;
    }

    /**
     * Get the media state of the other party of a call, as reported by their client.
     *
     * @psalm-mutation-free
     */
    public function getCallRemoteMediaState(int $id): ?MediaState
    {
        return ($this->calls[$id] ?? null)?->getRemoteMediaState();
    }
}
