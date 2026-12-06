# Feature Implementation Spec: Work-order read tools for MCP clients

## Source Feature

- `id`: mcp-work-order-tools
- `area`: mcp
- `depends_on`: mcp-read-tools, api-get-work-orders, api-get-work-order (all `accepted`)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`; ADR `docs/adr/0002-in-process-read-tools-shared-with-mcp.md` and its 2026-12-03 amendment
- Worktree: branch `feature/mcp-work-order-tools`, base `poc-mvp`; database `hm_mcp_work_order_tools`; no HTTP endpoint, no dev server, no LLM call

## Goal

The MCP server lists and runs two more read-only tools, `list_work_orders` (all filters optional, ANDed, paginated, newest first, plus `total` / `has_more`) and `get_work_order` (one work order with its ordered status history). Both are registered in `App\Tools\ToolRegistry` with `readOnlyHint: true` and `forPrefill: false`, so `ToolRegistry::prefillTools()` still returns exactly the three catalog tools. Both read through `App\Catalog\WorkOrderCatalog`: `get_work_order` calls `workOrder()` unchanged; `list_work_orders` uses one new read-only, filtered, paginated method in the same class. The output of `workOrders()` (endpoint `get-work-orders`) does not change.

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

**Registry.** `ToolRegistry::catalog($connect)` stays exactly as today (three catalog tools; used by existing tests). New `ToolRegistry::all(Closure(): PDO $connect): self` registers, in order, `list_locations`, `list_typologies`, `list_assignable_users`, `list_work_orders`, `get_work_order` (one shared `$connect`). `fromDefaultConfig()` = `all()` with the existing lazy closure, so `mcp/server.php` and `PrefillAgent::fromDefaultConfig()` get all five, and `prefillTools()` returns only the first three. Building the registry, `listTools()` and `tools/list` still load no config and open no connection.

**Tools** in new `src/Tools/WorkOrderTools.php` (`final`, static `tools(WorkOrderCatalog $catalog): list<Tool>`), both `forPrefill: false`, `additionalProperties: false`. Handlers only validate arguments and call `WorkOrderCatalog` (no SQL, no I/O; none of the words `INSERT`, `UPDATE`, `DELETE`, `REPLACE`, `DROP`, `ALTER`, `TRUNCATE`, `CREATE` anywhere in the file, comments and descriptions included: write "created", "newest", never "create").

**Code enums.** `WorkOrderTools::STATUS_CODES = ['PENDING','ASSIGNED','SOLVING','SOLVED','CANCELLED']` and `PRIORITY_CODES = ['LOW','MEDIUM','HIGH']` (in `sort_order`). They are static constants, not read from the database, because `tools/list` must not connect (pinned fresh-process test). A connection-free test parses the `INSERT INTO statuses` / `INSERT INTO priorities` rows of `db/schema.sql` and a live test runs `SELECT code FROM statuses ORDER BY sort_order` (same for `priorities`); both must equal the constants. The input schema enums and the error messages are built from the constants.

**`list_work_orders` arguments** (all optional; schema `properties` in this order, each with a short English `description`, no `required`):

| Argument | Schema | Meaning |
| --- | --- | --- |
| `status` | `string`, `enum` STATUS_CODES | `s.code = ?` |
| `priority` | `string`, `enum` PRIORITY_CODES | `p.code = ?` |
| `open_only` | `boolean` | `true`: `s.is_closed = 0`; `false` = no filter |
| `location_id` | `integer`, `minimum` 1 | `w.location_id = ?` |
| `location_type_id` | `integer`, `minimum` 1 | `l.location_type_id = ?` (the ADR's `location_type`; see Open Questions) |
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

**Descriptions** (English, mention `id`): `list_work_orders` says newest first, every filter optional and ANDed, codes, `open_only`, UTC inclusive dates, page with `limit`/`offset` and read `total`/`has_more`, take ids from `list_locations` / `list_typologies` / `list_assignable_users`, descriptions returned as written. `get_work_order` says full detail plus status history oldest first, id from `list_work_orders`.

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
`ToolRegistry::all()` / `fromDefaultConfig()` `listTools()` and `tools/list` give the five names in order, each `annotations` `{"readOnlyHint":true}`; the two new schemas are pinned (compared with property `description`s stripped) and their `status` / `priority` enums equal the constants; `prefillTools()` returns only the three catalog tools; `list_work_orders` / `get_work_order` have `forPrefill` false. Fresh process: `fromDefaultConfig()` + `tools/list` load neither `App\Config` nor `App\Db\Connection`. A `PrefillAgent` built on `ToolRegistry::all()` with a stub provider that requests `list_work_orders` gets the `Unknown tool. Use one of: list_locations, list_typologies, list_assignable_users.` result and no connection.

### Scenario 6: Enum sync
Connection-free: the codes parsed from `db/schema.sql` equal `STATUS_CODES` / `PRIORITY_CODES` in order. Live: the lookup tables' `code` by `sort_order` equal them.

### Scenario 7: Read-only, no secrets, unchanged endpoints
The keyword scan of `tests/tools/tool_registry_test.php` passes over the new file; `src/Tools/` has no SQL; the `src/Catalog/` scan of `location_catalog_test.php` passes (no `SELECT *`, `alias.*`). Live leak check: the fixture users have random usernames and hashes, and one `auth_tokens` row with a random hash exists; the raw JSON of every `list_work_orders` / `get_work_order` result (and the stdio lines) contains none of them, no `$2y$`, and no `username`, `password` or `token` key. Row counts of every table are unchanged by the tools. `tests/api/work_order_list_test.php` and `work_order_detail_test.php` pass, with exactly one authorized edit: the list test's "exactly two prepare calls" becomes four (detail, history, page count, page select); its one-`->query(`, two-`ORDER BY` and two-inner-`JOIN users` assertions stay as they are.

### Scenario 8: Over stdio
`tests/mcp/stdio_test.php`: `tools/list` now lists the five names; its live part also calls `list_work_orders {"priority":"HIGH","limit":2}` (ids `[104,102]`, total 3, `has_more` true), `get_work_order {"id":999999}` (`isError`) and `list_work_orders {"status":"pending"}` (`isError`), with only JSON-RPC lines and empty stderr.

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
- ADR 0002, `CONTEXT.md`, `docs/technical-discovery.md`: not needed (behavior matches; the `location_type_id` naming is recorded in `ARCHITECTURE.md` and this spec).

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
- Optional seed smoke: apply `db/schema.sql` + `db/seed.sql` with `mysql.exe --defaults-extra-file=config/mysql.cnf hm_mcp_work_order_tools`; from `%TEMP%` pipe `initialize`, `tools/list`, `list_work_orders {}`, `get_work_order {"id":1}` into `php <repo>/mcp/server.php` (files in the scratchpad) → 5 tools, `total` 0, `isError`, empty stderr, exit 0; re-apply `db/schema.sql`. Record counts only.
- `tasklist /FI "IMAGENAME eq php.exe"`: nothing left by this session. No dev server and no LLM call are used; E2E: no persistent harness, the stdio test is the end-to-end path.
- **Manual "Claude Code lists and runs `list_work_orders`": PENDING for the orchestrator.** It needs the `claude` CLI, which the implementer cannot run. The implementer records it in the feature evidence as "pending (orchestrator, post-merge or before acceptance with the user)", never as done. The orchestrator runs `claude mcp add hotel-maintenance -- C:/xampp/php/php.exe <repo>/mcp/server.php` (or reuses an existing registration), lists the tools, runs `list_work_orders`, and records the result.

## Evidence To Capture

- `./init.sh` summary; per-filter counts; each negative check with the failing test names; seed-smoke counts (if run); `tasklist` result; a statement that `config/config.php` and secrets were never printed, logged or committed; the Claude Code check marked pending. Record in this feature's `feature_list.json` entry and a `PROGRESS.md` section; status `passing` (the validator sets `accepted`).

## Validator Checklist

- [ ] Five tools in order from `all()` / `fromDefaultConfig()`; `catalog()` unchanged; `prefillTools()` = three catalog tools; `readOnlyHint: true` on all; no write tool.
- [ ] `get_work_order` calls `workOrder()` unchanged; `list_work_orders` uses `workOrderPage()`; `workOrders()` SQL and output unchanged; only the one authorized assertion edit in existing API tests.
- [ ] Enums pinned to `db/schema.sql` and the live tables; errors name valid values and never echo input; empty match → `[]`/`total 0`; unknown `get_work_order` id → `isError`.
- [ ] Fixture-based tests for every scenario; leak check; row counts unchanged; scans pass.
- [ ] Only `hm_mcp_work_order_tools` touched; no LLM call; no secrets in output or diff; no `.claude/` / `.agents/` edits.
- [ ] Docs updated as listed; `feature_list.json` limited to this entry; `PROGRESS.md` append-only; Claude Code check recorded as pending, not done.

## Open Questions (defaults taken, not blocking)

- `location_type` filter: the ADR / feature text say `location_type` and the example uses the name `Habitación`. Default: integer `location_type_id` (matches every other id filter, the `location_type.id` returned by `list_locations`, and the "well-formed id, no match → empty" rule). If the user wants a name filter instead, change the argument before implementation.
- `status` / `priority` take one code each (no lists). `list_work_orders` echoes `limit` and `offset` in addition to the ADR's `total` / `has_more`.
