# Feature Implementation Spec: Update a work order enforcing lifecycle rules

## Source Feature

- `id`: api-update-work-order
- `area`: work-orders
- `depends_on`: api-get-work-order (accepted)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`
- Worktree: branch `feature/api-update-work-order` (base `poc-mvp`), database `hm_api_update_work_order` (exists), manual dev server port **8129**.

## Goal

Add the protected endpoint `POST api/update-work-order`. It changes the editable fields of one work order (location, L3 typology, priority, assignee) and its status (sent as a status code) following the guided lifecycle of `docs/domain-model.md` "States and Lifecycles" exactly as written there. It rejects closed orders, validates every id and code against the database, writes one status history entry per status change in the same transaction as the update, and answers with the updated work order in the `get-work-order` shape (`WorkOrderCatalog::workOrder()`).

## Non-Goals

- UI (`ui-edit-work-order`), LLM calls, AI Prefill, any MCP or read-tool change (ADR 0002: no write tool).
- Reopening closed orders (`docs/risks-and-open-questions.md` "Later / Not MVP").
- Editing `creator`, `created_at`, `description`, `id` (see Editable Fields).
- Schema, seed, config template, Router, `ProtectedEndpoint`, `BodyField`, `src/Catalog/*` changes (no catalog change is needed: `workOrder()` and `level3Typology()` already exist).
- Optimistic concurrency tokens / "stale edit" detection (PoC; the row lock only guarantees history integrity).

## Job Story

When I open a work order and change its assignee, location, typology, priority or status,
I want the API to apply only valid lifecycle moves and record each status change with me as the actor,
so the order stays consistent and its history stays auditable.

## Users And Permissions

- No valid token: the identical 401 `UNAUTHENTICATED` of `ProtectedEndpoint`.
- Any technician with a live token may update any work order (one role, no ownership rule; "all users can see and edit all work orders"). The acting user is only `Request::requireUser()`; body keys such as `user_id`, `changed_by_user_id`, `creator_user_id`, `created_at` are ignored.

## Editable Fields (doc check)

`docs/domain-model.md` does not list editable fields; `docs/risks-and-open-questions.md` (Implementation-Time Questions) states the same *initial stance*: everything except creator, created at and description. Neither doc says otherwise, so the stance stands and is now decided for this endpoint: **editable** = `location_id`, `level3_typology_id`, `priority` (code), `assignee_user_id`, `status` (code). **Not editable** = creator, `created_at`, `description`, `id`; those keys are ignored (existing convention for unknown keys), never an error. The open question in the risks doc should be marked resolved in `docs/risks-and-open-questions.md` by the implementer (Documentation Impact).

## Contract (load-bearing)

**Request** `POST api/update-work-order`, JSON object. PATCH semantics: an **absent** key leaves the field unchanged.

| key | required | rule |
| --- | --- | --- |
| `id` | yes | JSON integer >= 1 (`BodyField::positiveId`, message `Indica un parte de trabajo válido.`) |
| `location_id` | no | if present: JSON integer >= 1, must exist |
| `level3_typology_id` | no | if present: JSON integer >= 1, must exist |
| `assignee_user_id` | no | if present: `null` = unassign, else JSON integer >= 1 that is an existing user |
| `priority` | no | if present: a string equal to a `priorities.code` exactly (case-sensitive, no trimming); `null` is invalid (use absence) |
| `status` | no | if present: a string equal to a `statuses.code` exactly; `null` is invalid |

Presence is `array_key_exists`, so `assignee_user_id: null` (unassign) differs from an absent key. A body with only `id` (or only ignored keys) is a **valid no-op**: 200, no write, no history entry.

**Priority rule:** an explicit `priority` is stored as given (override). If `level3_typology_id` is present and **differs from the stored L3** and `priority` is absent, the priority becomes the new L3's default (domain rule "prefilled whenever the L3 is chosen or changed"; read from the database). Otherwise an absent `priority` keeps the stored one.

**Success** 200 `{"work_order": <detail>}` where `<detail>` is exactly what `get-work-order` returns for that id (`WorkOrderCatalog::workOrder($id)` called after the commit on the same connection; a `null` there is a `RuntimeException` → 500). Includes the new `status_history`. *Clarification 2026-12-12: since `ui-edit-work-order` (2026-12-09), `get-work-order` also returns `status.is_closed` and `lifecycle` (see the amendment in `docs/specs/api-get-work-order.md`); this response does not. It is the `WorkOrderCatalog::workOrder()` detail, i.e. the `get-work-order` contract without that amendment, as decided in `docs/specs/ui-edit-work-order.md` D1 (the hints are a UI concern added only by the two read routes; the UI uses only the `id` of this response and reloads the list).*

**Errors** (Spanish, UI-safe, only via `ApiError`):

- 400 `INVALID_JSON`: Router only.
- 422 `VALIDATION_ERROR` `Revisa los campos marcados.` with `fields` holding only failing keys, in two phases like `create-work-order`:
  1. *Shape* (before the handler connects; all failing keys together): `id` `Indica un parte de trabajo válido.`; `location_id` `Indica una localización válida.`; `level3_typology_id` `Indica una tipología 3 válida.`; `assignee_user_id` `Indica un técnico válido.`; `priority` (not a string) `Indica una prioridad válida.`; `status` (not a string) `Indica un estado válido.`.
  2. *Existence* (one connection, all failing keys together, nothing written): `location_id` `La localización indicada no existe.`; `level3_typology_id` `La tipología 3 indicada no existe.`; `assignee_user_id` `El técnico indicado no existe.`; `priority` unknown code `Indica una prioridad válida.`; `status` unknown code (`pending`, `PENDING `, `Pendiente`, `""`, `DONE`) `Indica un estado válido.`.
- 404 `WORK_ORDER_NOT_FOUND` `Parte de trabajo no encontrado.` (same as `get-work-order`): well-formed id with no row (incl. `PHP_INT_MAX`), found while holding the lock.
- **409 `WORK_ORDER_CLOSED`** `El parte de trabajo está cerrado y ya no se puede modificar.`: stored status has `statuses.is_closed = 1` (the only closed test; no status codes named for it). Applies to any request, including a no-op and a request that only changes priority.
- **409 `INVALID_STATUS_TRANSITION`**: the request is well formed and the references exist, but the lifecycle forbids it given the *stored* state. Messages (fixed, no Spanish status names so the source scan holds): `Ese cambio de estado no está permitido para este parte.` (transition not in the table), `El estado indicado requiere un técnico asignado.`, `El estado indicado no admite técnico asignado.`.
- **Why 409 and not 422.** The 400/422 rule makes 422 the answer for invalid request data. A lifecycle or closed-order rejection depends on the order's *current stored state* (same body would succeed on another order or after a refresh), which is a state conflict: 409 with its own codes lets the UI distinguish "fix your input" (`VALIDATION_ERROR`) from "this order moved on, reload" (`WORK_ORDER_CLOSED`, `INVALID_STATUS_TRANSITION`), branching on `error.code` per CONSTRAINTS. No `fields` on 409.
- Order: Router 405/404/400 → 401 → shape 422 → existence 422 → [lock] 404 → 409 closed → 409 lifecycle → write → 200. DB failure (incl. lock wait timeout) → Router 500, nothing persisted.

## Lifecycle Engine (pure, in `src/WorkOrder/`)

Inputs: current status code `C`, current assignee `A`, requested status `S` (or absent), assignee after the request `A'` (`A` if absent, given value otherwise).

1. Target `T`: if `S` present, `T = S`. Else implicit: `C = PENDING` and `A' != null` → `ASSIGNED` (assign); `C = ASSIGNED` and `A' == null` → `PENDING` (unassign); otherwise `T = C`.
2. Allowed moves (strictly the diagram and bullets, plus identity): `PENDING → ASSIGNED, CANCELLED`; `ASSIGNED → PENDING, SOLVING, CANCELLED`; `SOLVING → SOLVED, CANCELLED`; `T = C` always passes this step. Anything else (e.g. `PENDING → SOLVING`, `ASSIGNED → SOLVED`, `SOLVING → ASSIGNED/PENDING`) is `INVALID_STATUS_TRANSITION` (first message).
3. Assignee invariants of `T`, checked against `A'` even when `T = C`: `ASSIGNED`, `SOLVING`, `SOLVED` require `A' != null` (second message; this also rejects unassigning an `SOLVING` order, per Edge Cases); `PENDING` requires `A' == null` (third message; e.g. status `PENDING` while an assignee stays set). `CANCELLED` has no assignee rule.
4. A status change exists iff `T != C`. It writes exactly one history entry. `T = C` (including reassigning to another technician, or priority/location/typology edits) writes none: history records statuses only.

The engine knows codes `PENDING`, `ASSIGNED`, `SOLVING`, `SOLVED`, `CANCELLED` as PHP constants (transition rules live in PHP, CONSTRAINTS); ids are always resolved by code through the database with `===` on the returned `code`. The stored status code is obtained from the row's `status_id` via `SELECT id, code, is_closed FROM statuses WHERE id = ?`.

## Persistence And Concurrency

One transaction on one connection: `beginTransaction()`; `SELECT status_id, assignee_user_id, location_id, level3_typology_id, priority_id FROM work_orders WHERE id = ? FOR UPDATE` (the **row lock**: a second update of the same order blocks until the first commits, then reads the new status, so it validates its transition against the true current state and cannot insert a history row based on a stale status or interleave two entries); 404 (rollback) if no row; load the status row; closed / lifecycle checks (rollback + throw); if a status change or any editable value differs, one prepared `UPDATE work_orders SET status_id = ?, assignee_user_id = ?, location_id = ?, level3_typology_id = ?, priority_id = ? WHERE id = ?` (unchanged values rewritten; assignee `PDO::PARAM_NULL` when null); if `T != C`: `SELECT UTC_TIMESTAMP()` once, then `INSERT INTO work_order_status_history (work_order_id, status_id, changed_at, changed_by_user_id)` with `changed_by_user_id` = acting user; `commit()`. `catch (Throwable)`: `if ($pdo->inTransaction()) $pdo->rollBack();` rethrow (ApiError included). Reference-existence reads (catalogs, code lookups) happen before the transaction. No `CURRENT_TIMESTAMP`/`NOW()`. A lock wait timeout surfaces as the Router's 500 (accepted PoC; no retry).

## Acceptance Scenarios

Seed data as in `api-create-work-order` (locations 34 `214`, 61 `Piscina`; L3 1 default HIGH, L3 3 default LOW; users 1-4). Orders are created through the handler or fixtures.

1. **Assign** (`PENDING`, no assignee) with `{"id":N,"assignee_user_id":2}` → 200, status `ASSIGNED`, assignee 2, history has the creation entry plus one `ASSIGNED` entry with `user` = token user and a current UTC `changed_at`. Explicit `{"status":"ASSIGNED","assignee_user_id":2}` gives the same.
2. **Unassign** (`ASSIGNED`) with `{"assignee_user_id":null}` → `PENDING`, assignee `null`, one new `PENDING` entry. `{"status":"PENDING"}` alone (assignee still set) → 409 `INVALID_STATUS_TRANSITION` (third message).
3. **En resolución requires assignee**: `PENDING` + `{"status":"SOLVING"}` → 409 (transition); `ASSIGNED` + `{"status":"SOLVING"}` → 200 `SOLVING`; `SOLVING` + `{"assignee_user_id":null}` → 409 (second message), nothing changed.
4. **Resuelto only from En resolución**: `ASSIGNED` + `SOLVED` → 409; `PENDING` + `SOLVED` → 409; `SOLVING` + `SOLVED` → 200 `SOLVED` (closed).
5. **Cancelado from any open status**: from `PENDING`, `ASSIGNED`, `SOLVING` → 200 `CANCELLED` with one entry each (assignee may stay or be cleared).
6. **Closed orders rejected**: `SOLVED` and `CANCELLED` orders with any body (status change, priority only, reassign, no-op) → 409 `WORK_ORDER_CLOSED`; no row or history change.
7. **Non-status edits**: changing `location_id` / `priority` / reassigning `ASSIGNED` order 2 → 3 → 200, fields changed, **no** history entry. Changing L3 without `priority` → priority = new L3's default (also after a fixture default change); with `priority` → the given one; same L3 without `priority` → priority unchanged.
8. **Validation, nothing written**: shape table (`id` missing/`"1"`/`0`/`1.0`, ids `"34"`/`34.0`/`0`/`true`/`[]`, `priority` `1`/`null`, `status` `1`/`null`) → 422 with exactly the failing keys and a connect counter of 0; unknown location/L3/assignee 999, priority `low`/`LOW `/`URGENT`, status `solving`/`SOLVING `/`Resuelto`/`""` → 422 existence, alone and combined; row and history counts unchanged. Unknown order id (and `PHP_INT_MAX`) → 404. A bad reference on an unknown order id is 422 (existence precedes 404).
9. **Ignored keys**: `creator_user_id`, `created_at`, `description`, `id`-like extras, `status_id`, `priority_id`, `changed_by_user_id` have no effect; `description`/creator/`created_at` stay byte-identical.
10. **No-op**: body `{"id":N}` on an open order → 200, same detail, no history row.
11. **Response shape**: success equals `WorkOrderCatalog::workOrder(N)` read independently (`assert_same` on the decoded arrays).
12. **Atomic**: force the history insert to fail (test-local `PDO` subclass whose `prepare()` throws for SQL containing `work_order_status_history`, or similar) on a status change → exception propagates, the order row is unchanged, history unchanged, PDO not in a transaction.
13. **Row lock**: connection A runs `BEGIN; SELECT ... FROM work_orders WHERE id = N FOR UPDATE`; the handler on connection B (session `innodb_lock_wait_timeout = 1` set in B's `connect` closure) must fail with a lock-wait error (PDOException) instead of completing; after A rolls back, the same call succeeds. Plus a sequential replay: the same assign request twice yields exactly one `ASSIGNED` entry (second sees the new state: `T = C`, no entry) and `ASSIGNED` + `ASSIGNED`-again by another user adds none.
14. **Route**: `update-work-order` registered, wrapped in `ProtectedEndpoint::fromDefaultConfig`, lazy (fresh process: no config, `App\Config`, `App\Db\Connection`, `App\Auth\TokenGuard`, `App\WorkOrder\UpdateWorkOrderHandler` loaded on require). No token/malformed/expired → identical 401, nothing written. GET 405 `Allow: POST`; `[1]` 400; near-misses `update-work-orders` / `update-workorder` 404.
15. **HTTP** (`php -S -t public`, real `login` with random per-run password): create an order, assign (200), start (200), solve (200, history of 4 entries ordered), then update again → 409 `WORK_ORDER_CLOSED`; invalid status 422; unknown order 404; no token 401. Schema re-applied in `finally`.

## Repository Research

### Files Inspected

- `AGENTS.md`, `CONSTRAINTS.md`, `ARCHITECTURE.md` (API, Database, Create work order, Work order detail), `PROGRESS.md`, `feature_list.json` (entry and `ui-edit-work-order` dependent), `docs/domain-model.md` (States and Lifecycles, Edge Cases), `docs/risks-and-open-questions.md` (editable fields, reopening not MVP, all users edit all orders), `docs/specs/api-create-work-order.md`, `docs/specs/api-get-work-order.md`, `.agents/skills/feature-spec/{SKILL.md,references/spec-template.md}`.
- `src/WorkOrder/CreateWorkOrderHandler.php` (pattern: `Closure(): PDO`, `fromConfig`, shape-then-existence phases, `lookupByCode` with PHP `===`, UTC read in the transaction, rollback in `catch`), `src/Api/routes.php`, `src/Api/BodyField.php`, `src/Db/Connection.php` (exceptions on, no emulate setting), `src/Catalog/WorkOrderCatalog.php` (`workOrder()`), `db/schema.sql` (`work_orders`, `work_order_status_history`, no `updated_at` column), existing tests `tests/api/{create_work_order,work_order_detail}_test.php` (helpers to reuse).
- Not inspected: `src/Catalog/{Location,Typology,User}Catalog.php` bodies (reused unchanged as in the create handler).

### Existing Patterns To Follow

- Handler class per `CreateWorkOrderHandler`; route closure loads `Config::loadDefault()` lazily; errors only via `ApiError`; no I/O or logging in handlers.
- Existence checks: `LocationCatalog::locations()`, `TypologyCatalog::level3Typology()`, `UserCatalog::assignableUsers()` on one shared connection; status/priority via `SELECT id, code, name FROM <lookup> WHERE code = ?` plus PHP `===` (case-insensitive, PAD SPACE collation trap).

### Current Gaps

- No update path, no row-lock usage anywhere yet, no conflict (409) error in the API so far.
- Non-strict `sql_mode` and PHP 8.2 `strict_types`: bind ints with `PDO::PARAM_INT`.

## Technical Approach

1. `src/WorkOrder/UpdateWorkOrderHandler.php` (`final class App\WorkOrder\UpdateWorkOrderHandler`, same shape as the create handler): phase 1 shape (reuse `BodyField::positiveId` per id, collecting `fields`; `array_key_exists` for presence), phase 2 existence on one connection (catalogs and code lookups for present keys only), then the transaction in "Persistence And Concurrency", then `WorkOrderCatalog` (`new WorkOrderCatalog($shared)`) for the response.
2. Keep the lifecycle rules in a small pure class `src/WorkOrder/WorkOrderLifecycle.php` (constants and `static function resolve(string $current, ?int $currentAssignee..., ...)` returning the target code or throwing `ApiError` 409) so they are unit-testable without a database. No SQL, no I/O there.
3. Route after `create-work-order`, same style: `'update-work-order' => ProtectedEndpoint::fromDefaultConfig(static fn (Request $request): array => UpdateWorkOrderHandler::fromConfig(Config::loadDefault())($request))`, with a comment naming this spec.
4. Constraints respected: writes only in `src/WorkOrder/`; one transaction for the update and its history entry; UTC from one `SELECT UTC_TIMESTAMP()`; ids by code via DB; no hard-coded ids; no Spanish names compared; no change under `src/Catalog/`, `src/Tools/`, `src/Mcp/`, `mcp/`.

## Expected File Changes

- `src/WorkOrder/UpdateWorkOrderHandler.php`: create.
- `src/WorkOrder/WorkOrderLifecycle.php`: create (pure rules).
- `src/Api/routes.php`: modify; register `update-work-order`.
- `tests/api/update_work_order_test.php`: create (scenarios 1-15; lifecycle table test connection-free).
- Existing tests that pin the full route-key list (`tests/api/{router,login,location_catalog,typology_catalog,user_catalog,create_work_order,work_order_detail,work_order_list,work_order_summary,work_order_inference}_test.php`, `tests/ui/dashboard_test.php` if it pins keys): modify only the key literals / `protected` maps / counts (find with `grep -n "get-work-orders-summary" tests`). Do not touch `config/config.php`.
- `ARCHITECTURE.md`, `CONSTRAINTS.md`, `docs/risks-and-open-questions.md`: modify (below). `feature_list.json`: only this entry. `PROGRESS.md`: append only this feature's section.

## Visual Design Impact

- UI involved: no. Design source: not applicable. New design artifact required: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Layout: `WorkOrder/` also lists `UpdateWorkOrderHandler`, `WorkOrderLifecycle`. API: an "Update work order" bullet with the contract (PATCH semantics, editable set, priority rule, 409 codes and why, check order, lock, history rule). Database "Lifecycle rules are not in SQL": point to `WorkOrderLifecycle`.
- `CONSTRAINTS.md`: update with one rule: updates of a work order **MUST** lock its row (`SELECT ... FOR UPDATE`) inside the transaction before reading the current status, and write the status history entry (acting user, UTC) in that same transaction; lifecycle/closed rejections are 409 `INVALID_STATUS_TRANSITION` / `WORK_ORDER_CLOSED`, request-data errors stay 422. Reason: no lost or stale-state history entries.
- `AGENTS.md`: not needed.
- `docs/risks-and-open-questions.md`: update; move "Editable fields" to Resolved with the decided set. `docs/domain-model.md`: not needed (only if the user answers the open question below with a back-move, then add it to the diagram).

## Implementation Plan

1. Write `WorkOrderLifecycle` with its connection-free table test.
2. Write the handler and route; update the pinned route lists; `php tests/run.php api`.
3. Live tests (scenarios 1-13), HTTP test (15), gate, negative checks, 8129 smoke; docs, `feature_list.json`, `PROGRESS.md`.

## Implementation Tasks

- [ ] `WorkOrderLifecycle::resolve()` per Lifecycle Engine, plus exhaustive table test (all 5x5 status pairs x assignee present/absent, with and without `S`).
- [ ] `UpdateWorkOrderHandler` per Technical Approach and Persistence; route registered.
- [ ] Shape table with counting `connect` (0 calls); existence table; 404; 409s; no-op; ignored keys; response equals `workOrder()`.
- [ ] Atomicity test (scenario 12) and lock test (scenario 13, including a bounded `innodb_lock_wait_timeout`); never leave a transaction open on connection A (use `finally`).
- [ ] Source scan of `src/WorkOrder/`: contains `FOR UPDATE`, `UTC_TIMESTAMP()`, `WHERE code = ?` lookups; no `Pendiente|Asignado|En resolución|Resuelto|Cancelado|Baja|Media|Alta`, `echo`, `error_log`, `header(`, `exit`, `CURRENT_TIMESTAMP`, `NOW()`, `SELECT *`.
- [ ] HTTP test (scenario 15), random passwords, last test leaves baseline schema; never read `seed.technician_passwords`.
- [ ] Docs, `feature_list.json` evidence, `PROGRESS.md` section.

## Verification Plan

- `./init.sh` (Git Bash): 0 failures, `== Gate passed ==`, no `SKIP` for the new test (DB `hm_api_update_work_order`). Starts no long-running process.
- `php tests/run.php update_work_order`, `php tests/run.php api`: 0 failures.
- Negative checks (temporary, reverted, record failing tests): (a) route unwrapped; (b) acting user from body; (c) drop `FOR UPDATE` → lock test; (d) history written outside the transaction / commit before it → atomic test; (e) closed check removed; (f) allow `PENDING → SOLVING` or skip the assignee invariant; (g) always write a history row even when `T = C`; (h) case-insensitive status code match → `solving` test; (i) priority not reset on L3 change.
- Manual smoke on **8129**, only `hm_api_update_work_order`: apply the schema with `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf hm_api_update_work_order < db/schema.sql`; seed from a scratch script using `App\Db\Seeder::run()` with random in-memory passwords (never `php db/seed.php` with the real config); start `php -S 127.0.0.1:8129 -t public` by array-form `proc_open`, stop in `finally`. Check login 200; create, assign, start, solve (200s), update on the closed order 409 `WORK_ORDER_CLOSED`, `PENDING` + `SOLVING` 409, unknown status 422, unknown id 404, no token 401, GET 405. Verify rows with the mysql client (status code, assignee, history count and order). Print statuses/codes/counts only, never tokens or passwords. Re-apply the schema afterwards; check `tasklist /FI "IMAGENAME eq php.exe"` and port 8129 free.
- Never print `config/config.php` or read it with `cat`/`grep`/`head`/`tail`.
- No E2E harness beyond the `php -S` HTTP test; scenario 15 is the API-flow coverage.

## Evidence To Capture

- `./init.sh` summary, per-filter counts, each negative check with failing test names, smoke statuses and mysql output, `tasklist`, DB left at baseline, statement that only `hm_api_update_work_order` was touched and no secrets were read.

## Validator Checklist

- [ ] `update-work-order` registered behind `ProtectedEndpoint::fromDefaultConfig`; lazy loading holds; route-key pins updated.
- [ ] Writes only in `src/WorkOrder/`; no change in `src/Catalog/`, `src/Tools/`, `src/Mcp/`, `mcp/`; no MCP write tool.
- [ ] Lifecycle exactly as `docs/domain-model.md` (assign, unassign, SOLVING needs assignee, SOLVED only from SOLVING, CANCELLED from any open, closed rejected); 409 codes and 422 shapes as specified.
- [ ] Every id and code validated against the database with exact PHP code comparison; acting user only from the token; creator/`created_at`/`description` untouched.
- [ ] Row lock before reading status; status change + history (acting user, UTC) in one transaction; rollback proven; history written iff status changed.
- [ ] Response equals `get-work-order` for the id.
- [ ] No UI, no LLM calls; tests use random passwords and leave the baseline schema; no secrets in files, output or diff.
- [ ] `ARCHITECTURE.md`, `CONSTRAINTS.md`, risks doc updated; only this `feature_list.json` entry changed; `PROGRESS.md` only appended; nothing committed or pushed.

## Open Questions

- **Back-move from En resolución.** The diagram has no arrow back from En resolución, but Edge Cases says "move the order back to a valid status, or cancel it". This spec follows the diagram strictly: `SOLVING` can only go to `SOLVED` or `CANCELLED`, so a technician who started by mistake can only cancel. If the user wants `SOLVING → ASSIGNED` allowed, it is one extra entry in the transition table (and a diagram line in `docs/domain-model.md`).
- Direct `PENDING → SOLVING` with an assignee set in the same request is rejected (the diagram goes through Asignado); two calls are needed.
