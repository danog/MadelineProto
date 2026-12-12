---
name: live-ipc-tests
description: Run MadelineProto's live test suites (resumable streams/uploads, restart cycles, event handler startup, secret chat and call resume, dead connections) locally with dedicated test sessions.
---

# Live test suites, locally

Offline suites: `ResumablePlaybackTest`, `PlaybackLoopTest`, `IgeStateTest`, `GroupVideoCodecTest`, ...
Live suites (need secrets, skip otherwise): `ResumableStreamTest` (IPC client on the session MadelineTestCase opens,
`TEST_SESSION`; API_ID, API_HASH, BOT_TOKEN, DEST), `ResumeCycleTest` (in-process children via
tests/resume_cycle_child.php, `RESUME_CYCLE_SESSION`), `EventHandlerStartTest`, `DeadConnectionTest` (API_ID/API_HASH
only; ~40 s), and the two-account `SecretChatResumeTest` / `CallResumeTest` (`USER_SESSION`, `PEER_USER_SESSION`).

## Setup

Never copy a session. Use dedicated test sessions, logged in fresh in a temporary work directory:
- `TEST_SESSION` (and RESUME_CYCLE_SESSION) can log in with `botLogin()` and a test bot's token. USER_SESSION and
  PEER_USER_SESSION are user sessions of two accounts, which the user logs in themselves, in the work directory, for
  these tests only. If a session stores an event handler (e.g. the `SecretHandler` of examples/secret_bot.php),
  load it once in-process with a stub of that class (`class SecretHandler extends SimpleEventHandler {}`, in a file
  starting with `declare(strict_types=1);`) and call `unsetEventHandler()`, otherwise it fails static analysis and
  reports the error to the session's admins.
- API id/hash: ask the user, or the running worker of a test session over IPC
  (`$API->getSettings()->getAppInfo()`). Don't write them anywhere persistent.
- Run: `cd <work dir> && env API_ID=.. API_HASH=.. BOT_TOKEN=unused DEST=<own id> php <repo>/vendor/bin/phpunit -c <repo>/phpunit.xml <repo>/tests/danog/MadelineProto/<Test>.php`.
- The tests really send messages to DEST: set it to the test account's own ID (Saved Messages), never to
  someone else's chat.
- Delete the work directory afterwards (auth keys).

## Rules

- Never run two processes on the same session at once (they share one auth key): responses go to the wrong process, which looks like flakiness. Stop every test worker between
  suites (SIGTERM scoped to the session path, then wait for the exit; never SIGKILL) and check for strays.
- `pkill` with `/tmp/...` misses workers on macOS (their command line says `/private/tmp/...`) and the old
  worker keeps serving old code; wait ~5 s after stopping before the next run.
- The file logger truncates at `maxSize` (1 MB by default; MadelineTestCase sets 100 MB): log-based
  assertions are meaningless below that.
- IPC bugs are timing-dependent: run 3+ times and check `tests/MadelineProto.log` for "Reporting: Surfaced"
  and "Unhandled future". An intermittent failure is a bug to root-cause.
