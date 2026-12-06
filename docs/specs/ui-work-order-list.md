# Feature Implementation Spec: Work order list with floating AI button

## Source Feature

- `id`: ui-work-order-list
- `area`: ui
- `depends_on`: ui-app-shell (accepted), api-get-work-orders (accepted)
- `status`: not_started at planning time
- `source`: `feature_list.json`

## Goal

`public/work-orders.html` stops being a placeholder. Inside the existing app shell it shows DESIGN.md core screen 3: the title, a count badge, a "Nuevo parte" button, and the work orders from `POST api/get-work-orders` exactly in the order returned (newest first): cards below 993px, a table from 993px. Each row shows id, local date, priority and status tags, location, L1 / L2 / L3, assignee or "Sin asignar", and a "Ver" button. The floating "Nuevo con IA" button is the dashboard's element. Spanish loading, empty and error states. Dates are shown in the user's local time, converted from the API's UTC values.

## Non-Goals

- No Histórico or Editar row buttons, no search, filters, sorting or pagination (user decision 2026-11-27); no sort controls in the table header.
- No detail screen (`ui-work-order-detail`), no manual form (`ui-create-work-order-manual`), no AI Prefill dialog (`ui-ai-prefill`), no toast or "new row highlight" (arrive with the form features).
- No change to the shell block, `auth.js`, `shell.js`, `dashboard.js`, `login.*`, `index.html`, PHP, API, DB, config or `init.sh`.
- No LLM call, library, CDN, `package.json`, build step or runtime need for Node.

## Job Story

When I need to find or review work orders,
I want to see them as a newest-first list with their status, priority, place, type and assignee,
so I can pick one to open, create a new one by hand, or start one with AI.

## Users And Permissions

- Any signed-in technician (no roles). No session: the `auth.js` guard redirects before anything renders. `UNAUTHENTICATED` from the call is handled by `HM.api.post` (session cleared, redirect to `login.html?session=expired`); the page then stays in the loading state, no error panel.

## Decisions (planner; binding unless the user overrides)

- **"Ver" is inert.** `<button type="button" class="hm-row-button" data-action="view-work-order" data-work-order-id="<id>" aria-label="Ver parte #<id>">` with the `visibility` icon: no handler, no `href`, not `disabled`. A link to a placeholder would 404 (no detail page exists), and it is the same pattern as the dashboard's inert FAB. `ui-work-order-detail` must wire it (handler or replacing it with a link, using `data-work-order-id`).
- **"Nuevo parte" is inert**, in the toolbar (`button#hm-new-work-order[data-action="new-manual"]`, `add` icon, primary) and in the empty state (`button#list-empty-new[data-action="new-manual"]`): `type="button"`, no handler. `ui-create-work-order-manual` must wire both (select by `[data-action="new-manual"]`).
- **FAB** is a verbatim copy of the dashboard markup: `<button type="button" id="hm-fab-ai" class="hm-fab" data-action="new-ai"><span class="material-symbols-outlined" aria-hidden="true">auto_awesome</span><span>Nuevo con IA</span></button>`, last element of `main`, inert (no handler, not disabled, not a link); `ui-ai-prefill` wires `#hm-fab-ai` once for both pages. The existing `.hm-fab` CSS is reused unchanged. This must be documented as inert in ARCHITECTURE.md, PROGRESS.md and `feature_list.json`.
- **Title** `h1` "Partes" (DESIGN.md; the menu item stays "Partes de trabajo"), kept as a direct child of `main#hm-content` because `app_shell_test.php` (e) asserts `//main[@id="hm-content"]/h1`. The count badge and "Nuevo parte" sit in a toolbar row right below it (`div.hm-list-toolbar`, flex, space-between), not inside the `h1`.
- **Count badge** (`span#list-count`, pill, text only the number, `aria-label` "<n> partes" via `setAttribute`) = number of items returned; shown only when the list has rows; hidden in the loading, empty and error states.
- **Both layouts are rendered from the same rows**; CSS shows cards below 993px (`display:none` on the table wrapper) and the table from 993px (`display:none` on the card list), so the hidden one is out of the accessibility tree.
- **Date:** `HM.workOrders.formatDate(iso)`: requires `^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$`, `new Date(iso)`, shown as `dd/mm/yyyy HH:mm` from the **local** getters (`getDate`, `getMonth`, `getFullYear`, `getHours`, `getMinutes`, zero padded), no `Intl`, no time-zone name. Anything else (or an invalid date) gives `—`, never an exception.
- **Rows come from `HM.workOrders.parse(data)`**, which returns plain view rows or `null` (error state) unless `work_orders` is an array whose items have: `id` integer >= 1, string `created_at`, `status` / `priority` `{code, name}` strings, `location.name` string, `level1_typology` / `level2_typology` / `level3_typology` `.name` strings, `assignee` `null` or `{first_name, last_names}` strings. Extra keys (`description`, `creator`, ids) are ignored. Nothing is sorted, filtered or recomputed; the order is the API's.
- **Cell content:** Parte `#<id>`; Fecha as above; tags `span.w3-tag.w3-round.hm-tag[data-code]` with the API `name` (tone by code in CSS, DESIGN.md `status` / `priority` tokens, Baja outlined, unknown code neutral border; the name is always text); Ubicación `location.name` (the type name is not shown: rooms are numbers only, `CONTEXT.md`); Tipo `"<L1> / <L2> / <L3>"` (names joined with ` / `); Técnico `first_name + " " + last_names` trimmed, or "Sin asignar" in the danger colour (`hm-unassigned`); card labels "Ubicación", "Tipo", "Técnico" as in DESIGN.md. Table columns in this order: Parte, Fecha, Prioridad, Ubicación, Tipo, Técnico, Estado, Acciones (`th scope="col"`, static in the HTML).
- **Error state** copy: "No se pudieron cargar los datos." + "Reintentar", the same for every cause (`NETWORK_ERROR`, `BAD_RESPONSE`, `INTERNAL_ERROR`, malformed 200...). Branch on `error.code` only; never show `error.message`. Testable by blocking `api/get-work-orders` in DevTools or stopping the server.

## Acceptance Scenarios

### Scenario 1: list matches the API response

Given a valid session and `get-work-orders` returns N >= 1 items
When `work-orders.html` loads
Then the count badge shows N, and one card (below 993px) or one table row (from 993px) per item, in the order returned, shows the cell content above; zero or one L1/L2/L3 name is never omitted; an unassigned order shows "Sin asignar"; API text (including `<img onerror=x>`) appears only as text.

### Scenario 2: layout at 360px and at 1200px

Given 360px: cards, no horizontal scroll, the last card never hidden behind the FAB. Given 1200px: the table with the eight columns, persistent shell unchanged, cards not visible.

### Scenario 3: local time

Given `created_at` `2026-07-01T10:00:00Z` and a browser in Europe/Madrid
Then the date reads `01/07/2026 12:00` (winter `2026-01-15T10:00:00Z` reads `15/01/2026 11:00`); in any other zone the same instant converts to that zone.

### Scenario 4: loading state

Given the request is pending
Then a centred spinner with "Cargando…" (`role="status"`) is shown; the shell, FAB, title and "Nuevo parte" stay visible; no list, empty or error panel.

### Scenario 5: empty state

Given `work_orders` is `[]`
Then a centred card with a muted `assignment` icon, "Todavía no hay partes de trabajo." and a primary "Nuevo parte" button replaces the list; no badge; the FAB stays.

### Scenario 6: error state and retry

Given the request is blocked or resolves with `ok: false` and any code other than `UNAUTHENTICATED`, or `ok: true` with a malformed body
Then a danger panel (`role="alert"`) reads "No se pudieron cargar los datos." with "Reintentar". Pressing it returns to loading and repeats the call once per press (no second request while pending); success shows the list (or the empty state) and removes the panel.

### Scenario 7: Ver, Nuevo parte, FAB are inert

Given any rendered row, the toolbar, the empty state
When "Ver", "Nuevo parte" or "Nuevo con IA" is pressed
Then nothing happens: no API call, no navigation, no dialog. All are focusable buttons with the final look.

### Scenario 8: scope exclusions

Then the page has no Histórico or Editar buttons, search box, filter, sort control, pagination or "Filas por página"; and the menu's "Partes de trabajo" is `aria-current="page"` (existing `shell.js`).

### Scenario 9: session expiry

Given the token expired, when the call returns `UNAUTHENTICATED` (or there is no session), then `HM.api.post` redirects and the page keeps the loading state.

## Repository Research

### Files Inspected

- `public/work-orders.html`: shell block (identical to `index.html`), `data-page="work-orders"`, `main#hm-content` with `h1`, `noscript`, a "próximamente" paragraph (to remove); head loads `auth.js`, stylesheets, `shell.js` defer only.
- `public/index.html`, `public/assets/js/dashboard.js`, `tests/ui/dashboard_test.php`, `tests/fixtures/ui/dashboard_harness.js`, `docs/specs/ui-dashboard.md`: the loading / error / retry pattern, the inert FAB, pure `parse` / `view`, `busy` flag, harness (fake DOM from the real page, scripted `HM.api.post`, spies).
- `public/assets/css/app.css`: tokens, `.hm-state`, `.hm-spinner`, `.hm-panel-danger`, `.hm-retry`, `.hm-fab`, `.hm-button-primary`, `.hm-muted`, `.hm-icon-button` (absolute positioned, login-specific, do not reuse), `body[data-page="dashboard"] .hm-content` bottom padding, the 993px media blocks.
- `tests/ui/app_shell_test.php` (d) forbids `Nuevo parte` in every guarded page, (f) pins the head scripts per page, (e) pins `//main/h1`; `tests/ui/frontend_serving_test.php`, `frontend_js_test.php`, `frontend_static_test.php` (JS source rules scan every `public/assets/js/*.js`).
- `docs/specs/api-get-work-orders.md`, `ARCHITECTURE.md` (API "Work order list", Frontend), `CONSTRAINTS.md`, `DESIGN.md` (core screen 3, Components, States), `CONTEXT.md`, `AGENTS.md`, `PROGRESS.md`, `feature_list.json`.
- Not inspected: Stitch PNGs (`docs/design/stitch/`; not viewed in this session, DESIGN.md text used). `config/config.php` and `config/mysql.cnf` exist in this worktree at planning time (`ls`); not read.

### Contracts that bind this feature

- API item (ARCHITECTURE.md): keys `id`, `created_at` (`YYYY-MM-DDTHH:MM:SSZ`, UTC), `status` / `priority` `{code,name}`, `location {id,name,location_type}`, `level1/2/3_typology {id,name}`, `creator`, `assignee` (`null` or `{id,first_name,last_names}`), `description`; newest first; `{"work_orders":[]}` when empty; body `{}` suffices.
- Shell test contract: shell block byte-identical and first in `<body>`; exactly one `<main>`; `h1` direct child of `main#hm-content`; guarded-page head `auth.js` (no defer) then `shell.js` (defer); no scripts in `<body>`.
- CONSTRAINTS frontend rules: `auth.js` guard in `<head>`, `HM.api.post` only, branch on `error.code`, `textContent` only, relative URLs, no storage / cookie / console, only vendored assets, Node only as optional test tooling.

### Current Gaps

- No list script, markup or CSS. `app_shell_test.php` (d) and (f) need narrow edits (see below). Real-browser rendering cannot be checked in this session.

## Technical Approach

**Markup (`work-orders.html`, outside the shell block).** Head: keep order and add `<script src="assets/js/work-orders.js" defer></script>` after `shell.js`. In `main#hm-content` (ids binding): `h1` "Partes"; the `noscript` panel; `div.hm-list-toolbar` with `span#list-count.hm-count[hidden]` and `button#hm-new-work-order.hm-button-primary` (`add` icon + "Nuevo parte"); `div#list-loading.hm-state[role=status]` (spinner, "Cargando…", visible by default); `div#list-error.w3-panel.hm-panel.hm-panel-danger[role=alert][hidden]` (icon, text, `button#list-retry.hm-retry` "Reintentar"); `div#list-empty.hm-empty[hidden]` (muted `assignment` icon, "Todavía no hay partes de trabajo.", `button#list-empty-new`); `div#list-content[hidden]` holding `ul#list-cards.hm-wo-cards` and `div.hm-wo-table-wrap > table.hm-wo-table` with static `thead` and empty `tbody#list-rows`; then the FAB as last element of `main`. Remove the "próximamente" paragraph. The three "Nuevo parte" / FAB buttons carry no `href`, `disabled` or `onclick`.

**`public/assets/js/work-orders.js`** (classic IIFE extending `window.HM`, DOM wiring only when `#list-content` exists, like `dashboard.js`): `HM.workOrders = { parse, view, formatDate, fullName, tagMeta?, load }`. `view(result)` → `'list'` / `'empty'` (ok, parse not null, zero rows) / `'redirect'` (`error.code === 'UNAUTHENTICATED'`) / `'error'`. `load()`: show loading, `HM.api.post('get-work-orders', {})`, settle by `view()`; `busy` flag; a rejected promise is the error state; runs at load and per retry click. Rendering via `createElement` / `textContent` / `setAttribute` / `classList`, clear with a `removeChild` loop, one function building a card and one building a row from the same view row. Attach **no** click listener except `#list-retry`. Forbidden in the file: `.status ===` (any status comparison), `error.message`, `fetch(`, `setTimeout`, `setInterval`, `Storage`, `XMLHttpRequest`, `.sort(`, `.reverse(`, `.filter(`, `.reduce(`, `'/api`, `http://`, `https://`, `innerHTML` family, and the literal names `Pendiente`, `Asignado`, `En resolución`, `Resuelto`, `Cancelado`, `Alta`, `Media`, `Baja` (names come from the API; "Sin asignar" is allowed).

**CSS (`app.css`, new "Work order list" section; tokens only):** extend the bottom-padding rule to `body[data-page="work-orders"]`; `.hm-list-toolbar`; `.hm-count` pill; `.hm-wo-cards` (list reset, `gap: 12px`) and `.hm-wo-card` (white, 4px radius, `w3-card`-like shadow); card head with `#id` + date left and the tags right; label / value lines (labels 14px 600 `#5f6b7a`); `.hm-tag` per status and priority code with the DESIGN.md pairs (Baja `#fff` / `#282A35` with a `#282A35` border; Media `#FFC107` / `#282A35`; the rest white text; unknown code `#fff` with `#cfd8dc` border and `#282A35` text), selected by `[data-code]`; `.hm-unassigned` `#C62828`; `.hm-row-button` 44px square, `#546E7A` icon, `:focus-visible` outline `#00796B`; `.hm-empty` centred card; table with `border-collapse`, header 14px 700 uppercase `#5f6b7a`, row borders `#cfd8dc`. Default `.hm-wo-table-wrap { display: none }`; a new `@media (min-width: 993px)` block (separate from the shell's, whose first block `app_shell_test` (g) matches) shows the table and hides `.hm-wo-cards`. Check contrast of every pair against DESIGN.md (>= 4.5:1).

**Test edits.** `app_shell_test.php` (d): `Nuevo parte` is forbidden on `index.html` but allowed on `work-orders.html` (keep every other word forbidden everywhere); (f): expected head scripts for `work-orders.html` are `auth.js`, `shell.js`, `work-orders.js` (deferred), `index.html` unchanged; the `h1`, `main` and shell assertions stay. `dashboard_test.php` needs no change.

## Expected File Changes

- `public/work-orders.html`: modify (content and one `<script>`; shell block untouched, byte-identical to `index.html`).
- `public/assets/js/work-orders.js`: create.
- `public/assets/css/app.css`: modify (new section and media block; existing rules intact).
- `tests/ui/work_order_list_test.php`: create (connection-free static checks).
- `tests/fixtures/ui/work_orders_harness.js`: create (node built-ins only, vm, fake DOM from the real `work-orders.html`, stubbed `HM.api.post`).
- `tests/ui/frontend_js_test.php`: modify (run the new harness, `OK <n>` with n >= 50).
- `tests/ui/app_shell_test.php`: modify narrowly ((d) and (f) above).
- `tests/ui/frontend_serving_test.php`: modify (`assets/js/work-orders.js` referenced and served as JS).
- `ARCHITECTURE.md`, `DESIGN.md`, `docs/risks-and-open-questions.md`, `feature_list.json` (this entry only), `PROGRESS.md` (append only this feature's section).

## Visual Design Impact

- UI involved: yes. Source `DESIGN.md` core screen 3, Components (work order card, table, row actions), States (loading, load failure, empty list), `fab-ai`; Stitch `03-work-order-list.png` for the look only (ignore search, filters, sorting, pagination, "Filas por página"). New design artifact: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Layout lists `work-orders.js` and the page's real content (and the new harness under `tests/fixtures/`); Pages no longer says placeholder; a Frontend "Work order list" bullet (ids, `HM.workOrders` helpers, local-time rule, API order, error copy, inert Ver / Nuevo parte / FAB and what each later feature must wire); Verification lists the new tests and harness.
- `DESIGN.md`: update core screen 3 with "Built by `ui-work-order-list`" facts (h1 "Partes", toolbar below it, tag tones, date format, inert buttons).
- `CONSTRAINTS.md`: not needed unless a durable rule appears (a candidate: "dates from the API are UTC and are converted to local time only in the browser display"; add only if the implementer judges it durable). `AGENTS.md`: not needed.
- `docs/risks-and-open-questions.md`: add "Work order list not yet checked in a browser" until the manual steps pass.

## Implementation Plan

1. `app.css` list section, then `work-orders.html`, then `work-orders.js`.
2. `work_orders_harness.js`, `work_order_list_test.php`, narrow edits to the three existing tests; run `php tests/run.php tests/ui/`.
3. Gate, smoke, negative checks, docs, `feature_list.json` evidence, `PROGRESS.md` section.

## Implementation Tasks

- [ ] `work-orders.html` per Technical Approach; head order `auth.js`, stylesheets, `shell.js` defer, `work-orders.js` defer; no "próximamente".
- [ ] `work-orders.js` with `parse`, `view`, `formatDate`, `fullName`, rendering and `load()`; no forbidden APIs.
- [ ] `app.css` list section; contrast check.
- [ ] `tests/ui/work_order_list_test.php` (DOMDocument, local helpers prefixed `wolist_` so it runs alone): (a) shell block of `work-orders.html` equals `index.html`, `data-page="work-orders"`, one `h1` "Partes" that is a direct child of `main`; (b) ids and structure: loading `[role=status]` visible, error `[role=alert][hidden]` with `#list-retry` "Reintentar", empty `[hidden]` text, `#list-content[hidden]` with `ul#list-cards`, table with exactly the eight `th` in order and an empty `tbody#list-rows`, toolbar `#hm-new-work-order` text "Nuevo parte", `#list-empty-new`, `#list-count[hidden]`; (c) inert buttons: every `[data-action="new-manual"]` and `#hm-fab-ai` is a `button[type=button]` with no `href` / `disabled` / `onclick`, no `<a>` inside `main`, the FAB equals the dashboard FAB markup (compare the `DOMDocument::saveHTML($node)` text of both pages after whitespace normalisation) and is the last element of `main`; (d) forbidden in `work-orders.html`: `próximamente`, `Histórico`, `Editar`, `Buscar`, `Filtr`, `Ordenar`, `Filas por página`, `<input`, `<select`, `<form`, `Grand Hotel`; (e) head scripts in order, `work-orders.js` deferred, not loaded by other pages; (f) `work-orders.js` source: needs `get-work-orders`, `HM.api.post`, `'UNAUTHENTICATED'`, `textContent`, `removeChild`, `getHours`, forbids the list above; (g) `app.css`: `.hm-wo-cards`, `.hm-wo-table`, `.hm-tag`, `.hm-row-button`, `.hm-unassigned`, a `min-width: 993px` block that shows the table, all eight tag tones from DESIGN.md, padding rule for `work-orders`.
- [ ] `work_orders_harness.js` (reuse the dashboard harness structure: `parseIds`, `makeElement` with throwing `innerHTML` family, deferred promises, `document.cookie` spy; elements created by `createElement` count their listeners): endpoint `get-work-orders` with `{}`; a realistic multi-item response (assigned, unassigned with `last_names: ""`, each status and priority code, an unknown code) renders the same N cards and N rows in API order, with count text, `#<id>`, tags (`data-code`, name text), location, `L1 / L2 / L3`, assignee text or "Sin asignar" (with `hm-unassigned`), `data-work-order-id`, `aria-label` starting "Ver parte #"; a reversed response keeps the given order; `parse` table (missing key, non-array, item without id / created_at / status name / location name / typology name, non-null assignee without names, string id, id 0, extra keys ok, `[]` ok); `view` table (every error code incl. an unknown one gives `error`, `UNAUTHENTICATED` with status 401 / 403 / 500 gives `redirect`, `[]` gives `empty`); `formatDate` with `process.env.TZ = 'Europe/Madrid'` set before any `Date` use (summer `12:00`, winter `11:00`, midnight rollover `2026-12-31T23:30:00Z` -> `01/01/2027 00:30`; if the probe `new Date(...).getTimezoneOffset()` shows TZ was not honoured, compare with the local getters instead and still pass) and invalid inputs give `—`; states: loading before the promise settles, empty, error panel text exact and never containing `error.message` or the code, retry returns to loading and repeats once, success after failure shows the list and hides the panel, a second click while pending sends no request, redirect keeps loading; markup injection (`<img onerror=x>` in names) only as text; **inert**: after rendering, no Ver button, `[data-action="new-manual"]` or FAB has a listener, and firing `click` on them makes no `HM.api.post` call and no `location.replace`; no storage, cookie, console or direct `fetch`.
- [ ] Narrow edits to `app_shell_test.php`, `frontend_js_test.php` (new harness n >= 50), `frontend_serving_test.php`.
- [ ] Docs, `feature_list.json` (only this entry), `PROGRESS.md` (append only this section).

## Verification Plan

- Database (once): `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf -e "CREATE DATABASE IF NOT EXISTS hm_ui_work_order_list CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"`; confirm `db.name` is `hm_ui_work_order_list` through `App\Config` printing only that value. Never `cat`, `grep`, `head` or `tail` `config/config.php`; never print secrets. If `config/config.php` or `config/mysql.cnf` is missing in the session, the gate passes with live DB tests skipped; record that.
- `php tests/run.php tests/ui/`: all pass; the four harnesses print `OK <n>` (node on PATH: a SKIP is a finding).
- `./init.sh`: exit 0, `== Gate passed ==`; unchanged, non-blocking.
- Smoke (no DB writes, no LLM): `php -S 127.0.0.1:8125 -t public` started from a scratchpad script with array-form `proc_open`, stopped in `finally`: GET `/work-orders.html`, `/assets/js/work-orders.js`, `/index.html` -> 200 with the right types; unauthenticated `POST /api/get-work-orders` `{}` -> 401 `UNAUTHENTICATED`. Port 8125 free afterwards, no leftover `php.exe` of this session.
- Negative checks (temporary, restored sha256-identical; each must FAIL a test): (a) `innerHTML` in `work-orders.js`; (b) `view()` branching on `result.status`; (c) showing `error.message`; (d) one character changed in the `work-orders.html` shell block; (e) `defer` added to the `auth.js` tag; (f) the FAB turned into `<a href="/ai">`; (g) a `.sort(` on the rows; (h) a root-absolute `/api/...` URL; (i) a click handler on a Ver button; (j) UTC getters (`getUTCHours`) in `formatDate`.
- **Manual browser check: PENDING, not done (no browser). Never mark it done.** Steps for the user: seed `hm_ui_work_order_list` (`mysql.exe --defaults-extra-file=config/mysql.cnf hm_ui_work_order_list < db/schema.sql`, then `php db/seed.php` with real passwords in `config/config.php` `seed.technician_passwords`), optionally create several work orders through `POST api/create-work-order` (assigned and unassigned, different priorities); run `php -S 127.0.0.1:8125 -t public`, open `http://127.0.0.1:8125/login.html`, log in, choose "Partes de trabajo".
  1. 360px (DevTools device toolbar): cards, newest first, "Partes" title with the count equal to the `get-work-orders` response length (Network tab), no horizontal scroll, last card reachable above the FAB, each card with `#id`, date, priority and status tags, Ubicación, Tipo (L1 / L2 / L3), Técnico or "Sin asignar" in red.
  2. Dates: compare one with its `created_at` in the response (UTC `Z`); it must read in your local time.
  3. 1200px: the table with Parte, Fecha, Prioridad, Ubicación, Tipo, Técnico, Estado, Acciones in order, persistent menu unchanged, no cards, no search, filters, sort or pagination.
  4. Press "Ver" (card and row), "Nuevo parte" and "Nuevo con IA": nothing happens (inert by design).
  5. Empty state: with a fresh schema (no orders) reload: "Todavía no hay partes de trabajo." card with "Nuevo parte" and the FAB; no badge.
  6. Error state: DevTools Network -> right-click the `get-work-orders` request -> Block request URL (or go Offline), reload: danger panel "No se pudieron cargar los datos." with "Reintentar"; unblock, press it: the list appears and the panel disappears.
  7. Clear `hm.session`, reload: redirect to login. After merge repeat 1, 2 and 6 at `http://localhost/devexpertai/`.
- E2E: no browser E2E harness exists; the vm harness, static checks and the `php -S` serving test stand in for it; the manual steps cover rendering.

## Evidence To Capture

- `php tests/run.php tests/ui/` and `./init.sh` totals and exit codes; the four harness `OK <n>` lines (and the `TZ` probe outcome).
- Negative checks (a)-(j), each with its failing test, restored sha256-identical.
- Smoke lines on 8125, port free, no leftover `php.exe`.
- The manual steps recorded as PENDING in `feature_list.json` evidence and `PROGRESS.md`, plus the one-line decision "Ver, Nuevo parte and the FAB are inert until their features".

## Validator Checklist

- [ ] Scope: only the listed files; shell block, `auth.js`, `shell.js`, `dashboard.js`, `index.html`, PHP / API / DB untouched; no Histórico, Editar, search, filter, sort or pagination.
- [ ] Rows equal the API response in content and order; cards below 993px and table from 993px; dates in local time; Spanish copy with CONTEXT.md terms.
- [ ] Loading, empty and error states match the copy; the error state is reachable by blocking the request.
- [ ] Ver, Nuevo parte and the FAB are inert and documented as such in ARCHITECTURE.md, PROGRESS.md and `feature_list.json`; the FAB markup equals the dashboard's.
- [ ] Frontend rules: guard in `<head>`, `HM.api.post` only, branch on `error.code`, `textContent` only, relative URLs, vendored assets only, no storage / cookie / console.
- [ ] Tests pass with node (no SKIP); negative checks fail as stated; gate passes.
- [ ] No secret read or printed, no LLM call; manual checks recorded as PENDING, not claimed.
- [ ] Only the `ui-work-order-list` entry of `feature_list.json` changed; `PROGRESS.md` append-only.

## Open Questions

- **Inert Ver / Nuevo parte / FAB** (default taken, consistent with the dashboard): the user may prefer links to placeholder pages; a one-line change per button.
- **Title row:** DESIGN.md puts the badge and "Nuevo parte" in the header with the title; the shell test pins `h1` as a direct child of `main`, so they sit in a toolbar row directly below it. Say so if the user wants the `h1` wrapped in a header (needs a one-line change to `app_shell_test.php` (e)).
