# Architecture

Plain PHP 8 (no frameworks, no Composer), MySQL/MariaDB, static HTML + W3.CSS + plain JavaScript, served locally on Windows with XAMPP. Established by feature `bootstrap-project-skeleton`.

## Directory Layout

```
public/                  web root: the ONLY folder served over HTTP
  index.html             frontend entry page (placeholder for now)
  api/index.php          API front controller (thin: bootstrap + App\Api\Router, see API)
  api/.htaccess          Apache rewrite of api/<endpoint> to api/index.php (base detected, no RewriteBase)
  assets/vendor/w3css/   vendored, unmodified W3.CSS 5.01 + SOURCE.txt
  assets/vendor/material-symbols/  vendored, unmodified Material Symbols Outlined font + LICENSE + SOURCE.txt
  assets/vendor/source-sans-3/     vendored, unmodified Source Sans 3 (latin, variable weight) + OFL.txt + SOURCE.txt
  assets/img/brand/      hotel brand PNGs (favicon, logo-mark, logo-white, logo); project-owned, see DESIGN.md Brand
  assets/css/icons.css   @font-face + .material-symbols-outlined class for the local icon font
  assets/css/fonts.css   @font-face for the local Source Sans 3 text font
src/                     PHP application code, namespace App\ -> src/
  bootstrap.php          APP_ROOT, error settings, App\ autoloader
  Config.php             App\Config: loads config/config.php
  Api/                   API core: Router, EndpointResolver, Request, Response, ApiError
  Api/routes.php         route table: endpoint name => handler (the only place endpoints are registered)
  Auth/                  Token (generate, SHA-256 hash) and LoginHandler (POST api/login, see API);
                         TokenGuard, ProtectedEndpoint, AuthenticatedUser (token guard, see API)
  Db/                    SqlScript (db/*.sql splitter), Seeder + SeedError (used by db/seed.php),
                         Connection (app PDO factory from config 'db', same DSN/options as db/seed.php)
  Catalog/               shared read-only catalog queries used by the API and, later, the read tools (ADR 0002):
                         LocationCatalog (location types, locations with their type)
  Tools/                 reserved: read tools and ToolRegistry, used in-process by AI Prefill and by the MCP server (ADR 0002)
  Mcp/Server.php         App\Mcp\Server: MCP protocol (JSON-RPC 2.0) with no I/O (ADR 0002, see MCP Server)
  Mcp/ToolProvider.php   interface: the tool definitions tools/list returns (ToolRegistry implements it in mcp-read-tools)
config/
  config.example.php     committed template; config/config.php is the git-ignored real file
  apache.conf.example    committed XAMPP Alias snippet; config/apache.conf is git-ignored
  mysql.cnf.example      committed mysql client login template; config/mysql.cnf is git-ignored
tests/
  run.php                plain PHP test runner
  lib/                   assert helpers, short-lived dev server + HTTP helpers, db.php (guarded test DB helpers),
                         stdio_child.php (long-lived stdio child over socket descriptors, e.g. mcp/server.php)
  <area>/*_test.php      test files, each returns array<string, callable>
  fixtures/              test-only files, never served by Apache; token-guard-docroot/api/index.php is a
                         php -S docroot with the real routes plus the protected test endpoint guard-probe
db/
  schema.sql             drop-and-create schema for all tables (see Database)
  seed.sql               static sample-hotel data (docs/seed-data.md), technicians with placeholder hash '!'
  seed.php               CLI seed runner: php db/seed.php [--config=<path>] (see Database, Seed)
mcp/server.php           stdio MCP transport for MCP clients such as Claude Code (see MCP Server); never started by the app
spikes/                  throwaway spike scripts, linted by init.sh, never served or used by app code
  stdio-subprocess/      proc_open stdio child spike (child.php, client.php, run.php); findings in docs/risks-and-open-questions.md
  llm-tool-calling/      Messages tool-calling round-trip spike (client.php, run.php, evidence/ with key-free run output);
                         findings in docs/risks-and-open-questions.md
logs/                    reserved, git-ignored runtime logs
```

## Boundaries

- **Web root.** Only `public/` is exposed. Everything else (`src/`, `config/`, `tests/`, `db/`, `mcp/`) stays outside it and is reached via `require` from entry points.
- **Bootstrap.** Every PHP entry point (API, CLI scripts, tests) starts with `require_once <root>/src/bootstrap.php`. It defines `APP_ROOT`, sets `error_reporting(E_ALL)`, `display_errors=0`, `log_errors=1` (no HTML errors inside JSON), and registers the autoloader mapping `App\Foo\Bar` to `src/Foo/Bar.php`. It is safe to require twice.
- **Config.** `App\Config::loadDefault()` loads `APP_ROOT/config/config.php`, a PHP file returning an array (keys: `db`, `llm` with `default_provider` and `providers.{anthropic,devexpert}`, `auth`, `log`, `seed.technician_passwords` (used only by `db/seed.php`); no `mcp` or `service_account` keys since ADR 0002). `App\Config::load($path)` throws `RuntimeException` if the file is missing or does not return an array. Code that does not need config (e.g. the placeholder API entry point) must not load it.
- **Database account.** The app, tests and agent sessions connect as the dedicated MariaDB user `hm_app@localhost`, which has `ALL` only on `hotel_maintenance` and on `hm\_%` (per-feature databases such as `hm_db_schema`). The MariaDB `root` account is not used by the project. The password lives only in the git-ignored `config/config.php` (`db.password`) and `config/mysql.cnf` (mysql client, used as `mysql.exe --defaults-extra-file=config/mysql.cnf ...`, which must be the first option).

## Database

Established by feature `db-schema`. MariaDB 10.4 (XAMPP), InnoDB, `utf8mb4` / `utf8mb4_unicode_ci` on every table.

- **Tables** (`db/schema.sql`, 12): `statuses`, `priorities` (lookup tables with fixed rows), `location_types`, `locations`, `level1_typologies`, `level2_typologies`, `level3_typologies` (with `default_priority_id`), `users`, `auth_tokens`, `work_orders`, `work_order_status_history`, `ai_prefill_log`.
- **Naming:** `snake_case`, plural table names, `id INT UNSIGNED AUTO_INCREMENT` primary keys (except `statuses` and `priorities`: fixed ids, no `AUTO_INCREMENT`), foreign key columns `<entity>_id` (`creator_user_id`, `assignee_user_id`, `level3_typology_id`, `status_id`, `priority_id`, `default_priority_id`...), constraint names `fk_<table>_<column>`, `uq_...`, `chk_...`, `ix_...`.
- **Integrity:** foreign keys enforce L3 → L2 → L1, work order → location / L3 typology / creator / assignee (nullable), and `work_orders.status_id` / `work_order_status_history.status_id` → `statuses`, `work_orders.priority_id` / `level3_typologies.default_priority_id` → `priorities`. All are `ON DELETE RESTRICT ON UPDATE RESTRICT` except `auth_tokens.user_id` and `work_order_status_history.work_order_id` (`ON DELETE CASCADE`). Work orders store only the L3 typology; L1 and L2 are derived from it.
- **Domain values (status, priority):** lookup tables with fixed rows inserted by `db/schema.sql` itself (its only writer; the seed does not touch them). `statuses`: 1 `PENDING` Pendiente, 2 `ASSIGNED` Asignado, 3 `SOLVING` En resolución, 4 `SOLVED` Resuelto, 5 `CANCELLED` Cancelado, with a unique `code`, `is_closed` (1 only for Resuelto and Cancelado) and `sort_order` (= id). `priorities`: 1 `LOW` Baja, 2 `MEDIUM` Media, 3 `HIGH` Alta, with a unique `code` and `sort_order` (= id). The ids are a contract for the foreign keys. Application code refers to statuses and priorities by `code` (the API sends and accepts codes); their `name` is UI display text only. The unique `name` and `code` columns use `utf8mb4_unicode_ci` on purpose, so case, accent and trailing-space look-alikes (`pendiente`, `En resolucion`, `Pendiente `) are rejected as duplicates (1062). An unknown id is FK error 1452 and a NULL is 1048, both regardless of the non-strict server `sql_mode` (no ENUM, no text status/priority columns).
- **AI Prefill log:** `tool_calls`, `validated_result`, `prefill_notes` are `LONGTEXT` with `JSON_VALID` checks; `raw_output` is free text.
- **Auth tokens:** only `token_hash` (hex SHA-256 of the token) is stored; logout deletes the row; `expires_at` is indexed. `created_at` and `expires_at` are **UTC**, written by `login` in one statement with `UTC_TIMESTAMP()` (so `expires_at - created_at` is exactly the TTL); compare them only with `UTC_TIMESTAMP()`.
- **Lifecycle rules are not in SQL** (allowed transitions, assignee required for `En resolución`, closed orders not editable): the API enforces them in PHP. `statuses.is_closed` is data for the API, not a database rule. No triggers, procedures, views or events.
- **Drop-and-create:** `db/schema.sql` drops every table in reverse dependency order and recreates them, re-inserting the fixed `statuses` and `priorities` rows (all other rows are lost; the seed reloads data). It names no database. Apply from the repo root:
  `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf hm_<feature> < db/schema.sql`
  (create the database once with `CREATE DATABASE IF NOT EXISTS hm_<feature> CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci`).
- **Seed** (feature `db-seed-data`): after the schema, run `php db/seed.php` from the repo root. It validates `config/config.php` `seed.technician_passwords` (`username => password`) **before** connecting and refuses (exit 1) while the key is missing/empty or any value is not a string, empty/whitespace or `CHANGE_ME`. Then `App\Db\Seeder::run()` refuses a non-empty database (any row in a table other than `statuses`/`priorities`), and in one transaction applies `db/seed.sql`, checks the seeded usernames equal the configured ones (missing/unknown → rollback, exit 1), stores `password_hash($password, PASSWORD_DEFAULT)` per technician and commits; it prints one summary line (`Seeded <db>: 3 location types, 67 locations, 3/10/22 typologies, 4 technicians.`). Bad arguments exit 2. Errors and output name config keys, tables and usernames only, never a password or hash. `db/seed.sql` uses explicit ids (location types 1-3, locations 1-67 with rooms 1-60 in order `101`…`320`, typologies in `docs/seed-data.md` order, users 1 `jgarcia`, 2 `jmartin`, 3 `pvazquez`, 4 `srodriguez`) and the placeholder `password_hash` `'!'`; applying it directly with the mysql client loads the reference data but no usable login. The runner uses the database in `db.name` and is not limited to `hm_*` (it only inserts into an empty database). Re-seeding = schema, then seed.
- **Script format:** each statement ends with `;` at the end of a line, comments are full `--` lines, no `;` inside comments or literals, no `DELIMITER`, so `App\Db\SqlScript::split()` (used by `db/seed.php` and, via `test_db_split_sql()`, by `tests/lib/db.php`) can split it.
- **Tests:** `tests/lib/db.php` provides `test_db_skip_reason()`, `test_db_connect()` (PDO, `utf8mb4`, exceptions, server default `sql_mode`), `test_db_split_sql()` and `test_db_apply_sql_file()`. Live DB tests (`tests/db/schema_test.php`, the live part of `tests/db/seed_test.php`) run only when `config/config.php` exists and `db.name` matches `^hm_[a-z0-9_]+$`; otherwise the file prints one `SKIP` line and returns no tests. They re-apply the schema and leave it with only the fixed `statuses` and `priorities` rows (every other table empty).

## Serving Modes

Both serve the same `public/` folder:

1. **PHP built-in server** (dev and automated tests): `php -S 127.0.0.1:8080 -t public`. `/` serves `index.html`, `/api/` serves `api/index.php` via the directory index.
2. **XAMPP Apache**: `Alias /devexpertai "<PROJECT_ROOT>/public"` plus a `<Directory>` block, from `config/apache.conf.example`, included from `C:/xampp/apache/conf/extra/httpd-vhosts.conf`. URL: `http://localhost/devexpertai/`.

Because the app lives at `/` in one mode and `/devexpertai/` in the other, the frontend uses **relative URLs only** (`assets/...`, `api/...`).

Clean API URLs (`api/<endpoint>`) work in both modes without a `php -S` router script:

- **`php -S`**: a non-existent extension-less path under `/api/` falls back to `api/index.php` (directory-index lookup) with `SCRIPT_NAME=/api/index.php` and the original `REQUEST_URI` (verified 2026-11-30). Paths with an extension (`/api/x.json`) get the built-in server's own HTML 404; endpoint names never contain dots.
- **Apache**: `public/api/.htaccess` rewrites non-file paths to `<base>/index.php`, detecting the base from `REQUEST_URI` (no `RewriteBase`), so it works under the Alias. Needs `mod_rewrite` and `AllowOverride All`; without `mod_rewrite` only the PATH_INFO form `api/index.php/<endpoint>` works. It also copies the `Authorization` header into the environment (`E=HTTP_AUTHORIZATION`), which PHP sees as `REDIRECT_HTTP_AUTHORIZATION` after the rewrite; `Request::headersFromServer` maps it to `authorization` when `HTTP_AUTHORIZATION` is absent (mod_php may hide the header). Not yet verified on XAMPP (see `docs/risks-and-open-questions.md`).

## API

Established by feature `api-post-json-router` (spec `docs/specs/api-post-json-router.md`).

- **Front controller.** `public/api/index.php` requires the bootstrap, builds `App\Api\Router` from `src/Api/routes.php` and sends `dispatch($method, $_SERVER, php://input)`. An exception during construction still yields the 500 error shape. It does not load `App\Config`.
- **Router** (`App\Api\Router::dispatch(string $method, array $server, string $rawBody): Response`) is pure (no globals, no output), so tests run in-process. Check order: method (exactly `POST`, else 405 + `Allow: POST`) → endpoint (else 404) → body (else 400) → handler. Route keys are validated at construction (`InvalidArgumentException`).
- **Endpoint names** match `^[a-z0-9]+(-[a-z0-9]+)*$`, case-sensitive. `App\Api\EndpointResolver` derives the base from `SCRIPT_NAME` minus `/index.php` (`/api` or `/devexpertai/api`) and accepts `<base>/<name>` and `<base>/index.php/<name>`; query strings are ignored; anything else (trailing slash, `/`, `%`, `.`, uppercase, base only) is 404.
- **Body.** Empty or whitespace-only = `{}`; otherwise it must be a JSON object (`[]`, scalars, `null`, malformed → 400). Content-Type is not checked.
- **Handlers.** `'<name>' => static fn (App\Api\Request $r): array => [...]` in `src/Api/routes.php`. `Request` has `method`, `endpoint`, `body` (array) and `headers` (lower-case map from `HTTP_*`, `CONTENT_TYPE`, `CONTENT_LENGTH`, and `REDIRECT_HTTP_AUTHORIZATION` as a fallback for `authorization`; `header($name)`) and `user` (`?App\Auth\AuthenticatedUser`, set only by `ProtectedEndpoint`; `withUser()` returns a copy, `requireUser()` throws `LogicException` → 500 when null). Handlers return an associative array (sent as a JSON object; `[]` → `{}`; lists go under a named key; a list return is a 500) and signal expected failures by throwing `App\Api\ApiError(int $status, string $code, string $message, array $fields = [])`.
- **Success:** 200 with the handler's object. **Error:** `{"error":{"code":"<UPPER_SNAKE>","message":"<Spanish, UI-safe>"}}`, plus optional `"fields":{"<field>":"<message>"}` inside `error` for validation errors. Router codes: 405 `METHOD_NOT_ALLOWED` (`Método no permitido. Usa POST.`), 404 `NOT_FOUND` (`Endpoint no encontrado.`), 400 `INVALID_JSON` (`El cuerpo de la petición debe ser un objeto JSON.`), 500 `INTERNAL_ERROR` (`Error interno del servidor.`).
- **Headers** on every response: `Content-Type: application/json; charset=utf-8`, `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`. JSON uses `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR`; encoding failures become 500.
- **Logging.** Only unexpected throwables (500) are logged, one `error_log` line: `API <endpoint>: <Class>: <message> at <file>:<line>`. Request bodies and headers are never logged; exception details never reach the response.
- **Lazy config.** Requiring `src/Api/routes.php` loads no config and opens no connection; a handler loads `App\Config::loadDefault()` and connects (`App\Db\Connection::fromConfig`) only when it is called.
- **Validation errors** (first used by `login`): 422 `VALIDATION_ERROR`, `Revisa los campos marcados.`, with `fields` holding only the failing keys. Later endpoints reuse this shape.
- **`login`** (feature `api-login`, spec `docs/specs/api-login.md`, `App\Auth\LoginHandler`): the only endpoint without a token. Body `{"username","password"}` (other keys and headers ignored). 422 when `username` is missing / not a string / empty after `trim` (`El usuario es obligatorio.`) or `password` is missing / not a string / `""` (`La contraseña es obligatoria.`), with no DB connection. The username is trimmed and matched with the column collation (case-insensitive); the password is used as sent. Unknown user, wrong password or placeholder hash `'!'` → identical 401 `INVALID_CREDENTIALS` `Usuario o contraseña incorrectos.` and no token. Success → 200 `{"token":"<64 hex>","expires_at":"YYYY-MM-DDTHH:MM:SSZ","user":{"id":<int>,"first_name","last_names"}}`; one new `auth_tokens` row per login with `Token::hash()` of the token, lifetime `config auth.token_ttl_hours` (absent → 8; not an int >= 1 → 500), no refresh; earlier tokens stay valid until they expire.
- **Token guard** (feature `api-token-guard`, spec `docs/specs/api-token-guard.md`). Every endpoint except `login` is registered as `'<name>' => App\Auth\ProtectedEndpoint::fromDefaultConfig(static fn (Request $r): array => ...)` (enforced by `tests/api/token_guard_test.php`). Check order for a protected endpoint: 405 → 404 → 400 (Router) → 401 token → handler. Transport: only `Authorization: Bearer <token>`, trimmed and split on spaces into exactly two parts, scheme case-insensitive, token `^[0-9a-f]{64}$`; anything else is "no token" and gets the 401 without loading config or connecting. `App\Auth\TokenGuard::userForToken()` runs one prepared `SELECT u.id, u.first_name, u.last_names FROM auth_tokens t JOIN users u ... WHERE t.token_hash = ? AND t.expires_at > UTC_TIMESTAMP()` bound to `Token::hash($token)` (no writes). Missing, malformed, unknown, expired or deleted-user tokens all get the identical 401 `UNAUTHENTICATED` `Tu sesión no es válida o ha caducado. Vuelve a iniciar sesión.`; config/DB failures during the lookup are the Router's 500. On success the handler gets `$request->requireUser()` (`id`, `firstName`, `lastNames`; `toArray()` is login's `user` shape) and must take the acting technician only from it, never from the body. Every token belongs to a technician (no service account, ADR 0002). The test-only protected endpoint `guard-probe` lives only in `tests/` (`tests/fixtures/token-guard-docroot`); `public/` answers 404 for it.
- **Location catalog** (feature `api-location-catalog`, spec `docs/specs/api-location-catalog.md`). Two protected endpoints, body ignored, backed by `App\Catalog\LocationCatalog` (`src/Catalog/`, the single place that queries locations; the future `list_locations` read tool reuses it). `get-location-types` → 200 `{"location_types":[{"id":1,"name":"Habitación"},...]}`; `get-locations` → 200 `{"locations":[{"id":1,"name":"101","location_type":{"id":1,"name":"Habitación"}},...]}`. Both ordered by `id`, ids are JSON integers, exactly these keys, empty tables give `[]` under the named key. No new error codes (401 from the guard, Router 405/404/400/500).

## MCP Server

Established by feature `mcp-server-handshake` (spec `docs/specs/mcp-server-handshake.md`, ADR 0002 sections 1 and 7).

- **Layers.** `App\Mcp\Server` is the protocol with no I/O: `handleLine(string): ?string` (decode, handle, encode; `null` = send nothing) and `handle(mixed $decoded): ?array`. `mcp/server.php` is the stdio transport: script-relative bootstrap, `fgets(STDIN)` loop, one response line per request on STDOUT, diagnostics only on STDERR via the logger closure passed to `Server`. A future HTTP transport would be one more entry file around the same `Server`.
- **Framing.** Newline-delimited JSON-RPC 2.0, UTF-8, one message per line. A trailing `\r\n`/`\n` is stripped, blank lines are skipped, responses end in `\n` (never `\r`). Exit 0 on STDIN EOF; exit 1 if a STDOUT write fails.
- **Methods.** `initialize` (`params.protocolVersion` required: a supported version is echoed, anything else gets the newest; supported, newest first, in `Server::PROTOCOL_VERSIONS`: `2025-11-25`, `2025-06-18`, `2025-03-26`, `2024-11-05`; capabilities only `tools.listChanged=false`; `serverInfo` `hotel-maintenance` `0.1.0`), `ping` (`{}`), `tools/list` (`{"tools":[...]}`, optional string `cursor` ignored, no `nextCursor`). Notifications (no `id`) and client responses never get an answer. Stateless: `ping` and `tools/list` work before `initialize`.
- **Errors**, checked in this order: not JSON `-32700`; not a single object (incl. batches) `-32600`; `id` not string/integer `-32600` with `id: null`; bad `jsonrpc`/`method` `-32600`; unknown method (incl. `tools/call` until `mcp-read-tools`) `-32601`; `params` not an object or invalid for the method `-32602`; any throwable `-32603` with no details and one logger line `MCP <method>: <Class>: <message> at <file>:<line>` (never params). Fixed English messages, no `data`. The id type is preserved.
- **Tools.** `Server` takes an optional `App\Mcp\ToolProvider` (`listTools(): array`, a list of MCP tool definitions returned unchanged). Without one, `tools/list` is empty. `mcp-read-tools` makes `ToolRegistry` implement it.
- **Config and DB.** Not loaded yet (nothing needs them); `mcp-read-tools` adds `Config::loadDefault()`, already script-relative via `APP_ROOT`.
- **Starting it.** Any MCP client: `C:/xampp/php/php.exe <repo>/mcp/server.php`, from any working directory, no key or account.
- **Tests.** `tests/mcp/server_test.php` (in-process, plus a scan proving `src/Mcp/` has no I/O) and `tests/mcp/stdio_test.php` (starts the real script from the temp dir via `tests/lib/stdio_child.php`, socket descriptors, deadlines, stop in `finally`).

## Verification

- `./init.sh` (Git Bash): PHP >= 8 check, `php -l` on every project `.php` file (excluding `.git/`, `.agents/`, `.claude/`), then `php tests/run.php`. Warns if `config/config.php` is missing; if it exists, prints the database-creation hint before the tests (and again at the end). Starts no long-running process.
- `php tests/run.php [filter]`: runs `tests/**/*_test.php`, prints `PASS`/`FAIL` lines and `N tests, F failures`, exits 1 on any failure, a file that does not return an array, or zero tests.
- Seed tests: `tests/db/seed_format_test.php` (connection-free `db/seed.sql` format and content rules) and `tests/db/seed_test.php` (config validation and CLI refusals always run, with random per-run passwords that are never printed; its live part seeds a freshly applied schema, compares the data with `docs/seed-data.md`, and leaves the baseline schema).
- Live DB tests print `SKIP tests/db/schema_test.php: <reason>` / `SKIP tests/db/seed_test.php (live tests): <reason>` (and the gate still passes) only when `config/config.php` is missing or its `db.name` does not match `^hm_[a-z0-9_]+$`. If the name is valid but the database does not exist, they FAIL (`Unknown database`) and the gate exits non-zero. Create the database once with the documented `CREATE DATABASE IF NOT EXISTS hm_<feature> ...` command (see Database); the tests apply the schema themselves.
- Login tests: `tests/api/login_test.php` (connection-free validation, TTL, token, 500-leak, no-I/O and lazy-routes checks always run; live tests seed a fresh schema with `Seeder::run` and random per-run passwords, never the real ones, and include an HTTP run over `php -S`; the last one re-applies the schema). Without a disposable database it prints `SKIP tests/api/login_test.php (live tests): <reason>`.
- Token guard tests: `tests/api/token_guard_test.php` (connection-free: malformed-header table with factory/handler counters at 0, Bearer parsing, check order, 500 leak check, subprocess check that every route except `login` is a `ProtectedEndpoint` and that requiring `routes.php` loads no config/`TokenGuard`; live: unknown, expired with a pinned session clock (`SET timestamp`) so `expires_at = UTC_TIMESTAMP()` is exact, valid via a real login and a 30-minute token, deleted user, and an HTTP run over `php -S -t tests/fixtures/token-guard-docroot`; the last one re-applies the schema). Without a disposable database it prints `SKIP tests/api/token_guard_test.php (live tests): <reason>`.
- Location catalog tests: `tests/api/location_catalog_test.php` (connection-free: route keys / protection / lazy loading via subprocess, `src/Catalog/` read-only + explicit-columns + no-I/O source scan, 401 for missing/malformed headers on both endpoints, Router errors, 500 on a failing connection; live: seeded data equals `docs/seed-data.md` via the class and the real routes, unknown/expired tokens 401, row counts unchanged, id order with out-of-order fixture rows, empty catalog `[]`, and an HTTP run over `php -S -t public`; the last one re-applies the schema). Without a disposable database it prints `SKIP tests/api/location_catalog_test.php (live tests): <reason>`.
- Serving tests start a short-lived `php -S` on a free port via `tests/lib/dev_server.php` (array-form `proc_open`) and stop it in `finally`; `http_request($method, $url, $body, $headers)` accepts extra request headers (e.g. `Authorization`).
