# Feature Implementation Spec: Typology endpoints return each level filtered by parent

## Source Feature

- `id`: api-typology-catalog
- `area`: api
- `depends_on`: api-token-guard (accepted)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`
- Worktree: branch `feature/api-typology-catalog` (base `poc-mvp`, HEAD d2a2488), database `hm_api_typology_catalog` (exists; `config/config.php` `db.name` already names it), manual dev server port **8107**.

## Goal

Add three protected endpoints for the cascading L1 → L2 → L3 selects: `POST api/get-level-1-typologies` returns every L1 typology, `POST api/get-level-2-typologies` returns the L2 children of one L1, and `POST api/get-level-3-typologies` returns the L3 children of one L2, each with its default priority as `code` and `name`. All three go in `src/Api/routes.php`, wrapped in `App\Auth\ProtectedEndpoint`.

Follow the accepted `api-location-catalog` pattern exactly. All typology SQL goes in one shared read-only class, `App\Catalog\TypologyCatalog` (`src/Catalog/TypologyCatalog.php`), per ADR 0002 section 3 and `CONSTRAINTS.md`. The endpoints use it now. The future `list_typologies` read tool (`mcp-read-tools`, input `level` + `parent_id`) will call the same methods and must not write its own query.

## Non-Goals

- The `list_typologies` read tool, `ToolRegistry`, any MCP change (`mcp-read-tools`).
- A user catalog (`api-get-users`), any work-order endpoint, or a typology-by-id / full-tree / L3-with-ancestors endpoint. The creation feature validates its own L3 id.
- Search, pagination, filtering other than the parent id, and creating or editing typologies.
- Any change to `db/schema.sql`, `db/seed.*`, `config/config.example.php`, the Router, `ProtectedEndpoint`, `TokenGuard`, `LoginHandler` or `LocationCatalog`.
- A generic validation framework. The one helper below exists only for "positive integer id in the body".
- UI (the cascading selects arrive with `ui-create-work-order-manual`).

## Job Story

When I classify a work order,
I want to pick L1, then see only its L2 children, then only that L2's L3 children with their default priority,
so I can classify it correctly and get the priority prefilled from a real L3.

## Users And Permissions

- No valid token: all three endpoints return the identical 401 `UNAUTHENTICATED` from `ProtectedEndpoint`.
- Any technician with a live token can read all three (there is only one role). Handlers do not use the acting user and must not read any user id from the body.

## Contract (load-bearing)

- **`POST api/get-level-1-typologies`**, body ignored. 200:
  `{"level1_typologies":[{"id":1,"name":"Avería"},{"id":2,"name":"Preventivo"},{"id":3,"name":"Petición"}]}`
- **`POST api/get-level-2-typologies`**, body `{"level1_typology_id": <int>}`. 200 (e.g. id 2):
  `{"level2_typologies":[{"id":6,"name":"Habitación","level1_typology_id":2},{"id":7,"name":"Piscina","level1_typology_id":2},{"id":8,"name":"Cocina","level1_typology_id":2}]}`
- **`POST api/get-level-3-typologies`**, body `{"level2_typology_id": <int>}`. 200 (e.g. id 1):
  `{"level3_typologies":[{"id":1,"name":"AC no enfría","level2_typology_id":1,"default_priority":{"code":"HIGH","name":"Alta"}},{"id":2,"name":"Ruido en el aire acondicionado","level2_typology_id":1,"default_priority":{"code":"MEDIUM","name":"Media"}}]}`
  `default_priority.code` (`LOW`/`MEDIUM`/`HIGH`) is the internal value that clients compare and send back. `name` is display text only. The priority id is **not** returned (the API uses codes, see `CONSTRAINTS.md`).
- Every list is ordered by `id` ascending (seed order). Items have exactly the keys shown. Ids are JSON integers. Code and name come from the `priorities` table (JOIN), never from PHP literals. The parent id is included so the read tool can return "parent id" (ADR 0002 section 5) without a second query.
- **Parent id rule (decision):**
  - The parent key is **required** and must be a JSON integer `>= 1`. A missing key, `null`, a string (including `"2"`), a float (including `2.0` and `1e3`), a boolean, an array/object, `0` or a negative number all return **422 `VALIDATION_ERROR`** `Revisa los campos marcados.` with `fields` holding only that key: `{"level1_typology_id":"Indica una tipología 1 válida."}` / `{"level2_typology_id":"Indica una tipología 2 válida."}`. In that case the handler loads no config and opens no connection (same as `login`'s validation).
  - A well-formed id with no rows (unknown parent, or an existing parent with no children) returns **200 with an empty list**, e.g. `{"level2_typologies":[]}`. The API does not check that the parent exists and runs one query per request. A list that is empty for any reason is `[]` under the named key. This matches `api-location-catalog`, which never errors on data content. That feature has no filter: its `get-locations` ignores body keys such as `location_type_id`, so the only precedent is "empty is `[]`, no new error codes". The 422 shape matches `login`'s existing validation convention.
  - Other body keys are ignored. For example, `level1_typology_id` sent to the L3 endpoint does not replace the missing `level2_typology_id`, and the result is a 422.
- **Check order:** Router 405 → 404 → 400, then 401 (`ProtectedEndpoint`), then 422 (body), then the query. A config or DB failure is the Router's 500 `INTERNAL_ERROR` with its one log line. The only new code used is the existing `VALIDATION_ERROR` shape.
- **Headers/encoding:** the standard three headers. Non-ASCII names are not escaped (`Avería`, `Petición`).

## Acceptance Scenarios

### Scenario 1: L1 list
Given a fresh schema seeded with `Seeder::run` (random per-run passwords) and a live token
When `get-level-1-typologies` is called (body `{}`, empty, or `{"level1_typology_id":2}`)
Then the response is 200 with exactly the 3 L1 of `docs/seed-data.md`, ids 1-3, in id order, with only the keys `id` and `name`.

### Scenario 2: L2 filtered by L1 matches seed data
Given the same database
When `get-level-2-typologies` is called with each `level1_typology_id` in 1, 2, 3
Then the ids are 1-5, 6-8 and 9-10 with the seed names and parent id, and the union of the three lists is all 10 L2 typologies.

### Scenario 3: L3 filtered by L2 matches seed data, with default priority
Given the same database
When `get-level-3-typologies` is called with each `level2_typology_id` in 1..10
Then each list equals the L3 children from `docs/seed-data.md` in id order, the union is all 22 L3 typologies, and each `default_priority` equals the seed code with the matching name (`LOW` Baja, `MEDIUM` Media, `HIGH` Alta). Example: L2 7 (Piscina) returns ids 14-17, HIGH, LOW, LOW, HIGH.

### Scenario 4: unknown parent returns an empty list
Given the seeded database
When L2 is requested for L1 `99` or `4294967295` and L3 is requested for L2 `99`, plus (with a fixture) an existing L1 or L2 that has no children
Then each call returns 200 with `{"level2_typologies":[]}` / `{"level3_typologies":[]}` (raw body exact).

### Scenario 5: invalid parent returns 422 before any connection
Given the parent values listed in the Contract (missing, `null`, `"2"`, `""`, `0`, `-1`, `1.5`, `2.0`, `1e3`, `true`, `[1]`, `{"id":1}`) and an L3 body with only `level1_typology_id`
When they are sent with a valid token
Then each returns 422 with the exact body for the right key, and nothing is logged. A connection-free variant uses probe routes whose catalog connect throws and still gets 422, not 500.

### Scenario 6: no or bad token returns 401 on all three
Given missing, malformed, unknown or expired tokens
Then all three endpoints return the identical 401 `UNAUTHENTICATED`, even when the body is invalid (401 comes before 422).

### Scenario 7: routes registered, protected and lazy
When `src/Api/routes.php` is required in a fresh process
Then its keys are exactly `login`, `get-location-types`, `get-locations`, `get-level-1-typologies`, `get-level-2-typologies`, `get-level-3-typologies`, the three new routes are `ProtectedEndpoint` instances, and no config file, `App\Config`, `App\Db\Connection`, `App\Auth\TokenGuard`, `App\Catalog\TypologyCatalog` or `App\Api\BodyField` is loaded.

### Scenario 8: read-only and explicit
Given the existing `src/Catalog/` scan in `tests/api/location_catalog_test.php` (recursive, so it now also covers `TypologyCatalog.php`)
Then it passes unchanged, `TypologyCatalog.php` contains no priority literals (`LOW`, `MEDIUM`, `HIGH`, `Baja`, `Media`, `Alta`), and calling all three methods and endpoints leaves every table's row count unchanged.

### Scenario 9: over HTTP (`php -S -t public`)
Given a seeded database and a token from a real `POST api/login`
When the three endpoints are called with a token (L2 for L1 1, L3 for L2 1), without a token, with an invalid body, and with `GET`
Then the results are 200 contract bodies (raw contains `Avería` and `"default_priority":{"code":"HIGH","name":"Alta"}` unescaped), 401, 422 and 405 with `Allow: POST`, with the standard headers each time. The test re-applies the schema in `finally`.

## Repository Research

### Files Inspected

- `docs/specs/api-location-catalog.md`, `src/Catalog/LocationCatalog.php`, `tests/api/location_catalog_test.php`: the pattern to copy (lazy `Closure(): PDO`, `fromConfig`, int casts, test layout, `$runPhp`, `$call`, `$freshSeeded`, `$insertToken`, `$rowCounts`, `src/Catalog` scan).
- `src/Api/routes.php`: registration with `ProtectedEndpoint::fromDefaultConfig` and lazy `Config::loadDefault()`.
- `src/Auth/LoginHandler.php`, `src/Api/ApiError.php`: the 422 `VALIDATION_ERROR` + `fields` convention, validated before connecting.
- `db/schema.sql` (`level1_typologies` id/name; `level2_typologies` id/level1_typology_id/name; `level3_typologies` id/level2_typology_id/name/default_priority_id → `priorities` id/code/name), `db/seed.sql` (explicit ids 3/10/22), `docs/seed-data.md`.
- `docs/adr/0002-in-process-read-tools-shared-with-mcp.md` (sections 3 and 5: `list_typologies` returns id, name, parent id, L3 default priority code), `CONSTRAINTS.md`, `ARCHITECTURE.md`, `CONTEXT.md`, `docs/domain-model.md`, `DESIGN.md` (cascading selects), `PROGRESS.md`, `feature_list.json`.
- `tests/api/router_test.php:196`, `tests/api/login_test.php:204`, `tests/api/location_catalog_test.php:122-133`, `tests/api/token_guard_test.php:210`: route-key pins.

### Existing Patterns To Follow

- Catalog methods return fresh lists with `(int)`/`(string)` casts. Use one connection per call, no static state and no I/O. Use prepared statements with `bindValue(..., PDO::PARAM_INT)` for the parent id.
- Live tests are guarded by `test_db_skip_reason()` and print one `SKIP tests/api/typology_catalog_test.php (live tests): <reason>` line. Passwords are random per run, and tokens and hashes appear only in `assert_true` with a label.

### Current Gaps

- Three tests pin the exact route keys and must be updated: `router_test.php:196`, `login_test.php:204`, and the `protected` map in `location_catalog_test.php` Scenario 4. `token_guard_test.php` Scenario 6 iterates over all routes and needs no change.
- No body-field validation helper exists yet (`login` inlines its checks).

## Technical Approach

1. **`src/Catalog/TypologyCatalog.php`** (`final class App\Catalog\TypologyCatalog`): same constructor and `fromConfig(array $config)` as `LocationCatalog`.
   - `level1Typologies(): list<array{id:int,name:string}>`. SQL: `SELECT id, name FROM level1_typologies ORDER BY id`.
   - `level2Typologies(int $level1TypologyId): list<array{id:int,name:string,level1_typology_id:int}>`. SQL: `SELECT id, name, level1_typology_id FROM level2_typologies WHERE level1_typology_id = ? ORDER BY id`.
   - `level3Typologies(int $level2TypologyId): list<array{id:int,name:string,level2_typology_id:int,default_priority:array{code:string,name:string}}>`. SQL: `SELECT t.id, t.name, t.level2_typology_id, p.code AS default_priority_code, p.name AS default_priority_name FROM level3_typologies t JOIN priorities p ON p.id = t.default_priority_id WHERE t.level2_typology_id = ? ORDER BY t.id`.
   - The class does not validate ids: it binds any int, so `0` or a negative id simply returns `[]`. The endpoint and, later, the tool validate their own input. These return shapes are the contract the read tool reuses.
2. **`src/Api/BodyField.php`** (`final class App\Api\BodyField`): `public static function positiveId(array $body, string $field, string $message): int`. It returns the value when `is_int($v) && $v >= 1`. Otherwise it throws `new ApiError(422, 'VALIDATION_ERROR', 'Revisa los campos marcados.', [$field => $message])`. It is pure, with no I/O, and can be reused by `api-create-work-order`.
3. **Routes**: add these after `get-locations`, each wrapped in `ProtectedEndpoint::fromDefaultConfig`:
   - `get-level-1-typologies` returns `['level1_typologies' => TypologyCatalog::fromConfig(Config::loadDefault())->level1Typologies()]`.
   - `get-level-2-typologies`: first `$id = BodyField::positiveId($request->body, 'level1_typology_id', 'Indica una tipología 1 válida.');`, **then** the catalog call, which returns `['level2_typologies' => ...->level2Typologies($id)]`. Use a static closure with a block body so validation runs before `Config::loadDefault()`.
   - `get-level-3-typologies`: the same with `level2_typology_id` / `Indica una tipología 2 válida.` / `level3_typologies`.
   - Add `use` lines for `App\Api\BodyField` and `App\Catalog\TypologyCatalog`, and keep the header comment accurate.
4. **Tests**: create `tests/api/typology_catalog_test.php` (layout of `location_catalog_test.php`; build the expected tree in the test from `docs/seed-data.md` as literals with ids, not from responses), and update the three pinned key lists.

## Expected File Changes

- `src/Catalog/TypologyCatalog.php`: create.
- `src/Api/BodyField.php`: create.
- `src/Api/routes.php`: modify; register the three protected routes.
- `tests/api/typology_catalog_test.php`: create.
- `tests/api/router_test.php`, `tests/api/login_test.php`, `tests/api/location_catalog_test.php`: modify only the route-key literals or the `protected` map.
- `ARCHITECTURE.md`, `CONSTRAINTS.md`: modify (see below).
- `feature_list.json`: modify only the `api-typology-catalog` entry (status, evidence, notes).
- `PROGRESS.md`: append only an `api-typology-catalog` section.

## Visual Design Impact

- UI involved: no. Design source: not applicable. New design artifact required: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update.
  - Layout: add `TypologyCatalog (L1, L2 by L1, L3 by L2 with default priority)` to the `Catalog/` line, and add `BodyField` to `Api/`.
  - API section: add a "Typology catalog" bullet with the three contracts and the parent-id rule. Malformed id gives 422 before connecting. Unknown parent gives `[]`. State it as the convention for future catalog filters.
  - Verification: add a bullet for `tests/api/typology_catalog_test.php`.
- `CONSTRAINTS.md`: update the existing catalog rule's wording only, from "locations now; typologies and users later" to "locations, typologies; users later". No new rule.
- `AGENTS.md`: not needed, because the workflow is unchanged.
- `docs/technical-discovery.md`, `CONTEXT.md`, `docs/domain-model.md`, `docs/risks-and-open-questions.md`, ADRs: not needed, because the domain, the read-tool description and the risks already match.

## Implementation Plan

1. Create `TypologyCatalog` and `BodyField`.
2. Register the routes and update the three pinned key lists, then run `php tests/run.php api`.
3. Write `tests/api/typology_catalog_test.php`: the connection-free part first, then the live and HTTP parts.
4. Run the gate, the negative checks and the manual smoke on 8107.
5. Update the docs, the feature entry and `PROGRESS.md`.

## Implementation Tasks

- [ ] `TypologyCatalog` per Technical Approach 1. `BodyField` per 2.
- [ ] Routes per 3, with validation before config/catalog.
- [ ] Update the pinned route keys in `router_test.php`, `login_test.php` and `location_catalog_test.php` Scenario 4.
- [ ] Connection-free tests:
  - Scenario 7: subprocess check, using the `$runPhp` pattern.
  - `BodyField::positiveId` table: every Scenario 5 value, plus `1` and `PHP_INT_MAX` accepted.
  - Scenario 5 probe variant: throwing connect, expect 422, not 500.
  - Scenario 6: missing/malformed headers via the real routes return the identical 401, including with an invalid body.
  - Router 405/400 and near-miss names (`get-level-4-typologies`, `get-level-1-typology`) return 404.
  - A throwing connect gives 500 with one log line and no detail.
  - `fromConfig` does not connect until a method is called.
  - The Scenario 8 literal scan.
- [ ] Live tests:
  - Scenarios 1-4 via the class and via the real routes in-process with an inserted token.
  - Scenario 5 with the real routes.
  - Scenario 6 with unknown and expired tokens.
  - An order-by-id test with fixture rows inserted out of name order. Also give an L3 a different `default_priority_id` and check that the code and name follow the JOIN.
  - Scenario 8 row counts.
  - Empty schema: all three return `[]`.
  - Scenario 9 HTTP, re-applying the schema in `finally`.
- [ ] Never read `seed.technician_passwords` from the real config. Never `assert_same` on tokens, hashes or passwords.
- [ ] Update the docs, the `feature_list.json` entry and the `PROGRESS.md` section.

## Verification Plan

- Run `./init.sh` (Git Bash). Expect 0 syntax errors, 0 test failures, `== Gate passed ==`, and no `SKIP` line for the typology live tests (DB `hm_api_typology_catalog`). It starts no long-running process.
- `php tests/run.php typology_catalog` and `php tests/run.php api` must report 0 failures.
- Negative checks (temporary and reverted; record a checksum before and after, and report each failing test):
  - (a) `get-level-2-typologies` unwrapped: token_guard Scenario 6 and this file's Scenario 7 must FAIL.
  - (b) `SELECT *` / `t.*`: the `src/Catalog` scan must FAIL.
  - (c) Ids returned as `(string)`: Scenarios 1-3 must FAIL. Dropping the casts alone may not fail, because mysqlnd returns native ints.
  - (d) The `WHERE` filter removed: Scenarios 2/3 must FAIL.
  - (e) `ORDER BY name`: the order test must FAIL.
  - (f) Priority code hard-coded from the id in PHP: the Scenario 8 literal scan or the fixture test must FAIL.
  - (g) Numeric strings accepted (`is_numeric`): Scenario 5 must FAIL.
  - (h) Validation moved after `Config::loadDefault()` and the connect: the probe variant must FAIL with 500.
- Manual smoke on port **8107**, using only `hm_api_typology_catalog`:
  1. Apply the schema with `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf hm_api_typology_catalog < db/schema.sql`.
  2. Seed from a scratch script in the session scratchpad that calls `App\Db\Seeder::run()` with random in-memory passwords. Never use the real passwords or `php db/seed.php` with the real config.
  3. Start `php -S 127.0.0.1:8107 -t public` from that script with array-form `proc_open`, and stop it in `finally`.
  4. Check these responses: login 200; L1 200 (3); L2 for 1 → 5 items; L3 for 7 → 4 items (HIGH/LOW/LOW/HIGH); L2 for 99 → `[]`; L3 with `{"level2_typology_id":"7"}` → 422; no header → 401; GET → 405 `Allow: POST`.
  5. Print statuses, counts and codes only, never tokens or passwords. If curl is denied, use `http_request`.
  6. Re-apply the schema afterwards, then check `tasklist /FI "IMAGENAME eq php.exe"`.
- Never print `config/config.php` and never read it with `cat`/`grep`/`head`/`tail`. It holds real passwords and an LLM key.
- XAMPP Apache is not part of acceptance, because `Authorization` pass-through is already verified (Session 009). There is no E2E harness beyond the `php -S` HTTP tests, so Scenario 9 is the API-flow coverage.

## Evidence To Capture

- `./init.sh` summary lines and the `php tests/run.php typology_catalog` / `api` counts.
- Each negative check with its failing test names.
- Manual smoke statuses and counts on 8107, the `tasklist` result, and confirmation that the DB is left at the baseline.
- A statement that the real passwords and the LLM key were never read into output, and that only `hm_api_typology_catalog` was touched.

## Validator Checklist

- [ ] All three endpoints are in `src/Api/routes.php`, wrapped in `ProtectedEndpoint::fromDefaultConfig`, and the route keys are exactly the six listed.
- [ ] All typology SQL is in `src/Catalog/TypologyCatalog.php`: `SELECT` only, explicit columns, prepared parent filter, `ORDER BY id`, priority via JOIN, no I/O.
- [ ] Shapes, key sets, int ids, `default_priority {code,name}` (no priority id), order and unescaped UTF-8 match the Contract.
- [ ] The parent-id rule holds: malformed → 422 with exact `fields` and no connection; well-formed unknown or childless → 200 `[]`; 401 before 422.
- [ ] Tests use random per-run passwords and leave the DB at the baseline. No secret appears in any file, output or diff.
- [ ] `ARCHITECTURE.md` and `CONSTRAINTS.md` are updated as listed, only this feature's `feature_list.json` entry changed, and `PROGRESS.md` was only appended to.
- [ ] No read tool, user endpoint, schema/seed change or UI was added, and nothing was committed or pushed by the implementer.
