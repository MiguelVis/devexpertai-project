# ADR 0002: Read tools run in-process and the MCP server exposes the same tools

## Status
Accepted (2026-12-01, user decision). Supersedes the MCP part of [ADR 0001](0001-php-backend-runs-agent-loop.md): the PHP backend still runs the agent loop through the provider interface, but it is no longer an MCP client.

## Context

Under ADR 0001 the backend starts `php mcp/server.php` as a subprocess on every AI Prefill, speaks MCP to it over stdio, and the MCP server reads hotel data by logging in to our own API with a service account. The LLM never talks to the MCP server: it only sees tool definitions through the Messages API's function calling. So for the app itself, MCP adds a process boundary and nothing else, at a real cost:

- A hand-written MCP client in `ai-agent-loop`, on top of the hand-written MCP server.
- A subprocess per request. The spike (`spike-stdio-subprocess-windows`) proved it works on the PHP CLI only with socket descriptors, deadlines and explicit kills. `proc_open` from Apache `mod_php` is still unverified (`docs/risks-and-open-questions.md`).
- A service account, its password and an MCP API key, only so the server can call the API.

We still want an MCP server: it is a goal of the brief, and it lets other MCP clients (Claude Code, Claude Desktop) query the hotel data. We also want to keep the option of an HTTP transport later.

Two scope rules from the user (2026-12-01):

- The tools are **read-only**. No create, modify or delete tool is exposed, neither to the app's LLM nor through MCP.
- Whether read results need anonymizing (e.g. people's names) is decided later. The design must leave one place to add it.

## Decision

### 1. Three layers

```
src/Tools/            Read tools. Each tool: name, description, JSON Schema for its input,
                      and a handler. ToolRegistry lists the definitions and calls a tool by
                      name after validating its arguments. Knows nothing about MCP or LLMs.
src/Mcp/Server.php    MCP protocol, no I/O: one decoded JSON-RPC message in, one response
                      (or none, for notifications) out. Serves tools from ToolRegistry.
mcp/server.php        stdio transport: reads newline-delimited JSON-RPC from STDIN, calls
                      Server, writes responses to STDOUT. Outside the web root (already
                      reserved in ARCHITECTURE.md).
```

A future HTTP transport is one more entry file (e.g. `public/mcp/index.php`: read the POST body, call `Server`, echo JSON) plus authentication. Tools and protocol do not change. HTTP stays a non-goal of the PoC.

### 2. AI Prefill uses the tools in-process

The agent loop builds the Messages API `tools` array from `ToolRegistry` definitions (the same definitions `tools/list` returns) and runs each `tool_use` with `ToolRegistry::call()`. No subprocess, no MCP client, no MCP handshake in the request path.

### 3. Tools read the database through shared query code

Tool handlers read through the same read-only query classes the catalog endpoints use (`get-locations`, `get-level-N-typologies`, `get-users`), not through HTTP calls to our own API. One query per concept, used by both the API and the tools.

### 4. Read-only, enforced three ways

- `ToolRegistry` contains only read tools. A test pins the exact list of tool names, and `tools/list` marks every tool with `annotations.readOnlyHint: true`.
- Code under `src/Tools/`, `src/Mcp/` and `mcp/` issues only `SELECT`. A test scans those files for write statements (`INSERT`, `UPDATE`, `DELETE`, `REPLACE`, `DROP`, `ALTER`, `TRUNCATE`, `CREATE`).
- The `Server` answers `tools/call` only for registered tools. Unknown names get a JSON-RPC error.

Optional hardening, not part of the PoC unless the user asks: a MariaDB user with `SELECT` only, used by `mcp/server.php` through an `mcp.db` config override. It would make writes impossible from external MCP clients even if a bug slipped through.

### 5. Minimal data, one place for future anonymization

- Each tool returns an explicit list of fields, never `SELECT *`. Tools never return password hashes, usernames, tokens or the AI Prefill log. Work-order descriptions are returned only by the MCP-only work-order tools (amendment below).
- PoC tools:

  | Tool | Input | Returns |
  | --- | --- | --- |
  | `list_locations` | none | id, name, location type name |
  | `list_typologies` | `level` (1-3); optional `parent_id` | id, name, parent id; L3 also its default priority code. Without `parent_id`: every item of that level with its L1/L2 names (amended 2026-12-03) |
  | `list_assignable_users` | none | id, first name, last names |

- Work-order read tools were added later; see the amendment of 2026-12-03 below.
- Every result passes through `ToolRegistry::call()`, so an output filter (e.g. anonymization) can be added there once, for the app and for MCP alike. Both paths send results to an LLM provider, so the same policy should apply to both. The decision itself stays open in `docs/risks-and-open-questions.md`.

### 6. No service account, no MCP key for stdio

- The MCP server no longer calls the API, so it needs no service account. Remove it from the seed, the config and the domain rules.
- An MCP key adds no protection for stdio: whoever can start `mcp/server.php` can read `config/config.php`. It would also have to live in Claude Desktop's config file, outside `config/config.php`. Drop it for stdio. An HTTP transport, if it comes, needs real authentication and will define its own key or OAuth.

### 7. Protocol scope of the MCP server

Enough for Claude Code and Claude Desktop, not just our own tests: `initialize` with protocol version negotiation, `notifications/initialized`, `ping`, `tools/list`, `tools/call`. Errors as JSON-RPC errors (`-32700` parse error, `-32600` invalid request, `-32601` method not found, `-32602` invalid params). Tool failures as a `tools/call` result with `isError: true`. STDOUT carries only JSON-RPC; anything else (warnings, logs) goes to STDERR. `mcp/server.php` finds `config/config.php` relative to its own file, so it works when started from any directory.

### Amendment (2026-12-03): work-order read tools, MCP clients only

User decisions:

- Two more read tools, mirroring the `get-work-orders` and `get-work-order` endpoints and reusing their read-only query class:

  | Tool | Input | Returns |
  | --- | --- | --- |
  | `list_work_orders` | all optional: `status`, `priority` (codes), `open_only`, `location_id`, `location_type_id` (id from `list_location_types`), `level1_typology_id`, `level2_typology_id`, `level3_typology_id`, `assignee_user_id`, `creator_user_id`, `created_from`, `created_to`; `limit` (default 20, max 100), `offset` (default 0) | newest first: id, created at, status and priority as `{code, name}`, location (id, name, type), L1/L2/L3 (id, name), creator and assignee (id, first name, last names; assignee may be null), description; plus `total` and `has_more` |
  | `get_work_order` | `id` (required) | all fields of one work order (same shapes as the list) and its ordered status history (timestamp, status `{code, name}`, user) |
  | `list_location_types` | none | id, name of every location type, ordered by id |

- **Repair 2026-12-06 (user decision):** `list_location_types` added for MCP clients only (it reuses the read-only query of `get-location-types`); the location-type filter of `list_work_orders` is the integer `location_type_id`.

- **Filters** are all optional and combine with AND; no filter returns every work order, one page at a time. The rule: `list_work_orders` can filter on every structured field it returns. Status and priority codes are enums in the input schema. An unknown code or a wrongly typed value is a tool error (`isError: true`) that names the valid values; a well-formed id that matches nothing returns an empty list with `total: 0`. No free-text search in the PoC (it can be added later as a `search` filter).

- **MCP clients only.** Each tool in `ToolRegistry` declares whether it is offered to AI Prefill. The three catalog tools (`list_locations`, `list_typologies`, `list_assignable_users`) are; `list_location_types` and the work-order tools are not: prefill does not need past work orders (and gets location types through `list_locations`), and leaving them out keeps prompts shorter and sends less private data to the LLM provider. `tools/list` returns every tool; the agent loop offers only the prefill tools.
- **Descriptions returned as is** for the PoC. Anonymization stays an open question; if adopted, it goes in `ToolRegistry::call()` as planned.
- Still read-only: no create, modify or delete tool. Unknown work-order ids are a tool error (`isError: true`), not an empty result.
- Delivered by the feature `mcp-work-order-tools`, after `mcp-read-tools`, `api-get-work-orders` and `api-get-work-order`.

## Alternatives Considered

- **Keep ADR 0001 (MCP subprocess per AI Prefill):** proven on the CLI, but keeps the hand-written client, the `mod_php` `proc_open` risk, the service account and the MCP key, for no benefit to the app.
- **Function calling only, no MCP server:** the simplest, but drops a goal of the brief and the Claude Code / Claude Desktop access.
- **MCP server that calls the API over HTTP (as before), in-process loop:** keeps the service account and the token flow for no gain; the shared query code gives the same data without them.

## Consequences

- The `proc_open` under `mod_php` risk disappears: the app never starts a subprocess. The spike's rules in `CONSTRAINTS.md` still apply to tests that start `mcp/server.php` on the CLI.
- `ai-agent-loop` gets simpler: no MCP client. `mcp-server-handshake` and `mcp-read-tools` stay, with the protocol and transport split above.
- Claude Code (`claude mcp add hotel-maintenance -- C:/xampp/php/php.exe <repo>/mcp/server.php`) and Claude Desktop (`claude_desktop_config.json` with the full `php.exe` and `server.php` paths) can use the server. XAMPP MariaDB must be running. Data returned to those clients is sent to their model provider.
- The service account goes: seed, config keys, `users.is_service_account` and the rules built on it (see the change list below).
- If the tools ever need to become write tools, that is a new decision with its own ADR.

## Changes Made With This ADR (2026-12-01)

**Docs**

| File | Change |
| --- | --- |
| `docs/adr/0001-php-backend-runs-agent-loop.md` | Status: "Accepted; MCP part superseded by ADR 0002". |
| `docs/build-brief.md` | Goal and MVP step 3: the LLM gets read-only hotel data through the project's read tools, which the project's MCP server also exposes to MCP clients. |
| `docs/technical-discovery.md` | AI Prefill flow steps 2-4 (in-process tools, no subprocess); MCP server section (three layers, no service account, no key for stdio); remove the service-account auth bullet; config secrets list. |
| `CONTEXT.md` | MCP Server: exposes the read tools over stdio, reads the database, no API calls. Remove Service Account. Add **Read Tool**. |
| `docs/domain-model.md` | Remove the service-account attribute and rules. |
| `ARCHITECTURE.md` | Layout: `src/Tools/`, `src/Mcp/`, `mcp/server.php`; config keys without `service_account` and `mcp.api_key`. |
| `CONSTRAINTS.md` | New MUST rules: tools read-only and listed; STDOUT only JSON-RPC in `mcp/server.php`; explicit field lists in tool results. Scope the `proc_open` rules to tests and CLI tools. |
| `docs/risks-and-open-questions.md` | Close the `mod_php` `proc_open` risk. Add the open question on anonymizing read results. |
| `docs/seed-data.md` | Remove the service-account paragraph. |
| `AGENTS.md`, `.agents/skills/github-flow/SKILL.md` | Description and secrets list: no MCP key, no service-account password. |

**Code and data (accepted features, via a change request)**

- `db/schema.sql` and `tests/db/schema_test.php`: drop `users.is_service_account` and its CHECK (change request 4 on `db-schema`).
- `config/config.example.php`, `tests/bootstrap/config_test.php`: drop `service_account` and `mcp.api_key`.

**Features (`feature_list.json`, all `not_started`)**

| Feature | Change |
| --- | --- |
| `db-seed-data` | No service account. |
| `api-token-guard` | Remove the note about service-account tokens. |
| `api-get-users` | Returns every user; no service accounts to exclude. Expose the query for `list_assignable_users`. |
| `api-location-catalog`, `api-typology-catalog` | Put the queries in shared read-only classes used by the endpoints and the tools. |
| `api-create-work-order`, `api-work-order-inference` | Remove the service-account assignee checks. |
| `mcp-server-handshake` | `Server` protocol class plus the stdio transport; protocol scope of section 7; tests in-process plus one stdio test on the CLI. No key. |
| `mcp-read-tools` | `ToolRegistry` and the three tools from shared queries; pinned tool list, `readOnlyHint`, write-statement scan; manual check from Claude Code or Claude Desktop recorded as evidence. |
| `ai-agent-loop` | Uses `ToolRegistry` in-process; stubbed LLM test; no subprocess. |
