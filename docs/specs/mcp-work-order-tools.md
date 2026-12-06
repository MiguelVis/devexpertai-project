# Feature Implementation Spec: Work-order read tools for MCP clients

## Source Feature

- `id`: mcp-work-order-tools
- `area`: mcp
- `depends_on`: mcp-read-tools, api-get-work-orders, api-get-work-order (all `accepted`)
- `status`: not_started (at first planning); `accepted` 2026-12-06, then set back to `in_progress` by the orchestrator for the repair round below
- `source`: `feature_list.json`; ADR `docs/adr/0002-in-process-read-tools-shared-with-mcp.md` and its 2026-12-03 amendment; user decisions 2026-12-06 (repair)
- Worktree: branch `feature/mcp-work-order-tools`, base `poc-mvp`; database `hm_mcp_work_order_tools`; no HTTP endpoint, no dev server, no LLM call

> **Repair round 2026-12-06.** Everything below the next section describes the accepted implementation and stays in force, except where a line is marked "(Repair 2026-12-06)". The section "Repair 2026-12-06" is the contract for this round; where it and older text disagree, the Repair section wins.

## Repair 2026-12-06

### User decisions (2026-12-06)

1. Add one more read-only tool, `list_location_types` (no input; returns `id` and `name` of every location type), registered in `ToolRegistry` with `readOnlyHint`. **MCP clients only**: `prefillTools()` stays exactly the three catalog tools. It reuses `LocationCatalog::locationTypes()` unchanged (the query of `get-location-types`).
2. The `list_work_orders` filter stays `location_type_id` (integer); its description points clients to `list_location_types`. This closes the first open question at the end of this spec.
3. Docs that name the tools or the old `location_type` filter are brought in line: ADR 0002 amendment, `docs/technical-discovery.md`, `CONTEXT.md`, `ARCHITECTURE.md`, and this feature's `feature_list.json` entry text.

### Scope of the round

In: `list_location_types`, its registration, the two description tweaks on `list_work_orders`, tests, docs, evidence. Out (unchanged): `LocationCatalog` (no edit at all), `WorkOrderCatalog`, `WorkOrderListCriteria`, every `list_work_orders` / `get_work_order` argument, schema, message and payload, `ToolRegistry::catalog()`, `CatalogTools::tools()`, `src/Prefill/`, `src/Api/`, `public/`, `db/`, `config/`, `init.sh`. No new endpoint, no name-based location-type filter, no LLM call.

### Contract: `list_location_types`

- **Where.** `src/Tools/CatalogTools.php` gets a new `public static function mcpOnlyTools(LocationCatalog $locations): array` (`list<Tool>`) returning exactly one `Tool`: `list_location_types`, `forPrefill: false`. It reuses the class's private `noArgumentsSchema()` / `requireNoArguments()` and `NO_ARGUMENTS`. `CatalogTools::tools()` is not touched (three tools, all `forPrefill`). Update the class docblock ("tools() gives the three prefill catalog tools; mcpOnlyTools() gives list_location_types, for MCP clients only").
- **Registry.** `ToolRegistry::all()` builds one `LocationCatalog($connect)` and registers, in this order: `list_locations`, `list_typologies`, `list_assignable_users` (`CatalogTools::tools()`), `list_location_types` (`CatalogTools::mcpOnlyTools()`, same `LocationCatalog` instance), `list_work_orders`, `get_work_order` (`WorkOrderTools::tools()`). So `all()` / `fromDefaultConfig()` / `tools/list` = **exactly six tools**, all with `annotations` `{"readOnlyHint":true}` (already added by `listTools()` for every tool); `prefillTools()` = the first three, unchanged; `catalog()` unchanged (three). Building, `listTools()` and `tools/list` still load no config and open no connection. Update the `ToolRegistry` class and `all()` docblocks (six tools; prefill gets three).
- **Input schema:** `{"type":"object","properties":{},"additionalProperties":false}` (`properties` as `stdClass`, encodes `{}`), same as `list_locations`.
- **Arguments:** absent or `{}` → success. Any key (integer keys included) → `isError` `This tool takes no arguments.` (`CatalogTools::NO_ARGUMENTS`), no connection.
- **Payload:** `{"location_types": LocationCatalog::locationTypes()}`: items exactly `{"id": int, "name": string}`, ordered by id, names as stored. Empty table → `{"location_types":[]}` (a JSON array).
- **Description** (English; must contain `id`, `location_type_id` and `list_work_orders`; none of the keyword-scan words, so no "create"/"update"): `Lists every location type (for example rooms, common areas or the hotel itself), ordered by id. Returns {"location_types":[{"id","name"}]}. Use a location type "id" as the "location_type_id" filter of list_work_orders; never invent ids.` Minor wording changes are fine if the needles and the scan hold.
- **`list_work_orders` tweaks** (`src/Tools/WorkOrderTools.php`, descriptions only): the `location_type_id` property description becomes `Only work orders at locations of this type (id from list_location_types).`; the tool description names `list_location_types` as the source of `location_type_id` (e.g. "Take location_type_id from list_location_types, and the location_id, level1/level2/level3_typology_id, assignee_user_id and creator_user_id values from the "id" fields of list_locations, list_typologies and list_assignable_users; never invent ids."). Argument name, schema (descriptions stripped), validation and messages are unchanged; the pinned schema test must pass unedited.
- **AI Prefill:** never offered; a stub-provider request for `list_location_types` gets the agent's fixed `Unknown tool. Use one of: list_locations, list_typologies, list_assignable_users.` result with no connection.

### Repair acceptance scenarios

- **R1 Listing (connection-free).** `ToolRegistry::all()` and `fromDefaultConfig()`: `listTools()` names = `['list_locations','list_typologies','list_assignable_users','list_location_types','list_work_orders','get_work_order']`, each `annotations` `{"readOnlyHint":true}`; `list_location_types` schema JSON equals `{"type":"object","properties":{},"additionalProperties":false}`; its description contains `id`, `location_type_id`, `list_work_orders`; the `list_work_orders` description and its `location_type_id` property description contain `list_location_types`. Fresh process (`tests/tools/tool_registry_test.php`): `fromDefaultConfig()` + `tools/list` give the six names and load neither `App\Config` nor `App\Db\Connection`. Connect counter 0.
- **R2 Not for prefill.** `prefillTools()` names = the three catalog tools (from `all()` and `fromDefaultConfig()`); `list_location_types` has `forPrefill` false; `catalog()` and `CatalogTools::tools()` are still the three prefill tools. `PrefillAgent` on `ToolRegistry::all()` with a stub provider requesting `list_location_types` (plus the existing `list_work_orders` / `get_work_order` requests): every request offers only the three catalog tools, `list_location_types` gets the fixed Unknown tool result, connect counter 0; the system prompt does not contain `list_location_types`.
- **R3 Argument errors.** `{"x":1}`, `{"1":true}`, `{"location_type_id":1}`, `{"limit":5}` → via `call()` and `tools/call`: `isError` `This tool takes no arguments.`, connect counter 0. `tools/call` with no `arguments` key and with `{}` both succeed (live).
- **R4 Fixture data (live).** After `tool_fixture_apply()` (+ `tool_fixture_work_orders()` for the leak check): `list_location_types` → `{"location_types":[{"id":2,"name":"Tipo A"},{"id":5,"name":"Tipo B"}]}` (ordered by id although inserted 5 then 2), equal to `LocationCatalog::locationTypes()`, via `call()` and `tools/call` (`structuredContent` = decoded `text`, nothing logged). Raw response contains none of the fixture usernames, hashes, token hash, `$2y$`, `username`, `password`, `"token`. Row counts of every table unchanged. Empty table (schema only) → raw contains `"location_types":[]`.
- **R5 Seed data (live).** Apply `db/schema.sql` then `db/seed.sql` (with `test_db_apply_sql_file`; no `db/seed.php`, no passwords): `list_location_types` → exactly `[{"id":1,"name":"Habitación"},{"id":2,"name":"Zona común"},{"id":3,"name":"Establecimiento"}]` (the `db/seed.sql` rows, `docs/seed-data.md`), equal to `locationTypes()`; raw response contains no seed username (read from `users` and checked with `assert_true(!str_contains(...))`, never `assert_same`) and no `username` / `password` / `token` key. Seed + `list_work_orders {"location_type_id":1}` → success, `total` 0 (seed has no work orders). The test re-applies `db/schema.sql` at the end.
- **R6 Over stdio.** `tests/mcp/stdio_test.php`: handshake and live `tools/list` = the six names, all `readOnlyHint`; the live part adds `tools/call list_location_types` without `arguments` → `structuredContent` = the fixture's two types; read one more line; still only JSON-RPC lines, empty stderr, no secret in any line.
- **R7 Read-only.** The `tool_registry_test.php` keyword scan over `src/Tools/` still passes (no write word in the new description or docblocks); no SQL in `src/Tools/`; `LocationCatalog.php` byte-identical to base `poc-mvp`.

### Repair file changes

- `src/Tools/CatalogTools.php` - modify: `mcpOnlyTools()`, docblock. `src/Tools/ToolRegistry.php` - modify: `all()` registers six, docblocks. `src/Tools/WorkOrderTools.php` - modify: two description strings only (and its class docblock if it says the registry has five tools).
- `tests/tools/location_types_tool_test.php` - create: R1, R3 (connection-free), R4, R5 (live, behind `test_db_skip_reason()`, last one re-applies the schema). Alternatively in `work_order_tools_test.php`; a new file is preferred.
- `tests/tools/work_order_tools_test.php` - modify: `$allNames` six, Scenario 5 titles "six", description needle `list_location_types` for `list_work_orders`, `location_type_id` property description contains `list_location_types`. Pinned stripped schema unchanged.
- `tests/tools/tool_registry_test.php` - modify only the fresh-process name list (six) and its comment. `catalog()` cases (three tools, "two no-argument tools") unchanged.
- `tests/mcp/stdio_test.php` - modify: names at both places (six), R6 call. `tests/prefill/prefill_agent_test.php` - modify: R2 request and system-prompt check. `tests/lib/tool_fixture.php` - optional: `location_types` key in `tool_fixture_expected()`.
- Docs (below), `feature_list.json` (this entry's text and evidence only), `PROGRESS.md` (new section for this feature only).

### Repair documentation updates (required)

- `docs/adr/0002-in-process-read-tools-shared-with-mcp.md`: in the 2026-12-03 amendment table, `location_type` → `location_type_id` (id from `list_location_types`); add a row `list_location_types` | none | id, name of every location type, ordered by id; add a short dated note "Repair 2026-12-06 (user decision): `list_location_types` added for MCP clients only; the location-type filter is the integer `location_type_id`"; the "MCP clients only" bullet: the three catalog tools are offered to prefill, `list_location_types` and the work-order tools are not. Status line unchanged (still Accepted).
- `docs/technical-discovery.md` (lines 44-45): the work-order bullet names the filter `location_type_id` and adds `list_location_types` (no input, MCP clients only).
- `CONTEXT.md` (Read Tool, line 53): data list includes location types; "the work-order tools and `list_location_types` are for MCP clients only". Canonical terms unchanged.
- `ARCHITECTURE.md`: layout `Tools/` line (CatalogTools also `list_location_types`, MCP clients only); `LocationCatalog` API bullet (line 134: drop "the future `list_locations` read tool"; `locationTypes()` is reused by `list_location_types`); `ToolRegistry` bullet (six tools, order, `mcp/server.php` lists six, agent gets six but offers three); Catalog-tools section: a `list_location_types` sub-bullet (schema, payload, MCP only); `list_work_orders` bullet: `location_type_id` "id from `list_location_types` (or `list_locations`' `location_type.id`)"; Verification: the new test file, "six tools".
- `CONSTRAINTS.md` rule 14: replace "(the catalog tools); the work-order tools are for MCP clients only" with "(the three catalog tools `list_locations`, `list_typologies`, `list_assignable_users`); `list_location_types` and the work-order tools are for MCP clients only". Wording only; needed so the rule does not read as if every catalog-like tool goes to prefill.
- `docs/risks-and-open-questions.md` (line 81): "five tools in total" → six, with `list_location_types` named; real-client check of `list_location_types` pending (orchestrator).
- `feature_list.json`, this entry only (status untouched by the implementer except the normal `passing`; keep every existing evidence line):
  - `title`: `Work-order and location-type read tools for MCP clients`
  - `user_visible_behavior`: three more read-only MCP-only tools; in the `list_work_orders` filter list `location_type` → `location_type_id`; add "list_location_types: no input; id and name of every location type, ordered by id (the values for location_type_id)"; "reuse the read-only query classes of get-work-orders / get-work-order / get-location-types".
  - `verification`: item 1 example → `priority HIGH + location_type_id of Habitación (from list_location_types) + open_only`; item 3 → `tools/list is exactly six tools, all with readOnlyHint, with code enums in list_work_orders' schema; the AI Prefill tool set is only the three catalog tools (no work-order tools, no list_location_types)`; new item `Test: list_location_types returns id and name of every location type, matching the seed data and the fixture; any argument is a tool error`; item 4 unchanged; manual item → `Claude Code or Claude Desktop lists and runs list_work_orders and list_location_types; recorded as evidence`.
  - `notes`: replace the example `location_type=Habitación` with `list_location_types, then list_work_orders(level3_typology_id, location_type_id, open_only)`; append `Repair 2026-12-06 (user decisions): list_location_types added (MCP clients only, reuses LocationCatalog::locationTypes()); the filter stays location_type_id.`
- `AGENTS.md`, `DESIGN.md`, `docs/domain-model.md`: not needed.

### Repair implementation tasks

- [ ] Baseline: read `db.name` only through PHP (Implementation Plan step 1); `./init.sh` green on `hm_mcp_work_order_tools` before editing; record the test count.
- [ ] `CatalogTools::mcpOnlyTools()`; `ToolRegistry::all()` six tools; docblocks.
- [ ] The two `list_work_orders` description strings.
- [ ] New test file (R1, R3-R5); updates to the four existing test files (R1, R2, R6).
- [ ] Negative checks; optional seed smoke; docs; `feature_list.json` entry text + evidence; `PROGRESS.md` section "mcp-work-order-tools (repair round, implementer, 2026-12-06)".

### Repair verification

- `./init.sh` → exit 0, `0 errors`, `N tests, 0 failures` with N > 326, no `SKIP` line. Also `php tests/run.php tools`, `mcp`, `prefill`, `work_order` → 0 failures. Only `hm_mcp_work_order_tools`.
- Negative checks (temporary, reverted, sha256 identical before/after; record failing test names), each must FAIL a test: `list_location_types` with `forPrefill` true; `list_location_types` missing from `all()`; `list_location_types` added to `CatalogTools::tools()` (so to `catalog()`); handler returning `locations()` instead of `locationTypes()`; handler ignoring arguments; the word `create` in its description; `list_location_types` registered after `get_work_order`; the `list_work_orders` description no longer naming `list_location_types`.
- Optional seed smoke (as in the Verification Plan below, adding `tools/call list_location_types`): 6 tools; 3 location types; record counts and names of location types only.
- `tasklist /FI "IMAGENAME eq php.exe"`: nothing left by this session. No dev server, no LLM call.
- **Manual "Claude Code lists and runs `list_location_types`": PENDING for the orchestrator** (needs the `claude` CLI). The implementer records it as pending, never as done.
- Secrets: never read `config/config.php` with `cat`/`grep`/`head`/`tail`; never print a password, hash or token.

### Repair evidence

Append (never edit or remove) lines in this entry's `evidence`, prefixed `2026-12-06 repair implementer:`: `./init.sh` summary and baseline count; per-scenario results R1-R7 (six names, fixture and seed `list_location_types` payloads, prefill exclusion); each negative check with failing tests; seed smoke counts (if run); `tasklist`; secrets statement; `PENDING (orchestrator): Manual 'Claude Code lists and runs list_location_types' - needs the claude CLI. Not done.` Keep every earlier line, including the orchestrator's Claude Code check of 2026-12-06. Status `passing`; the validator sets `accepted`.

### Repair validator checklist

- [ ] Exactly six tools in the pinned order from `all()` / `fromDefaultConfig()` / `tools/list` (in-process, fresh process, stdio), all `readOnlyHint: true`; `prefillTools()` = three catalog tools; `catalog()` / `CatalogTools::tools()` unchanged.
- [ ] `list_location_types` calls `LocationCatalog::locationTypes()`, which is byte-identical to `poc-mvp`; schema, no-argument error and payload as specified; fixture and seed results as in R4 / R5.
- [ ] `list_work_orders` behavior unchanged (only the two description strings); pinned stripped schema test unedited.
- [ ] Keyword scan, no-SQL check and leak checks pass; row counts unchanged.
- [ ] Docs updated as listed (ADR table and note, technical discovery, CONTEXT, ARCHITECTURE, CONSTRAINTS rule 14, risks); `feature_list.json` edits limited to this entry (text + appended evidence); `PROGRESS.md` edits limited to a new section for this feature; manual Claude Code check of `list_location_types` recorded as PENDING.
- [ ] No LLM call; no secrets in output or diff; no `.claude/` / `.agents/` edits.

## Goal

The MCP server lists and runs two more read-only tools, `list_work_orders` (all filters optional, ANDed, paginated, newest first, plus `total` / `has_more`) and `get_work_order` (one work order with its ordered status history). Both are registered in `App\Tools\ToolRegistry` with `readOnlyHint: true` and `forPrefill: false`, so `ToolRegistry::prefillTools()` still returns exactly the three catalog tools. Both read through `App\Catalog\WorkOrderCatalog`: `get_work_order` calls `workOrder()` unchanged; `list_work_orders` uses one new read-only, filtered, paginated method in the same class. The output of `workOrders()` (endpoint `get-work-orders`) does not change.

(Repair 2026-12-06) A third MCP-only tool, `list_location_types`, is added; see the Repair section.

## Non-Goals

- No write tool, no change to `src/WorkOrder/`, `src/Api/`, `public/`, `db/`, `config/`, `init.sh`, `src/Prefill/`, `src/AiPrefill/`.
- No change to `workOrders()` / `workOrder()` behavior or SQL text, nor to the endpoints `get-work-orders` / `get-work-order`.
- No free-text search, no multi-value filters (one status / one priority code per call), no "unassigned" filter, no sorting option, no cursor pagination, no `outputSchema`, no anonymization filter (open question stays open).
- Not offered to AI Prefill; no prompt change.
- The implementer MUST NOT run `claude mcp add`, edit Claude Code / Claude Desktop settings, or touch `.claude/` / `.agents/`.

## Job Story

When I ask Claude Code about the hotel's maintenance backlog (e.g. "open high-priority issues in rooms"),
I want the MCP server to filter and page work orders and show one in full,
so I get real data without any path that can change it.

## Users And Permissions

- MCP clients (Claude Code, Claude Desktop, tests): whoever starts `php mcp/server.php`; no key (ADR 0002 section 6). Read-only.
- AI Prefill: never sees these tools (`prefillTools()` excludes them; the agent answers a request for them with its fixed `Unknown tool...` result without calling the registry).

## Contract (load-bearing)

**Registry.** `ToolRegistry::catalog($connect)` stays exactly as today (three catalog tools; used by existing tests). New `ToolRegistry::all(Closure(): PDO $connect): self` registers, in order, `list_locations`, `list_typologies`, `list_assignable_users`, `list_work_orders`, `get_work_order` (one shared `$connect`). `fromDefaultConfig()` = `all()` with the existing lazy closure, so `mcp/server.php` and `PrefillAgent::fromDefaultConfig()` get all five, and `prefillTools()` returns only the first three. Building the registry, `listTools()` and `tools/list` still load no config and open no connection. (Repair 2026-12-06: `all()` now registers six tools, with `list_location_types` fourth; `prefillTools()` still the first three.)

**Tools** in new `src/Tools/WorkOrderTools.php` (`final`, static `tools(WorkOrderCatalog $catalog): list<Tool>`), both `forPrefill: false`, `additionalProperties: false`. Handlers only validate arguments and call `WorkOrderCatalog` (no SQL, no I/O; none of the words `INSERT`, `UPDATE`, `DELETE`, `REPLACE`, `DROP`, `ALTER`, `TRUNCATE`, `CREATE` anywhere in the file, comments and descriptions included: write "created", "newest", never "create").

**Code enums.** `WorkOrderTools::STATUS_CODES = ['PENDING','ASSIGNED','SOLVING','SOLVED','CANCELLED']` and `PRIORITY_CODES = ['LOW','MEDIUM','HIGH']` (in `sort_order`). They are static constants, not read from the database, because `tools/list` must not connect (pinned fresh-process test). A connection-free test parses the `INSERT INTO statuses` / `INSERT INTO priorities` rows of `db/schema.sql` and a live test runs `SELECT code FROM statuses ORDER BY sort_order` (same for `priorities`); both must equal the constants. The input schema enums and the error messages are built from the constants.

**`list_work_orders` arguments** (all optional; schema `properties` in this order, each with a short English `description`, no `required`):

| Argument | Schema | Meaning |
| --- | --- | --- |
| `status` | `string`, `enum` STATUS_CODES | `s.code = ?` |
| `priority` | `string`, `enum` PRIORITY_CODES | `p.code = ?` |
| `open_only` | `boolean` | `true`: `s.is_closed = 0`; `false` = no filter |
| `location_id` | `integer`, `minimum` 1 | `w.location_id = ?` |
| `location_type_id` | `integer`, `minimum` 1 | `l.location_type_id = ?` (the ADR's `location_type`; confirmed as an integer id by the user 2026-12-06, ids from `list_location_types`) |
| `level1_typology_id` / `level2_typology_id` / `level3_typology_id` | `integer`, `minimum` 1 | `t2.level1_typology_id` / `t3.level2_typology_id` / `w.level3_typology_id` `= ?` |
| `assignee_user_id` / `creator_user_id` | `integer`, `minimum` 1 | `w.assignee_user_id` / `w.creator_user_id` `= ?` |
| `created_from` / `created_to` | `string`, `pattern` `^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}Z)?$` | UTC, both inclusive: a date `YYYY-MM-DD` means `00:00:00` (from) / `23:59:59` (to); a date-time `YYYY-MM-DDTHH:MM:SSZ` is used as is. `w.created_at >= ?` / `<= ?` with `YYYY-MM-DD HH:MM:SS` values |
| `limit` | `integer`, `minimum` 1, `maximum` 100, `default` 20 | page size |
| `offset` | `integer`, `minimum` 0, `default` 0 | rows skipped |

Contradictory filters (e.g. `status` `SOLVED` + `open_only` `true`) are not errors: empty list, `total` 0.

**Argument errors** (`ToolArgumentException` → `isError: true`; fixed English constants in `WorkOrderTools`; checked in this order, first failure wins; never echo a received value; no connection is opened):

1. A key not in the table (integer keys from `{"1":..}` included) → `Unknown argument. Allowed arguments: status, priority, open_only, location_id, location_type_id, level1_typology_id, level2_typology_id, level3_typology_id, assignee_user_id, creator_user_id, created_from, created_to, limit, offset.`
2. `status` present and not one of the codes (strict `in_array(..., true)`: `"pending"`, `"PENDING "`, `1`, `null` fail) → `"status" must be one of: PENDING, ASSIGNED, SOLVING, SOLVED, CANCELLED. Omit it to list every status.`
3. `priority` likewise → `"priority" must be one of: LOW, MEDIUM, HIGH. Omit it to list every priority.`
4. `open_only` present and not a JSON bool → `"open_only" must be true or false.`
5. Each id key, in table order, present and not a JSON integer >= 1 (`"3"`, `3.0`, `true`, `null`, `0`, `-1`, arrays fail) → `"<key>" must be an integer >= 1. Omit it to skip this filter.` (`<key>` is the argument name, e.g. `"location_type_id"`.)
6. `created_from`, then `created_to`, present and not a string matching the pattern with a real calendar date (`checkdate`, year 1000-9999, hour 0-23, minute/second 0-59) → `"<key>" must be a UTC date YYYY-MM-DD or date-time YYYY-MM-DDTHH:MM:SSZ.`
7. Both present and normalized from > to → `"created_from" must not be later than "created_to".`
8. `limit` present and not a JSON integer 1-100 → `"limit" must be an integer from 1 to 100 (default 20).`
9. `offset` present and not a JSON integer >= 0 → `"offset" must be an integer >= 0 (default 0).`

A well-formed id that matches nothing (incl. `999999` and `PHP_INT_MAX`) is not an error: `{"work_orders":[],"total":0,...}`.

**`list_work_orders` payload:** `{"work_orders":[...],"total":<int>,"limit":<int>,"offset":<int>,"has_more":<bool>}` in this key order. Items are exactly the `workOrders()` item (keys `id`, `created_at`, `status`, `priority`, `location`, `level1_typology`, `level2_typology`, `level3_typology`, `creator`, `assignee`, `description`), newest first (`ORDER BY w.created_at DESC, w.id DESC`). `total` = matching rows ignoring limit/offset; `limit` / `offset` = the effective values; `has_more` = `offset + count(work_orders) < total`. An offset past the end gives `[]` with the real `total` and `has_more: false`.

**`get_work_order`:** schema `{"type":"object","properties":{"id":{"type":"integer","minimum":1}},"required":["id"],"additionalProperties":false}`. Errors in order: unknown key → `Unknown argument. Allowed arguments: id.`; `id` missing or not a JSON integer >= 1 → `"id" is required and must be an integer >= 1.`; well-formed id with no work order (`workOrder()` returns `null`, incl. `PHP_INT_MAX`) → `No work order has this id. Use list_work_orders to find work order ids.` (thrown as `ToolArgumentException` after the query). Success → `{"work_order": WorkOrderCatalog::workOrder($id)}` unchanged (11 item keys + `status_history`).

**Descriptions** (English, mention `id`): `list_work_orders` says newest first, every filter optional and ANDed, codes, `open_only`, UTC inclusive dates, page with `limit`/`offset` and read `total`/`has_more`, take ids from `list_locations` / `list_typologies` / `list_assignable_users` (Repair 2026-12-06: and `location_type_id` from `list_location_types`), descriptions returned as written. `get_work_order` says full detail plus status history oldest first, id from `list_work_orders`.

**Catalog changes** (`src/Catalog/`):

- New `App\Catalog\WorkOrderListCriteria` (`final readonly`): constructor with named, all-optional params `?string $statusCode`, `?string $priorityCode`, `bool $openOnly = false`, `?int $locationId`, `?int $locationTypeId`, `?int $level1TypologyId`, `?int $level2TypologyId`, `?int $level3TypologyId`, `?int $assigneeUserId`, `?int $creatorUserId`, `?string $createdFrom`, `?string $createdTo` (inclusive, `YYYY-MM-DD HH:MM:SS`). Defensive `InvalidArgumentException` for ids < 1 or a bad datetime format. No status/priority literals.
- `WorkOrderCatalog`: split the existing `SELECT_FROM` into `private const FROM_JOINS = ' FROM work_orders w JOIN ... LEFT JOIN users a ...'` and `SELECT_FROM = 'SELECT <same columns>' . self::FROM_JOINS`, so the SQL string of `workOrders()` / `workOrder()` is byte-identical. Add `workOrderPage(WorkOrderListCriteria $criteria, int $limit, int $offset): array{work_orders: list<array>, total: int}` (`InvalidArgumentException` for `$limit < 1` or `$offset < 0`): one connection; `SELECT COUNT(w.id) AS total` . FROM_JOINS . where, then SELECT_FROM . where . ORDER_BY . `' LIMIT ? OFFSET ?'`, both `prepare()`d, every value bound with `bindValue` (`PDO::PARAM_INT` for ids, limit, offset; `PDO::PARAM_STR` for codes and datetimes; emulated prepares would quote a string LIMIT), only non-null criteria ANDed (`WHERE` omitted when none), items through the existing `item()`. No transaction (count and page may race with a concurrent insert; accepted for the PoC, as in `workOrder()`). Update the class docblock (the "extension point" note now describes `workOrderPage()`).

## Acceptance Scenarios

**Fixture** (new `tool_fixture_work_orders(PDO $pdo): void` in `tests/lib/tool_fixture.php`, after `tool_fixture_apply()`; explicit ids and UTC `created_at`; test-owned, never the seed). Uses the existing fixture (location types 5/2; locations 3 type 5, 4 and 9 type 2; L3 30, 20 under L2 4 / L1 2 and 12, 25 under L2 11 / L1 7; users 3, 8):

| id | created_at | status | priority | location | L3 | creator | assignee |
| --- | --- | --- | --- | --- | --- | --- | --- |
| 101 | 2026-01-10 08:00:00 | PENDING | HIGH | 3 | 30 | 3 | null |
| 102 | 2026-01-15 09:30:00 | ASSIGNED | HIGH | 9 | 12 | 8 | 3 |
| 103 | 2026-02-01 12:00:00 | SOLVING | MEDIUM | 3 | 20 | 3 | 8 |
| 104 | 2026-02-01 12:00:00 | SOLVED | HIGH | 4 | 25 | 8 | 8 |
| 105 | 2026-02-28 23:59:59 | CANCELLED | LOW | 3 | 30 | 8 | null |
| 106 | 2026-03-01 00:00:00 | PENDING | LOW | 9 | 20 | 3 | null |

Status/priority ids are looked up by code in the fixture (not hard-coded). History for 103: `2026-02-01 12:00:00` PENDING by 3, `2026-02-01 12:00:00` ASSIGNED by 3 (same-second tie, lower id first), `2026-02-02 10:00:00` SOLVING by 8. Descriptions include one with leading/trailing spaces and non-ASCII text. Rows may be added only if every expectation below is kept.

### Scenario 1: Filters and order
When `list_work_orders` runs through `ToolRegistry::call()` and `Server` `tools/call`, the ids are: no arguments `[106,105,104,103,102,101]` total 6 (104 before 103: id breaks the tie); `status` PENDING `[106,101]`; `priority` HIGH `[104,102,101]`; `open_only` true `[106,103,102,101]`; `open_only` false = all 6; `location_id` 3 `[105,103,101]`; `location_type_id` 2 `[106,104,102]`; `level1_typology_id` 7 `[104,102]`; `level2_typology_id` 4 `[106,105,103,101]`; `level3_typology_id` 30 `[105,101]`; `assignee_user_id` 8 `[104,103]`; `creator_user_id` 3 `[106,103,101]`; `created_from` `2026-02-01` `[106,105,104,103]`; `created_to` `2026-02-28` `[105,104,103,102,101]`; `created_to` `2026-02-28T23:59:58Z` `[104,103,102,101]`; from = to = `2026-02-01T12:00:00Z` `[104,103]`; combination `priority` HIGH + `location_type_id` 5 + `open_only` true `[101]` total 1 (the feature's "HIGH + Habitación + open_only" example on fixture data). Every item equals the `workOrders()` item with the same id; `structuredContent` equals the decoded `text`.

### Scenario 2: Pagination
`limit` 2 → `[106,105]`, total 6, `has_more` true, `limit` 2, `offset` 0; `limit` 2 `offset` 4 → `[102,101]`, `has_more` false; `offset` 6 and `offset` 1000 → `[]`, total 6, `has_more` false; `status` PENDING `limit` 1 `offset` 1 → `[101]`, total 2. With 25 extra fixture rows (31 total, separate test): no `limit` → 20 items, `limit` 20, `has_more` true; `limit` 100 → 31 items, `has_more` false. With no criteria and `limit` 100, `workOrderPage()['work_orders']` equals `workOrders()`.

### Scenario 3: Empty results and tool errors
`status` SOLVED + `open_only` true, `location_id` 999999, `assignee_user_id` `PHP_INT_MAX` → `[]`, total 0, `has_more` false. Every argument-error case (at least one per rule 1-9, plus the near misses listed there) is an `isError: true` result with the exact message, via `call()` and `tools/call`, with the connect counter at 0; the status / priority messages contain every code.

### Scenario 4: get_work_order
`id` 103 → `{"work_order": ...}` equal to `WorkOrderCatalog::workOrder(103)` and to a pinned expected array with the three history entries in order; `id` 101 → `status_history` `[]`. `id` 999999 and `PHP_INT_MAX` → `isError` `No work order has this id...`; `{"id":"103"}`, `{"id":0}`, `{}`, `{"id":103,"x":1}` → their argument errors with no connection.

### Scenario 5: Listing, flags and prefill
`ToolRegistry::all()` / `fromDefaultConfig()` `listTools()` and `tools/list` give the five names in order (Repair 2026-12-06: six, see R1), each `annotations` `{"readOnlyHint":true}`; the two new schemas are pinned (compared with property `description`s stripped) and their `status` / `priority` enums equal the constants; `prefillTools()` returns only the three catalog tools; `list_work_orders` / `get_work_order` have `forPrefill` false. Fresh process: `fromDefaultConfig()` + `tools/list` load neither `App\Config` nor `App\Db\Connection`. A `PrefillAgent` built on `ToolRegistry::all()` with a stub provider that requests `list_work_orders` gets the `Unknown tool. Use one of: list_locations, list_typologies, list_assignable_users.` result and no connection.

### Scenario 6: Enum sync
Connection-free: the codes parsed from `db/schema.sql` equal `STATUS_CODES` / `PRIORITY_CODES` in order. Live: the lookup tables' `code` by `sort_order` equal them.

### Scenario 7: Read-only, no secrets, unchanged endpoints
The keyword scan of `tests/tools/tool_registry_test.php` passes over the new file; `src/Tools/` has no SQL; the `src/Catalog/` scan of `location_catalog_test.php` passes (no `SELECT *`, `alias.*`). Live leak check: the fixture users have random usernames and hashes, and one `auth_tokens` row with a random hash exists; the raw JSON of every `list_work_orders` / `get_work_order` result (and the stdio lines) contains none of them, no `$2y$`, and no `username`, `password` or `token` key. Row counts of every table are unchanged by the tools. `tests/api/work_order_list_test.php` and `work_order_detail_test.php` pass, with exactly one authorized edit: the list test's "exactly two prepare calls" becomes four (detail, history, page count, page select); its one-`->query(`, two-`ORDER BY` and two-inner-`JOIN users` assertions stay as they are.

### Scenario 8: Over stdio
`tests/mcp/stdio_test.php`: `tools/list` now lists the five names (Repair 2026-12-06: six, plus the R6 call); its live part also calls `list_work_orders {"priority":"HIGH","limit":2}` (ids `[104,102]`, total 3, `has_more` true), `get_work_order {"id":999999}` (`isError`) and `list_work_orders {"status":"pending"}` (`isError`), with only JSON-RPC lines and empty stderr.

## Repository Research

### Files Inspected

- `docs/adr/0002-in-process-read-tools-shared-with-mcp.md` (amendment table, filter rule, MCP-only), `feature_list.json` entry, `CONSTRAINTS.md` (rules 14, 15, 17-19, 25, 31), `ARCHITECTURE.md` (Catalog, API work order list/detail, MCP Server, Read Tools, Verification), `PROGRESS.md`.
- `src/Catalog/WorkOrderCatalog.php` (constants `SELECT_FROM`, `ORDER_BY`, `STATUS_HISTORY`; `item()`, `utcIso()`), `src/Tools/ToolRegistry.php`, `src/Tools/CatalogTools.php`, `src/Prefill/PrefillAgent.php` (`runTool()` allow-list from `prefillTools()`), `src/Db/Connection.php` (default emulated prepares), `db/schema.sql` (lookup rows, `is_closed`, `work_orders.created_at DATETIME`), `db/seed.sql` (location types).
- `tests/tools/tool_registry_test.php` (pinned names, fresh-process check, keyword scan, `catalog()` use), `tests/lib/tool_fixture.php`, `tests/mcp/stdio_test.php` (lines 73, 121-147), `tests/api/work_order_list_test.php` (source check lines 187-207), `tests/api/work_order_detail_test.php` (line 312), `tests/prefill/prefill_agent_test.php` (Scenario 3), `docs/specs/mcp-read-tools.md`.

### Existing Patterns To Follow

- Tools: hand-written argument checks, fixed message constants, counting/throwing connect closures in connection-free tests, live tests behind `test_db_skip_reason()` that re-apply the schema at the end; stdio tests only via `tests/lib/stdio_child.php`.
- Catalog: lazy `Closure(): PDO`, explicit columns, int casts, `PDO::PARAM_INT` binds, no I/O.

### Current Gaps

- No filtered/paginated query, no criteria class, no work-order tools, no `ToolRegistry::all()`. `tool_registry_test.php`, `stdio_test.php` pin three tool names for `fromDefaultConfig()` and must be updated to five.

## Expected File Changes

- `src/Catalog/WorkOrderListCriteria.php` - create. `src/Catalog/WorkOrderCatalog.php` - modify (FROM_JOINS split, `workOrderPage()`, docblock).
- `src/Tools/WorkOrderTools.php` - create. `src/Tools/ToolRegistry.php` - modify (`all()`, `fromDefaultConfig()` uses it, docblock).
- `tests/tools/work_order_tools_test.php` - create (Scenarios 1-7). `tests/lib/tool_fixture.php` - modify (work-order fixture + expected arrays). `tests/tools/tool_registry_test.php` - modify (fresh-process names = five; `catalog()` cases unchanged). `tests/mcp/stdio_test.php` - modify (Scenario 8). `tests/api/work_order_list_test.php` - only the prepare-count assertion. `tests/prefill/prefill_agent_test.php` - add the Scenario 5 prefill case (or put it in the new test file).
- Docs below; `feature_list.json` (this entry only) and `PROGRESS.md` (append).

## Visual Design Impact

- UI involved: no. Design source: not applicable.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update - layout lines for `src/Catalog/` (criteria, `workOrderPage()`) and `src/Tools/` (`WorkOrderTools`); API "Work order list" extension-point text replaced by what was built; Read Tools section (`all()`, the two tools, arguments, messages, payload, MCP-only); Verification (new test file).
- `CONSTRAINTS.md`: update - add to rule 25 (or a new rule): `WorkOrderTools::STATUS_CODES` / `PRIORITY_CODES` are copies of the lookup codes kept equal by tests; tools/list must not query them.
- `AGENTS.md`: not needed (workflow unchanged).
- `docs/risks-and-open-questions.md`: update - real-client check for the work-order tools pending (orchestrator); anonymization question unchanged.
- ADR 0002, `CONTEXT.md`, `docs/technical-discovery.md`: not needed (behavior matches; the `location_type_id` naming is recorded in `ARCHITECTURE.md` and this spec). (Repair 2026-12-06: superseded; all three are updated, see "Repair documentation updates".)

## Implementation Plan

1. Read `db.name` only via PHP (`php -r 'require "src/bootstrap.php"; echo (App\Config::loadDefault())["db"]["name"] ?? "", PHP_EOL;'`); never `cat`/`grep`/`head`/`tail` `config/config.php` or print any other config value. Create `hm_mcp_work_order_tools` if missing; `./init.sh` green baseline.
2. `WorkOrderListCriteria`, `FROM_JOINS` split, `workOrderPage()`; catalog-level tests.
3. `WorkOrderTools` (constants, schemas, validation, handlers) and `ToolRegistry::all()`; connection-free tests, then live fixture tests.
4. Update `tool_registry_test.php`, `stdio_test.php`, the one list-test assertion; prefill exclusion test.
5. Negative checks, optional seed smoke, docs, `feature_list.json`, `PROGRESS.md`.

## Implementation Tasks

- [ ] Criteria class and `workOrderPage()` (bound params, count + page, existing `item()`).
- [ ] `WorkOrderTools`: two tools, exact schemas, messages and validation order.
- [ ] `ToolRegistry::all()`; `fromDefaultConfig()` uses it; `catalog()` unchanged.
- [ ] Fixture and tests for Scenarios 1-8.
- [ ] Docs, evidence, `PROGRESS.md`.

## Verification Plan

- `./init.sh` → exit 0, `0 errors`, `N tests, 0 failures`, no `SKIP` line (live tests on `hm_mcp_work_order_tools`). Also `php tests/run.php tools`, `mcp`, `work_order`, `prefill` → 0 failures. Touch no other database.
- Negative checks (temporary, reverted, sha256 identical before/after), each must FAIL a test: `forPrefill` true on `list_work_orders`; `readOnlyHint` dropped; `'SOLVED'` removed from `STATUS_CODES`; `"pending"` accepted (case-insensitive compare); `limit` 101 accepted; `created_to` date treated as `00:00:00`; `ORDER BY w.id ASC` in the page query; `total` computed from the page size; `has_more` always false; unknown `get_work_order` id returning `{"work_order":null}`; `username` added to the columns; the word `UPDATE` in a `WorkOrderTools.php` comment; `fromDefaultConfig()` still calling `catalog()`.
- Optional seed smoke: apply `db/schema.sql` + `db/seed.sql` with `mysql.exe --defaults-extra-file=config/mysql.cnf hm_mcp_work_order_tools`; from `%TEMP%` pipe `initialize`, `tools/list`, `list_work_orders {}`, `get_work_order {"id":1}` into `php <repo>/mcp/server.php` (files in the scratchpad) → 5 tools (Repair 2026-12-06: 6, plus `list_location_types` → 3 types), `total` 0, `isError`, empty stderr, exit 0; re-apply `db/schema.sql`. Record counts only.
- `tasklist /FI "IMAGENAME eq php.exe"`: nothing left by this session. No dev server and no LLM call are used; E2E: no persistent harness, the stdio test is the end-to-end path.
- **Manual "Claude Code lists and runs `list_work_orders`": PENDING for the orchestrator.** It needs the `claude` CLI, which the implementer cannot run. The implementer records it in the feature evidence as "pending (orchestrator, post-merge or before acceptance with the user)", never as done. The orchestrator runs `claude mcp add hotel-maintenance -- C:/xampp/php/php.exe <repo>/mcp/server.php` (or reuses an existing registration), lists the tools, runs `list_work_orders`, and records the result.

## Evidence To Capture

- `./init.sh` summary; per-filter counts; each negative check with the failing test names; seed-smoke counts (if run); `tasklist` result; a statement that `config/config.php` and secrets were never printed, logged or committed; the Claude Code check marked pending. Record in this feature's `feature_list.json` entry and a `PROGRESS.md` section; status `passing` (the validator sets `accepted`).

## Validator Checklist

- [ ] Five tools (Repair 2026-12-06: six, see the Repair validator checklist) in order from `all()` / `fromDefaultConfig()`; `catalog()` unchanged; `prefillTools()` = three catalog tools; `readOnlyHint: true` on all; no write tool.
- [ ] `get_work_order` calls `workOrder()` unchanged; `list_work_orders` uses `workOrderPage()`; `workOrders()` SQL and output unchanged; only the one authorized assertion edit in existing API tests.
- [ ] Enums pinned to `db/schema.sql` and the live tables; errors name valid values and never echo input; empty match → `[]`/`total 0`; unknown `get_work_order` id → `isError`.
- [ ] Fixture-based tests for every scenario; leak check; row counts unchanged; scans pass.
- [ ] Only `hm_mcp_work_order_tools` touched; no LLM call; no secrets in output or diff; no `.claude/` / `.agents/` edits.
- [ ] Docs updated as listed; `feature_list.json` limited to this entry; `PROGRESS.md` append-only; Claude Code check recorded as pending, not done.

## Open Questions (defaults taken, not blocking)

- `location_type` filter: the ADR / feature text say `location_type` and the example uses the name `Habitación`. Default: integer `location_type_id` (matches every other id filter, the `location_type.id` returned by `list_locations`, and the "well-formed id, no match → empty" rule). If the user wants a name filter instead, change the argument before implementation. **Resolved 2026-12-06 (user):** keep integer `location_type_id`; clients get the ids from the new `list_location_types`.
- `status` / `priority` take one code each (no lists). `list_work_orders` echoes `limit` and `offset` in addition to the ADR's `total` / `has_more`.
