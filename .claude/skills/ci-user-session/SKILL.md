---
name: ci-user-session
description: Create or replace the user sessions of MadelineProto's CI (USER_SESSION_AUTH, PEER_USER_SESSION_AUTH) — accounts logged in on Telegram's test servers, stored as exported authorizations.
---

# CI user sessions

All CI user accounts are on Telegram's test servers (and so are the bots they interact with). A session
directory exceeds GitHub's 48 KB secret limit, so the secret holds only the exported authorization,
`<DC>:<base64 auth key>` (`API::exportAuthorization()`), which CI turns into a session with
`php tests/ci_sessions.php --test user <session> <VARIABLE>` (`Conversion::importAuthorization()`; test DCs
are numbered 10001-10003 inside MadelineProto).

- `USER_SESSION_AUTH`: used by the full test suite and the fuzzer of the daily build.
- `PEER_USER_SESSION_AUTH`: a second, different account, for SecretChatResumeTest and CallResumeTest
  (skipped without it).
- `BOT_SESSION_AUTH`: the bot of `BOT_TOKEN`, on the **main** servers, used by the full test suite and the phar
  build: 10 authorizations, one per line (`php tests/ci_sessions.php bot <session> BOT_SESSION_AUTH <n>`; 0 for the
  phar build, the others for the lanes of tests/session_tests.sh, each process using a session at once needs its
  own). Logging the bot in with its token creates a new authorization every time: done by every CI run, it got
  `FLOOD_WAIT`s on `auth.importBotAuthorization` (the 8.8.9 phar build failed this way). `BOT_TOKEN` stays, for the
  bot API only. Each authorization comes from a new login with the token (never export the one of a local session:
  two users of one session), done by the user, outside the repository.

## Creating one

`99966XYYYY` test numbers don't work: the account is a real phone number logged in on the test servers.

The user logs in on the test servers themselves, in a fresh session (`Settings\Connection::setTestMode(true)`), and
exports the authorization with `API::exportAuthorization()`. Setup-only scripts like this one stay out of the
repository. Before storing it, check in a separate process that a fresh session logs in with it, as CI does
(`php tests/ci_sessions.php --test user <session> <VARIABLE>`), store it with
`gh secret set <SECRET> --repo danog/MadelineProto` (through stdin, never on the command line), and delete every
local copy: CI must be the only one using the session. Never ask for the phone number, code, password or auth key
in the conversation.
