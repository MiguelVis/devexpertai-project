# Feature Implementation Spec: User logs in and receives a token

## Source Feature

- `id`: api-login
- `area`: auth
- `depends_on`: api-post-json-router (accepted), db-seed-data (accepted)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`
- Worktree: branch `feature/api-login` (base `poc-mvp`), database `hm_api_login`, manual dev server port 8104.

## Goal

Register the first real endpoint, `POST api/login`. A valid username and password return a random token (64 hex chars) and its expiry; the server stores only the token's SHA-256 hash in `auth_tokens`, with an 8-hour lifetime and no refresh. Wrong credentials of any kind return one identical 401 JSON error and create no token. Passwords and raw tokens are never logged, stored or echoed back.

## Non-Goals

- Checking tokens on other endpoints, `Authorization` parsing, `current user` (`api-token-guard`). Logout / revocation (`api-logout`). Login UI (`ui-login`).
- Refresh tokens, sliding expiry, rate limiting, lockout, `password_needs_rehash`, deleting old or expired tokens on login.
- Service accounts or any non-technician login (ADR 0002).
- Changing `db/schema.sql`, `db/seed.sql`, `db/seed.php` or `config/config.example.php` (the key `auth.token_ttl_hours` = 8 already exists).

## Job Story

When a technician opens the app on their phone,
I want to send my username and password once and get a token,
so the app can call the protected API for the next 8 hours without asking again.

## Users And Permissions

- Anyone (no token): may call `login`. It is the only endpoint without a token.
- Technicians (seeded `users` rows with a real `password_hash`): receive a token. Users with the placeholder hash `'!'` can never log in.

## Contract (load-bearing; `api-token-guard` and `ui-login` rely on it)

- **Request:** `POST api/login`, body `{"username": "<string>", "password": "<string>"}`. Other keys are ignored. Headers (incl. `Authorization`) are ignored.
- **Validation (422):** `username` missing, not a string, or empty after `trim`; `password` missing, not a string, or `""`. Response: 422 `VALIDATION_ERROR`, message `Revisa los campos marcados.`, `fields` with only the failing keys: `username` → `El usuario es obligatorio.`, `password` → `La contraseña es obligatoria.`. No DB connection is opened for a validation error.
- **Username match:** `trim`med in PHP, then `WHERE username = ?` with the column collation (`utf8mb4_unicode_ci`), so the match is case-insensitive (`JGarcia` = `jgarcia`). The password is used exactly as sent (no trim).
- **Bad credentials (401):** unknown username, wrong password, or a user whose hash is not a valid password hash (`'!'`) → 401 `INVALID_CREDENTIALS`, message `Usuario o contraseña incorrectos.`, no `fields`. Identical body in every case. For an unknown username the handler still runs one `password_verify` against a dummy hash generated at runtime from random bytes (never a committed hash, `CONSTRAINTS.md`), to narrow the timing difference.
- **Success (200):**
  `{"token":"<64 lowercase hex>","expires_at":"YYYY-MM-DDTHH:MM:SSZ","user":{"id":1,"first_name":"Juan","last_names":"García Solo"}}`
  `user` never contains `username` or `password_hash` (the UI needs the name for the top bar initials, `DESIGN.md`). `id` is an integer.
- **Token:** `bin2hex(random_bytes(32))`. Stored row: `INSERT INTO auth_tokens (user_id, token_hash, created_at, expires_at) VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL ? HOUR)` with `token_hash = hash('sha256', $token)` (lowercase hex, 64 chars). Each login adds a row; earlier tokens of the same user stay valid until they expire.
- **Time (decision):** `auth_tokens.created_at` and `expires_at` are written in **UTC** by the database clock, in one statement (so `expires_at - created_at` is exactly the TTL). `expires_at` in the response is the stored value with `T` and `Z` (read back with `SELECT expires_at FROM auth_tokens WHERE id = LAST_INSERT_ID()`). `api-token-guard` must compare with `expires_at > UTC_TIMESTAMP()`. This avoids PHP/MariaDB time-zone mismatch and DST.
- **Lifetime:** `config auth.token_ttl_hours`; absent → 8; present but not an `int >= 1` → `RuntimeException` (500 via the router). No refresh.
- **Failures:** any DB/config error → the router's 500 `INTERNAL_ERROR` with its one log line (class, message, file:line). No other logging in this feature; never the body, password, token or hash.

## Acceptance Scenarios

### Scenario 1: valid credentials return a token stored as a hash
Given a fresh schema seeded by `App\Db\Seeder::run` with random per-run test passwords
When `POST login` `{"username":"jgarcia","password":<jgarcia's test password>}`
Then 200 with a 64-hex `token`, `expires_at` ending in `Z`, `user` = `{"id":1,"first_name":"Juan","last_names":"García Solo"}`; `auth_tokens` has exactly one row: `user_id` 1, `token_hash` = SHA-256 of the token (≠ the token), `TIMESTAMPDIFF(SECOND, created_at, expires_at)` = 28800, `created_at` within 60 s of `UTC_TIMESTAMP()`, and `expires_at` matches the response.

### Scenario 2: wrong credentials return 401 and create no token
Given the same seeded data
When the password is wrong, is another technician's password, has an extra trailing space, or the username is unknown
Then each gets 401 with the identical `INVALID_CREDENTIALS` body and `auth_tokens` stays empty.

### Scenario 3: placeholder users cannot log in
Given `db/schema.sql` then `db/seed.sql` applied directly (hashes `'!'`)
When `POST login` for `jgarcia` with any password
Then 401 `INVALID_CREDENTIALS`, no token row.

### Scenario 4: missing or invalid fields
When the body is `{}`, empty, or `username`/`password` are missing, non-strings (`123`, `null`, `true`, `[]`, `{}`), `"  "` / `""`
Then 422 `VALIDATION_ERROR` with exactly the failing fields, and the DB connection factory is never called.

### Scenario 5: repeated and case-insensitive logins
When `jgarcia` logs in twice, and once more as `" JGarcia "`
Then three distinct tokens and three rows for user 1.

### Scenario 6: over HTTP
Given `php -S` serving `public/` with this worktree's config
When `POST /api/login` with good and bad credentials, and `GET /api/login`
Then 200 JSON (with the three standard headers), 401 JSON, and 405 respectively.

### Scenario 7: errors leak nothing
Given the connection factory throws
When `POST login` with a sentinel password
Then 500 `INTERNAL_ERROR`, one logger line, and neither the response nor the log line contains the password.

## Repository Research

### Files Inspected

- `AGENTS.md`, `CONSTRAINTS.md`, `ARCHITECTURE.md`, `PROGRESS.md`, `feature_list.json`, `CONTEXT.md` — rules, layout, state.
- `docs/technical-discovery.md` (Auth, API, Testing, Observability), `docs/risks-and-open-questions.md` (token lifetime stance), `DESIGN.md` (login screen, 401 handling, top bar name).
- `db/schema.sql` — `users` (`username` unique, `password_hash`, `first_name`, `last_names`), `auth_tokens` (`token_hash CHAR(64)` unique, `created_at` default, `expires_at`, cascade on user delete).
- `src/Api/{Router,ApiError,Request,Response}.php`, `src/Api/routes.php` (empty), `public/api/index.php`.
- `src/Config.php`, `config/config.example.php` (`auth.token_ttl_hours` = 8), `src/Db/Seeder.php`, `db/seed.php`.
- `tests/run.php`, `tests/lib/{db,dev_server,assert}.php`, `tests/api/{router,http}_test.php`, `tests/db/seed_test.php`, `tests/bootstrap/config_test.php`.
- `docs/specs/api-post-json-router.md`, `docs/specs/db-seed-data.md` (style and contracts).

### Existing Patterns To Follow

- Handlers are `callable(Request): array` in `src/Api/routes.php`; failures only via `ApiError`; no `echo`/`header`/`exit`.
- Live DB tests guard with `test_db_skip_reason()` and print one `SKIP <file> (live tests): <reason>` line; connection-free tests run first (as in `tests/db/seed_test.php`). Each live test re-applies `db/schema.sql`; the last one leaves the baseline schema.
- Secrets in tests: random per-run passwords (`bin2hex(random_bytes(12))`), compared only with `assert_true` and a label, never `assert_same`.
- HTTP tests use `start_dev_server()` / `http_request()` / `stop_dev_server()` in `finally`.

### Current Gaps

- No PDO factory for app code (only `db/seed.php` and `tests/lib/db.php` build their own).
- `tests/api/router_test.php` asserts `routes.php` ships `[]`; `tests/api/http_test.php` expects `/api/login?x=1` to be 404. Both become wrong once `login` exists.

## Technical Approach

1. `App\Db\Connection::fromConfig(array $db): PDO` — same DSN/options as `db/seed.php` (`charset=utf8mb4`, `ERRMODE_EXCEPTION`, `FETCH_ASSOC`). Throws `RuntimeException` if `db.name` is missing. Do not refactor `db/seed.php`.
2. `App\Auth\Token` — `generate(): string` (64 hex) and `hash(string $token): string` (`hash('sha256', ...)`); `api-token-guard` reuses `hash()`.
3. `App\Auth\LoginHandler` — `__construct(Closure $connect, int $ttlHours = 8)` (`$connect(): PDO`, called lazily after validation; `$ttlHours < 1` → `InvalidArgumentException`); `static fromConfig(array $config): self` (reads `auth.token_ttl_hours` as in the Contract; `$connect` = `fn () => Connection::fromConfig($config['db'] ?? [])`); `__invoke(Request $request): array` implementing the Contract. Queries select explicit columns only. No I/O, no logging.
4. `src/Api/routes.php` — `'login' => static fn (Request $r): array => LoginHandler::fromConfig(Config::loadDefault())($r)`. Requiring the file must not load config or connect (loading happens inside the handler), so the front controller and the other paths stay config-free.
5. Tests as listed below; update the two outdated assertions narrowly.

## Expected File Changes

- `src/Db/Connection.php` — create.
- `src/Auth/Token.php`, `src/Auth/LoginHandler.php` — create (new `src/Auth/` directory).
- `src/Api/routes.php` — modify; register `login`, update header comment.
- `tests/api/login_test.php` — create (connection-free + live + HTTP tests).
- `tests/api/router_test.php` — modify only the "route table ships empty" test → keys are exactly `['login']`, all valid, `new Router($routes)` succeeds.
- `tests/api/http_test.php` — modify only `'/api/login?x=1'` → `'/api/no-such-endpoint?x=1'`.
- `ARCHITECTURE.md`, `CONSTRAINTS.md`, `docs/technical-discovery.md`, `docs/risks-and-open-questions.md` — see below.
- `feature_list.json` (only the `api-login` entry), `PROGRESS.md` (append only an `api-login` section).

## Visual Design Impact

- UI involved: no. The messages are Spanish and UI-safe for `ui-login`, which shows `INVALID_CREDENTIALS` as its bad-credentials panel (a 401 from `login` is not an expired session).

## Durable Documentation Impact

- `ARCHITECTURE.md`: update — layout (`src/Auth/`, `src/Db/Connection.php`); API section: `login` contract, routes load config lazily inside handlers; Database: `auth_tokens` times are UTC written by `UTC_TIMESTAMP()`, compare with `UTC_TIMESTAMP()`; Verification: new test file.
- `CONSTRAINTS.md`: update — add: store tokens only as `hash('sha256')` hex in `auth_tokens.token_hash`, return the raw token only in the `login` response, never log/store it; login failures return the same 401 body for unknown user and wrong password; never log or echo passwords. `auth_tokens` times are UTC.
- `AGENTS.md`: not needed — workflow unchanged.
- `docs/technical-discovery.md`: update the Authentication bullet (8 h, UTC expiry, response shape pointer).
- `docs/risks-and-open-questions.md`: move "Token lifetime" to decided (8 h from `auth.token_ttl_hours`, no refresh).

## Implementation Plan

1. Create `Connection`, `Token`, `LoginHandler`.
2. Register `login` in `routes.php`; fix the two outdated test assertions.
3. Write `tests/api/login_test.php`; run `php tests/run.php login`, then `./init.sh`.
4. Manual smoke on port 8104; update docs, the feature entry and `PROGRESS.md`.

## Implementation Tasks

- [ ] `src/Db/Connection.php`, `src/Auth/Token.php`, `src/Auth/LoginHandler.php` per the Contract.
- [ ] `src/Api/routes.php` registers `login` lazily.
- [ ] Connection-free tests: Scenario 4 table (factory call counter stays 0); TTL rules (`fromConfig` absent → 8, `0`/`'8'`/`-1` → exception without connecting; constructor `0` → `InvalidArgumentException`); `Token::generate` matches `/^[0-9a-f]{64}$/D` and 100 calls are distinct; `Token::hash` = `hash('sha256')`; Scenario 7 via `Router` with a throwing factory and a capturing logger; source scan: `src/Auth/*.php` contain no `error_log`, `echo`, `print`, `var_dump`, `print_r`, `header(`, `exit`.
- [ ] Live tests (guarded, SKIP line otherwise): Scenarios 1, 2, 3, 5, plus `new LoginHandler($connect, 1)` gives `TIMESTAMPDIFF` = 3600. Users come from `Seeder::run($pdo, db/seed.sql, <random passwords>)`; the real `config/config.php` passwords are never read.
- [ ] HTTP test (guarded): Scenario 6 on `start_dev_server(APP_ROOT . '/public')`; the server uses `config/config.php`, i.e. the same `hm_api_login`; assert the stored hash of the returned token. Re-apply `db/schema.sql` at the end (baseline).
- [ ] Router/http test fixes; docs; `feature_list.json` evidence; `PROGRESS.md` section.

## Verification Plan

- `php tests/run.php login` → all pass, no SKIP (config names `hm_api_login`).
- `php tests/run.php api` and `./init.sh` → gate passed, 0 failures (baseline 94 tests + new ones).
- Interpretation of `feature_list.json` "valid seed credentials": seed-shaped users created by the tests (`Seeder::run` with random per-run passwords, the four seeded usernames), **not** the real passwords in `config/config.php seed.technician_passwords`. No test, script or output may read, print, log or commit those real passwords.
- Manual smoke (port 8104, database `hm_api_login` only): with a throwaway script in the session scratchpad that requires `src/bootstrap.php` and `tests/lib/db.php`, apply `db/schema.sql` and run `Seeder::run` with an in-memory array of obviously fake passwords (no config file written, nothing printed but counts). Start `php -S 127.0.0.1:8104 -t public`, then with curl (or PHP's HTTP client if curl is denied): `POST /api/login` good → 200; wrong → 401; `{}` → 422; `GET` → 405. Check with the mysql client (`--defaults-extra-file=config/mysql.cnf hm_api_login`) that `token_hash` is the SHA-256 of the returned token and `TIMESTAMPDIFF(HOUR, created_at, expires_at)` = 8. Stop the server, re-apply `db/schema.sql` (baseline), and report that the user can re-run `php db/seed.php` themselves.
- E2E: no browser E2E harness exists; the HTTP test over `php -S` covers the API flow.
- `./init.sh` stays non-blocking; no changes to it.

## Evidence To Capture

- Test counts from `php tests/run.php login` and `./init.sh` (exit code, totals).
- Manual smoke status lines and response bodies with the token shown only as length/format (no raw token or password in evidence), the SHA-256 match result as yes/no, the TTL query result.
- Negative check (temporary, reverted): storing the raw token instead of its hash, or a different 401 message for unknown users, makes a test FAIL.
- `git status` showing no `config/config.php`/`config/mysql.cnf`; no password, hash or raw token in any changed file or output.

## Validator Checklist

- [ ] Scope: only the files listed; `api-token-guard` / `api-logout` behavior not added; no commits or pushes.
- [ ] Contract holds: 200 shape, 401 identical for all bad-credential cases, 422 fields, UTC times, exact TTL, hash-only storage.
- [ ] No test depends on the real technician passwords; none printed, logged or committed.
- [ ] Requiring `routes.php` loads no config and opens no connection.
- [ ] `./init.sh` passes; live tests ran on `hm_api_login`; DB left at baseline; no `php.exe` left.
- [ ] Docs updated as listed; only the `api-login` entry of `feature_list.json` changed; `PROGRESS.md` append-only.

## Open Questions

- None blocking. Defaults taken (reversible): 422 `VALIDATION_ERROR` for missing fields (first use of the validation shape; later features should reuse it), case-insensitive trimmed username, UTC token times, `user` object in the response, expired tokens are not purged by login.
