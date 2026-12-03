# Risks and Open Questions

## Blocking Next Phase

None. Discovery is sufficient to plan the MVP slice. The first research task below should run before the AI connector is built in detail.

## Implementation-Time Questions

- **Editable fields:** which work order fields can a manual edit change? *Initial stance:* everything except creator, created at and description.
- **Anonymizing read results:** do the read tools need to anonymize private data (e.g. people's names) before results reach an LLM provider or an external MCP client? *Initial stance (user, 2026-12-01):* decide later. The PoC tools return only the fields they need, there is no work-order read tool, and every result passes through `ToolRegistry::call()`, where a filter can be added ([ADR 0002](adr/0002-in-process-read-tools-shared-with-mcp.md)).
- **Seed data:** resolved 2026-11-30. The user provided the typology tree, locations and technicians in `docs/seed-data.md`; technician passwords are individual and live only in `config/config.php`.

## Resolved

- **Token lifetime** (decided in `api-login`): 8 hours from `config auth.token_ttl_hours`, no refresh, no sliding expiry. Logging in again issues a new token; earlier tokens stay valid until they expire. Expiry is stored in UTC.
- **Test tooling** (decided in `bootstrap-project-skeleton`): plain PHP test scripts run by `php tests/run.php`. PHPUnit is not approved.
- **`proc_open` from Apache `mod_php`** (was open for `ai-agent-loop`): no longer needed. Since [ADR 0002](adr/0002-in-process-read-tools-shared-with-mcp.md) the app calls the read tools in-process and never starts a subprocess; only tests and MCP clients start `mcp/server.php`.
- **Stdio subprocess on Windows** (spike `spike-stdio-subprocess-windows`): works, with the transport and read strategy below. Findings follow.

### Spike findings: stdio subprocess on Windows

Measured 2026-11-30 on XAMPP PHP 8.2.0 ZTS x64 CLI (Windows 11), parent and child both `PHP_BINARY`, array-form `proc_open`, stderr to a temporary file. Code: `spikes/stdio-subprocess/` (`child.php` NDJSON echo child, `client.php` helpers, `run.php` demo); kept reproducible by `tests/spikes/stdio_subprocess_test.php` (14 tests, both transports, ~9 s in `./init.sh`).

- **Pipes (`['pipe','r']` / `['pipe','w']`) are unsafe to read naively.** `stream_select` on the child's stdout pipe returns 1 (readable) before anything was written, and returns 1 immediately (0 ms) when the child hangs: it gives neither readiness nor a timeout. `stream_set_blocking($pipe, false)` returns `false`, and a following `fgets` still blocks until data arrives (measured 2017 ms for a child that answered after 2 s; forever for a hung child).
- **Pipes can be read safely by polling `fstat($pipe)['size']`**, which returns the bytes waiting (0 before the response, 21 after it, 0 after reading), then `fread` exactly that many bytes, with a deadline and a `proc_get_status()['running']` check so a dead child is EOF, not a timeout. Cost: the poll sleeps (`usleep(10 ms)`) hit the Windows timer granularity, so a round-trip takes ~20-30 ms (median 22.8 ms, max 32 ms over 20). Writes to a pipe can only be blocking: they return once the child has read the bytes, but a child that stops reading its stdin would block the parent with no timeout.
- **Socket descriptors (`['socket']`, PHP >= 8.0) behave normally.** The child reads `STDIN` / writes `STDOUT` unchanged. `stream_select` returns 0 before writing, 1 when the response arrives, and 0 after exactly the timeout for a hung child (1004 ms for 1 s); `stream_set_blocking(false)` works on both ends, so writes also get a deadline. Round-trip median 0.1 ms (max 0.2 ms over 20).
- **Timings:** spawn to first response 57-78 ms (pipe and socket; up to ~200 ms on a cold start). `run.php` total (spawn, 3 round-trips, stop, `tasklist` check) ~340-440 ms.
- **Large messages:** a 256 KiB request echoed back as a 256 KiB response (75 ms pipe, 2 ms socket) and a 1 MiB response (37 ms pipe, 10 ms socket) arrived intact; no deadlock, because the parent reads while the child writes. Spanish UTF-8 (`ñandú en la 214`) round-trips byte-identical and responses contain no `\r` (PHP CLI does not translate `\n` on Windows).
- **Environment:** `proc_open` with `getenv()` merged with `['SPIKE_TOKEN' => 'spike-dummy']` reaches the child (`present: true`, value equal) and the parent's `PATH` is kept. Never pass only the extra variables: a replaced environment loses `SystemRoot` and friends on Windows.
- **Stopping:** closing the child's stdin makes a well-behaved child exit 0 by itself (8-28 ms). A hung child needs `proc_terminate`: it is gone at once (8 ms) and its exit code is 255. `proc_close` **waits** for the child to exit: without `proc_terminate`, stopping a child stuck in a 30 s sleep blocked the parent ~29 s (negative check). A child that dies is seen as EOF in ~73 ms and its exit code (3) is kept. `proc_get_status()` reports the real exit code only on the first call that sees the process stopped, so record it there (later calls and `proc_close` may return -1).
- **No orphans:** after every graceful stop, forced stop and dead child, `tasklist /FI "PID eq <pid>" /FO CSV /NH` no longer lists the PID (match `"<pid>"` in the CSV row: the "no tasks" message is localized). When the parent itself is killed (`proc_terminate` on the parent, as `taskkill /F`), its child, blocked on `fgets(STDIN)`, gets EOF and exits within ~0.5 s on both transports.
- **Recommendation for a parent of a stdio child** (originally the MCP client of `ai-agent-loop`; since ADR 0002 only tests that start `mcp/server.php`): use **socket descriptors** for the child's stdin and stdout (`['socket']`), non-blocking on both ends, with `stream_select` and a per-request deadline for writes and reads, an internal buffer split on `"\n"`, stderr to a file (or `NUL`), the environment as `getenv()` plus any extra variables, and a stop that closes stdin, waits a short grace period, then `proc_terminate`s, all in `finally`. Fallback if sockets ever fail: pipes with `fstat` size polling as above (slower, blocking writes).
- **Research Task 2 status:** the transport part is answered here. Starting `php mcp/server.php` and completing `initialize` + `tools/list` is done by `mcp-server-handshake` (2026-12-01): `tests/mcp/stdio_test.php` starts the real script from the temp directory over socket descriptors, runs the handshake, gets only JSON-RPC lines on STDOUT and sees exit 0 on STDIN EOF.

## Later / Not MVP

- Hosting deployment, and with it a PWA and an HTTP MCP transport (one more entry file plus real authentication, ADR 0002).
- A `SELECT`-only MariaDB user for `mcp/server.php` (optional hardening in ADR 0002).
- Per-endpoint permissions and several roles.
- An OpenAI-compatible LLM adapter.
- Reopening closed work orders.
- Assignee suggestions by specialty or workload.

## Assumptions

- Descriptions are written in Spanish.
- Typology names and location names are distinctive enough for an LLM to match them through read-tool lookups.
- All users can see and edit all work orders.
- Response times of about 15 seconds are acceptable for AI Prefill on mobile.

## Risks

- **Tool calling on DevExpert inference is undocumented,** and the `chat` alias's backing model can change. Prefill may fail or behave inconsistently on that provider.
- **Hand-written MCP server:** the handshake (`initialize` with version negotiation, `ping`, `tools/list`, JSON-RPC errors) is implemented and tested by `mcp-server-handshake`, but only against our own tests. It must still satisfy real clients (Claude Code, Claude Desktop); that check, and adding a newer protocol version if a client rejects `2025-11-25`, belong to `mcp-read-tools`. The app itself needs no MCP client ([ADR 0002](adr/0002-in-process-read-tools-shared-with-mcp.md)).
- **Latency:** several tool-call rounds per prefill could exceed the 15-second target.
- **Quota and key expiry** on DevExpert can block evaluation runs.
- **Hallucinated IDs** if backend validation is skipped. That validation is mandatory.
- **`Authorization` header under XAMPP mod_php unverified** (from `api-token-guard`): Apache with mod_php may not pass `Authorization` to PHP. `public/api/.htaccess` copies it into the environment and `Request::headersFromServer` reads `REDIRECT_HTTP_AUTHORIZATION`, but this was tested only with `php -S` (the XAMPP Alias serves the main checkout, and there is no production protected endpoint yet). Check after `api-location-catalog` is merged: at `http://localhost/devexpertai/api/<endpoint>`, a valid Bearer token gets 200 and no header gets 401. If it still fails, add `CGIPassAuth On` or `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1` to the Alias snippet.

## Research Tasks

1. A tool-calling spike: send one Messages request with a tool definition to both providers and confirm that `tool_use` and `tool_result` round-trip correctly.
2. A stdio spike: PHP `proc_open` starts `php mcp/server.php` on XAMPP Windows, completes the initialize and tools/list exchange, and shuts down cleanly. *Transport part done* (`spike-stdio-subprocess-windows`, see Resolved); the initialize/tools/list part is done by `mcp-server-handshake` (2026-12-01). Since ADR 0002 the app does not start the server; tests and MCP clients do.
3. Measure prefill latency on 3–5 samples per provider before building the UI.
