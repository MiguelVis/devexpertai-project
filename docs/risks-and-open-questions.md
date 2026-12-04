# Risks and Open Questions

## Blocking Next Phase

None. Discovery is sufficient to plan the MVP slice. The first research task below should run before the AI connector is built in detail.

## Implementation-Time Questions

- **Editable fields:** which work order fields can a manual edit change? *Initial stance:* everything except creator, created at and description.
- **Anonymizing read results:** do the read tools need to anonymize private data (e.g. people's names) before results reach an LLM provider or an external MCP client? *Initial stance (user, 2026-12-01):* decide later. The PoC tools return only the fields they need, and every result passes through `ToolRegistry::call()`, where a filter can be added. Since 2026-12-03 the MCP-only work-order tools return free-text descriptions and people's names as is, so this question matters as soon as real data reaches Claude Code / Claude Desktop ([ADR 0002](adr/0002-in-process-read-tools-shared-with-mcp.md)).
- **Seed data:** resolved 2026-11-30. The user provided the typology tree, locations and technicians in `docs/seed-data.md`; technician passwords are individual and live only in `config/config.php`.

## Resolved

- **Token lifetime** (decided in `api-login`): 8 hours from `config auth.token_ttl_hours`, no refresh, no sliding expiry. Logging in again issues a new token; earlier tokens stay valid until they expire. Expiry is stored in UTC.
- **Test tooling** (decided in `bootstrap-project-skeleton`): plain PHP test scripts run by `php tests/run.php`. PHPUnit is not approved.
- **`Authorization` header under XAMPP mod_php** (from `api-token-guard`): **works.** Checked 2026-12-03 after PR #22 in the main checkout (`poc-mvp` @ 0afd72d, database `hotel_maintenance`): through `http://localhost/devexpertai/api/`, `login` 200 with a token; `get-location-types` with `Authorization: Bearer <token>` 200 (3 types); `get-locations` 200 (67); without the header 401 `UNAUTHENTICATED`; unknown token 401; GET 405. The `public/api/.htaccess` pass-through is enough; no `CGIPassAuth` needed.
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

- **Tool calling on DevExpert inference** (spike `spike-llm-tool-calling`): **works**, with the caveats below. The Anthropic API round-trip was **not run** (no key; see Risks).

### Spike findings: LLM tool calling

Measured 2026-12-03 on XAMPP PHP 8.2.0 CLI, cURL 7.85.0 / OpenSSL 3.0.7 (TLS verification on, XAMPP CA bundle), plain `curl_*` calls. Code: `spikes/llm-tool-calling/` (`client.php` helpers, `run.php` CLI); evidence `spikes/llm-tool-calling/evidence/devexpert-20261203-194523.txt` (output plus redacted request/response bodies, no headers) and `evidence/anthropic-not-run.txt`; request/response handling kept reproducible offline by `tests/spikes/llm_tool_calling_test.php` (stub transport, 16 tests). One live run, **2 requests** spent.

- **DevExpert: works.** `POST https://inference.devexpert.io/v1/messages` with headers `content-type: application/json`, `anthropic-version: 2023-06-01` and `Authorization: Bearer <key>` (the bearer form worked first time; `x-api-key` was not tried). Body: `model` `chat`, `max_tokens` 512, a Spanish `system`, one tool `list_locations` with `input_schema` `{"type":"object","properties":{}}` (accepted), one user message.
  - Request 1: HTTP 200, 1640 ms, `stop_reason` `tool_use`, content blocks `[thinking, tool_use, text]`, `tool_use` `name` `list_locations`, `input` `{}`, usage 351 in / 69 out.
  - Request 2 (assistant content echoed unchanged, including the `thinking` block, plus a user message with one `tool_result` carrying the same `tool_use_id` and the tool's JSON string as `content`): HTTP 200, 1492 ms, `stop_reason` `end_turn`, blocks `[text]`, usage 226 in + 256 `cache_read_input_tokens` / 70 out.
  - Grounding: the final text named `ID: 37`, `Nombre: 214`, `Tipo: Habitación`, values that only the tool result contained.
- **Caveats for `ai-messages-adapter` / `ai-agent-loop`:**
  - **Unrequested `thinking` blocks.** DevExpert returned a `thinking` block (with a `signature` starting `litellm_encrypted_reasoning:`) although the request asked for none. Echoing it back unchanged was accepted; stripping it was not tested. Echo the assistant `content` array as received.
  - **Block order is not fixed:** the `text` block came **after** the `tool_use` block. Iterate all blocks; do not assume the first is text.
  - **`tool_use` ids are not `toolu_...`:** they look like `call_<base64-like>`, 133 characters. Treat ids as opaque strings: no format or length check, and do not size any stored field for short Anthropic-style ids.
  - **Empty input `{}` vs PHP arrays:** `json_decode(..., true)` turns `{}` into `[]`, which re-encodes as `[]`. The spike decodes the response a second time as objects for the echo, so request 2 carried `"input":{}`. The adapter must keep empty objects as objects when echoing content (and when sending `properties`).
  - **`model` echoes the alias `chat`**, not the backing model. The response `id` (`resp_` + base64) decodes to `litellm:custom_llm_provider:openai;...`: DevExpert is a LiteLLM proxy translating the Messages format to an OpenAI-style backend. The backing model is unknown and can change (risk below).
  - **Extra/unfamiliar fields:** `stop_details: null` at top level; `usage.cache_read_input_tokens` on the second request. Ignore unknown fields.
  - **Free-form final text:** without a JSON instruction the model answered in Markdown and asked a follow-up question. The prefill prompt must demand the fixed JSON result, and the backend must validate it.
  - **Not observed:** parallel `tool_use` blocks (one tool was offered; the spike sends one `tool_result` per `tool_use` in one user message, covered by the stub test), `tool_choice`, errors, rate limits. One sample only: no claim about consistency across runs.
- **Latency:** ~1.5-1.6 s per request, ~3.1 s for one tool round plus the final answer. Several tool rounds per prefill (location, L1/L2/L3, assignee) would likely stay within the 15 s target, but Research Task 3 still has to measure it.
- **Anthropic API: not run** (user decision 2026-12-03: no key in `config/config.php`, `api_key` and `model` are `CHANGE_ME`). The script detects the placeholder, sends no request and exits 3. Same request code, with `x-api-key: <key>` instead of the bearer header. See Risks.
- **Adapter check on DevExpert** (`ai-messages-adapter`, 2026-12-04): the real `App\Llm\AnthropicMessagesProvider` + `CurlTransport`, one manual run, **2 requests**: request 1 `tool_use`, blocks `[thinking, tool_use]` (no trailing text this time), `call_...` id of 133 chars, input `{}`; request 2 with the echoed assistant content (thinking included) and one `tool_result` → `end_turn`, blocks `[thinking, text]`, final text names id 37 / `214`. So `thinking` can also precede the final text. Anthropic: not run (the factory throws the `config` error for `llm.providers.anthropic.api_key`, no request).
- **Agent loop check on DevExpert** (`ai-agent-loop`, 2026-12-04): `App\Prefill\PrefillAgent` with the real provider and `ToolRegistry::fromDefaultConfig()` on the seed reference data (`db/schema.sql` + `db/seed.sql`), one run, **2 requests**, description `El aire de la 214 no enfría, asígnamelo`, creator 1. Request 1 asked for **three parallel tool uses** in one response (`list_locations {}`, `list_assignable_users {}`, `list_typologies {"level":3}`); request 2 ended `end_turn` with the fixed JSON: location 34 (`214`), L1/L2/L3 1/1/1 (`AC no enfría`), assignee 1 (the creator), one Spanish note. Latency 3750 ms in total; usage 4718 in / 212 out / 1024 cache-read tokens (the full L3 list and 67 locations make the second request large). Parallel `tool_use` blocks are therefore real on DevExpert, not only in the stub tests. One sample only. Anthropic: not run (no key).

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

- **DevExpert's `chat` alias can change behind us.** Tool calling works there (measured 2026-12-03, see Spike findings: LLM tool calling), but it is undocumented, served through a LiteLLM proxy to an unknown OpenAI-style backend, and adds unrequested `thinking` blocks. A backend change could break tool calling or change block shapes; one sample says nothing about consistency.
- **Anthropic API round-trip not run** (no key; user decision 2026-12-03). Tool calling on the Anthropic API is expected to work (it is the reference format), but the `x-api-key` path is unverified. Once a real `llm.providers.anthropic.api_key` and `model` are in `config/config.php`, run `php spikes/llm-tool-calling/run.php --provider=anthropic --save` (2 requests) and record the result here. The same gap covers the `ai-messages-adapter` live check (2026-12-04: DevExpert passed, Anthropic not run): once a key exists, also run one adapter round-trip with `LlmProviderFactory::fromConfig($config, 'anthropic')`.
- **Existing local `config/config.php` files lack `auth`** (since `ai-messages-adapter`, 2026-12-04). `llm.providers.<name>.auth` is required with no default (a wrong default would give silent 401s), so every existing config (main checkout, other worktrees) must add `'auth' => 'bearer'` to `devexpert` and `'auth' => 'x-api-key'` to `anthropic` before the adapter can build those providers; without it the factory throws a `config` error naming `llm.providers.<name>.auth`. Manual user step after merge; `max_tokens` / `timeout_seconds` are optional.
- **Hand-written MCP server:** the handshake (`initialize` with version negotiation, `ping`, `tools/list`, JSON-RPC errors) is implemented and tested by `mcp-server-handshake`, but only against our own tests. `mcp-read-tools` added `tools/call` (three read tools, argument errors and failures as `isError` results), tested in-process and over stdio, again only by our own tests. Still open, as a post-merge step of `mcp-read-tools` that does not block its acceptance: registering the server in a real client (`claude mcp add hotel-maintenance -- C:/xampp/php/php.exe <repo>/mcp/server.php` or Claude Desktop), listing the tools and running one; if a client rejects `2025-11-25` or the result shape, that is a follow-up. The app itself needs no MCP client ([ADR 0002](adr/0002-in-process-read-tools-shared-with-mcp.md)).
- **Latency:** several tool-call rounds per prefill could exceed the 15-second target. First agent-loop sample (`ai-agent-loop`, DevExpert, 2026-12-04): 3.75 s for one round of three parallel tool calls plus the final answer. The cap of 6 requests bounds the worst case to about 6 × the per-request latency plus tool time (roughly 10-12 s at the measured ~1.5-2 s per request); `timeout_seconds` (default 60) applies per request, so a slow provider could still exceed 15 s. Research Task 3 still has to measure 3-5 samples.
- **Quota and key expiry** on DevExpert can block evaluation runs.
- **Hallucinated IDs** if backend validation is skipped. That validation is mandatory.

## Research Tasks

1. A tool-calling spike: send one Messages request with a tool definition to both providers and confirm that `tool_use` and `tool_result` round-trip correctly. *DevExpert done* (`spike-llm-tool-calling`, 2026-12-03: works, see Resolved); *Anthropic not run* (no key, see Risks).
2. A stdio spike: PHP `proc_open` starts `php mcp/server.php` on XAMPP Windows, completes the initialize and tools/list exchange, and shuts down cleanly. *Transport part done* (`spike-stdio-subprocess-windows`, see Resolved); the initialize/tools/list part is done by `mcp-server-handshake` (2026-12-01). Since ADR 0002 the app does not start the server; tests and MCP clients do.
3. Measure prefill latency on 3–5 samples per provider before building the UI.
