# Feature Implementation Spec: Configurable Anthropic Messages provider adapter

## Source Feature

- `id`: ai-messages-adapter
- `area`: ai
- `depends_on`: spike-llm-tool-calling (accepted 2026-12-03; DevExpert only, Anthropic not run)
- `status`: not_started (at planning time, 2026-12-04)
- `source`: `feature_list.json`

## Goal

Build the AI connector's provider layer: a provider interface (`App\Llm\LlmProvider`) and **exactly one** implementation, the Anthropic Messages adapter (`App\Llm\AnthropicMessagesProvider`). It is written in plain PHP with cURL and no libraries. It sends one Messages request (system, messages, tools) to the provider chosen in config and returns the parsed content blocks. The adapter applies the spike findings (`docs/risks-and-open-questions.md`, "Spike findings: LLM tool calling", `spikes/llm-tool-calling/`):

- it echoes assistant content back unchanged, `thinking` blocks included;
- it iterates every block;
- it treats `tool_use` ids as opaque strings;
- it keeps empty JSON objects as `{}`;
- it ignores unknown fields.

Switching provider is a config change only (`llm.default_provider`, `llm.providers.<name>`).

## Non-Goals

- No agent loop, iteration cap, prompt, final-JSON parsing, `ToolRegistry` calls or AI Prefill log (`ai-agent-loop`, `api-work-order-inference`).
- No API endpoint, UI, `public/` file, DB access or schema change. No OpenAI-compatible adapter (only the interface leaves room for one). No streaming, retries, `tool_choice` or prompt caching.
- No changes to `spikes/` (throwaway, never used by app code), `init.sh`, `tests/run.php`, `src/Tools/`, `src/Mcp/`, `mcp/`, `.claude/`, `.agents/`, `config/config.php`.

## Job Story

When AI Prefill needs to talk to an LLM,
I want one tested adapter that speaks the Messages format to whichever provider config selects,
so the agent loop can run tool rounds without knowing URLs, keys, headers or provider quirks.

## Users And Permissions

- No end-user surface. Developers and agents only. Later the `ai-agent-loop` code calls the adapter in-process. API keys stay only in the git-ignored `config/config.php`.

## Acceptance Scenarios

### Scenario 1: Request shape (stub transport)
Given a provider config `{base_url, api_key, model, auth, max_tokens, timeout_seconds}`
When `send($system, $messages, $tools)` runs
Then the transport gets one POST:
- URL `rtrim(base_url,'/') . '/v1/messages'`.
- Headers exactly `content-type: application/json`, `anthropic-version: 2023-06-01`, the auth header and `expect:`. The auth header is `x-api-key: <key>` for `auth` `x-api-key`, or `authorization: Bearer <key>` for `bearer`.
- Body keys in order `model`, `max_tokens`, `system`, `tools`, `messages`. `system` is omitted when `''` and `tools` is omitted when `[]`.
- Each tool is `{"name","description","input_schema"}`. An empty `properties` encodes as `{}`.
- The transport also gets `timeout_seconds`.

### Scenario 2: Parsing every block
Given a 200 response with content `[thinking, tool_use, text]` (the spike's DevExpert shape), a 133-char `call_...` id, `input: {}`, `stop_details: null`, `usage.cache_read_input_tokens` and one unknown block type
When it is parsed
Then `LlmResponse` has:
- `stopReason` `tool_use`;
- `blockTypes` `['thinking','tool_use','text', '<unknown>']` in order;
- one `LlmToolUse` whose `id` is byte-identical, whose `name` is `list_locations` and whose `input` is `[]`;
- `text` holding the concatenation of the text blocks;
- `model` set to the echoed value;
- `usage` holding only integer fields;
- `rawContent` with all four blocks.

Unknown fields and block types cause no error. Two `tool_use` blocks are returned in order.

### Scenario 3: Echo unchanged
Given that response
When the next request is sent with `LlmMessage::assistant($response)` and `LlmMessage::toolResults([...])`
Then the request's assistant `content` JSON equals the received `content` JSON re-encoded with the same flags. That includes `thinking` with its `signature`, `"input":{}` and nested `{"a":{}}`. The user turn carries one `{"type":"tool_result","tool_use_id":<same id>,"content":<string>}` per result, with `"is_error":true` only for error results.

### Scenario 4: Provider selected by config only
Given two configs that differ only in `llm.default_provider` (and the providers' values)
When `LlmProviderFactory::fromConfig($config)` builds the provider and sends the same messages
Then URL, auth header and model follow the config. No code changes. An explicit name (`fromConfig($config, 'devexpert')`) overrides the default.

### Scenario 5: Config errors are explicit and key-free
Given any of these:
- an unknown or non-string provider name or `default_provider`;
- `base_url` missing, empty, `CHANGE_ME` or not `https://`;
- `api_key` or `model` missing, empty or `CHANGE_ME`;
- `auth` not `x-api-key`/`bearer`;
- `max_tokens` or `timeout_seconds` present but not an integer in range.

When the factory runs
Then it throws `LlmException` (`kind` `config`) naming only the config key path (e.g. `llm.providers.anthropic.api_key`). It never includes the value. The transport is never called. If `max_tokens` is absent it is 1024, and if `timeout_seconds` is absent it is 60.

### Scenario 6: Errors are controlled and never leak the key
Given any of these:
- HTTP 401 whose body echoes the key;
- HTTP 500 with a non-JSON body;
- 200 with invalid JSON, no `content`, `content` not a list, or a `tool_use` without a string `id`/`name` or with a non-object `input`;
- a transport exception whose message contains the key;
- a request that cannot be encoded (invalid UTF-8).

When `send()` runs
Then it throws `LlmException` with `kind` `http` (with `httpStatus`), `response`, `transport` or `request`. The message is a fixed English text with no response body and no key. No retry happens, and in the encode case the transport is never called.

### Scenario 7: Real cURL path, offline
Given a short-lived local `php -S` fixture
When `CurlTransport::post()` sends to it
Then:
- it gets the status and body back;
- the header names and body arrive as sent;
- a 302 is returned as is, with no redirect followed;
- a fixture that sleeps longer than `timeout_seconds` raises `LlmException` `transport` within timeout + 2 s;
- a closed port raises `transport`.

No external host is contacted.

### Scenario 8: Manual live check (DevExpert only, at most 2 requests)
Given this worktree's `config/config.php` with a real DevExpert key
When the throwaway scratch check runs (see Verification Plan)
Then request 1 (one static tool) returns `tool_use` and request 2 (echo + `tool_result`) returns final text, using the real adapter and `CurlTransport`. Anthropic is recorded **"not run"**: building it throws the `config` error for `api_key`/`model` `CHANGE_ME`, and no request is sent.

## Repository Research

### Files Inspected

- `docs/risks-and-open-questions.md`: spike findings (bearer on DevExpert, `x-api-key` on Anthropic, thinking blocks, block order, `call_...` ids, `{}` vs `[]`, unknown fields), Anthropic not-run risk.
- `spikes/llm-tool-calling/client.php`, `run.php`, `evidence/devexpert-20261203-194523.txt`: the working request/headers/echo logic, the cURL options (TLS on, no verbose) and the real response bodies to reuse as test fixtures.
- `tests/spikes/llm_tool_calling_test.php`: stub-transport and fake-key patterns (`'test-key-' . bin2hex(random_bytes(8))`, secrets checked with `assert_true`, never `assert_same`).
- `config/config.example.php`, `src/Config.php`, `tests/bootstrap/config_test.php`: current `llm` shape (`default_provider`, `providers.{anthropic,devexpert}.{base_url,api_key,model}`) and its pinned key-path test.
- `src/Tools/Tool.php`, `src/Tools/ToolRegistry.php`: `Tool` (`name`, `description`, `inputSchema` with `stdClass` for empty objects, `forPrefill`); `prefillTools()` for the later loop.
- `CONSTRAINTS.md` (LLM HTTP rule, secrets, tests), `ARCHITECTURE.md`, `docs/technical-discovery.md` ("LLM providers"), `docs/adr/0001-*.md`, `tests/run.php`, `tests/lib/assert.php`, `tests/lib/dev_server.php`, `feature_list.json`, `PROGRESS.md`.
- Not inspected, by rule: `config/config.php`. Whether it holds `auth`, `max_tokens` or `timeout_seconds` is unknown, and the live check must not depend on it (see Verification Plan).

### Existing Patterns To Follow

- `App\` autoload from `src/`; `final`/`readonly` value classes; lazy `fromDefaultConfig()` that loads `Config::loadDefault()` only when called.
- Tests: `tests/<area>/*_test.php` returning `array<string, callable>`. Test helpers go in closures or uniquely prefixed functions, because all test files share one process. Use `assert_throws`. Secrets are checked with `assert_true(!str_contains(...), 'label')`.
- Source scans as tests (e.g. `tests/mcp/server_test.php` no-I/O scan).

### Current Gaps

- No `src/Llm/`, no transport abstraction, no per-provider auth scheme. The spike hard-codes the auth scheme by provider name. Config has no `auth`, `max_tokens` or `timeout_seconds`.

## Technical Approach

Namespace `App\Llm` in `src/Llm/`. No I/O except `CurlTransport` and no logging; the caller logs.

- `LlmProvider` (interface): `name(): string` (config key), `model(): string`, `send(string $system, array $messages, array $tools): LlmResponse`. `$messages` is `list<LlmMessage>` and `$tools` is `list<LlmToolDefinition>`.
- `LlmProviderConfig` (final readonly):
  - Fields: `name`, `baseUrl`, `apiKey` (`#[\SensitiveParameter]`), `model`, `auth`, `maxTokens`, `timeoutSeconds`.
  - `fromConfig(array $config, ?string $name = null)` validates as in Scenario 5. The placeholder check uses `trim($v) === 'CHANGE_ME'`.
  - `__debugInfo()` redacts the key.
  - `max_tokens` is an int 1-32000 (default 1024). `timeout_seconds` is an int 1-300 (default 60).
- `LlmTransport` (interface): `post(string $url, list<string> $headers, string $body, int $timeoutSeconds): LlmHttpResponse` (`status`, `body`, `ms`).
- `CurlTransport` is the only `curl_*` user.
  - Options: `CURLOPT_POST`, `POSTFIELDS`, `RETURNTRANSFER`, `HTTPHEADER`, `CONNECTTIMEOUT` = min(10, timeout), `TIMEOUT` = timeout, `FOLLOWLOCATION` false, `PROTOCOLS` HTTP|HTTPS.
  - Forbidden: `CURLOPT_VERBOSE`, `CURLOPT_STDERR`, `CURLINFO_HEADER_OUT`, header capture, and any `SSL_VERIFY*` option (the defaults stay on).
  - On failure it throws `LlmException('transport')` with the curl errno and `curl_error`. The URL never contains the key.
- `LlmToolDefinition` (readonly): `name`, `description`, `inputSchema`. `fromTool(App\Tools\Tool)` is a convenience for the loop. If the schema is an empty array, it is sent as `stdClass`.
- `LlmMessage` (readonly, `role` + `content`):
  - `userText(string)`;
  - `assistant(LlmResponse)`, whose content is `$response->rawContent` unchanged;
  - `toolResults(list<LlmToolResult>)`.
- `LlmToolResult` (readonly): `toolUseId` (opaque string), `content` (string), `isError` (bool).
- `LlmToolUse` (readonly): `id`, `name`, `input` (associative array; `{}` becomes `[]`, which is fine for `ToolRegistry::call()`).
- `LlmResponse` (readonly): `stopReason` (string, `''` if absent), `text`, `toolUses`, `blockTypes`, `rawContent` (`list<stdClass>`), `model`, `usage` (`array<string,int>`), `latencyMs`.
- `LlmException extends RuntimeException`: `kind` (`config|request|transport|http|response`), `httpStatus` (`?int`). Every message passes through key redaction (`str_replace($key, '[REDACTED]', ...)`) as defense in depth.
- `AnthropicMessagesProvider` implements `LlmProvider`. Its constructor takes `(LlmProviderConfig, LlmTransport)`. `send()` works in this order:
  1. Build the body with `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR`. A `JsonException` becomes `request`.
  2. POST once.
  3. A status other than 200 becomes `http`, with `error.type` appended only when it is a short `[a-z_]+` string.
  4. Decode once with `json_decode($raw, false, 512, JSON_THROW_ON_ERROR)` (objects). Keep `content` as `rawContent`, then iterate every block. For a `tool_use` block, `input` must be `stdClass`; convert it with `json_decode(json_encode($input), true)`.
- `LlmProviderFactory`: `fromConfig(array $config, ?string $name = null, ?LlmTransport $transport = null): LlmProvider` (default transport `new CurlTransport()`) and `fromDefaultConfig(?string $name = null)`. It always builds the Anthropic adapter, the only format today.

## Expected File Changes

- `src/Llm/LlmProvider.php`, `LlmProviderConfig.php`, `LlmTransport.php`, `LlmHttpResponse.php`, `CurlTransport.php`, `LlmToolDefinition.php`, `LlmMessage.php`, `LlmToolResult.php`, `LlmToolUse.php`, `LlmResponse.php`, `LlmException.php`, `AnthropicMessagesProvider.php`, `LlmProviderFactory.php`: create.
- `tests/llm/provider_config_test.php`: create (Scenarios 4, 5, factory, defaults, `__debugInfo`).
- `tests/llm/anthropic_messages_provider_test.php`: create (Scenarios 1-3, 6, key-leak, `src/Llm` source scan). Use the spike evidence response shape, rewritten with fake ids and text.
- `tests/llm/curl_transport_test.php` + `tests/fixtures/llm-transport-docroot/index.php`: create (Scenario 7). The fixture echoes method, lowercase header **names**, `content-type`, `anthropic-version` and the body. It supports `?status=`, `?sleep=` and `?redirect=1`. It never echoes the auth header value.
- `config/config.example.php`: modify. Add `auth` (`x-api-key` for anthropic, `bearer` for devexpert), `max_tokens` 1024 and `timeout_seconds` 60 to both providers, with `CHANGE_ME` keys kept.
- `tests/bootstrap/config_test.php`: modify. Add the three new key paths per provider and assert the two `auth` values.
- Docs: see below. `feature_list.json` (this entry only) and `PROGRESS.md` (append this feature's section only).

## Visual Design Impact

- UI involved: no. Design source: not applicable. No new design artifact.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Add `src/Llm/` to the layout and the new fixture docroot under `tests/fixtures/`. Add a new "LLM Providers" section (interface, config keys and defaults, auth schemes, URL rule, echo/opaque-id/`{}` rules, error kinds, no logging) and a Verification bullet. Update the Config line to the new `llm` keys.
- `CONSTRAINTS.md`: update. Add one new rule: LLM calls go only through `App\Llm\LlmProvider`; `curl_*` only in `src/Llm/CurlTransport.php`; no output, logging or file I/O in `src/Llm/`; redirects never followed. Extend the existing LLM HTTP rule's scope to `src/Llm/` (enforced by the source scan).
- `AGENTS.md`: not needed (no workflow change).
- `docs/technical-discovery.md`: update the "LLM providers" bullets with per-provider `auth`, `max_tokens` and `timeout_seconds`, and point to `ARCHITECTURE.md`.
- `docs/risks-and-open-questions.md`: update. The Anthropic risk now also covers the adapter live check (still not run). Record the DevExpert adapter check result. Existing local `config/config.php` files need the new `auth` key.

## Implementation Plan

1. Value objects, `LlmException`, `LlmProviderConfig` with validation; config tests.
2. `LlmTransport`, `AnthropicMessagesProvider`, `LlmProviderFactory`; stub-transport tests (request, parse, echo, errors, leak, scan).
3. `CurlTransport` + local fixture test.
4. `config.example.php` + `config_test.php`; docs; `./init.sh`.
5. One manual DevExpert check (at most 2 requests); record Anthropic as not run; update `feature_list.json` / `PROGRESS.md`.

## Implementation Tasks

- [ ] Create the `src/Llm/` classes listed above with `declare(strict_types=1)` and docblocks that never quote a key.
- [ ] `LlmProviderConfig::fromConfig` with the Scenario 5 table; `#[\SensitiveParameter]`; `__debugInfo` redaction.
- [ ] Build the request body exactly per Scenario 1; keep `stdClass` where given; omit empty `system`/`tools`.
- [ ] Parse per Scenario 2 (all blocks, opaque ids, object decode, ignore unknowns); echo per Scenario 3.
- [ ] Errors per Scenario 6 with redaction; no retries; no body in messages.
- [ ] `CurlTransport` with only the allowed options; fixture docroot and transport tests (server stopped in `finally`).
- [ ] Source scan test over `src/Llm/`: no `CURLOPT_VERBOSE|CURLOPT_STDERR|CURLINFO_HEADER_OUT|SSL_VERIFY|FOLLOWLOCATION => true`, no `echo|print|var_dump|print_r|error_log|file_put_contents|fopen|STDERR|php://`, and `curl_` only in `CurlTransport.php`. No `spikes/` reference in `src/`.
- [ ] Update the example config, config test and docs; run the gate; manual check; record evidence.

## Verification Plan

- Database (only for the existing live DB tests in the gate): `hm_ai_messages_adapter`. Create it once if missing (AGENTS.md step 5); this feature needs no tables. Dev-server port 8118 is reserved for this worktree but not needed: no HTTP surface, and the transport test picks a free port.
- `php tests/run.php llm` → all new tests PASS. The filter also matches the spike tests, which stay green.
- `php tests/run.php config` → PASS with the new key paths.
- `./init.sh` → syntax check 0 errors, N tests 0 failures, `== Gate passed ==`, no long-running process. Zero live LLM calls (stub transport and local fixture only).
- Negative checks (temporary, reverted, checksums compared). Each must fail tests:
  - associative decode for `rawContent` (echo `[]`);
  - thinking blocks dropped from the echo;
  - only the first block parsed;
  - id trimmed or length-checked;
  - bearer/x-api-key swapped;
  - the key in an HTTP error message;
  - the redaction call removed;
  - `CURLOPT_VERBOSE` added;
  - `FOLLOWLOCATION` true;
  - `max_tokens` default dropped.
- **Manual live check (DevExpert only, 1 run, at most 2 requests, never retried).** Write a throwaway script in the session scratchpad, never committed.
  - Load the config **through PHP** (`App\Config::loadDefault()`). Never `cat`/`grep`/`head`/`tail` `config/config.php`, and never print, log or save any value from it except `db.name` if needed.
  - If `llm.providers.devexpert.auth` is absent, set it to `bearer` **in memory only** and record that it was absent. Do not edit `config/config.php`.
  - Build `LlmProviderFactory::fromConfig($config, 'devexpert')`. Send request 1 with one static read-only tool `list_locations` (hard-coded fake list, no DB) and the user text `Gotea el grifo del baño de la habitación 214.`
  - Only if `stopReason === 'tool_use'`, send request 2 with `LlmMessage::assistant($r1)` and one `tool_result`.
  - Print only: HTTP ok/kind, latency, stop reasons, block types, tool name, `id` length, `input` JSON, the first 200 chars of the final text and requests sent. Never headers, the key or the URL query.
  - Then `fromConfig($config, 'anthropic')`: expect `LlmException` `config`. Print its key path, record **Anthropic: NOT RUN (no key, user decision)** and send 0 requests. Do not try to obtain a key.
- `git status`: no `config/config.php`, no scratch script, no evidence containing a key.

## Evidence To Capture

- Gate output lines (files, tests, failures) and the `llm` / `config` filter counts.
- The negative-check list with the failing test names.
- The live DevExpert summary (requests 2/2 or 1/2, stop reasons, block types incl. `thinking`, echo accepted yes/no, final text excerpt, whether `auth` was overridden in memory) and the Anthropic "NOT RUN" line with its key path.
- A statement that no key or header value was printed or saved.

## Validator Checklist

- [ ] Only `src/Llm/`, the listed tests/fixture, `config/config.example.php`, `tests/bootstrap/config_test.php`, the listed docs, this feature's `feature_list.json` entry and an appended `PROGRESS.md` section changed. No agent loop, endpoint, `spikes/` or `config/config.php` change.
- [ ] Scenarios 1-7 covered by passing tests with stub transport or local fixture; `./init.sh` passes with zero live LLM calls.
- [ ] Echo is byte-equivalent (thinking, `{}`), all blocks iterated, ids opaque, unknown fields ignored.
- [ ] Per-provider config with defaults; switching provider is config only; config errors name keys, never values.
- [ ] CONSTRAINTS LLM HTTP rule held (source scan passes; TLS on; no redirects); no key in any output, exception, log, test assertion message or saved file.
- [ ] Live evidence: DevExpert at most 2 requests; Anthropic recorded "not run", not "passed".
- [ ] Docs updated as listed; `feature_list.json` / `PROGRESS.md` limited to this feature.

## Open Questions

- **`auth` is required, with no default** (planner decision: a wrong default would give silent 401s). Existing local `config/config.php` files (main checkout, other worktrees) must add `'auth' => 'bearer'` for devexpert and `'x-api-key'` for anthropic before the adapter can use them. This is a manual user step after merge. The live check here uses an in-memory override only. If the user prefers a default, the alternative is `x-api-key`.
- Defaults `max_tokens` 1024 and `timeout_seconds` 60 are planner choices. `ai-agent-loop` / Research Task 3 may tune them per provider in config.
