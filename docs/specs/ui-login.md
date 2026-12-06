# Feature Implementation Spec: Login screen stores the token and opens the app

## Source Feature

- `id`: ui-login
- `area`: ui
- `depends_on`: api-login (accepted)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`
- Worktree: branch `feature/ui-login` (base `poc-mvp` @ 318c9d1), database `hm_ui_login`, manual dev server port 8122.

## Goal

The first real frontend screen. `public/login.html` shows the login card of `DESIGN.md` core screen 1, calls the existing `POST api/login`, shows a Spanish error on bad credentials, validation or network problems, and on success stores the session and opens the home page. Until `ui-dashboard` exists, home is a minimal guarded placeholder (`public/index.html`).

The feature also adds one small, reusable session module (`public/assets/js/auth.js`). It holds the session storage, the page guard (an app page opened without a valid session redirects to login), and a JSON POST helper. On `UNAUTHENTICATED` the helper clears the session and redirects. `ui-app-shell`, `ui-dashboard` and every later screen build on it.

## Non-Goals

- Top bar, side menu, user avatar (`ui-app-shell`), dashboard tiles (`ui-dashboard`), logout button or `api/logout` (`ui-logout`, `api-logout`).
- Password recovery link, version / PWA footer, "remember me", returning to the page that sent the user to login (always opens home), multi-tab sync, an expiry timer while a page stays open.
- Any API, PHP, schema, seed or config change. No new endpoint (no "whoami"); `api/login` is used exactly as accepted.
- No LLM calls. No JS libraries, npm packages, CDN assets or build step.

## Job Story

When I start my shift and open the app on my phone,
I want to sign in with my username and password once,
so I can reach the app and stay signed in until my token expires.

## Users And Permissions

- Anyone: may open `login.html`. Technicians with a real password hash get a session; there are no roles.
- App pages (today only `index.html`) need a valid client-side session; API calls are still checked server-side by the token guard.

## Contract (load-bearing; ui-app-shell and later screens rely on it)

**Pages.** Every page is a static file directly in `public/` (no subfolders), with relative URLs only. `login.html` is the only page without a guard. `index.html` is home: a placeholder now, the dashboard later.

**Session storage (decision).** `localStorage` key `hm.session` holds the JSON `{"token":"<64 hex>","expires_at":"YYYY-MM-DDTHH:MM:SSZ","user":{"id":<int>,"first_name":"...","last_names":"..."}}`, copied from the `login` 200 body. Only `auth.js` touches `localStorage`. The token goes only into this key and the `Authorization: Bearer` header. It never goes into a URL, query string, cookie, DOM attribute, `console.*` call or error message. Why `localStorage` and not `sessionStorage`: on a phone, closing the tab must not end a shift's session, and the server TTL (8 h) bounds it. The XSS exposure is the same for both.

**"Valid session" client-side (decision).** A stored session counts as valid when all of these hold:
- the JSON parses;
- `token` matches `^[0-9a-f]{64}$`;
- `expires_at` matches `^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$` and `Date.parse(expires_at) > Date.now()`;
- `user.id` is an integer `>= 1`;
- `first_name` and `last_names` are strings.

There is no server round-trip on page load (no "whoami" endpoint exists, and borrowing a catalog endpoint would only be a probe). The server stays the authority: the first protected API call made by a screen detects a revoked or unknown token (`UNAUTHENTICATED`) and redirects. Accepted limitation: the placeholder home makes no API call, so a token deleted on the server still shows the placeholder until a later screen calls the API.

**`auth.js` public API** (classic script, one global `window.HM`, no modules):
- `HM.appUrl(path)` returns an absolute URL from the app root. The root is computed once at load from `document.currentScript.src` as `new URL('../../', src)`, so it is `/` under `php -S` and `/devexpertai/` under XAMPP, whatever the page depth.
- `HM.auth.getSession()` returns the valid session or `null`. An invalid or expired stored value is removed. If `localStorage` throws, it returns `null`.
- `HM.auth.saveSession(loginBody)` checks the success body by the rules above, stores it and returns `true`. It returns `false` for a malformed body or a storage failure, and stores nothing.
- `HM.auth.clearSession()`.
- `HM.auth.redirectToLogin(reason)` calls `location.replace(HM.appUrl('login.html'))`, adding `?session=expired` only when `reason === 'expired'`.
- `HM.auth.requireSession()` returns the session or redirects. With no stored value or a malformed one, it redirects with no notice. With a well-formed but expired value, it redirects with `expired`. In both cases it clears the key.
- **Guard:** if the `<script>` tag that loaded `auth.js` has the `data-require-session` attribute, `auth.js` calls `requireSession()` at load. App pages load it in `<head>` before any stylesheet-dependent content, so nothing renders before the redirect.
- `HM.api.post(endpoint, body, options)` returns `Promise<{ok, status, data, error}>`. It calls `fetch(HM.appUrl('api/' + endpoint))` with `method: 'POST'`, `Content-Type: application/json`, `JSON.stringify(body ?? {})`, `cache: 'no-store'`, and an `AbortController` timeout of 20 s.
  - `options.auth` defaults to `true` and adds `Authorization: Bearer <token>` from `getSession()`. With no session, it redirects to login and resolves without sending.
  - Outcome: HTTP 200 with a JSON object gives `{ok:true, data}`. Any other status with an `{"error":{code,...}}` body gives `{ok:false, error}`. A rejected fetch, an abort, or a non-JSON / unexpected body gives the synthetic `error.code` `NETWORK_ERROR` or `BAD_RESPONSE` (never shown raw).
  - **Branch on `error.code`, never on the HTTP status.** When `options.auth` is on and the code is `UNAUTHENTICATED` (the token guard's 401), the helper clears the session and calls `redirectToLogin('expired')` before resolving. Login's own 401 is `INVALID_CREDENTIALS`, sent with `auth:false`, so it never triggers this. (The task text says `UNAUTHORIZED`; the real code is `UNAUTHENTICATED`, see `ARCHITECTURE.md` Token guard.)

**Login error copy** (`login.js`, chosen by `error.code`). The text is fixed client copy, never `error.message` echoed:

| Outcome | UI |
| --- | --- |
| Client check: blank username (after trim) / empty password | Below the field, "Campo obligatorio"; focus on the first invalid field; no request |
| `INVALID_CREDENTIALS` | Danger panel "Usuario o contraseña incorrectos."; values kept, focus on the password |
| `VALIDATION_ERROR` | Danger panel "Revisa los campos marcados."; below each key in `error.fields`: `username` → "El usuario es obligatorio.", `password` → "La contraseña es obligatoria." |
| `INVALID_JSON`, `METHOD_NOT_ALLOWED`, `NOT_FOUND`, `INTERNAL_ERROR`, any other code, `NETWORK_ERROR`, `BAD_RESPONSE`, 200 that `saveSession` rejects | Danger panel "No se pudo iniciar sesión. Inténtalo de nuevo." |
| `?session=expired` on load | Info panel (`role="status"`) "Tu sesión ha caducado. Vuelve a iniciar sesión." (`DESIGN.md` States); then `history.replaceState` removes the query |

On success, `location.replace(HM.appUrl('index.html'))`, so login does not stay in the history. If `login.html` opens with a valid session already stored, it goes straight to `index.html`. While the request runs, the button is disabled and reads "Iniciando sesión…", and double submits are ignored.

## Acceptance Scenarios

### Scenario 1: good credentials open home
Given a seeded `hm_ui_login` and no stored session
When the user submits a valid username and password at 360px
Then `api/login` is POSTed once, `hm.session` holds the 200 body, and the browser replaces the page with `index.html`. Home shows "Sesión iniciada como <first_name> <last_names>." (inserted with `textContent`). The token appears in no URL and no console output.

### Scenario 2: bad credentials
When the password is wrong or the username unknown
Then the danger panel reads "Usuario o contraseña incorrectos.", nothing is stored, and the page stays on login.

### Scenario 3: validation and other errors
When a field is blank, the client shows "Campo obligatorio" and sends nothing. A server `VALIDATION_ERROR` shows the panel and the field messages. `INVALID_JSON` (400), `INTERNAL_ERROR` (500), the server being down, or a non-JSON body each show the generic panel.

### Scenario 4: guard without a valid session
When `index.html` is opened with no `hm.session`, a malformed one, or an expired one
Then the page is replaced by `login.html`, plus `?session=expired` and the info panel in the expired case, and the stored key is removed. Under XAMPP the target is `/devexpertai/login.html`.

### Scenario 5: UNAUTHENTICATED from the API
Given a stored session the server no longer accepts
When a page calls `HM.api.post('get-users')`
Then the response code `UNAUTHENTICATED` clears `hm.session` and redirects to `login.html?session=expired`.

### Scenario 6: served offline in both modes
Every asset referenced by `login.html` / `index.html` exists under `public/` and is served by `php -S -t public`. No project HTML, CSS or JS contains an external or root-absolute URL.

## Repository Research

### Files Inspected

- `.agents/skills/feature-spec/SKILL.md` and `references/spec-template.md`; `AGENTS.md`, `CONSTRAINTS.md`, `ARCHITECTURE.md` (Serving Modes, API, Token guard, Verification), `PROGRESS.md`, `feature_list.json` (`ui-login`, `ui-app-shell`, `ui-dashboard`, `ui-logout`), `CONTEXT.md`.
- `DESIGN.md` (tokens, Colors, Typography, Components "Errors", States "Expired session", Brand, Icons, Core screen 1, Accessibility) and `docs/design/stitch/mobile/01-login.png`.
- `docs/specs/api-login.md` (contract, random-password smoke pattern) and the API contract in `ARCHITECTURE.md` (`login` 422/401/200 shapes, `UNAUTHENTICATED`, 400 = only `INVALID_JSON`).
- `public/index.html` (placeholder, `data-app="hotel-maintenance"`), `public/assets/css/{fonts,icons}.css`, `public/assets/img/brand/`, `public/api/.htaccess` behaviour as documented.
- `tests/run.php`, `tests/lib/{dev_server,assert}.php`, `tests/bootstrap/{serving,icons}_test.php`, `tests/api/login_test.php` (random passwords via `Seeder::run($pdo, $seedSqlPath, $passwords)`), `init.sh`.
- Environment: PHP 8.2.0 with `dom`/`libxml`; `node` v25.9.0 at `/c/nvm4w/nodejs/node` (on PATH; not a project dependency); `config/config.php` exists (not read).

### Existing Patterns To Follow

- Relative URLs only; favicon/apple-touch-icon links as in `DESIGN.md` Brand; fonts via `assets/css/fonts.css`, icons via `assets/css/icons.css`; app styles in a separate stylesheet (W3.CSS unmodified).
- Tests are `tests/**/*_test.php` returning closures; a file that cannot run prints one `SKIP <file>: <reason>` line and returns `[]`; HTTP tests use `start_dev_server()` / `http_request()` / `stop_dev_server()` in `finally`; subprocesses via array-form `proc_open`, stderr to a file.
- Smokes: scratchpad script, `Seeder::run` with in-memory random passwords, never the real `seed.technician_passwords`; schema re-applied afterwards.

### Current Gaps

- No frontend JS, no app stylesheet, no login page; `tests/bootstrap/serving_test.php` pins `data-app="hotel-maintenance"` and the W3.CSS link on `/` (keep both in `index.html`).
- No browser this session: visual and interactive checks stay manual and pending.
- XAMPP's Alias points at the main checkout, so the `/devexpertai/` check is post-merge.

## Technical Approach

1. `public/assets/css/app.css` applies the `DESIGN.md` tokens:
   - body: Source Sans 3 stack, 16px, `neutral` on `background`;
   - login card: full width with 16px margins at 360px, max ~420px centred, `w3-card w3-round`;
   - header: `primary` with `logo-white.png` (`width`/`height` for ~96px tall, `alt="Demo Hotel"`), "MaintOps AI" 22px/700 and the subtitle "Portal de Operaciones y Mantenimiento Hotelero". White on `#009688` is only AA for large bold text, so the subtitle uses at least 19px/700 (decision; see Open Questions);
   - inputs: `w3-input w3-border w3-round`, min-height 44px;
   - buttons: primary in `primaryStrong` on a full-width 48px "Iniciar sesión" + `login` icon. The show/hide icon button is 44px, `type="button"`, `aria-label` "Mostrar contraseña"/"Ocultar contraseña", `aria-pressed`, icon `visibility`/`visibility_off`;
   - panels: the danger panel (`w3-panel`, pale red background, 4px `danger` left border, `neutral` text, `error` icon, `role="alert"`) and the info panel (`primaryTint` background, `primaryStrong` border, `info` icon). Field errors are in `danger` with `aria-invalid` / `aria-describedby`.
2. `public/login.html`:
   - `lang="es"`, title "Iniciar sesión · MaintOps AI", viewport meta;
   - links `w3.css`, `fonts.css`, `icons.css`, `app.css` and the favicon;
   - `<form id="login-form" method="post" novalidate>` (`method="post"`, so a no-JS submit never puts the password in a URL). Its controls: label "Usuario" with `autocomplete="username" autocapitalize="none" spellcheck="false"`, label "Contraseña" with `type="password" autocomplete="current-password"`, the panels above the fields, and the submit button;
   - `<script src="assets/js/auth.js"></script>` and `<script src="assets/js/login.js" defer></script>`;
   - no recovery link, no footer.
3. `public/assets/js/auth.js` follows the Contract. `"use strict"`, ES2017+ syntax (fetch, async/await, `URL`), no `innerHTML`, no `console`.
4. `public/assets/js/login.js`:
   - exposes a pure `HM.login.outcome(result)` that maps an `HM.api.post` result to `{success, panel, fields}` per the copy table, so it can be tested without a DOM;
   - its DOM wiring runs only if `#login-form` exists: submit handler, client checks, the show/hide toggle, the expired notice, the already-logged-in redirect.
5. `public/index.html` (placeholder home):
   - keeps `data-app="hotel-maintenance"` and the W3.CSS link;
   - loads `<script src="assets/js/auth.js" data-require-session></script>` in `<head>`, then a deferred `assets/js/home.js` (no inline scripts) that fills `#home-user` with `textContent`;
   - content: "MaintOps AI", "Sesión iniciada como …", "El panel principal estará disponible próximamente.", and a `<noscript>` "Activa JavaScript para usar la aplicación.".
6. Tests (below). No change to `init.sh` (it already runs `php tests/run.php`).

## Expected File Changes

- `public/login.html`, `public/assets/js/auth.js`, `public/assets/js/login.js`, `public/assets/js/home.js`, `public/assets/css/app.css` — create.
- `public/index.html` — modify (guarded placeholder home).
- `tests/ui/frontend_static_test.php` — create (connection-free, no node).
- `tests/ui/frontend_serving_test.php` — create (`php -S`, no DB).
- `tests/ui/frontend_js_test.php` + `tests/fixtures/ui/auth_harness.js` — create (needs node; SKIP line without it).
- `ARCHITECTURE.md`, `CONSTRAINTS.md`, `DESIGN.md` — update (below).
- `feature_list.json` (only `ui-login`), `PROGRESS.md` (append a `ui-login` section only).

## Visual Design Impact

- UI involved: yes. Source: `DESIGN.md` core screen 1 + Stitch `docs/design/stitch/mobile/01-login.png` (card, header, fields, button only; ignore "¿Olvidaste tu contraseña?", the version footer, "Grand Hotel", the bed icon → use `logo-white.png`).
- States: default, client field errors, danger panel, info panel (expired), submitting, success redirect; placeholder home.
- New design artifact required: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update.
  - Layout: `login.html`, `index.html` (guarded home), `assets/js/` (auth, login, home), `assets/css/app.css`, `tests/ui/`, `tests/fixtures/ui/`.
  - New "Frontend" section: pages in `public/` root, `hm.session` shape, valid-session rule, the `data-require-session` guard, `HM.api.post` and its `error.code` branching, `UNAUTHENTICATED` → expired redirect, app-root resolution from `currentScript`.
  - Verification: the three test files, with node optional (SKIP).
- `CONSTRAINTS.md`: update with rules for:
  - token storage: only in `localStorage` `hm.session` via `auth.js`, sent only in `Authorization`, never in URLs or console;
  - the frontend branches on `error.code`, never on the HTTP status;
  - every page except `login.html` loads `auth.js` with `data-require-session` in `<head>`;
  - user/API text goes in with `textContent`, never `innerHTML`.
- `DESIGN.md`: update core screen 1 with the subtitle size, "Iniciando sesión…" and the generic error copy.
- `AGENTS.md`: not needed. The startup path is unchanged, and node is optional test tooling recorded in `ARCHITECTURE.md` Verification.
- `docs/risks-and-open-questions.md`: add "UI login not yet checked in a browser / under XAMPP" until the manual checks run.

## Implementation Plan

1. `app.css`, `auth.js`, `login.js`, `home.js`, `login.html`, `index.html`.
2. The three test files and the node harness; `php tests/run.php ui`, then `./init.sh`.
3. HTTP smoke on 8122, docs, evidence, `PROGRESS.md`.

## Implementation Tasks

- [ ] `auth.js` per the Contract (storage, validity, guard attribute, app root, `api.post`, `UNAUTHENTICATED` handling).
- [ ] `login.js` (`HM.login.outcome` + DOM wiring) and `login.html` per core screen 1.
- [ ] `index.html` guarded placeholder + `home.js`; keep the serving-test markers.
- [ ] `app.css` with tokens only (no W3.CSS edits).
- [ ] `tests/ui/frontend_static_test.php`, parsing with `DOMDocument` and connection-free:
  - (a) `login.html` and `index.html` exist with `lang="es"`, viewport, favicon links and the four stylesheets.
  - (b) Every `href`/`src` in `public/*.html` and every `url(...)` in `public/assets/css/*.css` is relative: no scheme, no `//`, no leading `/`. Each one resolves to an existing file under `public/`.
  - (c) Project-owned frontend files (`public/*.html`, `public/assets/css/*.css`, `public/assets/js/*.js`; vendor excluded) contain no `http://` / `https://`, no `googleapis` / `gstatic`, and no root-absolute `'/api` / `"/api`.
  - (d) `login.html`: the form is `method="post"`, `type="password"` is used, and labels are tied to inputs (`for`/`id`). It contains "Usuario", "Contraseña", "Iniciar sesión", the subtitle, and `logo-white.png` with `alt="Demo Hotel"`. It does not contain "Olvidaste" or "Versión", and it has no `data-require-session`.
  - (e) Every other `public/*.html` loads `assets/js/auth.js` with `data-require-session` inside `<head>`.
  - (f) JS source scan: no `console.`, no `innerHTML`, no `document.write`, no `token=`. `localStorage` / `sessionStorage` appear only in `auth.js`. `login.js` has no `.status ===` / `.status==` branching.
- [ ] `tests/ui/frontend_serving_test.php`: start `php -S -t public` on a free port.
  - `GET /`, `/index.html` and `/login.html` return 200 `text/html`. Every asset referenced by those pages returns 200, CSS as `text/css` and JS as `text/javascript` or `application/javascript`.
  - `POST /api/login` with `{}` returns 422 `VALIDATION_ERROR` with both field keys (no DB needed). `POST /api/login` with `[1]` returns 400 `INVALID_JSON`.
- [ ] `tests/ui/frontend_js_test.php`: find node by scanning `PATH` dirs for `node.exe` / `node` (no shell). If node is missing, print `SKIP tests/ui/frontend_js_test.php: node not found on PATH` and return `[]`. Otherwise run, through array-form `proc_open` with stderr to a temp file and a deadline:
  - (1) `node --check` on each `public/assets/js/*.js`;
  - (2) `node tests/fixtures/ui/auth_harness.js <public dir>`, which uses only node built-ins (`vm`, `fs`, `assert`), loads `auth.js` / `login.js` into a `vm` context with stubbed `window`, `document.currentScript` (src under `/` and under `/devexpertai/`), `localStorage`, `location.replace`, `history`, `fetch`, and checks Scenarios 4 and 5, the appUrl in both modes, the `api.post` request shape (URL, POST, Bearer, JSON, no token in the URL or redirect target), the `NETWORK_ERROR` / `BAD_RESPONSE` paths, `saveSession` rejection of malformed bodies, and every row of the `HM.login.outcome` table. It exits non-zero on the first failure and prints `OK <n>`.
- [ ] Docs, `feature_list.json` evidence, `PROGRESS.md` section.

## Verification Plan

- `php tests/run.php ui`: all pass. On this machine node exists, so no SKIP is expected; a SKIP is a finding.
- `./init.sh`: gate passed, 0 failures, live DB tests ran against `hm_ui_login` (baseline 298 tests + the new ones). `init.sh` unchanged, still non-blocking.
- Database (once): `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf -e "CREATE DATABASE IF NOT EXISTS hm_ui_login CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"`. Check that `db.name` is `hm_ui_login` with `php -r` through `App\Config`, printing only `db.name`. Never `cat`/`grep` `config/config.php`.
- HTTP smoke on `127.0.0.1:8122`, database `hm_ui_login` only, from a throwaway scratchpad script. The script requires `src/bootstrap.php` and `tests/lib/{db,dev_server}.php` and does the following:
  - Apply `db/schema.sql` and run `Seeder::run($pdo, APP_ROOT . '/db/seed.sql', <in-memory bin2hex(random_bytes(12)) per username>)`. Write no config and print no passwords.
  - Start `[PHP_BINARY, '-S', '127.0.0.1:8122', '-t', 'public']` (array form) and stop it in `finally`.
  - `GET /login.html`, `/` and every referenced asset return 200.
  - `POST /api/login`: good gives 200 (token shown only as `64 hex: yes`), wrong gives 401 `INVALID_CREDENTIALS`, `{}` gives 422 `VALIDATION_ERROR`, and `[1]` gives 400 `INVALID_JSON`.
  - `POST /api/get-users` with the token gives 200; with a random 64-hex token or no header it gives 401 `UNAUTHENTICATED`.
  - Afterwards, re-apply `db/schema.sql`, delete the script, and check `tasklist` and port 8122.
- Manual browser checks: **pending, no browser this session**. Record them as not done, with these steps. Use a 360px viewport (DevTools device toolbar, width 360) at `http://127.0.0.1:8122/` with `hm_ui_login` seeded by `php db/seed.php` (user's own passwords, entered by the user) or by the smoke script left running:
  1. Open `/` with storage cleared. It lands on `login.html` with no notice, and the card fits at 360px with no horizontal scroll.
  2. Submit empty. "Campo obligatorio" appears under both fields, focus is on Usuario, and the Network tab shows no request.
  3. `jgarcia` + a wrong password gives the danger panel "Usuario o contraseña incorrectos." and focus on Contraseña.
  4. The show/hide button toggles the password and its label.
  5. Good credentials: "Iniciando sesión…" shows briefly, then `index.html` with the name. The Back button does not return to login. In DevTools > Application, `hm.session` exists and the token is in no URL.
  6. Set `expires_at` in `hm.session` to a past time and reload `/`. It lands on `login.html?session=expired`, the info panel shows, the query disappears, and the key is removed.
  7. Replace the token with 64 zeros and run `HM.api.post('get-users')` in the console. It redirects to the expired login.
  8. Stop the server and submit. The generic panel shows.
  9. After merge: repeat 1, 3 and 5 at `http://localhost/devexpertai/` (assets and `api/login` under the Alias).
- E2E: no browser E2E harness exists. The node `vm` harness plus the `php -S` serving test are the automated stand-in. The manual steps above cover rendering.

## Evidence To Capture

- `php tests/run.php ui` and `./init.sh` totals and exit code; the harness `OK <n>` line.
- Negative checks (temporary, reverted, sha256-identical afterwards). Each must make a test FAIL:
  - (a) a root-absolute `/assets/...` link;
  - (b) a `https://` font link;
  - (c) `console.log(token)` in `auth.js`;
  - (d) branching on `status === 401` instead of `UNAUTHENTICATED`;
  - (e) removing `data-require-session` from `index.html`;
  - (f) a JS syntax error;
  - (g) a recovery link in `login.html`.
- Smoke status lines on 8122 (no token, password or hash printed); schema re-applied; port 8122 free; no leftover `php.exe` from this session.
- Manual browser checks listed as pending, with the steps above.

## Validator Checklist

- [ ] Scope: only the files listed; no PHP/API/DB/config change; no logout, menu or dashboard work.
- [ ] Contract holds: storage key and shape, valid-session rule, guard attribute, app root in both modes, `error.code` branching, `UNAUTHENTICATED` redirect, the copy table.
- [ ] No token in URLs, console or DOM attributes; `textContent` only; no external or root-absolute URLs; only vendored W3.CSS / Material Symbols / Source Sans 3.
- [ ] Tests pass with node present (no SKIP); the negative checks fail as stated; `./init.sh` passes on `hm_ui_login`.
- [ ] The smoke used random in-memory passwords only; real passwords and the LLM key were never read or printed; no LLM call; DB back at baseline.
- [ ] Manual 360px checks recorded as pending (not claimed); docs updated; only the `ui-login` entry of `feature_list.json` changed; `PROGRESS.md` append-only.

## Open Questions

- **Node as test tooling** (default taken): `node --check` and the `vm` harness use node only if it is on PATH and SKIP otherwise. Node is never needed to run the app. If the user does not accept node even as optional tooling, drop `frontend_js_test.php`. The JS behaviour is then covered only by the manual steps.
- **Subtitle contrast** (default taken): the header subtitle uses at least 19px/700 white on `primary` to meet AA large-text rules. The alternative is to move it into the white card body in `muted`.
- **`localStorage` vs `sessionStorage`** (default `localStorage`): changing it is a one-line edit in `auth.js` if the hotel shares devices.
