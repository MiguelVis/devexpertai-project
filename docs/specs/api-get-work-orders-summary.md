# Feature Implementation Spec: Dashboard summary counts work orders

## Source Feature

- `id`: api-get-work-orders-summary
- `area`: work-orders
- `depends_on`: api-create-work-order (accepted)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`
- Worktree: branch `feature/api-get-work-orders-summary` (base `poc-mvp`), database `hm_api_get_work_orders_summary` (exists; `config/config.php` `db.name` names it), manual dev server port **8112**. Baseline `./init.sh`: 342 tests, 0 failures.

## Goal

Add the protected endpoint `POST api/get-work-orders-summary`, the data source of the dashboard (`ui-dashboard`, DESIGN.md core screen 2: "Por estado" and "Abiertos por prioridad"). It returns the number of work orders per status for all five statuses and the number of **open** work orders per priority for all three priorities, zeros included, each entry with its `code` and its display `name`.

"Open" means the work order's status has `statuses.is_closed = 0`. The query never names status codes or ids: closedness comes only from the `is_closed` column. The counts come from one new read-only method in `App\Catalog\WorkOrderCatalog` (ADR 0002 section 3, `CONSTRAINTS.md` "catalog and work-order read queries").

## Non-Goals

- Any UI (`ui-dashboard`), MCP tool, `ToolRegistry` change, or LLM call.
- Filters, date ranges, per-assignee or per-location counts, a grand total, or counts of closed orders per priority. The body is ignored.
- Any change to `workOrders()`, `workOrder()`, `workOrderPage()`, their SQL constants (`SELECT_FROM`, `FROM_JOINS`, `ORDER_BY`, `STATUS_HISTORY`) or their output.
- Any change to `db/`, `config/config.example.php`, the Router, `ProtectedEndpoint`, `TokenGuard`, `BodyField`, `src/WorkOrder/`, `src/Tools/`, `src/Mcp/`, other catalog classes, `WorkOrderTools::STATUS_CODES` / `PRIORITY_CODES`.
- Editing other features' entries in `feature_list.json` or other sections of `PROGRESS.md`.

## Job Story

When I log in at the start of a shift,
I want to see at a glance how many work orders are in each status and how many open ones are high, medium or low priority,
so I can decide what to tackle first.

## Users And Permissions

- No valid token: 401 `UNAUTHENTICATED` from `ProtectedEndpoint`, identical to the other endpoints.
- Any technician with a live token sees the hotel-wide counts (one role). The handler does not use the acting user and reads nothing from the body.

## Contract (load-bearing)

- **`POST api/get-work-orders-summary`**, registered in `src/Api/routes.php` as `ProtectedEndpoint::fromDefaultConfig(static fn (Request $request): array => WorkOrderCatalog::fromConfig(Config::loadDefault())->summary())`. Body ignored: empty, `{}`, or any JSON object (e.g. `{"status":"SOLVED","open_only":true}`) give the same 200.
- **200 body** (example: empty `work_orders` table, the real lookup rows):

```json
{"by_status":[
  {"code":"PENDING","name":"Pendiente","count":0},
  {"code":"ASSIGNED","name":"Asignado","count":0},
  {"code":"SOLVING","name":"En resolución","count":0},
  {"code":"SOLVED","name":"Resuelto","count":0},
  {"code":"CANCELLED","name":"Cancelado","count":0}],
 "open_by_priority":[
  {"code":"HIGH","name":"Alta","count":0},
  {"code":"MEDIUM","name":"Media","count":0},
  {"code":"LOW","name":"Baja","count":0}]}
```

- Exactly two top-level keys, in this order: `by_status`, `open_by_priority`. Each is a JSON **list** of objects with exactly `code`, `name` (strings from the lookup table, never mapped in PHP) and `count` (JSON integer >= 0), in that key order.
- **"Keyed by code" decision:** each entry is identified by its `code` key inside a list, not by an object whose member names are codes. Reasons: JSON object member order is not guaranteed (RFC 8259) while the dashboard needs a stable order; the repo convention is "lists go under a named key"; `{code, name}` is the existing status/priority shape (`get-work-orders`). The client can index by `code` itself.
- **One entry per lookup row**, zeros included: `by_status` has one entry per `statuses` row (5), `open_by_priority` one per `priorities` row (3), whatever the work orders.
- **Order, from the lookup tables' `sort_order` column** (UNIQUE in `db/schema.sql`, so the order is total and stable):
  - `by_status`: `ORDER BY s.sort_order ASC` → PENDING, ASSIGNED, SOLVING, SOLVED, CANCELLED (lifecycle order).
  - `open_by_priority`: `ORDER BY p.sort_order DESC` → HIGH, MEDIUM, LOW (most urgent first, as in the feature text and DESIGN.md "Alta, Media, Baja"; `priorities.sort_order` is LOW=1, MEDIUM=2, HIGH=3).
- **Counts:** `by_status[i].count` = number of `work_orders` rows with that `status_id`. `open_by_priority[i].count` = number of `work_orders` rows with that `priority_id` whose status has `is_closed = 0`. So the sum of `open_by_priority` counts equals the sum of `by_status` counts over statuses with `is_closed = 0`.
- **Errors**, check order: Router 405 (`Allow: POST`) → 404 → 400 → 401 → query. No 422 and no new error codes: the endpoint has no input to validate. Config or DB failure → the Router's 500 `INTERNAL_ERROR` with its one log line, no detail in the body.
- **Unreadable body (decision):** like every other body-ignoring endpoint (`get-work-orders`, `get-users`, `get-locations`; see `work_order_list_test.php` "Router errors"), a body that is not a JSON object (`[1]`, `null`, `"x"`, malformed JSON) is the Router's **400 `INVALID_JSON`** `El cuerpo de la petición debe ser un objeto JSON.`, returned **before** the token check (so also without a token). "Body ignored" applies only to readable bodies; this follows the ARCHITECTURE.md 400 vs 422 rule (400 only for an unreadable request). Nothing changes in the Router.
- **Headers/encoding:** the standard three headers; `En resolución` not escaped.

## Acceptance Scenarios

### Scenario 1: counts match known work orders, zeros included
Given a fresh schema seeded with `Seeder::run` (random per-run passwords), two orders created through the real `create-work-order` route (one with assignee → ASSIGNED, one without → PENDING) and fixture orders inserted directly (status/priority ids looked up by code) so that SOLVING has 1, SOLVED 2, CANCELLED 1 and at least one status/priority pair is empty
When `summary()` and the route are called with a live token
Then `by_status` counts equal the inserted distribution per status, and each priority count equals the open orders (PENDING, ASSIGNED, SOLVING) of that priority; a priority with no open orders is 0. Class result and route body are identical.

### Scenario 2: closed orders are excluded from the priority counts
Given orders where every SOLVED and CANCELLED order is HIGH and no open order is HIGH
Then `by_status` counts them under SOLVED / CANCELLED, and `open_by_priority` HIGH is 0. Adding one SOLVING HIGH order makes HIGH 1.

### Scenario 3: empty table
Given the schema with no work orders
Then the body equals the example above exactly (5 + 3 entries, all 0).

### Scenario 4: codes, names and order come from the lookup tables
Then `array_column(by_status, 'code')` equals `SELECT code FROM statuses ORDER BY sort_order` and the literal list above; names equal the table's `name` column and the literals; `open_by_priority` codes equal `SELECT code FROM priorities ORDER BY sort_order DESC` (HIGH, MEDIUM, LOW). Each entry has exactly `code`, `name`, `count`; `count` is `int`.

### Scenario 5: body ignored, unreadable body 400
When called with empty body, `{}`, `{"status":"SOLVED","open_only":true,"priority":"LOW"}`
Then the three 200 bodies are identical. `[1]`, `null` and `{bad` give 400 `INVALID_JSON`, also without a token.

### Scenario 6: 401 and Router errors
Missing, empty, `Basic`, bare, 63-hex, uppercase, unknown and expired tokens → the identical 401 `UNAUTHENTICATED` body, nothing logged. `GET` → 405 + `Allow: POST`. Near-miss names (`get-work-order-summary`, `get-work-orders-summary/`, `get-summary`) → 404.

### Scenario 7: read-only, existing reads unchanged
Row counts of every table are unchanged after the calls. `workOrders()`, `workOrder()`, `workOrderPage()` results on the same data equal what the existing tests expect (their tests keep passing unmodified except the source-count lines listed below).

### Scenario 8: failures and laziness
A `WorkOrderCatalog` with a throwing connect → Router 500, one log line, no detail. `fromConfig()` does not connect until `summary()` is called. Requiring `routes.php` loads no config, `Connection`, `TokenGuard` or `WorkOrderCatalog`.

## Repository Research

### Files Inspected

- `src/Catalog/WorkOrderCatalog.php` — target class; constants, `(int)` casts, `$pdo->query()` for constant SQL, `is_closed = 0` already used by `workOrderPage()`.
- `src/Api/routes.php`, `src/Api/Router.php` — registration pattern; body decoded (400) before the handler, so before the guard.
- `db/schema.sql` — `statuses (id, code, name, is_closed, sort_order)` and `priorities (id, code, name, sort_order)`, `sort_order` UNIQUE, priorities LOW=1..HIGH=3.
- `tests/api/work_order_list_test.php`, `work_order_detail_test.php`, `tests/tools/work_order_tools_test.php`, `location_catalog_test.php` (src/Catalog scan) — test helpers to copy and source assertions affected.
- `ARCHITECTURE.md`, `CONSTRAINTS.md`, `DESIGN.md` (dashboard tiles, "Empty dashboard: all tiles with 0"), `CONTEXT.md` (closed statuses), `docs/technical-discovery.md` line 5, `feature_list.json` (this entry and `ui-dashboard`).

### Existing Patterns To Follow

- Body-ignoring protected route as a one-line closure (`get-work-orders`, `get-users`).
- `src/Catalog/` scan (`location_catalog_test.php` Scenario 5): only `SELECT`, no `*` wildcards (`SELECT *`, `alias.*`, `* FROM`), no `password`/`username`/`token` text (comments too), no I/O, no `static $`.
- No status/priority literals in `WorkOrderCatalog.php` (`'PENDING'`, `'LOW'`, `'HIGH'`, Spanish names) — list and detail source checks.
- Live tests: `$freshSeeded`, `$insertToken`, `$lookupId`, `$insertOrder`, `$rowCounts`, `$realRouter`, `$call` from `work_order_list_test.php`; last live test re-applies `db/schema.sql`; HTTP run via `tests/lib/dev_server.php`.

### Current Gaps

- Adding a route breaks the exact route-list assertions in 9 test files; adding SQL changes the count assertions in `work_order_list_test.php`. Both are expected, narrow test updates (below).
- No status-change endpoint yet: SOLVING/SOLVED/CANCELLED orders come only from direct fixture inserts in tests.

## Technical Approach

Add two private constants and one public method to `WorkOrderCatalog`, one connection, two constant statements via `$pdo->query()` (no parameters, so no prepare; `PDO::prepare` count stays 4):

```php
private const STATUS_COUNTS = 'SELECT s.code, s.name, COUNT(w.id) AS work_order_count'
    . ' FROM statuses s LEFT JOIN work_orders w ON w.status_id = s.id'
    . ' GROUP BY s.id, s.code, s.name, s.sort_order ORDER BY s.sort_order ASC';
private const OPEN_PRIORITY_COUNTS = 'SELECT p.code, p.name, COUNT(o.id) AS work_order_count'
    . ' FROM priorities p LEFT JOIN (SELECT w.id, w.priority_id FROM work_orders w'
    . ' JOIN statuses s ON s.id = w.status_id WHERE s.is_closed = 0) o ON o.priority_id = p.id'
    . ' GROUP BY p.id, p.code, p.name, p.sort_order ORDER BY p.sort_order DESC';

/** @return array{by_status: list<array{code: string, name: string, count: int}>, open_by_priority: list<...>} */
public function summary(): array
```

Each row maps to `['code' => (string), 'name' => (string), 'count' => (int)]` via one private static helper. The SQL above is the intended form; equivalent explicit-column SQL is acceptable if it keeps: LEFT JOIN from the lookup table (zeros), `COUNT(<column>)` not `COUNT(*)`, `is_closed = 0` as the only openness test, `sort_order` ordering, no literals. Two statements without a transaction: a save between them may make the groups disagree by one (accepted PoC, same as `workOrderPage()`). Update the class docblock to mention `summary()` (no word "token"/"password"/"username").

## Expected File Changes

- `src/Catalog/WorkOrderCatalog.php` — modify: two constants, `summary()`, row helper, docblock. Existing members untouched.
- `src/Api/routes.php` — modify: register `get-work-orders-summary` (comment line pointing to this spec).
- `tests/api/work_order_summary_test.php` — create: Scenarios 1-8 (connection-free + live + HTTP), `SKIP tests/api/work_order_summary_test.php (live tests): <reason>` without a disposable DB.
- Route-list updates (add `'get-work-orders-summary'` after `'get-work-order'`, nothing else): `tests/api/login_test.php`, `router_test.php`, `location_catalog_test.php`, `typology_catalog_test.php`, `user_catalog_test.php`, `create_work_order_test.php`, `work_order_list_test.php`, `work_order_detail_test.php`, `work_order_inference_test.php` (rename "exactly the ten/eleven" labels if they state a count).
- `tests/api/work_order_list_test.php` source check — `->query(` count 1 → 3, `ORDER BY` count 2 → 4 (labels updated); prepare count 4, inner `JOIN users` 2 unchanged.
- `ARCHITECTURE.md`, `feature_list.json` (this entry only), `PROGRESS.md` (append this feature's section only).

## Visual Design Impact

- UI involved: no. Design source: not applicable. `ui-dashboard` consumes the contract; DESIGN.md's "Abiertos por prioridad" order (Alta, Media, Baja) is why priorities are DESC.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update — Directory Layout `Catalog/` line (WorkOrderCatalog adds `summary()`); new API bullet "Work order summary" with the contract, order columns, `is_closed` rule and 400 decision; Verification bullet for `work_order_summary_test.php`.
- `CONSTRAINTS.md`: not needed — existing rules (catalog read-only, codes not names, protected endpoints, 400/422) cover it.
- `AGENTS.md`: not needed — no workflow change.
- `docs/technical-discovery.md`: not needed — line 5 already describes the endpoint.

## Implementation Plan

1. Add constants, `summary()` and helper to `WorkOrderCatalog`; register the route.
2. Update the 9 route lists and the two counts in `work_order_list_test.php`; run `./init.sh` (existing suites green).
3. Write `tests/api/work_order_summary_test.php`; run it; run negative checks.
4. Manual smoke on port 8112; update ARCHITECTURE.md, the feature entry and PROGRESS.md.

## Implementation Tasks

- [ ] `WorkOrderCatalog::summary()` with the two constant queries and int casts.
- [ ] Route `get-work-orders-summary` wrapped in `ProtectedEndpoint`.
- [ ] Route-list and source-count test updates (narrow).
- [ ] Connection-free tests: route set / protection / lazy loading (subprocess), source check (contains `s.is_closed = 0`, `ORDER BY s.sort_order ASC`, `ORDER BY p.sort_order DESC`, `LEFT JOIN work_orders w ON w.status_id = s.id`; no `'SOLVED'`, `'CANCELLED'`, `status_id IN`, `status_id = <digit>`, `COUNT(*)`), 401 table, Router errors incl. `[1]` 400 without token, 500 on throwing connect, lazy `fromConfig`.
- [ ] Live tests: Scenarios 1-5, 7 through class and real routes; HTTP run over `php -S -t public`; last test re-applies the schema.
- [ ] Docs and evidence.

## Verification Plan

- `./init.sh` → exit 0, 0 syntax errors, 0 failures, no SKIP (DB `hm_api_get_work_orders_summary`).
- `php tests/run.php work_order_summary`, `php tests/run.php work_order_list`, `php tests/run.php work_order_detail`, `php tests/run.php work_order_tools`, `php tests/run.php api` → 0 failures.
- Negative checks (temporary, restore byte-identical, record sha256): (a) route unwrapped → protection test fails; (b) `INNER JOIN` instead of LEFT → zero-count tests fail; (c) `is_closed` filter removed → Scenario 2 fails; (d) filter replaced by literal codes → source check fails; (e) priority ORDER `ASC` → Scenario 4 fails; (f) `count` left as string → type check fails.
- Manual smoke: `php -S 127.0.0.1:8112 -t public` against `hm_api_get_work_orders_summary` only (schema + `Seeder::run` with random in-memory passwords, never the real ones; never `cat`/`grep`/`head`/`tail` `config/config.php`): login → summary (all zeros) → create two orders → summary (PENDING 1, ASSIGNED 1, priorities per L3 defaults) → `[1]` 400, no token 401, GET 405. Stop the server, confirm port 8112 free, re-apply the schema. No LLM calls.
- No E2E harness beyond the HTTP-over-`php -S` tests; that is sufficient for an API-only feature.

## Evidence To Capture

- `./init.sh` summary lines, per-filter counts, negative-check results with sha256, smoke results (statuses and bodies, no secrets) in this feature's `evidence` and its PROGRESS.md section.

## Validator Checklist

- [ ] Contract matches exactly (keys, order, int counts, zeros, codes/names from DB, priorities HIGH→LOW).
- [ ] Openness only via `is_closed`; no status/priority literals or ids in `WorkOrderCatalog.php`.
- [ ] `workOrders()`/`workOrder()`/`workOrderPage()` and their constants unchanged (diff).
- [ ] `[1]` → 400 `INVALID_JSON` before 401; no 422 path.
- [ ] Test edits outside the new file are only route lists and the two counts.
- [ ] Only this feature's `feature_list.json` entry and an appended PROGRESS.md section changed; no secrets printed or committed.
