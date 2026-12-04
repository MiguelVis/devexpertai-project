# Feature Implementation Spec: Inference endpoint returns validated prefill

## Source Feature

- `id`: api-work-order-inference
- `area`: ai
- `depends_on`: ai-agent-loop (accepted 2026-12-04), api-create-work-order (accepted 2026-12-03)
- `status`: not_started (at planning time, 2026-12-04)
- `source`: `feature_list.json`
- Worktree: branch `feature/api-work-order-inference` (base `origin/poc-mvp` @ 8354461). Database **`hm_api_work_order_inference`** only (`config/config.php` `db.name` already names it); never another worktree's database or `hotel_maintenance`. Manual dev server port **8120**.

## Goal

Add the protected endpoint `POST api/get-work-order-inference`. It takes the free-text `description` and runs `App\Prefill\PrefillAgent::run()` with the token's technician as creator. It validates every id the LLM proposed against the database and returns only valid values: location, L1/L2/L3, priority (the L3's default priority, never from the LLM) and assignee. An invalid or inconsistent value is blanked (`null`), and its reason is a **prefill note** stored only in the AI Prefill log, never in the response. Every run writes exactly one `ai_prefill_log` row from the `PrefillTrace`, controlled failures included. Those failures become JSON errors with no internal details.

Two follow-ups from the `ai-agent-loop` validation are in scope. `PrefillAnswer` must reject an array-wrapped answer (`[{...}]`). `PrefillAgent::fromDefaultConfig()` gets a test that makes no live call.

## Non-Goals

- No UI (`ui-ai-prefill`), no evaluation script (`ai-evaluation-set`), no work-order write (the user saves through `create-work-order`).
- No schema, seed, config template, Router, guard, `src/Catalog/`, `src/Tools/`, `src/Mcp/`, `src/Llm/` changes. The only `src/Prefill/` change is the `PrefillAnswer` fix (no prompt, cap or loop change).
- No retries, caching, streaming, rate limiting, `set_time_limit`, new config keys or new log columns. No deriving L1/L2 from the L3 (see Validation rules).
- Never edit `config/config.php`, `.claude/` or `.agents/`.

## Job Story

When I describe a problem in my own words,
I want the form to be prefilled only with values that really exist and fit together,
so I review instead of typing, and a wrong AI guess never reaches the form.

## Users And Permissions

- No valid token: the identical 401 `UNAUTHENTICATED` from `ProtectedEndpoint`. No agent, no log row.
- Any technician with a live token. The creator (prompt identity and `ai_prefill_log.user_id`) is only `Request::requireUser()`. Body keys such as `creator_user_id`, `user_id`, `creator`, `priority`, `status` are ignored.

## Contract (load-bearing)

**Request**: JSON object `{"description": <string>}`. The string must be non-blank after `trim` and at most 65535 bytes (`strlen`). It is passed to the agent and logged **verbatim** (not trimmed). Every other key is ignored.

**Success 200**: exactly one key `prefill` with exactly these six keys, in this order. Each one is the shape shown or `null`:

```json
{"prefill":{
  "location":{"id":34,"name":"214","location_type":{"id":1,"name":"Habitación"}},
  "level1_typology":{"id":1,"name":"Avería"},
  "level2_typology":{"id":1,"name":"Climatización"},
  "level3_typology":{"id":1,"name":"AC no enfría"},
  "priority":{"code":"HIGH","name":"Alta"},
  "assignee":{"id":1,"first_name":"Juan","last_names":"García Solo"}}}
```

The shapes are the `get-work-orders` item shapes. Names come from the database, never from the LLM. Ids are JSON integers. The response never includes `notes`, prefill notes, status, raw output, trace, tool calls, provider, model or token usage.

**Errors** (single Router shape, Spanish, UI-safe, no kind, English message, HTTP status of the provider or model text):

| case | HTTP | code | message | log row |
| --- | --- | --- | --- | --- |
| description missing / not a string / blank | 422 | `VALIDATION_ERROR` | `Revisa los campos marcados.` + `fields.description` `La descripción es obligatoria.` | no |
| description > 65535 bytes | 422 | `VALIDATION_ERROR` | same + `La descripción es demasiado larga.` | no |
| `PrefillException` kind `llm` | 503 | `AI_PREFILL_UNAVAILABLE` | `El servicio de IA no está disponible. Inténtalo más tarde o rellena el parte a mano.` | yes |
| kinds `iteration_limit`, `tool_call_limit`, `unusable_output` | 502 | `AI_PREFILL_FAILED` | `La IA no ha podido proponer los campos. Rellena el parte a mano.` | yes |
| LLM config error building the agent, a tool infrastructure failure (config/PDO propagated by the loop), a validation-read or log-insert failure | 500 | `INTERNAL_ERROR` (Router, one `error_log` line) | `Error interno del servidor.` | no (there is no trace, or the DB is failing) |

Check order: Router 405/404/400 → 401 → 422 (no config, connection or agent) → agent factory → `run()` → validation → log insert → response.

### Validation rules (one connection for all reads and the insert)

Inputs are the five `PrefillAnswer` ids (`null` = nothing proposed or rejected by the parser, whose fixed note is already in `answer->notes`). Each non-null value the validator blanks gets **exactly one** note, checked in this order: location, L1, L2, L3, assignee. Notes are fixed Spanish texts that may include the rejected ids (model output) and never include the description:

1. **Location** in `LocationCatalog::locations()` ids, else blank: `Localización <id> no encontrada.`
2. **L1** in `TypologyCatalog::level1Typologies()` ids, else blank: `Tipología 1 <id> no encontrada.`
3. **L2** (from `allLevel2Typologies()`): unknown → `Tipología 2 <id> no encontrada.`; else validated L1 is `null` → `Tipología 2 <id> descartada: la tipología 1 está vacía.`; else its `level1_typology_id !==` L1 → `Tipología 2 <id> descartada: no pertenece a la tipología 1 <l1>.`
4. **L3** (`level3Typology($id)`): `null` → `Tipología 3 <id> no encontrada.`; else validated L2 is `null` → `... descartada: la tipología 2 está vacía.`; else `level2_typology_id !==` L2 → `... descartada: no pertenece a la tipología 2 <l2>.`
5. **Priority** = the validated L3's `default_priority {code, name}`, else `null` (no note). Any `priority` the model wrote is ignored (the parser drops it).
6. **Assignee** in `UserCatalog::assignableUsers()` ids, else blank: `Técnico <id> no encontrado.`

So blanking L1 or L2 cascades downwards through rules 3 and 4, and priority follows the L3. Valid upper levels are kept when a lower level is blanked. The hierarchy is checked top-down only; a valid L3 under a missing L2 is discarded, not used to derive L1/L2.

### Log row mapping (`ai_prefill_log`, one prepared `INSERT` per run)

| column | success | controlled failure |
| --- | --- | --- |
| `created_at` | `UTC_TIMESTAMP()` in the `INSERT` (never the `CURRENT_TIMESTAMP` default or `NOW()`) | same |
| `user_id` | `requireUser()->id` | same |
| `provider`, `model` | `trace->provider`, `trace->model` | same |
| `description` | verbatim body value | same |
| `tool_calls` | JSON list from `trace->toArray()['tool_calls']`, each `input` cast `(object)` (so `[]` → `{}`; `[]` list when no calls) | same |
| `raw_output` | `trace->rawOutput` as is (`''` allowed) | same |
| `validated_result` | `{"location_id","level1_typology_id","level2_typology_id","level3_typology_id","assignee_user_id","priority"}` (ints/`null`, priority code/`null`) | `NULL` |
| `prefill_notes` | JSON list: `answer->notes` (model notes, then parser notes), then validator notes | `NULL` |
| `error` | `NULL` | `<kind>: <PrefillException message>` (fixed English, key-free) |
| `latency_ms` | `trace->latencyMs` | same |
| `input_tokens`, `output_tokens` | `trace->usage['input_tokens']` / `['output_tokens']`, `NULL` if absent | same |

JSON columns use `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR` and must pass the `JSON_VALID` CHECKs. `requests`, `stop_reasons` and cache token counts are not stored (no columns; schema unchanged).

## Acceptance Scenarios

1. **Happy path (fixture, stub provider)**: Given the `tests/lib/tool_fixture.php` data and a stub answer with location 4, L1 2, L2 4, L3 30, assignee 3, `"priority":"LOW"`, `"status":"PENDING"` and one note, after one `list_locations` call with input `{}`. When a technician calls the endpoint. Then 200 with the exact `prefill` (priority `HIGH`/`Alta` from L3 30). One new row matches the mapping, with `tool_calls` `[{"name":"list_locations","input":{},"is_error":false,"message":""}]`.
2. **Feature verification 1**: Given a stub answer with location 999 and L3 12 (under L2 11) with L1 2 / L2 4. Then location, L3 and priority are `null` and L1/L2 are kept. The log row's `prefill_notes` holds the two location/L3 notes. The raw response body holds no note text, no `notes` key and no `999`.
3. **Cascade table**: unknown L1; L2 under another L1; unknown L2; `null` L1 with valid L2/L3; unknown L3; valid L3 with `null` L2; unknown assignee; parser-rejected `"37"`. Each gives the exact `prefill`, the exact ordered notes, and exactly one new row.
4. **All null**: an answer with every id `null` gives 200 with six `null`s and a row.
5. **Controlled failures**: stub `LlmException` (http 429) → 503. Agent with `maxRequests` 2 and endless tool uses (`iteration_limit`), the tool-call cap, and text `no sé` (`unusable_output`) → 502. Each gives the exact body (no `429`, kind, English text or raw output) and one row with `error` `<kind>: ...`, `NULL` result/notes and `raw_output` from the trace.
6. **No row**: agent factory throws `LlmException` config, a throwing tool connect, or a log `INSERT` failure (test-local `PDO` subclass): each → 500 `INTERNAL_ERROR` with no prefill in the body. The first two add no row.
7. **Input**: a padded non-ASCII description and one of exactly 65535 bytes are passed verbatim (first user message) and stored byte-identical. 65536 bytes or blank → 422 with the agent factory and connect counters at 0 and no row. Body `creator_user_id`/`user_id` are ignored.
8. **Auth**: missing/malformed/unknown/expired token → 401, agent factory 0, no row.
9. **Parser fix**: `[{...}]`, a fenced `[{...}]`, `Respuesta: [{...}]` and `[{...}] fin` all give `null`. Prose around a bare `{...}` still parses.
10. **`fromDefaultConfig()`**: see Verification Plan; zero live calls.

## Repository Research

### Files Inspected

`AGENTS.md`, `CONTEXT.md`, `CONSTRAINTS.md`, `ARCHITECTURE.md`, `PROGRESS.md`, `feature_list.json`, `docs/domain-model.md`, `docs/technical-discovery.md`, `docs/build-brief.md`, `docs/risks-and-open-questions.md`, `docs/adr/0001-*.md`, `docs/adr/0002-*.md` (grep), `db/schema.sql` (`ai_prefill_log`, `level3_typologies`), `db/seed.sql` (214 = location 34; L3 1 `AC no enfría` HIGH; users 1-4, two Juans), `src/Prefill/*`, `src/Llm/LlmProviderFactory.php`, `src/Tools/ToolRegistry.php`, `src/Catalog/*` (method signatures), `src/WorkOrder/CreateWorkOrderHandler.php`, `src/Api/routes.php`, `src/Api/BodyField.php`, `src/Api/ApiError.php`, `src/Api/Request.php`, `src/Auth/ProtectedEndpoint.php`, `src/Config.php`, `src/bootstrap.php`, `tests/lib/tool_fixture.php`, test name lists of `tests/prefill/*`, `tests/llm/provider_config_test.php` (subprocess lazy test), route-pinning tests in `tests/api/*`, `docs/specs/ai-agent-loop.md`, `docs/specs/api-create-work-order.md`. `config/config.php` was read only through `App\Config` in PHP, printing `db.name`, `llm.default_provider` (`anthropic`) and whether `devexpert.auth` is set (yes). No value was printed.

### Existing Patterns To Follow

- The handler class has a lazy `Closure(): PDO`, `fromConfig()`, `requireUser()` first, shape checks before connecting, and one shared connection (`CreateWorkOrderHandler`). The route is `ProtectedEndpoint::fromDefaultConfig(static fn (Request $r): array => X::fromConfig(Config::loadDefault())($r))`.
- Existence checks reuse `App\Catalog` methods (no new queries). Ids are compared with `in_array(..., true)` / `===`.
- Stub `LlmProvider` / transport and counting connect closures come from `tests/prefill/prefill_agent_test.php`. The fixture comes from `tests/lib/tool_fixture.php`. Lazy loading is checked in a subprocess (`tests/llm/provider_config_test.php`). Secrets are checked only with `!str_contains`.
- Live tests leave the baseline schema (re-apply `db/schema.sql` at the end).

### Current Gaps

- No AI Prefill log writer, no id validator, no endpoint.
- `src/Prefill/` forbids SQL and `src/WorkOrder/` is pinned to one file by `tests/api/create_work_order_test.php`, so a new directory is needed.
- `llm.default_provider` is `anthropic` (CHANGE_ME key) in this worktree, so the real route answers 500 until the user switches it (see live-call plan).

## Technical Approach

New namespace **`App\AiPrefill`** in `src/AiPrefill/`: the database-facing side of AI Prefill. `src/Prefill/` stays the pure loop.

- `WorkOrderInferenceHandler(Closure $connect, Closure $agentFactory)` with `$agentFactory: Closure(): PrefillAgent` called only after the shape check. `fromConfig(array $config)` builds `connect` from `$config['db']` and the factory `static fn (): PrefillAgent => PrefillAgent::fromDefaultConfig()`. `__invoke(Request): array` follows the check order above. It catches **only** `PrefillException`: it writes the error row, then throws the mapped `ApiError`. Everything else propagates to the Router.
- `PrefillValidator(Closure $connect)`: `validate(PrefillAnswer): ValidatedPrefill`, applying the rules above through the five catalog methods.
- `ValidatedPrefill` (final readonly): `toResponse()` (the six-key object), `toLogResult()` (ids + priority code), `notes` (validator notes only).
- `PrefillLog(Closure $connect)`: `write(int $userId, string $description, PrefillTrace $trace, ?array $validatedResult, ?array $notes, ?string $error): void`. It does one prepared `INSERT INTO ai_prefill_log (...) VALUES (UTC_TIMESTAMP(), ?, ...)`. This is the only writer of `ai_prefill_log`.
- No I/O, no logging, no `curl_`, `proc_open` or `App\Mcp` in `src/AiPrefill/`. The handler shares one PDO between validator and log.
- **`PrefillAnswer` fix**: the `{...}` fallback runs only when the whole (fence-stripped) text is **not** valid JSON. If it decodes to a non-object (array, scalar, `null`), return `null`. In the fallback, also return `null` when the last non-whitespace character before the first `{` is `[` or the first non-whitespace after the last `}` is `]`. Update the class docblock and `ARCHITECTURE.md` "Answer".
- Route `'get-work-order-inference'` is appended after `get-work-orders` in `src/Api/routes.php`, with a comment pointing to this spec.

## Expected File Changes

- `src/AiPrefill/WorkOrderInferenceHandler.php`, `PrefillValidator.php`, `ValidatedPrefill.php`, `PrefillLog.php`: create.
- `src/Api/routes.php`: modify (one route + comment).
- `src/Prefill/PrefillAnswer.php`: modify (array-wrapped rejection only).
- `tests/api/work_order_inference_test.php`: create (Scenarios 1-8, the source scan, HTTP run).
- `tests/prefill/prefill_answer_test.php`: modify (Scenario 9). `tests/prefill/prefill_agent_test.php`: modify (Scenario 10).
- Route pins "nine" → "ten" (append `get-work-order-inference`): `tests/api/router_test.php`, `login_test.php`, `location_catalog_test.php`, `typology_catalog_test.php`, `user_catalog_test.php`, `create_work_order_test.php`, `work_order_list_test.php`.
- `ARCHITECTURE.md`, `CONSTRAINTS.md`, `docs/technical-discovery.md`, `docs/domain-model.md`, `docs/risks-and-open-questions.md`: modify (below).
- `feature_list.json`: this entry only. `PROGRESS.md`: append this feature's section only.

## Visual Design Impact

- UI involved: no. Design source not applicable. No new design artifact.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Add `AiPrefill/` to the layout, an API bullet "Work order inference" with the contract, validation rules, error table and log mapping, the parser change in "AI Prefill Agent Loop", and a Verification bullet.
- `CONSTRAINTS.md`: update. New rule: LLM ids reach a response only after `App\AiPrefill\PrefillValidator`; prefill notes go only to the log, never to a response; `ai_prefill_log` is written only by `App\AiPrefill\PrefillLog` (one row per run, `created_at` from `UTC_TIMESTAMP()`); no I/O in `src/AiPrefill/`. Enforced by the source scan in the new test.
- `AGENTS.md`: not needed (workflow unchanged).
- `docs/technical-discovery.md`: point step 5 at `App\AiPrefill` and the contract. `docs/domain-model.md`: the edge case "discards them and shows a note" becomes "blanks them; prefill note in the AI Prefill log" (the UI shows no notes). `docs/risks-and-open-questions.md`: record the live sample(s), Anthropic NOT RUN, and the risk that `max_execution_time` under Apache `mod_php` can cut a slow run (6 requests × up to 60 s); `php -S` is unaffected.

## Implementation Plan

1. `PrefillAnswer` fix + Scenario 9 tests. Add the `fromDefaultConfig()` test (Scenario 10).
2. `PrefillValidator` + `ValidatedPrefill`, then `PrefillLog`, then `WorkOrderInferenceHandler`, then the route and the route pins.
3. `tests/api/work_order_inference_test.php`, negative checks, docs, then the manual live call, then `feature_list.json` / `PROGRESS.md`.

## Implementation Tasks

- [ ] Reject array-wrapped answers. Add the Scenario 9 table (the existing tests still pass).
- [ ] Scenario 10 test in `tests/prefill/prefill_agent_test.php`.
- [ ] `src/AiPrefill/` classes per the contract. Register the route. Update the seven route pins.
- [ ] Write `tests/api/work_order_inference_test.php` (connection-free part + live part + HTTP), leaving the baseline schema.
- [ ] Run `./init.sh` and the filters, then run the negative checks.
- [ ] Update the docs, run the live call(s), record the evidence.

## Verification Plan

**Gate**: `./init.sh` exits 0 with no SKIP on `hm_api_work_order_inference` (create it once with the `AGENTS.md` command if missing) and **zero live LLM calls**. Also `php tests/run.php work_order_inference`, `php tests/run.php prefill`, `php tests/run.php api`. `init.sh` stays non-blocking (unchanged).

**New test file** `tests/api/work_order_inference_test.php`:

- *Connection-free*: routes are exactly the ten, all but `login` protected. Requiring `routes.php` loads no config, DB, guard, handler, `PrefillAgent` or `LlmProviderFactory` (subprocess). 401 for missing/malformed headers even with an invalid body. The shape-422 table with counting connect and agent factory both at 0. A handler without a user → 500 with counters at 0. Source scan of `src/AiPrefill/`: no I/O, `curl_`, `proc_open`, `App\Mcp` or `error_log`; the only write is `INSERT INTO ai_prefill_log` with `UTC_TIMESTAMP()`; no `UPDATE`/`DELETE`, `CURRENT_TIMESTAMP` or `NOW()`; no Spanish priority names.
- *Live* (fixture + tokens inserted as `Token::hash()`; the endpoint is served through `Router` + the real `ProtectedEndpoint` + the handler with a stub-provider `PrefillAgent` and `ToolRegistry::catalog()`): Scenarios 1-8, asserting row counts before/after for each case.
- *HTTP* over `php -S -t public` (short-lived, stopped in `finally`): real route 401 without a token and 422 for a blank description with a valid token. No LLM, no row. Then re-apply the schema.
- `SKIP tests/api/work_order_inference_test.php (live tests): <reason>` without a disposable DB.

**Scenario 10** (`tests/prefill/prefill_agent_test.php`): a subprocess defines `APP_ROOT` as a temp dir holding a test-written `config/config.php` (random fake key, `https://127.0.0.1:9` base URL, both providers) **before** registering its own `App\` autoloader to the real `src/` (it does not require `src/bootstrap.php`, which would skip setup). It runs four cases: default provider → a `PrefillAgent` whose provider `name()`/`model()` (via reflection) match the config; explicit `'anthropic'` selects it; a `CHANGE_ME` key → `LlmException` kind `config`; a missing file → `RuntimeException`. It also asserts that `App\Db\Connection` is not loaded. Output is labels/kinds only; the fake key never appears in the output. No `run()` is called, so nothing is sent. The temp dir is removed in `finally`.

**Negative checks** (temporary, restored sha256-identical; each must fail a test): notes added to the response; priority read from the answer; L3 accepted without its L2 check; cascade removed (L2 kept under an unknown L1); log row skipped on `unusable_output`; `input` stored as `[]`; `created_at` left to the column default; creator from the body; the array-wrapped fallback restored; 502/503 swapped.

**Manual live calls** (scratch script in the session scratchpad, never in the repo):

- Preconditions (print only booleans/names): `db.name` = `hm_api_work_order_inference`; `llm.providers.devexpert` builds without a config error.
- Apply `db/schema.sql`. Run `App\Db\Seeder::run()` with **random in-memory passwords** (never the configured ones, never printed). Log in `jgarcia` (id 1) through the real `login` handler.
- Because `llm.default_provider` is `anthropic` here and `config/config.php` must not be edited, dispatch in-process through `Router` with the real `ProtectedEndpoint` and `new WorkOrderInferenceHandler($connect, static fn () => PrefillAgent::fromDefaultConfig('devexpert'))`. (If the user switches `default_provider` to `devexpert` themselves, the same call may go over `php -S` on port 8120 instead.)
- **Exactly one** run with `El aire de la 214 no enfría, asígnamelo`. Expected `prefill`: location 34 `214` (Habitación), Avería / Climatización / AC no enfría (1/1/1), priority `HIGH`, assignee 1 (Juan García Solo). One row: record `latency_ms`, `input_tokens`, `output_tokens`, tool call names, `prefill_notes`, `error`.
- At most **two more** runs in total, optional (weekly quota): `Gotea el grifo de la piscina, que lo mire Juan` (two Juans: assignee expected `null` with a note) and `Hay una bombilla fundida en el pasillo` (location expected `null`). No retries. A run counts even if it fails.
- Zero-cost check: the real route over `php -S -t public` on 8120 with the default `anthropic` config → 500 `INTERNAL_ERROR`, no row, no LLM request.
- **Anthropic: NOT RUN** (no key). Re-apply the schema afterwards. Never print keys, passwords, hashes or tokens.

## Evidence To Capture

The `./init.sh` summary and filter counts, test names per scenario, negative-check results, live-run outputs (status, `prefill`, row fields, latency, tokens, run count), the Anthropic NOT RUN line, and the final DB state. Record them in this feature's `feature_list.json` entry and `PROGRESS.md` section.

## Validator Checklist

- [ ] Route registered and wrapped in `ProtectedEndpoint`. The creator comes only from `requireUser()`.
- [ ] No LLM id reaches a response unvalidated. Hierarchy and cascade follow the rules. Priority comes only from the L3.
- [ ] Notes are never in a response. One row per run, failures included. Mapping, `{}` inputs and the UTC `created_at` are as specified.
- [ ] Error mapping exact, with no internals. 500 cases add no row.
- [ ] Array-wrapped answers are rejected. `fromDefaultConfig()` is tested without live calls. `./init.sh` makes zero live calls.
- [ ] Live DevExpert evidence (1 required run + at most 2 more). Anthropic NOT RUN recorded. Docs updated. Only this feature's entry/section edited. No secrets.

## Open Decisions (defaulted; confirm or override)

1. **HTTP codes**: 503 `AI_PREFILL_UNAVAILABLE` for provider failures, 502 `AI_PREFILL_FAILED` for model-output/cap failures, 500 for misconfiguration (logged by the Router).
2. **Strict top-down hierarchy** (no deriving L1/L2 from a valid L3). This can cost accuracy on the evaluation set. The alternative is to fill L1/L2 from the L3 when they are `null`.
3. **Namespace** `App\AiPrefill` for the database side (the name "inference" stays only in the endpoint and handler names, per `CONTEXT.md`).
