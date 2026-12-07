# Feature Implementation Spec: List priorities endpoint

## Source Feature

- `id`: api-get-priorities
- `area`: work-orders
- `depends_on`: api-token-guard (accepted)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`
- Worktree: branch `feature/api-get-priorities` (base `main`), database `hm_api_get_priorities` (create it once, see Verification Plan), manual dev server port **8133**.

## Goal

Add the protected endpoint `POST api/get-priorities`. It returns every priority with its `code` and `name` (never the database id), most urgent first (`HIGH`, `MEDIUM`, `LOW`), so forms such as `ui-create-work-order-manual` never hard-code priority options or names (user decision 2026-12-07). The order and the values come from the `priorities` table (`sort_order`, `code`, `name`), never from codes or names written in PHP.

Follow the `get-location-types` pattern: a read-only class under `src/Catalog/` next to `LocationCatalog`, a protected route, a single top-level key holding a list.

## Non-Goals

- Any UI (the priority select arrives with `ui-create-work-order-manual`), any MCP read tool or `ToolRegistry` change (priorities already appear as `{code, name}` in work-order tool results), any LLM call.
- Any filter, input or pagination: body keys are ignored. No 422 (there is no input).
- Any change to `db/schema.sql`, `db/seed.*`, the Router, `ProtectedEndpoint`, `TokenGuard`, `BodyField`, `TypologyCatalog` or `WorkOrderCatalog` (the summary keeps its own priority query: it needs counts).
- A `get-statuses` endpoint, or writing the lookup rows (only `db/schema.sql` writes them).

## Job Story

When I fill in a work order form,
I want the priority options and their Spanish names to come from the server,
so the form never shows a priority list that differs from what the API accepts.

## Users And Permissions

- No valid token: 401 `UNAUTHENTICATED` from `ProtectedEndpoint`, identical to every other endpoint.
- Any technician with a live token can read the list. The handler does not use the acting user.

## Contract (load-bearing)

- **`POST api/get-priorities`**, body ignored (`{}`, empty, or any JSON object). 200 with the schema rows:
  `{"priorities":[{"code":"HIGH","name":"Alta"},{"code":"MEDIUM","name":"Media"},{"code":"LOW","name":"Baja"}]}`
- Exactly the keys `code` and `name` per item (strings); no `id`, no `sort_order`. One item per `priorities` row.
- **Order: `ORDER BY sort_order DESC`.** Reason: the table's `sort_order` is `LOW`=1, `MEDIUM`=2, `HIGH`=3 (equal to the id), so most urgent first is the descending order, the same direction `WorkOrderCatalog::summary()` already uses for `open_by_priority` (`ORDER BY p.sort_order DESC`). Do NOT order by id, and do NOT mention or special-case any code in PHP or SQL.
- Empty table (cannot happen with the fixed rows): `{"priorities":[]}`.
- **Errors:** Router 405 (`GET`, with `Allow: POST`) / 404 / 400 (only `INVALID_JSON`: malformed JSON or a body that is not a JSON object, checked before the token), then 401 from `ProtectedEndpoint`. A config or DB failure is the Router's 500 `INTERNAL_ERROR` with its one log line. No new error codes.
- Standard three response headers; non-ASCII is not escaped.

## Acceptance Scenarios

### Scenario 1: every priority, code and name, most urgent first
Given a freshly applied schema (the fixed rows) and a live token
When `get-priorities` is called with body `{}`, empty, and `{"id":1,"code":"LOW","limit":1}`
Then the response is 200 with exactly the contract body above (expected as literals in the test, not read back), three items, keys `code,name` in that order, no `id`, and the body keys change nothing.

### Scenario 2: values and order come from the database
Given the live `priorities` table of the disposable database
When the class and the route run
Then the result equals `SELECT code, name FROM priorities ORDER BY sort_order DESC` run by the test itself, and no item carries an integer id.

### Scenario 3: no or bad token returns 401
Given missing, empty, `Basic`, bare, 63-hex, uppercase, unknown or expired tokens
Then the response is the identical 401 `UNAUTHENTICATED` with the standard headers, and nothing is logged.

### Scenario 4: Router errors
Then `GET` gives 405 with `Allow: POST`, an unreadable body (`{bad`, `[1]`, `"x"`) gives 400 `INVALID_JSON` before the token check, and the near-miss names `get-priority`, `get-priorities/`, `priorities` give 404.

### Scenario 5: route registered, protected and lazy
When `src/Api/routes.php` is required in a fresh process
Then its keys are exactly the thirteen existing ones followed by `get-priorities` (fourteen, `get-priorities` last), every route but `login` is a `ProtectedEndpoint`, and no config file, `App\Config`, `App\Db\Connection`, `App\Auth\TokenGuard` or `App\Catalog\PriorityCatalog` is loaded.

### Scenario 6: read-only, explicit, not hard-coded
Given the existing recursive `src/Catalog/` scan in `tests/api/location_catalog_test.php` (it now also covers `PriorityCatalog.php`)
Then it passes unchanged. `PriorityCatalog.php` contains the exact query `SELECT code, name FROM priorities ORDER BY sort_order DESC`, one `SELECT` literal, one `->query(` call, no `WHERE`, no `prepare`/`exec`, and none of the strings `HIGH`, `MEDIUM`, `LOW`, `Alta`, `Media`, `Baja` (case-sensitive). Calling the method and the endpoint leaves every table's row count unchanged.

### Scenario 7: over HTTP (`php -S -t public`)
Given a seeded database and a token from a real `POST api/login` (random per-run password)
When `get-priorities` is called with the token, without it, and with `GET`
Then the responses are 200 with the contract body, 401, and 405 with `Allow: POST`, with the standard headers each time. The test re-applies the schema in `finally`.

## Repository Research

### Files Inspected

- `src/Catalog/LocationCatalog.php`: the class pattern to copy (`Closure(): PDO`, `fromConfig`, `query`, casts, fresh list, no I/O).
- `src/Catalog/WorkOrderCatalog.php` (`OPEN_PRIORITY_COUNTS`, line 85-89): the existing most-urgent-first order is `ORDER BY p.sort_order DESC`.
- `src/Api/routes.php`: registration with `ProtectedEndpoint::fromDefaultConfig` and lazy `Config::loadDefault()`; 13 routes today, `update-work-order` last.
- `db/schema.sql` lines 61-76: `priorities (id, code, name, sort_order)` rows `1 LOW Baja 1`, `2 MEDIUM Media 2`, `3 HIGH Alta 3`; unique `code`, `name`, `sort_order`.
- `docs/specs/api-get-users.md`, `docs/specs/api-location-catalog.md`: the spec and test layout to copy.
- `tests/api/user_catalog_test.php`, `tests/api/location_catalog_test.php` (`src/Catalog/` scan at lines 141-172): helpers `$realRouter`, `$call`, `$runPhp`, `$freshSeeded`, `$insertToken`, `$rowCounts`, forbidden-word patterns (`password`, `username`, `token`, writes, I/O).
- `ARCHITECTURE.md`, `CONSTRAINTS.md` (catalog rule; priority code rule), `AGENTS.md`, `feature_list.json`, `PROGRESS.md`.
- Not inspected: `tests/api/token_guard_test.php` internals beyond a grep (it has no route-name literal; its all-routes scan needs no change).

### Existing Patterns To Follow

- Catalog methods return fresh lists with `(string)` casts, one connection per call, no static state, no I/O.
- Live tests are guarded by `test_db_skip_reason()` and print one `SKIP <file> (live tests): <reason>` line. Insert tokens with `Token::hash()` and `UTC_TIMESTAMP()`; seed with `Seeder::run` and random passwords.
- Priorities are fixed rows written only by `db/schema.sql`. Tests must not write to `priorities` (CONSTRAINTS.md), so ordering "from the table" is proven by Scenario 2 (compare with the test's own query) plus the Scenario 6 source check.

### Current Gaps

- Ten test files pin the exact route list (see Expected File Changes) and fail until `get-priorities` is added to them.
- **Scan trap:** the `src/Catalog` scan rejects `/token/i`, `/password/i`, `/\busername\b/i`, writes (`CREATE`, `UPDATE`, ...), `echo`, `print`, `exit`, `die` as words, comments included. `PriorityCatalog.php`'s docblock must avoid them (for example do not write "created" as `CREATE`: the regex is word-bounded, so `created` is fine, but `create` alone is not) and must avoid the code and name strings listed in Scenario 6.

## Technical Approach

1. **`src/Catalog/PriorityCatalog.php`** (`final class App\Catalog\PriorityCatalog`): same constructor (`Closure(): PDO $connect`) and `fromConfig(array $config)` as `LocationCatalog`.
   - `priorities(): list<array{code: string, name: string}>`. SQL via `$pdo->query('SELECT code, name FROM priorities ORDER BY sort_order DESC')`, no parameters. Build a fresh list casting both columns to string.
2. **Route** in `src/Api/routes.php`, appended after `update-work-order`, with `use App\Catalog\PriorityCatalog;` and a comment in the existing style (`// POST api/get-priorities: every priority {code, name}, most urgent first (docs/specs/api-get-priorities.md). Body ignored.`):
   `'get-priorities' => ProtectedEndpoint::fromDefaultConfig(static fn (Request $request): array => ['priorities' => PriorityCatalog::fromConfig(Config::loadDefault())->priorities()])`
3. **Tests**: create `tests/api/priority_catalog_test.php` with the layout of `user_catalog_test.php`; expected body as literals. Update the pinned route lists.

## Expected File Changes

- `src/Catalog/PriorityCatalog.php`: create.
- `src/Api/routes.php`: modify; register `get-priorities` last.
- `tests/api/priority_catalog_test.php`: create.
- Route-pin updates (add `get-priorities` at the end of each list or map, `=> true` in the `protected` maps, and change "thirteen" to "fourteen" in test names):
  - `tests/api/router_test.php` (`array_keys($routes)`, line ~196) and `tests/api/login_test.php` (`'keys'` list, line ~204): append `'get-priorities'` to the key list.
  - `tests/api/create_work_order_test.php` (~137-155), `tests/api/location_catalog_test.php` (~111-128), `tests/api/typology_catalog_test.php` (~164-177), `tests/api/user_catalog_test.php` (~99-116), `tests/api/work_order_detail_test.php` (~181-193), `tests/api/work_order_inference_test.php` (~233-249), `tests/api/work_order_list_test.php` (~157-174), `tests/api/work_order_summary_test.php` (~140-157): add `'get-priorities' => true` to the `protected` map and update the "thirteen" test name where present.
  - `tests/api/update_work_order_test.php` (Scenario 14, line 215) checks only its own route: no change. `tests/api/token_guard_test.php`: no change. Run `grep -rn "'update-work-order' => true\|'update-work-order'\]" tests/` after editing to confirm no list was missed.
- `ARCHITECTURE.md`, `CONSTRAINTS.md`: modify (see below).
- `feature_list.json`: modify only the `api-get-priorities` entry (status, evidence, notes). `PROGRESS.md`: append only an `api-get-priorities` section.

## Visual Design Impact

- UI involved: no. Design source: not applicable. New design artifact required: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update.
  - Directory layout, `Catalog/` block: add `PriorityCatalog (every priority: code, name, most urgent first)`.
  - API: add a "Priority catalog" bullet after the "User catalog" bullet: protected `get-priorities`, body ignored, `{"priorities":[{"code","name"},...]}`, `ORDER BY sort_order DESC` (HIGH, MEDIUM, LOW), no id, no 422, reused by no tool.
  - Verification: add a bullet for `tests/api/priority_catalog_test.php`.
  - Database "Domain values": one clause noting that `get-priorities` reads `priorities` ordered by `sort_order` descending.
- `CONSTRAINTS.md`: update. Only the catalog rule (line 16) wording: add priorities to the list of read-only `src/Catalog/` concepts ("locations, typologies, users, priorities, work orders"). The priority-code rule is unchanged: `PriorityCatalog` adds no copy of the codes. No new rule.
- `AGENTS.md`: not needed (workflow unchanged).
- `docs/technical-discovery.md`, `docs/build-brief.md`, `docs/domain-model.md`, `CONTEXT.md`, `DESIGN.md`, ADRs: not needed. A grep found no endpoint list in them beyond ADR 0002 section 3 and its change table, which describe existing features and the read tools (no tool is added here).

## Implementation Plan

1. Create `PriorityCatalog`, register the route, update the route-pin tests, run `php tests/run.php api`.
2. Write `tests/api/priority_catalog_test.php`: connection-free tests first, then live and HTTP.
3. Run the gate, the negative checks and the manual smoke on 8133.
4. Update the docs, the feature entry and `PROGRESS.md`.

## Implementation Tasks

- [ ] `PriorityCatalog` per Technical Approach 1; docblock free of the forbidden words (Current Gaps).
- [ ] Route per Technical Approach 2.
- [ ] Update the ten pinned route lists (Expected File Changes) and test names.
- [ ] Connection-free tests: Scenario 5 subprocess check (`catalog_class` = `App\Catalog\PriorityCatalog`), Scenario 3 header table via the real routes, Scenario 4 Router errors, Scenario 6 source assertions, a throwing connect in a probe route gives 500 with one log line and no detail, lazy `fromConfig` does not connect.
- [ ] Live tests: Scenarios 1, 2, 3 (unknown and expired tokens), 6 row counts, 7 HTTP (schema re-applied in `finally`).
- [ ] Never read `seed.technician_passwords` from the real config; random per-run passwords; never `assert_same` on secrets.
- [ ] Update the docs, the `feature_list.json` entry and the `PROGRESS.md` section.

## Verification Plan

- `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf -e "CREATE DATABASE IF NOT EXISTS hm_api_get_priorities CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"` once; `config/config.php` `db.name` must be `hm_api_get_priorities` (copy from `config/config.example.php` if missing; read only `db.name`, via PHP, never `cat`/`grep` the file).
- `./init.sh` (Git Bash): 0 syntax errors, 0 test failures, `== Gate passed ==`, no `SKIP` line for `priority_catalog_test.php`. It starts no long-running process.
- `php tests/run.php priority_catalog` and `php tests/run.php api` report 0 failures.
- Negative checks (temporary, reverted; record a checksum before and after, report each failing test):
  - (a) route unwrapped from `ProtectedEndpoint`: `token_guard` Scenario 6 and this file's Scenario 5 FAIL.
  - (b) `ORDER BY sort_order ASC` or `ORDER BY id`: Scenarios 1 and 2 FAIL.
  - (c) `id` added to the SELECT and items: Scenarios 1 and 2 FAIL.
  - (d) `SELECT *`: the `src/Catalog` scan FAILs.
  - (e) a hard-coded `'HIGH'` in the class: Scenario 6 FAILs.
- Manual smoke on port **8133**, using only `hm_api_get_priorities`: apply the schema with the mysql client; seed from a scratch script in the session scratchpad calling `App\Db\Seeder::run()` with random in-memory passwords (never the real passwords or `php db/seed.php`); start `php -S 127.0.0.1:8133 -t public` with array-form `proc_open`, stop it in `finally`. Check: login 200; `get-priorities` 200 with exactly the contract body; no header 401; `GET` 405 `Allow: POST`; `{bad` 400 `INVALID_JSON`. Print statuses and bodies only, never tokens or passwords. If curl is denied, use `tests/lib/dev_server.php` `http_request`. Re-apply the schema afterwards, then confirm `tasklist /FI "IMAGENAME eq php.exe"` shows none of ours and port 8133 is free.
- XAMPP Apache is not part of acceptance. There is no E2E harness beyond the `php -S` HTTP tests, so Scenario 7 is the API-flow coverage.

## Evidence To Capture

- `./init.sh` summary lines and the `php tests/run.php priority_catalog` / `api` counts.
- Each negative check with its failing test names.
- Manual smoke statuses and bodies on 8133, the `tasklist` result, and confirmation that the DB is left at the baseline.
- A statement that real passwords and keys were never read into output, and only `hm_api_get_priorities` was touched.

## Validator Checklist

- [ ] `get-priorities` is last in `src/Api/routes.php`, wrapped in `ProtectedEndpoint::fromDefaultConfig`; the keys are the thirteen existing plus it.
- [ ] The query is only in `src/Catalog/PriorityCatalog.php`: `SELECT code, name FROM priorities ORDER BY sort_order DESC`, no I/O, no hard-coded codes or names, the `src/Catalog` scan passes.
- [ ] The response is `{"priorities":[...]}` with exactly `code` and `name` per item, no id, HIGH, MEDIUM, LOW order.
- [ ] 401 is identical for missing, malformed, unknown and expired tokens; 405 `Allow: POST`; 400 only `INVALID_JSON`; no 422.
- [ ] All ten route-pin tests were updated (no test pins thirteen routes any more) and the full gate passes.
- [ ] Tests leave the DB at the baseline and write nothing to `priorities`. No secret in any file, output or diff.
- [ ] `ARCHITECTURE.md` and `CONSTRAINTS.md` updated as listed; only this feature's `feature_list.json` entry changed; `PROGRESS.md` only appended.
- [ ] No UI, MCP tool, LLM call, schema or seed change was added, and nothing was committed or pushed by the implementer.
