# Feature Implementation Spec: Read one work order with its status history

## Source Feature

- `id`: api-get-work-order
- `area`: work-orders
- `depends_on`: api-create-work-order (accepted)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`
- Worktree: branch `feature/api-get-work-order` (base `poc-mvp` @ 8354461), database `hm_api_get_work_order` (exists; `config/config.php` `db.name` already names it), manual dev server port **8111**.

## Goal

Add the protected endpoint `POST api/get-work-order`. Given `{"id": <int>}` it returns every field of that one work order, in the same shapes as a `get-work-orders` item, plus its status history ordered oldest first. Unknown ids get a 404 JSON error. Malformed ids get the project's validation error shape with HTTP **400** (a deliberate, user-requested exception to the 422 convention, local to this route).

The query goes in the existing read-only `App\Catalog\WorkOrderCatalog` as a new method `workOrder(int $id): ?array`. The future MCP tool `get_work_order` (`mcp-work-order-tools`) will call that method unchanged. `workOrders()` and its output do not change.

## Non-Goals

- The `get_work_order` / `list_work_orders` tools, `ToolRegistry`, MCP or AI Prefill changes (`mcp-work-order-tools`). No LLM calls.
- Status changes, edits, history writes (`api-update-work-order`), summary counts, UI (`ui-work-order-detail`).
- Any change to `db/`, `config/config.example.php`, Router, `ApiError`, `BodyField`, `ProtectedEndpoint`, `TokenGuard`, `LoginHandler`, `src/WorkOrder/`, the other catalog classes, or the `SELECT_FROM` / `ORDER_BY` constants and `item()` mapping of `WorkOrderCatalog`.
- Filters, field selection, pagination of the history.

## Job Story

When I open one work order,
I want to see all its fields and who moved it through which status and when,
so I can understand its state before acting on it, and MCP clients can later read the same data through the same query.

## Users And Permissions

- No valid token: the identical 401 `UNAUTHENTICATED` from `ProtectedEndpoint`.
- Any technician with a live token can read any work order (one role, no ownership filter). The handler reads only `id` from the body and does not use the acting user.

## Contract (load-bearing)

- **`POST api/get-work-order`**, body `{"id": <JSON integer >= 1>}`; every other body key is ignored.
- **200** `{"work_order": <detail>}`. `<detail>` has exactly these keys in this order: the 11 `get-work-orders` item keys (`id`, `created_at`, `status`, `priority`, `location`, `level1_typology`, `level2_typology`, `level3_typology`, `creator`, `assignee`, `description`) with identical shapes and rules (int ids, `{code, name}` from the lookup JOINs, `location` with `location_type`, L1/L2 derived through the L3 parents, `creator`/`assignee` as `{id, first_name, last_names}`, `assignee` `null` when unassigned, description verbatim, `created_at` `YYYY-MM-DDTHH:MM:SSZ` unconverted), then **`status_history`**: a list of entries, each with exactly the keys
  ```json
  {"changed_at":"2026-12-04T09:15:02Z","status":{"code":"ASSIGNED","name":"Asignado"},"user":{"id":1,"first_name":"Juan","last_names":"García Solo"}}
  ```
  - `changed_at`: stored UTC `DATETIME`, same conversion and format check as `created_at` (space to `T`, append `Z`, no time-zone conversion; another format is a `RuntimeException`, Router 500).
  - `status` `{code, name}` from a JOIN to `statuses`; `user` from an inner JOIN to `users` on `changed_by_user_id` (NOT NULL FK).
  - **Order: oldest first, `ORDER BY h.changed_at ASC, h.id ASC`** (the id breaks same-second ties; matches index `ix_work_order_status_history_order`). Only rows of this work order. A work order without history rows (only possible with fixture data) gives `[]`.
  - For a given id, `<detail>` minus `status_history` is identical to that id's item in `workOrders()`.
- **Validation (400, user decision)**: `id` missing, `null`, string (`"1"`), float (`1.0`, `1.5`, `1e3`), bool, array/object, `0` or negative → **HTTP 400** with body exactly `{"error":{"code":"VALIDATION_ERROR","message":"Revisa los campos marcados.","fields":{"id":"Indica un parte de trabajo válido."}}}`, thrown **before** `Config::loadDefault()` or any connection.
  - This is a **deliberate per-user exception** to the project's 422 convention (`ARCHITECTURE.md` API: "Validation errors" and the "Parent-id rule"). Only this route answers 400; every other endpoint keeps 422, and `BodyField::positiveId` stays unchanged (still 422).
  - Implemented locally in the route: call `BodyField::positiveId($request->body, 'id', 'Indica un parte de trabajo válido.')` inside a `try`, catch only `ApiError`, and rethrow `new ApiError(400, $e->errorCode, $e->getMessage(), $e->fields)` (code, message and fields preserved). The `try` wraps only that call, so no other `ApiError` is remapped.
  - Same status as the Router's `INVALID_JSON` (body not a JSON object), but a different `code`; clients tell them apart by `error.code`.
- **Not found (404)**: a well-formed id with no row (incl. ids above `INT UNSIGNED` max such as `4294967296` and `PHP_INT_MAX`) → 404 `WORK_ORDER_NOT_FOUND` `Parte de trabajo no encontrado.` (no `fields`). The code follows the example already in `tests/api/router_test.php:146`; distinct from the Router's `NOT_FOUND` (`Endpoint no encontrado.`) so clients can tell them apart.
- **Check order**: Router 405 / 404 / 400 `INVALID_JSON` → 401 → 400 `VALIDATION_ERROR` (id) → query → 404 or 200. Config/DB failure → Router 500 `INTERNAL_ERROR` with its one log line.
- **Never** in the response: `username`, `password_hash`, any token or token hash, AI Prefill log data. Standard three headers; non-ASCII unescaped.

## Acceptance Scenarios

### Scenario 1: full detail and history for created orders (feature verification)
Given a fresh schema seeded by `Seeder::run` (random per-run passwords) and a live token for user 1
When two orders are created through the real `create-work-order` route (one with assignee 2, one without) and `get-work-order` is called for each id
Then each is 200 `{"work_order": ...}` with the contract keys in order, seed names from `docs/seed-data.md`, `created_at` equal to the create response, and `status_history` = one entry (`changed_at` = `created_at`, status `ASSIGNED` / `PENDING`, `user` = user 1). Detail minus `status_history` equals the matching `workOrders()` item.

### Scenario 2: history order, ties and isolation
Given fixture orders 1 and 2 and history rows inserted directly (status ids resolved by `code`) with `changed_at` out of id order, two rows of order 1 sharing one `changed_at`, different users, all five status codes, and rows for order 2
Then order 1's history is exactly its rows by `changed_at` ASC then id ASC, with the right `{code, name}` and users, and no row of order 2. Reversing either sort key fails this test. An order with no history rows gives `"status_history":[]`.

### Scenario 3: UTC values are not converted
Given `created_at = '2026-03-29 02:30:00'` and history `changed_at` values `'2026-03-29 02:30:00'` and `'2026-12-31 23:59:59'`
Then they come back as `...T02:30:00Z` / `...T23:59:59Z` with `date_default_timezone_set('Europe/Madrid')` (restored in `finally`) and a connect closure running `SET time_zone = '+01:00'`.

### Scenario 4: unknown id is 404
With a live token, ids `999`, `4294967296` and `PHP_INT_MAX` on a seeded DB with orders, and id `1` on an empty `work_orders`, get the exact 404 body; `workOrder()` returns `null`; nothing logged.

### Scenario 5: malformed id is 400 VALIDATION_ERROR before any config or connection
- Fresh process, real inner handler (via `ReflectionProperty(ProtectedEndpoint::class, 'handler')`, as in `typology_catalog_test.php` Scenario 5), every invalid value above: an `ApiError` with status 400, code `VALIDATION_ERROR`, message `Revisa los campos marcados.`, fields exactly `{"id":"Indica un parte de trabajo válido."}`, and no config file, `App\Config`, `App\Db\Connection` or `App\Catalog\WorkOrderCatalog` loaded.
- Live with a valid token: the same table through the real routes gives status 400 and the exact body above (not 422, not `INVALID_JSON`), nothing logged, row counts unchanged.
- Convention intact: `BodyField::positiveId` still throws 422 (direct call), and `get-level-2-typologies` with `{"level1_typology_id":"1"}` and a valid token is still 422 (the exception does not spread).

### Scenario 6: nothing secret leaks; other body keys ignored
Fixture users with random usernames (`zz_probe_<hex>`) and hashes of random passwords as creator, assignee and history users; tokens for them. Class, route (bodies `{"id":1}` and `{"id":1,"work_order_id":2,"username":"x","status":"SOLVED"}`) give equal results; raw bodies contain no username, stored hash, `$2y$`, raw token, token hash or `"username"`/`"password_hash"`/`"token"`/`"token_hash"` key (`assert_true(!str_contains(...))` with labels, never `assert_same` on secrets).

### Scenario 7: tokens
Missing / empty / `Basic` / bare / 63-hex / uppercase / unknown / expired tokens get the identical 401, also when the body's `id` is invalid (401 before the 400 `VALIDATION_ERROR`); nothing logged.

### Scenario 8: registered, protected, lazy, read-only
Requiring `src/Api/routes.php` in a fresh process: keys exactly `login`, `get-location-types`, `get-locations`, `get-level-1-typologies`, `get-level-2-typologies`, `get-level-3-typologies`, `get-users`, `create-work-order`, `get-work-orders`, `get-work-order` (in that order), all but `login` `ProtectedEndpoint`, nothing loaded. The `src/Catalog` scan in `location_catalog_test.php` passes unchanged. Calls leave every table's row count unchanged.

### Scenario 9: over HTTP (`php -S -t public`)
Real `login` (random per-run password) → `get-work-order` 200 with the expected body (raw contains `"name":"Habitación"` unescaped); unknown id 404; `{"id":"1"}` 400 `VALIDATION_ERROR` with `fields.id`; `[1]` 400 `INVALID_JSON`; no token 401; `GET` 405 `Allow: POST`; standard headers each time. Schema re-applied in `finally`.

## Repository Research

### Files Inspected

- `src/Catalog/WorkOrderCatalog.php` (`SELECT_FROM`, `ORDER_BY`, `item()`, `utcIso()`; docblock extension point), `src/Api/routes.php`, `src/Api/BodyField.php`, `src/Api/ApiError.php`, `src/Auth/ProtectedEndpoint.php` (private `handler`).
- `db/schema.sql` (`work_order_status_history`: `changed_at DATETIME`, `changed_by_user_id` NOT NULL, index `(work_order_id, changed_at, id)`).
- `tests/api/work_order_list_test.php` (helpers to copy; its source check at lines 186-205), `tests/api/location_catalog_test.php:140-171` (`src/Catalog` scan), `tests/api/typology_catalog_test.php:190-260` (fresh-process validation pattern), `tests/api/router_test.php:146,194-196`, `tests/run.php` (substring filter).
- `docs/specs/api-get-work-orders.md`, ADR 0002 amendment (`get_work_order` row), `ARCHITECTURE.md`, `CONSTRAINTS.md`, `CONTEXT.md`, `docs/domain-model.md`, `DESIGN.md` (history dialog), `feature_list.json`, `PROGRESS.md`.

### Existing Patterns To Follow

- Catalog methods call `($this->connect)()` once per call, explicit aliased columns, `(int)`/`(string)` casts, no static state. Parameter binding with `bindValue(1, $id, PDO::PARAM_INT)` as in `TypologyCatalog`.
- Body ids via `BodyField::positiveId` before `Config::loadDefault()`, as in `get-level-2-typologies`.
- Test helpers `$freshSeeded`, `$insertToken`, `$insertFixtureUser`, `$lookupId`, `$insertOrder`, `$rowCounts`, `$realRouter`, `$call`, `$runPhp`, `$expectedItem` from `work_order_list_test.php`; one `SKIP tests/api/work_order_detail_test.php (live tests): <reason>` line.

### Current Gaps And Traps

- **Existing source check breaks.** `work_order_list_test.php` asserts exactly one `ORDER BY`, exactly one inner `JOIN users`, and no `prepare(`/`exec(` in `WorkOrderCatalog.php`. After this feature there are two `ORDER BY` (list, history), two inner `JOIN users` (creator, history user) and two `prepare(` calls. Change only those three assertions (to 2, 2 and "no `exec(`, exactly two `prepare(`"), with updated labels; keep every other assertion, including exactly one `->query(`.
- **Scan trap:** the `src/Catalog` scan forbids, case-insensitively and in comments, `INSERT|UPDATE|DELETE|REPLACE|DROP|ALTER|TRUNCATE|CREATE` (whole words), `password`, `username`, `token`, `echo`, `print`, `exit`, `die`, `\w.*`. New docblocks must avoid them (`created_at`, `changed_by_user_id` are fine; do not write "create-work-order" or "update").
- Seven test files pin the route keys / say "nine": `router_test.php:194-196`, `login_test.php:204`, `location_catalog_test.php:111,127`, `typology_catalog_test.php:164,176`, `user_catalog_test.php:99,115`, `create_work_order_test.php:137,154`, `work_order_list_test.php:157,173`. Each gains `get-work-order` (after `get-work-orders`) and "nine" → "ten".
- `utcIso()`'s exception text names `created_at`; it may be made generic (e.g. `Unexpected work order datetime format`) since it is private and the list output is unaffected.

## Technical Approach

1. **`WorkOrderCatalog::workOrder(int $id): ?array`** (public, after `workOrders()`):
   - One connection. `prepare(self::SELECT_FROM . ' WHERE w.id = ?')`, bind `$id` as `PDO::PARAM_INT`, fetch one row; none → `null`.
   - Otherwise `prepare(self::STATUS_HISTORY)` with a new private constant: `SELECT h.changed_at, s.code AS status_code, s.name AS status_name, u.id AS user_id, u.first_name AS user_first_name, u.last_names AS user_last_names FROM work_order_status_history h JOIN statuses s ON s.id = h.status_id JOIN users u ON u.id = h.changed_by_user_id WHERE h.work_order_id = ? ORDER BY h.changed_at ASC, h.id ASC`, bound the same way.
   - Return `self::item($row) + ['status_history' => <entries>]` (keys appended last); a private `historyEntry(array $row)` builds `{changed_at: utcIso(...), status, user}` with casts.
   - Two reads without a transaction: a concurrent status change between them is an accepted PoC race (no writer exists yet besides create).
   - Docblock: one paragraph stating the detail shape, the history order, `null` for an unknown id, and that `get_work_order` must reuse it.
2. **Route** after `get-work-orders` in `src/Api/routes.php`, with `use App\Api\ApiError;` and a comment line in the existing style that states the 400 is a deliberate user-requested exception to the 422 convention:
   ```php
   'get-work-order' => ProtectedEndpoint::fromDefaultConfig(
       static function (Request $request): array {
           try {
               $id = BodyField::positiveId($request->body, 'id', 'Indica un parte de trabajo válido.');
           } catch (ApiError $e) {
               // User decision: this route answers 400 (not 422) for a malformed id; same code, message, fields.
               throw new ApiError(400, $e->errorCode, $e->getMessage(), $e->fields);
           }
           $workOrder = WorkOrderCatalog::fromConfig(Config::loadDefault())->workOrder($id);
           if ($workOrder === null) {
               throw new ApiError(404, 'WORK_ORDER_NOT_FOUND', 'Parte de trabajo no encontrado.');
           }
           return ['work_order' => $workOrder];
       }
   ),
   ```
3. **Tests**: new `tests/api/work_order_detail_test.php` (filter `work_order_detail`); expected values are literals from `docs/seed-data.md` and fixtures, not read back. Update the pinned lists and the three source assertions above.

## Expected File Changes

- `src/Catalog/WorkOrderCatalog.php`: modify (new method, constant, entry mapper; docblock line; optional generic `utcIso` message). `SELECT_FROM`, `ORDER_BY`, `item()`, `workOrders()` unchanged.
- `src/Api/routes.php`: modify (register `get-work-order` with the local 400 remap). `src/Api/BodyField.php`, `ApiError.php`, `Router.php` and every other route: unchanged.
- `tests/api/work_order_detail_test.php`: create.
- `tests/api/{router,login,location_catalog,typology_catalog,user_catalog,create_work_order}_test.php`: route-key pins and "nine" → "ten" only. `tests/api/work_order_list_test.php`: the same, plus the three source-check assertions.
- `ARCHITECTURE.md`: modify (below). `feature_list.json`: only the `api-get-work-order` entry. `PROGRESS.md`: append only an `api-get-work-order` section.

## Visual Design Impact

- UI involved: no. The payload has what `DESIGN.md` screen 4 and the history dialog need (all fields; history entries with date, status, user). The API is oldest first; the UI may reverse it for the "newest first" mobile cards. New design artifact required: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Layout `Catalog/` line: `WorkOrderCatalog (every work order newest first; one work order with its status history; reused by list_work_orders / get_work_order)`. API: new "Work order detail" bullet (body, 400 `VALIDATION_ERROR` / 404 `WORK_ORDER_NOT_FOUND` codes and messages, detail shape, history order, check order). It **must** record the 400 as a deliberate per-user exception to the 422 convention (user decision 2026-12-04; only `get-work-order`; same `VALIDATION_ERROR` shape; `BodyField::positiveId` and all other endpoints stay 422), and the existing "Validation errors" sentence ("Later endpoints reuse this shape") gets a short note pointing to that exception. Verification: bullet for `tests/api/work_order_detail_test.php`.
- `CONSTRAINTS.md`: not needed (existing `src/Catalog/` and route rules cover it; the 400 is recorded in `ARCHITECTURE.md`, it is not a new MUST rule).
- `AGENTS.md`: not needed. ADR 0002, `CONTEXT.md`, `docs/domain-model.md`, `docs/technical-discovery.md`: not needed (already consistent).

## Implementation Plan

1. Add `workOrder()` and register the route; update the pinned lists and source assertions; `php tests/run.php api` green.
2. Write `work_order_detail_test.php`: connection-free part, then live and HTTP.
3. Gate, negative checks, smoke on 8111.
4. `ARCHITECTURE.md`, feature entry, `PROGRESS.md`.

## Implementation Tasks

- [ ] `WorkOrderCatalog::workOrder()` per Technical Approach 1; docblock free of the scan's words.
- [ ] Route per Technical Approach 2 (the `try` wraps only the `positiveId` call).
- [ ] Pinned route keys / names in seven files; three source assertions in `work_order_list_test.php`.
- [ ] Connection-free tests: Scenario 8 subprocess; Scenario 5 fresh-process table (status 400, code/message/fields exact) and the direct `BodyField::positiveId` 422 check; Scenario 7 header table (incl. invalid body); GET 405 + `Allow`, `[1]` 400 `INVALID_JSON` (distinct code from the id 400), near-miss `get-workorder` / `get-work-order-detail` / `work-order` 404; probe route with a throwing connect → 500, one log line, no detail; lazy `fromConfig`; source check (`self::SELECT_FROM . ' WHERE w.id = ?'`, `ORDER BY h.changed_at ASC, h.id ASC`, `JOIN statuses s ON s.id = h.status_id`, `JOIN users u ON u.id = h.changed_by_user_id`, `PDO::PARAM_INT`, no `{$id}` / `. $id` interpolation, no `NOW(` / `CONVERT_TZ` / `DateTime` / `date(`, no Spanish status names).
- [ ] Live tests: Scenarios 1-7 (live parts), 8 row counts, 9 HTTP re-applying the schema in `finally`.
- [ ] Random fixture users/passwords; never read `config/config.php` values except through `test_db_connect()` / `App\Config`.
- [ ] Docs, feature entry, `PROGRESS.md` section.

## Verification Plan

- `./init.sh` (Git Bash): 0 syntax errors, 0 failures, `== Gate passed ==`, no `SKIP` for `work_order_detail_test.php` (DB `hm_api_get_work_order`). Starts no long-running process.
- `php tests/run.php work_order_detail`, `php tests/run.php work_order_list`, `php tests/run.php api`: 0 failures.
- Negative checks (temporary, reverted, sha256 before/after; record failing test names): (a) route unwrapped → token_guard Scenario 6 + Scenario 8; (b) history `ORDER BY h.changed_at DESC` → Scenario 2; (c) history ordered by `h.id` only → Scenario 2; (d) history `WHERE` removed → Scenario 2; (e) `is_numeric` / `(int)` cast accepted for `id` → Scenario 5; (f) config loaded before validation → Scenario 5 fresh process; (e2) the remap removed (route answers 422) → Scenario 5 (both parts) + Scenario 9; (e3) remap drops `fields` or changes the code (e.g. `INVALID_JSON`) → Scenario 5; (e4) `BodyField::positiveId` changed to 400 → Scenario 5 convention checks + `typology_catalog` 422 tests; (e5) `try` widened to wrap the catalog call and 404 → Scenario 4 (404 becomes 400); (g) `null` mapped to 200 `{"work_order":null}` → Scenario 4; (h) 404 thrown as `NOT_FOUND` / `Endpoint no encontrado.` → Scenario 4; (i) `changed_at` via `DateTime` Europe/Madrid → Scenario 3 + source check; (j) `u.username` selected and returned → `src/Catalog` scan + Scenario 6; (k) `$id` interpolated into the SQL → source check; (l) `SELECT_FROM` changed (e.g. a column dropped) → `work_order_list` tests.
- Manual smoke on **8111**, only `hm_api_get_work_order`: apply the schema with `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf hm_api_get_work_order < db/schema.sql`; scratch script in the session scratchpad: `Seeder::run()` with random in-memory passwords, `php -S 127.0.0.1:8111 -t public` via array-form `proc_open` (stopped in `finally`); login 200; create one order with and one without assignee; `get-work-order` 200 for each (keys, 1 history entry, `Z` timestamps, `assignee` null on the second); `{"id":999}` 404 `WORK_ORDER_NOT_FOUND`; `{"id":"1"}` 400 `VALIDATION_ERROR` with `fields.id`; `{"level1_typology_id":"1"}` on `get-level-2-typologies` still 422; no token 401; GET 405 `Allow: POST`. Print statuses, codes, ids and key lists only. Re-apply the schema; check `tasklist /FI "IMAGENAME eq php.exe"` and port 8111 free.
- Security: never print, log or commit secrets from `config/config.php`; never read it with `cat`/`grep`/`head`/`tail` (only via `App\Config` / `test_db_connect()`). No XAMPP or MariaDB service change; no other database. No E2E harness exists beyond `php -S` HTTP tests; Scenario 9 covers the API flow.
- Implementer: no commit or push; only this feature's `feature_list.json` entry; `PROGRESS.md` append only.

## Evidence To Capture

- `./init.sh` summary lines; counts for `work_order_detail`, `work_order_list`, `api`.
- Each negative check with failing tests and restored checksums.
- Smoke statuses/codes/keys on 8111; `tasklist`; DB left at the baseline schema.
- Statement that no secret was read into output and only `hm_api_get_work_order` was touched.

## Validator Checklist

- [ ] `get-work-order` registered after `get-work-orders`, wrapped in `ProtectedEndpoint::fromDefaultConfig`; ten route keys pinned; requiring routes loads nothing.
- [ ] Query only in `WorkOrderCatalog::workOrder()` (prepared, `PARAM_INT`, reuses `SELECT_FROM` + `item()`, history ordered `changed_at ASC, id ASC`, no I/O); `src/Catalog` scan passes; `workOrders()` output and list tests unchanged apart from the three named source assertions.
- [ ] Detail matches the contract (list keys + `status_history`, UTC `...Z`, `{code, name}` from JOINs, `assignee` null); 400 `VALIDATION_ERROR` (exact message and `fields.id`) before config for every malformed id, done locally in the route; `BodyField::positiveId` and other endpoints still 422; 404 `WORK_ORDER_NOT_FOUND` for unknown ids; 401 before the 400.
- [ ] `ARCHITECTURE.md` records the 400 as a deliberate per-user exception to the 422 convention.
- [ ] No username, hash or token in any response; random fixture secrets; DB left at baseline; no secret in files, output or diff.
- [ ] `ARCHITECTURE.md` updated; only this feature's `feature_list.json` entry changed; `PROGRESS.md` only appended; no tool, MCP, schema or UI change; nothing committed or pushed by the implementer.

## Decisions

- **400 for a malformed `id` (resolved 2026-12-04, user's explicit instruction via the orchestrator).** Every other endpoint uses 422 `VALIDATION_ERROR`; `get-work-order` answers 400 with the same shape, implemented locally in the route. Consequence: the API now has two validation statuses (422 elsewhere, 400 here), and 400 is shared with the Router's `INVALID_JSON` (distinct `code`). The frontend must branch on `error.code`, not on the status.

## Open Questions

- None.
