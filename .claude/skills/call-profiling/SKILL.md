---
name: call-profiling
description: Profile and verify outgoing call media (CPU, event-loop lag, frame pacing/stutter), with every group call of an account joined, using a copy of a local session; plus the local playback pacing harness.
---

# Profiling calls

Use a copy of a local user session, never the session of a running bot (check that no local worker holds the
session while the copy runs: never two copies of a session).

## Setup

- In a temporary work directory, with a copy of MadelineProto's `vendor/` per variant compared (base/new), and a
  bot script that joins every group call of the account (e.g. a variant of examples/magnaluna).
- Profile with excimer (`pecl install excimer`; EXCIMER_CPU only exists on Linux): a wrapper script that starts an
  `ExcimerProfiler` (1 ms CPU samples, flushed every minute as collapsed stacks), a 50 ms timer measuring loop lag,
  and RSS/CPU every 10 s, then includes the bot script; run it with `timeout -s TERM 300..480`.
- Files created by a container are root-owned: delete the work directory from inside a container.

## Metrics

- **Frame lateness** (release time − due time, from a temporary patch in the copied vendors in
  `VideoPlaybackTrack::produce` / `OpusPlaybackTrack::receiveWebm`) is the stutter metric: summarize it as
  percentiles. Telegram's SFU RTCP receiver reports always say ~0 jitter: useless.
- CPU: aggregate the collapsed stacks by self/inclusive time over the steady-state minutes.
- The 30 s session save stalls the loop ~100-150 ms.

## Afterwards

Leave every group call joined by the copy (`getAllGroupCalls()` → `->leave()` from an IPC client), then delete the
work directory and the session copy. Joining every group repeatedly in one evening hits FLOOD_WAIT on
phone.joinGroupCall.

## Local pacing harness

`php .claude/skills/call-profiling/measure.php <file> <lookahead ms> <seconds> [busy ms per 10 ms]`
plays a file through DjLoop and both playback tracks (attached to sinks — tracks hold them weakly, keep a
reference) and prints lateness percentiles. Healthy: p99 under ~10 ms, and the same frame count as the
file's duration.
