# Feature Implementation Spec: Collapsible side menu navigation

## Source Feature

- `id`: ui-app-shell
- `area`: ui
- `depends_on`: ui-login (accepted)
- `status`: not_started at planning time
- `source`: `feature_list.json`

## Goal

Every authenticated page gets the same app shell from `DESIGN.md` Layout: a top bar and a W3.CSS side menu. Below 993px the menu sits behind a toggle and opens over the content. At 993px and wider it stays open on the left. The menu has the teal brand header, the user's initials avatar and full name, and links to the dashboard (`index.html`) and the work order list (`work-orders.html`). Both pages are guarded placeholders until `ui-dashboard` and `ui-work-order-list` fill their content. The shell is plain HTML plus one small script (`shell.js`), so later screens adopt it by copying one marked block. The feature also closes two test gaps the `ui-login` validator found: a status-based redirect in `auth.js` and writes to `document.cookie`.

## Non-Goals

- No logout link, `logout` icon or "Cerrar sesión" text (that is `ui-logout`). No `api-logout` call.
- No dashboard tiles, work order list, floating AI button, "Nuevo parte", dialogs or toast (later `ui-*` features).
- No API call from the shell. No "whoami" endpoint. No PHP, API, DB, config or `init.sh` change.
- No client-side router, templating, PHP includes, JS-built markup, libraries, CDN assets, `package.json` or build step.
- No edit to `auth.js` at all: the gap tests test it as it is (it already branches on `error.code` and writes no cookie).
- Nothing from the Stitch images that DESIGN.md says to ignore: user role, "Online / MCP Activo", version footer, "Grand Hotel".

## Job Story

When I am signed in on my phone or at a desk,
I want one consistent bar and menu on every screen,
so I can always see who is signed in and move between the dashboard and the work order list.

## Users And Permissions

- Signed-in technician (any user; no roles): sees the shell on every page except `login.html`.
- No session: the existing `data-require-session` guard redirects to `login.html` before the shell renders.

## Acceptance Scenarios

### Scenario 1: mobile, menu closed by default and toggles

Given a valid session and a 360px viewport on `index.html`
When the page loads
Then the teal top bar shows the menu toggle (`menu`, `aria-label="Abrir menú"`, `aria-expanded="false"`), `logo-mark.png` with "MaintOps AI" / "Demo Hotel", and a round avatar with the user's initials. The side menu and overlay are hidden.
When the user taps the toggle
Then the menu and a dimming overlay show, `aria-expanded="true"`, and focus moves to the close button (`close`, `aria-label="Cerrar menú"`).
When the user taps the close button, the overlay, or presses Escape
Then the menu and overlay hide, `aria-expanded="false"`, and focus returns to the toggle.

### Scenario 2: links navigate and the active item is marked

Given the menu is open on `index.html`
When the user taps "Partes de trabajo"
Then `work-orders.html` loads (a normal link), the shell is identical, and "Partes de trabajo" has `aria-current="page"`, a left bar in `primaryStrong` and a `primaryTint` background. "Dashboard" brings the user back to `index.html` the same way.

### Scenario 3: desktop, persistent menu

Given a 1200px viewport
When either page loads
Then the side menu is always visible on the left, with no toggle, close button or overlay. The content sits to its right. The top bar is neutral (`#282A35`) and shows the initials avatar and the full name.

### Scenario 4: user identity from the session only

Given `hm.session.user` is `{"first_name":"Juan","last_names":"García Solo"}`
When a shell page loads
Then every `[data-shell-name]` shows "Juan García Solo" and every `[data-shell-initials]` shows "JG", inserted with `textContent`. The data comes from `HM.auth.getSession()`, not from storage and not from the API.

### Scenario 5: guard and serving modes unchanged

Given no, malformed or expired session
When `index.html` or `work-orders.html` opens
Then `auth.js` redirects to `login.html` as in `ui-login`. Under XAMPP (`/devexpertai/`) every link and asset resolves, because all URLs are relative.

### Scenario 6: auth.js test gaps closed

Given `HM.api.post` with auth on
When the response is 401 with a code other than `UNAUTHENTICATED`
Then nothing redirects and the session is kept.
When the code is `UNAUTHENTICATED` with status 403 or 500
Then the session is cleared and the page redirects to `login.html?session=expired`.
In every flow the harness runs, `document.cookie` is never written.

## Repository Research

### Files Inspected

- `public/assets/js/auth.js`: `window.HM` (`appUrl`, `auth.getSession/requireSession/...`, `api.post`). Line 201 branches on `result.error.code === 'UNAUTHENTICATED'`. Line 181 uses `response.status === 200` only to recognise success.
- `public/index.html`, `public/assets/js/home.js`: the guarded placeholder that shows "Sesión iniciada como …".
- `public/login.html`, `public/assets/js/login.js`: success goes to `HM.appUrl('index.html')` (unchanged).
- `public/assets/css/app.css`: tokens, `.hm-icon-button`, `.hm-panel`, `.hm-home`, `.hm-muted`.
- `public/assets/vendor/w3css/w3.css`: `.w3-sidebar` (fixed, `z-index:1`, 200px). `.w3-overlay` (`z-index:2`). Below 993px, `.w3-sidebar.w3-collapse{display:none}` and `.w3-main{margin-left:0!important}`. At 993px and up, `.w3-sidebar.w3-collapse{display:block!important}` and `.w3-hide-large`. `.w3-hide-small` / `.w3-hide-medium` also exist.
- `public/assets/img/brand/logo-mark.png`: 330×313, so 34×32 at 32px tall.
- `tests/ui/frontend_static_test.php` (a)-(f), `tests/ui/frontend_serving_test.php` (expects `home.js` to be referenced), `tests/ui/frontend_js_test.php` (node discovery, SKIP, harness `OK <n>` with n ≥ 100), `tests/fixtures/ui/auth_harness.js` (vm stubs; `document` has no `cookie`), `tests/bootstrap/serving_test.php` (pins `data-app="hotel-maintenance"` and the W3.CSS link on `/`).
- `DESIGN.md` (Layout, Colors, Icons, Brand, Accessibility, Do's), `CONSTRAINTS.md` (frontend rules, lines 38-41, and Node), `ARCHITECTURE.md` Frontend and Verification, `CONTEXT.md`, `docs/specs/ui-login.md`, `PROGRESS.md` (ui-login validator note), `feature_list.json` (ui-* entries).
- Stitch `mobile/99-sidebar-menu.png`, `mobile/02-dashboard.png`, `desktop/03-work-order-list.png`. The desktop sidebar has the brand header and items, and the user sits in the neutral top bar.

### Existing Patterns To Follow

- Classic scripts in an IIFE that extend `window.HM`. Pure functions are exposed for the harness, and DOM wiring runs only when its anchor element exists (`login.js` pattern).
- Static pages directly in `public/`, relative URLs, the four stylesheets plus favicon links, and `auth.js` with `data-require-session` in `<head>` without `defer`.
- Tests are plain PHP returning `array<string, callable>`. Node runs only through `frontend_js_test.php` (array-form `proc_open`) and SKIPs without node.

### Current Gaps

- No shell, no `work-orders.html`, no `aria-current` styling.
- The harness cannot catch `status === 401` branching or cookie writes (validator Low follow-up).

## Technical Approach

**Shell block (HTML, copied verbatim).** Every guarded page holds the same block between the exact comment lines `<!-- hm-shell:start -->` and `<!-- hm-shell:end -->`, as the first content of `<body>`. A test enforces that the block is byte-identical across pages (after `\r\n`→`\n`). Page-specific state lives outside the block: `<body data-page="dashboard|work-orders">`. Structure (class names are binding; minor attribute order is free):

- `<nav id="hm-sidebar" class="w3-sidebar w3-bar-block w3-collapse hm-sidebar" aria-label="Menú principal">`
  - Brand header `.hm-sidebar-brand` (primary `#009688`): `<img src="assets/img/brand/logo-mark.png" width="34" height="32" alt="Demo Hotel">`, "MaintOps AI" (`.hm-brand-name`, 20px/700 white), "Demo Hotel" (`.hm-brand-hotel`, small caps, white, bold), and `<button type="button" class="hm-icon-button w3-hide-large" data-shell-close aria-label="Cerrar menú">` with the `close` icon.
  - User block `.hm-user.w3-hide-large`: `<span class="hm-avatar" data-shell-initials aria-hidden="true"></span>` and `<span data-shell-name></span>`. It is hidden at 993px and up because the desktop top bar shows the user (desktop export).
  - Exactly two links, `class="w3-bar-item w3-button hm-nav-item"`: `<a href="index.html" data-nav="dashboard">` with the `space_dashboard` icon and "Dashboard", and `<a href="work-orders.html" data-nav="work-orders">` with the `assignment` icon and "Partes de trabajo".
- `<div id="hm-overlay" class="w3-overlay w3-hide-large" data-shell-close></div>`
- `<div class="w3-main hm-main">` opens inside the block. It contains `<header class="hm-topbar">` with:
  - `<button type="button" id="hm-menu-toggle" class="hm-topbar-button w3-hide-large" aria-controls="hm-sidebar" aria-expanded="false" aria-label="Abrir menú">` with the `menu` icon;
  - brand `.hm-topbar-brand.w3-hide-large` (same logo and texts);
  - user `.hm-topbar-user`: avatar `[data-shell-initials]` (`aria-hidden="true"`) plus `<span class="w3-hide-small w3-hide-medium" data-shell-name>`.
- After the end marker, each page has its own `<main id="hm-content" class="hm-content">…</main>`, then `</div>` closes `.hm-main`.
- Every icon is `<span class="material-symbols-outlined" aria-hidden="true">name</span>`. Touch targets are at least 44px.

**CSS (`app.css`, new "App shell" section, tokens only).**
- `.hm-sidebar`: width 256px, `z-index: 3`.
- `.hm-main`: `margin-left: 256px`. W3.CSS already zeroes it below 993px.
- `.hm-sidebar.hm-open, .w3-overlay.hm-open { display: block; }`. This rule wins over W3's collapse rule because it has equal specificity and loads later.
- `.hm-topbar`: flex, min-height 56px, sticky top, `z-index: 1`, background `#009688`, white text. In `@media (min-width: 993px)` the background is `#282A35`.
- `.hm-avatar`: 40px circle, `#00796B` background, white 16px/700.
- `.hm-nav-item`: min-height 48px, icon gap, `#282A35` text.
- `.hm-nav-item[aria-current="page"]`: `border-left: 4px solid #00796B`, background `#E0F2F1`, text `#00796B`.
- `:focus-visible` outline `#00796B` on the shell buttons and links. `.hm-content`: padding 16px.
- Remove the `.hm-home` rules if they become unused.
- "MaintOps AI" / "Demo Hotel" on teal count as a logotype (WCAG 1.4.3 exempts brand text). All other text meets the DESIGN.md contrast rules.

**`public/assets/js/shell.js`** (classic, `defer`, IIFE, extends `window.HM`):
- `HM.shell.fullName(first, last)`: trims each part, drops empty ones, joins them with one space. Non-strings count as `''`.
- `HM.shell.initials(first, last)`: the first code point (`Array.from`) of the first word of `first`, plus that of `last`, upper-cased. If one is empty, only the other. If both are empty, `'?'`.
- `HM.shell.init(doc)`: returns `{open, close, isOpen}`.
  - Fills `[data-shell-name]` / `[data-shell-initials]` from `HM.auth.getSession()` with `textContent`. It returns early (no wiring) if the session is `null`.
  - Sets `aria-current="page"` on the `[data-nav]` whose value equals `doc.body.getAttribute('data-page')`, and removes it from the others.
  - Toggle click → open/close. Open adds `hm-open` to `#hm-sidebar` and `#hm-overlay`, sets `aria-expanded="true"` and focuses the first `[data-shell-close]` button. Close removes them, sets `aria-expanded="false"` and focuses the toggle.
  - Every `[data-shell-close]` click → close. Document `keydown` with `key === 'Escape'` while open → close.
- It runs `HM.shell.init(document)` at load only when `document.getElementById('hm-sidebar')` exists.
- Allowed DOM API only: `getElementById`, `querySelectorAll`, `getAttribute` / `setAttribute` / `removeAttribute`, `classList.add/remove/contains`, `addEventListener`, `focus`, `textContent`. It must not use `innerHTML`, storage, cookies, `console`, `fetch` or `HM.api`.

**Pages.** Each guarded page loads, in `<head>` in this order: `auth.js` with `data-require-session` (unchanged), then the four stylesheets and favicons, then `<script src="assets/js/shell.js" defer>`.
- `index.html`: keeps `data-app="hotel-maintenance"` and adds `data-page="dashboard"`. Title "Dashboard · MaintOps AI". Content: `<h1>Dashboard</h1>`, `<noscript>` panel (kept), and the muted line "El dashboard estará disponible próximamente."
- `work-orders.html` (new): `data-app="hotel-maintenance" data-page="work-orders"`. Title "Partes de trabajo · MaintOps AI". Content: `<h1>Partes de trabajo</h1>`, the same `<noscript>`, and "La lista de partes de trabajo estará disponible próximamente."
- Delete `home.js`. The shell now shows the name, and nothing else used it.

**Adopting the shell later** (record in ARCHITECTURE.md): copy the block from `index.html`, set `data-page`, put the content in `main#hm-content`, load `shell.js` with `defer`. A new menu item means editing the block in every page at once; the test fails otherwise.

## Expected File Changes

- `public/index.html`: modify (shell, `data-page`, title, placeholder copy, `shell.js`; drop `home.js`).
- `public/work-orders.html`: create.
- `public/assets/js/shell.js`: create. `public/assets/js/home.js`: delete.
- `public/assets/css/app.css`: modify (App shell section; remove dead `.hm-home` rules).
- `tests/ui/app_shell_test.php`: create (static checks below).
- `tests/fixtures/ui/shell_harness.js`: create (node built-ins only).
- `tests/fixtures/ui/auth_harness.js`: modify (two gap tests and the cookie spy).
- `tests/ui/frontend_js_test.php`: modify (run `shell_harness.js` too, which must print `OK <n>` with n ≥ 30).
- `tests/ui/frontend_static_test.php`: modify. In (f), `cookie` (case-insensitive) is forbidden in every `public/assets/js/*.js`, and the "auth.js, login.js and home.js" messages and the count are updated.
- `tests/ui/frontend_serving_test.php`: modify (also GET `/work-orders.html`; expect `shell.js` instead of `home.js`).
- `auth.js`, `login.js`, `login.html`: no change.
- Docs as listed below.

## Visual Design Impact

- UI involved: yes. Sources: `DESIGN.md` Layout, Colors, Icons, Brand and Accessibility, plus Stitch `mobile/99-sidebar-menu.png`, `mobile/02-dashboard.png` (top bar) and `desktop/0[2-3]-*.png` (persistent sidebar, neutral top bar).
- States: mobile closed, mobile open (overlay, focus moved), desktop persistent, active item, placeholder content.
- New design artifact: no. DESIGN.md Layout gets two clarifications: the sidebar user block is mobile only, and the brand text is a logotype.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Layout gets `work-orders.html`, `shell.js`, `home.js` removed, and the new test and harness files. Frontend gets an "App shell" bullet (block markers, `data-page`, `HM.shell` API, adoption steps). Verification gets the new tests.
- `CONSTRAINTS.md`: update with one rule: every page in `public/` except `login.html` MUST contain the shell block byte-identical between the markers and load `assets/js/shell.js` with `defer`; menu changes are made in all pages at once. Reason: one layout, enforced by `tests/ui/app_shell_test.php`. Also extend the token rule's enforcement note with "no `cookie` in frontend JS".
- `DESIGN.md`: update Layout (the two clarifications above; no logout until `ui-logout`).
- `AGENTS.md`: not needed (no workflow change).
- `docs/risks-and-open-questions.md`: add "App shell not yet checked in a browser" until the manual steps pass.

## Implementation Plan

1. `app.css` shell section, `shell.js`, `index.html`, `work-orders.html`; delete `home.js`.
2. Tests: `app_shell_test.php`, `shell_harness.js`, the auth_harness gaps, updates to the existing ui tests. Run `php tests/run.php tests/ui/`.
3. Database, `./init.sh`, smoke on 8123, negative checks, docs, evidence.

## Implementation Tasks

- [ ] Shell CSS and `shell.js` exactly per Technical Approach.
- [ ] `index.html` and `work-orders.html` with the identical block. `home.js` removed.
- [ ] `tests/ui/app_shell_test.php` (DOMDocument, connection-free):
  - (a) guarded pages = `public/*.html` minus `login.html`, and they include `index.html` and `work-orders.html`;
  - (b) each page has exactly one marker pair, and the blocks are identical;
  - (c) block structure: `#hm-sidebar` classes, overlay classes, toggle attributes, close button, logo `alt`/size, brand texts, exactly two `a[data-nav]` in order with their href, text and icon, two `[data-shell-name]`, two empty `[data-shell-initials]`, and every icon `aria-hidden="true"`;
  - (d) forbidden in any guarded page: `Cerrar sesión`, `logout`, `Nuevo parte`, `Online`, `MCP`, `Versión`, `Supervisor`, `Grand Hotel`;
  - (e) `body[data-page]` equals one `data-nav` (index → dashboard, work-orders → work-orders), and `main#hm-content` sits inside `.w3-main`;
  - (f) `<head>` order: `auth.js` with `data-require-session` (no defer) before `shell.js` with `defer`;
  - (g) `app.css` has `.hm-sidebar`, `.hm-topbar`, `[aria-current="page"]`, `.hm-open` and an `@media (min-width: 993px)` block containing `#282A35`.
- [ ] `shell_harness.js`. It uses a fake DOM (elements with `classList`, attributes, listeners, `focus` tracking, `textContent`, and an `innerHTML` setter that throws) and a `document.cookie` setter spy, and loads `auth.js` then `shell.js` in vm. It checks:
  - the initials and fullName table: `Juan`/`García Solo` → `JG` / `Juan García Solo`; padded, `''` last names → initial only; both empty → `?`; `Ángel`/`Ñúñez` → `ÁÑ`; non-strings;
  - text filled on all targets, and `aria-current` per `data-page` for both pages;
  - open/close via toggle, close button, overlay and Escape (Escape while closed is a no-op); classes, `aria-expanded` and focus;
  - no wiring and no throw with no session, or without `#hm-sidebar`;
  - no storage access from `shell.js` (a storage spy after `auth.js` loaded), no cookie write, no console call.
- [ ] `auth_harness.js`. Add `get cookie(){return ''}` and `set cookie(v){env.cookieWrites++}` to the document stub, and assert `cookieWrites === 0` in `noTokenLeak`. New test: auth on, 401 `FORBIDDEN` and 401 `INVALID_CREDENTIALS` → no redirect, session kept. 403 and 500 `UNAUTHENTICATED` → cleared and expired redirect.
- [ ] Update `frontend_js_test.php`, `frontend_static_test.php` and `frontend_serving_test.php` as listed. Then docs, evidence and the `PROGRESS.md` section.

## Verification Plan

- Database (once, worktree-local): `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf -e "CREATE DATABASE IF NOT EXISTS hm_ui_app_shell CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"`. Confirm `db.name` is `hm_ui_app_shell` with `php -r` through `App\Config`, printing only that value. Never `cat`, `grep`, `head` or `tail` `config/config.php`, and never print secrets.
- `php tests/run.php tests/ui/`: all pass. Node is on PATH on this machine, so a SKIP is a finding. Both harnesses print `OK <n>`.
- `./init.sh`: exit 0, `== Gate passed ==`, live DB tests run on `hm_ui_app_shell`. `init.sh` unchanged and non-blocking.
- Smoke (no DB writes, no LLM): start `[PHP_BINARY, '-S', '127.0.0.1:8123', '-t', 'public']` from a scratchpad script (array form, stopped in `finally`). GET `/`, `/index.html`, `/work-orders.html`, `/login.html` and every referenced asset → 200 with the right types. `/assets/js/home.js` → 404. Afterwards check port 8123 is free and no `php.exe` from this session is left.
- Negative checks (temporary, restored sha256-identical; each must FAIL a test):
  - (a) one character changed inside the block of `work-orders.html`;
  - (b) `data-require-session` removed from `work-orders.html`;
  - (c) a "Cerrar sesión" link in the block of both pages;
  - (d) the root-absolute link `/index.html` in both blocks;
  - (e) `innerHTML` in `shell.js`;
  - (f) `localStorage` in `shell.js`;
  - (g) `shell.js` not updating `aria-expanded`;
  - (h) in `auth.js`, `result.status === 401` replacing the code check;
  - (i) `document.cookie = 'x'` in `auth.js`.
- **Manual browser checks: PENDING, not done this session (no browser). Never mark them done.** Steps for the user:
  - Seed `hm_ui_app_shell`: `mysql.exe --defaults-extra-file=config/mysql.cnf hm_ui_app_shell < db/schema.sql`, then `php db/seed.php` with the user's own passwords.
  - Run `php -S 127.0.0.1:8123 -t public`, open `http://127.0.0.1:8123/` and log in.
  1. At 360px (DevTools device toolbar): teal top bar with toggle, logo, "MaintOps AI" / "Demo Hotel" and the initials (e.g. "JG"). No menu visible, no horizontal scroll.
  2. Tap the toggle: the menu opens over a dim overlay, showing the brand header, initials and full name, "Dashboard" marked active, and "Partes de trabajo". There is no logout.
  3. Close with the X, then with the overlay, then with Escape (keyboard). Each time it closes and focus returns to the toggle.
  4. Open the menu, tap "Partes de trabajo": `work-orders.html` loads with its placeholder and that item active. Tap "Dashboard": back on `index.html`.
  5. At 1200px: the menu is always open on the left with no toggle or X, the top bar is dark with initials and full name, and both links navigate with the active item marked.
  6. Clear `hm.session` and open `/work-orders.html`: it redirects to `login.html`.
  7. After merge: repeat 1, 4 and 5 at `http://localhost/devexpertai/`.
- E2E: the repo has no browser E2E harness. The vm harnesses, the static checks and the `php -S` serving test stand in for it, and the manual steps cover rendering.

## Evidence To Capture

- `php tests/run.php tests/ui/` and `./init.sh` totals and exit codes; both harness `OK <n>` lines.
- Negative checks (a)-(i), each with its failing test, restored sha256-identical.
- Smoke lines on 8123 (status and type per URL, `home.js` 404), port free, no leftover `php.exe`.
- The manual steps listed as PENDING in `feature_list.json` evidence and the `PROGRESS.md` section.

## Validator Checklist

- [ ] Scope: only the listed files. No logout, dashboard or list content, FAB, API or PHP change. `auth.js` byte-identical to `poc-mvp`.
- [ ] The shell block is identical on both pages and matches DESIGN.md Layout at both breakpoints. Copy is Spanish with CONTEXT.md terms ("Partes de trabajo").
- [ ] Frontend rules hold: guard in `<head>`, relative URLs, `textContent` only, no storage, cookie or console in `shell.js`, only vendored W3.CSS / Material Symbols / Source Sans 3.
- [ ] Tests pass with node (no SKIP). Negative checks fail as stated. The gate passes on `hm_ui_app_shell`.
- [ ] No secret read or printed, no LLM call. Manual checks recorded as PENDING, not claimed.
- [ ] Docs updated. Only the `ui-app-shell` entry of `feature_list.json` changed. `PROGRESS.md` append-only.

## Open Questions

- **User block on desktop** (default taken): hidden in the sidebar at 993px and up because the neutral top bar shows the initials and name (desktop exports). Showing it in both places is a one-class change.
- **"Demo Hotel" contrast** (default taken): white small caps on `#009688` treated as a logotype (WCAG exempt). The alternative is a `#00796B` brand header, which departs from DESIGN.md.
- **List page file name** (default taken): `work-orders.html`, which `ui-work-order-list` will fill.

## Implementation Notes (implementer, 2026-12-06)

- Focus outline: menu links use `#00796B`; the toggle (teal top bar) and the close button (teal brand header) use a white outline, because `#00796B` on `#009688` is about 1.4:1 and would be nearly invisible.
- `HM.shell.init(doc)` returns `null` when there is no session or no `#hm-sidebar` (the spec left the early-return value open). `close()` while closed is a no-op and moves no focus.
