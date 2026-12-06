# Feature Implementation Spec: Dashboard home with status and priority counts

## Source Feature

- `id`: ui-dashboard
- `area`: ui
- `depends_on`: ui-app-shell (accepted), api-get-work-orders-summary (accepted)
- `status`: not_started at planning time
- `source`: `feature_list.json`

## Goal

`public/index.html` stops being a placeholder. Inside the existing app shell it shows DESIGN.md core screen 2: a group "Por estado" with one tile per status (count each) and a group "Abiertos por prioridad" with one tile per priority (count of open work orders), filled from `POST api/get-work-orders-summary`, plus the floating "Nuevo con IA" button. Login already lands on `index.html` and the menu's "Dashboard" link already points to it; this feature keeps both working. The page shows a Spanish loading state and a Spanish error state with "Reintentar".

## Non-Goals

- No recent activity list, search, filters, charts, auto-refresh/polling, or tiles that link anywhere (no filter-by-status on the list).
- No AI Prefill dialog or API call from the FAB (`ui-ai-prefill`); no "Nuevo parte" (list feature); no logout (`ui-logout`).
- No change to the shell block, `auth.js`, `shell.js`, `login.*`, `work-orders.html`, PHP, API, DB, config or `init.sh`.
- No libraries, CDN, `package.json`, build step, or runtime need for Node.

## Job Story

When I open the app at the start of a shift,
I want to see at a glance how many work orders are in each status and how many open ones are of each priority,
so I know where the workload is, and I can start a new work order with AI from the same screen.

## Users And Permissions

- Any signed-in technician (no roles). No session: the `auth.js` guard redirects to login before anything renders. A 401 `UNAUTHENTICATED` from the summary call is handled by `HM.api.post` (session cleared, redirect to `login.html?session=expired`); the page then shows no error panel.

## Acceptance Scenarios

### Scenario 1: tiles match the API response

Given a valid session and `get-work-orders-summary` returns `by_status` (5 items) and `open_by_priority` (3 items)
When `index.html` loads
Then under "Por estado" there is one tile per `by_status` item, in the order given, each showing `name` (small uppercase via CSS), a decorative icon at the top right and `count` as a large number; under "Abiertos por prioridad" one tile per `open_by_priority` item in the order given (Alta, Media, Baja). Zeros are shown as `0`. Nothing is sorted, summed or recomputed client-side, and the page shows no tile that the response lacks.

### Scenario 2: layout at 360px and at 1200px

Given 360px: tiles are in a two-column grid, no horizontal scroll, the last tile never hidden behind the FAB.
Given 1200px: the five status tiles share one row and the three priority tiles another; the persistent shell is unchanged.

### Scenario 3: loading state

Given the summary request is pending
Then the content area shows a centred spinner with "Cargando…" (`role="status"`), the shell and FAB stay visible, and no tiles are shown yet. The state is replaced by the tiles on success or by the error state on failure.

### Scenario 4: error state and retry

Given the call resolves with `ok: false` and any `error.code` other than `UNAUTHENTICATED` (e.g. `NETWORK_ERROR`, `BAD_RESPONSE`, `INTERNAL_ERROR`, `INVALID_JSON`), or `ok: true` with a malformed body (a missing group, a non-list, an item without a string `code`, string `name` and integer `count >= 0`)
Then a danger panel (`role="alert"`) reads "No se pudieron cargar los datos." with a secondary "Reintentar" button, with the same copy for every cause (never `error.message`, never the code). Pressing "Reintentar" returns to the loading state and repeats the call once per press; a success then shows the tiles and removes the panel. Pressing it repeatedly while loading sends only one request at a time.

### Scenario 5: floating AI button

Given the dashboard is shown in any state (loading, tiles, error)
Then a bottom-right pill, `auto_awesome` icon plus "Nuevo con IA", 56px high, `primaryStrong` background, white text, is visible. Decision (planner): it is an **inert `<button type="button" id="hm-fab-ai" class="hm-fab" data-action="new-ai">`** with no handler and no `disabled`, so it looks and focuses like the final button and `ui-ai-prefill` only attaches a click handler. It is not a link: no target page exists yet and a dead link would 404. The implementer MUST document "FAB is inert until ui-ai-prefill" in `ARCHITECTURE.md` Frontend, the `PROGRESS.md` section and the `feature_list.json` evidence/notes; `ui-ai-prefill` must wire `#hm-fab-ai` (and `ui-work-order-list` copies the same markup).

### Scenario 6: login lands here and the menu link works

Given a successful login
Then `login.js` (unchanged) goes to `HM.appUrl('index.html')`, which is the dashboard, with "Dashboard" marked `aria-current="page"` (existing `shell.js`, `data-page="dashboard"`). From `work-orders.html`, the menu's "Dashboard" link (`index.html`) returns here. Under XAMPP `/devexpertai/` all URLs resolve (relative only).

### Scenario 7: session expiry during load

Given the token expired server-side
When the summary call returns `UNAUTHENTICATED` (or there is no session)
Then `HM.api.post` redirects; the dashboard keeps the loading state and renders neither tiles nor the error panel.

## Repository Research

### Files Inspected

- `public/index.html`: guarded placeholder with the shell block (lines `hm-shell:start`..`hm-shell:end`), `data-page="dashboard"`, `main#hm-content` with `h1`, `<noscript>` and "próximamente" paragraph; head loads `auth.js` (guard), the four stylesheets, `shell.js` defer.
- `public/assets/js/auth.js`: `HM.api.post(endpoint, body, options)` → `{ok,status,data,error}`; `UNAUTHENTICATED` (also with no session) redirects; `NETWORK_ERROR` / `BAD_RESPONSE` synthetic.
- `public/assets/js/shell.js`, `login.js` (redirect to `index.html`), `public/assets/css/app.css` (shell, panels `.hm-panel-danger`, `[hidden]{display:none!important}`, `.hm-button-primary`, `.hm-content`).
- `public/work-orders.html`: same shell block; stays a placeholder (the FAB is added there by `ui-work-order-list`).
- `docs/specs/api-get-work-orders-summary.md`, `ARCHITECTURE.md` (API "Work order summary", Frontend, Verification), `CONSTRAINTS.md` (frontend rules lines 11, 38-42), `DESIGN.md` (colors, `tileNumber`, `status`/`priority` tokens, Components "Dashboard tile", States, `fab-ai`, core screen 2), `docs/specs/ui-app-shell.md` and `ui-login.md` (contracts), `CONTEXT.md`.
- Tests: `tests/ui/app_shell_test.php`, `frontend_static_test.php`, `frontend_serving_test.php`, `frontend_js_test.php`, `tests/fixtures/ui/shell_harness.js` (fake DOM + vm pattern), `auth_harness.js`.

### Contracts that bind this feature

- **API shape** (verified in the summary spec and ARCHITECTURE): 200 `{"by_status":[{code,name,count}x5],"open_by_priority":[{code,name,count}x3]}`; `by_status` in lifecycle order (PENDING, ASSIGNED, SOLVING, SOLVED, CANCELLED), `open_by_priority` HIGH, MEDIUM, LOW; zeros included; `count` a JSON integer; body `{}` is enough.
- **Shell test contract** (`app_shell_test.php`): the block between the markers is byte-identical on every guarded page and is the first content of `<body>`; do not touch it. `body[data-page]` stays `dashboard`; exactly one `<main id="hm-content">` inside `.w3-main`, with exactly one `<h1>`; guarded pages must not contain `Cerrar sesión`, `logout`, `Nuevo parte`, `Online`, `MCP`, `Versión`, `Supervisor`, `Grand Hotel` (case-insensitive); `<head>` scripts are asserted as exactly `[auth.js, shell.js]` (see test changes below); `//span.material-symbols-outlined` count is 4 over the whole document (test (c); see below).
- **Static test rules** (`frontend_static_test.php`): no `console.`, `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, `token=`, `eval(`, no `cookie` (any case) in any `public/assets/js/*.js`; no storage outside `auth.js`; no `http(s)://`, `googleapis`, `gstatic`, `'/api` in project files.

### Current Gaps

- No dashboard script, tile or FAB CSS, or loading/error markup. `app_shell_test.php` (c) and (f) assume the page has only the shell icons and only two head scripts; they need a narrow update.
- Real-browser rendering cannot be checked in this session.

## Technical Approach

**Markup (`public/index.html`, outside the shell block).** Keep head order: `auth.js` guard (unchanged), favicons and stylesheets, `shell.js` defer, then `<script src="assets/js/dashboard.js" defer></script>`. Replace `main#hm-content` content with (class names binding, minor attribute order free):
- `<h1>Dashboard</h1>` (kept, the only `h1`), the existing `<noscript>` panel.
- `<div id="dashboard-loading" class="hm-state" role="status">` with a CSS spinner (`<span class="hm-spinner" aria-hidden="true">`) and "Cargando…". Visible by default (no JS needed to show it; `<noscript>` covers no-JS).
- `<div id="dashboard-error" class="w3-panel hm-panel hm-panel-danger" role="alert" hidden>` with a `error` icon span, the text "No se pudieron cargar los datos." and `<button type="button" id="dashboard-retry" class="w3-button w3-white w3-border w3-round hm-retry">Reintentar</button>` (secondary button, 44px high).
- `<div id="dashboard-tiles" hidden>` holding two `<section>`s, each `<h2 class="hm-section-title">`: "Por estado" and "Abiertos por prioridad", each followed by an empty `<ul id="tiles-status" class="hm-tiles hm-tiles-status">` / `<ul id="tiles-priority" class="hm-tiles hm-tiles-priority">`.
- The FAB `<button id="hm-fab-ai" ...>` with `<span class="material-symbols-outlined" aria-hidden="true">auto_awesome</span><span>Nuevo con IA</span>`, last child of `main`, so it is always visible. Remove the "próximamente" paragraph.

**`public/assets/js/dashboard.js`** (classic script, IIFE extending `window.HM`, like `login.js`; pure functions exposed for the harness, DOM wiring only when `#dashboard-tiles` exists):
- `HM.dashboard.parse(data)`: returns `{status: [...], priority: [...]}` (copies of `{code,name,count}`, same order) or `null` unless `by_status` and `open_by_priority` are arrays of plain objects with string `code`, string `name`, integer `count >= 0` (`Number.isInteger`). Extra keys ignored; empty arrays are valid (renders empty groups, no special state).
- `HM.dashboard.view(result)`: pure; returns `'tiles'` (ok and parse not null), `'redirect'` (`!ok` and `error.code === 'UNAUTHENTICATED'`), else `'error'`. Branches only on `error.code`, never `status`, never `error.message`.
- `HM.dashboard.tileMeta(code)`: icon name and tone from a fixed client map keyed by **code** (DESIGN.md `status` / `priority` tokens): e.g. PENDING `schedule`, ASSIGNED `person`, SOLVING `build`, SOLVED `check_circle`, CANCELLED `cancel`, HIGH/MEDIUM/LOW `priority_high` / `remove` / `arrow_downward` (implementer may choose other Material Symbols present in the vendored font). An unknown code gets a neutral icon (`label`) and neutral border; never fails and never shows the code.
- Rendering uses `document.createElement`, `textContent`, `setAttribute` (`data-code`), `classList`; each tile is `<li class="hm-tile" data-code="...">` with `.hm-tile-label` (the API `name`), an icon span (`aria-hidden="true"`) and `.hm-tile-count` (`String(count)`). Re-render clears the list with a `removeChild` loop. Never `innerHTML` and the other forbidden APIs.
- `load()`: show loading (hide tiles and error), `HM.api.post('get-work-orders-summary', {})`, then by `view()`: tiles → fill and show tiles; error → show the error panel; redirect → nothing (stay loading). A `busy` flag makes "Reintentar" a no-op while a request is pending. `load()` runs once at load and on every retry click. A rejected promise (not expected from `HM.api.post`) is also the error state. No storage, no cookie, no console, no `fetch` directly, no timers.

**CSS (`app.css`, new "Dashboard" section, DESIGN.md tokens only):**
- `.hm-section-title`: 14px/700 uppercase, `#5f6b7a`-or-neutral (must be >= 4.5:1), margin.
- `.hm-tiles`: `list-style:none; margin:0; padding:0; display:grid; grid-template-columns: repeat(2, 1fr); gap: 12px`. `@media (min-width: 993px)`: `.hm-tiles-status` 5 columns, `.hm-tiles-priority` 3 columns (add to a new block or the existing 993px block; the neutral top bar rule there must stay).
- `.hm-tile`: white, 4px radius, `w3-card`-like light shadow, `border-top: 3px solid` tone, label small uppercase 14px/700 `#282A35`, icon top right, `.hm-tile-count` 32px/700. Tones from DESIGN.md: PENDING `#616161`, ASSIGNED `#1976D2`, SOLVING `#00796B`, SOLVED `#2E7D32`, CANCELLED `#455A64`, HIGH `#C62828`, MEDIUM `#FFC107`, LOW `#282A35` (via `[data-code="..."]`); icons use `#546E7A` or the neutral text colour (never colour alone: the name is always text).
- `.hm-state` (centred spinner and text; spinner is a CSS border animation, `@media (prefers-reduced-motion: reduce)` stops the rotation), `.hm-retry`.
- `.hm-fab`: `position: fixed; right: 16px; bottom: 16px; min-height: 56px; border-radius: 999px; background #00796B; color #fff; display:flex; gap 8px; padding 0 20px; font 16px/600; border:0; box-shadow; z-index: 1` (below the overlay `z-index 2` and sidebar 3 so an open menu covers it); `:focus-visible` outline white with a dark offset ring. `.hm-content` on the dashboard gets bottom padding >= 88px so the FAB never hides the last tile.

**Pages that must not change:** the shell block, `login.html`, `work-orders.html`.

## Expected File Changes

- `public/index.html`: modify (content, `dashboard.js`; shell block untouched, byte-identical to `work-orders.html`).
- `public/assets/js/dashboard.js`: create.
- `public/assets/css/app.css`: modify (Dashboard section; shell rules intact).
- `tests/ui/dashboard_test.php`: create (connection-free static checks).
- `tests/fixtures/ui/dashboard_harness.js`: create (node built-ins only, vm, fake DOM, stubbed `HM.api.post`).
- `tests/ui/frontend_js_test.php`: modify (run `dashboard_harness.js`, `OK <n>` with n >= 40; SKIP without node already covered by the file's SKIP).
- `tests/ui/app_shell_test.php`: modify narrowly: (c) count only the icons inside the shell block (e.g. query under `nav#hm-sidebar`, `header.hm-topbar`), still 4; (f) allow exactly one extra deferred page script after `shell.js` and only on `index.html` (`assets/js/dashboard.js`), keeping every guard/order assertion.
- `tests/ui/frontend_serving_test.php`: modify (expect `dashboard.js` referenced and served 200 `application/javascript`).
- `tests/ui/frontend_static_test.php`: expected to need no change (the JS source rules already scan every `public/assets/js/*.js`); update the file count text only if it breaks.
- `ARCHITECTURE.md`, `PROGRESS.md`, `feature_list.json`, `DESIGN.md` (docs below).

## Visual Design Impact

- UI involved: yes. Source: `DESIGN.md` core screen 2, Components "Dashboard tile", "Floating AI button", States ("Loading", "Load failure", "Empty dashboard: all tiles always shown, 0 where none"), Stitch `mobile/02-dashboard.png` and `desktop/02-dashboard.png` for the tile look only (ignore the four tiles' content, "Histórico de actividad reciente", "Crítica" / "Material" tags, per DESIGN.md).
- States: loading, tiles (360px two columns, 1200px one row per group), error with retry, FAB over every state.
- New design artifact: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Layout lists `dashboard.js` and the page's real content; Frontend gains a "Dashboard" bullet (ids, `HM.dashboard.parse/view/tileMeta`, order from the API, error copy, inert FAB and what `ui-ai-prefill` must wire); Verification lists the new tests and harness.
- `CONSTRAINTS.md`: not needed (existing rules cover it). Add a rule only if the implementer finds a durable one.
- `DESIGN.md`: update core screen 2 with "Built by `ui-dashboard`" facts (tile tones, icons, FAB inert until `ui-ai-prefill`).
- `AGENTS.md`: not needed. `docs/risks-and-open-questions.md`: add "Dashboard not yet checked in a browser" until the manual steps pass.

## Implementation Plan

1. `app.css` Dashboard section, then `index.html` markup, then `dashboard.js`.
2. `dashboard_harness.js` and `dashboard_test.php`; narrow edits to `app_shell_test.php`, `frontend_js_test.php`, `frontend_serving_test.php`; run `php tests/run.php tests/ui/`.
3. Database, `./init.sh`, smoke, negative checks, docs, `feature_list.json` evidence, `PROGRESS.md` section.

## Implementation Tasks

- [ ] `index.html`: shell block untouched; the dashboard markup above; head order `auth.js`, stylesheets, `shell.js` defer, `dashboard.js` defer.
- [ ] `dashboard.js` per Technical Approach; no forbidden APIs.
- [ ] `app.css` Dashboard section with tokens only; check contrast of every text/background pair against DESIGN.md.
- [ ] `tests/ui/dashboard_test.php` (DOMDocument, connection-free): (a) the shell block of `index.html` equals `work-orders.html` (reuse `shell_block`), `data-page="dashboard"`, one `h1` "Dashboard"; (b) ids and structure: `#dashboard-loading[role=status]`, `#dashboard-error[role=alert][hidden]` with `#dashboard-retry` text "Reintentar", `#dashboard-tiles[hidden]` with h2 "Por estado" / "Abiertos por prioridad" and the two `ul`s, FAB `button#hm-fab-ai[type=button]` with icon `auto_awesome` and text "Nuevo con IA", no `href`; (c) forbidden in `index.html`: `próximamente`, `actividad`, `Histórico`, `Crítica`, `Material`, `Nuevo parte`; (d) head scripts in order `auth.js` (guard, no defer), `shell.js` defer, `dashboard.js` defer; (e) `dashboard.js` source: contains `get-work-orders-summary`, `HM.api.post`, `'UNAUTHENTICATED'`, `'NETWORK_ERROR'` not needed; no `.status ===`, `error.message`, `fetch(`, `setTimeout`, `setInterval`, `Storage`, and not the literal status/priority names or `Pendiente`/`Alta` (names come from the API); (f) `app.css` has `.hm-tiles`, `.hm-tile`, `.hm-fab`, `prefers-reduced-motion`, and a `min-width: 993px` block with 5 and 3 column grids and `#282A35`.
- [ ] `dashboard_harness.js`: fake DOM with `createElement`, `appendChild`, `removeChild`/`firstChild`, `textContent`, `hidden`, `classList`, attribute map, listeners, and throwing `innerHTML`/`outerHTML`/`insertAdjacentHTML` and a `document.cookie` write spy; loads `auth.js` then `dashboard.js` in vm; stubs `HM.api.post` (records endpoint/body, returns scripted results). Checks: endpoint `get-work-orders-summary` with `{}`; the exact real-shape response renders 5 + 3 tiles in the given order with name text, count text (incl. `0`) and `data-code`; a reversed/shuffled response keeps the given order; `parse` table (missing group, non-array, string count, `-1`, `1.5`, `null` item, missing code/name, extra keys ok, empty arrays ok); `view` table (ok malformed → error, each of `NETWORK_ERROR`, `BAD_RESPONSE`, `INTERNAL_ERROR`, `INVALID_JSON`, an unknown code → error; `UNAUTHENTICATED` with status 401, 403 and 500 → redirect, so code not status decides); error panel text exact and never contains `error.message` or the code; loading shown before the promise resolves; retry returns to loading, repeats the call once, success after failure shows tiles and hides the panel; a second click while pending sends no second request; an API-provided `name` such as `<img onerror=x>` appears only as text; unknown code gets the neutral tile; no storage, cookie, console or direct fetch use.
- [ ] Narrow edits to `app_shell_test.php`, `frontend_js_test.php` (new harness, `OK <n>` n >= 40), `frontend_serving_test.php`.
- [ ] Docs, `feature_list.json` (only this entry), `PROGRESS.md` (append only this feature's section).

## Verification Plan

- Database (once): `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf -e "CREATE DATABASE IF NOT EXISTS hm_ui_dashboard CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"`. Confirm `db.name` is `hm_ui_dashboard` through `App\Config` printing only that value. Never `cat`, `grep`, `head` or `tail` `config/config.php`; never print secrets.
- `php tests/run.php tests/ui/`: all pass; both harnesses and the new one print `OK <n>`. Node is on this machine's PATH, so a SKIP is a finding.
- `./init.sh`: exit 0, `== Gate passed ==`, live DB tests on `hm_ui_dashboard`. Non-blocking; `init.sh` unchanged.
- Smoke (no DB writes, no LLM): start `[PHP_BINARY, '-S', '127.0.0.1:8124', '-t', 'public']` from a scratchpad script (array-form `proc_open`, stopped in `finally`); GET `/`, `/index.html`, `/assets/js/dashboard.js`, `/work-orders.html` → 200 with the right types; an unauthenticated `POST /api/get-work-orders-summary` with `{}` → 401 `UNAUTHENTICATED`. Afterwards port 8124 is free and no `php.exe` of this session remains.
- Negative checks (temporary, restored sha256-identical; each must FAIL a test): (a) `innerHTML` in `dashboard.js`; (b) `view()` branching on `result.status`; (c) `dashboard.js` showing `error.message`; (d) removing the shell block marker or changing one character in the `index.html` block; (e) a `defer` added to the `auth.js` tag; (f) FAB made an `<a href="/ai">`; (g) sorting the tiles in `dashboard.js`; (h) a root-absolute `/api/...` URL in `dashboard.js`.
- **Manual browser check: PENDING, not done this session (no browser). Never mark it done.** Steps for the user:
  - Seed `hm_ui_dashboard`: `mysql.exe --defaults-extra-file=config/mysql.cnf hm_ui_dashboard < db/schema.sql`, then `php db/seed.php` (real technician passwords in `config/config.php` `seed.technician_passwords`). Optionally create a few work orders so counts are non-zero.
  - Run `php -S 127.0.0.1:8124 -t public`, open `http://127.0.0.1:8124/login.html` at 360px (DevTools device toolbar).
  1. Log in: you land on the dashboard ("Dashboard" active in the menu, name in the bar), after a brief "Cargando…".
  2. Compare the tiles with the API: DevTools Network → `get-work-orders-summary` response. Five status tiles (Pendiente, Asignado, En resolución, Resuelto, Cancelado) and three priority tiles (Alta, Media, Baja) show exactly its counts and order; zeros appear as 0; no recent activity list; two columns, no horizontal scroll, last tile reachable above the FAB.
  3. The "Nuevo con IA" pill is bottom-right with the sparkle icon; tapping it does nothing yet (inert by design until `ui-ai-prefill`); it is hidden behind the open menu.
  4. Open the menu, "Partes de trabajo", then "Dashboard": back here with the tiles loaded.
  5. DevTools Network → Offline (or stop the server), reload: danger panel "No se pudieron cargar los datos." and "Reintentar"; back online, tap it: tiles appear and the panel disappears.
  6. At 1200px: five status tiles in one row, three priority tiles in another, persistent menu unchanged.
  7. Clear `hm.session`, reload: redirect to login. After merge repeat 1, 2 and 4 at `http://localhost/devexpertai/`.
- E2E: no browser E2E harness exists; the vm harness, static checks and the `php -S` serving test stand in for it, and the manual steps cover rendering.

## Evidence To Capture

- `php tests/run.php tests/ui/` and `./init.sh` totals and exit codes; the three harness `OK <n>` lines.
- Negative checks (a)-(h), each with its failing test, restored sha256-identical.
- Smoke lines on 8124, port free, no leftover `php.exe`.
- The manual steps recorded as PENDING in `feature_list.json` evidence and the `PROGRESS.md` section, plus the one-line FAB decision (inert).

## Validator Checklist

- [ ] Scope: only the listed files; shell block, `auth.js`, `shell.js`, PHP/API/DB untouched; no recent activity list, no tile links, no FAB behavior.
- [ ] Tiles equal the API response in content and order; error and loading states match the copy above; Spanish with CONTEXT.md terms (names come from the API).
- [ ] Frontend rules: guard in `<head>`, `HM.api.post` only, branch on `error.code`, `textContent` only, relative URLs, only vendored assets, no storage, cookie or console.
- [ ] The inert FAB is documented as such in ARCHITECTURE.md, PROGRESS.md and `feature_list.json`.
- [ ] Tests pass with node (no SKIP); negative checks fail as stated; the gate passes on `hm_ui_dashboard`.
- [ ] No secret read or printed, no LLM call; manual checks recorded as PENDING, not claimed.
- [ ] Only the `ui-dashboard` entry of `feature_list.json` changed; `PROGRESS.md` append-only.

## Open Questions

- **FAB behavior** (default taken): inert button, not a placeholder link (see Scenario 5). The user may prefer a link or a disabled look; it is a one-line change.
- **Tile icons** (default taken): per-code client map with a neutral fallback; the Stitch icons are illustrative only.
