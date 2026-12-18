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

use danog\MadelineProto\LocalFile;
use danog\MadelineProto\Logger;
use danog\MadelineProto\Loop\VoIP\DjLoop;
use danog\MadelineProto\RecordingEvent;
use danog\MadelineProto\Settings\VoIP;
use danog\MadelineProto\Tgcalls\CallControllerInterface;
use danog\MadelineProto\Tgcalls\GroupConnection;
use danog\MadelineProto\Tgcalls\GroupConnectionOwner;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;

use function Amp\delay;

/**
 * A group call connection tells the server whether our video is stopped (or our screen-share paused) only when
 * that changes: the disk jockey reports the codec every time a file starts, including every time a looping file
 * restarts, and each report used to send a phone.editGroupCallParticipant.
 *
 * @internal
 */
final class GroupVideoStateTest extends TestCase
{
    private static function owner(): GroupConnectionOwner&CallControllerInterface
    {
        return new class implements GroupConnectionOwner, CallControllerInterface {
            /** @var list<array{string, bool}> */
            public array $sent = [];
            /** Whether the server accepts our changes. */
            public bool $accept = true;

            public function setVideoStopped(bool $stopped): bool
            {
                $this->sent[] = ['video_stopped', $stopped];
                return $this->accept;
            }

            public function setPresentationPaused(bool $paused): bool
            {
                $this->sent[] = ['presentation_paused', $paused];
                return $this->accept;
            }

            public function log(string $message, int $level = Logger::NOTICE): void
            {
            }

            public function onIncomingSource(int $source): void
            {
            }

            public function onParticipantStreams(int $source, int $streams, array $codecs, ?RecordingEvent $recording, ?LocalFile $file): void
            {
            }

            public function onConnectionFailed(): void
            {
            }

            public function isCallEnded(): bool
            {
                return false;
            }

            public function getVoIPSettings(): VoIP
            {
                return new VoIP;
            }

            public function __toString(): string
            {
                return 'test call';
            }
        };
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function provideConnections(): iterable
    {
        yield 'camera' => [false, 'video_stopped'];
        yield 'screen-share' => [true, 'presentation_paused'];
    }

    /**
     * @dataProvider provideConnections
     */
    public function testALoopingFileAnnouncesItsVideoOnce(bool $screencast, string $flag): void
    {
        $owner = self::owner();
        $connection = new GroupConnection($owner, new DjLoop($owner), $screencast);

        for ($loop = 0; $loop < 3; $loop++) {
            $connection->onVideoCodec('VP8');
        }
        $this->assertSame([[$flag, false]], $owner->sent);

        $connection->onVideoStopped();
        $connection->onVideoStopped();
        $connection->onVideoCodec('VP8');
        $this->assertSame([[$flag, false], [$flag, true], [$flag, false]], $owner->sent);
        $connection->close();
    }

    /**
     * A change the server did not take (we weren't joined yet, or the request failed) is sent again next time.
     */
    public function testAChangeThatWasNotAppliedIsSentAgain(): void
    {
        $owner = self::owner();
        $connection = new GroupConnection($owner, new DjLoop($owner));

        $owner->accept = false;
        $connection->onVideoCodec('VP8');
        $owner->accept = true;
        $connection->onVideoCodec('VP8');
        $connection->onVideoCodec('VP8');

        $this->assertSame([['video_stopped', false], ['video_stopped', false]], $owner->sent);
        $connection->close();
    }

    private static function constraint(int|float $idealHeight): string
    {
        return json_encode(['colibriClass' => 'SenderVideoConstraints', 'videoConstraints' => ['idealHeight' => $idealHeight]], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    public function testTheVideoStopsAMomentAfterNobodyWatchesIt(): void
    {
        $owner = self::owner();
        $connection = new GroupConnection($owner, new DjLoop($owner));

        $this->assertFalse($connection->isVideoUnwanted());
        $connection->onDataChannelMessage(self::constraint(360));
        $connection->onDataChannelMessage(self::constraint(0));
        $this->assertFalse($connection->isVideoUnwanted(), 'not at once: a viewer may only be switching layouts');
        delay(2.5);
        $this->assertTrue($connection->isVideoUnwanted());

        $connection->onDataChannelMessage(self::constraint(180));
        $this->assertFalse($connection->isVideoUnwanted(), 'at once, when someone watches again');
        $connection->close();
    }

    public function testAReopenedDataChannelTransmitsUntilTheSfuReports(): void
    {
        $owner = self::owner();
        $connection = new GroupConnection($owner, new DjLoop($owner));

        $connection->onDataChannelMessage(self::constraint(0));
        delay(2.5);
        $this->assertTrue($connection->isVideoUnwanted());

        // The SFU may not repeat on the new channel a constraint it sent on the previous one.
        $connection->onDataChannelOpen();
        $this->assertFalse($connection->isVideoUnwanted());

        // A lowering pending when the channel reopens is dropped too.
        $connection->onDataChannelMessage(self::constraint(0));
        $connection->onDataChannelOpen();
        delay(2.5);
        $this->assertFalse($connection->isVideoUnwanted());
        $connection->close();
    }

    /**
     * After a restart the peer connection and its data channel resume where they were, and the SFU reports only
     * changes: a video nobody watched stays untransmitted, instead of being sent until the channel reopens.
     */
    public function testAnUnwantedVideoStaysUnwantedAcrossARestart(): void
    {
        $owner = self::owner();
        $connection = new GroupConnection($owner, new DjLoop($owner));
        $connection->onDataChannelMessage(self::constraint(0));
        delay(2.5);
        $this->assertTrue($connection->isVideoUnwanted());

        $restored = (new \ReflectionClass(GroupConnection::class))->newInstanceWithoutConstructor();
        $restored->__unserialize($connection->__serialize());
        $this->assertSame(0, (new \ReflectionProperty(GroupConnection::class, 'senderConstraint'))->getValue($restored));

        $track = (new \ReflectionProperty(GroupConnection::class, 'outgoingVideo'))->getValue($connection);
        $restoredTrack = (new \ReflectionClass($track))->newInstanceWithoutConstructor();
        $restoredTrack->__unserialize($track->__serialize());
        $this->assertTrue($restoredTrack->isUnwanted());

        // A channel that reopens still starts over.
        $connection->onDataChannelOpen();
        $this->assertFalse($connection->isVideoUnwanted());
        $connection->close();
    }

    public function testALoweringUndoneInTimeIsDropped(): void
    {
        $owner = self::owner();
        $connection = new GroupConnection($owner, new DjLoop($owner));

        $connection->onDataChannelMessage(self::constraint(0));
        delay(1.0);
        $connection->onDataChannelMessage(self::constraint(720));
        delay(2.0);
        $this->assertFalse($connection->isVideoUnwanted());
        $connection->close();
    }

    public function testAThumbnailViewerStillGetsTheVideo(): void
    {
        $owner = self::owner();
        $connection = new GroupConnection($owner, new DjLoop($owner));

        // We send a single layer: unlike tgcalls' smallest simulcast layer, it is the one a thumbnail shows.
        $connection->onDataChannelMessage(self::constraint(90));
        delay(2.5);
        $this->assertFalse($connection->isVideoUnwanted());
        $connection->close();
    }

    public function testADecimalHeightIsRead(): void
    {
        $owner = self::owner();
        $connection = new GroupConnection($owner, new DjLoop($owner));

        $connection->onDataChannelMessage(self::constraint(0.0));
        delay(2.5);
        $this->assertTrue($connection->isVideoUnwanted());
        $connection->close();
    }

    public function testClosingCancelsAPendingLowering(): void
    {
        $owner = self::owner();
        $connection = new GroupConnection($owner, new DjLoop($owner));

        $before = EventLoop::getIdentifiers();
        $connection->onDataChannelMessage(self::constraint(0));
        $this->assertCount(1, array_diff(EventLoop::getIdentifiers(), $before), 'the lowering waits on a timer');
        $connection->close();
        $this->assertSame([], array_diff(EventLoop::getIdentifiers(), $before), 'the closed connection is not kept alive');
    }

    public function testOtherDataChannelMessagesAreIgnored(): void
    {
        $owner = self::owner();
        $connection = new GroupConnection($owner, new DjLoop($owner));

        $connection->onDataChannelMessage('{"colibriClass":"DebugMessage","message":""}');
        $connection->onDataChannelMessage('{"colibriClass":"SenderVideoConstraints","videoConstraints":{}}');
        $connection->onDataChannelMessage('not json');
        delay(2.5);
        $this->assertFalse($connection->isVideoUnwanted());
        $connection->close();
    }
}
