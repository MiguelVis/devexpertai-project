# Feature Implementation Spec: Spike: tool calling round-trips on both LLM providers

## Source Feature

- `id`: spike-llm-tool-calling
- `area`: ai
- `depends_on`: bootstrap-project-skeleton (accepted)
- `status`: not_started (at planning time, 2026-12-03)
- `source`: `feature_list.json`

## Goal

Prove with plain PHP + the cURL extension that an Anthropic Messages request carrying one tool definition gets a `tool_use` block back, that a follow-up request with the matching `tool_result` is accepted, and that the model then returns final text, on **DevExpert inference** (`https://inference.devexpert.io/v1/messages`, model alias `chat`). Record the measured request/response shapes, auth header, latency, token usage and caveats in `docs/risks-and-open-questions.md`, so `ai-messages-adapter` and `ai-agent-loop` can be built without rediscovery. This retires (or confirms) the project's top risk: tool calling on DevExpert is undocumented.

The same script must be ready for the **Anthropic API**, but that round-trip is **not run** in this feature (see Deviation). The script is throwaway evidence in `spikes/llm-tool-calling/`, with a stubbed-transport test that keeps the request/response handling reproducible from `./init.sh` without network access.

## Deviation From The Feature's Verification (user decision, 2026-12-03)

`feature_list.json` asks for saved evidence "for each provider". Only DevExpert has a real key in this worktree's git-ignored `config/config.php`; `llm.providers.anthropic.api_key` and `.model` are `CHANGE_ME`. The user decided:

- Acceptance requires the **DevExpert** round-trip only (tool_use received, tool_result accepted, final text returned, output saved).
- The Anthropic round-trip is recorded as **"not run"**: `run.php --provider=anthropic` detects the placeholder, sends no request and exits with a clear message (Scenario 3). It stays an **open risk** in `docs/risks-and-open-questions.md` with the exact command to run once a key and model are added.
- The implementer **must not** try to obtain, borrow or generate an Anthropic key.
- The two `verification` strings in `feature_list.json` stay **unchanged**; the deviation is written explicitly in this entry's `notes` and `evidence`, in `PROGRESS.md`, and in the risks doc. Nothing may describe the Anthropic part as passed.

## Non-Goals

- No production adapter, provider interface or class under `src/` (`ai-messages-adapter`), no agent loop or iteration cap (`ai-agent-loop`), no `ToolRegistry`, no database access (the spike tool returns static data).
- No API endpoint, UI, `public/` file, Apache or MariaDB change. No new config keys; `config/config.example.php` unchanged.
- No latency study (Research Task 3), no OpenAI-compatible format, no streaming, no `tool_choice` forcing, no retries.
- No changes to `init.sh`, `tests/run.php`, `tests/lib/*`, `src/`, `.claude/`, `.agents/`.

## Job Story

When I build the Messages adapter and the agent loop,
I want measured proof of how DevExpert (and later Anthropic) handles `tool_use` / `tool_result`,
so I can write the adapter once and know which provider caveats to handle.

## Users And Permissions

- Developer/agent only, on the XAMPP PHP CLI. No end users, tokens or roles.

## Acceptance Scenarios

### Scenario 1: DevExpert round-trip (live, the acceptance run)
Given `config/config.php` has a real `llm.providers.devexpert.api_key`, `base_url` `https://inference.devexpert.io` and `model` `chat`
When `php spikes/llm-tool-calling/run.php --provider=devexpert --save` runs
Then request 1 (user message + the `list_locations` tool) returns HTTP 200 with a `tool_use` block for `list_locations`; request 2 (assistant content echoed + a user `tool_result` with the same `tool_use_id`) returns HTTP 200 with final text; the output prints `tool_use received: yes`, `tool_result accepted: yes`, `final text returned: yes`, `RESULT: PASS`; exit 0; a key-free evidence file is written under `spikes/llm-tool-calling/evidence/`.

### Scenario 2: Model does not use the tool, or provider errors
Given a response without `tool_use`, a second `tool_use` past the request cap, a non-200 status, invalid JSON or a cURL error
When the script handles it
Then it prints which step failed (`tool_use received: no`, `HTTP 401 ...`, etc.) and `RESULT: FAIL`, exits 1, sends no further request, and no message contains the API key.

### Scenario 3: Anthropic not configured (the "not run" path)
Given `llm.providers.anthropic.api_key` or `.model` is missing, empty or `CHANGE_ME`
When `php spikes/llm-tool-calling/run.php --provider=anthropic` runs
Then it sends no HTTP request and prints one line like `NOT RUN anthropic: llm.providers.anthropic.api_key is the CHANGE_ME placeholder in config/config.php; add a real key and model, then re-run this command.` and exits **3** (distinct from pass 0 / fail 1 / usage 2).

### Scenario 4: Keys never leak
Given any run (success, failure, not run, `--save`)
Then no stdout/stderr line, exception message or evidence file contains an API key or an `Authorization` / `x-api-key` header value; headers are printed by name only; cURL verbose mode is never enabled.

### Scenario 5: Gate coverage without live calls
Given the repo with or without network access
When `./init.sh` runs
Then `tests/spikes/llm_tool_calling_test.php` passes using a stubbed transport only (zero real HTTP requests), and its key-leak scan of evidence and docs passes.

## Repository Research

### Files Inspected

- `AGENTS.md`, `CONSTRAINTS.md` (secrets only in `config/config.php`; tests as plain PHP; no `assert_same` on secrets), `ARCHITECTURE.md` (layout incl. `spikes/`, Config keys `llm.default_provider`, `llm.providers.{anthropic,devexpert}`), `PROGRESS.md`, `feature_list.json` (this entry; `ai-messages-adapter` depends on it).
- `CONTEXT.md` (Read Tool, AI Prefill), `docs/technical-discovery.md` (LLM providers: DevExpert `/v1/messages`, alias `chat`, bearer key; cURL only), `docs/adr/0001-*.md`, `docs/adr/0002-*.md` (read-only tools; `list_locations` returns id, name, location type name), `docs/risks-and-open-questions.md` (Risks: DevExpert tool calling undocumented; Research Task 1).
- `docs/specs/spike-stdio-subprocess-windows.md` (spike precedent), `spikes/stdio-subprocess/*`, `tests/spikes/stdio_subprocess_test.php` (spike test runs `run.php` as a subprocess with output to a temp file), `tests/run.php`, `tests/lib/assert.php` (`assert_true`, `assert_contains`, `assert_throws`), `init.sh`, `.gitignore`, `config/config.example.php`.
- Environment probes (read-only, values not printed): XAMPP PHP 8.2.0, cURL 7.85.0 / OpenSSL 3.0.7, `curl.cainfo` = `C:\xampp\apache\bin\curl-ca-bundle.crt`; this worktree's `config/config.php` has `db.name` `hm_spike_llm_tool_calling` (database exists), DevExpert key set, model `chat`; Anthropic key and model `CHANGE_ME`.

### Existing Patterns To Follow

- Spike layout `spikes/<name>/` with function-only `client.php` (no side effects on require, functions prefixed `spike_llm_`) and a CLI `run.php`; test in `tests/spikes/`.
- `declare(strict_types=1);`, English code; `require_once` of `src/bootstrap.php` script-relative; config via `App\Config::load($path)` / `loadDefault()`.
- Tests: `assert_true` with a label for anything secret-adjacent (never `assert_same`/`assert_contains` on a key: they print values).

### Current Gaps

- No HTTP client code in the repo; no LLM code; no `spikes/llm-tool-calling/`.

## Technical Approach

**`spikes/llm-tool-calling/client.php`** (functions only):

- `spike_llm_provider(array $config, string $name): array` returns `base_url`, `api_key`, `model` from `llm.providers.<name>`; `spike_llm_not_run_reason(array $provider, string $name): ?string` returns the Scenario 3 message when the key or model is missing, not a string, empty/whitespace or `CHANGE_ME` (names the config key, never a value).
- `spike_llm_headers(string $name, string $apiKey): array` — `content-type: application/json`, `anthropic-version: 2023-06-01` for both; auth `Authorization: Bearer <key>` for `devexpert` (per technical discovery), `x-api-key: <key>` for `anthropic`.
- `spike_llm_tools(): array` — exactly one tool, read-only, matching ADR 0002: `list_locations`, Spanish/English description, `input_schema` `{"type":"object","properties":{}}`. `spike_llm_run_tool(string $name, array $input): string` returns a fixed JSON list (`id`, `name`, `location_type`), e.g. `Piscina` (id 12), `214` Habitación (id 37), `215` Habitación (id 38); unknown tool → `RuntimeException`. Static data: no DB, no files, no writes. Id 37 is deliberately non-guessable so the final text can show grounding.
- Request 1 body: `model`, `max_tokens` 512, a short Spanish `system` ("Eres el asistente de mantenimiento de un hotel. Usa las herramientas para identificar la localización y responde con su id y nombre."), `tools`, `messages: [{role:user, content:"Gotea el grifo del baño de la habitación 214."}]`. Request 2: same plus `{role:assistant, content:<response 1 content array unchanged>}` and `{role:user, content:[{type:tool_result, tool_use_id:<id>, content:<tool JSON string>}]}` (one `tool_result` per `tool_use` block if several arrive).
- `spike_llm_round_trip(array $provider, string $name, callable $transport, int $maxRequests = 3): array` — the testable core. `$transport(string $url, array $headers, string $body): array{status:int, body:string, ms:float}`. URL = `rtrim(base_url,'/') . '/v1/messages'`. Loops while `stop_reason === 'tool_use'` up to `$maxRequests`; returns a report: per request status, `ms`, `stop_reason`, content block types, tool names + inputs, returned `model`, `usage`, plus booleans `tool_use_received`, `tool_result_accepted` (the request carrying the `tool_result` got 200 and parsed), `final_text_returned` (a later response has non-empty `text` and `stop_reason` `end_turn`/`stop_sequence`), `final_text`, `final_text_mentions_tool_data` (contains `37`; caveat only, not a pass condition), and the redacted request/response JSON bodies. Errors (non-200, bad JSON, missing `content`) end the loop and are recorded with status and a body excerpt (max 500 chars), redacted.
- `spike_llm_curl_transport(...)` — the only live code path: `curl_init`, POST, `CURLOPT_RETURNTRANSFER`, `CURLOPT_HTTPHEADER`, `CURLOPT_CONNECTTIMEOUT` 10, `CURLOPT_TIMEOUT` 60; TLS verification left **on** (never set `CURLOPT_SSL_VERIFYPEER`/`VERIFYHOST` to off; uses the XAMPP CA bundle); **never** `CURLOPT_VERBOSE`/`CURLOPT_STDERR`/`CURLINFO_HEADER_OUT`; cURL errors → `RuntimeException("cURL error <n>: <curl_error>")`.
- `spike_llm_redact(string $text, array $secrets): string` replaces every non-empty secret with `[REDACTED]`; every line printed, every exception message and every saved file passes through it with the provider's key as a secret (defense in depth: the key is never put into output to begin with).

**`spikes/llm-tool-calling/run.php`**: `--provider=devexpert|anthropic` (required), `--config=<path>` (default `config/config.php`, script-relative via `APP_ROOT`), `--save`. Unknown/missing argument or unreadable config → usage line, exit 2. Not-run reason → Scenario 3, exit 3, no transport call. Otherwise runs `spike_llm_round_trip` with the cURL transport and prints: PHP/cURL versions, provider, URL, requested model, header **names**, per request: status, ms, returned `model`, `stop_reason`, block types, tool name/input, `usage`; the `tool_result` sent; final text; the three `yes/no` lines, `final text uses tool data: yes/no`, `requests sent: N`, `RESULT: PASS|FAIL`. `--save` writes the same output plus the redacted request/response bodies to `spikes/llm-tool-calling/evidence/<provider>-<UTC YYYYMMDD-HHMMSS>.txt` (committed evidence; contains no headers). Exit 0 only when all three booleans are true.

**Test `tests/spikes/llm_tool_calling_test.php`** (no network; fake keys like `test-key-` + `bin2hex(random_bytes(8))`):

1. Request shape per provider via a recording stub: URL, auth header form (Bearer vs `x-api-key`), `anthropic-version`, body `model`/`max_tokens`/`system`/`messages`; tool list is exactly `['list_locations']` with an object `input_schema`.
2. Happy path stub (tool_use then end_turn text): report booleans true, request 2 echoes assistant content and has a `tool_result` with the same `tool_use_id` and the tool JSON; exactly 2 transport calls.
3. Two parallel `tool_use` blocks → two `tool_result` blocks in one user message.
4. No `tool_use` (plain text first) → `tool_use_received` false, 1 call; endless `tool_use` → stops at `$maxRequests`, `final_text_returned` false.
5. 401 / 500 / invalid JSON / transport throwing: reported or thrown with status, and the stub echoes the fake key in the error body to prove output is redacted (`assert_true(!str_contains(...), 'label')`).
6. `spike_llm_not_run_reason`: `CHANGE_ME`, `''`, `'  '`, missing, non-string key or model → reason naming the key, no value; real-looking values → null.
7. `run.php --provider=anthropic --config=<temp config with CHANGE_ME>` as a subprocess (array-form `proc_open`, stdout/stderr to a temp file, deadline, stop in `finally`) → exit 3, `NOT RUN anthropic` line; also bad args → exit 2.
8. Source scans: `client.php` contains no `PDO`, `mysqli`, `INSERT`, `UPDATE`, `DELETE`, `REPLACE` or file writes (the tool is read-only and static; only `run.php` writes, for `--save`); no spike file contains `CURLOPT_VERBOSE`, `CURLOPT_STDERR`, `CURLINFO_HEADER_OUT` or `CURLOPT_SSL_VERIFYPEER`/`CURLOPT_SSL_VERIFYHOST`.
9. Key-leak scan: if `config/config.php` exists, every `llm.providers.*.api_key` that is a string of >= 8 chars and not `CHANGE_ME` must not occur in any file under `spikes/llm-tool-calling/` (incl. `evidence/`), `docs/risks-and-open-questions.md`, `docs/specs/spike-llm-tool-calling.md`, `PROGRESS.md`, `feature_list.json`; plus no `Bearer ` followed by 16+ token chars and no `sk-ant-` in those files. Labels name the file only, never the key.

Every test must pass the injected stub; nothing in the test file may reference `spike_llm_curl_transport`.

## Expected File Changes

- `spikes/llm-tool-calling/client.php` — create; helpers above.
- `spikes/llm-tool-calling/run.php` — create; CLI.
- `spikes/llm-tool-calling/evidence/devexpert-<timestamp>.txt` — create (by `--save`); key-free. Optionally `evidence/anthropic-not-run.txt` with the Scenario 3 output.
- `tests/spikes/llm_tool_calling_test.php` — create.
- `docs/risks-and-open-questions.md` — modify (see Documentation).
- `ARCHITECTURE.md`, `CONSTRAINTS.md`, `docs/technical-discovery.md` — modify (see Documentation).
- `feature_list.json` — this entry only (`status`, `evidence`, `notes`). `PROGRESS.md` — append one `spike-llm-tool-calling` section only.

## Visual Design Impact

- UI involved: no. Design source: not applicable. New design artifact: no.

## Durable Documentation Impact

- `docs/risks-and-open-questions.md`: update — new "Spike findings: LLM tool calling" under Resolved (DevExpert: works / fails / caveats with date, endpoint, auth header that worked, returned `model` behind `chat`, `stop_reason` values, block shapes, `tool_use` id format, parallel calls seen or not, empty `input_schema` accepted, latency per request, usage, grounding, requests spent); Risks bullet reworded from the result; new open risk "Anthropic round-trip not run (no key, user decision 2026-12-03)" with the command; Research Task 1 status.
- `CONSTRAINTS.md`: update — new rule from this spike: LLM HTTP code **MUST NOT** enable `CURLOPT_VERBOSE` / `CURLINFO_HEADER_OUT`, print or log request headers, or put keys in exceptions, output or saved files (redact); **MUST NOT** disable TLS verification; automated tests **MUST NOT** call a live LLM (inject a stub transport). Reason: keys and the DevExpert weekly quota.
- `ARCHITECTURE.md`: update — layout line `spikes/llm-tool-calling/` (client.php, run.php, evidence/).
- `docs/technical-discovery.md`: update the LLM providers bullet only if the measured auth header or endpoint differs; otherwise add a pointer to the findings.
- `AGENTS.md`, `docs/adr/`: not needed (workflow and AI loop design unchanged). If DevExpert tool calling **fails**, do not edit ADRs: record it and report to the user (it would reopen ADR 0001's provider choice).

## Implementation Plan

1. Write `client.php` and the test with stubs; get `php tests/run.php llm` green offline.
2. Write `run.php`; check exit 2 and exit 3 paths (no network).
3. Live: one `--provider=devexpert --save` run. Stay within the quota budget below.
4. Record findings and docs, then `feature_list.json` and `PROGRESS.md`.

## Implementation Tasks

- [ ] `client.php`: provider/not-run, headers, tool + static handler, request builder, `spike_llm_round_trip`, cURL transport, redact.
- [ ] `run.php` CLI with exit codes 0/1/2/3 and `--save`.
- [ ] `tests/spikes/llm_tool_calling_test.php` cases 1-9.
- [ ] Anthropic not-run check (exit 3) and one or two DevExpert live runs saved as evidence.
- [ ] Docs per Durable Documentation Impact; `feature_list.json` (this entry) and appended `PROGRESS.md` section, both stating the deviation.

## Verification Plan

Environment: worktree database `hm_spike_llm_tool_calling` (exists; only the existing live DB tests use it; the spike needs none; never another worktree's database or `hotel_maintenance`). No server needed; if one is ever started, port **8113**. Base branch `poc-mvp`. No commits, no push. Do not touch XAMPP Apache or the MariaDB service.

**Live-call budget (DevExpert weekly quota):** each run sends at most 3 requests (normally 2). Implementer: at most **3 runs / 8 requests** in total, including debugging; validator: at most **1 run**, or accept the saved evidence. Never loop or retry automatically. Record the exact number of requests sent. Debug request shapes with the stub test, not live.

Automated (Git Bash, repo root, offline):

- `php tests/run.php llm` → all new tests PASS, `0 failures`.
- `./init.sh` → new files lint clean, all tests 0 failures, `== Gate passed ==`, exit 0, no network use.
- `php spikes/llm-tool-calling/run.php` (no args) → exit 2; `--provider=anthropic` → `NOT RUN anthropic ...`, exit 3 (`echo $?`).
- Negative checks (temporary, reverted, recorded): make `spike_llm_redact` a no-op → the redaction test FAILs; drop the `tool_use_id` from the `tool_result` → the round-trip shape test FAILs.

Live (acceptance):

- `php spikes/llm-tool-calling/run.php --provider=devexpert --save` → `tool_use received: yes`, `tool_result accepted: yes`, `final text returned: yes`, `RESULT: PASS`, exit 0, evidence file written. If it fails, do **not** burn quota retrying blindly: record the failure, the response, and what it means for `ai-messages-adapter`; a documented FAIL with evidence is a valid spike result but must be reported to the user before the feature is marked passing.
- `php tests/run.php llm` again after saving evidence (the key-leak scan now covers the evidence file).

Anthropic: **not run** (user decision 2026-12-03). Ready command once a key and model are in `config/config.php`: `php spikes/llm-tool-calling/run.php --provider=anthropic --save`.

E2E: not applicable (no user-facing or API flow).

## Evidence To Capture

- PHP/cURL versions; the DevExpert run summary (status, ms, returned model, stop reasons, tool input, final text excerpt, usage, requests sent) and the evidence file path.
- Anthropic `NOT RUN` output and exit 3, stated as "not run", never as passed.
- `php tests/run.php llm` and `./init.sh` summary lines and exit codes; negative-check results.
- Total live requests spent; confirmation that no key appears in output, evidence or docs (test 9).

## Validator Checklist

- [ ] Only the listed files changed; nothing under `src/`, `public/`, `mcp/`, `init.sh`, `tests/run.php`, `tests/lib/`, `config/config.example.php`.
- [ ] The only tool is `list_locations` with static data; no DB, no write code (ADR 0002).
- [ ] No `CURLOPT_VERBOSE`, header dumps, TLS-off options; keys absent from output, exceptions, evidence, docs (run test 9; grep the diff for the key prefix without printing it).
- [ ] Tests use stubs only; `./init.sh` passes offline.
- [ ] DevExpert evidence shows tool_use / tool_result / final text; Anthropic is clearly "not run" with an open risk and the ready command; the deviation is explicit in `feature_list.json` notes and `PROGRESS.md`, and the `verification` array is unchanged.
- [ ] Findings are recorded in `docs/risks-and-open-questions.md`; `CONSTRAINTS.md` and `ARCHITECTURE.md` updated; live requests within budget; no commit.

## Open Questions

- None blocking. If the user prefers the `feature_list.json` `verification` strings themselves to be reworded (instead of documenting the deviation in `notes`/`evidence`), that is a user edit; the spec keeps them unchanged on purpose.
- If DevExpert rejects the Bearer header, the spec allows one extra live run with `x-api-key` (within the budget); record which one works.
