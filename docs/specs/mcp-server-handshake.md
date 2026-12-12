# Feature Implementation Spec: MCP server protocol and stdio transport

## Source Feature

- `id`: mcp-server-handshake
- `area`: mcp
- `depends_on`: spike-stdio-subprocess-windows (accepted)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`

## Goal

A hand-written MCP server that real MCP clients (Claude Code, Claude Desktop) can start with `php <repo>/mcp/server.php` from any working directory and complete the handshake with: `initialize` (protocol version negotiation), `notifications/initialized`, `ping` and `tools/list` over newline-delimited JSON-RPC 2.0 on stdio, with JSON-RPC errors for bad input. Per ADR 0002 sections 1 and 7, the protocol lives in `src/Mcp/Server.php` with no I/O, and `mcp/server.php` is a thin stdio transport whose STDOUT carries only JSON-RPC. `tools/list` returns an empty list in this slice; the server takes an optional tool provider so `mcp-read-tools` can plug in `ToolRegistry` without touching the protocol code.

## Non-Goals

- No read tools, no `ToolRegistry`, no `src/Tools/` code, no `tools/call` execution (all `mcp-read-tools`). `tools/call` is answered `-32601` in this slice.
- No database access and no `App\Config` loading in `mcp/server.php` or `src/Mcp/` (nothing needs it yet; `mcp-read-tools` adds `Config::loadDefault()`, which is already script-relative via `APP_ROOT`).
- No MCP key, no service account, no authentication (ADR 0002 section 6). No HTTP transport.
- No MCP client code in the app; the app never starts the server (CONSTRAINTS.md).
- No resources, prompts, logging, completions, sampling, roots, progress or cancellation support; no JSON-RPC batches; no session state.
- No registration of the server in Claude Code / Claude Desktop (changes the user's client config; the real-client check belongs to `mcp-read-tools`).
- No changes to `spikes/`, `src/Api/`, `public/`, `db/`, `init.sh` or `config/`.

## Job Story

When an MCP client such as Claude Code starts `php mcp/server.php` from its own working directory,
I want the server to complete the MCP handshake and list its tools over stdio without writing anything else to STDOUT,
so the client accepts the connection and `mcp-read-tools` only has to add tools.

## Users And Permissions

- MCP client (Claude Code, Claude Desktop, tests): whoever can start the process; no key (ADR 0002 section 6).
- The app (Apache / `php -S`): never starts it.

## Contract (load-bearing)

**Framing (transport).** One JSON-RPC message per line, UTF-8, `\n` separated. The transport strips a trailing `\r\n`/`\n`, skips empty or whitespace-only lines, and writes each response as one line ending in `\n` (no `\r`, no pretty-print). Exit code 0 on STDIN EOF.

**Server API (`App\Mcp\Server`, no I/O):**

- `__construct(?ToolProvider $tools = null, ?\Closure $log = null)`. `$log` receives one diagnostic string; the transport passes a closure that writes to STDERR. `null` = no logging.
- `handleLine(string $line): ?string` — decode, handle, encode. Returns the response JSON (no trailing newline) or `null` when nothing must be sent. Decodes with `json_decode($line, false, 512, JSON_THROW_ON_ERROR)` so JSON objects (`stdClass`) and arrays stay distinct; encodes with `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR`. Empty JSON objects (`capabilities.tools`, ping result) must encode as `{}` (use `stdClass`, not `[]`).
- `handle(mixed $message): ?array` — one decoded message (objects as `stdClass`) in, the response array or `null` out. Public so later transports and tests can use it.

**Interface `App\Mcp\ToolProvider`** (the seam for `mcp-read-tools`): `public function listTools(): array;` returning a list of MCP tool definition arrays (`name`, `description`, `inputSchema`, optional `annotations`). `tools/list` returns them unchanged. `mcp-read-tools` makes `ToolRegistry` implement it and may extend the interface for `tools/call`. Without a provider, `tools/list` returns `{"tools":[]}`.

**Message rules, in this order:**

| # | Input | Output |
| --- | --- | --- |
| 1 | Line is not valid JSON (incl. invalid UTF-8, depth > 512) | `-32700` `Parse error`, `id: null` |
| 2 | Decoded value is not a JSON object (array incl. batch `[...]`, scalar, `null`) | `-32600` `Invalid Request`, `id: null` |
| 3 | Object has no `method` but has `result` or `error` (a client response) | nothing (`null`) |
| 4 | `id` present but not a string or integer (`null`, float, bool, object, array) | `-32600`, `id: null` |
| 5 | `jsonrpc` !== `"2.0"`, or `method` missing / not a string | `-32600`, `id` = the message id if valid, else `null` |
| 6 | No `id` member (notification): `notifications/initialized`, `notifications/cancelled`, anything else, any params | nothing, ever |
| 7 | Unknown method (incl. `tools/call`, `resources/list`, `prompts/list`) | `-32601` `Method not found` |
| 8 | `params` present but not a JSON object, or method-specific params invalid | `-32602` `Invalid params` |
| 9 | Any `Throwable` while handling or encoding | `-32603` `Internal error`, no details in the response; one log line via `$log`: `MCP <method>: <Class>: <message> at <file>:<line>` (never params) |

Error shape: `{"jsonrpc":"2.0","id":<id|null>,"error":{"code":<int>,"message":"<fixed English text above>"}}` (protocol messages, not UI copy; no `data`). Success shape: `{"jsonrpc":"2.0","id":<same id, same type>,"result":{...}}`.

**Methods:**

- `initialize`: `params.protocolVersion` must be a non-empty string (else `-32602`); `capabilities` / `clientInfo` are not validated. Supported versions, newest first: `2025-11-25`, `2025-06-18`, `2025-03-26`, `2024-11-05` (one constant in `Server`). If the requested version is supported, echo it; otherwise answer the newest supported. Result: `{"protocolVersion":"<v>","capabilities":{"tools":{"listChanged":false}},"serverInfo":{"name":"hotel-maintenance","version":"0.1.0"}}`. No `resources`, `prompts` or `logging` capability.
- `ping`: result `{}` (params ignored if a valid object or absent).
- `tools/list`: optional `params.cursor` must be a string if present (else `-32602`) and is ignored; result `{"tools":[...]}` (no `nextCursor`). A provider that returns a non-list is a `-32603`.
- The server is stateless: it does not reject `ping` / `tools/list` sent before `initialize` (lenient; keeps `Server` reusable for a future HTTP transport).

**Transport (`mcp/server.php`):** `require __DIR__ . '/../src/bootstrap.php'` (script-relative; bootstrap already sets `display_errors=0`, so PHP warnings never reach STDOUT); build `new Server(null, <STDERR logger>)`; loop `fgets(STDIN)` (blocking is correct on the child side); `fwrite` the full response + `"\n"` and `fflush(STDOUT)`; on a failed write, one STDERR line and exit 1. No banner, no `echo`/`print` anywhere; diagnostics only via `fwrite(STDERR, ...)`.

## Acceptance Scenarios

### Scenario 1: Handshake from another working directory
Given the CLI test starts `[PHP_BINARY, APP_ROOT . '/mcp/server.php']` with cwd = `sys_get_temp_dir()` and socket descriptors
When it sends `initialize` (`protocolVersion` `2025-06-18`), `notifications/initialized`, `ping` (id `"p-2"`, sent with `\r\n`), `tools/list`, the raw line `{bad`, and an unknown method
Then it receives exactly five lines, in order: initialize result with `protocolVersion` `2025-06-18` and `serverInfo.name` `hotel-maintenance`; `{}` for `"p-2"` (proving the notification produced no output); `{"tools":[]}`; `-32700` with `id: null`; `-32601`. Every line is valid JSON with `jsonrpc` `"2.0"`, an `id`, exactly one of `result`/`error`, and no `\r`.
When it closes STDIN
Then the server exits 0 within the 2 s grace, no further STDOUT bytes arrive, and the process is gone.

### Scenario 2: Version negotiation
Given an in-process `Server`
When `initialize` asks for `2024-11-05`, then `1999-01-01`
Then the results carry `2024-11-05`, then `2025-11-25`.

### Scenario 3: Error codes
Given an in-process `Server`
When it gets each input of rules 1-8 in the table (e.g. `{bad`, `[]`, `[{"jsonrpc":"2.0","id":1,"method":"ping"}]`, `5`, `{"jsonrpc":"1.0","id":1,"method":"ping"}`, `{"jsonrpc":"2.0","id":1}`, `{"jsonrpc":"2.0","id":null,"method":"ping"}`, `{"jsonrpc":"2.0","id":1.5,"method":"ping"}`, `{"jsonrpc":"2.0","id":1,"method":"nope"}`, `{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"x"}}`, `initialize` with no params / `"params":[]` / `"protocolVersion":5`, `tools/list` with `"cursor":5`, `ping` with `"params":[1]`)
Then each yields the code and `id` the table prescribes, and the id type is preserved (`"7"` stays a string, `7` an integer).

### Scenario 4: Notifications and client responses are silent
Given an in-process `Server`
When it gets `notifications/initialized`, an unknown notification, a notification with `"params":5`, and `{"jsonrpc":"2.0","id":3,"result":{}}`
Then `handleLine` returns `null` for each.

### Scenario 5: Tool provider seam and internal errors
Given a `Server` built with a test `ToolProvider` returning one definition
When `tools/list` is called
Then the result is `{"tools":[<that definition>]}`.
Given a provider that throws `RuntimeException('secret detail')` and a capturing `$log`
When `tools/list` is called
Then the response is `-32603` `Internal error` without `secret detail`, and `$log` got exactly one line starting with `MCP tools/list: RuntimeException:`.

### Scenario 6: No I/O in the protocol layer
Given the source files under `src/Mcp/`
When a test scans them
Then none contains `echo`, `print`, `printf`, `fwrite`, `fputs`, `STDOUT`, `STDERR`, `STDIN`, `php://`, `error_log`, `file_put_contents`, `header(`, `exit` or `die`.

## Repository Research

### Files Inspected

- `docs/adr/0002-in-process-read-tools-shared-with-mcp.md` — three layers (section 1), protocol scope (section 7), no key (section 6).
- `CONSTRAINTS.md` — `proc_open` array form, stdio child rules (socket descriptors, deadlines, stop in `finally`, stderr to file, merged env), STDOUT-only-JSON-RPC rule, read-only rule.
- `ARCHITECTURE.md` — `src/Mcp/` and `mcp/` reserved; bootstrap and autoloader; Config loading.
- `spikes/stdio-subprocess/client.php`, `child.php`, `tests/spikes/stdio_subprocess_test.php` — proven socket-transport parent code and child read loop to adapt.
- `docs/risks-and-open-questions.md` — spike findings (no `\r` on Windows CLI STDOUT, stop behaviour), Research Task 2, "Hand-written MCP server" risk.
- `src/bootstrap.php`, `src/Config.php`, `tests/run.php`, `tests/lib/assert.php`, `init.sh` — runner auto-requires `tests/lib/*.php`; `init.sh` lints every `.php` including `mcp/`.
- `docs/specs/api-post-json-router.md` — style reference (contract table, pure dispatcher + thin entry point).
- `docs/technical-discovery.md`, `CONTEXT.md` — already describe the MCP server as built here; no change needed.

### Existing Patterns To Follow

- Pure core + thin entry point (`App\Api\Router` / `public/api/index.php`); `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR`; one log line for unexpected throwables, no payloads logged.
- `declare(strict_types=1)`, `final` classes, `App\` namespace mapped to `src/`.
- Tests: plain PHP files returning `array<string, callable>`, `assert_*` helpers, subprocesses stopped in `finally`.

### Current Gaps

- `src/Mcp/` and `mcp/` do not exist. No reusable stdio-child test helper outside `spikes/` (spike code is throwaway and must not become a product-test dependency).

## Technical Approach

1. `src/Mcp/ToolProvider.php` (interface) and `src/Mcp/Server.php` implementing the contract above: a private `dispatch()` per method, a private `error($id, $code)` builder, constants for the supported versions and server info. `handleLine()` wraps decode (`JsonException` → `-32700`), `handle()` and encode in a `try`/`catch (Throwable)` → `-32603`.
2. `mcp/server.php`: the transport above, under 40 lines.
3. `tests/lib/stdio_child.php`: generic helpers adapted from the spike's **socket** path only: `stdio_child_start(array $argv, string $cwd, array $extraEnv = [])` (array-form `proc_open`, `['socket']` for stdin/stdout, stderr to a temp file, `array_merge(getenv(), $extraEnv)`, non-blocking ends), `stdio_child_send(&$child, string $raw, float $timeout)`, `stdio_child_read_line(&$child, float $timeout)` (`stream_select` deadline, `"\n"` buffer), `stdio_child_stop(&$child, float $grace = 2.0): array{exit:int, leftover:string, stderr:string}` (close stdin, drain stdout to EOF within the grace, wait, `proc_terminate` if still running, `proc_close`, delete the temp file; safe to call twice). Function names must not collide with `spike_stdio_*` (both files are loaded by the runner).
4. `tests/mcp/server_test.php` (in-process, Scenarios 2-6) and `tests/mcp/stdio_test.php` (CLI, Scenario 1; every read 5 s deadline; `stdio_child_stop` in `finally`).
5. Docs (below), then bookkeeping.

## Expected File Changes

- `src/Mcp/ToolProvider.php` — create.
- `src/Mcp/Server.php` — create.
- `mcp/server.php` — create.
- `tests/lib/stdio_child.php` — create.
- `tests/mcp/server_test.php`, `tests/mcp/stdio_test.php` — create.
- `ARCHITECTURE.md`, `CONSTRAINTS.md`, `docs/risks-and-open-questions.md` — update (below).
- `feature_list.json` — only the `mcp-server-handshake` entry (status, evidence, notes).
- `PROGRESS.md` — append only a `### mcp-server-handshake (implementer, <date>)` section; do not edit "Current Verified State" or other sections.

## Visual Design Impact

- UI involved: no. Design source: not applicable.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update — layout (`src/Mcp/Server.php`, `ToolProvider.php`, `mcp/server.php` no longer "reserved"; `tests/lib/stdio_child.php`) and a short "MCP Server" section: framing, supported versions and negotiation, methods, error rules, stateless, `ToolProvider` seam, no config/DB yet, how a client starts it (`C:/xampp/php/php.exe <repo>/mcp/server.php`).
- `CONSTRAINTS.md`: update — one rule: code under `src/Mcp/` MUST NOT perform I/O (no output, STDIN/STDOUT/STDERR, files, `error_log`, `exit`); diagnostics go through the injected logger. Reason: ADR 0002 one protocol for stdio and a future HTTP transport; enforced by `tests/mcp/server_test.php`. Existing STDOUT and `proc_open` rules unchanged.
- `AGENTS.md`: not needed — workflow and startup path unchanged.
- `docs/risks-and-open-questions.md`: update — Research Task 2 / "Research Task 2 status": the `initialize` + `tools/list` part is done by this feature; "Hand-written MCP server" risk: handshake implemented and tested, real-client check pending in `mcp-read-tools`.
- `docs/technical-discovery.md`, `CONTEXT.md`, ADRs: not needed — they already describe this design.

## Implementation Plan

1. Run `./init.sh` to confirm the baseline (expect 63 tests, 0 failures). The database `hm_mcp_server_handshake` already exists and `config/config.php` names it; this feature adds no DB work.
2. Write `ToolProvider` and `Server`, then `tests/mcp/server_test.php`; iterate with `php tests/run.php tests/mcp/server_test`.
3. Write `mcp/server.php`, `tests/lib/stdio_child.php`, `tests/mcp/stdio_test.php`; iterate with `php tests/run.php tests/mcp/stdio_test`.
4. Manual smoke (Verification Plan), docs, bookkeeping, final `./init.sh`.

## Implementation Tasks

- [ ] `src/Mcp/ToolProvider.php` interface.
- [ ] `src/Mcp/Server.php`: rules 1-9, `initialize` / `ping` / `tools/list`, version constant, `stdClass` for empty objects, id type preserved.
- [ ] `mcp/server.php` thin transport (script-relative bootstrap, CRLF strip, blank-line skip, STDERR logger, exit 0 on EOF).
- [ ] `tests/lib/stdio_child.php` socket helpers with deadlines and `finally`-safe stop.
- [ ] `tests/mcp/server_test.php` covering Scenarios 2-6.
- [ ] `tests/mcp/stdio_test.php` covering Scenario 1.
- [ ] Negative checks (temporary, reverted): add an `echo` to the transport's startup → stdio test fails; break negotiation → server test fails.
- [ ] Docs updates; feature entry and appended PROGRESS section.

## Verification Plan

- `./init.sh` (Git Bash, repo root) → syntax check 0 errors, all tests pass (63 baseline + new), `== Gate passed ==`, exit 0. It starts no long-running process. Live DB tests use `hm_mcp_server_handshake` (already created); no other database is touched. Port 8115 is not needed (no HTTP in this feature).
- `php tests/run.php mcp` → only the new MCP tests, 0 failures; the CLI test finishes in a few seconds.
- Manual smoke from another directory (Git Bash):
  `cd /c/Users/mgarcia/AppData/Local/Temp && printf '%s\n' '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"manual","version":"0"}}}' '{"jsonrpc":"2.0","method":"notifications/initialized"}' '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' '{bad' | php /c/Users/mgarcia/Desktop/mgl/Dev/devexpertai-project-worktrees/mcp-server-handshake/mcp/server.php 2>stderr.txt; echo "exit=$?"`
  → exactly 3 STDOUT lines (initialize result, `{"tools":[]}`, `-32700`), `exit=0`, `stderr.txt` expected empty (record any content; delete the file afterwards).
- `tasklist //FI "IMAGENAME eq php.exe"` after the test runs → no leftover `php.exe` from the tests.
- E2E: no browser/E2E harness applies; the CLI stdio test is the end-to-end check of the transport. Real Claude Code / Desktop check is in `mcp-read-tools`.

## Evidence To Capture

- `./init.sh` summary lines (syntax count, test count, gate passed) and `php tests/run.php mcp` output.
- Manual smoke STDOUT lines and exit code; `tasklist` result.
- Negative-check outcomes (which test failed, then reverted).

## Validator Checklist

- [ ] Scope: no tools, no `tools/call` execution, no DB/config access, no key, no changes outside the Expected File Changes.
- [ ] `src/Mcp/` has no I/O; `mcp/server.php` writes only JSON-RPC lines to STDOUT and bootstraps relative to its own file.
- [ ] Scenarios 1-6 pass; error codes and id handling match the rules table exactly; `{}` (not `[]`) for empty objects.
- [ ] CLI test follows CONSTRAINTS.md: array-form `proc_open`, socket descriptors, deadline on every read/write, stderr to a file, merged env, stop in `finally` with `proc_terminate` fallback; no leftover `php.exe`.
- [ ] `ToolProvider` seam exists and is tested with a fake provider.
- [ ] Docs updated as listed; only this feature's `feature_list.json` entry changed; PROGRESS only appended.
- [ ] `./init.sh` exit 0; no commit or push by the implementer.

## Open Questions

- Newer MCP protocol versions after `2025-11-25` are not known to the planner. Negotiation answers the newest supported version, which a client may reject; if Claude Code or Desktop rejects it, `mcp-read-tools` (which runs the real-client check) adds the version. Not blocking.
