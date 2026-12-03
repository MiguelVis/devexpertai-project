# Progress Log

## Current Verified State

- Repository root: `devexpertai-project/`
- Standard startup path: `./init.sh` (Git Bash on Windows)
- Standard verification path: `./init.sh` = PHP >= 8 check + `php -l` on all project `.php` files + `php tests/run.php`. Exits non-zero on any failure; starts no long-running process.
- Serving: `php -S 127.0.0.1:8080 -t public` (dev) or XAMPP Apache at `http://localhost/devexpertai/` (Include configured on this machine).
- Local config: copy `config/config.example.php` to `config/config.php` (git-ignored); the gate only warns if it is missing.
- Last accepted feature: `api-location-catalog` (merged in PR #22, 2026-12-03). Merged so far: `bootstrap-project-skeleton`, `db-schema` (+ change requests 1-4, ADR 0002), `api-post-json-router`, `spike-stdio-subprocess-windows`, `db-seed-data`, `mcp-server-handshake`, `api-login`, `api-token-guard`, `spike-llm-tool-calling` (DevExpert only; Anthropic not run, no key), `api-location-catalog`.
- Current next ready feature: `api-typology-catalog` (also ready: `api-get-users`, `ai-messages-adapter`)
- Current blocker: none
- Last verified at: 2026-12-03 (`./init.sh` exit 0 on `poc-mvp` @ 0afd72d; live DB tests skip in the main checkout by design; XAMPP `Authorization` check passed)

## Session Log

### Session 001

- Date: 2026-11-17
- Goal: Run discovery and create the minimal startup harness.
- Completed: discovery docs (`CONTEXT.md`, `docs/build-brief.md`, `docs/domain-model.md`, `docs/technical-discovery.md`, `docs/risks-and-open-questions.md`, `docs/adr/0001-php-backend-runs-agent-loop.md`, `DESIGN.md`) and the harness (`AGENTS.md`, `init.sh`, `PROGRESS.md`, `feature_list.json`).
- Verification run: JSON validation and dependency check of `feature_list.json`; `./init.sh` run.
- Evidence captured: see the verification output in the session that created this log.
- Files or artifacts updated: listed above.
- Known risk or unresolved issue: tool calling on DevExpert inference is unverified, and the stdio subprocess on Windows is unproven. Both have spike features early in the list.
- Next best step: `bootstrap-project-skeleton`, then the two spikes, before building the AI connector.

### Session 002

- Date: 2026-11-17
- Goal: Implement `bootstrap-project-skeleton` (spec `docs/specs/bootstrap-project-skeleton.md`).
- Completed: `public/` web root (placeholder `index.html`, placeholder `api/index.php`, vendored W3.CSS 5.01 + `SOURCE.txt`), `src/bootstrap.php`, `src/Config.php`, `config/config.example.php`, `config/apache.conf.example`, plain PHP test runner (`tests/run.php`, `tests/lib/assert.php`, `tests/lib/dev_server.php`, 3 test files, 14 tests), real `init.sh` gate, `.gitignore`, `.gitattributes` (vendor files `-text`).
- Verification run and evidence:
  - `./init.sh` without `config/config.php`: `Syntax check: 10 files, 0 errors`, `14 tests, 0 failures`, config warning, exit 0. Also exit 0 with `config/config.php` present.
  - `php tests/run.php`: `14 tests, 0 failures`, exit 0. `php tests/run.php serving`: 1 test, exit 0.
  - Failure paths (temporary files, removed): failing test -> `FAIL ... :: deliberate failure: Expected 1, got 2`, runner exit 1 and `./init.sh` exit 1; non-array test file -> exit 1; zero tests (`php tests/run.php no-such-test-xyz`) -> `No tests found.`, exit 1; parse error -> `SYNTAX ERROR: ./src/zz_tmp_parse_error.php`, `Syntax check: 11 files, 1 errors`, exit 1.
  - Serving test (short-lived `php -S`, array-form `proc_open`): `/` 200, `w3.css` 200 with `W3.CSS 5.01`, `POST /api/` 200 `application/json` `{"ok":true,"service":"hotel-maintenance-api"}`. No `php.exe` left afterwards (`tasklist`).
  - Manual curl smoke against `php -S`: same JSON and headers; `/../config/config.example.php` -> 404.
  - Config: `config/config.php` ignored (`.gitignore:2`); only the two example files are addable under `config/` (`config/apache.conf` ignored by `.gitignore:3`).
  - W3.CSS SHA-256 `702af7dd8f2a18c566eead0add596d880f05e1d92b096d1cf07f129288b143c0` (24,743 bytes), unmodified.
  - XAMPP Apache (Scenario 4): done by the orchestrator with the user's approval: `config/apache.conf` created (git-ignored) with `<PROJECT_ROOT>` = `C:/Users/mgarcia/Desktop/mgl/Dev/devexpertai-project`; `httpd-vhosts.conf` backed up and `Include ".../config/apache.conf"` appended; `httpd.exe -t` Syntax OK; Apache restarted 14:08. `GET http://localhost/devexpertai/` 200; `POST /devexpertai/api/` 200 `{"ok":true,"service":"hotel-maintenance-api"}`; existing sites still respond (302). Implementer read-only re-check: same 200s, JSON content type, `w3.css` 200 24,743 bytes.
- Not done: visual browser check of the placeholder page at 360px width (no browser available in this session).
- Docs updated: `ARCHITECTURE.md` (new), `CONSTRAINTS.md` (new), `AGENTS.md`, `docs/technical-discovery.md`, `docs/risks-and-open-questions.md` (test tooling resolved), spec Implementation Notes.
- Known risk or unresolved issue: none new. Note for `api-post-json-router`: clean URLs need `RewriteBase` under the Alias and a router script for `php -S`.
- Next best step: independent validation of `bootstrap-project-skeleton` (feature-validator); after acceptance, `db-schema`.

### Validation: bootstrap-project-skeleton (2026-11-17)

- Verdict: accept (independent feature-validator).
- Re-run: `./init.sh` (no config) → 10 files 0 syntax errors, 14 tests 0 failures, warning, exit 0; `init.sh` is 100755, LF, `set -euo pipefail`.
- Failure paths (temporary files, removed): failing test → FAIL line, runner exit 1, `init.sh` exit 1; non-array file → exit 1; top-level throw → exit 255; zero tests → exit 1; parse error in `db/` and in a filename with spaces → SYNTAX ERROR, `init.sh` exit 1.
- `php -S` (repo dev_server helper): `POST /api/` 200 `application/json` `{"ok":true,"service":"hotel-maintenance-api"}`; `GET /` 200; `/../config` and `/../src` → 404; no php.exe left.
- XAMPP (read-only): `/devexpertai/` 200, identical to `public/index.html`; `POST /devexpertai/api/` 200 JSON; `w3.css` 200 24,743 B; traversal 404; `/assets/` listing 403.
- Config: `config/config.php` ignored (`.gitignore:2`), `apache.conf` ignored (`.gitignore:3`); only the example files are addable; no secrets in the diff.
- W3.CSS SHA-256 `702af7dd...143c0` matches `SOURCE.txt` and a fresh upstream download; vendor `-text` rule justified (`core.autocrlf=true` would break the hash).
- Not done: 360px visual check. Judged non-material for a stock W3.CSS placeholder; do it with the first `ui-*` feature.
- Low notes (non-blocking): runner prints no FAIL line when a test file throws at load time (the gate still fails); free-port race in the dev_server helper.

### Session 003 (design change, no feature)

- Date: 2026-11-27
- Goal: User-approved design change: use Google Material Symbols for icons, hosted locally (exception to "no dependencies beyond W3.CSS").
- Completed: vendored `public/assets/vendor/material-symbols/MaterialSymbolsOutlined.woff2` (static Outlined, FILL 0 / wght 400, matches the Stitch designs; 325,336 B, SHA-256 `c596b364...6312`) + `LICENSE` (Apache 2.0) + `SOURCE.txt`; `public/assets/css/icons.css` (`@font-face`, `font-display: block`, `.material-symbols-outlined`); `tests/bootstrap/icons_test.php` (3 tests: SHA matches SOURCE.txt, relative URL and no Google URLs in icons.css, `php -S` serves css + font).
- Verification: `./init.sh` exit 0, 12 files, 17 tests, 0 failures. Content type `font/woff2` from both `php -S` and XAMPP Apache (`/devexpertai/...` 200, 325,336 B).
- Docs updated: `DESIGN.md` (`icons` tokens, Icons section, Don'ts), `CONSTRAINTS.md` (icon rule), `AGENTS.md`, `ARCHITECTURE.md`, `docs/build-brief.md`, `docs/technical-discovery.md`.
- Not done: no page uses icons yet (the first `ui-*` feature links `assets/css/icons.css`); Stitch PNGs in `docs/design/stitch/` are untracked and not yet referenced from `DESIGN.md`.
- Next best step: unchanged, `db-schema`.

### Session 003b (design: all Stitch screens)

- Date: 2026-11-27
- Goal: Document every Stitch export in `DESIGN.md` and adopt the Stitch visual style.
- User decisions: Stitch palette and Source Sans 3 (hosted locally, second approved font); dashboard keeps the specified content (5 status + 3 priority tiles) with the Stitch tile look, no recent activity list; list gets the Stitch layout and row buttons but no search, filters, sorting or pagination; the floating AI button is on the dashboard and the list.
- Completed: `DESIGN.md` rewritten (Stitch asset table with "use / ignore" per image, teal tokens with AA-safe `primaryStrong`, status/priority tag pairs, Source Sans 3 typography, layout, side menu, dialogs, components, screens 1-6). Vendored `public/assets/vendor/source-sans-3/SourceSans3-latin.woff2` (28,872 B, SHA-256 `19143dca...c7d5`) + `OFL.txt` + `SOURCE.txt`; `public/assets/css/fonts.css`; `tests/bootstrap/fonts_test.php` (3 tests). UI feature entries in `feature_list.json` updated (behaviour, notes; `ui-work-order-list` verification no longer says "FAB only on this screen"). `docs/build-brief.md` (MVP step 2, Stitch features out of the PoC), `AGENTS.md`, `CONSTRAINTS.md`, `ARCHITECTURE.md`, `docs/technical-discovery.md`.
- Verification: `./init.sh` exit 0, 13 files, 20 tests, 0 failures. Contrast ratios computed for every token pairing (all text pairings >= 4.5:1; white on `#009688` is 3.67:1, so it is limited to large bold text).
- Side menu has only Dashboard and Partes de trabajo, as in Stitch; work orders are created from the list's "Nuevo parte" and the AI button (confirmed by the user). Hotel name: "Demo Hotel" (user decision; replaces the Stitch placeholder "Grand Hotel").
- Next best step: unchanged, `db-schema`.

### Session 003c (design: hotel brand)

- Date: 2026-11-27
- Added `public/assets/img/brand/` (user-supplied PNGs): `favicon.png` 180×180, `logo-mark.png` 330×313 (navy tile), `logo-white.png` 714×374 (white stacked, for teal), `logo.png` 714×374 (navy stacked, for white). Checked: transparent backgrounds, no stray marks (the first `logo.png` had a red smudge and the first `logo-white.png` was navy; both replaced by the user), white logo rendered on `#009688` and verified visually.
- `DESIGN.md`: new Brand section (placement, display sizes, `alt`, relative favicon links); login header and brand header use the logos; "Logo" open question closed. `ARCHITECTURE.md` layout updated.
- Verification: `./init.sh` exit 0, 13 files, 20 tests, 0 failures. Next best step unchanged: `db-schema`.

### Session 003d (design: states and transparent AI Prefill)

- Date: 2026-11-27
- `DESIGN.md`: new "States and Feedback" section (loading, load failure with Reintentar, empty list, saving, validation, success toast, discard confirmation, expired session → login with notice, logout without confirmation); JavaScript scope rule extended accordingly.
- User decision: AI Prefill is transparent. Form 5b opens with only the fields the AI determined; no highlight, "IA" label, notes or messages. An AI failure or timeout opens 5b with just the description. Prefill notes remain, but only in the AI Prefill log. Updated `DESIGN.md` (removed the `ai` colour token), `CONTEXT.md` (Prefill Note), `docs/build-brief.md`, `docs/domain-model.md`, `docs/technical-discovery.md`, and `feature_list.json` (`api-work-order-inference` title, behaviour and test; `ui-ai-prefill` behaviour and manual checks).
- Docs only; no code changed. Next best step unchanged: `db-schema`.

### db-schema (implementer, 2026-11-27)

- Goal: `db/schema.sql` drop-and-create script for all 10 domain tables, with FK, UNIQUE and CHECK integrity, plus guarded live DB tests. Spec: `docs/specs/db-schema.md`. Worktree database: `hm_db_schema`.
- Completed: `db/schema.sql` (10 tables, utf8mb4_unicode_ci, InnoDB, named `fk_`/`uq_`/`chk_`/`ix_` constraints, CASCADE only on `auth_tokens.user_id` and `work_order_status_history.work_order_id`, hashed tokens, JSON_VALID checks on the AI Prefill log); `tests/lib/db.php` (hm_-only guard, PDO connect, SQL splitter, applier); `tests/db/db_helper_test.php` (3 connection-free tests); `tests/db/schema_test.php` (7 live tests); `init.sh` database follow-up lines.
- Finding: with `utf8mb4_unicode_ci`, `CHECK (status IN (...))` accepted `En resolucion` (accent/case-insensitive). The CHECKs now compare `COLLATE utf8mb4_bin`. Recorded in the spec Implementation Notes and `CONSTRAINTS.md`.
- Verification run and evidence:
  - MariaDB 10.4.27, server `sql_mode` not strict. `CREATE DATABASE IF NOT EXISTS hm_db_schema ...` -> exists.
  - `mysql.exe --defaults-extra-file=config/mysql.cnf hm_db_schema < db/schema.sql` twice -> exit 0 both; `SHOW TABLES` -> the 10 tables. Manual FK probe on `level2_typologies` -> `ERROR 1452`.
  - `php tests/run.php db` -> 10 tests, 0 failures (1452/1451/1062/4025 cases, `En resolución` round-trip, cascades, JSON checks).
  - Guard: renaming `config/config.php` was denied by session permissions; instead `tests/db/schema_test.php` was loaded in-process with `APP_ROOT` pre-defined: no config -> `SKIP tests/db/schema_test.php: config/config.php is missing`; temporary fixture with `db.name = hotel_maintenance` -> `SKIP ...: db.name is not a disposable hm_* database`; 0 tests, no connection. Fixture removed.
  - `./init.sh` -> `Syntax check: 16 files, 0 errors`, `30 tests, 0 failures`, exit 0. `init.sh` LF and 100755. No `php.exe` left. `hm_db_schema` left with empty tables. Only `hm_db_schema` was touched.
- Docs updated: `ARCHITECTURE.md` (layout, new Database section, verification note), `CONSTRAINTS.md` (4 DB rules), `AGENTS.md` (startup step to create DB and apply schema; step 5 after the repair below), `docs/technical-discovery.md` (Data and Storage sentence), spec Implementation Notes.
- Not done: `./init.sh` with `config/config.php` actually absent (see guard note).
- Known risk: re-running `db/schema.sql` deletes all rows by design (PoC). The validator needs its own `hm_*` database or may reuse `hm_db_schema`.
- Next best step: independent validation of `db-schema`; after acceptance, `db-seed-data`.

#### db-schema repair (implementer, 2026-11-27, after validator verdict `revise`)

- Validator findings: (1) docs claimed the DB tests skip without the database, but with a valid `hm_*` `db.name` and no database they fail with `Unknown database`, and `AGENTS.md` put the DB step after `./init.sh`; (2) `utf8mb4_bin` is PAD SPACE on MariaDB 10.4, so `'Pendiente '` passed the status/priority CHECKs.
- Fixes: `AGENTS.md` startup now has config (step 4) and database creation (step 5) before `./init.sh` (step 6), stating the `Unknown database` failure; `ARCHITECTURE.md` Verification says SKIP only for missing config or non-`hm_*` name, FAIL for a missing database; `init.sh` prints the database hint before the tests (when `config/config.php` exists) and again at the end; `db/schema.sql` CHECKs now `CAST(col AS BINARY) IN (...)`; `tests/db/schema_test.php` asserts 4025 for `'Pendiente '`, `'En resolución '`, `'Alta '`; `CONSTRAINTS.md`, `ARCHITECTURE.md` Database and the spec Implementation Notes updated.
- Verification: schema applied twice via mysql client (both OK, 10 tables); via mysql client `En resolución` stored as `...C3B36E` and `'Pendiente '` -> `ERROR 4025`; `php tests/run.php db` -> 10 tests, 0 failures; `./init.sh` -> 16 files 0 syntax errors, 30 tests 0 failures, exit 0, hint visible before tests; `init.sh` LF, 100755; no `php.exe` left; only `hm_db_schema` touched.
- Status stays `passing`; ready for re-validation.

#### db-schema acceptance (validator, 2026-11-27)

- Independent re-validation verdict: **accept**. Re-ran `./init.sh` (16 files 0 syntax errors, 30 tests 0 failures, gate passed); applied `db/schema.sql` twice via mysql client (OK/OK, 10 tables); `CHECK_CONSTRAINTS` use byte comparison on all status/priority checks; 4025 for trailing-space, unaccented and unknown values; `En resolución` round-trips byte-identical; 1452/1451 FK probes; `php tests/run.php db` 10/0; no-config SKIP reproduced in-process. Scope, secrets and cleanup checked; only `hm_db_schema` touched.
- Status set to `accepted`. Next best step: `db-seed-data`.

#### db-schema change request (implementer, 2026-11-27)

- Trigger: user change request after acceptance (commit d1e7bbb, unpublished); feature reopened `in_progress`. Spec: `docs/specs/db-schema.md` section "Change Request (2026-11-27)".
- Completed: `db/schema.sql` now creates the lookup tables `statuses` (fixed ids 1-5, `is_closed`, `sort_order`) and `priorities` (fixed ids 1-3, `sort_order`) and inserts their rows; `work_orders.status_id` / `priority_id`, `work_order_status_history.status_id` and `level3_typologies.default_priority_id` are `INT UNSIGNED NOT NULL` RESTRICT FKs; the VARCHAR status/priority columns, their `CAST(... AS BINARY)` CHECKs and `ix_work_orders_status` are gone; drop order is reverse dependency (12 tables); header comment rewritten. `tests/db/db_helper_test.php` (12 CREATEs, exactly 2 INSERTs into statuses then priorities, ENUM/AS BINARY banned) and `tests/db/schema_test.php` (8 live tests per the CR) updated. Status transition rules stay out of the database.
- Verification: schema applied twice via the mysql client over the pre-CR schema (exit 0 both), 12 tables, lookup hex exact (`En resolución` = `456E207265736F6C756369C3B36E`), only the 5 expected CHECKs; manual probes 1452 (L2 unknown L1) and 1062 (`En resolucion` look-alike in `statuses`), schema re-applied; `php tests/run.php db` -> 11 tests, 0 failures; `./init.sh` -> 16 files 0 syntax errors, 31 tests 0 failures, gate passed. No `php.exe` left; `hm_db_schema` left with 5 statuses, 3 priorities, every other table empty; no other database touched.
- Docs updated: `ARCHITECTURE.md` (Database: tables, naming, integrity, domain values, lifecycle, drop-and-create, tests), `CONSTRAINTS.md` (status/priority storage rule replaced), `docs/domain-model.md` (Status and Priority concepts, fixed ids, transitions enforced by the API), `docs/technical-discovery.md` (Data and Storage sentence).
- Not changed (per spec): `init.sh`, `AGENTS.md`, `tests/lib/db.php`. Their "drop-and-create, deletes all rows" wording is now slightly imprecise (the fixed lookup rows are re-inserted); harmless, left for a later doc pass.
- Status: `passing`, ready for independent validation. Next best step after acceptance: `db-seed-data` (L3 rows must use `default_priority_id` 1-3).

#### db-schema change request acceptance (validator, 2026-11-27)

- Independent validation of the change request (statuses/priorities lookup tables): **accept**. Re-ran `./init.sh` (16 files 0 syntax errors, 31 tests 0 failures, gate passed); applied `db/schema.sql` twice via mysql client (OK/OK, 12 tables); lookup rows and `En resolución` hex exact; only 5 CHECKs; 4 RESTRICT FKs. Probes: priority FK 1452 with a valid L2, history status 6 -> 1452, look-alikes -> 1062, deleting referenced lookup rows -> 1451. `php tests/run.php db` 11/0. Scope, secrets and cleanup checked; only `hm_db_schema` touched.
- Nits left: `)ENGINE` missing space in `level3_typologies`; "deletes all rows" wording in `init.sh`/`AGENTS.md` ignores the re-inserted lookup rows.
- Status set to `accepted`. Next best step: `db-seed-data` (L3 rows use `default_priority_id` 1-3; do not write to `statuses`/`priorities`).

### Session 005 (change: priority code)

- Date: 2026-11-30
- Goal: user change to `db-schema` after merge: priorities get a stable `code` used internally; `name` is UI display text only.
- Completed: `priorities.code` (`LOW`, `MEDIUM`, `HIGH`, unique) in `db/schema.sql`; `tests/db/schema_test.php` checks the codes and rejects look-alike codes; docs updated (`CONTEXT.md`, `docs/domain-model.md`, `ARCHITECTURE.md`, `CONSTRAINTS.md`, `DESIGN.md`, `docs/specs/db-schema.md` Change Request 2) and the priority wording of `db-seed-data`, the typology, create, list and summary API features in `feature_list.json`.
- Verification run: `./init.sh` exit 0 (16 files, 31 tests, 0 failures); schema applied to `hm_priority_code`. Independent validator: **accept** (evidence in the `db-schema` entry of `feature_list.json`). Follow-ups applied: collation test covers `priorities.code`, spec status line updated.
- Next best step: statuses get the same code treatment (pending user values); then `db-seed-data`.

### Session 006 (change: status code)

- Date: 2026-11-30
- Goal: user change to `db-schema`: statuses get a stable `code` used internally, like priorities; `name` is UI display text only.
- Completed: `statuses.code` (`PENDING`, `ASSIGNED`, `SOLVING`, `SOLVED`, `CANCELLED`, unique) in `db/schema.sql`; `tests/db/schema_test.php` checks the codes, rejects look-alike codes and checks the code collation; docs updated (`CONTEXT.md`, `docs/domain-model.md`, `ARCHITECTURE.md`, `CONSTRAINTS.md`, `DESIGN.md`, `docs/specs/db-schema.md` Change Request 3) and the status wording of the create, list, summary and update API features in `feature_list.json`.
- Verification run: `./init.sh` exit 0 (16 files, 31 tests, 0 failures); schema applied to `hm_status_code`. Independent validator: **accept** (evidence in the `db-schema` entry of `feature_list.json`), no repairs requested.
- Next best step: after merge, `db-seed-data`, `api-post-json-router`, `spike-stdio-subprocess-windows`.

### api-post-json-router (implementer, 2026-11-30)

- Goal: POST-only JSON front controller and router with one error shape (spec `docs/specs/api-post-json-router.md`). Worktree database: `hm_api_post_json_router` (untouched by this feature beyond the existing DB tests).
- Completed: `src/Api/ApiError.php`, `Request.php`, `Response.php`, `EndpointResolver.php`, `Router.php`, `src/Api/routes.php` (empty table); `public/api/index.php` rewritten as a thin front controller; `public/api/.htaccess` (rewrite with base detection). Tests: `tests/api/endpoint_resolver_test.php` (5), `tests/api/router_test.php` (10), `tests/api/http_test.php` (2); `tests/bootstrap/serving_test.php` API part now expects 404 `NOT_FOUND` for `POST /api/`. Spec defaults taken: `POST /api/` = 404, empty body = `{}`, no Content-Type check, UPPER_SNAKE codes.
- Verification run and evidence:
  - `php tests/run.php api` -> 17 tests, 0 failures; `php tests/run.php serving` -> 1 test, 0 failures.
  - `./init.sh` -> `Syntax check: 25 files, 0 errors`, `48 tests, 0 failures`, `== Gate passed ==`.
  - Manual smoke on `php -S 127.0.0.1:8103 -t public` (curl denied by session permissions; requests sent with PHP's HTTP client via `tests/lib/dev_server.php` `http_request`): GET/PUT/DELETE/OPTIONS `/api/login` -> 405, `Allow: POST`, `application/json; charset=utf-8`, `{"error":{"code":"METHOD_NOT_ALLOWED","message":"Método no permitido. Usa POST."}}`; POST `{}` `/api/no-such-endpoint`, POST `/api/`, POST `/api/index.php/no-such-endpoint`, POST `{bad` `/api/no-such-endpoint` -> 404 `{"error":{"code":"NOT_FOUND","message":"Endpoint no encontrado."}}`; GET `/` -> 200.
  - `php -S` fallback probe (scratch docroot, removed): `/api/login` reaches `api/index.php` with `SCRIPT_NAME=/api/index.php`, resolved `login`; no router script needed.
  - Scenario 6 (XAMPP Alias + `mod_rewrite`): not run, post-merge (Alias points at the main checkout; XAMPP not touched).
- Docs updated: `ARCHITECTURE.md` (layout, clean URLs per serving mode, new API section), `CONSTRAINTS.md` (route table / ApiError / no logging of bodies or headers), `docs/technical-discovery.md` (pointer to the router and error shape), `config/apache.conf.example` (step 6 expects 404 JSON; `mod_rewrite` note).
- Known risk: `mod_rewrite` on this XAMPP is unconfirmed until Scenario 6 runs; without it only `api/index.php/<endpoint>` works under Apache. The manual dev server on 8103 could not be killed from this session (kill needed approval); it is a background task that the harness ends with the session.
- Status: `passing`, ready for independent validation. Next best step: validate `api-post-json-router`; after acceptance, `api-login` / `api-token-guard` register real endpoints in `src/Api/routes.php`.
- Validation (independent validator, 2026-11-30): **accept**. Re-ran `./init.sh` (25 files, 0 errors; 48 tests, 0 failures; gate passed) and its own 405/404 smokes on port 8103 plus in-process probes (deep nesting/BOM -> 400; non-array/TypeError -> 500 with one log line, no leak). Low, non-blocking notes for later API features: an `ApiError` with a non-UTF-8 message escapes `Router::dispatch` (still a 500 via the front controller, but logged as "API bootstrap"); `ApiError` status is not range-checked; a numeric-key JSON object body decodes to a list. Scenario 6 (XAMPP + `mod_rewrite`) remains to run after merge. Status: `accepted`.

### spike-stdio-subprocess-windows (implementer, 2026-11-30)

- Goal: prove a PHP parent can drive a PHP stdio child with array-form `proc_open` on XAMPP Windows (NDJSON, per-read timeout, no orphan `php.exe`). Spec: `docs/specs/spike-stdio-subprocess-windows.md`.
- Completed: `spikes/stdio-subprocess/child.php` (NDJSON echo child: `echo`, `big`, `env`, `sleep`, `exit`), `client.php` (`spike_stdio_start/request/stop/pid_running`, `pipe` and `socket` transports, deadline reads, stderr to a temp file, `getenv()` merged env), `run.php` (CLI demo, 3 round-trips); `tests/spikes/stdio_subprocess_test.php` (14 tests: scenarios 1-5 + `run.php` per transport; the hung-child test also asserts the stop takes < 2 s).
- Verification: `run.php --transport=pipe` and `--transport=socket` exit 0 with 3 matching pairs, exit code 0 and `gone: yes`; `php tests/run.php stdio` 14/0 (~9 s); `./init.sh` 20 files 0 syntax errors, 45 tests 0 failures, exit 0; `tasklist` shows no `php.exe` afterwards. Negative checks (temporary, reverted): child never answers -> timeout FAILs, runner exit 1; stop without `proc_terminate` -> `proc_close` blocks ~29 s until the child's sleep ends and the hung-child tests FAIL on the stop duration (the spec expected a leftover PID instead; measured reality is a blocked parent, no leftover).
- Findings (details in `docs/risks-and-open-questions.md`): on Windows pipes `stream_select` always says readable and non-blocking mode fails, so `fgets` blocks; `fstat` size polling works (~20-30 ms per round-trip, timer granularity); socket descriptors give working `stream_select` timeouts and ~0.1 ms round-trips. Recommendation: socket descriptors for the MCP client.
- Docs updated: `docs/risks-and-open-questions.md` (Spike findings, Risks reworded, mod_php risk, Research Task 2 split), `CONSTRAINTS.md` (stdio child I/O rule), `ARCHITECTURE.md` (`spikes/`), `docs/technical-discovery.md` (one Constraints line).
- Not done: Task Manager visual check (no interactive desktop; `tasklist` used). `proc_open` from Apache mod_php is out of scope; recorded as an open risk for `ai-agent-loop`. Transient unrelated `php.exe` processes (PIDs 42276, 28552) were seen twice during the session; they were not spawned by the spike (before/after lists of the spike runs matched) and disappeared on their own.
- Status: `passing`, ready for independent validation. Next best step: validate, then `mcp-server-handshake` using the socket-descriptor strategy.
- Independent validator (2026-11-30): **accept** (evidence in the `spike-stdio-subprocess-windows` entry of `feature_list.json`), no repairs requested. Status `accepted`. Next: `mcp-server-handshake` using socket descriptors.

### Session 007 (post-merge checks and seed data)

- Date: 2026-11-30
- XAMPP check for `api-post-json-router` (Scenario 6, run after PR #7 merged, main checkout at f7125b6): `GET http://localhost/devexpertai/api/login` -> 405, `Allow: POST`, `{"error":{"code":"METHOD_NOT_ALLOWED",...}}`; `POST /devexpertai/api/no-such-endpoint` -> 404 `NOT_FOUND`; `POST /devexpertai/api/` -> 404; `GET /devexpertai/` -> 200. Clean URLs work under Apache, so `mod_rewrite` is enabled.
- Seed data: the user provided the typology tree, locations and technicians; recorded in `docs/seed-data.md`. Rooms are named by number only (`CONTEXT.md` and `docs/domain-model.md` examples updated). Technician passwords are individual, only in `config/config.php`. The open question in `docs/risks-and-open-questions.md` is closed.
- Next best step: `db-seed-data` (data in `docs/seed-data.md`), `mcp-server-handshake` (sockets, per the stdio spike).

### Session 008 (ADR 0002: read tools shared with the MCP server)

- Date: 2026-12-01
- Goal: user decision to replace ADR 0001's MCP subprocess with in-process read tools that the MCP server also exposes (the "middle path"). Tools are read-only (no create, modify or delete); anonymizing read results is deferred.
- Completed: `docs/adr/0002-in-process-read-tools-shared-with-mcp.md` (accepted; ADR 0001's MCP part superseded). `db-schema` Change Request 4: `users.is_service_account` and its CHECK removed; `config/config.example.php` loses `mcp` and `service_account`; tests assert both are gone. Docs per the ADR's change list (`CONTEXT.md`, `docs/domain-model.md`, `ARCHITECTURE.md`, `CONSTRAINTS.md`, `docs/technical-discovery.md`, `docs/build-brief.md`, `docs/risks-and-open-questions.md`, `docs/seed-data.md`, `AGENTS.md`, github-flow skill) and the not_started features `db-seed-data`, `api-token-guard`, `api-location-catalog`, `api-typology-catalog`, `api-get-users`, `api-create-work-order`, `mcp-server-handshake`, `mcp-read-tools`, `ai-agent-loop`, `api-work-order-inference`.
- Verification run: `./init.sh` exit 0 (63 tests, 0 failures, live DB tests ran on `hm_remove_service_account`); `db/schema.sql` applied twice. Independent validator: **accept** (evidence in the `db-schema` entry of `feature_list.json`); its optional fixes applied (spike client comment, spec table marker, CR 4 wording).
- Known risk or unresolved issue: existing local `config/config.php` files still hold the unused `mcp` and `service_account` keys; harmless, remove them by hand when convenient. Anonymization of read results is an open question.
- Next best step: `db-seed-data` (technicians only), `mcp-server-handshake`.

### db-seed-data (implementer, 2026-12-01)

- Goal: one command loads the sample hotel of `docs/seed-data.md` and the technicians' logins (spec `docs/specs/db-seed-data.md`). Worktree database: `hm_db_seed_data` only.
- Completed: `db/seed.sql` (static data, explicit ids, technicians with the invalid placeholder hash `'!'`); `db/seed.php` CLI (`--config=<path>`, exit 0/1/2); `src/Db/SqlScript.php` (splitter moved from `tests/lib/db.php`, which now delegates), `src/Db/SeedError.php`, `src/Db/Seeder.php` (`technicianPasswords()` validates before any connection; `run()` refuses a non-empty database, applies `seed.sql`, matches usernames and stores `password_hash()` in one transaction). `config/config.example.php` gains `seed.technician_passwords` with `CHANGE_ME` for the 4 usernames; the same placeholder block was added to this worktree's git-ignored `config/config.php`. Tests: `tests/db/seed_format_test.php` (4), `tests/db/seed_test.php` (11: 6 connection-free, 5 live), one new test in `tests/bootstrap/config_test.php`.
- Verification run: `php tests/run.php seed` 16/0 (no SKIP); `db` 26/0; `config` 8/0; `./init.sh` 35 files 0 syntax errors, 79 tests 0 failures, gate passed. Manual: mysql client `schema.sql` + `seed.sql` -> counts 3/67/3/10/22/4, lookups 5/3, 0 L3 without a valid priority, 0 locations without a type, HEX `53656261737469C3A16E`. CLI with `CHANGE_ME` -> refusal naming the 4 usernames, exit 1, tables empty. CLI success path run with obviously fake test passwords placed temporarily in `config/config.php` (values not recorded): summary line, exit 0, all 4 hashes verify; second run refused as not empty; schema + seed repeatable. Details in the `db-seed-data` entry of `feature_list.json`.
- Deviations from the spec: Scenario 4 and CLI refusal tests are in `tests/db/seed_test.php` but run before its live-test guard, so they also run without a database (the file prints `SKIP tests/db/seed_test.php (live tests): ...` only for the live part). The spec says "the 9 non-lookup tables"; there are 10 (Scenario 6 lists all 10), and the empty check covers all 10. The success summary starts with `Seeded <db>:`.
- Final state: this worktree's `config/config.php` is back to `CHANGE_ME` placeholders (the user enters real passwords); `hm_db_seed_data` is left at the baseline schema. No other database touched; no dev server used.
- Known risk: every other existing `config/config.php` (main checkout, other worktrees) needs the new `seed` block with real passwords before `php db/seed.php` can run there.
- Status: `passing`, ready for independent validation. Next best step: validate `db-seed-data`; after merge, seed `hotel_maintenance` from the main checkout with real passwords; then `api-login`.
- Independent validator (2026-12-01): **accept**; status set to `accepted` (evidence in the `db-seed-data` entry of `feature_list.json`). Next: after merge, seed `hotel_maintenance` from the main checkout with real passwords; then `api-login`.

### mcp-server-handshake (implementer, 2026-12-01)

- Goal: hand-written MCP server that completes the handshake over stdio (spec `docs/specs/mcp-server-handshake.md`, ADR 0002 sections 1 and 7). Worktree database: `hm_mcp_server_handshake` (only touched by the existing DB tests).
- Completed: `src/Mcp/Server.php` (protocol, no I/O: `handleLine()` / `handle()`, rules 1-9, `initialize` with version negotiation over `2025-11-25`, `2025-06-18`, `2025-03-26`, `2024-11-05`, `ping`, `tools/list`; `tools/call` is `-32601` in this slice), `src/Mcp/ToolProvider.php` (seam for `ToolRegistry`), `mcp/server.php` (thin stdio transport, script-relative bootstrap, CRLF strip, blank lines skipped, STDERR logger, exit 0 on EOF), `tests/lib/stdio_child.php` (socket-descriptor child helpers with deadlines and a `finally`-safe stop, no dependency on `spikes/`), `tests/mcp/server_test.php` (13), `tests/mcp/stdio_test.php` (2). No config, DB, key or service account.
- Verification run and evidence:
  - `./init.sh` -> `Syntax check: 35 files, 0 errors`, `78 tests, 0 failures` (63 baseline + 15 new; live DB tests ran), `== Gate passed ==`.
  - `php tests/run.php mcp` -> 15 tests, 0 failures in ~0.5 s.
  - Manual smoke from `C:\Users\mgarcia\AppData\Local\Temp` (the Git Bash pipe form from the spec was denied by session permissions; ran the same four lines through a scratch PHP script with stdin/stdout/stderr as files and cwd = temp): `exit=0`, 3 STDOUT lines (initialize result `2025-06-18`, `{"tools":[]}`, `-32700` with `id: null`), 0 `\r`, stderr 0 bytes.
  - Negative checks (temporary, reverted): an `echo` banner in `mcp/server.php` -> both stdio tests FAIL; negotiation forced to the newest version -> 2 server tests FAIL (15 tests, 4 failures).
  - `tasklist /FI "IMAGENAME eq php.exe"` after every run -> no `php.exe`.
- Docs updated: `ARCHITECTURE.md` (layout; new "MCP Server" section), `CONSTRAINTS.md` (no I/O under `src/Mcp/`), `docs/risks-and-open-questions.md` (Research Task 2 done; MCP server risk narrowed to the real-client check).
- Known risk: not yet checked against Claude Code / Claude Desktop (deferred to `mcp-read-tools` by the spec); a client newer than `2025-11-25` gets `2025-11-25` back and may reject it. Two throwaway smoke scripts remain in the session scratchpad (outside the repo; deleting them needed approval).
- Status: `passing`, ready for independent validation. Next best step: validate `mcp-server-handshake`, then `mcp-read-tools`.

### mcp-server-handshake (validator, 2026-12-01)

- Independent validator: **accept**, no repairs requested. Status `accepted` (evidence in the `mcp-server-handshake` entry of `feature_list.json`).
- Re-ran: `./init.sh` (35 files, 0 errors; 78 tests, 0 failures; Gate passed on `hm_mcp_server_handshake`), `php tests/run.php mcp` (15/0), and an independent stdio probe from `%TEMP%` (9 requests -> 9 valid JSON-RPC lines, notifications and blank lines silent, CRLF handled, stderr empty, exit 0, no `php.exe` left).
- Low notes for later: the `src/Mcp/` no-I/O scan is non-recursive and omits `fopen`/`file_get_contents`; real Claude Code / Desktop check and newer protocol versions deferred to `mcp-read-tools`.
- Next best step: `mcp-read-tools` (needs `api-location-catalog`, `api-typology-catalog`, `api-get-users` accepted first).

### api-login (implementer, 2026-12-01)

- Goal: `POST api/login` returns a random token (stored only as its SHA-256) with an 8 h UTC expiry; every bad-credentials case gets one identical 401 (spec `docs/specs/api-login.md`). Worktree database: `hm_api_login` only; manual smokes on port 8104.
- Completed: `src/Db/Connection.php` (app PDO factory), `src/Auth/Token.php` (`generate()`, `hash()`), `src/Auth/LoginHandler.php` (422 validation without connecting, trimmed case-insensitive username, runtime dummy hash for unknown users and placeholder `'!'` hashes, one `INSERT ... UTC_TIMESTAMP() + INTERVAL ? HOUR`, `expires_at` read back as `...Z`, TTL from `auth.token_ttl_hours`), `src/Api/routes.php` registers `login` lazily (no config or connection on require). Tests: `tests/api/login_test.php` (13); `tests/api/router_test.php` route-table test now expects exactly `['login']`; `tests/api/http_test.php` 404 path `/api/login?x=1` -> `/api/no-such-endpoint?x=1`.
- Verification run: `php tests/run.php login` 14/0 (no SKIP); `./init.sh` 45 files 0 syntax errors, 107 tests 0 failures, gate passed. Negative checks (temporary, reverted): raw token stored -> 4 FAIL; different 401 message for unknown users -> 1 FAIL. Manual smoke on `php -S 127.0.0.1:8104` with fake seed passwords (scratch script, PHP HTTP client because curl was denied): 200 / 401 / identical 401 / 422 / 405 with the standard headers; stored hash = SHA-256(token) yes; mysql client TTL 8 h (28800 s), created_at 4 s from `UTC_TIMESTAMP()`. Details in the `api-login` entry of `feature_list.json`.
- Docs updated: `ARCHITECTURE.md` (layout, Database auth tokens UTC, API lazy config / validation shape / `login` contract, Verification), `CONSTRAINTS.md` (token hash-only storage and no leaks; identical 401; UTC token times), `docs/technical-discovery.md` (Authentication), `docs/risks-and-open-questions.md` (token lifetime moved to Resolved).
- Deviations from the spec: none in behavior. Extra test coverage beyond the spec: a password of spaces reaches the credential check (not a 422), and a subprocess check that requiring `routes.php` loads neither `config/config.php` nor the login classes.
- Final state: `hm_api_login` re-applied to the baseline schema (no users, no tokens); the user can re-run `php db/seed.php` to use the app. Real technician passwords were never read or printed. Scratch smoke scripts deleted.
- Known risk: the port-8104 `php -S` was started as a session background task; killing it with `taskkill` needed approval, so it is stopped when the session's background tasks end. Check `tasklist /FI "IMAGENAME eq php.exe"` if one remains.
- Status: `passing`, ready for independent validation. Next best step: validate `api-login`, then `api-token-guard` (compare `expires_at > UTC_TIMESTAMP()`, reuse `Token::hash()`).
- Validator (2026-12-01): **accept**. Re-ran `./init.sh` (107 tests, 0 failures), eight in-memory mutation checks each caught by the login tests, own HTTP smoke on 8104 and mysql check (hash-only storage, 8 h UTC TTL, identical 401s). No `php.exe` left running, so the port-8104 risk above is resolved. Low notes: unknown-user path costs about 2x bcrypt; `php -S` 8.2.0 shows `422 Unknown Status Code` as status text. Status: `accepted`. Next: `api-token-guard`.

### api-token-guard (implementer, 2026-12-03)

- Goal: every endpoint except `login` gets 401 JSON without a live `Authorization: Bearer <token>` and the handler gets the token's technician (spec `docs/specs/api-token-guard.md`). Worktree database: `hm_api_token_guard` only; manual smoke on port 8105.
- Completed: `src/Auth/AuthenticatedUser.php` (id, firstName, lastNames; `toArray()` = login's `user`), `src/Auth/TokenGuard.php` (`bearerToken()` transport rule with no I/O, `userForToken()` one prepared SELECT by `Token::hash()` with `expires_at > UTC_TIMESTAMP()`, `unauthenticated()` 401 `UNAUTHENTICATED`, `fromConfig()`), `src/Auth/ProtectedEndpoint.php` (missing/malformed header -> 401 before the guard factory, so no config or connection; unknown/expired -> 401; else handler gets `$request->withUser($user)`), `src/Api/Request.php` (`user`, `withUser`, `requireUser`, `REDIRECT_HTTP_AUTHORIZATION` fallback), `src/Api/routes.php` (header comment: registration rule; still only `login`), `public/api/.htaccess` (Authorization pass-through), `tests/fixtures/token-guard-docroot/api/index.php` (test-only docroot: real routes + `guard-probe`), `tests/lib/dev_server.php` (`http_request` `$headers`), `tests/api/token_guard_test.php` (13), one `Request` test in `tests/api/router_test.php`. Router, LoginHandler, schema and seed untouched; no production endpoint added.
- Verification run: `php tests/run.php token_guard` 13/0, no SKIP; `php tests/run.php api` 44/0; `./init.sh` 50 files 0 syntax errors, 121 tests 0 failures, gate passed. Negative checks (temporary, reverted), DB session `TIMEDIFF(NOW(), UTC_TIMESTAMP())` = `01:00:00`: `NOW()` -> 5 FAIL (30-minute token 401); `>=` -> 2 FAIL ('exactly now' accepted, caught via a pinned session clock `SET timestamp`); raw-token lookup -> 6 FAIL; handler called without user -> 5 FAIL; unwrapped route -> Scenario 6 FAIL. Manual smoke on 8105 (scratch script, fake in-memory passwords, tokens redacted): login 200, Bearer 200 with user 1, no header 401, garbage 401, expired via mysql UPDATE 401, GET 405 `Allow: POST`. Details in the `api-token-guard` entry of `feature_list.json`.
- Docs updated: `ARCHITECTURE.md` (layout, Apache Authorization pass-through, `Request::user`, Token guard contract, Verification), `CONSTRAINTS.md` (ProtectedEndpoint registration and `requireUser()`; test-only endpoints only under `tests/fixtures/`), `docs/technical-discovery.md` (Authentication), `docs/risks-and-open-questions.md` (XAMPP mod_php Authorization risk).
- Deviations from the spec: `TokenGuard::bearerToken()` reads `$request->headers['authorization']` instead of `$request->header(...)`, because the existing `src/Auth` no-I/O scan in `tests/api/login_test.php` flags `header(`. Extra coverage beyond the spec: tab separator and `Bearer:` rejected; a stored hash sent as the token gets 401; a token of a deleted technician (cascade) gets 401; source checks that `TokenGuard` has no writes and no `NOW()`; scan that `guard-probe` is not mentioned under `public/` or `src/`.
- Final state: `hm_api_token_guard` re-applied to the baseline schema (users 0, tokens 0). Real technician passwords never read or printed; no raw token or hash recorded.
- Known risks: XAMPP Apache Authorization pass-through unverified (post-merge check with `api-location-catalog`). The port-8105 `php -S` was started as a session background task; stopping it (`kill`/`taskkill`) needed approval, so it ends with the session's background tasks; check `tasklist /FI "IMAGENAME eq php.exe"`. The throwaway smoke script `smoke_8105.php` remains in the session scratchpad (outside the repo; deleting it needed approval).
- Status: `passing`, ready for independent validation. Next best step: validate `api-token-guard`, then `api-location-catalog` (first real protected endpoint and the XAMPP Authorization check).
- Validator (2026-12-03): **accept**. Re-ran `./init.sh` (50 files, 0 syntax errors; 121 tests, 0 failures, no SKIP, on `hm_api_token_guard`). Eleven in-memory mutations, each caught by a behavior test (`NOW()`, `>=`, expiry removed, raw-token lookup, case-insensitive hex, any scheme, handler without user, guard factory before the header check, distinct 401 message, body `user_id` override, `REDIRECT_HTTP_AUTHORIZATION` winning). Own HTTP smoke on 8106: login 200; Bearer 200 with the token's user; no header, garbage, hash-as-token, body-only and expired tokens all the identical 401; bad JSON 400; GET 405; `public/` `guard-probe` 404; only the hash stored; DB left at baseline. Low notes: `Request.php` LF line endings (cosmetic); XAMPP Apache Authorization pass-through to check after `api-location-catalog`. Status: `accepted`. Next: `api-location-catalog`.

### spike-llm-tool-calling (implementer, 2026-12-03)

- Goal: prove an Anthropic Messages `tool_use` / `tool_result` round-trip with plain PHP cURL on DevExpert inference and record the shapes and caveats (spec `docs/specs/spike-llm-tool-calling.md`). Worktree database `hm_spike_llm_tool_calling` (only used by the existing DB tests; the spike needs none); no server started.
- **Deviation (user decision 2026-12-03):** the `verification` string asks for evidence "for each provider". Only DevExpert has a real key. The DevExpert round-trip was run and passed; the **Anthropic round-trip was NOT RUN** (`api_key` / `model` are `CHANGE_ME`; no key was obtained). It is an open risk in `docs/risks-and-open-questions.md` with the ready command `php spikes/llm-tool-calling/run.php --provider=anthropic --save`. The `verification` array is unchanged.
- Completed: `spikes/llm-tool-calling/client.php` (functions only: provider/not-run check, headers, the static read-only `list_locations` tool, request builder, `spike_llm_round_trip()` with an injected transport and a 3-request cap, report lines, redaction, the cURL transport with TLS on and no verbose/header capture), `run.php` (CLI, exit 0 PASS / 1 FAIL / 2 usage / 3 NOT RUN, `--save`), `evidence/devexpert-20261203-194523.txt`, `evidence/anthropic-not-run.txt`; `tests/spikes/llm_tool_calling_test.php` (16 tests, stub transport only: request shape per provider, happy path, parallel tool_use, no tool_use, request cap, 401/500/invalid JSON/missing content/throwing transport with redaction, not-run reasons, CLI exit 3 and 2 via subprocess with a placeholder temp config, source scans, key-leak scan).
- Verification run:
  - `php tests/run.php llm` -> 16 tests, 0 failures (before and after saving the evidence).
  - `./init.sh` -> `Syntax check: 48 files, 0 errors`, `123 tests, 0 failures`, `== Gate passed ==`.
  - `run.php` (no args) -> usage, exit 2; `run.php --provider=anthropic` -> `NOT RUN anthropic: llm.providers.anthropic.api_key is the CHANGE_ME placeholder in config/config.php; ...`, exit 3, no request.
  - Negative checks (temporary, reverted): `spike_llm_redact` as a no-op -> 5 FAIL; `tool_use_id` dropped from the `tool_result` -> 2 FAIL (happy path, parallel).
  - **Live DevExpert (the only live run): 1 run, 2 requests** (budget 3 runs / 8 requests). `php spikes/llm-tool-calling/run.php --provider=devexpert --save` -> request 1 HTTP 200, 1640 ms, model `chat`, `stop_reason` `tool_use`, blocks `[thinking, tool_use, text]`, input `{}`, 351/69 tokens; request 2 HTTP 200, 1492 ms, `end_turn`, `[text]`, 226 (+256 cache read)/70 tokens; final text names id 37 / `214` / Habitación; `tool_use received: yes`, `tool_result accepted: yes`, `final text returned: yes`, `RESULT: PASS`, exit 0.
- Findings (details in `docs/risks-and-open-questions.md`, "Spike findings: LLM tool calling"): bearer auth works; unrequested `thinking` blocks (echoed back, accepted); text may follow `tool_use`; tool ids are `call_...` (133 chars); PHP associative decode turns `{}` into `[]` (echo with object decode); `model` echoes the alias; the backend is a LiteLLM proxy to an OpenAI-style model.
- Docs updated: `docs/risks-and-open-questions.md` (Resolved + findings, Risks reworded, new Anthropic not-run risk, Research Task 1 status), `CONSTRAINTS.md` (LLM HTTP: no verbose/header dumps/keys in output, TLS on, no live LLM in tests), `ARCHITECTURE.md` (`spikes/llm-tool-calling/`), `docs/technical-discovery.md` (pointer to the findings).
- Keys: never printed; the key-leak test scans the spike folder, evidence and docs. Two pre-existing `php.exe` processes (PIDs 9716, 31160, 23 s and 68 s CPU) were running from other sessions; this session started no long-running process.
- Status: `passing` (DevExpert only; Anthropic NOT RUN by user decision), ready for independent validation. Next best step: validate; then `ai-messages-adapter` using the caveats above. Run the Anthropic command once a key exists.
- Validator (2026-12-03): **accept** (DevExpert round-trip only; Anthropic NOT RUN per user decision, still an open risk). Re-ran `./init.sh` (123 tests, 0 failures, gate passed), `php tests/run.php llm` (16/0), `run.php` exit 2 / `--provider=anthropic` exit 3 with no request. Six temporary mutation checks in `client.php` (restored byte-identical) were each caught. Key-leak scan printing booleans only: clean over all changed files and the diff. 0 live calls by the validator; the saved DevExpert evidence was judged consistent. Low notes: test 9 does not scan `ARCHITECTURE.md` / `CONSTRAINTS.md` / `docs/technical-discovery.md` (checked by hand, clean); the not-run message for a missing `base_url` still says "add a real key and model". Status: `accepted`. Next: `ai-messages-adapter` (echo `thinking` blocks, iterate all blocks, opaque tool ids, keep `{}` as objects); run `php spikes/llm-tool-calling/run.php --provider=anthropic --save` once an Anthropic key and model exist.

### api-location-catalog (implementer, 2026-12-03)

- Goal: protected `POST api/get-location-types` and `POST api/get-locations` return the seeded types and the 67 locations with their type, from one shared read-only class (spec `docs/specs/api-location-catalog.md`, ADR 0002 section 3). Worktree database: `hm_api_location_catalog` only; manual smoke on port 8106.
- Completed: `src/Catalog/LocationCatalog.php` (`App\Catalog\LocationCatalog`: lazy `Closure(): PDO`, `fromConfig()`, `locationTypes()` = `SELECT id, name FROM location_types ORDER BY id`, `locations()` = explicit-column JOIN `ORDER BY l.id`, int ids, no I/O, no static state); `src/Api/routes.php` registers both endpoints wrapped in `ProtectedEndpoint::fromDefaultConfig` (header comment updated); `tests/api/location_catalog_test.php` (13: 6 connection-free, 7 live incl. HTTP); route-key literals in `tests/api/router_test.php` and `tests/api/login_test.php` now `['login', 'get-location-types', 'get-locations']`. Router, guard, login, schema, seed and config template untouched.
- Verification run: `./init.sh` -> 55 files 0 syntax errors, 150 tests 0 failures, gate passed, no SKIP; `php tests/run.php location_catalog` 13/0; `php tests/run.php api` 57/0. Negative checks (temporary, reverted, checksums identical): unwrapped `get-locations` -> 5 FAIL (incl. token-guard Scenario 6, this file's Scenario 4); `l.*` / `SELECT *` -> Scenario 5 FAIL; ids as strings -> 4 FAIL; no `ORDER BY` / `ORDER BY l.name` -> 4-5 FAIL. Manual smoke on 8106 (scratch script, random in-memory seed passwords, statuses/counts only): login 200, types 200 (3), locations 200 (67, id 34 `214` Habitación, id 61 `Piscina` Zona común), no header 401, GET 405 `Allow: POST`. Details in the `api-location-catalog` entry of `feature_list.json`.
- Deviation from the spec's negative check (c): simply dropping the `(int)` casts does not fail on this machine because PHP 8.2 mysqlnd returns native ints for INT columns; the casts stay as a guard and the check was run as an explicit `(string)` mutation instead (caught). Extra coverage: an id-order test with fixture rows inserted out of name and type order (types without `ORDER BY` come back in name order via the unique index), near-miss endpoint names 404, and a `fromConfig()` no-connect-until-called check.
- Docs updated: `ARCHITECTURE.md` (layout `src/Catalog/`, API location catalog contract, Verification), `CONSTRAINTS.md` (catalog queries only in read-only `src/Catalog/` classes, explicit columns, no secrets, no I/O), `docs/risks-and-open-questions.md` (concrete post-merge XAMPP `Authorization` check on `get-location-types`, not yet run).
- Final state: `hm_api_location_catalog` re-applied to the baseline schema (users 0, locations 0, statuses 5). Real technician passwords and the LLM key never read into output or printed; no token or hash printed. Scratch smoke script deleted; the smoke's `php -S` ran inside the script and was stopped in `finally`; only the two pre-existing `php.exe` from other sessions (PIDs 9716, 31160) remain.
- Known risk: XAMPP Apache `Authorization` pass-through still unverified (post-merge check by the orchestrator in the main checkout).
- Status: `passing`, ready for independent validation. Next best step: validate `api-location-catalog`; after merge run the XAMPP check; then `api-typology-catalog`.
- Validator (2026-12-03): **accept**. Re-ran `./init.sh` (55 files, 0 syntax errors; 150 tests, 0 failures, no SKIP, on `hm_api_location_catalog`) and `php tests/run.php api` (57/0). Eight temporary mutations, restored byte-identical: unwrapping either endpoint, `SELECT l.*`, `ORDER BY l.name`, types `ORDER BY` removed, location id or nested type id as `(string)` were all caught; dropping the `(int)` casts alone is not caught (mysqlnd native ints; deviation accepted). Own smoke on 8106 with random in-memory seed passwords: login 200; types 200 (3); locations 200 (67, int ids, id 34 `214`, id 61 `Piscina`, id 67 `Demo Hotel`); no header / unknown token 401; GET 405 `Allow: POST`. DB re-applied to baseline; secret scan clean. Low notes: `routes.php` working copy LF (normalized by `text=auto`). Status: `accepted`. Next: post-merge XAMPP `Authorization` check on `http://localhost/devexpertai/api/get-location-types`, then `api-typology-catalog`.

### Session 009 (post-merge XAMPP Authorization check)

- Date: 2026-12-03
- Check run after PR #22 in the main checkout (`poc-mvp` @ 0afd72d, database `hotel_maintenance` seeded with the real technician passwords, never printed): through XAMPP Apache at `http://localhost/devexpertai/api/`, `login` -> 200 with a token; `get-location-types` with `Authorization: Bearer <token>` -> 200, 3 types; `get-locations` -> 200, 67 locations; no header -> 401 `UNAUTHENTICATED`; unknown token -> 401; GET -> 405. Apache passes `Authorization` to PHP; the risk is moved to Resolved in `docs/risks-and-open-questions.md`.
- Next best step: `api-typology-catalog`, `api-get-users`, `ai-messages-adapter`.

### api-typology-catalog (implementer, 2026-12-03)

- Goal: protected `POST api/get-level-1-typologies`, `api/get-level-2-typologies` (by `level1_typology_id`) and `api/get-level-3-typologies` (by `level2_typology_id`, with `default_priority {code, name}`) from one shared read-only class (spec `docs/specs/api-typology-catalog.md`, ADR 0002 section 3). Worktree database: `hm_api_typology_catalog` only; manual smoke on port 8107.
- Completed: `src/Catalog/TypologyCatalog.php` (`App\Catalog\TypologyCatalog`: lazy `Closure(): PDO`, `fromConfig()`, `level1Typologies()`, `level2Typologies(int)`, `level3Typologies(int)`; explicit columns, prepared `PDO::PARAM_INT` parent filter, `ORDER BY id`, priority code and name via `JOIN priorities`, int ids, no I/O, no static state, no priority literals); `src/Api/BodyField.php` (`positiveId()`: JSON integer `>= 1` or the 422 `VALIDATION_ERROR` with only that field); `src/Api/routes.php` registers the three endpoints wrapped in `ProtectedEndpoint::fromDefaultConfig`, validating the parent id before `Config::loadDefault()`; `tests/api/typology_catalog_test.php` (18: 9 connection-free, 9 live incl. HTTP); pinned route keys updated in `tests/api/router_test.php`, `tests/api/login_test.php` and the `protected` map of `tests/api/location_catalog_test.php` Scenario 4 (the two test names that said "exactly login, get-location-types, get-locations" were reworded). Router, guard, login, `LocationCatalog`, schema, seed and config template untouched.
- Verification run: `./init.sh` -> 58 files 0 syntax errors, 168 tests 0 failures, gate passed, no SKIP; `php tests/run.php typology_catalog` 18/0; `php tests/run.php api` 75/0. Negative checks (temporary, reverted, sha256 identical): (a) unwrapped L2 route -> token_guard Scenario 6 + typology Scenario 7 and 4 more FAIL; (b) `SELECT t.*` -> `src/Catalog` scan FAIL; (c) ids as `(string)` -> 4 FAIL; (d) `WHERE` filter removed -> 6 FAIL; (e) `ORDER BY name` -> 4 FAIL; (f) priority code/name mapped from the id in PHP -> Scenario 8 literal scan FAIL; (g) `is_numeric` accepted -> 5 FAIL; (h) config + connect before validation -> Scenario 5 (real handlers, fresh process) FAIL. Manual smoke on 8107 (scratch script, random in-memory seed passwords, statuses/counts only): login 200; L1 200 (3); L2 for 1 200 (5); L3 for 7 200 (4, HIGH/LOW/LOW/HIGH); L2 for 99 200 `[]`; L3 with `"7"` 422 `VALIDATION_ERROR`; no header 401; GET 405 `Allow: POST`.
- Deviation from the spec's negative check (h): the spec expected the probe variant to fail with 500, but the probe routes have their own handlers and cannot see a change in `routes.php`. The check is instead caught by a stronger connection-free test that calls the real inner handlers (via reflection on `ProtectedEndpoint`) in a fresh process and asserts a 422 with no config file, `App\Config`, `App\Db\Connection` or `TypologyCatalog` loaded. The probe variant is kept as specified. Extra coverage: `false` as a parent value, `get-level-0-typologies` / `get-typologies` near-miss 404s, a changed `default_priority_id` followed by the JOIN, the class binding `0` / `-1` to `[]`.
- Docs updated: `ARCHITECTURE.md` (layout `Api/BodyField`, `Catalog/TypologyCatalog`; API typology catalog contract and the parent-id rule as the convention for future catalog filters; Verification), `CONSTRAINTS.md` (catalog rule wording: "locations, typologies; users later").
- Final state: `hm_api_typology_catalog` re-applied to the baseline schema (users 0, level1_typologies 0, auth_tokens 0, priorities 3). Real technician passwords and the LLM key never read into output or printed (only `db.name` read via PHP); no token or hash printed. Scratch scripts were in the session scratchpad only; the smoke's `php -S` ran inside the script and was stopped in `finally`, port 8107 free; only the two pre-existing `php.exe` from other sessions (PIDs 9716, 31160) remain.
- Status: `passing`, ready for independent validation. Next best step: validate `api-typology-catalog`; then `api-get-users`.

### api-typology-catalog (validator, 2026-12-03)

- Independent validator: accept. Re-ran `./init.sh` (58 files, 168 tests, 0 failures, no SKIP), `typology_catalog` 18/0, `api` 75/0, and its own HTTP smoke on 8107 with a throwaway token (no real passwords); schema re-applied afterwards. Code-mutation checks not re-run (edits refused by permissions); implementer evidence (a)-(h) accepted. Low finding only (unused `'list'` key in the test's `$filtered`). Status: `accepted`.
- Next best step: `api-get-users`, `ai-messages-adapter`.

### api-get-users (implementer, 2026-12-03)

- Goal: protected `POST api/get-users` returns every user as a possible assignee with only `id`, `first_name`, `last_names`, from one shared read-only class (spec `docs/specs/api-get-users.md`, ADR 0002 section 3). Worktree database: `hm_api_get_users` only; manual smoke on port 8108.
- Completed: `src/Catalog/UserCatalog.php` (`App\Catalog\UserCatalog`: lazy `Closure(): PDO`, `fromConfig()`, `assignableUsers()` = `SELECT id, first_name, last_names FROM users ORDER BY id`, int id and string casts, no filter, no I/O, no static state; docblock avoids the words the `src/Catalog` scan forbids); `src/Api/routes.php` registers `get-users` wrapped in `ProtectedEndpoint::fromDefaultConfig` (body ignored); `tests/api/user_catalog_test.php` (14: 6 connection-free, 8 live incl. HTTP; fixture users get random usernames and hashes of random passwords, secrets only checked with `!str_contains`); pinned route keys gain `get-users` in `tests/api/router_test.php`, `tests/api/login_test.php` and the `protected` maps of `location_catalog_test.php` Scenario 4 / `typology_catalog_test.php` Scenario 7 ("six" -> "seven"). Router, guard, login, other catalogs, schema, seed and config template untouched.
- Verification run: `./init.sh` -> 60 files 0 syntax errors, 182 tests 0 failures, gate passed, no SKIP; `php tests/run.php user_catalog` 14/0; `php tests/run.php api` 89/0. Negative checks (temporary, reverted, sha256 identical): (a) unwrapped route -> token_guard Scenario 6 + Scenario 4 (+3); (b) `username` selected and returned -> `src/Catalog` scan + Scenario 2 (+5); (c) `SELECT *` -> scan; (d) `(string)` ids -> Scenario 1 (+4); (e) `ORDER BY first_name, last_names` -> Scenario 6 (+2); (f) caller excluded in the handler -> Scenario 1 routes (+3). Manual smoke on 8108 (scratch script, random in-memory seed passwords, statuses/counts/keys only): login 200; get-users 200, 4 items, ids 1-4 integers, keys `id,first_name,last_names`, no seeded username / `$2y$` / token in the raw body, `Sebastián` unescaped; no header 401; GET 405 `Allow: POST`.
- Spec deviation (test only): the Scenario 5 exact-query test counts SQL string literals (`'SELECT`) and `->query(` calls, because the docblock contains the words "SELECT only" and a bare `\bSELECT\b` count would be 2.
- Docs updated: `ARCHITECTURE.md` (layout `Catalog/UserCatalog`, API user catalog contract, Verification), `CONSTRAINTS.md` (catalog rule now "locations, typologies, users").
- Final state: `hm_api_get_users` re-applied to the baseline schema (users 0). Real technician passwords and the LLM key never read into output (only `db.name` via PHP); no token or hash printed. Scratch scripts removed; the smoke's `php -S` was stopped in `finally`, port 8108 free; only the two pre-existing `php.exe` from other sessions (PIDs 9716, 31160) remain.
- Status: `passing`, ready for independent validation. Next best step: validate `api-get-users`; then `api-create-work-order` / `mcp-read-tools` (the `list_assignable_users` tool must call `UserCatalog::assignableUsers()`).

### api-get-users (validator, 2026-12-03)

- Independent validator: accept. Re-ran `./init.sh` on `hm_api_get_users` (60 files, 0 syntax errors; 182 tests, 0 failures; no SKIP), `user_catalog` 14/0, `api` 89/0. `UserCatalog` is the single read-only query (`SELECT id, first_name, last_names FROM users ORDER BY id`, no I/O, `src/Catalog` scan passes); `get-users` wrapped in `ProtectedEndpoint`; no filter or service account; tests use random fixture users and passwords; in-memory scan mutations (username, `SELECT *`, password_hash) caught. Code-mutation checks (a)-(f) and the 8108 smoke not re-run (permissions); implementer evidence accepted, HTTP covered by Scenario 7. Low finding only (Scenario 5 literal-count deviation, disclosed). Status: `accepted`.
- Next best step: `api-create-work-order` / `mcp-read-tools`; `list_assignable_users` must call `UserCatalog::assignableUsers()`.

### Session 010 (work-order read tools decision)

- Date: 2026-12-03
- User decisions: add work-order read tools to the MCP server: `list_work_orders` (filters, newest first, limit) and `get_work_order` (detail with status history); MCP clients only, not offered to AI Prefill; descriptions returned as is (anonymization still open).
- Recorded as an amendment to ADR 0002; `docs/technical-discovery.md`, `CONTEXT.md`, `CONSTRAINTS.md`, `docs/risks-and-open-questions.md` updated. `feature_list.json`: new feature `mcp-work-order-tools` (after `mcp-read-tools`, `api-get-work-orders`, `api-get-work-order`); `mcp-read-tools` gets the per-tool AI Prefill flag; `api-get-work-orders` / `api-get-work-order` put their queries in a shared read-only class; `ai-agent-loop` offers only the prefill tools.
- Next best step: `api-create-work-order`, `mcp-read-tools`, `ai-messages-adapter`.
