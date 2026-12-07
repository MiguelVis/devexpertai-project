# Feature Implementation Spec: Logout from the side menu

## Source Feature

- `id`: ui-logout
- `area`: ui
- `depends_on`: ui-app-shell, api-logout (both `accepted`)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`

## Goal

Add a "Cerrar sesion" item (with accents in the UI copy: "Cerrar sesión") at the bottom of the side menu of every guarded page. Choosing it revokes the token server side (`POST api/logout`), removes the stored session and sends the user to the login screen, with no confirmation (DESIGN.md "Logout"). Afterwards the back button must never show an app page without logging in again.

## Non-Goals

- No confirmation dialog, no toast, no "logged out" panel on the login screen (it opens clean, no `?session=expired`).
- No change to the API, the schema, the guard or `login.js` / `login.html`.
- No "Online / MCP Activo", role or version footer items from `99-sidebar-menu.png` (DESIGN.md says they are not built).
- No multi-tab broadcast (`storage` event) and no server-side session list; a second tab fails on its next API call with 401 and the existing expired flow.
- No HTTP cache-header work for the static HTML.

## Job Story

When I finish my shift on a shared phone,
I want to log out from the menu,
so I can be sure nobody can open the app with my session, even with the back button.

## Users And Permissions

- Any logged-in technician: sees the item on every guarded page. `login.html` has no shell and no item.

## Acceptance Scenarios

### Scenario 1: Logout happy path
Given a logged-in user on any guarded page (menu open on mobile)
When they press "Cerrar sesión"
Then `POST api/logout` is sent with the bearer token, `hm.session` is removed, and the browser goes to `login.html` (history entry replaced) with no expired notice.

### Scenario 2: Back button after logout
Given the user has just logged out and sits on the login screen
When they press the browser back button (any number of times)
Then no app page stays visible: each guarded page redirects to `login.html` (the `data-require-session` guard, or the `pageshow` guard when the browser restores the page from the back/forward cache).

### Scenario 3: Token is really revoked
Given a token copied before logout
When it is used on any endpoint after logout
Then the API answers 401 (api-logout behaviour; no new server test needed).

### Scenario 4: Server unreachable or already 401
Given the logout request fails (network error, timeout, 401 because the token already expired or was revoked)
When the user presses "Cerrar sesión"
Then the local session is still cleared and the user still lands on the login screen, without an error message and without `?session=expired`.

### Scenario 5: Double press
Given a logout is in flight
When the user presses the item again
Then no second request is sent.

## Repository Research

### Files Inspected

- `public/assets/js/auth.js` — only file touching storage; `HM.api.post` redirects to `login.html?session=expired` on a 401 `UNAUTHENTICATED` (so it must NOT be used for logout), `clearSession`, `redirectToLogin(reason)` uses `location.replace`.
- `public/assets/js/shell.js` — `HM.shell.init(doc)`; header says it never touches storage or the API; wires toggle/close/Escape.
- `public/assets/js/login.js` — redirects to `index.html` when a valid session exists; otherwise renders the form.
- `public/index.html`, `public/work-orders.html` — shell block between `hm-shell:start/end`, byte-identical (checked by tests); only two guarded pages exist.
- `public/assets/css/app.css` — `.hm-sidebar`, `.hm-nav-item` (+ hover/focus-visible/`aria-current`), `.hm-user`.
- `DESIGN.md` (Layout, Side menu, Logout, Brand) — "Cerrar sesión" (`logout` icon) at the bottom of the menu in the danger colour, no confirmation.
- `ARCHITECTURE.md` Frontend (App shell, tests paragraph), `docs/specs/api-logout.md` area via `feature_list.json` (`{"logged_out":true}`, repeat call is 401).
- `tests/ui/app_shell_test.php` (check (d) forbids `Cerrar sesión` and `logout`), `tests/fixtures/ui/shell_harness.js`, `auth_harness.js`, `frontend_static_test.php` (JS source rules: storage only in `auth.js`, no `console.`, no `innerHTML`, no `.status ===` in login.js), `tests/ui/dashboard_test.php`, `work_order_list_test.php` (compare shell block).

### Existing Patterns To Follow

- The token lives only in `auth.js` (storage, Authorization header). Logout logic therefore goes in `auth.js`; `shell.js` only wires the click.
- Branch on error codes, never on HTTP status; no console, no `innerHTML`.
- Shell edits go in every page at once; tests compare blocks byte for byte.

### Current Gaps

- bfcache: `location.replace` plus a head guard does not re-run when a browser restores a page from the back/forward cache, so a stale page could show. Needs a `pageshow` handler.
- Existing tests assert there is no logout in the shell; they must be updated, not silenced.

## Technical Approach

1. `auth.js`: add `HM.auth.logout(options)` returning a Promise. It (a) reads the session via `getSession()` (null: just redirect), (b) `clearSession()` first, so the local logout cannot be blocked, (c) sends `fetch(appUrl('api/logout'), {method:'POST', headers:{Content-Type, Authorization:'Bearer '+token}, body:'{}', cache:'no-store', signal})` directly, with a short timeout (5000 ms), swallowing every outcome (the response body is not used), (d) in `finally` calls `window.location.replace(appUrl('login.html'))` (no reason, so no expired notice). A module flag `loggingOut` makes a second call return the same promise. The token never appears in the DOM, URL, console or any message.
2. `auth.js` `pageshow` guard: `window.addEventListener('pageshow', e => { if (e.persisted && script has data-require-session && readStored().state !== 'valid') requireSession(); })`. It must run only on pages with the guard attribute (so not on `login.html`, which loads `auth.js` without it).
3. Shell markup: after the two nav links in `#hm-sidebar`, add `<div class="hm-sidebar-footer"><button type="button" class="w3-bar-item w3-button hm-nav-item hm-logout" data-action="logout"><span class="material-symbols-outlined" aria-hidden="true">logout</span><span>Cerrar sesión</span></button></div>` identical in `index.html` and `work-orders.html`. A `button` (not a link) because it is an action.
4. `shell.js`: in `init`, wire `[data-action="logout"]` click: `event.preventDefault()`; if `HM.auth.logout` exists, call it (it handles the double press). No storage or API call in `shell.js` itself; update its header comment. `init` still returns `{open, close, isOpen}` unchanged.
5. `app.css`: `.hm-sidebar-footer` pinned at the bottom of the sidebar (`margin-top:auto`, sidebar is already a column or make `.hm-sidebar` flex column if it is not; implementer to confirm in the file), `.hm-logout` text and icon in the danger token, same 44px target, hover tint and `:focus-visible` outline like the other items. Danger text must pass 4.5:1 on the menu background (use the existing danger text token from DESIGN.md Colors). Never `aria-current`.
6. Update the tests (below) and ARCHITECTURE.md.

## Expected File Changes

- `public/assets/js/auth.js` — modify: `HM.auth.logout`, `pageshow` guard, header comment.
- `public/assets/js/shell.js` — modify: wire the logout button; header comment.
- `public/index.html`, `public/work-orders.html` — modify: same logout markup inside the shell block.
- `public/assets/css/app.css` — modify: footer and `.hm-logout` rules.
- `tests/ui/app_shell_test.php` — modify: check (d) stops forbidding `Cerrar sesión` / `logout`; add structure check for the single `button[data-action=logout]` (type=button, label, `logout` icon, inside the nav, after the links); the icon count rule must allow the new icon; keep other forbidden extras.
- `tests/fixtures/ui/auth_harness.js` — modify: `logout` cases (see Verification).
- `tests/fixtures/ui/shell_harness.js` — modify: click on the logout item calls `HM.auth.logout` once.
- `tests/ui/frontend_static_test.php` — modify only if a rule trips (e.g. icons list); keep storage-only-in-auth.js.
- `ARCHITECTURE.md` — modify (Frontend App shell paragraph, tests paragraph, shell.js layout line).
- `DESIGN.md` — modify the "Built by ui-app-shell" bullet that says the item is not in the menu until `ui-logout`.
- `docs/specs/ui-logout.md` — this file. Do not edit `feature_list.json` status beyond the normal implementer evidence flow.

## Visual Design Impact

- UI involved: yes
- Design source: `DESIGN.md` (Layout, Side menu, Logout, Accessibility); Stitch `99-sidebar-menu.png` and desktop exports
- Screens or states affected: side menu on mobile (below 993px) and persistent sidebar on desktop, on both guarded pages; states default, hover, focus-visible, and busy (while the request is in flight, optionally `aria-disabled`; no spinner required)
- New design artifact required: no — the item is already specified in DESIGN.md

## Durable Documentation Impact

- `ARCHITECTURE.md`: update — shell block gains the logout item; `HM.auth.logout` and the `pageshow` guard; tests description.
- `CONSTRAINTS.md`: not needed — existing rules (token only in auth.js, `auth_tokens` writers) already cover it. Implementer should add one line only if it judges "logout must clear the session before the network call" worth keeping.
- `AGENTS.md`: not needed — workflow unchanged.
- Other docs: `DESIGN.md` (the "until ui-logout" sentence); `PROGRESS.md` and `feature_list.json` evidence at the end of the session.

## Implementation Plan

1. Write failing test changes (shell structure, harness cases).
2. Implement `auth.js` logout and `pageshow`.
3. Add markup to both pages, wire `shell.js`, add CSS.
4. Update docs; run the gate; do the manual check.

## Implementation Tasks

- [ ] `auth.js`: `HM.auth.logout()` (clear first, best-effort POST with 5 s abort, always `location.replace(login.html)`, no reason, single flight).
- [ ] `auth.js`: `pageshow` guard limited to guarded pages.
- [ ] Add the logout button inside the shell block of both pages, byte-identical.
- [ ] `shell.js`: click handler calling `HM.auth.logout()`; header comment.
- [ ] `app.css`: footer pinned at the bottom, danger colour, 44px, hover and focus-visible.
- [ ] Update `app_shell_test.php` check (d), add the logout structure check.
- [ ] Extend `auth_harness.js` and `shell_harness.js`.
- [ ] Update `ARCHITECTURE.md` and `DESIGN.md`.

## Verification Plan

- `./init.sh` -> exit 0 (syntax check, all tests; node-based tests run when node is on PATH).
- `php tests/run.php tests/ui/` for the fast loop.
- Harness cases (`auth_harness.js`): logout with a valid session sends exactly one POST to `api/logout` with the bearer header and body `{}`; the stored key is already gone when the fetch starts; redirect target is `login.html` with no query; a rejected fetch, a 401 body, a 500 and an aborted timeout all still clear and redirect; a second call while pending sends no second request; no session means redirect without a request; the token is absent from the URL, console, cookie writes; `pageshow` with `persisted:true` and no session redirects, with a valid session does nothing, and nothing is registered on a page without `data-require-session`.
- Harness case (`shell_harness.js`): click on `[data-action="logout"]` calls `HM.auth.logout` once and does not toggle the menu.
- Manual (drive with `php -S 127.0.0.1:<port> -t public`, database `hm_ui_logout`, `php db/seed.php` with real passwords first; or XAMPP): at 360px open the menu, press "Cerrar sesión": lands on login with no notice; press back repeatedly: always login (check on both `index.html` and `work-orders.html`, and with the bfcache case by going forward then back); at 1200px the item sits at the bottom of the persistent sidebar; keyboard: Tab reaches it, Enter/Space activates; replay the old token (DevTools or a one-off PHP request) -> 401; stop the server and press the item -> still lands on login.
- E2E: there is no browser E2E harness in the repo; the node fake-DOM harnesses above are the persistent coverage, and the back-button/bfcache behaviour is a manual check (a real browser is required).

## Evidence To Capture

- `./init.sh` summary (test count, 0 failures, no unexpected SKIP).
- Harness `OK <n>` counts for auth and shell.
- Manual results per scenario above, with viewport widths and browser name, and the 401 replay status.
- Database used (`hm_ui_logout`); no token values in evidence.

## Validator Checklist

- [ ] Scope: no API, schema, guard, `login.js` or `login.html` change; no confirmation dialog or extra menu items.
- [ ] Item present and byte-identical in the shell block of every guarded page, absent from `login.html`.
- [ ] Session is cleared before the network call; the redirect always happens whatever the response.
- [ ] `logout` does not go through `HM.api.post` (no expired notice on login after logout).
- [ ] Back button after logout never shows app content (manual evidence including bfcache).
- [ ] Token never in the DOM, URL, console or messages; storage still only in `auth.js`.
- [ ] Danger colour meets contrast, 44px target, focus-visible; UI copy in Spanish.
- [ ] Tests updated rather than weakened; `feature_list.json` and `PROGRESS.md` updated correctly.
