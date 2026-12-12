# Feature Implementation Spec: Read one work order with its status history

## Source Feature

- `id`: api-get-work-order
- `area`: work-orders
- `depends_on`: api-create-work-order (accepted)
- `status`: not_started at first planning; accepted, then set back to `in_progress` for the 2026-12-04 repair round
- `source`: `feature_list.json`
- Worktree: branch `feature/api-get-work-order` (base `poc-mvp`), database `hm_api_get_work_order` (exists; `config/config.php` `db.name` already names it), manual dev server port **8111**.

## Repair Round (2026-12-04)

- **Why.** User decision 2026-12-04 replaces the earlier per-route 400: HTTP **400** is only for structural/syntax errors that stop the server from reading the request (the Router's `INVALID_JSON`). HTTP **422** `VALIDATION_ERROR` is for a readable request whose data fails validation or a business rule. A malformed `id` on `get-work-order` is therefore the standard 422.
- **Change.** In `src/Api/routes.php` the route calls `BodyField::positiveId` directly. The `try`/`catch` that rethrows with status 400 and the comments describing the exception are removed. Response body unchanged: same code, message (`Revisa los campos marcados.`) and `fields.id` (`Indica un parte de trabajo válido.`). `use App\Api\ApiError;` stays, because the 404 still throws `ApiError`. `tests/api/work_order_detail_test.php` expects 422 (the `[1]` → 400 `INVALID_JSON` test stays). `ARCHITECTURE.md` drops the "one deliberate exception" wording and records the general 400/422 rule. Nothing else changes: catalog, query, 404, history, other routes and other tests.
- **Required verification.** `./init.sh` gate. `php tests/run.php work_order_detail` and `php tests/run.php api`. A negative check: put the remap back temporarily and confirm the tests fail. A manual smoke on port 8111 using only `hm_api_get_work_order`. No LLM calls. Details are under Verification Plan.
- **Evidence.** Add one new evidence line to this feature's `feature_list.json` entry and a "repair round" note to this feature's section in `PROGRESS.md`. Do not rewrite older evidence lines or log entries, except to mark their 400 statements as superseded by the 2026-12-04 decision (for example, append "(400 superseded 2026-12-04: now 422)").

## Goal

Add the protected endpoint `POST api/get-work-order`. Given `{"id": <int>}`, it returns every field of that work order, in the same shapes as a `get-work-orders` item, plus its status history ordered oldest first. An unknown id gets a 404 JSON error. A malformed id gets the project's standard 422 `VALIDATION_ERROR`.

The query is a new method `workOrder(int $id): ?array` in the existing read-only `App\Catalog\WorkOrderCatalog`. The future MCP tool `get_work_order` (`mcp-work-order-tools`) will call that method unchanged. `workOrders()` and its output do not change.

## Non-Goals

- The `get_work_order` / `list_work_orders` tools, `ToolRegistry`, MCP or AI Prefill changes (`mcp-work-order-tools`). No LLM calls.
- Status changes, edits, history writes (`api-update-work-order`), summary counts and UI (`ui-work-order-detail`).
- No change to any of these: `db/`, `config/config.example.php`, Router, `ApiError`, `BodyField`, `ProtectedEndpoint`, `TokenGuard`, `LoginHandler`, `src/WorkOrder/`, the other catalog classes, and in `WorkOrderCatalog` the `SELECT_FROM` / `ORDER_BY` constants and the `item()` mapping.
- Filters, field selection and pagination of the history.

## Job Story

When I open one work order,
I want to see all its fields and who moved it through which status and when,
so I can understand its state before acting on it, and MCP clients can later read the same data through the same query.

## Users And Permissions

- No valid token: the same 401 `UNAUTHENTICATED` as every protected endpoint (from `ProtectedEndpoint`).
- Any technician with a live token can read any work order (one role, no ownership filter). The handler reads only `id` from the body and does not use the acting user.

## Contract (load-bearing)

- **`POST api/get-work-order`**, body `{"id": <JSON integer >= 1>}`. Every other body key is ignored.
- **200** `{"work_order": <detail>}`. `<detail>` has exactly these keys in this order:
  - First, the 11 `get-work-orders` item keys (`id`, `created_at`, `status`, `priority`, `location`, `level1_typology`, `level2_typology`, `level3_typology`, `creator`, `assignee`, `description`), with identical shapes and rules: int ids; `{code, name}` from the lookup JOINs; `location` with `location_type`; L1/L2 derived through the L3 parents; `creator`/`assignee` as `{id, first_name, last_names}`; `assignee` `null` when unassigned; description verbatim; `created_at` as `YYYY-MM-DDTHH:MM:SSZ`, unconverted.
  - Then **`status_history`**: a list of entries, each with exactly the keys
  ```json
  {"changed_at":"2026-12-04T09:15:02Z","status":{"code":"ASSIGNED","name":"Asignado"},"user":{"id":1,"first_name":"Juan","last_names":"García Solo"}}
  ```
  - `changed_at`: the stored UTC `DATETIME`, converted and checked like `created_at` (space becomes `T`, `Z` appended, no time-zone conversion). Any other stored format is a `RuntimeException` (Router 500).
  - `status` `{code, name}` comes from a JOIN to `statuses`. `user` comes from an inner JOIN to `users` on `changed_by_user_id` (a NOT NULL FK).
  - **Order: oldest first, `ORDER BY h.changed_at ASC, h.id ASC`.** The id breaks same-second ties, and the order matches index `ix_work_order_status_history_order`. Only this work order's rows are included. A work order with no history rows (only possible with fixture data) gives `[]`.
  - For a given id, `<detail>` minus `status_history` is identical to that id's item in `workOrders()`.
- **Validation (422, standard convention)**: these `id` values get **HTTP 422**: missing, `null`, a string (`"1"`), a float (`1.0`, `1.5`, `1e3`), a bool, an array/object, `0` or a negative number. The body is exactly `{"error":{"code":"VALIDATION_ERROR","message":"Revisa los campos marcados.","fields":{"id":"Indica un parte de trabajo válido."}}}`. It is thrown **before** `Config::loadDefault()` or any connection.
  - Implemented as a plain `BodyField::positiveId($request->body, 'id', 'Indica un parte de trabajo válido.')` call, as in `get-level-2-typologies`. There is no `try`/`catch` and no status remap in the route.
  - Project rule (user decision 2026-12-04): 400 = unreadable request (Router `INVALID_JSON` only); 422 `VALIDATION_ERROR` = readable request with invalid data or a failed business rule.
- **Not found (404)**: a well-formed id with no row → 404 `WORK_ORDER_NOT_FOUND` `Parte de trabajo no encontrado.` (no `fields`). This includes ids above the `INT UNSIGNED` max, such as `4294967296` and `PHP_INT_MAX`. The code follows the example already in `tests/api/router_test.php:146`. It is distinct from the Router's `NOT_FOUND` (`Endpoint no encontrado.`), so clients can tell them apart.
- **Check order**: Router 405 / 404 / 400 `INVALID_JSON` → 401 → 422 `VALIDATION_ERROR` (id) → query → 404 or 200. A config or DB failure → Router 500 `INTERNAL_ERROR` with its one log line.
- **Never** in the response: `username`, `password_hash`, any token or token hash, or AI Prefill log data. Every response has the standard three headers, and non-ASCII characters are not escaped.

### Contract amendment: `status.is_closed` and `lifecycle` (feature `ui-edit-work-order`, 2026-12-09; recorded here 2026-12-12)

Additive, and it supersedes the `<detail>` shape above. Both are added by `App\WorkOrder\WorkOrderEditHints::forDetail()` in the route, not by `WorkOrderCatalog`, so the MCP `get_work_order` tool and the `update-work-order` response keep the shape above.

- The order's `status` is `{code, name, is_closed}` (`is_closed` a JSON boolean from `statuses.is_closed`, after `name`). The `status` of each `status_history` entry stays `{code, name}`.
- A final key **`lifecycle`**, after `status_history`: `null` when the order is closed, otherwise
  ```json
  {"statuses":[{"code":"ASSIGNED","name":"Asignado","assignee":"required"},{"code":"PENDING","name":"Pendiente","assignee":"forbidden"},{"code":"SOLVING","name":"En resolución","assignee":"required"},{"code":"CANCELLED","name":"Cancelado","assignee":"any"}],
   "implicit":{"assign":null,"unassign":"PENDING"}}
  ```
  (the example is an `ASSIGNED` order). `statuses` = the current status first, then every status the lifecycle allows from it, in `statuses.sort_order`; `name` from the `statuses` table; `assignee` is that status's assignee rule: `"required"` (ASSIGNED, SOLVING, SOLVED), `"forbidden"` (PENDING) or `"any"` (CANCELLED). `implicit.assign` / `implicit.unassign` = the status the server derives when an assignee is set / removed and no status is sent (`PENDING` → `ASSIGNED`, `ASSIGNED` → `PENDING`), otherwise `null`. Everything is computed by `WorkOrderLifecycle` (the only copy of the rules) and the `statuses` table.

Design and tests: `docs/specs/ui-edit-work-order.md` (D1, D2), `tests/api/work_order_edit_hints_test.php`.

## Acceptance Scenarios

### Scenario 1: full detail and history for created orders (feature verification)
Given a fresh schema seeded by `Seeder::run` (random per-run passwords) and a live token for user 1
When two orders are created through the real `create-work-order` route (one with assignee 2, one without) and `get-work-order` is called for each id
Then each call returns 200 `{"work_order": ...}` with the contract keys in order, the seed names from `docs/seed-data.md`, and `created_at` equal to the create response's. `status_history` has one entry: `changed_at` = `created_at`, status `ASSIGNED` / `PENDING`, `user` = user 1. The detail minus `status_history` equals the matching `workOrders()` item.

### Scenario 2: history order, ties and isolation
Given fixture orders 1 and 2 and history rows inserted directly (status ids resolved by `code`), where:
- `changed_at` values are out of id order,
- two rows of order 1 share one `changed_at`,
- the rows have different users and cover all five status codes,
- order 2 also has rows,

Then order 1's history is exactly its own rows, sorted by `changed_at` ASC then id ASC, with the right `{code, name}` and users, and no row of order 2. Reversing either sort key fails this test. An order with no history rows gives `"status_history":[]`.

### Scenario 3: UTC values are not converted
Given `created_at = '2026-03-29 02:30:00'` and history `changed_at` values `'2026-03-29 02:30:00'` and `'2026-12-31 23:59:59'`
When they are read with `date_default_timezone_set('Europe/Madrid')` (restored in `finally`) and a connect closure that runs `SET time_zone = '+01:00'`
Then they come back as `...T02:30:00Z` / `...T23:59:59Z`.

### Scenario 4: unknown id is 404
With a live token, these requests get the exact 404 body: ids `999`, `4294967296` and `PHP_INT_MAX` on a seeded DB with orders, and id `1` on an empty `work_orders` table. `workOrder()` returns `null` and nothing is logged.

### Scenario 5: malformed id is 422 VALIDATION_ERROR before any config or connection
- Fresh process, real inner handler (reached with `ReflectionProperty(ProtectedEndpoint::class, 'handler')`, as in `typology_catalog_test.php` Scenario 5). Every invalid value above gives an `ApiError` with status **422**, code `VALIDATION_ERROR`, message `Revisa los campos marcados.` and fields exactly `{"id":"Indica un parte de trabajo válido."}`. No config file, `App\Config`, `App\Db\Connection` or `App\Catalog\WorkOrderCatalog` gets loaded.
- Live with a valid token: the same table through the real routes gives status **422** with the exact body above (never 400). Nothing is logged and row counts are unchanged.
- Consistency (may be kept or simplified): `BodyField::positiveId` throws the same 422 when called directly, and `get-level-2-typologies` with `{"level1_typology_id":"1"}` and `create-work-order` with `{}` are also 422. This check only confirms that every endpoint uses the same status; it no longer guards an exception.

### Scenario 6: nothing secret leaks; other body keys ignored
Fixture users have random usernames (`zz_probe_<hex>`) and hashes of random passwords. They act as creator, assignee and history users, and each gets a token. Calling the class and the route (bodies `{"id":1}` and `{"id":1,"work_order_id":2,"username":"x","status":"SOLVED"}`) gives equal results. Raw bodies contain none of these: a username, a stored hash, `$2y$`, a raw token, a token hash, or a `"username"`/`"password_hash"`/`"token"`/`"token_hash"` key. Check with labeled `assert_true(!str_contains(...))`; never use `assert_same` on secrets.

### Scenario 7: tokens
Every token problem gets the identical 401: missing, empty, `Basic`, bare, 63-hex, uppercase, unknown or expired. This also holds when the body's `id` is invalid (401 comes before the 422 `VALIDATION_ERROR`). Nothing is logged.

### Scenario 8: registered, protected, lazy, read-only
Requiring `src/Api/routes.php` in a fresh process:
- The route keys are exactly, in this order: `login`, `get-location-types`, `get-locations`, `get-level-1-typologies`, `get-level-2-typologies`, `get-level-3-typologies`, `get-users`, `create-work-order`, `get-work-orders`, `get-work-order`.
- Every route except `login` is a `ProtectedEndpoint`.
- Nothing is loaded.

The `src/Catalog` scan in `location_catalog_test.php` passes unchanged. Calls leave every table's row count unchanged. The live row-count test's malformed-id call (`{"id":"1"}`) expects **422**.

### Scenario 9: over HTTP (`php -S -t public`)
After a real `login` (random per-run password):
- `get-work-order` returns 200 with the expected body (the raw body contains `"name":"Habitación"` unescaped).
- An unknown id returns 404.
- `{"id":"1"}` returns **422** `VALIDATION_ERROR` with `fields.id`.
- `[1]` returns **400** `INVALID_JSON`.
- No token returns 401.
- `GET` returns 405 with `Allow: POST`.

Every response has the standard headers. The schema is re-applied in `finally`.

## Repository Research

### Files Inspected

- `src/Catalog/WorkOrderCatalog.php` (`SELECT_FROM`, `ORDER_BY`, `item()`, `utcIso()`, `workOrder()`), `src/Api/routes.php` (current `get-work-order` route with the 400 remap at lines 85-103; `ApiError` is also used there for the 404), `src/Api/BodyField.php`, `src/Api/ApiError.php`, `src/Auth/ProtectedEndpoint.php`.
- `tests/api/work_order_detail_test.php`: the header comment (lines 13-14); Scenario 5 fresh-process (207-236) and convention (238-249); the Router errors test (269-278, `[1]` → 400 `INVALID_JSON`); Scenario 5 live (548-567); Scenario 8 live (652); Scenario 9 (656-704).
- `ARCHITECTURE.md`: API section, lines 120-134 ("Validation errors" with the exception sentence at 126, "Work order detail" at 134). Verification section, line 199.
- `CONSTRAINTS.md` (does not mention 400/422), `CONTEXT.md`, `docs/technical-discovery.md`, `docs/adr/*` (none mention a 400/422 for this route), `feature_list.json` entry, and `PROGRESS.md` sections at lines 422-436.

### Existing Patterns To Follow

- Catalog methods call `($this->connect)()` once per call, select explicit aliased columns, cast with `(int)`/`(string)` and keep no static state. Parameters are bound with `bindValue(1, $id, PDO::PARAM_INT)`, as in `TypologyCatalog`.
- Body ids are read with a plain `BodyField::positiveId` call before `Config::loadDefault()`, as in `get-level-2-typologies`.
- Test helpers come from `work_order_list_test.php`. When the live tests cannot run, the file prints one line: `SKIP tests/api/work_order_detail_test.php (live tests): <reason>`.

### Traps

- The `src/Catalog` scan forbids these words case-insensitively, comments included: `INSERT|UPDATE|DELETE|REPLACE|DROP|ALTER|TRUNCATE|CREATE` (whole words), `password`, `username`, `token`, `echo`, `print`, `exit`, `die`, and `\w.*`. The repair does not touch `src/Catalog/`.
- Seven test files pin the ten route keys. The repair leaves them unchanged.

## Technical Approach

1. **`WorkOrderCatalog::workOrder(int $id): ?array`**: already implemented, unchanged in the repair. It runs a prepared `SELECT_FROM . ' WHERE w.id = ?'` (returns `null` when there is no row), then the prepared `STATUS_HISTORY` query ordered `h.changed_at ASC, h.id ASC`, and returns `item($row) + ['status_history' => ...]`.
2. **Route** (repair target). It sits right after `get-work-orders`. `use App\Api\ApiError;` stays for the 404. The comment above the route says a malformed id is a 422 before config is loaded, and the repair removes every mention of a 400 exception:
   ```php
   'get-work-order' => ProtectedEndpoint::fromDefaultConfig(
       static function (Request $request): array {
           $id = BodyField::positiveId($request->body, 'id', 'Indica un parte de trabajo válido.');
           $workOrder = WorkOrderCatalog::fromConfig(Config::loadDefault())->workOrder($id);
           if ($workOrder === null) {
               throw new ApiError(404, 'WORK_ORDER_NOT_FOUND', 'Parte de trabajo no encontrado.');
           }
           return ['work_order' => $workOrder];
       }
   ),
   ```
3. **Tests** in `tests/api/work_order_detail_test.php`:
   - The header comment states the 422.
   - Scenario 5 fresh-process, live, Scenario 8 live and Scenario 9 expect 422 for a malformed id.
   - Rename the test titles that say "400" for a malformed id.
   - The `[1]` → 400 `INVALID_JSON` test stays as it is.

## Expected File Changes (repair round)

- `src/Api/routes.php`: modify. Remove the `try`/`catch` remap and the exception comments in `get-work-order`. Keep `use App\Api\ApiError;` (still used by the 404).
- `tests/api/work_order_detail_test.php`: modify. Malformed id → 422 in every test listed in Technical Approach 3; titles and header comment updated; `[1]` → 400 `INVALID_JSON` kept.
- `ARCHITECTURE.md`: modify (see below).
- `feature_list.json`: only the `api-get-work-order` entry (add the new evidence line and mark older 400 statements as superseded; the status is set by the workflow). `PROGRESS.md`: only this feature's section (add a repair note).
- Unchanged: `src/Catalog/`, `BodyField.php`, `ApiError.php`, `Router.php`, every other route and test file, `db/`, `CONSTRAINTS.md`.

## Visual Design Impact

- UI involved: no. The payload has what `DESIGN.md` screen 4 and the history dialog need. The UI may reverse the history for the "newest first" mobile cards. No new design artifact is required. `ui-work-order-detail` can now branch on the status (422 = validation, 400 = malformed request).

## Durable Documentation Impact

- `ARCHITECTURE.md`: update.
  - In the "Validation errors" bullet, replace the "One deliberate exception: `get-work-order` ... HTTP **400** ..." sentence with the general rule: **400 = the request cannot be read (Router `INVALID_JSON` only); 422 `VALIDATION_ERROR` = a readable request whose data fails validation or a business rule (user decision 2026-12-04). Later endpoints follow this rule.**
  - In the "Work order detail" bullet, say a malformed id → 422 `VALIDATION_ERROR` (same message and `fields`) via `BodyField::positiveId`, before config. Remove the per-user exception, `try`/rethrow and "clients tell it from `INVALID_JSON` by `error.code`" text. Order: Router 405/404/400, 401, 422, query (404 or 200).
  - In the Verification bullet for `work_order_detail_test.php`, say malformed ids are 422 (fresh process and live), and remove "`BodyField::positiveId` still 422" and "still 422" phrasing that implies an exception (or rephrase it as "same 422 as other endpoints").
- `CONSTRAINTS.md`: not needed. The rule is an API convention and is recorded in `ARCHITECTURE.md`; nothing in `CONSTRAINTS.md` mentions status codes.
- `AGENTS.md`, ADRs, `CONTEXT.md`, `docs/domain-model.md`, `docs/technical-discovery.md`: not needed (none of them mention the 400).

## Implementation Plan

1. Remove the remap in `src/Api/routes.php`.
2. Switch the 400 expectations to 422 in `work_order_detail_test.php`.
3. Run `php tests/run.php work_order_detail` and `php tests/run.php api`.
4. Run the negative check, then the gate, then the smoke on 8111.
5. Update `ARCHITECTURE.md`, the feature entry evidence and the `PROGRESS.md` repair note.

## Implementation Tasks

- [ ] Route: a plain `positiveId` call with no `try`/`catch`, and no comment mentioning a 400 exception.
- [ ] Tests: in the fresh-process, live, Scenario 8 live and Scenario 9 tests, a malformed id expects 422 with the exact body. Titles and header comment updated. The `[1]` → 400 `INVALID_JSON` test is kept. The 401-before-422 test (Scenario 7) still uses invalid bodies.
- [ ] `ARCHITECTURE.md` per Durable Documentation Impact.
- [ ] Evidence line and `PROGRESS.md` repair note. Mark older 400 statements as superseded without rewriting them.

## Verification Plan

- `./init.sh` (Git Bash) must report 0 syntax errors, 0 failures and `== Gate passed ==`, with no `SKIP` for `work_order_detail_test.php` (DB `hm_api_get_work_order`). It starts no long-running process.
- `php tests/run.php work_order_detail` and `php tests/run.php api`: 0 failures.
- Negative check (temporary and reverted; record sha256 before and after):
  - Put the `try`/`catch` 400 remap back in the route. Scenario 5 fresh-process, Scenario 5 live, Scenario 8 live and Scenario 9 must fail. Record the failing test names.
  - Optional: make `positiveId` accept `"1"` (`is_numeric`). Scenario 5 must fail.
- Manual smoke on **8111**, using only `hm_api_get_work_order` and no LLM calls:
  - Apply the schema with `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf hm_api_get_work_order < db/schema.sql`.
  - Write a scratch script in the session scratchpad that runs `Seeder::run()` with random in-memory passwords and starts `php -S 127.0.0.1:8111 -t public` through array-form `proc_open` (stopped in `finally`).
  - Expected results:
    - login 200;
    - create one order;
    - `get-work-order` 200;
    - `{"id":999}` 404 `WORK_ORDER_NOT_FOUND`;
    - `{"id":"1"}`, `{"id":0}`, `{}` 422 `VALIDATION_ERROR` with `fields.id`;
    - `[1]` 400 `INVALID_JSON`;
    - no token with a bad id 401;
    - GET 405 `Allow: POST`.
  - Print only statuses, codes, ids and key lists.
  - Afterwards, re-apply the schema and check that `tasklist /FI "IMAGENAME eq php.exe"` shows no stray server and port 8111 is free.
- Security: never print, log or commit secrets. Never read `config/config.php` directly (only through `App\Config` / `test_db_connect()`). Do not change the XAMPP or MariaDB services and do not touch any other database.
- Implementer: no commit or push.

## Evidence To Capture

- `./init.sh` summary lines, and the test counts for `work_order_detail` and `api`.
- The negative check: failing test names and the restored checksum.
- Smoke statuses and codes on 8111, `tasklist`, and confirmation that the DB is back at the baseline schema.
- A statement that no secret reached the output and that only `hm_api_get_work_order` was touched.
- All of this goes in one new `feature_list.json` evidence line plus a "Repair round (2026-12-04)" note in this feature's `PROGRESS.md` section.

## Validator Checklist

- [ ] The `get-work-order` route calls `BodyField::positiveId` directly, with no `try`/`catch`, no status remap and no exception comment. The 404 is unchanged.
- [ ] Every malformed id gets 422 `VALIDATION_ERROR` (exact message and `fields.id`) before config is loaded, both in a fresh process and live. 401 comes before 422. `[1]` still gets 400 `INVALID_JSON`.
- [ ] Detail, history order, 404 and leak behavior are unchanged (tests still pass). Ten route keys are still pinned. `src/Catalog/` is unchanged.
- [ ] `ARCHITECTURE.md` states the general 400/422 rule and no longer mentions a `get-work-order` exception. The detail and Verification bullets say 422.
- [ ] The negative check is recorded. The gate passes. The smoke ran on 8111 against `hm_api_get_work_order` only, with no LLM calls.
- [ ] Only this feature's `feature_list.json` entry and `PROGRESS.md` section changed. Older evidence was only marked as superseded. No secret appears anywhere. Nothing was committed or pushed by the implementer.

## Decisions

- **~~400 for a malformed `id`~~ (2026-12-04, superseded).** The earlier per-route 400 exception was **superseded by the user's decision of 2026-12-04**: 400 only for unreadable requests (`INVALID_JSON`), 422 `VALIDATION_ERROR` for readable requests with invalid data or failed business rules. `get-work-order` now follows the standard 422.

## Open Questions

- None.
