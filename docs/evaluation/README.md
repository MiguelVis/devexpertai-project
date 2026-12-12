# AI Prefill evaluation

How to measure how well AI Prefill fills in a work order, and how to read the result.
Technical detail: `docs/specs/ai-evaluation-set.md` (full design) and `ARCHITECTURE.md`, section "Evaluation".

## What it measures

AI Prefill turns a free-text description into a draft work order with six fields: location, typology levels 1, 2 and 3, priority and assignee.
The evaluation feeds it 20 known descriptions and compares what comes back with the answer we expect for each field.

It checks the three success criteria of `docs/build-brief.md`:

| Target | Rule |
| --- | --- |
| Fields correct | at least 80% of all expected fields |
| Invalid ids | 0: no id proposed by the model was rejected by the backend, and none reached the form |
| Latency | the slowest sample takes 15 s or less |

## The evaluation set

`eval/samples.json` holds 20 samples (`e01` to `e20`). Each one has:

- `description`: a realistic problem report in Spanish;
- `creator`: the technician who writes it (matters for "asígnamelo");
- `tags`: what the sample tests (see below);
- `expected`: the six expected values, written as names from `docs/seed-data.md` (location name, typology names, technician full name, priority code `LOW` / `MEDIUM` / `HIGH`).

Names are resolved to database ids at run time, so re-seeding does not break the samples.

**`null` means "this field must stay empty".** Some samples are traps on purpose: the correct answer is to leave the field empty rather than guess.

| Tag | Samples | What a correct answer does |
| --- | --- | --- |
| `plain` | e01, e12, e13, e17, e20 | Fills location, typology and priority; no assignee |
| `self_assign` | e02, e03, e18 | Assigns the creator ("asígnamelo", "me encargo yo") |
| `named_technician` | e04, e05, e08, e19 | Assigns the technician named in the text |
| `ambiguous_technician` | e06, e07 | Leaves the assignee empty: the name ("Juan") matches more than one technician |
| `unknown_technician` | e11 | Leaves the assignee empty: the name ("Luis") is not a technician |
| `unknown_location` | e09, e10 | Leaves the location empty: the place is not in the catalog (room 421, a corridor) |
| `ambiguous_typology` | e14, e15, e16 | Fills the typology only down to the level that is clear, and leaves the rest (and the priority) empty |

## How a result is scored

Every field of every sample gets one result:

| Result | When |
| --- | --- |
| correct | same value as expected, or both empty |
| wrong | a different value, or a value where empty was expected |
| missing | a value was expected and the field came back empty |
| error | the whole sample failed (provider error, timeout, unusable answer) |

- **All or nothing.** There is no partial credit.
- **No allowance for knock-on errors.** A wrong level-3 typology usually brings the wrong default priority, and both count as wrong.
- **Accuracy** = correct fields / (6 x samples run). A full run has 120 fields. Wrong, missing and errored fields all count against it; one failed sample costs 6 fields (5%).
- **Invalid ids** are counted from the AI Prefill log: the model's raw answer is compared with what was left after the backend checked every id against the database.
- **Latency** is the time the user would wait for the prefill (`wall_ms`), reported as min / median / max.

## Running it

A live run calls the real LLM: it uses provider quota (about 70,000 to 175,000 input tokens per full run on 2026-12-07) and takes 1 to 2 minutes.
The normal gate (`./init.sh`) never calls an LLM: its evaluation tests use fake providers.

1. **Pick a seeded database.** The script reads the database named in `config/config.php` and adds one `ai_prefill_log` row per sample. Prefer a feature database (`hm_*`) over `hotel_maintenance`.
   If its seed data is missing (for example after `./init.sh`, which re-applies the schema), re-seed it. This deletes all rows of that database:

   ```bash
   /c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf <database> < db/schema.sql
   php db/seed.php
   ```

2. **Check the setup** (no LLM call, no report). It fails with exit code 3 and lists what is missing if a sample cannot be resolved or the provider is not configured:

   ```bash
   php eval/run.php --provider=anthropic --check
   ```

3. **Run it**, one provider at a time:

   ```bash
   php eval/run.php --provider=anthropic
   php eval/run.php --provider=devexpert
   ```

Useful options (all in `php eval/run.php --help`):

- `--ids=e09,e14`: run only some samples (to retry one or to save quota). A subset report is marked incomplete and its targets show `n/a`.
- `--out=docs/evaluation/<name>`: report name, without extension. The default is `docs/evaluation/<UTC date>-<provider>`. Existing reports are never overwritten; a `-2`, `-3` suffix is added.
- `--merge=a.json,b.json`: combine subset reports of the same provider into one (no LLM call).
- `--max-consecutive-errors=N`: stop after N failed samples in a row (default 3).

Exit codes: 0 all fine (and targets met on a full run), 1 a sample failed or a target was missed, 2 wrong arguments, 3 setup problem.

## Reading a report

Each run writes `<name>.md` (for people) and `<name>.json` (for tools) in this folder. They never contain the descriptions, the model's raw answer, API keys or passwords.

The Markdown report has three parts:

1. **Targets**: the three criteria with `PASS` or `FAIL`.
2. **Summary**: per field, how many were correct, wrong, missing or errored; overall accuracy; invalid ids; latency; tool calls and tokens.
3. **Samples**: one row per sample with its score (for example `5/6`), time, tool calls, tokens and, in Notes, which fields failed (expected vs actual).

To understand a failure, look the sample id up in `eval/samples.json`.

## Results so far

Runs of 2026-12-07, evaluation set version 1:

| Provider | Fields correct | Invalid ids | Latency min / median / max | Report |
| --- | --- | --- | --- | --- |
| anthropic (`claude-haiku-5-5`) | 111/120 = 92.5% | 0 | 2.3 / 3.1 / 5.7 s | `2026-12-07-anthropic.md` |
| devexpert (`chat`) | 117/120 = 97.5% | 0 | 2.6 / 3.9 / 8.1 s | `2026-12-07-devexpert.md` |

Both meet all three targets.

- **anthropic.** e09 failed once (the model's final answer was not JSON), which costs 6 fields. Its single retry (`2026-12-07-anthropic-retry-e09.md`, not merged into the main report) gave 5/6: it filled in a location where none was expected. e14 and e15 left typology levels empty.
- **devexpert.** e14 chose a level-3 typology (and so a priority) where the description is ambiguous; e15 left level 1 empty.
- **Caveats.** 20 samples and one run per provider, so there is no measure of variance. The script calls AI Prefill in-process, so it does not measure the HTTP layer or the Apache time limit. Open questions are tracked in `docs/risks-and-open-questions.md`.

## Changing the evaluation set

- **Editing a sample.** Keep the names exactly as in `docs/seed-data.md`; run `--check` to confirm they resolve.
- **Rules** enforced when the file loads:
  - a lower typology level needs the level above;
  - priority is set if and only if level 3 is set (priority is always the level-3 default);
  - tags come from the list above.
- **Tests that pin the set** (`tests/evaluation/evaluation_set_test.php`), checked by `./init.sh`:
  - exactly 20 samples, `version` 1;
  - `self_assign` samples expect the creator;
  - `ambiguous_technician` and `unknown_technician` samples expect no assignee.
- **Bumping `version`.** When samples or expectations change meaningfully, bump `version` so that new reports are not compared with old ones as if they were the same test. The version is also a constant (`EvaluationSet::VERSION`), so bumping it, or adding or removing samples, means updating that constant and the tests in the same change.
