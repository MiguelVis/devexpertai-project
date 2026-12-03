# Feature Implementation Spec: Location catalog endpoints return seeded locations

## Source Feature

- `id`: api-location-catalog
- `area`: api
- `depends_on`: api-token-guard (accepted)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`
- Worktree: branch `feature/api-location-catalog` (base `poc-mvp` at 09d21be), database `hm_api_location_catalog` (exists; `config/config.php` `db.name` already names it), manual dev server port **8106**.

## Goal

Add the first two real protected endpoints: `POST api/get-location-types` returns the seeded location types, and `POST api/get-locations` returns every seeded location with its type. Both are registered in `src/Api/routes.php` wrapped in `App\Auth\ProtectedEndpoint`, so they answer 401 without a live token.

The SQL lives in one shared read-only class, `App\Catalog\LocationCatalog` (`src/Catalog/LocationCatalog.php`), per ADR 0002 section 3. The endpoints use it now. The future `list_locations` read tool (`mcp-read-tools`) will call the same class instead of writing its own query.

## Non-Goals

- The `list_locations` read tool, `ToolRegistry`, any MCP change (`mcp-read-tools`).
- Typology or user catalogs (`api-typology-catalog`, `api-get-users`). Do not add a generic catalog framework for them; they add their own classes under `src/Catalog/` later.
- Filtering, search, pagination, a location-by-id endpoint, or creating/editing locations. Body keys are ignored.
- Any change to `db/schema.sql`, `db/seed.*`, `config/config.example.php`, the Router, `ProtectedEndpoint`, `TokenGuard` or `LoginHandler`.
- Sharing one PDO connection between the token guard and the handler (two connections per request is fine for the PoC).
- XAMPP Apache changes. The Apache `Authorization` check is a post-merge step (see Verification Plan).
- UI (the location select arrives with `ui-create-work-order-manual`).

## Job Story

When I create or review a work order,
I want the app (and later the AI read tool) to get the hotel's locations with their types from the API,
so I can pick a real location and the backend only ever deals with ids that exist.

## Users And Permissions

- No valid token: both endpoints answer the identical 401 `UNAUTHENTICATED` from `ProtectedEndpoint`.
- Any technician with a live token: may read both lists (one role). The handler does not need the user; it must not read any user id from the body.

## Contract (load-bearing)

- **`POST api/get-location-types`**, body ignored (`{}` or empty). 200:
  `{"location_types":[{"id":1,"name":"Habitación"},{"id":2,"name":"Zona común"},{"id":3,"name":"Establecimiento"}]}`
  Ordered by `id` ascending. Each item has exactly the keys `id` (int) and `name` (string).
- **`POST api/get-locations`**, body ignored. 200:
  `{"locations":[{"id":1,"name":"101","location_type":{"id":1,"name":"Habitación"}}, ... ,{"id":67,"name":"Demo Hotel","location_type":{"id":3,"name":"Establecimiento"}}]}`
  Ordered by `locations.id` ascending (seed order: rooms 101-120, 201-220, 301-320, then Piscina, Recepción, Restaurante, Gimnasio, SPA, Cocina, then Demo Hotel). Each item has exactly `id` (int), `name` (string), `location_type` (`{"id": int, "name": string}`). Ids are JSON integers, never strings.
- **Empty tables** (schema without seed): 200 with `{"location_types":[]}` / `{"locations":[]}` (a JSON array, not `{}`).
- **Errors:** 405 / 404 / 400 from the Router, then 401 from `ProtectedEndpoint`, unchanged. A config or DB failure in the handler is the Router's 500 `INTERNAL_ERROR` with its one log line. No new error codes.
- **Headers:** the standard three (`Content-Type: application/json; charset=utf-8`, `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`). Non-ASCII names are sent unescaped (`Habitación`, not `ó`), as the Router already does.

## Acceptance Scenarios

### Scenario 1: valid token returns the seeded location types
Given a fresh schema seeded with `Seeder::run` (random per-run passwords) and a live token
When `get-location-types` is called with `Authorization: Bearer <token>`
Then 200 and exactly the 3 types of `docs/seed-data.md` with ids 1-3, in id order, keys `id`/`name` only.

### Scenario 2: valid token returns all 67 locations with their type
Given the same seeded database
When `get-locations` is called with a valid token (also with a body such as `{"location_type_id":2,"limit":1}`)
Then 200 with 67 items, ids 1..67 in order, names and type per item equal to the list built from `docs/seed-data.md` (60 rooms of type 1 `Habitación`, 6 of type 2 `Zona común`, `Demo Hotel` type 3); every item has exactly `id`, `name`, `location_type`; the body keys change nothing.

### Scenario 3: no or bad token → 401 for both endpoints
Given the real route table
When either endpoint is called with no `Authorization`, a malformed one, an unknown token or an expired token
Then the identical 401 `UNAUTHENTICATED` body; for missing/malformed headers no config is loaded and no connection is opened (guaranteed by `ProtectedEndpoint`; the test checks the 401 body and status).

### Scenario 4: both routes are registered and protected, lazily
When `src/Api/routes.php` is required in a fresh process
Then its keys are exactly `login`, `get-location-types`, `get-locations`; both new routes are `ProtectedEndpoint` instances; `config/config.php`, `App\Config`, `App\Db\Connection`, `App\Auth\TokenGuard` and `App\Catalog\LocationCatalog` are not loaded.

### Scenario 5: the shared class is read-only and explicit
Given the source of every file under `src/Catalog/`
Then it contains no `INSERT`, `UPDATE`, `DELETE`, `REPLACE`, `DROP`, `ALTER`, `TRUNCATE`, `CREATE` statement, no `SELECT *` / `.*` column wildcard, and no I/O or logging call (same pattern list as the `src/Auth` scan in `tests/api/login_test.php`); and calling `locationTypes()` / `locations()` leaves every table's row count unchanged.

### Scenario 6: empty catalog
Given a freshly applied schema with no seed
When the class methods (and both endpoints with a directly inserted user + token) are called
Then empty lists, encoded as `[]` under the named key.

### Scenario 7: over HTTP (`php -S -t public`)
Given a seeded database and a token from a real `POST api/login` (random per-run password)
When both endpoints are called with and without the token, and with `GET`
Then 200 with the contract bodies (raw body contains `Habitación` unescaped) / 401 / 405 `Allow: POST`, standard headers each time. The test re-applies the schema at the end (baseline left).

## Repository Research

### Files Inspected

- `src/Api/routes.php` — route table; comment already shows the `get-locations` wrapping pattern.
- `src/Auth/ProtectedEndpoint.php`, `src/Auth/TokenGuard.php` — wrapper, 401, lazy guard factory.
- `src/Auth/LoginHandler.php` — `fromConfig(array $config)` + lazy `Closure(): PDO` pattern to copy.
- `src/Db/Connection.php` — PDO factory (`FETCH_ASSOC`, exceptions).
- `src/Api/Request.php`, Router usage in tests — `new Router($routes, $logger)`, `dispatch($method, $server, $rawBody)`.
- `db/schema.sql` (`location_types`: id, name; `locations`: id, name, location_type_id FK), `db/seed.sql` (explicit ids 1-3 / 1-67), `docs/seed-data.md`.
- `tests/api/token_guard_test.php`, `tests/api/login_test.php`, `tests/api/router_test.php`, `tests/lib/{db,dev_server,assert}.php`.
- `docs/adr/0002-in-process-read-tools-shared-with-mcp.md`, `ARCHITECTURE.md`, `CONSTRAINTS.md`, `PROGRESS.md`, `feature_list.json`, `docs/risks-and-open-questions.md` (XAMPP `Authorization` risk).

### Existing Patterns To Follow

- Handlers built lazily inside the route closure: `LoginHandler::fromConfig(Config::loadDefault())`.
- Constructor takes `Closure(): PDO $connect`, called only when needed; tests inject `static fn (): PDO => test_db_connect()` or a throwing closure.
- Live tests: `test_db_skip_reason()` guard with one `SKIP tests/api/location_catalog_test.php (live tests): <reason>` line; `Seeder::run($pdo, db/seed.sql, $randomPasswords)`; tokens inserted with `Token::hash()` and `UTC_TIMESTAMP()`; never `assert_same` on tokens, hashes or passwords; last live test re-applies the schema in `finally`.
- Subprocess checks with array-form `proc_open`, stdout to a temp file, stderr to `NUL` (see `$runPhp` in `token_guard_test.php`).

### Current Gaps

- `src/Catalog/` does not exist (ARCHITECTURE reserves `src/Tools/` only).
- `tests/api/router_test.php:196` and `tests/api/login_test.php:204` pin the route keys to `['login']`; they must be updated to the new exact list.
- XAMPP Apache `Authorization` pass-through is unverified; this is the first real protected endpoint but the Alias serves the main checkout.

## Technical Approach

1. **`src/Catalog/LocationCatalog.php`** (`final class App\Catalog\LocationCatalog`):
   - `__construct(private readonly Closure $connect)` (`Closure(): PDO`), `static fromConfig(array $config): self` (uses `$config['db']` and `Connection::fromConfig`, like `TokenGuard::fromConfig`).
   - `locationTypes(): array` (`list<array{id:int,name:string}>`): `SELECT id, name FROM location_types ORDER BY id`.
   - `locations(): array` (`list<array{id:int,name:string,location_type:array{id:int,name:string}}>`): `SELECT l.id, l.name, t.id AS location_type_id, t.name AS location_type_name FROM locations l JOIN location_types t ON t.id = l.location_type_id ORDER BY l.id`.
   - Cast ids to `int` and names to `string`; build a fresh list (`array_values` semantics). One connection per method call is fine; no caching, no static state, no I/O, no logging. These return shapes are the contract the read tool will reuse (the tool may drop fields, e.g. type id, but must not re-query).
2. **Routes** (`src/Api/routes.php`): add, after `login`,
   - `'get-location-types' => ProtectedEndpoint::fromDefaultConfig(static fn (Request $request): array => ['location_types' => LocationCatalog::fromConfig(Config::loadDefault())->locationTypes()])`
   - `'get-locations' => ProtectedEndpoint::fromDefaultConfig(static fn (Request $request): array => ['locations' => LocationCatalog::fromConfig(Config::loadDefault())->locations()])`
   Add a `use App\Catalog\LocationCatalog;` (a `use` does not autoload). Keep the header comment accurate.
3. **Tests** in a new `tests/api/location_catalog_test.php` (see Implementation Tasks), plus the two pinned key lists updated.
4. **Docs** as listed under Durable Documentation Impact.

## Expected File Changes

- `src/Catalog/LocationCatalog.php` — create.
- `src/Api/routes.php` — modify; register the two protected routes.
- `tests/api/location_catalog_test.php` — create.
- `tests/api/router_test.php` — modify; route keys `['login', 'get-location-types', 'get-locations']`.
- `tests/api/login_test.php` — modify; same keys in the lazy-routes subprocess check (only that literal).
- `ARCHITECTURE.md`, `CONSTRAINTS.md`, `docs/risks-and-open-questions.md` — modify (see below).
- `feature_list.json` — only the `api-location-catalog` entry (status, evidence, notes).
- `PROGRESS.md` — append only an `api-location-catalog` section.

## Visual Design Impact

- UI involved: no. Design source: not applicable. New design artifact required: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update — layout line for `src/Catalog/` ("shared read-only catalog queries used by the API and, later, the read tools (ADR 0002)"); API section bullet with the two endpoint contracts; Verification bullet for `tests/api/location_catalog_test.php`.
- `CONSTRAINTS.md`: update — new rule: **MUST** keep catalog queries (locations now; typologies and users later) in read-only classes under `src/Catalog/`, used by both the endpoints and the read tools; they issue only `SELECT` with explicit column lists (no `SELECT *`), never return usernames, password hashes or tokens, and do no I/O. *Reason: ADR 0002 section 3, one query per concept; results reach the LLM provider and MCP clients.* Enforced by the scan in `tests/api/location_catalog_test.php`.
- `AGENTS.md`: not needed — workflow unchanged.
- `docs/risks-and-open-questions.md`: update the XAMPP `Authorization` risk to name the concrete post-merge check (`get-location-types` at `http://localhost/devexpertai/api/get-location-types`), and its result if the orchestrator runs it.
- `docs/technical-discovery.md`, `CONTEXT.md`, `docs/domain-model.md`: not needed — domain and the read-tools description already match.

## Implementation Plan

1. Create `LocationCatalog` with the two queries.
2. Register both routes; update the two pinned key lists; run `php tests/run.php api`.
3. Write `tests/api/location_catalog_test.php` (connection-free part first, then live and HTTP).
4. Run the gate, the manual smoke on 8106, the negative checks.
5. Update docs, the feature entry and `PROGRESS.md`.

## Implementation Tasks

- [ ] `src/Catalog/LocationCatalog.php` per Technical Approach 1.
- [ ] Routes per Technical Approach 2.
- [ ] Update `router_test.php` and `login_test.php` route-key literals.
- [ ] Connection-free tests: Scenario 4 (subprocess; reuse the `$runPhp` pattern); Scenario 5 source scan of every `src/Catalog/*.php` (recursive); Scenario 3 missing/malformed header on both endpoints through `new Router(require routes.php, $logger)` (401 identical body, nothing logged); a `LocationCatalog` with a throwing connect inside a test Router route gives 500 with one log line and no detail in the body.
- [ ] Live tests (after the skip guard): Scenario 1 and 2 via the class and via the real routes in-process with an inserted token (expected data built in the test from the `docs/seed-data.md` ranges, not copied from the response); Scenario 3 unknown and expired tokens; Scenario 5 row counts unchanged; Scenario 6 empty schema; Scenario 7 HTTP over `start_dev_server(APP_ROOT . '/public')` with login + both endpoints, re-applying the schema in `finally`.
- [ ] Tests never read `seed.technician_passwords` from the real config; passwords are random per run; tokens and hashes only in `assert_true` with labels.
- [ ] Docs, `feature_list.json` entry, `PROGRESS.md` section.

## Verification Plan

- `./init.sh` (Git Bash) → syntax check 0 errors, all tests pass, `== Gate passed ==`, no `SKIP` for `location_catalog_test.php` live tests (DB `hm_api_location_catalog` exists). Starts no long-running process.
- `php tests/run.php location_catalog` and `php tests/run.php api` → 0 failures.
- Negative checks (temporary, reverted, report each): (a) register `get-locations` without `ProtectedEndpoint` → token-guard Scenario 6 and this file's Scenario 4 FAIL; (b) `SELECT *` or `l.*` in `LocationCatalog` → Scenario 5 FAIL; (c) return ids as strings (drop the `(int)` cast) → Scenario 1/2 FAIL; (d) drop `ORDER BY` / order by name → Scenario 2 FAIL.
- Manual smoke (port 8106, only `hm_api_location_catalog`): apply schema with `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf hm_api_location_catalog < db/schema.sql`; seed with fake passwords from a scratch script in the session scratchpad that calls `App\Db\Seeder::run()` with random in-memory passwords (or `php db/seed.php --config=<scratch config>`; if a scratch config is used it must be deleted afterwards and its db password never printed); start `php -S 127.0.0.1:8106 -t public` (background); from the same scratch script: login 200, `get-location-types` 200 (3 items), `get-locations` 200 (67 items, id 34 = `214` Habitación, id 61 = `Piscina` Zona común), no header 401, `GET` 405. Print statuses and counts only; never tokens or passwords. Curl may be denied: use `tests/lib/dev_server.php` `http_request`. Stop the server; re-apply the schema afterwards (baseline). Check `tasklist /FI "IMAGENAME eq php.exe"`.
- XAMPP Apache: **not part of this feature's acceptance** (the Alias serves the main checkout; do not touch XAMPP). Post-merge, the orchestrator checks `http://localhost/devexpertai/api/get-location-types` with a valid Bearer token → 200 and without → 401, and records it.
- No E2E harness exists beyond the `php -S` HTTP tests; Scenario 7 is the API-flow coverage.

## Evidence To Capture

- `./init.sh` summary lines (files, tests, failures); `php tests/run.php location_catalog` count.
- Each negative check and the failing test names.
- Manual smoke statuses and counts on 8106; `tasklist` result; database left at baseline.
- Statement that real passwords and the LLM key were never read or printed, and only `hm_api_location_catalog` was touched.

## Validator Checklist

- [ ] Both endpoints registered in `src/Api/routes.php`, wrapped in `ProtectedEndpoint::fromDefaultConfig`; route keys exactly `login`, `get-location-types`, `get-locations`.
- [ ] All SQL for locations lives in `src/Catalog/LocationCatalog.php`: explicit columns, `SELECT` only, `ORDER BY` id, no I/O; endpoints call it and nothing else.
- [ ] Response shapes, key sets, int ids, order and unescaped UTF-8 match the Contract; empty tables give `[]`.
- [ ] 401 identical for missing/malformed/unknown/expired tokens on both endpoints; 405/404/400 unchanged.
- [ ] Tests use random per-run passwords and leave the DB at the baseline schema; no secret in any file, output or diff.
- [ ] `ARCHITECTURE.md`, `CONSTRAINTS.md`, `docs/risks-and-open-questions.md` updated as listed; only this feature's `feature_list.json` entry changed and `PROGRESS.md` only appended.
- [ ] No typology/user endpoint, read tool, schema or seed change; nothing committed or pushed by the implementer.
