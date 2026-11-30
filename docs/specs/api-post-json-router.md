# Feature Implementation Spec: API router accepts only POST JSON requests

## Source Feature

- `id`: api-post-json-router
- `area`: api
- `depends_on`: bootstrap-project-skeleton (accepted)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`

## Goal

Replace the placeholder `public/api/index.php` with a small hand-written front controller and router. Requests to `api/<endpoint>` are routed by name to a handler registered in one route table; non-POST methods get 405, unknown endpoints 404, a body that is not a JSON object 400, and an unexpected exception 500. Every error uses one JSON shape that all later API features reuse (token guard 401, validation 400/422, not-found 404). It works under `php -S ... -t public` and under the XAMPP `Alias /devexpertai`.

## Non-Goals

- No real endpoints (`login`, catalogs, work orders): the route table ships empty. No public `ping`/health endpoint (it would violate "every endpoint except /login requires a token").
- No token handling, `Authorization` parsing or 401 logic (`api-token-guard`); `Request` only exposes headers for later use.
- No DB access, no `App\Config` loading in the router path.
- No CORS, no OPTIONS preflight support (same-origin app), no Content-Type enforcement (see Decisions).
- No `php -S` router script and no change to the serve command, unless the implementer proves the built-in server fallback does not work (see Risks).
- No edits to XAMPP (`httpd.conf`, `httpd-vhosts.conf`, Apache restart) and no frontend changes.

## Job Story

When a later feature (or the frontend/MCP) calls `POST api/<endpoint>`,
I want routing, method/body checks and error formatting done once in a shared router,
so each endpoint only implements its own logic and every client handles errors the same way.

## Users And Permissions

- API clients (frontend JS, MCP server, curl): any request reaches the router; no auth yet.
- Developer/agent: registers endpoints in `src/Api/routes.php`.

## Contract (load-bearing; later features rely on it)

- **Success:** HTTP 200, `Content-Type: application/json; charset=utf-8`, body = the handler's return value encoded as a JSON **object**. Handlers return an associative array with string keys; `[]` is sent as `{}`; a non-empty list is a programming error (500). Lists go under a named key (e.g. `{"locations":[...]}`).
- **Error:** non-2xx status, same content type, body exactly:
  `{"error":{"code":"<UPPER_SNAKE>","message":"<Spanish text safe to show in the UI>"}}`
  plus an optional `"fields":{"<field>":"<Spanish message>"}` inside `error`, reserved for validation errors of later features (the router itself never emits it).
- **Router errors** (exact codes/messages):

| Case | Status | `code` | `message` | Extra |
| --- | --- | --- | --- | --- |
| Method other than POST (GET, HEAD, PUT, DELETE, OPTIONS...) | 405 | `METHOD_NOT_ALLOWED` | `Método no permitido. Usa POST.` | header `Allow: POST` |
| Empty, malformed, unregistered or base-only endpoint | 404 | `NOT_FOUND` | `Endpoint no encontrado.` | |
| Body not valid JSON, or top level not an object (`[]`, `"x"`, `1`, `null`) | 400 | `INVALID_JSON` | `El cuerpo de la petición debe ser un objeto JSON.` | |
| Uncaught non-`ApiError` throwable (handler, encoding) | 500 | `INTERNAL_ERROR` | `Error interno del servidor.` | logged, never leaked |

- **Check order:** method → endpoint → body → handler. So `GET` to an unknown endpoint is 405, and invalid JSON to an unknown endpoint is 404.
- **Empty body** (zero length or only whitespace) is treated as `{}`. Content-Type is not checked (curl `-d` sends form type; the body is what matters).
- **Endpoint names:** case-sensitive, must match `^[a-z0-9]+(-[a-z0-9]+)*$` (e.g. `login`, `get-level-1-typologies`). Query strings are ignored. Trailing slash, `/` inside the name, `%`, `.`, uppercase → 404.
- **Handlers:** `callable(App\Api\Request): array`. They signal expected failures by throwing `App\Api\ApiError(int $status, string $code, string $message, array $fields = [])`; they never `echo`, `header()` or `exit`.
- **Response headers:** always `Content-Type: application/json; charset=utf-8`, `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`. JSON encoded with `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR`.
- **Logging (500 only):** `error_log` one line: `API <endpoint>: <ExceptionClass>: <message> at <file>:<line>`. Never log the request body or headers (passwords and tokens travel there).

## Acceptance Scenarios

### Scenario 1: Non-POST gets 405
Given `php -S 127.0.0.1:8103 -t public` is running
When a client sends `GET /api/login` (also PUT, DELETE, OPTIONS)
Then the response is 405, `Allow: POST`, JSON content type, body `{"error":{"code":"METHOD_NOT_ALLOWED","message":"Método no permitido. Usa POST."}}`.

### Scenario 2: Unknown endpoint gets 404
Given the same server
When a client POSTs `{}` to `/api/no-such-endpoint`, `/api/`, `/api/Login`, `/api/a/b` or `/api/index.php/no-such-endpoint`
Then each response is 404 with `code` `NOT_FOUND` in the error shape.

### Scenario 3: Registered endpoint is dispatched (in-process)
Given a `Router` with a test handler registered as `echo-test`
When `dispatch('POST', <server array for /api/echo-test>, '{"a":"En resolución"}')` runs
Then the handler receives a `Request` with endpoint `echo-test` and body `['a' => 'En resolución']`, and the response is 200 with body `{"a":"En resolución"}` (unescaped UTF-8). An empty body reaches the handler as `[]` and a handler returning `[]` yields `{}`.

### Scenario 4: Bad body gets 400
Given a registered endpoint
When the body is `{bad`, `[]`, `[1]`, `"x"`, `1` or `null`
Then the response is 400 `INVALID_JSON` and the handler is not called.

### Scenario 5: Handler errors
Given handlers that throw `new ApiError(422, 'VALIDATION_ERROR', 'Campo obligatorio.', ['location_id' => 'Campo obligatorio.'])`, a `RuntimeException('secret detail')`, or return `[1, 2]`
When dispatched
Then the first yields 422 with that code, message and `fields`; the second and third yield 500 `INTERNAL_ERROR` whose body does not contain `secret detail`, and the injected logger received exactly one line containing the exception class and the endpoint.

### Scenario 6: Apache Alias (post-merge, manual)
Given XAMPP serves the main checkout at `/devexpertai/` with `mod_rewrite` and `AllowOverride All`
When `curl -i http://localhost/devexpertai/api/login` and `curl -i -X POST -d '{}' http://localhost/devexpertai/api/no-such-endpoint`
Then 405 and 404 JSON errors as above (not Apache HTML pages).

## Repository Research

### Files Inspected

- `public/api/index.php` — placeholder: bootstrap + fixed `{"ok":true,"service":"hotel-maintenance-api"}`; to be replaced.
- `src/bootstrap.php` — `APP_ROOT`, `display_errors=0`, `log_errors=1`, `App\` → `src/` autoloader.
- `config/apache.conf.example` — `Alias /devexpertai`, `AllowOverride All`, `DirectoryIndex index.html index.php`; step 6 curls `POST /api/`.
- `tests/run.php`, `tests/lib/assert.php`, `tests/lib/dev_server.php` (`start_dev_server`, `http_request(method, url, ?body)`, `http_header`), `tests/bootstrap/serving_test.php` (asserts `POST /api/` → 200 `ok:true`; must change).
- `init.sh` (no change needed), `ARCHITECTURE.md` (notes that clean URLs need `RewriteBase`/base detection and a `php -S` router), `CONSTRAINTS.md`, `AGENTS.md`, `docs/technical-discovery.md` (all POST, error log without secrets), `DESIGN.md` (API errors shown in a danger panel → messages must be Spanish and user-safe; 401 handling is the frontend's).
- Not inspected: `C:/xampp/apache/conf/httpd.conf` (read denied); whether `mod_rewrite` is loaded is unconfirmed (XAMPP loads it by default). The `php -S` fallback behaviour was not probed (starting a server was denied in planning).

### Existing Patterns To Follow

- `declare(strict_types=1)`, `final` classes under `App\`, one class per file in `src/`.
- Entry points only `require_once` the bootstrap; code that does not need config must not load it.
- Tests: `tests/<area>/*_test.php` returning `array<string, callable>`; serving tests use `start_dev_server` and stop it in `finally`.

### Current Gaps

- No `src/Api/`, no `.htaccess`, no route table, no error shape.

## Technical Approach

1. **Pure core, thin entry point.** All logic lives in `App\Api\Router::dispatch(string $method, array $server, string $rawBody): Response`, which takes no globals, so tests run in-process. `public/api/index.php` only does: bootstrap → `$router = new Router(require APP_ROOT . '/src/Api/routes.php')` → `$router->dispatch($_SERVER['REQUEST_METHOD'] ?? '', $_SERVER, (string) file_get_contents('php://input'))->send()`, with an outer `try/catch (Throwable)` that sends a 500 error shape if even construction fails.
2. **Endpoint resolution** (`App\Api\EndpointResolver::resolve(array $server): ?string`), independent of serving mode:
   - `path` = `REQUEST_URI` before `?`; `base` = `SCRIPT_NAME` with trailing `/index.php` removed (`/api` under `php -S`, `/devexpertai/api` under Apache). If `SCRIPT_NAME` does not end in `/index.php` → null.
   - `path` = `base` or `base/` → `''`; starts with `base/index.php` → remainder after it, leading `/` removed (PATH_INFO form, works without rewrites); starts with `base/` → remainder; otherwise null.
   - Remainder must match the name regex, else null. Router maps null, `''` and unregistered names to 404.
3. **Clean URLs.**
   - `php -S`: the built-in server falls back to `api/index.php` for a non-existent extension-less path under `/api/` (documented directory-index lookup). The serving test proves it. Paths with an extension (e.g. `/api/x.json`) get the built-in server's own HTML 404; accepted, since endpoint names have no dots.
   - Apache: `public/api/.htaccess` with base detection (no hard-coded `RewriteBase`, so it works at `/api/` and `/devexpertai/api/`):
     ```
     <IfModule mod_rewrite.c>
         RewriteEngine On
         RewriteCond %{REQUEST_URI}::$0 ^(/.+)/(.*)::\2$
         RewriteRule .* - [E=API_BASE:%1]
         RewriteCond %{REQUEST_FILENAME} !-f
         RewriteRule ^ %{ENV:API_BASE}/index.php [L]
     </IfModule>
     ```
     `REQUEST_URI` keeps the original path, so the resolver works unchanged. Without `mod_rewrite`, `api/index.php/<endpoint>` still works.
4. **Classes** (`src/Api/`): `ApiError` (extends `RuntimeException`; `status`, `errorCode`, `fields`; static helpers optional), `Request` (readonly `method`, `endpoint`, `body` array, `headers` lower-case map built from `HTTP_*`/`CONTENT_TYPE`/`CONTENT_LENGTH` in `$server`; `header(string $name): ?string`), `Response` (status, headers, encoded body string; `send()` uses `http_response_code` + `header`; static `json(...)` and `error(ApiError)` builders), `Router` (constructor `array<string, callable> $routes, ?callable $logger = null` defaulting to `error_log`; route keys validated against the regex at construction → `InvalidArgumentException`). Encoding happens inside `dispatch`'s try so encoding failures become 500. Top-level object check: first non-whitespace char is `{` and `json_decode(..., true, 512, JSON_THROW_ON_ERROR)` returns an array.
5. **Route table** `src/Api/routes.php`: `return [];` with a header comment explaining `'<endpoint>' => static fn (Request $r): array => ...` registration. Later features add entries.

## Expected File Changes

- `src/Api/ApiError.php`, `src/Api/Request.php`, `src/Api/Response.php`, `src/Api/EndpointResolver.php`, `src/Api/Router.php` — create.
- `src/Api/routes.php` — create (empty table).
- `public/api/index.php` — modify (thin front controller).
- `public/api/.htaccess` — create (rewrite with base detection; no secrets; `php -S` would serve it as static text, acceptable).
- `tests/api/endpoint_resolver_test.php` — create (pure resolver cases).
- `tests/api/router_test.php` — create (in-process dispatch, Scenarios 3–5, 405/404 ordering, headers).
- `tests/api/http_test.php` — create (`php -S` serving: Scenarios 1–2, content type, `Allow`, exact bodies).
- `tests/bootstrap/serving_test.php` — modify only the API part: `POST /api/` now expects 404 `NOT_FOUND` JSON (narrow supporting change).
- `tests/lib/dev_server.php` — modify only if needed (e.g. PUT/DELETE without body already work; no change expected).
- `config/apache.conf.example` — modify comments: `mod_rewrite` required for clean URLs; step 6 expects a 404 JSON error from `POST /devexpertai/api/`.
- Docs listed below.

## Visual Design Impact

- UI involved: no. Messages are Spanish because `DESIGN.md` shows API errors in the danger panel.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update — layout (`public/api/.htaccess`, `src/Api/`), new "API" section (front controller, route table, resolver, check order, success/error shape and router codes, logging rule), replace the "Note for api-post-json-router" in Serving Modes with how clean URLs work in each mode.
- `CONSTRAINTS.md`: update — add: **MUST** register every endpoint in `src/Api/routes.php` and return errors only via `ApiError` in the single shape; handlers **MUST NOT** echo, send headers or exit; **MUST NOT** log request bodies or headers. Reason: one client-side error path; bodies carry passwords/tokens.
- `AGENTS.md`: not needed (workflow unchanged; it already says all endpoints are POST JSON).
- `docs/technical-discovery.md`: update — one sentence under Authentication/API pointing to the error shape in `ARCHITECTURE.md`.
- `config/apache.conf.example`: comment update (above).

## Implementation Plan

1. Write `EndpointResolver` + its tests (php -S and Apache server arrays, PATH_INFO form, edge cases).
2. Write `ApiError`, `Request`, `Response`, `Router` + in-process tests (inject handlers and a capturing logger).
3. Add empty `routes.php`, rewrite `public/api/index.php`, add `.htaccess`.
4. Add `tests/api/http_test.php`; update the API part of `serving_test.php`. If the `php -S` fallback does not reach `api/index.php`, stop and record it (see Risks) before choosing a workaround.
5. Run the gate and manual smokes; update docs; record evidence.

## Implementation Tasks

- [ ] `src/Api/EndpointResolver.php` + `tests/api/endpoint_resolver_test.php`: `/api/login` (php -S) and `/devexpertai/api/login` (Apache) → `login`; `?x=1` ignored; `/api/`, `/api`, `/api/index.php` → `''`; `/api/index.php/login` → `login`; `/api/Login`, `/api/login/`, `/api/a/b`, `/api/x.json`, `/api/%2e%2e`, `/api/-a`, `/api/a--b`, `/other/login`, missing `SCRIPT_NAME` → null.
- [ ] `ApiError`, `Request`, `Response`, `Router` per Technical Approach.
- [ ] `tests/api/router_test.php`: 405 for GET/HEAD/PUT/DELETE/OPTIONS/lowercase `post` (method compared exactly `POST`) with `Allow: POST`; 405 before 404; 404 before 400; 400 cases; empty/whitespace body → `[]`; `[]` → `{}`; 200 unescaped UTF-8; `ApiError` with/without `fields` (no `fields` key when empty); 500 for exception and list return, no leak, one log line; invalid route key → `InvalidArgumentException`; every response has the three headers.
- [ ] `src/Api/routes.php`, `public/api/index.php`, `public/api/.htaccess`.
- [ ] `tests/api/http_test.php` + `serving_test.php` API update; exact JSON bodies compared after `json_decode`.
- [ ] Docs and `config/apache.conf.example` comments.

## Verification Plan

- `./init.sh` (Git Bash, repo root) → syntax check passes, all tests pass (existing 31 + new), exit 0, no long-running process left. DB tests run against `hm_api_post_json_router` (exists; this feature does not touch the DB).
- `php tests/run.php api` → only the new API tests, 0 failures.
- Manual smoke, port **8103** (not 8080): in a separate terminal `php -S 127.0.0.1:8103 -t public`, then:
  - `curl -i http://127.0.0.1:8103/api/login` → 405, `Allow: POST`, JSON error.
  - `curl -i -X PUT http://127.0.0.1:8103/api/login` and `-X OPTIONS` → 405.
  - `curl -i -X POST -d '{}' http://127.0.0.1:8103/api/no-such-endpoint` → 404 `NOT_FOUND`.
  - `curl -i -X POST http://127.0.0.1:8103/api/` and `.../api/index.php/no-such-endpoint` → 404.
  - `curl -i -X POST -d '{bad' http://127.0.0.1:8103/api/no-such-endpoint` → 404 (route before body).
  - `curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8103/` → 200 (page still served).
  - Stop the server; `tasklist | grep -i php` shows no leftover `php.exe` from the session.
- 400/200/500 are covered in-process only, because no real endpoint is registered yet; the first real endpoint (`api-login`) exercises them over HTTP.
- XAMPP (Scenario 6): the Alias points at the main checkout, not this worktree, and XAMPP must not be changed. Run the read-only curls after merge when the main checkout contains this change; until then mark it "not run" in evidence. No E2E harness exists; the HTTP serving test is the persistent API-flow coverage.

## Risks

- `php -S` fallback: if `/api/<endpoint>` does not reach `api/index.php` (or `SCRIPT_NAME` differs from `/api/index.php`), the http test fails. Allowed fixes, in order: adjust the resolver to the actual server variables; otherwise stop and report (a router script would change the documented serve command and `tests/lib/dev_server.php`, which needs planner/user agreement).
- `mod_rewrite` unconfirmed on this XAMPP; without it only the `index.php/<endpoint>` form works under Apache.

## Evidence To Capture

- `./init.sh` summary lines (files, tests, failures, exit code) and `php tests/run.php api` output.
- Manual curl status lines and bodies on port 8103; `tasklist` result.
- XAMPP result or "not run (post-merge)".
- State recording limits: edit only the `api-post-json-router` entry in `feature_list.json` (status `passing`, evidence, notes) and append only an `api-post-json-router` section to `PROGRESS.md`. Do not edit other features' entries or the "Current Verified State" header.

## Validator Checklist

- [ ] Scope: no real endpoints, no auth, no DB, no XAMPP or `init.sh` changes; only the listed files changed.
- [ ] Error shape, codes, messages, statuses, `Allow` header and check order exactly as in Contract.
- [ ] Resolver works for both `/api/...` and `/devexpertai/api/...` server arrays and the `index.php/<endpoint>` form.
- [ ] 500 responses leak no exception detail; log line has no body/headers.
- [ ] Scenarios 1–5 pass (tests + manual curls on 8103); Scenario 6 run or recorded as not run.
- [ ] `ARCHITECTURE.md`, `CONSTRAINTS.md`, `docs/technical-discovery.md`, `config/apache.conf.example` updated; `./init.sh` exit 0.
- [ ] Only this feature's `feature_list.json` entry and an appended `PROGRESS.md` section changed.
