# Feature Implementation Spec: Read tools shared by AI Prefill and the MCP server

## Source Feature

- `id`: mcp-read-tools
- `area`: mcp
- `depends_on`: mcp-server-handshake, api-location-catalog, api-typology-catalog, api-get-users (all `accepted`)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`; ADR `docs/adr/0002-in-process-read-tools-shared-with-mcp.md` incl. its 2026-12-03 amendment
- Worktree: branch `feature/mcp-read-tools`, base `poc-mvp`; database `hm_mcp_read_tools`; dev-server port 8116 (only if a manual HTTP check is needed; this feature adds no endpoint)

## Goal

`src/Tools/` gets a `ToolRegistry` with exactly three read-only tools, `list_locations`, `list_typologies` and `list_assignable_users`, built on the existing `App\Catalog` classes (no new SQL outside `src/Catalog/`). Each tool declares whether AI Prefill gets it (all three do). The registry plugs into `App\Mcp\Server` through the `App\Mcp\ToolProvider` seam: `tools/list` returns the three definitions with `annotations.readOnlyHint: true`, and a new `tools/call` runs them, reporting tool failures as a result with `isError: true` (ADR 0002 sections 2-5 and 7). The feature also closes the `mcp-server-handshake` validator note: the `src/Mcp/` no-I/O scan becomes recursive and covers `fopen` / `file_get_contents`.

## Non-Goals

- No work-order tools (`list_work_orders`, `get_work_order`: `mcp-work-order-tools`), no write tool of any kind.
- No agent loop, LLM call or Messages-API `tools` array (`ai-agent-loop`); this feature only provides `ToolRegistry::prefillTools()` and `call()` for it.
- No anonymization filter (open question; `ToolRegistry::call()` stays the single place for it).
- No change to the behavior of any API endpoint, `LocationCatalog`, `UserCatalog`, or the existing `TypologyCatalog` methods; no change to `src/Api/`, `public/`, `db/`, `init.sh`, `config/`.
- No `outputSchema`, resources, prompts, pagination, `listChanged` notifications, HTTP transport, MCP key or `SELECT`-only DB user.
- The implementer MUST NOT run `claude mcp add`, edit Claude Code / Claude Desktop settings, or touch `.claude/` / `.agents/`. The real-client check is a post-merge step (see Verification Plan).

## Job Story

When an MCP client or, later, AI Prefill needs hotel catalog data to ground a work order,
I want to call read-only tools that return exactly the catalog fields the API returns,
so the model picks real ids for location, typology and assignee without any path that can change data.

## Users And Permissions

- MCP clients (Claude Code, Claude Desktop, tests): whoever starts `php mcp/server.php`; no key (ADR 0002 section 6). Read-only.
- AI Prefill (future, in-process): only tools flagged for prefill, via `ToolRegistry::prefillTools()` / `call()`.

## Contract (load-bearing)

**`App\Tools\Tool`** (final, readonly): `name`, `description` (English, non-empty, says what is returned and that ids are the values to use), `inputSchema` (array; empty objects as `stdClass` so `"properties":{}` encodes as an object), `bool forPrefill`, `Closure handler(array $arguments): array` (returns the payload object; throws `ToolArgumentException` with a safe message for bad arguments).

**`App\Tools\ToolRegistry`** (implements `App\Mcp\ToolProvider`; no I/O, no SQL, no static state):

- `static catalog(Closure(): PDO $connect): self` builds `LocationCatalog`, `TypologyCatalog`, `UserCatalog` with that closure and registers exactly, in this order, `list_locations`, `list_typologies`, `list_assignable_users`. `static fromDefaultConfig(): self` = `catalog()` with a closure that calls `Config::loadDefault()` and `Connection::fromConfig($config['db'] ?? [])` only when a tool runs. Building the registry or calling `listTools()` loads no config and opens no connection. The constructor is private (the tool list cannot be extended at runtime).
- `tools(): list<Tool>`; `prefillTools(): list<Tool>` (those with `forPrefill`; today all three).
- `call(string $name, array $arguments): ToolResult` - unknown name throws `UnknownToolException`; `ToolArgumentException` becomes `ToolResult::error($message)`; any other throwable (config missing, PDO) propagates unchanged. Every result passes through here (future anonymization point; leave a one-line comment).
- `listTools()`: per tool `{"name","description","inputSchema","annotations":{"readOnlyHint":true}}` (exactly these keys and exactly that annotations object).
- `callTool(string $name, array $arguments): ?array` (new `ToolProvider` method): `null` for an unknown name, else `['isError' => false, 'data' => <payload>]` or `['isError' => true, 'message' => <string>]`; unexpected throwables propagate.
- `ToolResult` (final, readonly): `isError`, `data` (payload array, `[]` on error), `message` (`''` on success); `ok()` / `error()` factories.

**Tools** (defined in `src/Tools/CatalogTools.php`; all `forPrefill: true`; `additionalProperties: false` in every schema):

| Tool | inputSchema | Payload (ids are JSON integers, `ORDER BY id`) |
| --- | --- | --- |
| `list_locations` | `{"type":"object","properties":{},"additionalProperties":false}` | `{"locations": LocationCatalog::locations()}` (items `id`, `name`, `location_type {id, name}`) |
| `list_typologies` | `level` `{"type":"integer","enum":[1,2,3]}`, `parent_id` `{"type":"integer","minimum":1}`, `required: ["level"]` | `{"typologies": [...]}`, see below |
| `list_assignable_users` | as `list_locations` | `{"users": UserCatalog::assignableUsers()}` (items `id`, `first_name`, `last_names`) |

`list_typologies` mapping: level 1 → `level1Typologies()` (`id`, `name`); level 2 + `parent_id` → `level2Typologies(parent_id)`; level 3 + `parent_id` → `level3Typologies(parent_id)` (unchanged API item shapes); level 2 without parent → new `TypologyCatalog::allLevel2Typologies()` items `id, name, level1_typology_id, level1_typology_name`; level 3 without parent → new `allLevel3Typologies()` items `id, name, level2_typology_id, level2_typology_name, level1_typology_id, level1_typology_name, default_priority {code, name}` (key order as listed: the parent-filtered shape plus the names). A well-formed unknown or childless parent gives `{"typologies":[]}`. New queries: explicit columns, `JOIN level1_typologies` / `level2_typologies` / `priorities`, `ORDER BY t2.id` / `ORDER BY t3.id`, no priority literals, no `alias.*` (the existing `src/Catalog/` scan and Scenario 8 of `typology_catalog_test.php` must still pass unmodified).

**Argument errors** (checked in this order; exact messages; values are never echoed): any key on a no-argument tool → `This tool takes no arguments.`; unknown key on `list_typologies` → `Unknown argument. Allowed arguments: level, parent_id.`; `level` missing or not a JSON integer in 1-3 (`"3"`, `3.0`, `true`, `null`, `0`, `4` all fail) → `"level" is required and must be the integer 1, 2 or 3.`; `parent_id` present but not a JSON integer >= 1 (incl. `null`) → `"parent_id" must be an integer >= 1. Omit it to list every item of the level.`; level 1 with `parent_id` → `Level 1 typologies have no parent. Omit "parent_id".` Integer array keys (from `{"1":...}`) count as unknown keys.

**`Server` `tools/call`** (`App\Mcp\Server`, added to the dispatch table; stateless like the others):

- `params` missing or not an object, `name` missing / not a non-empty string, or `arguments` present but not a JSON object → `-32602` `Invalid params`. Absent `arguments` = `[]`. `arguments` is converted shallowly (`get_object_vars`); `_meta` is ignored.
- No provider, or `callTool()` returns `null` (unknown tool) → `-32602` `Invalid params` (ADR section 4; fixed message as for every other error).
- Success → `{"content":[{"type":"text","text":<payload JSON, same flags as the server>}],"structuredContent":<payload>,"isError":false}`.
- `isError` result → `{"content":[{"type":"text","text":<message>}],"isError":true}`.
- A throwable from `callTool()` → `isError: true` with the fixed text `Tool execution failed.` (no details) and one `$log` line `MCP tools/call <tool name>: <Class>: <message> at <file>:<line>` (the name is a registered one). Throwables elsewhere keep rule 9 (`-32603`).

**Transport:** `mcp/server.php` passes `App\Tools\ToolRegistry::fromDefaultConfig()` instead of `null`; nothing else changes (config stays script-relative via `APP_ROOT`).

## Acceptance Scenarios

### Scenario 1: Tool list is pinned and read-only
Given `ToolRegistry::catalog()` (or `fromDefaultConfig()`)
When `listTools()` / `tools/list` runs
Then the names are exactly `list_locations`, `list_typologies`, `list_assignable_users` in that order, each has `annotations` `{"readOnlyHint":true}`, `additionalProperties:false`, the raw JSON contains `"properties":{}` for the two no-argument tools, `list_typologies` requires `level`; `prefillTools()` returns all three; and in a fresh PHP process neither `App\Config` nor `App\Db\Connection` is loaded afterwards.

### Scenario 2: Tool results equal the catalog classes on test-owned fixture data
Given a freshly applied schema plus the fixture below (not the seed)
When each tool runs through `ToolRegistry::call()` and through `Server` `tools/call`
Then the payloads equal the expected fixture arrays and the matching `LocationCatalog` / `TypologyCatalog` / `UserCatalog` results, `structuredContent` equals the decoded `text`, and table row counts are unchanged.

### Scenario 3: `list_typologies` without `parent_id`
Given the fixture
When `level: 3` is called with no `parent_id`
Then every fixture L3 row is returned (4 items, ids 12, 20, 25, 30) with its L2 and L1 ids and names and `default_priority {code, name}` from the JOIN; `level: 2` returns all 3 fixture L2 rows with L1 names; `level: 1` returns both L1 rows. This is the fixture equivalent of the feature-list check "22 items with L1/L2 names", which is seed data (3/10/22 typologies, `docs/seed-data.md`); the 22 is observed in the seed smoke below, not in automated tests.

### Scenario 4: Bad arguments are tool errors, not protocol errors
When `tools/call` gets each argument error case of the contract
Then the response is a `result` with `isError: true` and the exact message; no DB connection is opened (connect closure counter stays 0).

### Scenario 5: Protocol errors and failures
When `tools/call` has no params / `name` 5 / `arguments` `[]` / unknown name `nope` (also with no provider)
Then `-32602`. When the connect closure throws `RuntimeException`, `ToolRegistry::call()` rethrows it and `tools/call` answers `isError: true` `Tool execution failed.` with exactly one log line and no exception text in the response.

### Scenario 6: Over stdio, from another directory
Given the fixture in `hm_mcp_read_tools`
When `tests/mcp/stdio_test.php` starts `mcp/server.php` from `sys_get_temp_dir()` and sends `initialize`, `tools/list`, `tools/call` `list_typologies {"level":3}`, `list_assignable_users`, `list_typologies {"level":"3"}` and `tools/call` `nope`
Then it gets the three definitions, the fixture payloads, an `isError` result, a `-32602`, only JSON-RPC lines, empty stderr, exit 0 on EOF; no fixture username or `$2y$` appears in any line.

### Scenario 7: Read-only and no-I/O scans
Then no file under `src/Tools/`, `src/Mcp/` or `mcp/` matches `/\b(INSERT|UPDATE|DELETE|REPLACE|DROP|ALTER|TRUNCATE|CREATE)\b/i` (so these words must not appear even in comments or descriptions); `src/Tools/` contains no `SELECT`, `->query(` or `->prepare(`; and the no-I/O scan walks `src/Mcp/` and `src/Tools/` recursively and also forbids `fopen`, `file_get_contents`, `readfile`, `fread`, `fgets`, `var_dump`, `print_r`.

### Scenario 8: Existing endpoints unchanged
Then `tests/api/typology_catalog_test.php`, `location_catalog_test.php` and `user_catalog_test.php` pass without modification.

**Fixture** (inserted with explicit ids after the schema; out of order on purpose): location types 5 `Tipo B`, 2 `Tipo A`; locations 9 `Sala Z` (2), 3 `Cuarto 1` (5), 4 `Almacén Ñ` (2); L1 7 `Zeta`, 2 `Alfa`; L2 11 `Eléctrica` (L1 7), 4 `Fontanería` (L1 2), 6 `Vacía` (L1 2, childless); L3 30 `Fuga` (L2 4, priority 3), 12 `Corto` (L2 11, 1), 20 `Goteo` (L2 4, 2), 25 `Chispa` (L2 11, 3); users 8 `Zoe` / `""`, 3 `Íñigo` / `Pérez Ruiz` with random usernames and `password_hash` of random passwords (secrets only checked with `!str_contains`, never `assert_same`). The implementer may add rows but must keep these cases.

## Repository Research

### Files Inspected

- `src/Mcp/Server.php`, `src/Mcp/ToolProvider.php`, `mcp/server.php` - dispatch table, rule order, logger, seam comment "may extend it for tools/call".
- `src/Catalog/{Location,Typology,User}Catalog.php`, `src/Db/Connection.php`, `src/Config.php`, `src/bootstrap.php` - lazy `Closure(): PDO`, `fromConfig()`, shapes.
- `tests/mcp/server_test.php` (non-recursive scan; anonymous `ToolProvider`s; `tools/call` expected `-32601`), `tests/mcp/stdio_test.php` (expects `{"tools":[]}`), `tests/lib/{db,stdio_child,assert}.php`, `tests/api/{location,typology,user}_catalog_test.php` (src/Catalog scan, Scenario 8 pins).
- `db/schema.sql` (typology/user tables, unique keys), `docs/seed-data.md` (3/10/22), ADR 0002, `ARCHITECTURE.md`, `CONSTRAINTS.md`, `PROGRESS.md`, `feature_list.json`, `docs/risks-and-open-questions.md`, `docs/technical-discovery.md`, `CONTEXT.md`, `docs/specs/mcp-server-handshake.md`.

### Existing Patterns To Follow

- Catalog classes: lazy connect closure, explicit columns, int casts, no I/O. Live tests: `test_db_skip_reason()` guard with one `SKIP` line, `test_db_apply_sql_file()` for the schema, the last live test re-applies the schema. Fresh-process class-loading checks (array-form `proc_open`) as in `typology_catalog_test.php`. stdio tests via `tests/lib/stdio_child.php` only.

### Current Gaps

- `src/Tools/` does not exist; `ToolProvider` has only `listTools()`; `tools/call` is `-32601`; `TypologyCatalog` has no parent-less methods.
- Changing `ToolProvider` breaks the four anonymous providers in `server_test.php` (add `callTool()` returning `null`), and the `tools/call` → `-32601` line becomes `-32602`.

## Technical Approach

Bottom-up: two new read-only `TypologyCatalog` methods; the neutral `Tool`/`ToolResult`/exceptions and `CatalogTools`; `ToolRegistry` with its MCP adapter methods; then `Server` `tools/call` and the one-line transport change. Argument validation is hand-written per tool (no JSON Schema engine). Decision recorded here: `ToolRegistry` implements the `App\Mcp` interface (as `ARCHITECTURE.md` already states), while `Tool` stays protocol-neutral so `ai-agent-loop` can map `inputSchema` to `input_schema`. Payloads reuse the API item shapes, which are a superset of the ADR 0002 table (type id and priority name included).

## Expected File Changes

- `src/Tools/Tool.php`, `ToolResult.php`, `ToolRegistry.php`, `CatalogTools.php`, `ToolArgumentException.php`, `UnknownToolException.php` - create (an argument-helper class is optional).
- `src/Catalog/TypologyCatalog.php` - modify: add `allLevel2Typologies()`, `allLevel3Typologies()`; existing methods byte-identical.
- `src/Mcp/ToolProvider.php` - modify: add `callTool()`. `src/Mcp/Server.php` - modify: `tools/call`.
- `mcp/server.php` - modify: pass `ToolRegistry::fromDefaultConfig()`.
- `tests/tools/tool_registry_test.php` - create (connection-free + live). `tests/mcp/server_test.php`, `tests/mcp/stdio_test.php` - modify as above.
- Docs listed below; `feature_list.json` (this entry only: status, evidence, notes) and `PROGRESS.md` (append).

## Visual Design Impact

- UI involved: no. Design source: not applicable.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update - layout (`src/Tools/`, `ToolProvider`), MCP Server (`tools/call`, error mapping, lazy config/DB), new "Read tools" section, Verification (new tests).
- `CONSTRAINTS.md`: update - the no-I/O rule covers `src/Tools/` too (recursive scan incl. `fopen`/`file_get_contents`); `src/Tools/` holds no SQL; tool failures are `isError` results without details.
- `AGENTS.md`: not needed (workflow unchanged).
- `docs/risks-and-open-questions.md`: update "Hand-written MCP server" - `tools/call` implemented; real-client check pending post-merge.
- ADR 0002, `docs/technical-discovery.md`, `CONTEXT.md`: not needed (behavior matches them).

## Implementation Plan

1. Create `hm_mcp_read_tools` if missing; run `./init.sh` for a green baseline.
2. Add the two `TypologyCatalog` methods; tests for them in `tests/tools/tool_registry_test.php`.
3. Add `src/Tools/` classes and `CatalogTools`; registry tests (connection-free, then live).
4. Extend `ToolProvider`, add `tools/call` to `Server`, update `server_test.php` (fake providers, `-32602`, new scenarios, recursive scan).
5. Wire `mcp/server.php`; update `stdio_test.php` (tools/list now 3 tools; live stdio scenario guarded by the skip reason).
6. Write-statement scan, negative checks, seed smoke, docs, `feature_list.json`, `PROGRESS.md`.

## Implementation Tasks

- [ ] `allLevel2Typologies()` / `allLevel3Typologies()` with the pinned shapes and queries.
- [ ] `Tool`, `ToolResult`, exceptions, `CatalogTools` (three tools, exact schemas and messages), `ToolRegistry` (`catalog`, `fromDefaultConfig`, `tools`, `prefillTools`, `call`, `listTools`, `callTool`).
- [ ] `ToolProvider::callTool()`; `Server` `tools/call` per the contract.
- [ ] `mcp/server.php` uses `ToolRegistry::fromDefaultConfig()`.
- [ ] Tests for Scenarios 1-7; existing api tests untouched (Scenario 8).
- [ ] Docs, evidence, `PROGRESS.md`.

## Verification Plan

- Read `db.name` only through PHP (e.g. `php -r` printing `db.name`); never `cat`/`grep`/`head`/`tail` `config/config.php`. Create the DB once: `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf -e "CREATE DATABASE IF NOT EXISTS hm_mcp_read_tools CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"`. Touch no other database.
- `./init.sh` → exit 0, `0 errors`, `N tests, 0 failures`, no `SKIP` line. Also `php tests/run.php tools`, `php tests/run.php mcp`, `php tests/run.php typology_catalog`, `php tests/run.php api` → 0 failures.
- Negative checks (temporary, reverted, sha256 identical before/after), each must FAIL a test: a fourth tool `delete_work_order` registered; `readOnlyHint` false; `forPrefill` false on one tool; `"properties" => []`; `UPDATE` in a comment of `src/Tools/ToolRegistry.php`; a `SELECT` query inside `CatalogTools.php`; a file `src/Mcp/Sub/Probe.php` containing `fopen(` (proves recursion; delete it); `level` accepting `"3"`; argument errors returned as `-32602`; a callTool throwable answered `-32603`; `allLevel3Typologies` ordered by name; `fromDefaultConfig()` loading config eagerly.
- Seed smoke (manual, no passwords needed): apply `db/schema.sql` then `db/seed.sql` directly with `mysql.exe` to `hm_mcp_read_tools`; from `%TEMP%` run `php <repo>/mcp/server.php < <scratch>/requests.jsonl > <scratch>/out.jsonl 2> <scratch>/err.txt` with `initialize`, `tools/list`, `list_typologies {"level":3}`, `list_locations`, `list_assignable_users`. Expect 22 L3 items each with L1/L2 names, 67 locations, 4 users without usernames, empty stderr, exit 0. Re-apply `db/schema.sql` afterwards. Record counts only.
- No HTTP surface: tests' dev servers choose free ports; any manual HTTP regression check uses `php -S 127.0.0.1:8116 -t public` and stops it afterwards.
- `tasklist /FI "IMAGENAME eq php.exe"`: no php.exe started by this session remains.
- E2E: no persistent E2E harness; the stdio CLI test is the end-to-end path.
- **Post-merge, not blocking acceptance:** the orchestrator, with the user, registers the server in Claude Code (`claude mcp add hotel-maintenance -- C:/xampp/php/php.exe <repo>/mcp/server.php`) or Claude Desktop, lists the tools and runs one. The implementer records it as "pending post-merge" in the feature notes; if a client rejects the protocol version, that is a follow-up.

## Evidence To Capture

- `./init.sh` summary lines; per-filter test counts; each negative check and the failing test names; seed-smoke counts; `tasklist` result; statement that `config/config.php` and secrets were never printed. Record in this feature's `feature_list.json` entry and a `PROGRESS.md` section; status `passing` (validator sets `accepted`).

## Validator Checklist

- [ ] Exactly three tools, pinned order, `readOnlyHint: true`, all `forPrefill`; no write tool; constructor private.
- [ ] Tools call only `App\Catalog` methods; `src/Tools/` has no SQL; new `TypologyCatalog` methods are additive and existing api tests pass unmodified.
- [ ] `tools/call`: argument errors and runtime failures are `isError` results; bad params and unknown tools `-32602`; no exception details in responses.
- [ ] Tests use test-owned fixture data, not the seed; the 22-item seed check appears only as manual smoke evidence.
- [ ] Recursive no-I/O scan with `fopen` / `file_get_contents`; write-statement scan over `src/Tools/`, `src/Mcp/`, `mcp/`.
- [ ] Only `hm_mcp_read_tools` touched; no `claude mcp add`, no Claude settings, `.claude/` or `.agents/` changes; no secrets in the diff.
- [ ] Docs updated as listed; `feature_list.json` changes limited to this entry; `PROGRESS.md` append-only; Claude-client check recorded as pending post-merge.
