# Testing

All suites run against a live instance (the local Docker stack by default) and exercise the real
HTTP API, database and browser UI. No mocks.

```bash
docker compose up -d
export ADMIN_USER=<local admin> ADMIN_PASS='<its password>'   # a LOCAL test admin, never production
tests/run.sh                 # every suite
tests/run.sh concurrency     # one suite
```

Credentials are never stored in the repository: the suites refuse to run without `ADMIN_USER` and
`ADMIN_PASS`. The suites create users, invites and data. **Use a local or disposable database, never
production** (and not a local database holding data you care about).
To target another instance (e.g. staging), run a suite directly:

```bash
php tests/security_test.php https://staging.example <admin-user> <admin-password>
```

`BASE_URL` defaults to `http://localhost:8080`. Some suites deliberately fail logins to test
throttling, so the runner clears the `login_attempts` table between suites; otherwise the admin's
own login would be throttled on the next run.

## Suites

| Suite | File | What it proves |
|---|---|---|
| api | `tests/api_test.php` | Feature behaviour end to end: invites, registration, profiles, roles, reset links, deactivation, pools, compositions, lineups, bans/priorities, Clash events and opponent Riot IDs, change feed, login throttling. |
| security | `tests/security_test.php` | Every protected endpoint needs a session; session fixation, cookie flags, CSRF rotation; logout; no user enumeration; CSRF (missing, wrong, other session's token, foreign `Origin`); security headers and CSP; source/config/`.env` not downloadable; SQL injection and HTML payloads stored as inert data; malformed JSON, wrong types, over-long values, unknown routes and methods handled without crashes or leaked stack traces; mass assignment and privilege escalation; password change rules; guessed tokens; `X-Forwarded-For` can't bypass throttling. |
| permissions | `tests/permissions_test.php` | The full role × action matrix from [ARCHITECTURE.md](ARCHITECTURE.md#roles) for member, strategist and admin, first with the default group settings, then with member editing turned off. |
| concurrency | `tests/concurrency_test.php` | Requests fired at the same instant (`curl_multi`, separate sessions): only one of 5 simultaneous saves wins and the rest get 409 with the current data; no lost edits; simultaneous duplicate bans, pool entries and favorites are stored once; simultaneous pool additions get distinct priorities; simultaneous reorders stay consistent; an invite, a reset link or a username used by several people at once works exactly once; the change feed never skips or repeats an event. |
| persistence | `tests/persistence_test.php` | Everything saved comes back exactly from a fresh session (unicode, emoji, line breaks, slots, strategies, Riot IDs); version and audit fields; what deleting a member, guest, composition or Clash event keeps and removes; settings persistence; the admin export covers every table and never includes password hashes. |
| avatars | `tests/avatar_test.php` | Profile photos: PNG and phone JPEG uploads are re-encoded to a 256×256 WebP with location/camera metadata stripped; text files renamed to .png, SVG, GIF, empty, tiny, corrupt, over-8 MB and "decompression bomb" images are rejected (422); PHP/script code hidden in an image does not survive; the client file name is ignored; photos need a login (401), uploads need the CSRF token (403); only an admin can remove someone else's photo; replaced and removed files are deleted from disk; changes show up in the activity feed. Guest players: strategists set a photo and champion avatar (unknown champion → 422), members cannot (403), the guest route cannot touch account players, and deleting a guest deletes its photo. |
| realtime | `tests/realtime_signing_test.php` | Pusher request signing matches Pusher's documented examples. |
| cli | in `tests/run.sh` | All migrations apply to an empty database and a second run changes nothing; the backup script writes a complete JSON export with file mode 600. |
| browser | `tests/browser/*.mjs` | Headless Chromium: main flows on desktop and mobile; two users editing live (sync, automatic merge, conflict dialog, offline indicator); opponent scouting; stored XSS payloads render as plain text on every screen and never execute. |

### Browser tests

They need Node.js and Playwright. `tests/run.sh` runs them automatically when installed:

```bash
cd tests/browser
npm install
npx playwright install chromium     # or set CHROME_PATH to an existing Chromium binary
npm test
```

Live-sync tests wait for the polling interval (`SYNC_POLL_SECONDS`, 30 s by default), so they take a
few minutes. Lower it in `.env` for faster runs. Screenshots of failures go to `tests/browser/screenshots/`.

## Bugs found by these tests (fixed)

- **Duplicate bans under simultaneous clicks.** Five people banning the same champion at the same
  instant stored it five times (the duplicate check and the insert weren't atomic, and the global
  list can't use a unique key). Fixed with a named database lock.
- **Server error on simultaneous pool additions.** The unique key blocked the duplicate, but the
  losers got HTTP 500 instead of a clear message. Unique-key violations now answer 422 everywhere.
- **Equal pick priorities.** Champions added to the same pool at the same time all got the same
  priority number. Fixed with the same lock.

## Not covered automatically

- **Real Pusher connection.** Signing is tested; the live WebSocket path needs real credentials.
  After deploying, run `php bin/check-host.php` on the server and watch the sync indicator show "Live".
- **u.gg and dpm.lol link formats.** Those sites block automated browsers; op.gg was verified.
- **HTTPS-only cookie and HSTS** are switched on by `APP_ENV=production`; check them once on the live site.

## Known trade-off

Login throttling counts failures per username (5) and per IP address (20) over 15 minutes. Friends
playing on the same network share an IP, so 20 wrong passwords from that network briefly lock
everyone on it out for up to 15 minutes. A correct password does not reset the per-IP count. Raise
`MAX_PER_IP` in `src/Auth/RateLimiter.php` if this becomes a problem.
