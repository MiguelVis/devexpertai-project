# Feature Implementation Spec: Realistic seed data for one hotel

## Source Feature

- `id`: db-seed-data
- `area`: data
- `depends_on`: db-schema (accepted; Change Request 4 accepted 2026-12-01, merged in PR #10)
- `status`: not_started (at planning, 2026-12-01)
- `source`: `feature_list.json`
- Worktree: branch `feature/db-seed-data` (base `poc-mvp`), database `hm_db_seed_data` (already the `db.name` in this worktree's `config/config.php`). Never `hotel_maintenance` or another worktree's database.

## Goal

After `db/schema.sql`, one command loads the sample hotel of `docs/seed-data.md` (authoritative data): 3 location types, 67 locations, the typology tree (3 L1, 10 L2, 22 L3 with default priorities) and the 4 technicians, each with a `password_hash()` of an individual password taken from the git-ignored `config/config.php` at seed time. Plain passwords never reach git, logs, test output or command output. The seed refuses to run while any technician password is missing or still `CHANGE_ME`.

## Non-Goals

- No service account, no MCP key (ADR 0002).
- No writes to `statuses` or `priorities` (only `db/schema.sql` writes them; CONSTRAINTS.md).
- No sample work orders, status history, tokens or AI Prefill log rows.
- No login endpoint, DB connection class for the app, or API change (`api-login` and later).
- No change to `db/schema.sql` or to the evaluation set.
- No choosing or inventing the user's real technician passwords.

## Job Story

When I start a fresh `hm_*` database (or the app database),
I want to load the sample hotel and the technicians' logins with one command,
so I can log in, test AI Prefill against real names and run the catalog endpoints without hand-written SQL.

## Design Decision: Static SQL Plus a PHP Runner

`feature_list.json` says "Running db/seed.sql loads ... the technicians", but a static, committed SQL file cannot contain hashes derived from the git-ignored config. Decision:

1. **`db/seed.sql`** (committed, static) holds all reference data, technicians included, with explicit ids in the order of `docs/seed-data.md`. Every `users.password_hash` is the literal placeholder `'!'`: not a valid hash, so `password_verify()` is always false and nobody can log in from `seed.sql` alone. No real hash, no password.
2. **`php db/seed.php`** (committed CLI runner, the supported command) reads the technician passwords from config, validates them before touching the database, then in one transaction applies `db/seed.sql`, sets each technician's `password_hash = password_hash($password, PASSWORD_DEFAULT)`, checks the result and commits.
3. **Config key** `seed.technician_passwords`: `username => password`. `config/config.example.php` gets the 4 usernames with `'CHANGE_ME'` only.
4. `feature_list.json` wording is updated by the implementer (this feature's entry only), see Durable Documentation Impact.

Applying `db/seed.sql` directly with the mysql client stays possible (reference data only, no usable logins); docs say so.

## Users And Permissions

- Developer/agent running the seed: needs `config/config.php` with `db.*` and `seed.technician_passwords`. No app user is involved; all seeded technicians have the same permissions (CONTEXT.md).

## Acceptance Scenarios

### Scenario 1: seed after a fresh schema

Given `db/schema.sql` was just applied to `hm_db_seed_data` and the config holds 4 real (non-placeholder) passwords
When `php db/seed.php` runs
Then it exits 0, prints one summary line with counts and the database name (`3 location types, 67 locations, 3/10/22 typologies, 4 technicians`) and nothing else from config, and the database holds exactly the rows of `docs/seed-data.md`; `statuses` (5) and `priorities` (3) are unchanged; `auth_tokens`, `work_orders`, `work_order_status_history`, `ai_prefill_log` are empty.

### Scenario 2: data matches docs/seed-data.md

Given Scenario 1
Then every location has a type (rooms `101`-`120`, `201`-`220`, `301`-`320` are `Habitación`; Piscina, Recepción, Restaurante, Gimnasio, SPA, Cocina are `Zona común`; Demo Hotel is `Establecimiento`), every L3 has a default priority whose `code` equals the doc (22 L1/L2/L3 → code pairs), every L2 is under the doc's L1, and the users are `jgarcia` Juan García Solo, `jmartin` Juan Martín Ruiz, `pvazquez` Pablo Vázquez González, `srodriguez` Sebastián Rodríguez, with accents stored as UTF-8.

### Scenario 3: passwords are password_hash values

Given Scenario 1 with known test passwords
Then each `users.password_hash` satisfies `password_get_info($hash)['algo'] !== null` (not the `'!'` placeholder), `password_verify(<own password>, $hash)` is true, `password_verify(<another user's password>, $hash)` is false, the 4 hashes are distinct and none contains its plain password.

### Scenario 4: placeholder or missing password is refused before the database

Given `seed.technician_passwords` is absent, not an array, empty, or has a value that is not a string, is empty/whitespace, or equals `CHANGE_ME` (after `trim`)
When the seed runs
Then it exits 1 before connecting, with one error line naming the config key and the affected usernames (e.g. `Seed refused: set a real password in config/config.php seed.technician_passwords for: jgarcia, pvazquez (CHANGE_ME or empty).`), and no password value appears on STDOUT/STDERR.

### Scenario 5: config usernames do not match the seed

Given the config passwords are real but a seeded username has no entry (or the config has an extra username)
When the seed runs
Then the transaction is rolled back, every table except `statuses`/`priorities` is still empty, the exit code is 1 and the message names the missing/unknown usernames only.

### Scenario 6: database not empty

Given the seed already ran (or any of `location_types`, `locations`, `level1/2/3_typologies`, `users`, `auth_tokens`, `work_orders`, `work_order_status_history`, `ai_prefill_log` has rows)
When the seed runs again
Then it exits 1 with `Seed refused: database <name> is not empty. Apply db/schema.sql first (drop-and-create).`, and the data is unchanged. Applying the schema again and re-seeding succeeds (repeatable).

## Repository Research

### Files Inspected

- `AGENTS.md`, `CONSTRAINTS.md`, `ARCHITECTURE.md`, `PROGRESS.md`, `feature_list.json` — rules, layout, DB guard, state.
- `docs/seed-data.md` — authoritative data (3/10/22 typologies, 67 locations, 4 technicians, passwords only in config).
- `db/schema.sql` — tables, explicit-id lookup rows, `users` columns (`username`, `password_hash` VARCHAR(255), `first_name`, `last_names`), no service-account column.
- `config/config.example.php`, `src/Config.php`, `src/bootstrap.php` — config shape and loading.
- `tests/run.php`, `tests/lib/assert.php`, `tests/lib/db.php`, `tests/db/db_helper_test.php`, `tests/db/schema_test.php`, `tests/bootstrap/config_test.php` — harness, hm_* guard, splitter, schema-application pattern.
- `init.sh` — gate and DB hint text.
- `docs/technical-discovery.md` (Data and Storage, Auth), `docs/adr/0002-*.md` (seed change list), `docs/specs/db-schema.md` (format reference).
- Local `config/config.php`: key structure only (values not read). It has `db.name = hm_db_seed_data` and no `seed` key yet.

### Existing Patterns To Follow

- Live DB tests: `test_db_skip_reason()` → one `SKIP` line and `[]`; `test_db_connect()`; re-apply `db/schema.sql` with `test_db_apply_sql_file()` at the start of each test.
- `db/*.sql`: no database named, splittable (`;` at line end, full-line `--` comments, no `;` in comments/literals), `SET NAMES utf8mb4;` first.
- Fixed lookup ids are a contract (CONSTRAINTS.md): `default_priority_id` 1 `LOW`, 2 `MEDIUM`, 3 `HIGH`.
- Subprocesses from tests: array-form `proc_open([PHP_BINARY, ...])`, stdout/stderr to temp files, always terminated (CONSTRAINTS.md).
- `assert_same` prints both values on failure (`test_export`): never pass a password or hash to it.

### Current Gaps

- No `db/seed.sql`, no runner, no `seed` config key, no SQL splitter outside `tests/lib/db.php`, no non-test PDO connection helper.

## Technical Approach

- **`db/seed.sql`**: header comment (purpose, "run via `php db/seed.php`", mysql-client path gives no usable logins, format rules, never writes statuses/priorities). Then `SET NAMES utf8mb4;` and only `INSERT INTO <table> (id, ...) VALUES (...), ...;` statements in FK order: `location_types` (1 Habitación, 2 Zona común, 3 Establecimiento), `locations` (ids 1-60 rooms `'101'`…`'320'` in order, 61 Piscina, 62 Recepción, 63 Restaurante, 64 Gimnasio, 65 SPA, 66 Cocina, 67 Demo Hotel), `level1_typologies` (1 Avería, 2 Preventivo, 3 Petición), `level2_typologies` (1-10 in doc order), `level3_typologies` (1-22 in doc order, `default_priority_id` literal 1/2/3 per doc code), `users` (1 jgarcia, 2 jmartin, 3 pvazquez, 4 srodriguez, `password_hash` `'!'`). Ids make the data deterministic; app code must still validate ids against the DB.
- **`src/Db/SqlScript.php`** (`App\Db\SqlScript::split(string $sql): list<string>`): the splitter moved from `tests/lib/db.php`; `test_db_split_sql()` becomes a one-line delegate (narrow supporting change; its existing tests keep covering it).
- **`src/Db/SeedError.php`** (`RuntimeException`) and **`src/Db/Seeder.php`**:
  - `Seeder::technicianPasswords(array $config): array<string,string>` — validates `seed.technician_passwords` per Scenario 4, throws `SeedError` whose message lists only usernames. No DB.
  - `Seeder::run(PDO $pdo, string $seedSqlPath, array $passwords): array<string,int>` — checks the 9 non-lookup tables are empty (`SeedError`, Scenario 6); `beginTransaction`; executes each statement of `SqlScript::split(seed.sql)`; reads `SELECT username FROM users`; compares with `array_keys($passwords)` (missing/extra → rollback + `SeedError`, Scenario 5); `UPDATE users SET password_hash = ? WHERE username = ?` with a prepared statement (assert 1 row each); verifies no `'!'` hash remains; commits and returns counts. Any throwable → rollback, rethrow. Never puts a password or hash into a message.
- **`db/seed.php`** (CLI): `require` the bootstrap; option `--config=<path>` (default `APP_ROOT/config/config.php`; any other argument → usage on STDERR, exit 2); loads config; calls `technicianPasswords()` **before** connecting; requires non-empty `db.name`; connects with PDO (`mysql:host;port;dbname;charset=utf8mb4`, `ERRMODE_EXCEPTION`); `Seeder::run`; prints the summary on STDOUT, exit 0. On `SeedError` prints `Seed refused: <message>` on STDERR, exit 1; on other throwables prints `Seed failed: <Class>: <message>` (PDO messages carry no parameters), exit 1. It does not apply the schema and is not limited to `hm_*` (it only inserts into empty tables; the app database `hotel_maintenance` may be seeded from the main checkout). Must not be web-reachable (it is outside `public/`).
- **Config**: `config/config.example.php` gains
  `'seed' => ['technician_passwords' => ['jgarcia' => 'CHANGE_ME', 'jmartin' => 'CHANGE_ME', 'pvazquez' => 'CHANGE_ME', 'srodriguez' => 'CHANGE_ME']]` with a comment: individual local passwords, fill only in `config/config.php`. The implementer adds the same placeholder block to this worktree's `config/config.php` (git-ignored) so the refusal path can be checked on the real file; real passwords are the user's to enter.

## Expected File Changes

- `db/seed.sql` — create.
- `db/seed.php` — create; CLI runner.
- `src/Db/Seeder.php`, `src/Db/SeedError.php`, `src/Db/SqlScript.php` — create.
- `tests/lib/db.php` — modify; `test_db_split_sql()` delegates to `App\Db\SqlScript::split()`.
- `tests/db/seed_format_test.php` — create; connection-free tests.
- `tests/db/seed_test.php` — create; live tests (guarded).
- `tests/bootstrap/config_test.php` — modify; `seed.technician_passwords` path, 4 usernames, all `CHANGE_ME`.
- `config/config.example.php` — modify; `seed` block.
- `init.sh` — modify; DB hint adds `php db/seed.php` after the schema line (echo only, still non-blocking).
- Docs listed below; `feature_list.json` (this entry only), `PROGRESS.md` (append this feature's section only).

## Visual Design Impact

- UI involved: no. Design source: not applicable. No new design artifact.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update — layout (`db/seed.sql`, `db/seed.php`, `src/Db/`), Database section "Seed" bullet (command, config key, placeholder `'!'`, refusals, explicit ids), Verification (seed tests, SKIP rule).
- `CONSTRAINTS.md`: update — new rule: technician passwords come only from `config/config.php` `seed.technician_passwords`; `db/seed.sql` and committed files hold no password or real hash (placeholder `'!'` only); the seed refuses `CHANGE_ME`/empty/missing; seed output, errors and tests never print passwords or hashes (no `assert_same` on them).
- `AGENTS.md`: update — startup step 5: "to use the app, apply the schema, then `php db/seed.php` (needs real passwords in `seed.technician_passwords`)".
- `docs/seed-data.md`: update lines 3 and 70 — loaded by `php db/seed.php` (data in `db/seed.sql`); config key name.
- `docs/technical-discovery.md`: update the Data and Storage seed sentence (one clause on the runner).
- `feature_list.json` (`db-seed-data` only): `user_visible_behavior` → "Running `php db/seed.php` after db/schema.sql loads db/seed.sql (location types, a flat list of hotel locations, a typology tree with default priorities and the technicians; no service account, ADR 0002) and stores each technician's password_hash() from config/config.php; it refuses while a password is missing or CHANGE_ME." Verification items stay; add a note that this wording change was decided in this spec. Status `passing` only after the verification below.

## Implementation Plan

1. Write `db/seed.sql` from `docs/seed-data.md`; apply it manually after the schema to catch typos.
2. Add `SqlScript`, delegate the test splitter, keep `php tests/run.php db` green.
3. Add `SeedError`, `Seeder`, `db/seed.php`; config example block.
4. Write the format, config and live tests (below); run them.
5. Update docs, `init.sh` hint, `feature_list.json` entry, append `PROGRESS.md`; run `./init.sh`.

## Implementation Tasks

- [ ] `db/seed.sql` with explicit ids, `'!'` placeholders, splittable format.
- [ ] `src/Db/SqlScript.php`; `tests/lib/db.php` delegates.
- [ ] `src/Db/SeedError.php`, `src/Db/Seeder.php` per Technical Approach.
- [ ] `db/seed.php` CLI with `--config`, exit codes 0/1/2.
- [ ] `config/config.example.php` `seed` block; placeholder block in worktree `config/config.php`.
- [ ] `tests/db/seed_format_test.php`: `seed.sql` UTF-8 without BOM; no database named, no `USE`/`DELIMITER`; semicolon rules as in `db_helper_test`; statements are only `SET NAMES utf8mb4` and `INSERT INTO` the 6 tables (none into `statuses`/`priorities`; no UPDATE/DELETE/REPLACE/DDL); no `$2y$`/`$argon2` substring; every users row uses `'!'`.
- [ ] `tests/db/seed_test.php` (guarded like `schema_test`; generate passwords with `bin2hex(random_bytes(12))` per run): Scenarios 1-3 and 5-6 through `Seeder::run` on a freshly applied schema; Scenario 4 through `Seeder::technicianPasswords` (absent key, non-array, empty, `''`, `'  '`, `123`, `'CHANGE_ME'`, `' CHANGE_ME '`); CLI tests running `db/seed.php --config=<temp file>` with array-form `proc_open` (temp config with dummy `db` and one `CHANGE_ME` plus sentinel passwords; and with no `seed` key): exit 1, output names the username, output contains no sentinel, no DB touched; unknown argument → exit 2. Assert password facts with `assert_true(bool, '<username> ...')` only. Remove temp files in `finally`; re-apply `db/schema.sql` at the end so the DB is left at the baseline.
- [ ] `tests/bootstrap/config_test.php` additions.
- [ ] Docs, `init.sh` hint, feature entry, PROGRESS section.

## Verification Plan

Run from the worktree root in Git Bash (`/c/Users/mgarcia/Desktop/mgl/Dev/devexpertai-project-worktrees/db-seed-data`):

1. Once: `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf -e "CREATE DATABASE IF NOT EXISTS hm_db_seed_data CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"`.
2. `php tests/run.php seed` → all seed tests PASS, no SKIP; `php tests/run.php db` and `php tests/run.php config` → 0 failures.
3. `./init.sh` → syntax check 0 errors, `N tests, 0 failures`, `== Gate passed ==`, exit 0; starts no long-running process.
4. Manual, reference data via mysql client: `mysql.exe ... hm_db_seed_data < db/schema.sql`, then `< db/seed.sql` → exit 0; `SELECT COUNT(*)` per table (3/67/3/10/22/4); `SELECT COUNT(*) FROM level3_typologies WHERE default_priority_id NOT IN (1,2,3)` → 0; `SELECT COUNT(*) FROM locations l LEFT JOIN location_types t ON t.id = l.location_type_id WHERE t.id IS NULL` → 0; `SELECT HEX(first_name) FROM users WHERE username='srodriguez'` → `53656261737469C3A16E`.
5. Manual refusal on the real config (placeholders): re-apply the schema, `php db/seed.php; echo "exit=$?"` → `Seed refused: ...` naming the 4 usernames, exit 1, tables still empty.
6. Manual success path: only if the user has entered real passwords in this worktree's `config/config.php` (see Open Questions): schema, then `php db/seed.php` → summary line, exit 0; then a second run → "not empty", exit 1. Otherwise record "not run: no real passwords" (Scenario 1 is covered in-process by `seed_test`).
7. Secrets: `git status --short` shows no `config/config.php`/`mysql.cnf`; `git diff poc-mvp -- . | grep -nE '\$2y\$|\$argon2'` → nothing; no output captured in evidence contains a password.
8. No dev server is needed (no endpoint or page changes). If any ad-hoc check of the app is done, use `php -S 127.0.0.1:8102 -t public` and stop it afterwards. No E2E harness exists; the seed has no user/API flow yet (`api-login` will exercise the logins).
9. Leave `hm_db_seed_data` at the baseline schema (or seeded with the user's real passwords if step 6 ran); touch no other database; `tasklist //FI "IMAGENAME eq php.exe"` shows nothing left by the tests.

## Evidence To Capture

- Output lines of steps 2, 3 (test counts, gate passed), 4 (counts, hex), 5 (refusal line, exit code), 6 or its "not run" reason, 7 (empty grep).
- Record in the `db-seed-data` entry of `feature_list.json` and an appended `PROGRESS.md` section. Never paste a password or hash.

## Open Questions

- Real technician passwords: the user enters them in `config/config.php` (`seed.technician_passwords`) of this worktree before validation if they want the CLI success path (step 6) run here; otherwise it is run after merge in the main checkout. Other existing `config/config.php` files also need the new `seed` block.

## Validator Checklist

- [ ] Only this feature's scope: no schema change, no endpoint, no writes to `statuses`/`priorities`, no service account.
- [ ] Data equals `docs/seed-data.md` exactly (counts, names, accents, L3 priority codes, location types).
- [ ] Passwords: only from config; `seed.sql` and committed files contain no password or real hash; example has only `CHANGE_ME`; refusals happen before any committed write; outputs and test output contain no password (try a sentinel).
- [ ] Repeatable: schema + seed twice works; seed on a non-empty DB refuses without changes.
- [ ] `./init.sh` exit 0; `init.sh` still LF, 100755, non-blocking.
- [ ] Docs updated as listed; `feature_list.json` changed only in this entry, `PROGRESS.md` only appended; no commit or push by the implementer.
- [ ] Only `hm_db_seed_data` touched; no `php.exe` left.
