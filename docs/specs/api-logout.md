# Feature Implementation Spec: Logout revokes the token

## Source Feature

- `id`: api-logout
- `area`: auth
- `depends_on`: `api-token-guard`
- `status`: not_started (at planning time)
- `source`: `feature_list.json`

## Goal

Protected `POST api/logout` revokes the token used in the request. The same token then gets 401 `UNAUTHENTICATED` from the guard on its next request; every other token (other technicians, and other sessions of the same technician) keeps working. This is the server half of logout; `ui-logout` (later) calls it.

## Non-Goals

- No UI, no `auth.js` change, no side-menu logout (`ui-logout`).
- No "log out everywhere" / revoke other sessions, no token listing, no expired-row cleanup job.
- No MCP tool and no read tool (ADR 0002: tools are read-only), no LLM call.
- No schema change and no new config key.
- No new error code and no change to the guard or to `login`.

## Job Story

When I finish my shift or leave a shared device,
I want to sign out,
so I can be sure nobody can keep using my token.

## Users And Permissions

- Any technician with a live token. The token to revoke is only the bearer token of the request; the body is ignored (no `token`, `user_id` or similar is read, so nobody can revoke another session).

## Contract

- `POST api/logout`, body ignored (empty, `{}` or any object). Registered as a `ProtectedEndpoint`.
- Success: 200 `{"logged_out":true}` (exactly this one key; no token, hash or user data).
- Check order (existing): 405 (non-POST, `Allow: POST`) -> 404 -> 400 `INVALID_JSON` (unreadable body only) -> 401 `UNAUTHENTICATED` (missing, malformed, unknown, expired, already-revoked token) -> handler. No 422 (no input) and no other error code; failures of config/DB are the Router's 500.
- Second logout with the same token: the guard finds no row and answers 401 before the handler runs; the handler is not idempotent-by-design, the guard makes it so.

## Revocation Choice (documented decision)

**Delete the `auth_tokens` row**: `DELETE FROM auth_tokens WHERE token_hash = ?` bound to `Token::hash($token)`.

- It is what `db/schema.sql` and ARCHITECTURE.md Database already state ("logout deletes the row"), so no schema or guard change is needed: `TokenGuard::userForToken()` selects by hash, finds nothing, returns null, 401. A deleted token is indistinguishable from an unknown one (the single 401 body).
- Alternative (rejected): set `expires_at = UTC_TIMESTAMP()`. It also satisfies the guard (`expires_at > UTC_TIMESTAMP()` is false), but leaves dead rows and needs the strict-`>` boundary to hold in the same second; deletion is simpler and obviously correct.
- Only the row of the presented token is deleted (the hash is `UNIQUE`), so other sessions are untouched. A concurrent double logout is harmless: both pass the guard, one deletes, the other deletes 0 rows; both return 200. The affected-row count is not inspected.

## Acceptance Scenarios

### Scenario 1: token works, logout, token dead

Given a technician logged in (token T)
When `POST api/get-users` with T, then `POST api/logout` with T, then `POST api/get-users` with T
Then 200, 200 `{"logged_out":true}`, then 401 `UNAUTHENTICATED` (standard Spanish message), and the `auth_tokens` row for `Token::hash(T)` is gone.

### Scenario 2: other tokens survive

Given two live tokens T1 and T2 of the same user (two logins) and a token T3 of another user
When T1 logs out
Then T2 and T3 still get 200 on a protected endpoint and their rows still exist.

### Scenario 3: second logout

Given T already logged out
When `POST api/logout` with T again
Then 401 `UNAUTHENTICATED`, the handler does not run, nothing changes.

### Scenario 4: no or bad token

Given no `Authorization`, a malformed header, an unknown 64-hex token, or an expired token
When `POST api/logout`
Then the identical 401 `UNAUTHENTICATED` body, and no row is deleted (a live token in the table is untouched).

### Scenario 5: router rules

- `GET api/logout` -> 405 + `Allow: POST`; unreadable JSON body (`{bad`, `[1]`) with a valid token -> 400 `INVALID_JSON` and the token is NOT revoked (400 comes before the guard).
- Body ignored: `{"token":"<other token>","user_id":2}` with T revokes only T.
- Near-miss names (`logout/`, `log-out`, `Logout`) -> 404.

### Scenario 6: secrets

No raw token or hash appears in the response, in any `error_log` line, or in the handler source other than via `Token::hash()`; the handler does no logging or output.

## Repository Research

### Files Inspected

- `db/schema.sql` — `auth_tokens(id, user_id, token_hash CHAR(64) UNIQUE, created_at, expires_at)`, FK to `users` ON DELETE CASCADE; no `revoked` column (none needed).
- `src/Auth/TokenGuard.php` — `bearerToken($request)` (public static) extracts the well-formed token; `userForToken()` SELECT by hash with `expires_at > UTC_TIMESTAMP()`; `unauthenticated()` is the single 401.
- `src/Auth/ProtectedEndpoint.php` — runs the guard, passes `$request->withUser($user)` to the handler; the token itself is not passed, so the handler re-reads it with `TokenGuard::bearerToken($request)`.
- `src/Auth/LoginHandler.php` — pattern: `final class`, `__construct(Closure $connect)`, `fromConfig(array $config)` building `Connection::fromConfig($db)`, `__invoke(Request): array`, lazy connection, no I/O or logging.
- `src/Auth/Token.php` — `hash()` (SHA-256 hex); `src/Api/routes.php` — 13 routes today, handlers `ProtectedEndpoint::fromDefaultConfig(static fn (Request $r): array => X::fromConfig(Config::loadDefault())($r))`.
- `docs/specs/api-login.md`, `docs/specs/api-token-guard.md` (read for contract/test style), `ARCHITECTURE.md` (Database "Auth tokens", API "Token guard", layout), `CONSTRAINTS.md` (token storage, UTC, route/ApiError rules), `docs/technical-discovery.md` line 55 (`POST /logout` revokes the token), `tests/api/*.php` (route pins, below), `tests/api/token_guard_test.php` and `work_order_summary_test.php` (fixtures: `$freshSeeded`, `$insertToken`, `$call`, `$realRouter`, `$runPhp`, php -S smoke).

### Existing Patterns To Follow

- Handler class next to the token code in `src/Auth/`; routes registered only in `src/Api/routes.php` as `ProtectedEndpoint`; errors only via `ApiError`; handlers never echo/header/exit; bodies and headers never logged.
- Tests need a seeded `hm_*` database with real technician passwords only for login-based flows; the token-guard tests insert tokens directly with `Token::hash()` and `UTC_TIMESTAMP() + INTERVAL`, which is simpler and secret-free. Reuse that.

### Current Gaps

- No logout handler or route. The `auth_tokens` writer today is only `LoginHandler` (INSERT). Not inspected: `public/assets/js/auth.js` (out of scope).

## Technical Approach

1. `src/Auth/LogoutHandler.php` (`final class App\Auth\LogoutHandler`, same shape as `LoginHandler`): constructor `Closure $connect`; `fromConfig(array $config)` with `Connection::fromConfig($db)`; `__invoke(Request $request): array`:
   - `$token = TokenGuard::bearerToken($request)`; if null (cannot happen behind the guard, defensive) `throw TokenGuard::unauthenticated()`.
   - `$pdo = ($this->connect)()`; prepared `DELETE FROM auth_tokens WHERE token_hash = ?` with `[Token::hash($token)]`; return `['logged_out' => true]`.
   - No logging, no output, no raw token kept beyond the local variable. Do not use `$request->requireUser()` for anything but nothing is needed from it.
2. `src/Api/routes.php`: add `'logout' => ProtectedEndpoint::fromDefaultConfig(static fn (Request $request): array => LogoutHandler::fromConfig(Config::loadDefault())($request))` (append after `update-work-order`) plus the `use App\Auth\LogoutHandler;` import and a one-line comment. Requiring the file must still load no config or class.
3. Docs (below) and tests.

## Expected File Changes

- `src/Auth/LogoutHandler.php` — create.
- `src/Api/routes.php` — modify; register `logout` (14th route, last).
- `tests/api/logout_test.php` — create; Scenarios 1-6 (in-process Router with the real route table and the real guard against the live DB, plus one `php -S` smoke over `public/` on a free port via the existing `tests/lib/dev_server.php` helpers; the task's manual port is 8131).
- Existing tests that pin the route list — modify to append `'logout'` (list) or `'logout' => true` (protected map). Ten files, one line each:
  - `tests/api/router_test.php` (~line 196, `array_keys($routes)` list)
  - `tests/api/login_test.php` (~line 204, `keys` list)
  - protected maps: `tests/api/create_work_order_test.php` (~155), `location_catalog_test.php` (~128), `typology_catalog_test.php` (~177), `user_catalog_test.php` (~116), `work_order_detail_test.php` (~193), `work_order_inference_test.php` (~249), `work_order_list_test.php` (~174), `work_order_summary_test.php` (~157; also its title "exactly the thirteen" -> fourteen, ~140).
  - The implementer must grep `tests/` for `'update-work-order'` to catch any other pin; `tests/api/token_guard_test.php` Scenario 6 iterates the table generically and needs no change.
- `ARCHITECTURE.md`, `CONSTRAINTS.md` — modify (below). `PROGRESS.md` and `feature_list.json` — implementer session log and evidence as usual.

## Visual Design Impact

- UI involved: no. Design source: not applicable. New design artifact: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Layout line for `Auth/` (add `LogoutHandler (POST api/logout, see API)`); API section: new "**`logout`**" bullet after the token-guard bullet (contract above, revocation by row delete, 401 on reuse, body ignored, other tokens unaffected); Database "Auth tokens" line: say `logout` (`App\Auth\LogoutHandler`) deletes the row by `token_hash`; Verification list: mention `tests/api/logout_test.php` where tests are listed.
- `CONSTRAINTS.md`: update. Add one rule: the only writers of `auth_tokens` are `src/Auth/LoginHandler` (insert) and `src/Auth/LogoutHandler` (delete by the hash of the request's own bearer token); never from `src/Catalog/`, `src/Tools/`, `src/Mcp/`, `mcp/`; logout MUST NOT take the token or user from the body.
- `AGENTS.md`: not needed (no workflow change).
- `docs/technical-discovery.md` line 55 already says `POST /logout` revokes the token: not needed (optionally add "deletes its row"). `docs/specs/api-token-guard.md` and `api-login.md`: not changed (accepted specs).

## Implementation Plan

1. Write `LogoutHandler`; register the route.
2. Update the ten route pins so the existing suite is green.
3. Write `tests/api/logout_test.php`.
4. Update docs, run the gate and the manual smoke.

## Implementation Tasks

- [ ] Create `src/Auth/LogoutHandler.php` per Technical Approach.
- [ ] Register `logout` in `src/Api/routes.php` (import + route + comment).
- [ ] Append `logout` to the route pins in the ten test files listed above.
- [ ] Create `tests/api/logout_test.php` (see Verification).
- [ ] Update `ARCHITECTURE.md` and `CONSTRAINTS.md`.
- [ ] Run `./init.sh`, the manual smoke, record evidence in `feature_list.json` / `PROGRESS.md`.

## Verification Plan

- Database `hm_api_logout`: create once (`CREATE DATABASE IF NOT EXISTS hm_api_logout CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci` via `config/mysql.cnf`); tests apply the schema themselves. Do not print `config/config.php`.
- `php tests/run.php logout` — tests in `tests/api/logout_test.php`:
  - Scenarios 1-4 live (insert tokens with `Token::hash()`, call through the real Router + `ProtectedEndpoint`): before/after 200/200/401; row count for the hash 1 -> 0; sibling session and other-user tokens still 200 and rows intact; second logout 401 and a counting handler spy or unchanged row count proves nothing else changed; no/malformed/unknown/expired token 401 with a live row untouched.
  - Scenario 5: GET 405 + `Allow`, `{bad` and `[1]` -> 400 with the token still valid, body keys ignored, near-miss names 404.
  - Scenario 6 / source scan: `LogoutHandler.php` has no `echo`, `error_log`, `header(`, `exit`, `var_dump`, no `SELECT *`; the response body of a success contains no 64-hex string; the only SQL is the one prepared `DELETE ... WHERE token_hash = ?`.
  - Route table: `routes.php` has `logout` as a `ProtectedEndpoint`; requiring it loads no config/guard/handler class (covered by the updated pins).
  - One `php -S` end-to-end over `public/` (free port; manual runs use 8131): login (needs seed passwords; if unavailable in the environment, insert a token row instead) -> protected call 200 -> `api/logout` 200 `{"logged_out":true}` -> same token 401 -> `GET api/logout` 405. Leaves the baseline schema; no `php.exe` left (`tasklist`).
- `./init.sh` — exit 0 (syntax of all files + full suite incl. the ten updated pins). It must not start servers.
- Manual (optional): `php -S 127.0.0.1:8131 -t public` with the same flow; curl commands must not echo tokens into recorded evidence (record only statuses and bodies).
- Persistent E2E: the repo's E2E harness is the PHP API tests above; this feature adds API-flow coverage there, so no extra harness applies.

## Evidence To Capture

- `php tests/run.php logout` result (test names, 0 failures) and `./init.sh` summary line (files, tests, 0 failures).
- The before/after status sequence 200 / 200 / 401 and the row-count change (no tokens or hashes recorded).
- Output showing sibling/other-user tokens still 200 after a logout.
- The list of updated test files (ten) and the new docs sections.

## Validator Checklist

- [ ] Only `src/Auth/LogoutHandler.php`, the `logout` route, the route pins, the new test and docs changed; nothing in `src/Catalog/`, `src/Tools/`, `src/Mcp/`, `mcp/`, `public/` or the schema.
- [ ] Revocation is the row delete by `Token::hash()` of the request's bearer token; the body is ignored.
- [ ] Reuse of the token gets 401 `UNAUTHENTICATED` from the guard; other tokens (same and other user) still work.
- [ ] 405 for GET, 400 only for unreadable JSON (token not revoked), 401 for no/invalid token; no new error code.
- [ ] Token never logged, echoed or stored in clear; no config secrets printed.
- [ ] All ten pinned route lists updated and `./init.sh` passes; `logout_test.php` covers every scenario.
- [ ] `ARCHITECTURE.md` and `CONSTRAINTS.md` updated; `feature_list.json` and `PROGRESS.md` updated correctly.
- [ ] No UI, MCP tool or LLM change.

## Open Questions

- None blocking. Chosen without user input: response body `{"logged_out":true}` (alternative `{}` is equally valid but less explicit for the UI) and deletion over expiry.
