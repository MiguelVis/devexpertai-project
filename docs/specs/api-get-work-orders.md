# Feature Implementation Spec: List work orders newest first

## Source Feature

- `id`: api-get-work-orders
- `area`: work-orders
- `depends_on`: api-create-work-order (accepted)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`
- Worktree: branch `feature/api-get-work-orders` (base `poc-mvp` @ 08afa24), database `hm_api_get_work_orders` (exists; `config/config.php` `db.name` already names it), manual dev server port **8110**.

## Goal

Add the protected endpoint `POST api/get-work-orders`. It returns every work order, newest first, with its id, creation date (UTC), status and priority (`{code, name}`), location (with its type), L1/L2/L3 typology, creator and assignee names, and description. It never returns usernames, password hashes or tokens.

The query lives in one shared read-only class, `App\Catalog\WorkOrderCatalog` (`src/Catalog/WorkOrderCatalog.php`), per ADR 0002 section 3 and its 2026-12-03 amendment. The endpoint uses it now. The MCP tool `list_work_orders` (`mcp-work-order-tools`) will reuse the same method and item shape later, adding optional filters and paging without changing the endpoint.

## Non-Goals

- Filters, sorting options, search, pagination, `total` / `has_more`: the endpoint has none, and body keys are ignored. The criteria object is only a documented extension point (see "Extension point").
- The `list_work_orders` / `get_work_order` tools, `ToolRegistry` or MCP changes (`mcp-work-order-tools`).
- One work order with its status history (`api-get-work-order`), the summary counts (`api-get-work-orders-summary`), status changes or edits.
- Any change to `db/`, `config/config.example.php`, the Router, `ProtectedEndpoint`, `TokenGuard`, `LoginHandler`, `BodyField`, `CreateWorkOrderHandler` or the existing catalog classes. No reads added to `CreateWorkOrderHandler`.
- UI (`ui-work-order-list`).

## Job Story

When I open the list of work orders,
I want to see every order newest first with where, what, how urgent, its status and who has it,
so I can pick what to look at next, and MCP clients can later query the same data through one query.

## Users And Permissions

- No valid token: the identical 401 `UNAUTHENTICATED` from `ProtectedEndpoint`.
- Any technician with a live token sees every work order (one role, no ownership filter). The handler reads no user id from the body and does not use the acting user.

## Contract (load-bearing)

- **`POST api/get-work-orders`**, body ignored (`{}`, empty or any object). 200 `{"work_orders":[<item>, ...]}`; an empty table gives `{"work_orders":[]}`.
- **Item**, exactly these keys in this order (ADR 0002 amendment list item shape):
  ```json
  {"id":7,"created_at":"2026-12-04T09:15:02Z",
   "status":{"code":"ASSIGNED","name":"Asignado"},"priority":{"code":"HIGH","name":"Alta"},
   "location":{"id":34,"name":"214","location_type":{"id":1,"name":"Habitación"}},
   "level1_typology":{"id":1,"name":"..."},"level2_typology":{"id":1,"name":"..."},"level3_typology":{"id":1,"name":"AC no enfría"},
   "creator":{"id":1,"first_name":"Juan","last_names":"García Solo"},
   "assignee":{"id":2,"first_name":"Juan","last_names":"Martín Ruiz"},
   "description":"El aire de la 214 no enfría"}
  ```
  - Ids are JSON integers. `location` uses the `get-locations` item shape. `creator` / `assignee` use the `get-users` / login `user` shape. `assignee` is JSON `null` when unassigned (never a placeholder object). L1/L2 are derived through the L3's parents (work orders store only L3).
  - `status` / `priority` code and name come from the `statuses` / `priorities` JOINs, never mapped from ids in PHP and never hard-coded.
  - `description` is returned verbatim (as stored, not trimmed). Names are returned as stored (`last_names` may be `""`).
  - **`created_at`**: the stored `DATETIME` is already UTC (written from `UTC_TIMESTAMP()` by `create-work-order`). Return it unchanged as `YYYY-MM-DDTHH:MM:SSZ` (the `create-work-order` / `login` format): replace the space with `T` and append `Z`. No PHP `DateTime`, `date()`, time-zone conversion, `CONVERT_TZ` or `NOW()`. A value that does not match `^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$` is a `RuntimeException` (Router 500).
- **Order**: `ORDER BY w.created_at DESC, w.id DESC`. The id tie-break makes orders created in the same second deterministic (higher id = later insert first).
- **Never** in the response: `username`, `password_hash`, any token or token hash, `auth_tokens` data, the AI Prefill log.
- **Errors**: Router 405 / 404 / 400, then 401. A config or DB failure is the Router's 500 `INTERNAL_ERROR` with its one log line. No 422 and no new error codes.
- **Headers/encoding**: the standard three headers; non-ASCII not escaped (`Habitación`, `Sebastián`).

### Contract amendment: `status.is_closed` (feature `ui-edit-work-order`, 2026-12-09; recorded here 2026-12-12)

Additive, and it supersedes the item's `status` shape above. Each item's `status` is `{code, name, is_closed}`: `is_closed` is a JSON boolean from `statuses.is_closed`, added after `name` (`true` for `SOLVED` and `CANCELLED`). It is added by `App\WorkOrder\WorkOrderEditHints::forList()` in the route, not by `WorkOrderCatalog`, so the MCP `list_work_orders` tool and `create-work-order` keep `{code, name}`. The UI uses it to show "Editar" only on open rows. Design and tests: `docs/specs/ui-edit-work-order.md` (D1, D2), `tests/api/work_order_edit_hints_test.php`.

## Acceptance Scenarios

### Scenario 1: created orders appear newest first with resolved names (feature verification)
Given a fresh schema seeded with `Seeder::run` (random per-run passwords) and a live token
When three work orders are created through the real `create-work-order` route (one with assignee, two without, different L3 / locations / priorities), then `get-work-orders` is called
Then the response is 200 with the three orders in id order 3, 2, 1 (same-second ties resolve by id DESC), each item exactly matching the contract with the names of `docs/seed-data.md` (location + type, L1/L2/L3, status `ASSIGNED`/`PENDING`, priority, creator = token user, assignee or `null`), `created_at` equal to the value returned by `create-work-order` for that id.

### Scenario 2: ordering and tie-break with fixture rows
Given fixture work orders inserted directly (tests may write; resolve status/priority ids by `code`) with explicit ids and `created_at` values out of id order, including two rows sharing one `created_at`
Then the class and the route return them by `created_at` DESC, then id DESC. Removing either part of the `ORDER BY` fails this test.

### Scenario 3: UTC timestamps are not converted
Given a fixture row with `created_at = '2026-03-29 02:30:00'` (a non-existent local time in Europe/Madrid) and one with `'2026-12-31 23:59:59'`
Then they come back as `2026-03-29T02:30:00Z` and `2026-12-31T23:59:59Z`, whatever PHP's `date.timezone` and the DB session time zone are. The test runs the class with `date_default_timezone_set('Europe/Madrid')` (restored in `finally`) and a connect closure that also runs `SET time_zone = '+01:00'`.

### Scenario 4: every status and priority, unassigned, verbatim text
Given fixture rows covering all five status codes and all three priority codes, one unassigned, one with a padded non-ASCII description (`"  Ñandú en la piscina \n"`) and a creator with `last_names = ""`
Then each item carries the right `{code, name}` from the lookup tables, `assignee` is `null` for the unassigned one, the description is byte-identical and `last_names` is `""`.

### Scenario 5: nothing secret leaks; body ignored
Given fixture users with random usernames (`zz_probe_<hex>`) and `password_hash(<random>)` as creator and assignee, live tokens for them
When `get-work-orders` is called through the class, the route (body `{"status":"SOLVED","limit":1,"offset":5,"assignee_user_id":2,"username":"x"}`) and HTTP
Then the result equals the `{}` result; the raw body contains no username, no stored hash, no `$2y$`, no `"username"` / `"password_hash"` / `"token"` key and no token or token hash (checked with `assert_true(!str_contains(...))` and a label, never `assert_same` on secrets).

### Scenario 6: no or bad token returns 401
Missing, empty, `Basic`, bare, 63-hex, uppercase, unknown or expired tokens get the identical 401 with the standard headers; nothing is logged.

### Scenario 7: route registered, protected, lazy; read-only and explicit
- Requiring `src/Api/routes.php` in a fresh process: keys are exactly `login`, `get-location-types`, `get-locations`, `get-level-1-typologies`, `get-level-2-typologies`, `get-level-3-typologies`, `get-users`, `create-work-order`, `get-work-orders`, in that order; all but `login` are `ProtectedEndpoint`; no config file, `App\Config`, `App\Db\Connection`, `App\Auth\TokenGuard` or `App\Catalog\WorkOrderCatalog` is loaded.
- The existing recursive `src/Catalog/` scan in `tests/api/location_catalog_test.php` passes unchanged over `WorkOrderCatalog.php`. Calls leave every table's row count unchanged. With an empty `work_orders` table the class returns `[]`.

### Scenario 8: over HTTP (`php -S -t public`)
With a token from a real `POST api/login` (random per-run password): `get-work-orders` 200 with the contract body (raw contains `"name":"Habitación"` unescaped), without token 401, `GET` 405 with `Allow: POST`, standard headers each time. The schema is re-applied in `finally`.

## Repository Research

### Files Inspected

- `src/Api/routes.php`; `src/Catalog/{LocationCatalog,TypologyCatalog,UserCatalog}.php` (pattern: `Closure(): PDO`, `fromConfig`, casts, no static state); `src/WorkOrder/CreateWorkOrderHandler.php` (`created_at` format, UTC write).
- `db/schema.sql` (`work_orders`: `created_at DATETIME`, nullable `assignee_user_id`, `ix_work_orders_created_at`; L3 -> L2 -> L1 FKs; `users.last_names` default `''`).
- `tests/api/location_catalog_test.php:140-171` (the `src/Catalog` scan), `tests/api/create_work_order_test.php:297-336` (pins `src/WorkOrder/` to exactly `CreateWorkOrderHandler.php`), `tests/api/user_catalog_test.php`, `tests/run.php` (filter = substring of path or test name).
- Route-key pins: `tests/api/router_test.php:196`, `tests/api/login_test.php:204`, `location_catalog_test.php:111,124-128`, `typology_catalog_test.php:164,173-177`, `user_catalog_test.php:99,112-116`, `create_work_order_test.php:137,151-155`.
- `docs/adr/0002-in-process-read-tools-shared-with-mcp.md` (amendment table), `feature_list.json` (`api-get-work-orders`, `mcp-work-order-tools`, `ui-work-order-list`), `DESIGN.md` (list card/table: id, date, priority, status, location, L1/L2/L3, assignee or "Sin asignar"), `CONSTRAINTS.md`, `ARCHITECTURE.md`, `PROGRESS.md`, `docs/specs/api-get-users.md`.

### Existing Patterns To Follow

- Catalog classes return fresh lists with `(int)` / `(string)` casts, one connection per call, explicit columns, prepared/`query` SQL with no interpolated input. Routes are one-liners: `ProtectedEndpoint::fromDefaultConfig(static fn (Request $r): array => ['work_orders' => WorkOrderCatalog::fromConfig(Config::loadDefault())->workOrders()])`.
- Live tests: `test_db_skip_reason()` guard with one `SKIP tests/api/work_order_list_test.php (live tests): <reason>` line, `$freshSeeded` / `$insertToken` / `$rowCounts` / `$realRouter` / `$call` / `$runPhp` helpers copied from the catalog tests, schema re-applied by the last test.

### Current Gaps And Traps

- **Location decision:** `src/Catalog/`, not `src/WorkOrder/`. The `src/Catalog` scan already enforces exactly what this class needs (SELECT only, no wildcards, no secrets, no I/O, no static state), and `create_work_order_test.php` pins `src/WorkOrder/` to one file. `src/WorkOrder/` stays write-only.
- **Scan trap:** the `src/Catalog` scan matches, case-insensitively and in comments too, `INSERT|UPDATE|DELETE|REPLACE|DROP|ALTER|TRUNCATE|CREATE` as whole words, `password`, `username`, `token`, `echo`, `print`, `exit`, `die`. The docblock must not say e.g. "create-work-order", "tokens" or "update" (`created_at`, `creator` are fine).
- Six test files pin the route keys and name the count "eight": they must gain `get-work-orders` and say "nine".

## Technical Approach

1. **`src/Catalog/WorkOrderCatalog.php`** (`final class App\Catalog\WorkOrderCatalog`): constructor `Closure(): PDO $connect` and `fromConfig(array $config)` as in `UserCatalog`.
   - `workOrders(): list<array{...}>` runs one `query()`: explicit aliased columns (`w.id, w.created_at, w.description, s.code AS status_code, s.name AS status_name, p.code ..., l.id AS location_id, l.name ..., lt.id ..., t1/t2/t3 id+name, c.id/first_name/last_names, a.id/first_name/last_names`) from `work_orders w` JOIN `statuses s`, `priorities p`, `locations l`, `location_types lt`, `level3_typologies t3`, `level2_typologies t2 ON t2.id = t3.level2_typology_id`, `level1_typologies t1 ON t1.id = t2.level1_typology_id`, `users c ON c.id = w.creator_user_id`, **LEFT** JOIN `users a ON a.id = w.assignee_user_id`, `ORDER BY w.created_at DESC, w.id DESC`.
   - Keep the SQL as private constants: the column list + joins, and the order clause, concatenated in `workOrders()`, so a WHERE / LIMIT slot can be inserted later.
   - A private row mapper builds the contract item (casts, nested objects, `assignee` `null` when `assignee_id` is null, `created_at` conversion with the format check).
2. **Route**: add `get-work-orders` after `create-work-order` with a comment line in the existing style (`// POST api/get-work-orders: every work order, newest first (docs/specs/api-get-work-orders.md). Body ignored.`) and `use App\Catalog\WorkOrderCatalog;`. Extend the header comment line about catalog classes to mention work-order reads.
3. **Tests**: create `tests/api/work_order_list_test.php` (filter `work_order_list`) in the layout of `user_catalog_test.php`; expected values are literals built from `docs/seed-data.md` and the fixtures, not from responses. Update the six pinned route-key lists and names.

### Extension point (documented, not implemented)

`mcp-work-order-tools` will add a `final readonly class WorkOrderListCriteria` (every constructor argument optional; defaults = no filter, no limit, offset 0) and change the signature to `workOrders(WorkOrderListCriteria $criteria = new WorkOrderListCriteria())`, plus `countWorkOrders(WorkOrderListCriteria $criteria)` on the same FROM/JOIN/WHERE for `total`. Filters become bound placeholders ANDed into the WHERE slot; status/priority codes are validated exactly against their enums in the tool before reaching SQL (the `code` collation is case-insensitive). The endpoint call `workOrders()` keeps working unchanged. Not built now: an unused value object would be untested code, and the filter rules belong to that feature's spec. Write this paragraph (shortened) in the class docblock.

## Expected File Changes

- `src/Catalog/WorkOrderCatalog.php`: create.
- `src/Api/routes.php`: modify; register `get-work-orders`.
- `tests/api/work_order_list_test.php`: create.
- `tests/api/{router,login,location_catalog,typology_catalog,user_catalog,create_work_order}_test.php`: modify only the pinned route keys, `protected` maps and "eight" -> "nine" in test names.
- `ARCHITECTURE.md`, `CONSTRAINTS.md`: modify (below).
- `feature_list.json`: only the `api-get-work-orders` entry (status, evidence, notes). `PROGRESS.md`: append only an `api-get-work-orders` section.

## Visual Design Impact

- UI involved: no. Design source: not applicable. The item carries everything the `DESIGN.md` list card/table needs (id, date, tags, location, L1/L2/L3, assignee or `null` -> "Sin asignar"). New design artifact required: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Layout `Catalog/` line: add `WorkOrderCatalog (every work order with resolved names, newest first; reused by list_work_orders)` and reword "catalog queries" to "catalog and work-order read queries". API: add a "Work order list" bullet with the contract, order, UTC format and the extension point. Verification: add a bullet for `tests/api/work_order_list_test.php`.
- `CONSTRAINTS.md`: reword the `src/Catalog/` rule to "catalog and work-order read queries (locations, typologies, users, work orders)". No new rule.
- `AGENTS.md`: not needed (workflow unchanged). ADR 0002, `CONTEXT.md`, `docs/domain-model.md`, `docs/technical-discovery.md`, `docs/risks-and-open-questions.md`: not needed (already consistent).

## Implementation Plan

1. Create `WorkOrderCatalog`, register the route, update the six pinned lists; run `php tests/run.php api`.
2. Write `tests/api/work_order_list_test.php`: connection-free part, then live and HTTP.
3. Run the gate, the negative checks and the manual smoke on 8110.
4. Update docs, the feature entry and `PROGRESS.md`.

## Implementation Tasks

- [ ] `WorkOrderCatalog` per Technical Approach 1; docblock free of the scan's forbidden words.
- [ ] Route per Technical Approach 2.
- [ ] Pinned route keys and test names in the six files.
- [ ] Connection-free tests: Scenario 7 subprocess (`catalog_class` = `App\Catalog\WorkOrderCatalog`); Scenario 6 malformed headers; GET 405 + `Allow`, `[1]` 400, near-miss names `get-workorders` / `get-work-orders-list` 404; throwing connect in a probe route -> 500, one log line, no detail; lazy `fromConfig`; a source check on `WorkOrderCatalog.php` (contains `LEFT JOIN users a`, `ORDER BY w.created_at DESC, w.id DESC`, `JOIN statuses`, `JOIN priorities`; no `NOW(`, `CONVERT_TZ`, `DateTime`, `date(`; no Spanish status/priority names).
- [ ] Live tests: Scenarios 1-5, 6 (unknown/expired), 7 (row counts, empty `[]`), 8 HTTP re-applying the schema in `finally`.
- [ ] Fixture users and passwords are random per run; never read `seed.technician_passwords` or any other value of `config/config.php` (only through `test_db_connect()` / `Config`); never `assert_same` on usernames, hashes, tokens or passwords.
- [ ] Docs, `feature_list.json` entry, `PROGRESS.md` section.

## Verification Plan

- `./init.sh` (Git Bash): 0 syntax errors, 0 failures, `== Gate passed ==`, no `SKIP` line for `work_order_list_test.php` (DB `hm_api_get_work_orders`). Starts no long-running process.
- `php tests/run.php work_order_list` and `php tests/run.php api`: 0 failures.
- Negative checks (temporary, reverted; sha256 before/after; record failing test names): (a) route unwrapped -> `token_guard` Scenario 6 + Scenario 7 FAIL; (b) `ORDER BY w.created_at DESC` only (no id tie-break) -> Scenario 2 FAIL; (c) `ORDER BY w.id DESC` only -> Scenario 2 FAIL; (d) inner `JOIN users a` -> Scenarios 1/4 FAIL (unassigned rows vanish); (e) `created_at` passed through `new DateTime(..., Europe/Madrid)` / `date()` conversion -> Scenario 3 FAIL; (f) `c.username` selected and returned -> `src/Catalog` scan + Scenario 5 FAIL; (g) `SELECT w.*` -> scan FAIL; (h) ids as `(string)` -> Scenario 1 FAIL; (i) status name mapped from id in PHP -> source check FAIL.
- Manual smoke on port **8110**, only `hm_api_get_work_orders`: apply the schema with `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf hm_api_get_work_orders < db/schema.sql`; from a scratch script in the session scratchpad, `Seeder::run()` with random in-memory passwords, start `php -S 127.0.0.1:8110 -t public` with array-form `proc_open` (stopped in `finally`), then: login 200; `get-work-orders` 200 `[]`; create two orders (with and without assignee); `get-work-orders` 200, 2 items newest first, keys as the contract, `assignee` `null` on the second, `created_at` ending in `Z`; no token 401; GET 405 `Allow: POST`. Print statuses, counts, ids and key lists only, never tokens or passwords (use `http_request` if curl is denied). Re-apply the schema afterwards; check `tasklist /FI "IMAGENAME eq php.exe"` and that 8110 is free.
- Never print, log or commit secrets from `config/config.php`, never read it with `cat`/`grep`/`head`/`tail`; if a value is needed read only `db.name` through PHP. No XAMPP or MariaDB service change. No E2E harness beyond the `php -S` HTTP tests; Scenario 8 is the API-flow coverage.

## Evidence To Capture

- `./init.sh` summary lines; `work_order_list` / `api` counts.
- Each negative check with its failing tests and the restored checksums.
- Smoke statuses, counts, order and key lists on 8110; `tasklist`; DB left at the baseline.
- A statement that real passwords and the LLM key were never read into output and only `hm_api_get_work_orders` was touched.

## Validator Checklist

- [ ] `get-work-orders` is in `src/Api/routes.php` wrapped in `ProtectedEndpoint::fromDefaultConfig`; route keys are exactly the nine listed; requiring routes loads nothing.
- [ ] The query is only in `src/Catalog/WorkOrderCatalog.php` (explicit columns, LEFT JOIN for the assignee, `ORDER BY w.created_at DESC, w.id DESC`, no I/O); the `src/Catalog` scan passes; `src/WorkOrder/` and `CreateWorkOrderHandler` are unchanged.
- [ ] Items match the contract exactly (keys, int ids, `{code, name}` from JOINs, `assignee` null, verbatim description, `created_at` `...Z` with no conversion); newest first with the id tie-break.
- [ ] No username, hash or token in any response; 401 identical for every token failure; Router errors unchanged; no 422.
- [ ] Tests use random fixture users/passwords, leave the DB at baseline; no secret in files, output or diff.
- [ ] `ARCHITECTURE.md` / `CONSTRAINTS.md` updated as listed; only this feature's `feature_list.json` entry changed; `PROGRESS.md` only appended; no filters, tools, schema change or UI; nothing committed or pushed by the implementer.
