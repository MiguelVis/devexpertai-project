# Feature Implementation Spec: Create a validated work order with initial status history

## Source Feature

- `id`: api-create-work-order
- `area`: work-orders
- `depends_on`: api-location-catalog, api-typology-catalog, api-get-users (all `accepted`)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`
- Worktree: branch `feature/api-create-work-order` (base `poc-mvp` @ d60f401), database `hm_api_create_work_order` (exists; `config/config.php` `db.name` already names it), manual dev server port **8109**.

## Goal

Add the first write endpoint, `POST api/create-work-order`, registered in `src/Api/routes.php` and wrapped in `App\Auth\ProtectedEndpoint`. It saves one work order and its first status history entry in a single transaction. The creator is always the token's technician (`Request::requireUser()`). Location, L3 typology and assignee ids are validated against the database through the shared read-only classes in `src/Catalog/`. Status and priority are stored as integer FKs resolved from their `code` via the database, never hard-coded ids: status `ASSIGNED` with an assignee, else `PENDING`; priority = the given code (`LOW`/`MEDIUM`/`HIGH`) or the L3 default when omitted; unknown codes are rejected.

## Non-Goals

- Editing, status transitions, unassigning, cancelling (`api-update-work-order`), reading work orders (`api-get-work-orders`, `api-get-work-order`), the summary, the UI.
- Any create/modify/delete read tool or MCP change (ADR 0002: tools stay read-only). No service account.
- Checking `level1_typology_id` / `level2_typology_id` consistency: the order stores only the L3 (L1/L2 are derived). Those body keys are ignored.
- Schema, seed, config template, Router, `ProtectedEndpoint`, `TokenGuard`, `LoginHandler` changes. No new error codes beyond `VALIDATION_ERROR`.
- New by-id methods on `LocationCatalog` or `UserCatalog` (see Technical Approach; `UserCatalog`'s accepted Scenario 5 pins exactly one query).

## Job Story

When I have reviewed a work order form (manual or AI-prefilled),
I want to save it with a real location, L3 typology, priority and optional assignee,
so it is recorded with me as creator, the right initial status and an auditable history.

## Users And Permissions

- No valid token: the identical 401 `UNAUTHENTICATED` of `ProtectedEndpoint`.
- Any technician with a live token may create (one role). Creator = `requireUser()->id`, always. Body keys `creator_user_id`, `creator`, `user_id`, `status`, `status_id`, `priority_id`, `created_at`, `id` are **ignored** (existing convention: unknown keys are ignored), never used. Self-assignment is allowed; any existing user is assignable.

## Contract (load-bearing)

**Request** `POST api/create-work-order`, JSON object:

| key | required | rule |
| --- | --- | --- |
| `location_id` | yes | JSON integer >= 1 (same rule as `BodyField::positiveId`), must exist |
| `level3_typology_id` | yes | JSON integer >= 1, must exist |
| `assignee_user_id` | no | absent or `null` = unassigned; else JSON integer >= 1, must exist |
| `priority` | no | absent or `null` = L3 default; else a string that equals a `priorities.code` **exactly** (case-sensitive, no trimming) |
| `description` | yes | string, not empty after `trim`, at most 65535 bytes (`strlen`); stored **verbatim** (not trimmed) |

**Success** 200 (the Router has no 201):
`{"work_order":{"id":1,"created_at":"2026-12-03T10:15:00Z","status":{"code":"ASSIGNED","name":"Asignado"},"priority":{"code":"HIGH","name":"Alta"}}}`
Exactly these keys; `id` int; `created_at` UTC `YYYY-MM-DDTHH:MM:SSZ`; status/priority `code` and `name` read from the lookup rows.

**Errors** (422 `VALIDATION_ERROR`, `Revisa los campos marcados.`, `fields` holding only failing keys), in two phases:

1. *Shape* (before the handler connects; all failing keys reported together):
   - `location_id`: `Indica una localización válida.`
   - `level3_typology_id`: `Indica una tipología 3 válida.`
   - `assignee_user_id`: `Indica un técnico válido.`
   - `priority` (non-string, e.g. `1`, `true`, `[]`): `Indica una prioridad válida.`
   - `description` (missing, non-string, blank): `La descripción es obligatoria.`; over 65535 bytes: `La descripción es demasiado larga.`
2. *Existence* (only when shape passes; all failing keys together; nothing written):
   - unknown location: `La localización indicada no existe.`
   - unknown L3: `La tipología 3 indicada no existe.`
   - unknown assignee: `El técnico indicado no existe.`
   - unknown priority code (`low`, `Low`, `LOW `, ` LOW`, `""`, `URGENT`, `Alta`): `Indica una prioridad válida.`

Order: Router 405/404/400 → 401 → shape 422 → existence 422 → write → 200. A DB failure (including a failed insert after rollback) is the Router's 500 `INTERNAL_ERROR` with its single log line; nothing persisted.

**Persistence**: one `work_orders` row (`creator_user_id` = token user, `assignee_user_id` or NULL, `status_id`, `location_id`, `level3_typology_id`, `priority_id`, `description`, `created_at`) and one `work_order_status_history` row (`work_order_id`, same `status_id`, `changed_by_user_id` = creator, `changed_at` = the same value as `created_at`). Both timestamps are **UTC**: read `SELECT UTC_TIMESTAMP()` once inside the transaction and bind it to both inserts (do not rely on the `CURRENT_TIMESTAMP` default, which is session-local time; mirrors the `auth_tokens` UTC rule).

## Acceptance Scenarios

Seed data used below (`db/seed.sql`): location 34 = `214`, 61 = `Piscina`; L3 1 `AC no enfría` (default HIGH, under L2 1), L3 3 `Grifo gotea` (default LOW), L3 15 `Vaciado` (LOW); users 1-4.

### Scenario 1: with assignee → ASSIGNED, one history entry
Given a seeded DB and a live token for user 1
When `{"location_id":34,"level3_typology_id":1,"assignee_user_id":1,"description":"El aire de la 214 no enfría"}` is posted
Then 200 with `status {ASSIGNED, Asignado}`, `priority {HIGH, Alta}`; the DB row has creator 1, assignee 1, status_id = id of `ASSIGNED`, priority_id = id of `HIGH`; exactly one history row with that status, changed_by 1 and `changed_at = created_at`; `created_at` within 60 s of `UTC_TIMESTAMP()` and equal to the response value.

### Scenario 2: without assignee → PENDING
Given the same, body without `assignee_user_id` (and again with `"assignee_user_id":null`)
Then 200 `status {PENDING, Pendiente}`, `assignee_user_id` NULL, one history row with `PENDING`.

### Scenario 3: priority default vs provided
- Omitted or `null` priority with L3 3 → `LOW`; with L3 1 → `HIGH`.
- `"priority":"LOW"` with L3 1 → stored and returned `LOW` (override kept); `"MEDIUM"` with L3 3 → `MEDIUM`.
- After a fixture `UPDATE level3_typologies SET default_priority_id = <id of MEDIUM> WHERE id = 3` (test DB only), omitted priority → `MEDIUM` (default comes from the DB, not PHP).

### Scenario 4: unknown ids and codes rejected, nothing written
Given unknown `location_id` (999), `level3_typology_id` (999), `assignee_user_id` (999), and each bad priority code listed in the contract, alone and combined
Then 422 with exactly the failing keys and messages; `work_orders` and `work_order_status_history` counts unchanged.

### Scenario 5: shape errors before any handler connection
Given the handler built with a `connect` closure that counts calls (or throws)
When the body has malformed values (missing, `null` for required ids, `"34"`, `34.0`, `0`, `-1`, `true`, `[]`; blank/whitespace/non-string description; 65536-byte description; non-string priority)
Then 422 with all failing keys and the connect counter is 0. A 65535-byte description is accepted and stored with length 65535.

### Scenario 6: creator only from the token; status/priority not settable
Given a token for user 2 and a body adding `"creator_user_id":1,"user_id":3,"status":"SOLVED","status_id":4,"priority_id":1,"created_at":"2000-01-01 00:00:00","id":999`
Then the row has creator 2, status by the assignee rule, priority by the `priority`/default rule, `created_at` near now, an auto id; the history row has changed_by 2.

### Scenario 7: atomic insert
Given a write that fails after the `work_orders` insert (history insert forced to fail)
Then the exception propagates (Router 500 with one log line and no detail), `work_orders` and history counts are unchanged, and the PDO is not left in a transaction.

### Scenario 8: route registered, protected, lazy
Requiring `src/Api/routes.php` in a fresh process: keys are exactly `login, get-location-types, get-locations, get-level-1-typologies, get-level-2-typologies, get-level-3-typologies, get-users, create-work-order`; all but `login` are `ProtectedEndpoint`; no config file, `App\Config`, `App\Db\Connection`, `App\Auth\TokenGuard` or `App\WorkOrder\CreateWorkOrderHandler` loaded. Missing/malformed/unknown/expired tokens → identical 401, nothing written.

### Scenario 9: over HTTP (`php -S -t public`)
Seeded DB, real `login` with a random per-run password: create with assignee 200 (`ASSIGNED`), without 200 (`PENDING`), unknown location 422, no token 401, GET 405 `Allow: POST`; standard headers; non-ASCII description (`Grifo de la piscina, señal rota`) stored byte-identical. Schema re-applied in `finally`.

## Repository Research

### Files Inspected

- `AGENTS.md`, `CONSTRAINTS.md`, `ARCHITECTURE.md`, `CONTEXT.md`, `PROGRESS.md`, `feature_list.json`, `docs/domain-model.md` (creation rule, history), `docs/technical-discovery.md`, `docs/adr/0002-*.md` (read-only tools, change table row for this feature), `DESIGN.md` (form 5b: status set on save).
- `db/schema.sql` (`work_orders`, `work_order_status_history`, `statuses`/`priorities` with `utf8mb4_unicode_ci` codes, `created_at DEFAULT CURRENT_TIMESTAMP`), `db/seed.sql` (L3 defaults, locations, users).
- `src/Catalog/{Location,Typology,User}Catalog.php` (`Closure(): PDO` constructor, `fromConfig`), `src/Api/{routes,Request,BodyField,ApiError}.php`, `src/Auth/{ProtectedEndpoint,AuthenticatedUser,LoginHandler}.php`, `src/Db/Connection.php`.
- `tests/api/user_catalog_test.php` (helpers `$realRouter`, `$call`, `$runPhp`, `$freshSeeded`, `$insertToken`, `$rowCounts`; Scenario 5 pins one query in `UserCatalog`), `tests/api/location_catalog_test.php:139-170` (`src/Catalog` scan), `tests/api/typology_catalog_test.php:340-350` (TypologyCatalog literal scan), `tests/api/login_test.php:204`, `tests/api/router_test.php:194-196`, `tests/lib/{db,dev_server,assert}.php`.

### Existing Patterns To Follow

- Handler class with `Closure(): PDO $connect`, `fromConfig(array $config)`, `__invoke(Request): array`, validation before connecting (`LoginHandler`).
- Route closures load `Config::loadDefault()` lazily; ids are `(int)` cast; errors only via `ApiError`.
- Live tests guarded by `test_db_skip_reason()` with one `SKIP ... (live tests)` line; seed with `Seeder::run` and random passwords; tokens via `Token::hash()` + `UTC_TIMESTAMP()`.

### Current Gaps

- No by-id lookup for L3 typologies. No status/priority code lookup anywhere. No write path for work orders.
- **Collation trap:** `statuses.code` / `priorities.code` are `utf8mb4_unicode_ci` (case-insensitive, PAD SPACE), so `WHERE code = 'low '` matches `LOW`. The exact match must be confirmed in PHP (`$row['code'] === $input`).
- **Non-strict `sql_mode`:** an over-long `description` would be silently truncated; hence the 65535-byte check.
- The `src/Catalog` scan forbids the words `password`, `username`, `token` and any write keyword anywhere in those files.

## Technical Approach

1. **`TypologyCatalog::level3Typology(int $id): ?array`** (only catalog addition, read-only): prepared `SELECT t.id, t.name, t.level2_typology_id, l2.level1_typology_id, p.code AS default_priority_code, p.name AS default_priority_name FROM level3_typologies t JOIN level2_typologies l2 ON l2.id = t.level2_typology_id JOIN priorities p ON p.id = t.default_priority_id WHERE t.id = ?` → `{id, name, level2_typology_id, level1_typology_id, default_priority:{code,name}}` or `null`. No priority literals (Scenario 8 scan of `typology_catalog_test.php`). Reusable later by `api-work-order-inference` / `api-get-work-order`.
2. **Location and assignee existence** reuse the existing methods unchanged: `LocationCatalog::locations()` and `UserCatalog::assignableUsers()`, matched by `id ===` in PHP (67 and 4 rows; one query per concept stays true).
3. **`src/WorkOrder/CreateWorkOrderHandler.php`** (`final class App\WorkOrder\CreateWorkOrderHandler`), writes live here, never under `src/Catalog/`, `src/Tools/`, `src/Mcp/`:
   - `$creator = $request->requireUser()` first; then shape validation collecting all fields (reuse `BodyField::positiveId` per id field by catching its `ApiError` and merging `fields`, so the integer rule has one definition; replace its message with this endpoint's).
   - `$pdo = ($this->connect)()` once; build `new LocationCatalog(static fn (): PDO => $pdo)`, same for typology and user catalogs, so every read and write uses one connection.
   - Existence validation (collect all). Priority: effective code = given ?? L3 `default_priority.code`; resolve with private `SELECT id, code, name FROM priorities WHERE code = ?` + PHP `===` on `code` (no row or mismatch → 422 `priority` for a given code; → `RuntimeException` for a default). Status code is the PHP constant `ASSIGNED` or `PENDING`, resolved the same way from `statuses` (missing → `RuntimeException`, 500).
   - `beginTransaction()`; `$now = SELECT UTC_TIMESTAMP()`; prepared `INSERT INTO work_orders (created_at, creator_user_id, assignee_user_id, status_id, location_id, level3_typology_id, priority_id, description) VALUES (...)` (assignee bound `PDO::PARAM_NULL` when null); `lastInsertId()`; prepared `INSERT INTO work_order_status_history (work_order_id, status_id, changed_at, changed_by_user_id) VALUES (...)`; `commit()`. `catch (Throwable)`: `if ($pdo->inTransaction()) $pdo->rollBack();` rethrow.
   - Return the contract body. No I/O, no logging, no static state. Never compare or store Spanish names.
4. **Route** after `get-users`: `'create-work-order' => ProtectedEndpoint::fromDefaultConfig(static fn (Request $request): array => CreateWorkOrderHandler::fromConfig(Config::loadDefault())($request))`, with a comment line in the existing style.

## Expected File Changes

- `src/WorkOrder/CreateWorkOrderHandler.php`: create.
- `src/Catalog/TypologyCatalog.php`: modify; add `level3Typology(int)` only.
- `src/Api/routes.php`: modify; register `create-work-order`, update the header comment if needed.
- `tests/api/create_work_order_test.php`: create.
- `tests/api/typology_catalog_test.php`: modify; add tests for `level3Typology` (seeded hit with L1/L2 ids and default, unknown → null, lazy connect) and the route-key pin.
- `tests/api/router_test.php`, `tests/api/login_test.php`, `tests/api/location_catalog_test.php`, `tests/api/user_catalog_test.php`: modify only route-key literals / `protected` maps and "seven" → "eight" in names.
- `ARCHITECTURE.md`, `CONSTRAINTS.md`: modify (below). `feature_list.json`: only this entry. `PROGRESS.md`: append only this feature's section.

## Visual Design Impact

- UI involved: no. Design source: not applicable. New design artifact required: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Layout: `WorkOrder/` (work-order writes; `CreateWorkOrderHandler`), `TypologyCatalog` gains "L3 by id". API: a "Create work order" bullet with the contract, two-phase 422, UTC timestamps, transaction. Verification: a bullet for `create_work_order_test.php`.
- `CONSTRAINTS.md`: update with one new rule: work-order writes live only in `src/WorkOrder/`; a work order and each status history entry it implies are written in one transaction; `work_orders.created_at` and `work_order_status_history.changed_at` are written in UTC from one `UTC_TIMESTAMP()` read; status/priority codes are resolved via DB and compared exactly in PHP (the `code` collation is case-insensitive). Reason: auditable history, no DST/time-zone drift, no look-alike codes.
- `AGENTS.md`: not needed (workflow unchanged).
- `docs/technical-discovery.md`, `docs/domain-model.md`, `CONTEXT.md`, ADRs: not needed (creation rule and read-only tools already documented).

## Implementation Plan

1. Add `level3Typology`, the handler and the route; update the pinned route keys; run `php tests/run.php api`.
2. Write `tests/api/create_work_order_test.php` (connection-free first, then live, then HTTP).
3. Run the gate, negative checks and the 8109 smoke; update docs, the feature entry and `PROGRESS.md`.

## Implementation Tasks

- [ ] `TypologyCatalog::level3Typology` per Technical Approach 1, plus its tests.
- [ ] `CreateWorkOrderHandler` per Technical Approach 3; route per 4.
- [ ] Connection-free tests: Scenario 8 (fresh process); Scenario 5 shape table with a counting connect; 401 table; GET 405, `[1]` 400, near-miss `create-work-orders` / `create-workorder` 404; source scan of `src/WorkOrder/` (contains the two `... WHERE code = ?` lookups, no `Pendiente|Asignado|En resolución|Resuelto|Cancelado|Baja|Media|Alta`, no `echo`/`error_log`/`header(`/`exit`, no `CURRENT_TIMESTAMP`/`NOW()`); the existing `src/Catalog` scan still passes.
- [ ] Live tests: Scenarios 1-4, 6, 7 (force the history insert to fail, e.g. a test-local `PDO` subclass built from the config `db` section whose `prepare()` throws for SQL containing `work_order_status_history`, or renaming that table before the call and re-applying the schema), Scenario 3 fixture default change, row counts unchanged on every 4xx.
- [ ] Scenario 9 HTTP test; the last live test leaves the baseline schema.
- [ ] Never read `seed.technician_passwords`; random per-run passwords and fixture tokens; no `assert_same` on tokens, hashes or passwords.
- [ ] Docs, `feature_list.json` entry, `PROGRESS.md` section.

## Verification Plan

- `./init.sh` (Git Bash): 0 syntax errors, 0 failures, `== Gate passed ==`, no `SKIP` for the new file (DB `hm_api_create_work_order`). Starts no long-running process.
- `php tests/run.php create_work_order`, `php tests/run.php typology_catalog`, `php tests/run.php api`: 0 failures.
- Negative checks (temporary, reverted, checksum before/after; record failing tests): (a) route unwrapped → token_guard Scenario 6 + Scenario 8; (b) creator from `body.creator_user_id` → Scenario 6; (c) status always `PENDING` → Scenario 1; (d) priority always the L3 default → Scenario 3; (e) `strcasecmp`/no PHP exact check on the code → Scenario 4 (`low`, `LOW `); (f) commit after the work-order insert / no transaction → Scenario 7; (g) `created_at` left to the default (`CURRENT_TIMESTAMP`) → Scenario 1 UTC check (session offset is +1 h here) or the source scan; (h) description trimmed before storing → a test storing `"  texto  "` verbatim; (i) length check removed → Scenario 5 (65536 bytes); (j) hard-coded `status_id` 2/1 → source scan.
- Manual smoke on **8109**, only `hm_api_create_work_order`: apply `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf hm_api_create_work_order < db/schema.sql`; seed from a scratch script (session scratchpad) calling `App\Db\Seeder::run()` with random in-memory passwords (never `php db/seed.php` with the real config); start `php -S 127.0.0.1:8109 -t public` from that script with array-form `proc_open`, stop in `finally`; check login 200, create with assignee 200 `ASSIGNED`/`HIGH`, without 200 `PENDING`, `"priority":"low"` 422, unknown L3 422, no token 401, GET 405; mysql client: `SELECT w.id, s.code, p.code, w.creator_user_id, w.assignee_user_id, TIMESTAMPDIFF(SECOND, w.created_at, UTC_TIMESTAMP()) FROM work_orders w JOIN statuses s ON s.id=w.status_id JOIN priorities p ON p.id=w.priority_id` and the history rows. Print statuses/codes/counts only, never tokens or passwords. Re-apply the schema afterwards; check `tasklist /FI "IMAGENAME eq php.exe"` and port 8109 free.
- Never print `config/config.php` or read it with `cat`/`grep`/`head`/`tail`; read only `db.name` via PHP if needed.
- No E2E harness beyond the `php -S` HTTP tests; Scenario 9 is the API-flow coverage.

## Evidence To Capture

- `./init.sh` summary and the per-filter counts; each negative check with failing test names; smoke statuses, the mysql query output (codes, ids, seconds), `tasklist`, DB left at baseline; statement that real passwords and the LLM key were never read into output and only `hm_api_create_work_order` was touched.

## Validator Checklist

- [ ] `create-work-order` registered, wrapped in `ProtectedEndpoint::fromDefaultConfig`; route keys exactly the eight listed; lazy loading holds.
- [ ] Creator only from `requireUser()`; body creator/status/priority_id/created_at keys have no effect.
- [ ] Ids validated via `LocationCatalog::locations()`, `TypologyCatalog::level3Typology()`, `UserCatalog::assignableUsers()`; the only catalog change is `level3Typology` (read-only; `src/Catalog` scan and Scenario 8 literal scan pass).
- [ ] Status/priority ids resolved by code from the DB with exact PHP comparison; no hard-coded ids or Spanish names; default from the L3 row.
- [ ] Work order + first history row in one transaction, same UTC timestamp, rollback proven by Scenario 7.
- [ ] Two-phase 422 shapes and messages as specified; nothing written on any 4xx.
- [ ] No read tool / MCP change, no schema/seed change, no UI; tests use random passwords and leave the baseline schema; no secrets in files, output or diff.
- [ ] `ARCHITECTURE.md` / `CONSTRAINTS.md` updated as listed; only this `feature_list.json` entry changed; `PROGRESS.md` only appended; nothing committed or pushed.
