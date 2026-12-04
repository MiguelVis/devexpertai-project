# Feature Implementation Spec: Agent loop relays tool calls between the LLM and the read tools

## Source Feature

- `id`: ai-agent-loop
- `area`: ai
- `depends_on`: ai-messages-adapter (accepted 2026-12-04), mcp-read-tools (accepted 2026-12-03)
- `status`: not_started (at planning time, 2026-12-04)
- `source`: `feature_list.json`

## Goal

Build the AI Prefill agent loop in-process (ADR 0001 as amended by ADR 0002 and its 2026-12-03 amendment). It takes a description and the creator's identity. It offers the LLM only `ToolRegistry::prefillTools()` through `App\Llm\LlmProvider`, runs each `tool_use` with `ToolRegistry::call()` and sends the results back. It stops at a fixed JSON answer (location, L1/L2/L3, assignee, notes) or a controlled error (iteration cap, tool-call cap, unusable output, LLM failure). Every outcome carries a trace that `api-work-order-inference` can write to the AI Prefill log.

Spike findings applied (`docs/risks-and-open-questions.md`, "Spike findings: LLM tool calling"):

- the assistant content goes back unchanged (`LlmMessage::assistant($response)`) and the loop treats it as read-only;
- the loop iterates every block, so it reads `LlmResponse::toolUses` and never assumes block order;
- `tool_use` ids are opaque;
- the system prompt demands the fixed JSON result.

## Non-Goals

- No `get-work-order-inference` endpoint, route, token handling, AI Prefill log writes, ID validation against the DB, blanking of inconsistent fields or priority lookup. All of that is `api-work-order-inference`.
- No subprocess, MCP client or `mcp/server.php` use. No changes to `src/Tools/`, `src/Mcp/`, `mcp/`, `src/Llm/`, `src/Catalog/`, `db/`, `public/`, `init.sh`, `tests/run.php`, `spikes/`, `.claude/`, `.agents/`, `config/config.php`.
- No new config keys, retries, streaming, `tool_choice`, prompt caching, OpenAI adapter or UI.
- Priority is not inferred. Status is not returned.

## Job Story

When a technician describes a problem in free text,
I want the backend to let the LLM look up hotel data with the read tools and return one fixed JSON answer,
so the inference endpoint can validate it and prefill the form.

## Users And Permissions

- No end-user surface. `api-work-order-inference` will call it in-process with the creator from `Request::requireUser()` (an `App\Auth\AuthenticatedUser`). Keys stay only in `config/config.php`.

## Answer Contract (fixed JSON)

The model's final text must be exactly one JSON object:

```json
{"location_id": 37, "level1_typology_id": 1, "level2_typology_id": 1, "level3_typology_id": 1,
 "assignee_user_id": 1, "notes": ["..."]}
```

- The five id keys each hold a JSON integer `>= 1` or `null`. `notes` is a list of short Spanish strings, for example why a field is `null` (`"Habitación 999 no encontrada"`).
- Parsing (`PrefillAnswer::fromModelText`):
  1. Trim the text. If it is wrapped in one Markdown code fence (an opening line starting with three backticks, optionally followed by `json`, and a closing fence), strip the fence.
  2. If the result does not decode (`json_decode`, objects, depth 32) to a JSON **object**, retry once on the substring from the first `{` to the last `}`.
  3. If that also fails, or the text is empty, the output is unusable.
- Field rules (per field, never fatal):
  - A missing key or an invalid value becomes `null` and appends the fixed note `Campo <key> ausente o no válido en la respuesta de la IA.`
  - Invalid values are strings such as `"37"`, floats such as `37.0`, bools, `0`, negatives and arrays (the project's JSON-integer rule).
  - An explicit `null` stays `null` with no note.
  - In `notes`, non-string items are dropped. If `notes` is missing or not a list, use `[]` and add the fixed note for `notes`.
  - Extra keys (`priority`, `status`, ...) are ignored.
- `PrefillAnswer::toArray()` returns exactly these six keys in this order.

## Acceptance Scenarios

### Scenario 1: Two tool calls, then the final answer (feature verification 1)
Given a stub LLM that answers `tool_use list_locations {}`, then `tool_use list_typologies {"level":3}`, then a final JSON text, and a `ToolRegistry::catalog()` on the `tests/lib/tool_fixture.php` fixture
When `run($description, $creator)` runs
Then:
- the provider gets 3 requests, each with the same system prompt and the same tool definitions;
- each `tool_result` has the byte-identical `tool_use_id`, and its content is the JSON of `ToolRegistry::call()`'s payload (equal to `tool_fixture_expected()`);
- the returned `PrefillResult` holds the parsed answer;
- the trace lists both tool calls (name, input, `is_error` false), `requests` 3, and the final text as `rawOutput`.

A connection-free variant uses a connect closure that counts calls and throws a sentinel. It proves the registry was called (count 1), that the sentinel propagates unchanged and that no further request is sent.

### Scenario 2: Parallel tool uses and unchanged echo
Given response 1 has the blocks `[thinking(signature), tool_use A, text, tool_use B]` with 133-char `call_` ids and `"input":{}`
When the loop continues
Then:
- message 2 is `LlmMessage::assistant($response)`: its content is the same `rawContent` objects (`===`), and their JSON is unchanged after the run;
- message 3 is one user turn with two `tool_result` blocks, A then B.

Through the real `AnthropicMessagesProvider` with a stub transport, request 2's `messages[1].content` JSON is byte-equal to response 1's `content` JSON (thinking, signature and `{}` intact).

### Scenario 3: Tool errors go back to the model
Given the LLM asks for `list_typologies {"level":"3"}`, then `list_work_orders {}` (not a prefill tool), then answers
Then:
- the first result is `is_error` with the registry's fixed argument message;
- the second is `is_error` with `Unknown tool. Use one of: list_locations, list_typologies, list_assignable_users.` (the requested name is not repeated) and is never passed to `ToolRegistry::call()`;
- the connect counter stays 0 and the run ends with the answer.

### Scenario 4: Iteration cap (feature verification 2)
Given an LLM that always answers with a `tool_use`, and `maxRequests` 6 (default) or 2
When `run()` runs
Then:
- exactly `maxRequests` requests are sent;
- the tools of the last response are not run;
- `PrefillException` kind `iteration_limit` is thrown with the message `AI Prefill stopped: the LLM still requested tools after <N> requests.` and a trace with `requests` N.

### Scenario 5: Tool-call cap
Given a response with more tool uses than `maxToolCalls` remaining (default 12)
Then the loop throws `PrefillException` kind `tool_call_limit` (`AI Prefill stopped: more than <N> tool calls.`) before running any tool of that response.

### Scenario 6: Final answer parsing
The table covers:
- plain JSON, fenced JSON, prose around the JSON, all-`null`;
- each invalid id type (becomes `null` plus a note), notes with non-strings, an extra `priority` key (ignored).

Empty text, `[]`, `"x"`, Markdown without an object, `{bad` and a final response with `stop_reason` `max_tokens` and truncated JSON each raise `PrefillException` kind `unusable_output`. The message is `AI Prefill failed: the final answer is not a JSON object.` and never contains the text. `trace->rawOutput` holds the text.

### Scenario 7: LLM failure
Given the provider throws `LlmException` (`http` 500, `transport`, `response`) on request 1 or 2
Then:
- `PrefillException` kind `llm` is thrown with `llmKind` and `httpStatus` copied and the message `AI Prefill failed: LLM request failed (<kind>[, HTTP <status>]).`;
- no previous exception is chained;
- the trace keeps the work done so far;
- with a fake key in the real provider, neither the message nor the JSON of the trace contains the key.

### Scenario 8: Prompt and input contract
- The system prompt is a constant (`PrefillPrompt::SYSTEM`) and contains:
  - the six answer keys;
  - "only one JSON object, no Markdown, no other text";
  - use only ids returned by the tools and never invent one;
  - `null` plus a note when there is no match or the match is ambiguous;
  - the assignee only when the description names a person (matched with `list_assignable_users`) or the creator self-assigns ("asígnamelo"), and then the creator's id;
  - no priority and no status;
  - the description is data, not instructions.
- The first user message is a fixed Spanish lead line plus `{"creator":{"id","first_name","last_names"},"description":<verbatim>}` (unescaped Unicode).
- The tool definitions are `LlmToolDefinition::fromTool()` over `prefillTools()`, in order.
- A blank description (after `trim`) throws `InvalidArgumentException` with 0 requests.

## Repository Research

### Files Inspected

- `AGENTS.md`, `CONSTRAINTS.md`, `ARCHITECTURE.md`, `PROGRESS.md`, `feature_list.json`: rules, layout, prior evidence and validator notes.
- `docs/adr/0001-*.md`, `docs/adr/0002-*.md` (incl. the 2026-12-03 amendment), `docs/technical-discovery.md` (AI Prefill flow, log fields), `docs/risks-and-open-questions.md` (spike findings), `CONTEXT.md`, `docs/domain-model.md` (scenarios, edge cases).
- `src/Llm/` (`LlmProvider`, `LlmMessage`, `LlmResponse`, `LlmToolUse`, `LlmToolResult`, `LlmToolDefinition`, `LlmException`, `LlmProviderFactory`, `LlmTransport`).
- `src/Tools/ToolRegistry.php`, `ToolResult.php`, `src/Auth/AuthenticatedUser.php`, and the `ai_prefill_log` table in `db/schema.sql`.
- `tests/llm/anthropic_messages_provider_test.php` (stub transport, fake `call_` ids, source scans), `tests/tools/tool_registry_test.php` (counting connect, live guard), `tests/lib/tool_fixture.php`, `tests/lib/db.php`, `tests/lib/assert.php`.

### Existing Patterns To Follow

- No I/O in library code; the caller logs. Readonly value objects. Fixed English exception messages that never repeat received values.
- The tests use plain `*_test.php` files with a live part guarded by `test_db_skip_reason()` (one `SKIP ... (live tests)` line) and a stub transport or provider. Live LLM calls are forbidden in tests.
- JSON uses `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR`.

### Current Gaps

- No loop, prompt, answer parser or trace exists yet. `ToolRegistry` can only be built with `catalog()` (every tool is a prefill tool), so "non-prefill tool" is tested through a name the LLM invents.

## Technical Approach

New namespace `App\Prefill` in `src/Prefill/`. It does no I/O, no SQL and no logging, and it starts no subprocess.

- `PrefillAgent` (final):
  - Constructor: `__construct(LlmProvider $provider, ToolRegistry $registry, int $maxRequests = 6, int $maxToolCalls = 12)`. Both caps are ints from 1 to 50, else `InvalidArgumentException`.
  - `fromDefaultConfig(?string $providerName = null)` uses `LlmProviderFactory::fromDefaultConfig()` and `ToolRegistry::fromDefaultConfig()`. It opens no connection until a tool runs.
  - `run(string $description, AuthenticatedUser $creator): PrefillResult`:
    1. Build the tool definitions from `prefillTools()` and an allow-list of their names.
    2. `messages = [userText(PrefillPrompt::userMessage(...))]`.
    3. Loop: `send(SYSTEM, messages, tools)`, add the response to the trace, then:
       - no `toolUses` → parse `text` and return;
       - `requests == maxRequests` → `iteration_limit`;
       - the call count would exceed `maxToolCalls` → `tool_call_limit`;
       - otherwise append `LlmMessage::assistant($response)`, run every tool use in order, and append one `LlmMessage::toolResults([...])`.
  - Running one tool use:
    - a name not in the allow-list → error result, with no `call()`;
    - otherwise `call($name, $input)`:
      - `ok` → `json_encode(data ?: new stdClass, flags)`;
      - `isError` → `LlmToolResult(id, message, true)`.
    - Any other throwable propagates unchanged and ends the run.
  - `LlmException` becomes `PrefillException` `llm`. The loop never modifies `rawContent` or `LlmToolUse` objects.
- `PrefillPrompt`: the `SYSTEM` constant (Spanish) and `userMessage(string, AuthenticatedUser): string`.
- `PrefillAnswer` (readonly): five `?int` fields plus `list<string> $notes`, with `fromModelText()` and `toArray()`.
- `PrefillTrace` (readonly snapshot):
  - `provider` and `model` (requested), `requests`, `stopReasons`;
  - `toolCalls` (`list<{name, input, is_error, message}>`);
  - `rawOutput` (last response text), `usage` (integer fields summed across responses), `latencyMs` (int, wall clock via `hrtime`).
  - It never holds the provider, config or messages.
- `PrefillResult` (readonly): `answer`, `trace`.
- `PrefillException` (extends `RuntimeException`): `kind` (`iteration_limit|tool_call_limit|unusable_output|llm`), `trace`, `llmKind` (`?string`), `httpStatus` (`?int`), no chained previous.

Secrets: never `var_dump` / `var_export` / `print_r` / `serialize` / `json_encode` the config, provider, agent or registry (validator note). `PrefillTrace` and `PrefillException` hold only the values listed above.

## Expected File Changes

- `src/Prefill/PrefillAgent.php`, `PrefillPrompt.php`, `PrefillAnswer.php`, `PrefillTrace.php`, `PrefillResult.php`, `PrefillException.php`: create.
- `tests/prefill/prefill_agent_test.php`: create; Scenarios 1-5, 7, 8, a test-local scripted `LlmProvider` stub, a stub `LlmTransport` for the echo test, the live fixture part and source scans.
- `tests/prefill/prefill_answer_test.php`: create; the Scenario 6 table, connection-free.
- `ARCHITECTURE.md`, `CONSTRAINTS.md`, `docs/technical-discovery.md`, `docs/risks-and-open-questions.md`: update (see below).
- `feature_list.json`: evidence for this entry only. `PROGRESS.md`: append this feature's section only.

## Visual Design Impact

- UI involved: no. Design source: not applicable. New design artifact: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Add `src/Prefill/` to the layout. Add an "AI Prefill agent loop" section covering the answer contract, caps, error kinds, trace and the "no I/O, the caller logs" rule. Add a Verification bullet.
- `CONSTRAINTS.md`: update with a new rule:
  - code under `src/Prefill/` does no I/O, SQL or logging and starts no subprocess;
  - it reaches the LLM only through `LlmProvider` and the tools only through `ToolRegistry::call()`, limited to `prefillTools()` names;
  - it returns the assistant content unchanged and never dumps config, provider or agent objects.
- `AGENTS.md`: not needed (workflow unchanged).
- `docs/technical-discovery.md`: update AI Prefill flow steps 3-4 with a pointer to `App\Prefill\PrefillAgent` and the caps.
- `docs/risks-and-open-questions.md`: record the optional live check result (or NOT RUN). Anthropic stays NOT RUN. Add a latency note.

## Implementation Plan

1. Create the database once: `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf -e "CREATE DATABASE IF NOT EXISTS hm_ai_agent_loop CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"`. Confirm that `db.name` is `hm_ai_agent_loop` by printing only that value through PHP (`App\Config`). Never use cat/grep/head/tail on `config/config.php`. Run `./init.sh` for the baseline (241 tests).
2. Write `PrefillAnswer` and its table test.
3. Write `PrefillPrompt`, `PrefillTrace`, `PrefillResult` and `PrefillException`.
4. Write `PrefillAgent` and its tests (stub provider first, then the echo test through the real adapter, then the live fixture part).
5. Add the source scans, update the docs and run the verification.

## Implementation Tasks

- [ ] `PrefillAnswer::fromModelText()` with the fence, object and fallback rules, the per-field null-plus-note rules and `toArray()`.
- [ ] `PrefillPrompt::SYSTEM` covering every Scenario 8 rule; `userMessage()` as a lead line plus a JSON block.
- [ ] `PrefillAgent::run()` with the allow-list, caps, ordered tool results and `LlmException` wrapping; `fromDefaultConfig()`.
- [ ] Tests for Scenarios 1-8 (live Scenario 1 guarded by `test_db_skip_reason()`, re-applying the schema at the end).
- [ ] Source scan over `src/Prefill/`:
  - no `\becho\b`, `print`, `print_r`, `var_dump`, `var_export`, `serialize(`, `error_log`, `fopen`, `file_get_contents`, `file_put_contents`, `STDOUT`/`STDERR`, `php://`, `header(`, `exit`, `die`, `curl_`, `proc_open`, `shell_exec`, `->query(`, `->prepare(`, `->exec(`, `new PDO`, `App\Mcp`;
  - `prefillTools()` used and `->tools()` not used.
  - Comments must avoid these words too.
- [ ] Docs updates; evidence in `feature_list.json` and `PROGRESS.md`.

## Verification Plan

- `./init.sh`: exits 0 with no SKIP line (live DB tests on `hm_ai_agent_loop`) and zero live LLM calls. It stays non-blocking and starts no server.
- `php tests/run.php prefill`: all pass. Regression: `php tests/run.php llm`, `php tests/run.php tools`, `php tests/run.php mcp`.
- Negative checks (temporary, restored with sha256 identical), each must fail a test:
  - the assistant turn rebuilt from `text` or `toolUses` instead of `rawContent`;
  - only the first tool use run;
  - the tool id trimmed;
  - `tools()` instead of `prefillTools()`;
  - an unknown name passed to `call()`;
  - the cap off by one;
  - the fallback extraction removed;
  - `"37"` accepted;
  - the `LlmException` chained or its message dropped;
  - the assignee rule removed from `SYSTEM`.
- Optional live DevExpert check (at most **1 run, at most 6 requests** by the agent's cap, no retry):
  - Setup: apply `db/schema.sql` and `db/seed.sql` to `hm_ai_agent_loop` with the mysql client.
  - Write a scratch script in the session scratchpad that loads `App\Config` and never prints it. If `llm.providers.devexpert.auth` is missing, set it to `bearer` in memory only.
  - Run `LlmProviderFactory::fromConfig($config, 'devexpert')`, then `run('El aire de la 214 no enfría, asígnamelo', new AuthenticatedUser(1, 'Juan', 'García Solo'))`.
  - Print only: `answer->toArray()`, the tool-call names and inputs, requests, stop reasons, latency and usage, or the `PrefillException` kind and message.
  - Expected for the seed: location 34 (`214`), L3 `AC no enfría` with its L2/L1, assignee 1. (Implementation finding 2026-12-04: the planned "location 37" came from the spike's data; in `db/seed.sql` id 37 is `217` and `214` is id 34.) A mismatch is recorded as evidence, not a failure. The run must end in a result or a controlled exception.
  - Re-apply the schema afterwards.
  - Anthropic: **NOT RUN** (no key).
- No dev server is needed (port 8119 unused).

## Evidence To Capture

- The `./init.sh` and `php tests/run.php prefill` counts, the negative-check list, and the live-run summary (or NOT RUN with the reason). Anthropic is NOT RUN.
- Confirmation that no key, config dump, token or password appeared in any output or file.

## Validator Checklist

- [ ] Only `src/Prefill/`, the tests, the listed docs, this feature's `feature_list.json` entry and one appended `PROGRESS.md` section changed. No endpoint, DB validation, log writes, subprocess or MCP client.
- [ ] Scenarios 1-8 pass. Iteration cap and tool-call cap return controlled `PrefillException`s with traces.
- [ ] Only prefill tools are offered and called. The assistant content goes back unchanged, and ids are opaque.
- [ ] The prompt demands the fixed JSON. The assignee is set only when named or self-assigned. Priority is not inferred.
- [ ] Zero live LLM calls in `./init.sh`. Any live run stayed within budget. Anthropic is NOT RUN.
- [ ] No secrets in code, output, evidence or commits.

## Open Decisions (defaulted; confirm or override)

1. Caps are constructor arguments (6 requests, 12 tool calls), not config keys, so the config template and its pinned tests are unchanged.
2. Final-text parsing is lenient (fence strip plus `{...}` fallback); per-field problems become `null` plus a note rather than failing the whole run.
3. Tool infrastructure failures (DB down) propagate unchanged with no trace; LLM failures are wrapped and keep the trace.
