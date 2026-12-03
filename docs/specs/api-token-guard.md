# Feature Implementation Spec: Protected endpoints reject missing or expired tokens

## Source Feature

- `id`: api-token-guard
- `area`: auth
- `depends_on`: api-login (accepted)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`
- Worktree: branch `feature/api-token-guard` (base `poc-mvp`), database `hm_api_token_guard`, manual dev server port 8105.

## Goal

Build the one mechanism that protects every API endpoint except `login`. A protected endpoint gets 401 JSON when the `Authorization: Bearer <token>` header is missing, malformed, unknown or expired. With a valid token, the handler gets the authenticated technician (`id`, `first_name`, `last_names`) on the `Request`. Tokens are looked up only by `Token::hash()` and checked with `expires_at > UTC_TIMESTAMP()`. Every token belongs to a technician (no service account, ADR 0002).

This feature adds **no production endpoint**. Its protected test endpoint (`guard-probe`) exists only in tests (see Technical Approach 5). Later features (`api-location-catalog` first) register real protected endpoints with the wrapper built here.

## Non-Goals

- Real catalog or work-order endpoints, `get-current-user`/`me` (see Open Questions), logout/revocation (`api-logout`), UI handling of 401 (`ui-login`, `ui-app-shell`).
- Refresh, sliding expiry, `last_used_at`, deleting expired tokens, rate limiting, per-endpoint permissions or roles.
- Tokens in the body, query string or cookies. Only the `Authorization` header is read.
- `WWW-Authenticate` response header (it would need header support in `ApiError`; not needed by our own frontend).
- Changing `db/schema.sql`, `db/seed.*`, `config/config.example.php`, `LoginHandler` or the `login` contract.
- Changing XAMPP Apache config or the Alias (read-only machine services).

## Job Story

When the app calls any API endpoint after login,
I want the backend to accept my token and know who I am, and to refuse any request without a live token,
so the hotel's data and actions are reachable only by a logged-in technician, and work orders can record who did what.

## Users And Permissions

- Anyone without a valid token: may call only `login`; every other registered endpoint answers 401.
- A technician with a live token (`expires_at > UTC_TIMESTAMP()`): may call every endpoint (one role, `docs/technical-discovery.md`). The handler sees the technician from the token, never from the body.

## Contract (load-bearing; every later API feature and the frontend rely on it)

- **Transport:** header `Authorization: Bearer <token>`. The value is trimmed and split on one or more spaces into exactly two parts. The scheme is compared case-insensitively with `Bearer`. The token must match `^[0-9a-f]{64}$` (lowercase hex, as `login` issues). Anything else counts as no token.
- **Lookup (only for a well-formed token):** one prepared query with explicit columns, e.g.
  `SELECT u.id, u.first_name, u.last_names FROM auth_tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = ? AND t.expires_at > UTC_TIMESTAMP()`
  bound to `Token::hash($token)`. Never `NOW()` or PHP time. Never the raw token in SQL. No writes.
- **401 (one identical body for every case: missing header, empty, wrong scheme, malformed, unknown, expired, `expires_at` equal to now):**
  `{"error":{"code":"UNAUTHENTICATED","message":"Tu sesión no es válida o ha caducado. Vuelve a iniciar sesión."}}`
  The handler is not called. For a missing or malformed header, config is not loaded and no DB connection is opened.
- **Check order** for a protected endpoint: 405 method → 404 endpoint → 400 body (Router, unchanged) → 401 token → handler (its own 422/404/...). A 404 never depends on the token.
- **Success:** the handler receives a `Request` whose `user` is an `App\Auth\AuthenticatedUser` (`id` int, `firstName`, `lastNames`; `toArray()` → `{"id","first_name","last_names"}`, the same shape as `login`'s `user`). It never holds the username, password hash, token or token hash.
- **Failures:** config or DB errors during the lookup → the Router's 500 `INTERNAL_ERROR` with its one log line. Nothing else is logged. The token and its hash never appear in a response, log line or test failure message.
- **`login`** stays public and ignores `Authorization`.

## Acceptance Scenarios

### Scenario 1: missing or malformed header → 401 without touching config or DB
Given a protected probe handler with a counting guard factory
When the request has no `Authorization`, `""`, `Bearer`, `Bearer `, `Basic <64hex>`, `Token <64hex>`, `<64hex>` alone, `Bearer <63hex>`, `Bearer <65hex>`, `Bearer <64 uppercase hex>`, `Bearer <64hex> extra`, `Bearer <64 non-hex chars>`, or only `{"token":"<valid>"}` in the body
Then each gets the identical 401 `UNAUTHENTICATED` body, the handler is never called and the guard factory is called 0 times.

### Scenario 2: unknown token → 401
Given a seeded schema with one valid token for `jgarcia`
When the header carries a well-formed token that was never issued
Then 401 with the identical body; the handler is not called.

### Scenario 3: expired tokens → 401 (UTC, strict)
Given rows inserted directly with known raw tokens: `expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND`, `- INTERVAL 1 DAY`, and `= UTC_TIMESTAMP()` (computed in the same statement)
When each token is used
Then 401 with the identical body.

### Scenario 4: valid tokens → handler gets the technician
Given a token from a real `LoginHandler` call for `jgarcia` (random per-run password), a token inserted for `srodriguez` expiring in 30 minutes (UTC), and `bearer` in lowercase with extra spaces
When the probe is called
Then 200 and the probe echoes `{"user":{"id":1,"first_name":"Juan","last_names":"García Solo"}}` / `{"id":4,...}` for the right technician; the body sent by the client cannot change the user (`{"user_id":2}` is ignored). The 30-minute token catches a `NOW()` mistake when the DB session time zone is ahead of UTC (Spain: UTC+1/+2).

### Scenario 5: errors leak nothing
Given a well-formed sentinel token and a guard factory whose connection throws
When the probe is called through the `Router`
Then 500 `INTERNAL_ERROR`, one log line, and neither the response nor the log line contains the token or its hash.

### Scenario 6: every real endpoint except `login` is protected
When `src/Api/routes.php` is required
Then every handler except `login` is an `App\Auth\ProtectedEndpoint` and `login` is not. No `guard-probe` route exists in production. Requiring the file still loads no config, `LoginHandler`, `Connection` or `TokenGuard`.

### Scenario 7: over HTTP (php -S)
Given `php -S` serving the test docroot `tests/fixtures/token-guard-docroot` (real routes plus `guard-probe`) with this worktree's config
When `POST /api/login` with seeded test credentials, then `POST /api/guard-probe` with `Authorization: Bearer <token>`, without the header, with an expired token, and `GET /api/guard-probe`
Then 200 with the user (and the three standard headers), 401, 401, and 405 `Allow: POST`. Over `public/`, `POST /api/guard-probe` is 404.

## Repository Research

### Files Inspected

- `AGENTS.md`, `CONSTRAINTS.md`, `ARCHITECTURE.md` (API, Database, Verification), `PROGRESS.md`, `feature_list.json` (`api-token-guard`, `api-login`, `ui-login`, `ui-app-shell`, `api-logout`, catalog features).
- `docs/technical-discovery.md` (Authentication), `DESIGN.md` (expired session: any 401 → login with info panel), `docs/specs/api-login.md` (UTC and hash contract), `docs/specs/api-post-json-router.md`.
- `src/Api/{Router,Request,ApiError,routes}.php`, `public/api/index.php`, `public/api/.htaccess`, `src/Auth/{Token,LoginHandler}.php`, `src/Db/Connection.php`.
- `db/schema.sql` (`auth_tokens`: `token_hash CHAR(64)` unique, `expires_at` indexed, cascade on user delete), `config/config.example.php` (`auth.token_ttl_hours`).
- `tests/api/{login,router,http}_test.php`, `tests/lib/{dev_server,db}.php`.

### Existing Patterns To Follow

- Lazy config: route handlers load `Config::loadDefault()` and connect only when called (`routes.php` `login`); `LoginHandler` takes a `Closure(): PDO` and has `fromConfig()`.
- Errors only via `ApiError`; no I/O in `src/Auth/` (the source scan in `tests/api/login_test.php` globs `src/Auth/*.php`, so it covers the new files automatically).
- Tests: connection-free first, then `test_db_skip_reason()` guard with one `SKIP tests/api/token_guard_test.php (live tests): <reason>` line; users from `Seeder::run` with random per-run passwords; secrets compared with `assert_true` and a label only; last live test re-applies `db/schema.sql`.
- `Request::headersFromServer` already maps `HTTP_AUTHORIZATION` to `authorization` (`tests/api/router_test.php`).

### Current Gaps

- `Request` has no user; `http_request()` cannot send extra headers.
- Apache + mod_php may hide `Authorization` from PHP; nothing passes it through yet. Unverifiable before merge (the XAMPP Alias points at the main checkout).

## Technical Approach

1. **`App\Auth\AuthenticatedUser`** (`src/Auth/AuthenticatedUser.php`): final, readonly `int $id`, `string $firstName`, `string $lastNames`; `toArray(): array{id,first_name,last_names}`.
2. **`App\Api\Request`**: add a 5th constructor parameter `public readonly ?AuthenticatedUser $user = null`, `withUser(AuthenticatedUser $user): self` (new instance, same fields) and `requireUser(): AuthenticatedUser` (throws `LogicException` → 500 if null). In `headersFromServer`, when there is no `HTTP_AUTHORIZATION` but `REDIRECT_HTTP_AUTHORIZATION` is set, map it to `authorization` (Apache rewrite case). Existing callers stay valid.
3. **`App\Auth\TokenGuard`** (`src/Auth/TokenGuard.php`): `__construct(Closure $connect)`; `static fromConfig(array $config): self` (connect = `Connection::fromConfig($config['db'] ?? [])`, lazy); `static bearerToken(Request $request): ?string` (the transport rule, no I/O); `userForToken(string $token): ?AuthenticatedUser` (the lookup query); `static unauthenticated(): ApiError` (the 401).
4. **`App\Auth\ProtectedEndpoint`** (`src/Auth/ProtectedEndpoint.php`): final invokable `__construct(Closure $guardFactory, callable $handler)` with `Closure(): TokenGuard`; `static fromDefaultConfig(callable $handler): self` (factory = `TokenGuard::fromConfig(Config::loadDefault())`); `__invoke(Request $request): array`: token = `bearerToken()` → null → throw 401 (factory not called); `userForToken()` → null → throw 401; else `return ($this->handler)($request->withUser($user))`. The `Router` stays unchanged.
5. **Registration rule:** in `src/Api/routes.php`, every endpoint except `login` is written as `'<name>' => ProtectedEndpoint::fromDefaultConfig(static fn (Request $r): array => ...)`. Update the header comment with this rule and an example. No route is added in this feature. Scenario 6's test enforces the rule for every later feature.
6. **Test endpoint:** `guard-probe` (handler returns `['user' => $r->requireUser()->toArray()]`, counting calls where needed). It is built in-process in `tests/api/token_guard_test.php`, and for HTTP in a test-only docroot `tests/fixtures/token-guard-docroot/api/index.php`. That file mirrors `public/api/index.php` (bootstrap, try/catch → 500), but its route table is `require APP_ROOT . '/src/Api/routes.php'` plus `guard-probe` wrapped with `ProtectedEndpoint::fromDefaultConfig`. `php -S` falls back from `/api/guard-probe` to `api/index.php` (verified in `api-post-json-router`). It is never under `public/` and never served by Apache.
7. **Apache pass-through:** in `public/api/.htaccess`, inside `<IfModule mod_rewrite.c>` after `RewriteEngine On` and before the existing rules, add `RewriteCond %{HTTP:Authorization} .` + `RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]` with a comment. Together with the `REDIRECT_HTTP_AUTHORIZATION` mapping (step 2), this covers mod_php under the Alias. A real Apache check is deferred (see Verification).
8. **`tests/lib/dev_server.php`**: `http_request(string $method, string $url, ?string $body = null, array $headers = [])`. It appends `"Name: value\r\n"` lines. Existing calls are unchanged.

## Expected File Changes

- `src/Auth/AuthenticatedUser.php`, `src/Auth/TokenGuard.php`, `src/Auth/ProtectedEndpoint.php`: create.
- `src/Api/Request.php`: modify (`user`, `withUser`, `requireUser`, `REDIRECT_HTTP_AUTHORIZATION` mapping).
- `src/Api/routes.php`: modify the header comment only (registration rule); still only `login`.
- `public/api/.htaccess`: modify (Authorization pass-through).
- `tests/fixtures/token-guard-docroot/api/index.php`: create (test-only front controller).
- `tests/api/token_guard_test.php`: create.
- `tests/lib/dev_server.php`: modify (`$headers` parameter).
- `tests/api/router_test.php`: add one `Request` test (`withUser` immutability, `requireUser` throws when null, `REDIRECT_HTTP_AUTHORIZATION` mapping, `HTTP_AUTHORIZATION` wins when both exist). Existing assertions are unchanged.
- Docs: see below. `feature_list.json` (only the `api-token-guard` entry), `PROGRESS.md` (append only an `api-token-guard` section).

## Visual Design Impact

- UI involved: no. The 401 message is Spanish and UI-safe. `DESIGN.md` already says any 401 from a protected endpoint sends the user to login with its own info panel.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Layout: the new `src/Auth/` classes and `tests/fixtures/`. API: token guard contract, check order with 401, `Request::user`/`requireUser`, the registration rule, `.htaccess` Authorization pass-through. Verification: the new test file and fixture docroot.
- `CONSTRAINTS.md`: update. Add: every endpoint except `login` **MUST** be registered wrapped in `App\Auth\ProtectedEndpoint` (enforced by `tests/api/token_guard_test.php`). Handlers **MUST** take the acting user only from `Request::requireUser()`, never from the body. Tokens are read only from `Authorization: Bearer`. Every token failure gets the same 401 `UNAUTHENTICATED` body. Test-only endpoints **MUST** live only in `tests/fixtures/`, never in `src/Api/routes.php` or `public/`.
- `AGENTS.md`: not needed. The workflow is unchanged.
- `docs/technical-discovery.md`: update the Authentication bullets (Bearer header, 401 code, guard pointer).
- `docs/risks-and-open-questions.md`: add the risk "Authorization header under XAMPP mod_php unverified until the first real protected endpoint is merged".

## Implementation Plan

1. `AuthenticatedUser`, `Request` changes, `TokenGuard`, `ProtectedEndpoint`.
2. `http_request` headers param, fixture docroot, `.htaccess` rule, `routes.php` comment.
3. `tests/api/token_guard_test.php` (Scenarios 1-7) and the `Request` test in `router_test.php`. Run `php tests/run.php token_guard`, `php tests/run.php api`, then `./init.sh`.
4. Manual smoke on 8105, negative checks, docs, feature entry, `PROGRESS.md`.

## Implementation Tasks

- [ ] Classes per the Contract and Technical Approach 1-4; no I/O in `src/Auth/`.
- [ ] Connection-free tests: Scenario 1 table (identical raw bodies, handler and factory counters 0); `bearerToken` accepts `bearer`/`BEARER`, surrounding and repeated spaces; Scenario 5 with a capturing logger; Scenario 6 via a subprocess like login_test's (route classes, no `TokenGuard`/`Config` loaded).
- [ ] Live tests (guarded): Scenarios 2, 3, 4. Insert known tokens with `INSERT ... VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL ? SECOND)` using `Token::hash()`. The guard is built with `new TokenGuard(static fn (): PDO => test_db_connect())`. A row for a user that is then deleted (cascade) gives 401.
- [ ] HTTP test (guarded): Scenario 7, `start_dev_server(APP_ROOT . '/tests/fixtures/token-guard-docroot')` and `stop_dev_server` in `finally`; the 404 check on `public/`; re-apply `db/schema.sql` at the end.
- [ ] `.htaccess`, `routes.php` comment, docs, evidence.

## Verification Plan

- Database: `hm_api_token_guard` only. Create it once if missing: `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf -e "CREATE DATABASE IF NOT EXISTS hm_api_token_guard CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"`. `config/config.php` `db.name` must be `hm_api_token_guard`. Never `hotel_maintenance` or another worktree's database.
- `php tests/run.php token_guard` → all pass, no SKIP. `php tests/run.php api` → 0 failures (login tests unchanged and green).
- `./init.sh` → gate passed, 0 failures (baseline 107 tests + new ones); it stays unchanged and non-blocking.
- Negative checks (temporary, reverted, each must make a test FAIL): `NOW()` instead of `UTC_TIMESTAMP()` (only detectable when the DB session time zone is ahead of UTC; record the observed `SELECT TIMEDIFF(NOW(), UTC_TIMESTAMP())`); `>=` instead of `>`; querying by raw token instead of `Token::hash()`; `ProtectedEndpoint` calling the handler without a user; a route added to `routes.php` without the wrapper.
- Manual smoke on port 8105: a scratchpad script applies `db/schema.sql` to `hm_api_token_guard` and runs `Seeder::run` with in-memory, obviously fake passwords (no config file written, nothing printed but counts). Then `php -S 127.0.0.1:8105 -t tests/fixtures/token-guard-docroot`, and with curl, or PHP's HTTP client if curl is denied: login → 200; `guard-probe` with Bearer → 200 user; without → 401; garbage token → 401; after `UPDATE auth_tokens SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND` (mysql client) → 401; GET → 405. Stop the server, check `tasklist /FI "IMAGENAME eq php.exe"`, then re-apply `db/schema.sql` (baseline).
- XAMPP Apache (`http://localhost/devexpertai/`): not run in this feature. There is no production protected endpoint, and the Alias serves the main checkout. Record it as a post-merge check for `api-location-catalog`: a request with a valid Bearer token gets 200, without → 401.
- E2E: no browser harness exists; the in-process and `php -S` tests cover the API flow.
- Secrets: the real `seed.technician_passwords` in `config/config.php` are never read, printed or logged. Tokens and hashes are not recorded in evidence; show only their format or length.

## Evidence To Capture

- Test totals and exit codes of `php tests/run.php token_guard`, `php tests/run.php api` and `./init.sh`.
- Negative check results (which test failed) and the `TIMEDIFF` value.
- Manual smoke status lines and bodies (token redacted), and the `tasklist` result.
- `git status`: no `config/config.php`, `config/mysql.cnf` or scratch files. No password, raw token or hash in changed files.

## Validator Checklist

- [ ] Scope: files as listed; no production endpoint added; `Router`, `LoginHandler`, schema and seed untouched; no commit or push by the implementer.
- [ ] Contract: Bearer parsing rules, one identical 401 body, check order, strict `> UTC_TIMESTAMP()`, lookup by `Token::hash()` only, user shape without username or hash.
- [ ] Missing or malformed header → no config load and no connection (factory counter 0).
- [ ] Scenario 6 test would fail for an unwrapped route; requiring `routes.php` still loads nothing.
- [ ] `guard-probe` exists only under `tests/`; `public/` returns 404 for it.
- [ ] `./init.sh` passes with live tests on `hm_api_token_guard`; DB left at baseline; no `php.exe` left.
- [ ] Docs updated as listed; only the `api-token-guard` entry of `feature_list.json` changed; `PROGRESS.md` append-only.

## Open Questions

- **Real `get-current-user` endpoint?** (not blocking). It would return the token's user and let `ui-login` check "opening an app page without a valid token redirects to login" with one call. It would also allow the XAMPP Authorization check right after this merge. Default: not added here (scope). Decide when planning `ui-login`.
- Defaults taken (reversible): code `UNAUTHENTICATED` and its message; no distinction between missing, unknown and expired; 400 for bad JSON comes before 401; no `WWW-Authenticate` header; expired rows are not purged.
