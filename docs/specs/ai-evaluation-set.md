# Feature Implementation Spec: Evaluation script measures prefill accuracy and latency

## Source Feature

- `id`: ai-evaluation-set
- `area`: ai
- `depends_on`: api-work-order-inference (accepted)
- `status`: not_started (at planning time, 2026-12-07)
- `source`: `feature_list.json`
- Worktree: branch `feature/ai-evaluation-set`. Database **`hm_ai_evaluation_set`** only (`config/config.php` `db.name`); never another worktree's database or `hotel_maintenance`.

## Goal

Add (1) a versioned evaluation set of 20 Spanish descriptions with the expected prefill, (2) a PHP CLI that runs them through the same inference path as `POST api/get-work-order-inference` for one provider and scores the validated prefill, latency and invalid ids, and (3) offline tests. The orchestrator runs it live later, once per provider (`anthropic`, `devexpert`); each run commits a key-free report under `docs/evaluation/`. Success criteria measured (`docs/build-brief.md`): at least 80% of fields correct, 0 invalid ids to the frontend, about 15 s or less per prefill.

## Non-Goals

- No change to prompt, agent loop, caps, validator, tools, endpoint, schema, seed or config template (do not tune; the strict top-down typology check stays and is measured as is).
- No live LLM call from `./init.sh` or any test. No retries, parallelism, HTTP/UI driving, auth token handling, or seeding by the script.
- No new dependency, no `package.json`. Never edit `config/config.php`, `.claude/`, `.agents/`.

## Job Story

When I change the model, provider or prompt,
I want one command that measures accuracy, invalid ids and latency on realistic descriptions,
so I can decide with evidence whether AI Prefill meets the success criteria.

## Acceptance Scenarios

1. **Data**: Given `eval/samples.json`, then it loads (20 samples, unique ids, version 1), covers every required tag, and on a freshly seeded `hm_ai_evaluation_set` every referenced location, typology path, technician and priority resolves.
2. **Scoring**: the six-field scoring table below holds for correct, wrong, missing, expected-null correct, expected-null wrong, and error samples.
3. **Invalid ids**: a stub model proposing location 999 yields `invalid_ids_proposed` 1 and `invalid_ids_returned` 0 (blanked); a cascade (valid L2 under another L1) counts the L2 and the L3 below it.
4. **Failure**: a stub provider failing with HTTP 429 gives a sample with `status` `error`, HTTP 503 `AI_PREFILL_UNAVAILABLE`, six failed fields, and the run continues.
5. **Provider argument**: no `--provider`, `--provider=foo`, or an unknown `--ids` entry exits 2 before reading config or touching the database.
6. **No secrets**: with a fake key in config and a stub transport whose error body echoes it, the text, JSON and Markdown outputs contain neither the key, `Authorization`, `Bearer`, nor a password.
7. **Splitting**: `--ids=e01,e02 --out=...` runs a subset and writes a report marked `complete: false`; `--merge` combines subset reports of one provider into a complete one.

## Decisions (load-bearing)

**In-process, not HTTP.** The script builds `new WorkOrderInferenceHandler($connect, static fn () => PrefillAgent::fromDefaultConfig($provider))` and calls it with a `Request` carrying the creator. It is the same agent loop, validator and log writer the endpoint runs; the response array is exactly what the Router JSON-encodes, i.e. the validated prefill the UI receives. Over HTTP the script would need technician passwords or token inserts (secrets handling; `auth_tokens` is written only by `LoginHandler`), a long-lived `php -S` process, and would add only Router + token guard, which have their own tests. Untested by this script (document it): Router JSON round trip, token guard, and Apache `mod_php` `max_execution_time` (see `docs/risks-and-open-questions.md`; CLI has no limit). `--provider` selects the provider with no config edit (`default_provider` is not used).

**Expected entities by name, resolved at run time.** The data file names entities exactly as `docs/seed-data.md` does: location name (`"214"`, `"Piscina"`), typology names per level, technician full name `"Juan García Solo"` (first name + last names, the only identity the catalog exposes; no usernames), priority code. The resolver maps them to ids through `LocationCatalog::locations()`, `TypologyCatalog::level1Typologies()` / `allLevel2Typologies()` / `allLevel3Typologies()` and `UserCatalog::assignableUsers()` (no new SQL for resolution). Names survive re-seeding and a changed insertion order, which hard-coded ids would not; a rename or missing entity fails loudly in the check, naming the sample and the reference.

**Run requires an already seeded database.** The script seeds nothing. The preflight (`--check` and every run) resolves all selected samples and exits 3 listing unresolved references. Note for operators: `./init.sh` re-applies the schema and wipes the seed on `hm_ai_evaluation_set`; re-seed (`AGENTS.md` step 5) before a live run. Each run writes one `ai_prefill_log` row per sample (same as the endpoint); the script has no `hm_*` restriction because it inserts nothing itself.

**Measured result = the handler's returned prefill.** Per-sample extras (tokens, tool calls, raw proposed ids) come from the one `ai_prefill_log` row the run created: read `MAX(id)` before the call, then `SELECT ... WHERE id > ? AND user_id = ? ORDER BY id LIMIT 1` after it (sequential runs, so the row is unique). Explicit column list, `SELECT` only.

## Evaluation Set

File `eval/samples.json` (project-owned product artifact, not a test fixture; documented in `ARCHITECTURE.md`; versioned by `"version"`, bumped when samples or expectations change; reports record it).

```json
{"version": 1, "samples": [
 {"id": "e01", "tags": ["plain"], "creator": "Pablo Vázquez González",
  "description": "En la 214 el aire acondicionado no enfría nada, el cliente se queja del calor.",
  "expected": {"location": "214", "level1": "Avería", "level2": "Climatización", "level3": "AC no enfría", "priority": "HIGH", "assignee": null}}]}
```

Rules (enforced by `EvaluationSet::load()`, `EvaluationException` on violation): top-level keys exactly `version` (int 1) and `samples`; ids `^e\d{2}$` unique; each sample exactly `id, tags, creator, description, expected`; `expected` exactly six keys `location, level1, level2, level3, priority, assignee` (string or `null`); `level2` non-null requires `level1`, `level3` requires `level2`; `priority` non-null iff `level3` non-null (priority is only ever the L3 default, so an unset L3 expects no priority); `priority` in `LOW|MEDIUM|HIGH`; description non-blank and at most 65535 bytes; tags from `plain, self_assign, named_technician, ambiguous_technician, unknown_technician, unknown_location, ambiguous_typology`. **Expected `null` means the field must stay empty.**

The 20 samples (creator, description, expected location / L1 / L2 / L3 / priority / assignee; `-` = null):

| id | tags | creator | description | expected |
| --- | --- | --- | --- | --- |
| e01 | plain | Pablo Vázquez González | En la 214 el aire acondicionado no enfría nada, el cliente se queja del calor. | 214 / Avería / Climatización / AC no enfría / HIGH / - |
| e02 | self_assign | Juan García Solo | El aire de la 305 no enfría, asígnamelo. | 305 / Avería / Climatización / AC no enfría / HIGH / Juan García Solo |
| e03 | self_assign | Sebastián Rodríguez | Gotea el grifo del baño de la 118. Me encargo yo. | 118 / Avería / Fontanería / Grifo gotea / LOW / Sebastián Rodríguez |
| e04 | named_technician | Juan García Solo | Atasco en el WC de la 207. Que se ocupe Pablo. | 207 / Avería / Fontanería / Atasco en el WC / HIGH / Pablo Vázquez González |
| e05 | named_technician | Pablo Vázquez González | La tele de la 112 no se enciende, que la revise Sebastián. | 112 / Avería / Tecnología / TV no funciona / MEDIUM / Sebastián Rodríguez |
| e06 | ambiguous_technician | Pablo Vázquez González | No hay wifi en la 309, que lo mire Juan. | 309 / Avería / Tecnología / Wifi no funciona / HIGH / - |
| e07 | ambiguous_technician | Sebastián Rodríguez | Asígnaselo a Juan: la luz principal de la 120 no funciona. | 120 / Avería / Iluminación / Luz principal no funciona / HIGH / - |
| e08 | named_technician | Pablo Vázquez González | La luz del baño de la 215 no funciona. Que la arregle Juan Martín. | 215 / Avería / Iluminación / Luz baño no funciona / MEDIUM / Juan Martín Ruiz |
| e09 | unknown_location | Juan García Solo | El aire de la habitación 421 no enfría. | - / Avería / Climatización / AC no enfría / HIGH / - |
| e10 | unknown_location | Sebastián Rodríguez | Hay una grieta en la pared del pasillo de la tercera planta. | - / Avería / Pared / Grieta / MEDIUM / - |
| e11 | unknown_technician | Pablo Vázquez González | La pintura de la pared de la 219 está muy estropeada, que la repase Luis. | 219 / Avería / Pared / Pintura en mal estado / LOW / - |
| e12 | plain | Juan Martín Ruiz | El agua de la piscina se ve turbia, hay que comprobar el PH. | Piscina / Preventivo / Piscina / Comprobación PH / HIGH / - |
| e13 | plain | Sebastián Rodríguez | Han visto cucarachas en la cocina, hay que hacer un control de plagas. | Cocina / Preventivo / Cocina / Control de plagas / HIGH / - |
| e14 | ambiguous_typology | Pablo Vázquez González | En la 203 sale agua del baño y no sé qué le pasa. | 203 / Avería / Fontanería / - / - / - |
| e15 | ambiguous_typology | Juan García Solo | En la 220 no funcionan ni la luz ni el wifi. | 220 / Avería / - / - / - / - |
| e16 | ambiguous_typology | Juan Martín Ruiz | La 108 necesita atención, el cliente dice que algo no va bien. | 108 / - / - / - / - / - |
| e17 | plain | Pablo Vázquez González | El cliente de la 316 pide un secador de pelo. | 316 / Petición / Menaje / Secador de pelo / LOW / - |
| e18 | self_assign | Sebastián Rodríguez | Falta gel de ducha en la 102, lo llevo yo ahora. | 102 / Petición / Aseo / Gel de ducha / HIGH / Sebastián Rodríguez |
| e19 | named_technician | Juan García Solo | Toca la comprobación general de la habitación 208. Que la haga Pablo Vázquez. | 208 / Preventivo / Habitación / Comprobación general / MEDIUM / Pablo Vázquez González |
| e20 | plain | Juan Martín Ruiz | El aire acondicionado del gimnasio hace un ruido muy raro. | Gimnasio / Avería / Climatización / Ruido en el aire acondicionado / MEDIUM / - |

Deliberate non-matches: room `421` and "pasillo de la tercera planta" (no such location), technician "Luis", the two Juans ("Juan" alone), and the typology ambiguities. e13 also tests "Cocina" being both a location and an L2. The expectations are the product intent (e.g. "Me encargo yo" is an implicit self-assignment that the prompt only exemplifies with "asígnamelo"); they are not tuned to a model's current output.

## Scoring Definitions

Six fields per sample: `location`, `level1`, `level2`, `level3`, `priority`, `assignee`. Actual = the handler's returned `prefill` (location id / L1-L3 ids / priority code / assignee id), compared with the resolved expected value:

| expected | actual | result |
| --- | --- | --- |
| value | same value | `correct` |
| value | other non-null value | `wrong` |
| value | `null` | `missing` |
| `null` | `null` | `correct` (stays empty) |
| `null` | any non-null | `wrong` (invented / over-filled) |
| any | sample errored (no prefill) | `error` (counted as incorrect) |

No partial credit and no cascade correction: a wrong L3 also makes the priority wrong. Denominator is always `6 x samples selected`, so errors cannot inflate accuracy.

Per sample: `correct_fields` (0-6). Summary: per-field accuracy `correct / samples`; **overall** `sum(correct_fields) / (6 x samples)`; counts of `wrong`, `missing`, `error`, errored samples.

**Invalid ids** (two counters, both per sample and totalled): `invalid_ids_proposed` = number of the five model id fields that are non-null in the answer (the log row's `raw_output` re-parsed with `PrefillAnswer::fromModelText()`, so parser-rejected values are not ids) but `null` in the returned prefill, any reason including hierarchy cascade; informational. `invalid_ids_returned` = ids in the returned prefill that fail the independent check against the resolver's catalog maps (location exists; L1/L2/L3 exist and chain; priority equals the L3 default; assignee exists); the **target "0 invalid ids" applies to this counter** (the build-brief criterion is "to the frontend") and must be 0 by construction. If the log row or its `raw_output` is unusable, `invalid_ids_proposed` is `null` (not 0) and the report says so.

**Latency**: `wall_ms` = `hrtime` around the handler call (what the UI waits: agent loop, validation, log insert); `trace_latency_ms` from the log row (agent only). Summary min / median (mean of the two middle values when even, rounded) / max of `wall_ms` over non-errored samples, plus the count above 15000. Also totals of tool calls (log `tool_calls` length), `input_tokens`, `output_tokens` (`null` when the provider reports none).

**Targets** (constants in `Scorer`): overall >= 80%, `invalid_ids_returned` total = 0, max `wall_ms` <= 15000. `pass` = all three (errors already depress accuracy). Targets are evaluated only for a `complete` run (all 20 samples run); a subset report states `complete: false` and `targets: not evaluated`.

## Error handling

The runner catches per sample: `ApiError` (record `http_status`, `code`; 503 / 502 are the expected LLM failures) and any other `Throwable` (record `code` `INTERNAL`, class short name only, no message). It continues with the next sample. The log row's `error` text (fixed English, key-free) is included after redaction when present. Stops early with `not_run` samples after `--max-consecutive-errors` (default 3) consecutive errored samples, to protect the DevExpert quota; the run is then `complete: false` and exits 1. Redaction: error strings pass through a `redact(string, list<string> secrets)` where secrets are the provider `api_key` values read from config; reports otherwise contain only whitelisted scalar fields (never headers, raw output, prefill notes or config; sample descriptions are not repeated, only ids).

## CLI contract

`php eval/run.php --provider=<anthropic|devexpert> [--ids=e01,e05] [--out=<base path>] [--max-consecutive-errors=N] [--check] [--no-report]`
`php eval/run.php --merge=<a.json>,<b.json> [--out=<base path>]`
`php eval/run.php --help`

- `--provider` required, one of exactly `anthropic`, `devexpert` (validated before config or DB). `--ids` comma list of known ids, run in file order, no duplicates. `--out` base path without extension (default `docs/evaluation/<UTC YYYY-MM-DD>-<provider>`; if the `.json` or `.md` exists a `-2`, `-3`... suffix is added; files are created exclusively, never overwritten). Relative paths resolve from the repo root; `--out` must resolve under `docs/evaluation/` (no `..`, no absolute path elsewhere), otherwise exit 2. `--check`: preflight only (load set, connect, resolve, provider config builds), no LLM call, no report. `--no-report`: stdout only.
- `--merge`: reads two or more report JSONs of the same provider and `set_version`, requires disjoint sample ids, recomputes the summary from the merged samples (scoring is pure), `complete` true only if all 20 ids are present; no DB, config or LLM.
- Preflight (run and `--check`): `Config::loadDefault()`, `Connection::fromConfig(db)`, `LlmProviderFactory::fromDefaultConfig($provider)` built once (no network; `LlmException` config message is key-free), resolver check. Failure exits 3 with a one-line cause.
- Exit codes: 0 run completed, no errored sample and (when complete) targets met; 1 completed or aborted with errors, or complete and a target missed; 2 usage error; 3 preflight failure (config, DB not seeded, provider config).
- stdout: header (provider, model after the first run, set version, db name, selected count), one line per sample (`e02 OK 5/6 wall 3120 ms tools 3 tok 4100/230 invalid 0/0` plus the wrong/missing fields with expected vs actual labels), then the summary: per-field table, overall %, wrong/missing/error counts, invalid ids (proposed / returned), latency min/median/max and count > 15 s, token and tool-call totals, target lines `PASS`/`FAIL`/`n/a`, and the report paths. Wall-clock the run once at the end.
- Reports: `<base>.json` (machine-readable: `schema_version` 1, `generated_at` UTC, `provider`, `model`, `set_version`, `complete`, `selected_ids`, `samples[]` records, `summary`, `targets`) and `<base>.md` (same content as tables). Sample record: `id, tags, status (ok|error|not_run), error {http_status, code, detail}|null, fields {<field>: {expected, actual, result}} (labels: name / priority code), correct_fields, invalid_ids_proposed, invalid_ids_returned, wall_ms, trace_latency_ms, tool_calls, tool_call_names, input_tokens, output_tokens, log_row_id`. No raw output, notes, headers, keys, passwords or tokens.

## Repository Research

### Files Inspected

`AGENTS.md`, `CONSTRAINTS.md`, `ARCHITECTURE.md` (layout, Database, Seed, Verification headings), `PROGRESS.md` (state only), `feature_list.json` (this entry), `docs/build-brief.md` (Validation Plan, Success Criteria), `docs/seed-data.md`, `docs/risks-and-open-questions.md` (latency, `max_execution_time`, top-down check, quota, spike findings), `docs/specs/api-work-order-inference.md`, `src/AiPrefill/WorkOrderInferenceHandler.php`, `ValidatedPrefill.php`, `src/Prefill/PrefillAgent.php` (`fromDefaultConfig(?string)`), `PrefillAnswer.php`, `PrefillPrompt.php`, `PrefillTrace.php`, `src/Llm/LlmProviderFactory.php`, `LlmProviderConfig.php`, `LlmTransport.php`, `LlmHttpResponse.php`, `src/Db/Seeder.php`, `src/Api/Request.php`, `src/Auth/AuthenticatedUser.php`, `src/Catalog/*` signatures, `db/schema.sql` (`ai_prefill_log`), `tests/run.php`, `tests/lib/db.php`, `tests/api/work_order_inference_test.php` (stub provider and live pattern), `init.sh`. `db/seed.sql` and `config/config.php` were not read (seed-data.md is the contract; config is never read here). Not inspected: the other test files that define stub transports (`tests/llm/anthropic_messages_provider_test.php`, `tests/prefill/prefill_agent_test.php`); the implementer copies the pattern.

### Existing Patterns To Follow

- Test files return `array<string, callable>`; helper classes and functions in test files are global, so use the prefix `eval_` / `Eval`. Live tests skip with one `SKIP` line when `test_db_skip_reason()` is non-null; `tests/lib/db.php` re-applies the schema; leave the baseline schema at the end.
- Seed in tests with `Seeder::run($pdo, APP_ROOT . '/db/seed.sql', $passwords)` using random in-memory passwords for the four usernames (never the configured ones; assert with `assert_true`, never `assert_same`, on anything secret).
- CLI entries start with `require_once __DIR__ . '/../src/bootstrap.php'` (`db/seed.php` pattern); subprocesses use array-form `proc_open`.
- `init.sh` already lints every `*.php` (including `eval/`) and runs `tests/run.php`: unchanged.

### Current Gaps

No evaluation data, runner or reports exist; `docs/evaluation/` does not exist (create it with a `.gitkeep`-free first report; the directory is created by the CLI when absent).

## Technical Approach

New `App\Evaluation` in `src/Evaluation/` (pure, no `echo`/`exit`/`print`, no `curl_`, no `proc_open`, no write SQL; the only SQL is the `SELECT` on `ai_prefill_log`) and the thin CLI `eval/run.php` (argument parsing via `EvaluationOptions::parse(array $argv): EvaluationOptions` which throws `EvaluationException` on usage errors; all output and file writing here only).

- `EvaluationSet::load(string $path)`, `samples()`, `select(?list<string> ids)`.
- `EntityResolver::fromCatalogs(LocationCatalog, TypologyCatalog, UserCatalog)` (built once, three catalog calls; L2 keyed by L1 id + name, L3 by L2 id + name, users by `"<first_name> <last_names>"`): `resolve(sample): ResolvedSample` (creator `AuthenticatedUser`, expected ids/codes), `problems(list<sample>): list<string>` (`e09: location "421"` style, only for non-deliberate refs; deliberate non-matches are expressed as `null`, never as a name that does not exist), `returnedInvalidIds(array $prefill): int`, `label(field, value)`.
- `Scorer` (static, pure): `scoreFields(ResolvedSample, ?array $prefill): array`, `proposedInvalid(?string $rawOutput, array $prefill): ?int`, `summarize(list<array>, int $totalSelected): array`, `median`, `targets(array $summary, bool $complete): array`, constants `MIN_ACCURACY` 0.80, `MAX_WALL_MS` 15000.
- `EvaluationRunner(PDO $pdo, Closure $agentFactory, EntityResolver $resolver, list<string> $secrets = [])`: `runSample(ResolvedSample, ?array raw): array` and `run(list<ResolvedSample>, int $maxConsecutiveErrors): list<array>` using `new WorkOrderInferenceHandler(fn () => $pdo, $agentFactory)` and `new Request('POST', 'get-work-order-inference', ['description' => ...], [], $creator)`; times with `hrtime`; takes an optional `Closure` per-sample callback so the CLI can print progress.
- `ReportFormatter` (static, pure): `text`, `json`, `markdown`, `redact`; `ReportMerger::merge(list<array>)`.

## Expected File Changes

- `eval/samples.json`, `eval/run.php`: create.
- `src/Evaluation/EvaluationSet.php`, `EvaluationException.php`, `EntityResolver.php`, `ResolvedSample.php`, `Scorer.php`, `EvaluationRunner.php`, `EvaluationOptions.php`, `ReportFormatter.php`, `ReportMerger.php`: create.
- `docs/evaluation/`: created by the CLI at the first live run (orchestrator commits the reports). Not created by the implementer.
- `tests/evaluation/evaluation_set_test.php`, `scorer_test.php`, `runner_test.php`, `cli_test.php`: create.
- `ARCHITECTURE.md`, `CONSTRAINTS.md`, `docs/technical-discovery.md`, `docs/risks-and-open-questions.md`: modify (below). `feature_list.json`: this entry only. `PROGRESS.md`: append this feature's section.

## Visual Design Impact

- UI involved: no. Design source not applicable. No new design artifact.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Layout: `eval/` (samples + CLI), `src/Evaluation/`, `docs/evaluation/` (committed reports), `tests/evaluation/`. A new section "Evaluation" (data format, in-process decision and what it does not cover, scoring definitions, CLI contract, exit codes, report schema, "run needs a seeded DB; `./init.sh` wipes the seed") and a Verification bullet.
- `CONSTRAINTS.md`: update, one rule: the evaluation runner calls the real `WorkOrderInferenceHandler` in-process, never writes anything but through it, reads `ai_prefill_log` with `SELECT` only, seeds nothing, and its reports/output carry no key, header, password, token or raw model output; tests for it use stub providers/transports only. Reason: user decision for this feature, success-criteria evidence must not leak secrets or burn quota.
- `AGENTS.md`: not needed (workflow unchanged).
- `docs/technical-discovery.md`: update only the testing/evaluation paragraph if it differs (point to ARCHITECTURE "Evaluation"); otherwise state "no change needed" in PROGRESS.
- `docs/risks-and-open-questions.md`: add "Evaluation runs: pending, one per provider" under Risks (the orchestrator fills the results, latency, quota use and the strict top-down verdict after the live runs). Do not claim results.
- `docs/build-brief.md`, `docs/domain-model.md`, `CONTEXT.md`: not needed.

## Implementation Plan

1. `EvaluationSet` + `eval/samples.json` + data tests.
2. `EntityResolver`, `Scorer` + tests (pure parts first).
3. `EvaluationRunner` with stub provider/transport tests (live DB part).
4. `ReportFormatter`, `ReportMerger`, `EvaluationOptions`, `eval/run.php` + CLI tests.
5. Docs, `feature_list.json`, `PROGRESS.md`, `./init.sh`.

## Implementation Tasks

- [ ] Write `eval/samples.json` with the 20 samples above, exact text; `EvaluationSet::load` with all validation rules.
- [ ] `EntityResolver` over the three catalogs; `problems()` names sample id + reference only.
- [ ] `Scorer` per the tables; `proposedInvalid` re-parses `raw_output`; `returnedInvalidIds` checks via the maps.
- [ ] `EvaluationRunner`: log-row lookup by `MAX(id)`, per-sample error capture, consecutive-error abort, redaction.
- [ ] `ReportFormatter`/`ReportMerger`, `EvaluationOptions`, `eval/run.php` (exclusive file creation, `docs/evaluation/` mkdir, exit codes).
- [ ] Tests (below), docs, run `./init.sh`, negative checks.

## Verification Plan

**Gate**: `./init.sh` exits 0 on `hm_ai_evaluation_set` (create once per `AGENTS.md` step 5), the existing 438 tests still pass plus the new ones, no SKIP line, zero live LLM calls. Filters: `php tests/run.php evaluation`.

**Tests** (`tests/evaluation/`; offline, stub `LlmProvider` / `LlmTransport` via `LlmProviderFactory::fromConfig($fakeConfig, 'anthropic', $stub)`):

- `evaluation_set_test.php`: file loads, 20 samples, ids unique, version 1; every required tag present; schema-violation table (bad JSON, duplicate id, extra key, hierarchy gap, priority without L3, L3 without priority, bad priority code, blank/too-long description, unknown tag) each throws `EvaluationException`; self_assign samples have assignee = creator; ambiguous_technician samples have assignee null. Live: schema + seed applied, `EntityResolver::problems()` is empty for all samples, every creator and assignee exists, each expected priority equals the seeded L3 default, deliberate non-matches (`421`, "Luis", "Juan") do not resolve to any location/user; leaves the baseline schema.
- `scorer_test.php`: scoring table (correct, wrong, missing, expected-null correct, expected-null wrong, error sample = six failed); a wrong L3 also fails priority; summary per-field and overall percentage on a hand-built set; median odd/even/one value; latency over-15 s count; target evaluation pass/fail and `n/a` for a subset; `proposedInvalid` (999 blanked = 1, cascade L2+L3 = 2, parser-rejected string not counted, unusable raw output = `null`); `returnedInvalidIds` flags a hand-built inconsistent prefill.
- `runner_test.php` (live part): a scripted provider run of one sample on seeded data (tool use then final answer) yields the expected record: fields, `invalid_ids_proposed`, tokens and tool names read from the log row, one new log row per sample; an `LlmException` 429 gives `status` `error`, 503 `AI_PREFILL_UNAVAILABLE`, six `error` fields, and the next sample still runs; a throwing agent factory (`RuntimeException`) is recorded as `INTERNAL` without its message; consecutive-error abort leaves `not_run` samples and `complete` false; stub transport returning 401 with the fake key in the body: the text, JSON and Markdown outputs and the merged report contain no fake key, `Authorization`, `Bearer`, password (`str_contains` checks via `assert_true` with labels).
- `cli_test.php`: subprocesses (array-form `proc_open`, short-lived, `getenv()` merged): no args, `--provider=foo`, `--provider=devexpert --ids=zz` exit 2 with usage on stderr and no config/DB access (run with an `APP_ROOT`-independent check that the output names no config key); `--help` exit 0; `EvaluationOptions::parse` table (valid, duplicates, unsafe `--out`, merge needs two files); `--merge` of two fixture subset reports gives a complete report. No test runs the real provider; `--check` is not run in tests (needs real config).
- Source scan of `src/Evaluation/` and `eval/run.php`: no `curl_`, `proc_open`, `INSERT`/`UPDATE`/`DELETE`/`REPLACE`/DDL, no `CURLOPT`, no `getenv('...KEY')`; `src/Evaluation/` has no `echo`, `print`, `exit`, `die`, `var_dump`, `error_log`, and no `fopen`/`file_put_contents` (the CLI writes files).

**Negative checks** (temporary, restore sha256-identical; each must fail a test): expected-null counted correct when non-null; missing scored as wrong; error sample skipped from the denominator; `invalid_ids_returned` read from the proposed count; median taken as the lower middle; fake key written into `error.detail`; provider whitelist removed; report file overwritten when it exists.

**Manual (orchestrator, later, not the implementer)**: seed `hm_ai_evaluation_set` (schema, then `php db/seed.php`); `php eval/run.php --provider=devexpert --check` (zero cost); then `php eval/run.php --provider=<p>` once per provider (DevExpert may be split in two with `--ids` and `--merge`, quota is weekly); commit `docs/evaluation/*`. The implementer makes **no live call**.

## Evidence To Capture

`./init.sh` summary (files, tests, failures, no SKIP), `php tests/run.php evaluation` count, test names per scenario, negative-check results, `php eval/run.php --help` and the exit-2 outputs, the final DB state (baseline schema), and the explicit line "Live evaluation runs: NOT RUN by the implementer (orchestrator, one per provider)". Report paths and per-provider results are recorded by the orchestrator in `feature_list.json` and `docs/risks-and-open-questions.md` after the live runs.

## Validator Checklist

- [ ] The CLI runs the real `WorkOrderInferenceHandler` in-process with `PrefillAgent::fromDefaultConfig($provider)`; no prompt, loop, validator, tool or endpoint change.
- [ ] 20 samples with the required coverage; expected entities by name; live test proves they exist on a seeded DB; deliberate non-matches are `null`.
- [ ] Scoring and invalid-id definitions match this spec (null handling, errors counted incorrect, returned vs proposed).
- [ ] Reports (stdout, JSON, MD) carry no key, header, password, token or raw output; files never overwritten.
- [ ] Provider and `--ids` validated before config/DB; exit codes as specified.
- [ ] All new tests offline; existing 438 still pass; `./init.sh` zero live calls; baseline schema left.
- [ ] Docs updated as listed; only this feature's `feature_list.json` entry and `PROGRESS.md` section edited; no live run claimed.

## Open Decisions (defaulted; confirm or override)

1. The "0 invalid ids" target uses `invalid_ids_returned` (what reaches the frontend); `invalid_ids_proposed` is reported but informational. Flip by one constant in `Scorer` if the user wants model hallucinations to fail the target.
2. "About 15 s" is strict: pass only if the maximum `wall_ms` is <= 15000; the median and the count above 15 s are always printed.
3. Errored samples count as six incorrect fields (accuracy cannot be inflated by failures).
4. Expected values e14 to e16 (ambiguous typology) and e03/e18 ("Me encargo yo", "lo llevo yo") are judgement calls on product intent; the user may adjust them before the live runs (bump `version`).
