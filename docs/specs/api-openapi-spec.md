# Feature Implementation Spec: OpenAPI description of the JSON API

## Source Feature

- `id`: api-openapi-spec
- `area`: api
- `depends_on`: api-post-json-router, api-token-guard, api-login, api-logout, api-location-catalog, api-typology-catalog, api-get-users, api-get-priorities, api-create-work-order, api-get-work-orders, api-get-work-order, api-get-work-orders-summary, api-update-work-order, api-work-order-inference (all `accepted`)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`
- Worktree: branch `feature/api-openapi-spec`, database `hm_api_openapi_spec` (create once, see Verification Plan), dev-server port 8134 (not needed: nothing is served).

## Goal

Add `docs/openapi.json`: an OpenAPI 3.1 description of the 15 endpoints of the JSON API, derived by hand from the endpoint specs `docs/specs/api-*.md`, plus one connection-free test (run by `./init.sh`) that keeps the description structurally in sync with `src/Api/routes.php` and internally consistent.

## Binding User Decisions (2026-12-12)

- The endpoint specs `docs/specs/api-*.md` are **authoritative**; `docs/openapi.json` is derived from them. **Never change a spec, a handler or a test to make them agree.** Where a spec and the code/tests disagree, the description follows the spec and each mismatch is recorded in `docs/risks-and-open-questions.md` (endpoint, what the spec says, what the code does, `file:line`) for the user to decide. Never resolve one silently.
- Documentation only: nothing under `public/`, no route, no viewer, no Swagger UI. No test of live responses against the schemas.
- OpenAPI 3.1, JSON only, nullable via type arrays (`["integer","null"]`), never `nullable: true`.
- A project skill that updates `openapi.json` is a **follow-up**, not part of this feature.

## Non-Goals

- Serving, rendering or linting the file; YAML; any dependency or external validator (no Composer, npm, Node).
- Response-shape tests against live handlers; changing any handler, spec, route or existing test.
- The follow-up skill; documenting MCP tools, `guard-probe` (test-only) or the router's unknown-endpoint 404 as an operation.
- Resolving spec/code mismatches (they are only recorded).

## Acceptance Scenarios

### Scenario 1: the description matches the route table
Given `docs/openapi.json` and `src/Api/routes.php` (15 keys)
When the openapi test runs
Then it passes, and the set of `paths` equals the set of route keys (each path is `/` + key).

### Scenario 2: drift is caught and named
Given a copy of the route key list with `zz-new-route` added, and a copy of the document with `/get-users` removed
When the sync check runs on each copy
Then each fails with a message naming the difference (`missing from openapi.json: zz-new-route` / `not in routes.php` for an extra path).

### Scenario 3: security and errors are uniform
When every operation is inspected
Then each has exactly one method, `post`; all but `/login` have `security: [{bearerAuth: []}]` and a 401 response; `/login` has `security: []`; every 4xx/5xx response (after resolving response `$ref`s) has an `application/json` schema that is `{"$ref":"#/components/schemas/Error"}`.

### Scenario 4: the document is well formed
Then it is valid JSON, `openapi` matches `^3\.1\.\d+$`, `operationId` values are unique and equal the route keys, and every `$ref` anywhere in the tree is a local `#/...` pointer that resolves.

### Scenario 5: the review finds no unrecorded difference
Given each `docs/specs/api-*.md` and its operation
When the validator compares request body, success body, error statuses and codes
Then every difference is either fixed in `openapi.json` (the description was wrong) or recorded in `docs/risks-and-open-questions.md`.

## Repository Research

### Files Inspected

- `.agents/skills/feature-spec/{SKILL.md,references/spec-template.md}`, `AGENTS.md`, `CONSTRAINTS.md`, `ARCHITECTURE.md` (layout, API, Verification), `feature_list.json` entry, `README.md`, `docs/risks-and-open-questions.md` (headings only).
- `src/Api/routes.php`: 15 keys, in order `login, get-location-types, get-locations, get-level-1-typologies, get-level-2-typologies, get-level-3-typologies, get-users, create-work-order, get-work-orders, get-work-order-inference, get-work-order, get-work-orders-summary, update-work-order, get-priorities, logout`. Requiring it loads no config and opens no connection; it does call `ProtectedEndpoint::fromDefaultConfig`, so the runner's autoloader must be active (it is: `tests/run.php` requires the bootstrap; `tests/api/router_test.php` already requires the file in-process).
- All `docs/specs/api-*.md` (router, token-guard, login, logout, location/typology catalogs, get-users, get-priorities, create-work-order, get-work-orders, get-work-order, get-work-orders-summary, update-work-order, work-order-inference; Contract sections read in full) and `docs/specs/ui-edit-work-order.md` (the `is_closed` / `lifecycle` additions, see Known Mismatch).
- `tests/run.php`: **auto-discovers** `tests/**/*_test.php` (glob, files return `array<string, callable>`); "registering" a test = creating the file. `init.sh` names no test file and no docs file. No test pins the number of test files or the total test count; the route-list pins (e.g. `tests/api/router_test.php`, `priority_catalog_test.php`) stay valid because no route is added.
- Line endings: tracked text is normalised by `.gitattributes` `* text=auto`; working copies are mixed (docs and `eval/samples.json` CRLF, `feature_list.json` LF).

### Existing Patterns To Follow

- Plain PHP tests with `tests/lib/assert.php` helpers; connection-free tests need no DB and no SKIP line.
- The error shape and router codes live in `docs/specs/api-post-json-router.md`; Spanish messages are returned by the API, descriptions in the document are English.

### Current Gaps

- No machine-readable API description exists; `docs/specs/api-*.md` and `ARCHITECTURE.md` are prose.

## Technical Approach

### File format decision

`docs/openapi.json`: pretty-printed, 2-space indent, **LF** line endings, one trailing newline, UTF-8 with Spanish text unescaped (`ó`, not `ó`). Reason: `feature_list.json` (the other hand-maintained tracked JSON) is LF, git normalises text to LF anyway, and the test parses with `json_decode`, so it must not depend on line endings. Write it with the Write tool as LF; do not convert.

### Version

`openapi: "3.1.2"`, the latest 3.1 patch the planner knows (OAS 3.1.2, September 2025). The implementer checks the OpenAPI Initiative releases page once; if a newer 3.1.x exists, use it and say so in the evidence. The test accepts any `3.1.x`. No `jsonSchemaDialect` (default applies). `info`: `title` "Hotel Maintenance API", `version` "1.0.0", English `description` covering: every operation is `POST` with an optional JSON object body (empty body = `{}`; unknown keys are ignored), every response is a JSON object, the three standard headers, check order (405 -> 404 -> 400 -> 401 -> endpoint rules), and that a request to an unknown endpoint gets a 404 `NOT_FOUND` that is not an operation of any path (documented only here).

### Servers, tags, security

- `servers`: `http://127.0.0.1:8080/api` (PHP built-in server) and `http://localhost/devexpertai/api` (XAMPP Apache Alias), absolute URLs. Path keys are `/login`, `/get-locations`, ... (relative to the API base). *Change 2026-12-12 (user decision, after acceptance): the servers were relative (`/api`, `/devexpertai/api`); a relative server URL resolves against the location of the document, which is not served, so tools opening the file from disk could not send requests. A test now pins the two absolute URLs.*
- `tags`: `auth` (login, logout), `catalogs` (locations, location types, typologies L1-L3, users, priorities), `work-orders` (create, list, detail, summary, update), `ai-prefill` (get-work-order-inference). One tag per operation.
- `components.securitySchemes.bearerAuth`: `{"type":"http","scheme":"bearer","bearerFormat":"opaque token, 64 lowercase hex characters"}`. Top-level `security: [{"bearerAuth":[]}]` is **not** used; each operation states its own `security` (explicit, so the test and readers see it per operation): `[{"bearerAuth":[]}]`, and `[]` on `/login`.

### Operations (one `post` per path; `operationId` = route key; `summary` in English)

| path | request body (required keys; rules from its spec) | 200 body | operation-specific errors |
| --- | --- | --- | --- |
| `/login` | `username`, `password` strings (username non-blank after trim; password non-empty) | `{token, expires_at, user}` | 401 `INVALID_CREDENTIALS`, 422 |
| `/logout` | none (body ignored) | `{logged_out: true}` | none |
| `/get-location-types`, `/get-locations`, `/get-level-1-typologies`, `/get-users`, `/get-priorities`, `/get-work-orders`, `/get-work-orders-summary` | none (body ignored) | per spec | none |
| `/get-level-2-typologies` | `level1_typology_id` integer >= 1 | `{level2_typologies: [...]}` | 422 |
| `/get-level-3-typologies` | `level2_typology_id` integer >= 1 | `{level3_typologies: [...]}` (with `default_priority`) | 422 |
| `/create-work-order` | required `location_id`, `level3_typology_id` (int >= 1), `description` (string, non-blank, at most 65535 **bytes**: state in the description, no `maxLength`, which counts characters); optional `assignee_user_id` (`["integer","null"]`), `priority` (`["string","null"]`, a priority code) | `{work_order: {id, created_at, status, priority}}` | 422 (shape and existence messages in the example) |
| `/get-work-order` | required `id` integer >= 1 | `{work_order: WorkOrderDetail}` | 404 `WORK_ORDER_NOT_FOUND`, 422 |
| `/update-work-order` | required `id`; optional `location_id`, `level3_typology_id`, `assignee_user_id` (`["integer","null"]`, null = unassign), `priority` and `status` (code strings, null invalid, so plain `string`) | `{work_order: WorkOrderDetail}` | 404 `WORK_ORDER_NOT_FOUND`, 409 `WORK_ORDER_CLOSED` and `INVALID_STATUS_TRANSITION` (one 409 response, two examples), 422 |
| `/get-work-order-inference` | required `description` (non-blank, at most 65535 bytes) | `{prefill: {location, level1_typology, level2_typology, level3_typology, priority, assignee}}`, each an object or `null` (type arrays or `oneOf` with `{"type":"null"}`) | 422, 502 `AI_PREFILL_FAILED`, 503 `AI_PREFILL_UNAVAILABLE` |

`required` arrays, `type`, `minimum: 1`, enums (`LOW/MEDIUM/HIGH`; `PENDING/ASSIGNED/SOLVING/SOLVED/CANCELLED`) and `format`/`pattern` for timestamps (`^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$`) follow the specs exactly. Do **not** set `additionalProperties: false` on request or response objects (specs say other request keys are ignored; see Known Mismatch for responses). Each operation has a success `example` taken from its spec (seed values from `docs/seed-data.md`), a one-sentence description of its check order and rules, and an error example per documented error (`code`, Spanish `message`, `fields` for 422). Examples contain no real token: use `"0123456789abcdef"` repeated four times, and no password other than `"example-password"`.

### Components

- `schemas`: `Error` (`{error: {code: string, message: string, fields?: {additionalProperties: string}}}`, `required: [error]`, inner `required: [code, message]`) and the reusable shapes `IdName`, `LocationType`, `Location`, `Level1/2/3Typology`, `User` (`id, first_name, last_names`), `Status` and `Priority` (`code`, `name`), `WorkOrderItem`, `WorkOrderDetail` (item + `status_history`), `StatusHistoryEntry`, `SummaryEntry`, `PriorityCode`, `StatusCode`, plus the per-endpoint request bodies. Ids are `integer`, minimum 1; nullable shapes use type arrays or `oneOf` with `{"type":"null"}`.
- `responses` (shared, referenced by operations; 422 is defined inline per operation because its `fields` example differs; each is `application/json` with `$ref` to `Error` and one example): `BadRequest` (400 `INVALID_JSON`), `MethodNotAllowed` (405 `METHOD_NOT_ALLOWED`, header `Allow: POST`), `Unauthenticated` (401 `UNAUTHENTICATED`), `InternalError` (500 `INTERNAL_ERROR`), `WorkOrderNotFound` (404 `WORK_ORDER_NOT_FOUND`, shared by get/update). **Every** operation references `BadRequest`, `MethodNotAllowed` and `InternalError`; every operation except `/login` references `Unauthenticated`. Success responses carry the three standard headers as documented `headers` (or are described once in `info.description`; pick one and keep it consistent).

### Mismatch rule (how to compare)

Per operation, read its spec's Contract and compare with the handler/route and its test (`src/Api/routes.php`, the handler class, `tests/api/*_test.php`): required keys, types, limits, 200 keys, every status, every `code`, key messages. Write the document from the spec. For each disagreement add one bullet to `docs/risks-and-open-questions.md` under `## Risks`: `**OpenAPI vs <spec> (<endpoint>)** (2026-12-12): spec says ...; code does ... (<file>:<line>); description follows the spec; user to decide.` If none are found (after the Known Mismatch), add one line saying the comparison found none.

### Known Mismatch (pre-seeded; the implementer verifies the lines)

`docs/specs/api-get-work-orders.md` and `api-get-work-order.md` define `status` as `{code, name}` only. The code adds `status.is_closed` to both and a final `lifecycle` key to `get-work-order` (`src/Api/routes.php:88-113`, `App\WorkOrder\WorkOrderEditHints`), as decided in `docs/specs/ui-edit-work-order.md` (not an `api-*.md` spec). Per the user rule the description follows the `api-*.md` specs (`Status` = `code`, `name`; no `lifecycle`) and the difference is recorded. Because the schemas are open (no `additionalProperties: false`) they are not contradicted by the extra keys. `update-work-order` returns the plain shape, so it stays consistent with `WorkOrderDetail` as described. Open question for the user: amend the two api specs (then regenerate the description) or leave the description narrower.

## Test: `tests/api/openapi_test.php` (create; connection-free; plain PHP)

Pure helper closures at the top take `(array $routeKeys, array $doc)` so negative cases can run on copies:

- `sync`: compare `array_keys($doc['paths'])` stripped of the leading `/` with `$routeKeys` as sets; message names both directions: `missing from docs/openapi.json: a, b` and `not in src/Api/routes.php: c`.
- `shape`: per path exactly one operation key and it is `post` (no `get`, `parameters`-only items etc.); `operationId` equals the path key and is unique; `security` is `[]` for `/login`, otherwise lists `bearerAuth`; 401 present for every path except `/login` (which documents its own 401 `INVALID_CREDENTIALS`); each 4xx/5xx response, `$ref`-resolved, has `content['application/json'].schema` equal to `['$ref' => '#/components/schemas/Error']`; `components.securitySchemes.bearerAuth` is `http`/`bearer`; the 401 example code is `UNAUTHENTICATED` (`INVALID_CREDENTIALS` for login).
- `refs`: walk the whole decoded tree, collect every `$ref` string, require `#/` prefix, resolve JSON Pointer segments (`~1` -> `/`, `~0` -> `~`) and report each unresolved one with its pointer path.
- Tests (names are free, keep them descriptive): file is valid JSON (`JSON_THROW_ON_ERROR`) and `openapi` matches `^3\.1\.\d+$`; no `nullable` key anywhere; route keys are non-empty and match `^[a-z0-9]+(-[a-z0-9]+)*$`; real sync passes; sync negative on a copy of the keys plus `zz-new-route` fails naming it; sync negative on a copy of the document without `/get-users` fails naming it; shape/refs pass on the real document; shape negative (a `get` added, security removed from one path, a 4xx pointing at an inline schema) and refs negative (a broken `$ref`) each fail naming the path. Failure messages use the project's `assert_*` helpers, never print a token.
- The route keys come from `require APP_ROOT . '/src/Api/routes.php'` (in a closure; it must not load config; do not add that to a subprocess check, `router_test.php` already does it in-process).

## Expected File Changes

- `docs/openapi.json` — create (LF, see format).
- `tests/api/openapi_test.php` — create.
- `docs/specs/api-openapi-spec.md` — this file (planner).
- `ARCHITECTURE.md` — modify (Edit tool, keep CRLF): layout line `docs/openapi.json`; API section bullet (below); one Verification bullet for `tests/api/openapi_test.php` (`php tests/run.php openapi`).
- `README.md` — modify: one link under "Architecture and rules": `- [OpenAPI description](docs/openapi.json): the JSON API (derived from the endpoint specs; not served).`
- `docs/risks-and-open-questions.md` — modify: mismatch bullets (or the "none" line).
- `CONSTRAINTS.md` — modify: one rule (below).
- `feature_list.json` (only this entry: `in_progress` at start, `passing` + evidence at the end) and `PROGRESS.md` (append only this feature's section).
- Nothing under `public/`, `src/`, `db/`, other specs or other tests.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. New API bullet: `docs/openapi.json` is an OpenAPI 3.1 description derived by hand from `docs/specs/api-*.md` (specs are authoritative; disagreements go to `docs/risks-and-open-questions.md`), JSON only, documentation only and **not served**; `tests/api/openapi_test.php` keeps its paths equal to the `routes.php` keys and checks security, the shared error schema and `$ref`s, but not request/response contents.
- `CONSTRAINTS.md`: **update, one rule.** The test only guards the path set, so a changed request field, response key or error code would drift without any signal, and the planned skill is a follow-up. Rule: **MUST** update `docs/openapi.json` in the same change as any endpoint add, rename or removal in `src/Api/routes.php`, or any change to an endpoint's request body, response body, status or error codes (the endpoint spec first, then the description derived from it). *Reason: the description is derived from the specs and only its path set is enforced by `tests/api/openapi_test.php`.*
- `AGENTS.md`: not needed (workflow unchanged; no new startup step). `docs/technical-discovery.md`: not needed.
- `docs/risks-and-open-questions.md`: update (mismatches or "none").

## Implementation Plan

1. Create the DB if missing and run `./init.sh` for a baseline.
2. Write `docs/openapi.json` from the specs, operation by operation (components first).
3. Write `tests/api/openapi_test.php`; run `php tests/run.php openapi`.
4. Do the spec-vs-code comparison; record mismatches; negative checks; docs; state files.

## Implementation Tasks

- [ ] Set this feature `in_progress` in `feature_list.json`.
- [ ] `docs/openapi.json` with 15 paths, components, servers, tags, security as above.
- [ ] `tests/api/openapi_test.php` with the helpers and the tests listed.
- [ ] Compare each `docs/specs/api-*.md` with its operation and with the code; list every difference.
- [ ] Risks entries, ARCHITECTURE, README, CONSTRAINTS edits (Edit tool only).
- [ ] Negative checks and evidence; set `passing`; append the PROGRESS section.

## Verification Plan

- Database once: `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf -e "CREATE DATABASE IF NOT EXISTS hm_api_openapi_spec CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"`; `config/config.php` `db.name` must be `hm_api_openapi_spec`. Never print `config/config.php`. The new test uses no database; the DB is needed only for the other live tests of the gate.
- `php tests/run.php openapi` -> all pass, no SKIP. `php tests/run.php api` -> 0 failures (existing 502 tests unchanged and green; none needs editing).
- `./init.sh` run plainly (Git Bash, repo root) -> gate passed, 0 failures, exit 0, no long-running process, no `php.exe` left.
- Temporary negative checks (each reverted, recorded with the failing test and message): (1) a fake route key added to a copy of the route list and (2) a path removed from a copy of the document: both are permanent in-file negative tests that must fail the sync check naming the key (`src/Api/routes.php` is never edited); (3) temporarily delete the `/get-users` path from the real `docs/openapi.json`: the real sync test fails naming `get-users`; the file is untracked until committed, so take a scratchpad copy first and restore from it; (4) temporarily change one 4xx to an inline schema and one `$ref` to a missing component: the shape/refs tests fail; revert. `git diff --stat` after reverting shows only the intended files.
- No browser, no dev server, no live LLM call, no response-shape test. Spec review: the validator compares every `docs/specs/api-*.md` with its operation and **reports every difference** (verification item), then checks each is fixed or recorded.
- Evidence: `php tests/run.php openapi` and `./init.sh` summary lines; the OpenAPI version chosen and why; the negative-check results; the count of recorded mismatches (or "none beyond the Known Mismatch"); `git status` showing no `config/config.php`, no token or password in `docs/openapi.json`.

## Evidence To Capture

See Verification Plan. State rules: edit only this feature's `feature_list.json` entry and append only this feature's `PROGRESS.md` section; do not commit or push.

## Validator Checklist

- [ ] Scope: only the files under Expected File Changes changed; nothing under `public/`, `src/`, `db/`, other specs or tests; no handler/spec/test edited to align with the description.
- [ ] Review (required): each of the 14 `docs/specs/api-*.md` endpoint specs compared with its operation (request keys/types/limits, success body, every status and code); every difference reported, and either fixed in `openapi.json` or recorded in `docs/risks-and-open-questions.md` with endpoint, spec statement, code behaviour and `file:line`.
- [ ] 15 paths = route keys; one `post` each; bearer on all but `/login` (`security: []`); 401 documented; one shared `Error` schema for every 4xx/5xx; all `$ref`s resolve; OpenAPI 3.1.x; no `nullable`; unique `operationId` = route key.
- [ ] File format as decided (LF, 2-space, trailing newline, unescaped UTF-8); no real or secret-looking value in examples.
- [ ] Test is connection-free, auto-discovered, ran in `./init.sh`; negative checks recorded and reverted.
- [ ] ARCHITECTURE.md, README.md, CONSTRAINTS.md, risks doc updated with the original line endings kept; `feature_list.json` / `PROGRESS.md` updated only for this feature.
- [ ] No viewer, no served copy, no dependency, no follow-up skill added.

## Open Questions

- **Known Mismatch** (`is_closed` / `lifecycle`): amend `api-get-work-orders` / `api-get-work-order` specs or keep the description narrower. Not blocking; default is to follow the `api-*.md` specs and record it.
- Defaults taken (reversible): file named `docs/openapi.json` with `info.version` 1.0.0; LF endings; router 404 documented only in `info.description`; one CONSTRAINTS rule added.
