# Feature Implementation Spec: Assignable users endpoint

## Source Feature

- `id`: api-get-users
- `area`: api
- `depends_on`: api-token-guard (accepted)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`
- Worktree: branch `feature/api-get-users` (base `poc-mvp` @ 97a431e), database `hm_api_get_users` (exists; `config/config.php` `db.name` already names it), manual dev server port **8108**.

## Goal

Add the protected endpoint `POST api/get-users`. It returns every user as a possible assignee, with only `id`, `first_name` and `last_names`. It never returns usernames, password hashes or tokens. It is registered in `src/Api/routes.php` wrapped in `App\Auth\ProtectedEndpoint`.

Follow the accepted `api-location-catalog` / `api-typology-catalog` pattern exactly. The users query goes in one shared read-only class, `App\Catalog\UserCatalog` (`src/Catalog/UserCatalog.php`), per ADR 0002 section 3 and `CONSTRAINTS.md`. The endpoint uses it now. The future `list_assignable_users` read tool (`mcp-read-tools`, no input, returns id, first name, last names) will call the same method and must not write its own query.

## Non-Goals

- The `list_assignable_users` read tool, `ToolRegistry`, any MCP change (`mcp-read-tools`).
- Any filter: no exclusion of the acting user (self-assignment is a main scenario), no "active" flag, no role, no service account (ADR 0002: every user is a possible assignee). No search or pagination. Body keys are ignored.
- A user-by-id endpoint, user creation or editing, assignee validation (`api-create-work-order` validates its own assignee id).
- Any change to `db/schema.sql`, `db/seed.*`, `config/config.example.php`, the Router, `ProtectedEndpoint`, `TokenGuard`, `LoginHandler`, `BodyField`, `LocationCatalog` or `TypologyCatalog`.
- UI (the assignee select arrives with `ui-create-work-order-manual`).

## Job Story

When I create or edit a work order,
I want to pick the assignee from the list of the hotel's technicians (including myself),
so I can assign it to a real person, and the AI Prefill can match a named technician against the same list.

## Users And Permissions

- No valid token: 401 `UNAUTHENTICATED` from `ProtectedEndpoint`, identical to the other endpoints.
- Any technician with a live token can read the list (one role). The handler does not use the acting user and must not read any user id from the body.

## Contract (load-bearing)

- **`POST api/get-users`**, body ignored (`{}`, empty, or any object). 200 with the seed data:
  `{"users":[{"id":1,"first_name":"Juan","last_names":"García Solo"},{"id":2,"first_name":"Juan","last_names":"Martín Ruiz"},{"id":3,"first_name":"Pablo","last_names":"Vázquez González"},{"id":4,"first_name":"Sebastián","last_names":"Rodríguez"}]}`
- Every user is in the list, including the caller. Ordered by `users.id` ascending. Each item has exactly the keys `id` (JSON integer), `first_name`, `last_names` (strings, as stored; `last_names` may be `""`, the column default). Same item shape as `login`'s `user` and `AuthenticatedUser::toArray()`.
- **Never** in the response: `username`, `password_hash`, any token or token hash. The two Juans are both returned. Disambiguation is the client's and the LLM's job (`docs/domain-model.md`).
- **Empty table:** the class returns `[]`. The endpoint cannot see an empty table in practice, because a valid token needs a user. If it ever did, the body would be `{"users":[]}`.
- **Errors:** Router 405 / 404 / 400, then 401 from `ProtectedEndpoint`. A config or DB failure is the Router's 500 `INTERNAL_ERROR` with its one log line. No new error codes and no 422 (there is no input).
- **Headers/encoding:** the standard three headers. Non-ASCII names are not escaped (`García`, `Sebastián`).

## Acceptance Scenarios

### Scenario 1: seeded technicians, id, first name and last names only
Given a fresh schema seeded with `Seeder::run` (random per-run passwords) and a live token for user 1
When `get-users` is called (body `{}`, empty, or `{"user_id":2,"username":"jgarcia","limit":1}`)
Then the response is 200 with exactly the 4 users of `db/seed.sql` / `docs/seed-data.md` in id order. Each item has only `id`, `first_name`, `last_names`. Ids are integers. The caller (id 1) is included, and the body keys change nothing.

### Scenario 2: nothing secret leaks
Given the seeded database plus fixture users inserted directly with a unique random username (e.g. `zz_probe_<hex>`) and `password_hash(<random>)`, and live tokens
When `get-users` is called through the class, the route and HTTP
Then the fixture users appear with only the three keys. The raw body contains none of the usernames (seeded or fixture), none of the stored `password_hash` values, no `$2y$`, no `"username"` / `"password_hash"` / `"token"` key, and no token or token hash. Check with `assert_true(!str_contains(...))` and a label, never `assert_same` on secrets.

### Scenario 3: no or bad token returns 401
Given missing, empty, `Basic`, bare, 63-hex, uppercase, unknown or expired tokens
Then the response is the identical 401 `UNAUTHENTICATED` with the standard headers, and nothing is logged.

### Scenario 4: route registered, protected and lazy
When `src/Api/routes.php` is required in a fresh process
Then its keys are exactly `login`, `get-location-types`, `get-locations`, `get-level-1-typologies`, `get-level-2-typologies`, `get-level-3-typologies`, `get-users`, in that order. Every route but `login` is a `ProtectedEndpoint`. No config file, `App\Config`, `App\Db\Connection`, `App\Auth\TokenGuard` or `App\Catalog\UserCatalog` is loaded.

### Scenario 5: read-only and explicit
Given the existing recursive `src/Catalog/` scan in `tests/api/location_catalog_test.php` (it now also covers `UserCatalog.php`; it rejects writes, wildcards, the words `password`, `username`, `token` anywhere in the file, and I/O)
Then it passes unchanged. `UserCatalog.php` contains the exact query `SELECT id, first_name, last_names FROM users ORDER BY id`. Calling the method and the endpoint leaves every table's row count unchanged.

### Scenario 6: order and empty
Given fixture users inserted with ids out of name order (e.g. id 1 `Zoe` / `""`, id 2 `Ana` / `Pérez`, id 3 `Ana` / `Álvarez`)
Then the class and the route return them in id order 1, 2, 3, and `last_names` `""` comes back as `""`. With a freshly applied schema and no users, the class returns `[]`.

### Scenario 7: over HTTP (`php -S -t public`)
Given a seeded database and a token from a real `POST api/login` (random per-run password)
When `get-users` is called with the token, without it, and with `GET`
Then the responses are 200 with the contract body (raw contains `"first_name":"Sebastián"` unescaped and no seeded username), 401, and 405 with `Allow: POST`, with the standard headers each time. The test re-applies the schema in `finally`.

## Repository Research

### Files Inspected

- `docs/specs/api-location-catalog.md`, `docs/specs/api-typology-catalog.md`, `src/Catalog/LocationCatalog.php`, `tests/api/location_catalog_test.php`, `tests/api/typology_catalog_test.php`: the pattern to copy (`Closure(): PDO`, `fromConfig`, casts, `$realRouter`, `$call`, `$runPhp`, `$freshSeeded`, `$insertToken`, `$rowCounts`, the `src/Catalog` scan at `location_catalog_test.php:139-170`).
- `src/Api/routes.php`: registration with `ProtectedEndpoint::fromDefaultConfig` and lazy `Config::loadDefault()`.
- `src/Auth/TokenGuard.php`, `src/Auth/AuthenticatedUser.php`, `src/Auth/LoginHandler.php`: the existing `{id, first_name, last_names}` shape.
- `db/schema.sql` (`users`: id, username, password_hash, first_name, `last_names` default `''`), `db/seed.sql` (users 1-4), `docs/seed-data.md`.
- `docs/adr/0002-in-process-read-tools-shared-with-mcp.md` (sections 3 and 5, change table row `api-get-users`), `CONSTRAINTS.md`, `ARCHITECTURE.md`, `CONTEXT.md`, `docs/domain-model.md` (two Juans, self-assignment), `DESIGN.md` (assignee select), `PROGRESS.md`, `feature_list.json`.
- Route-key pins: `tests/api/router_test.php:194-196`, `tests/api/login_test.php:204`, `tests/api/location_catalog_test.php:111,124-127`, `tests/api/typology_catalog_test.php:164,173-176`.

### Existing Patterns To Follow

- Catalog methods return fresh lists with `(int)` / `(string)` casts. One connection per call, no static state, no I/O, `ORDER BY id`.
- Live tests are guarded by `test_db_skip_reason()` and print one `SKIP tests/api/user_catalog_test.php (live tests): <reason>` line. Seed with `Seeder::run($pdo, db/seed.sql, $randomPasswords)`. Insert tokens with `Token::hash()` and `UTC_TIMESTAMP()`.

### Current Gaps

- Four tests pin the exact route keys and must gain `get-users`: `router_test.php:196`, `login_test.php:204`, and the `protected` maps in `location_catalog_test.php` Scenario 4 and `typology_catalog_test.php` Scenario 7. Their test names say "six" and should say "seven". `token_guard_test.php` Scenario 6 iterates over all routes and needs no change.
- **Scan trap:** the `src/Catalog` scan rejects `/password/i`, `/\busername\b/i` and `/token/i` anywhere in the file, comments included. `UserCatalog.php`'s docblock must describe the rule without those words, e.g. "only id, first name and last names; never login or credential columns".

## Technical Approach

1. **`src/Catalog/UserCatalog.php`** (`final class App\Catalog\UserCatalog`): same constructor (`Closure(): PDO $connect`) and `fromConfig(array $config)` as `LocationCatalog`.
   - `assignableUsers(): list<array{id:int,first_name:string,last_names:string}>`. SQL: `SELECT id, first_name, last_names FROM users ORDER BY id` (via `$pdo->query`, no parameters). Cast `id` to int and the names to string, and build a fresh list.
   - This return shape is the contract the `list_assignable_users` tool reuses unchanged.
2. **Route**: add this after `get-level-3-typologies`:
   `'get-users' => ProtectedEndpoint::fromDefaultConfig(static fn (Request $request): array => ['users' => UserCatalog::fromConfig(Config::loadDefault())->assignableUsers()])`
   Add a comment line in the existing style (`// POST api/get-users: every user as a possible assignee {id, first_name, last_names}, by id (docs/specs/api-get-users.md). Body ignored.`) and `use App\Catalog\UserCatalog;`.
3. **Tests**: create `tests/api/user_catalog_test.php` with the layout of `location_catalog_test.php`. Build the expected 4 users as literals from `db/seed.sql`, not from responses. Update the four pinned key lists.

## Expected File Changes

- `src/Catalog/UserCatalog.php`: create.
- `src/Api/routes.php`: modify; register `get-users`.
- `tests/api/user_catalog_test.php`: create.
- `tests/api/router_test.php`, `tests/api/login_test.php`, `tests/api/location_catalog_test.php`, `tests/api/typology_catalog_test.php`: modify only the route-key literals, the `protected` maps and the "six"/"seven" in the test names.
- `ARCHITECTURE.md`, `CONSTRAINTS.md`: modify (see below).
- `feature_list.json`: modify only the `api-get-users` entry (status, evidence, notes).
- `PROGRESS.md`: append only an `api-get-users` section.

## Visual Design Impact

- UI involved: no. Design source: not applicable. New design artifact required: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update.
  - Layout: add `UserCatalog (every user as a possible assignee: id, first name, last names)` to the `Catalog/` lines.
  - API: add a "User catalog" bullet with the contract (body ignored, every user including the caller, `ORDER BY id`, three keys only, never login or credential columns, no 422).
  - Verification: add a bullet for `tests/api/user_catalog_test.php`.
- `CONSTRAINTS.md`: reword the existing catalog rule from "(locations, typologies; users later)" to "(locations, typologies, users)". No new rule.
- `AGENTS.md`: not needed, because the workflow is unchanged.
- `CONTEXT.md`, `docs/domain-model.md`, `docs/technical-discovery.md`, ADRs, `docs/risks-and-open-questions.md`: not needed, because the domain, the read-tool table and the risks already match.

## Implementation Plan

1. Create `UserCatalog`, register the route, update the four pinned lists, then run `php tests/run.php api`.
2. Write `tests/api/user_catalog_test.php`: the connection-free part first, then the live and HTTP parts.
3. Run the gate, the negative checks and the manual smoke on 8108.
4. Update the docs, the feature entry and `PROGRESS.md`.

## Implementation Tasks

- [ ] `UserCatalog` per Technical Approach 1. Its docblock must not contain the words the scan forbids.
- [ ] Route per Technical Approach 2.
- [ ] Update the pinned route keys and test names in the four test files.
- [ ] Connection-free tests:
  - Scenario 4 subprocess check, using the `$runPhp` pattern, with `catalog_class` = `App\Catalog\UserCatalog`.
  - Scenario 3 missing/malformed headers via the real routes.
  - Router: GET 405 + `Allow`, `[1]` 400, near-miss names `get-user` / `get-users-list` 404.
  - A throwing connect in a probe route gives 500 with one log line and no detail.
  - Lazy `fromConfig` does not connect.
  - The Scenario 5 exact-query check.
- [ ] Live tests:
  - Scenario 1 via the class and the real routes with an inserted token.
  - Scenario 2 leak test with fixture users and random hashes.
  - Scenario 3 with unknown and expired tokens.
  - Scenario 5 row counts.
  - Scenario 6 order and empty.
  - Scenario 7 HTTP, re-applying the schema in `finally`.
- [ ] Never read `seed.technician_passwords` from the real config. Passwords are random per run (`bin2hex(random_bytes(...))`). Never `assert_same` on usernames-as-secrets, tokens, hashes or passwords.
- [ ] Update the docs, the `feature_list.json` entry and the `PROGRESS.md` section.

## Verification Plan

- Run `./init.sh` (Git Bash). Expect 0 syntax errors, 0 test failures, `== Gate passed ==`, and no `SKIP` line for `user_catalog_test.php` (DB `hm_api_get_users`). It starts no long-running process.
- `php tests/run.php user_catalog` and `php tests/run.php api` must report 0 failures.
- Negative checks (temporary and reverted; record a checksum before and after, and report each failing test):
  - (a) `get-users` unwrapped: `token_guard` Scenario 6 and this file's Scenario 4 must FAIL.
  - (b) `username` added to the SELECT and the item: the `src/Catalog` scan and Scenario 2 must FAIL.
  - (c) `SELECT *`: the scan must FAIL.
  - (d) Ids returned as `(string)`: Scenario 1 must FAIL. Dropping the casts alone may not fail, because mysqlnd returns native ints.
  - (e) `ORDER BY first_name, last_names`: Scenario 6 must FAIL (the seed is already in name order, so only the fixture catches it).
  - (f) The acting user excluded (`WHERE id <> ?` or a filter in the handler): Scenario 1 must FAIL.
- Manual smoke on port **8108**, using only `hm_api_get_users`:
  1. Apply the schema with `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf hm_api_get_users < db/schema.sql`.
  2. Seed from a scratch script in the session scratchpad that calls `App\Db\Seeder::run()` with random in-memory passwords. Never use the real passwords or `php db/seed.php` with the real config.
  3. Start `php -S 127.0.0.1:8108 -t public` from that script with array-form `proc_open`, and stop it in `finally`.
  4. Check these responses: login 200; `get-users` 200 with 4 items, ids 1-4, keys exactly `id,first_name,last_names`, and the raw body contains no seeded username and no `$2y$`; no header 401; GET 405 `Allow: POST`.
  5. Print statuses, counts and key lists only, never tokens or passwords. If curl is denied, use `http_request`.
  6. Re-apply the schema afterwards, then check `tasklist /FI "IMAGENAME eq php.exe"` and that port 8108 is free.
- Never print `config/config.php` and never read it with `cat`/`grep`/`head`/`tail`. If a value is needed, read only `db.name` through PHP.
- XAMPP Apache is not part of acceptance, because `Authorization` pass-through is already verified. There is no E2E harness beyond the `php -S` HTTP tests, so Scenario 7 is the API-flow coverage.

## Evidence To Capture

- `./init.sh` summary lines and the `php tests/run.php user_catalog` / `api` counts.
- Each negative check with its failing test names.
- Manual smoke statuses, counts and key lists on 8108, the `tasklist` result, and confirmation that the DB is left at the baseline.
- A statement that the real passwords and the LLM key were never read into output, and that only `hm_api_get_users` was touched.

## Validator Checklist

- [ ] `get-users` is in `src/Api/routes.php`, wrapped in `ProtectedEndpoint::fromDefaultConfig`, and the route keys are exactly the seven listed.
- [ ] The users query is only in `src/Catalog/UserCatalog.php`: `SELECT id, first_name, last_names FROM users ORDER BY id`, no I/O, and the `src/Catalog` scan passes.
- [ ] The response is `{"users":[...]}` with exactly three keys per item, int ids, every user including the caller, id order, unescaped UTF-8, and no username, hash or token anywhere in the raw body.
- [ ] 401 is identical for missing, malformed, unknown and expired tokens. Router 405/404/400/500 are unchanged.
- [ ] Tests use their own fixture users and random per-run passwords and leave the DB at the baseline. No secret appears in any file, output or diff.
- [ ] `ARCHITECTURE.md` and `CONSTRAINTS.md` are updated as listed, only this feature's `feature_list.json` entry changed, and `PROGRESS.md` was only appended to.
- [ ] No read tool, filter, schema/seed change or UI was added, and nothing was committed or pushed by the implementer.
