# Feature Implementation Spec: Work order detail with status history

## Source Feature

- `id`: ui-work-order-detail
- `area`: ui
- `depends_on`: `ui-work-order-list` (accepted), `api-get-work-order` (accepted)
- `status`: not_started at planning time
- `source`: `feature_list.json`
- Worktree: branch `feature/ui-work-order-detail` (base `poc-mvp`), database `hm_ui_work_order_detail`, manual dev server port **8126**.

> **2026-12-09: the detail is now a dialog, not a page. See "Change 2026-12-09" at the end; where it conflicts with the text below, the change wins.** Parts marked SUPERSEDED (page `work-order.html`, `work-order-detail.js` page wiring, `?id=` URL, back link, Key Decisions 1, 2, 3 and 6, Scenarios 1 and 5 page parts, the page tests and the first Validator item) no longer apply. Everything about the history component, the Histórico dialog, the list buttons and the error/state rules still holds.

## Goal

The list's per-row "Ver" button opens a read-only detail page of one work order: every field, the full description and the status history. A new compact "Histórico" row button on the list opens the same status history in a dialog. Both use one shared status history component. Frontend only: the API (`get-work-order`) already exists.

## Non-Goals

- "Editar" button or any edit/status change (`ui-edit-work-order`). The detail has no Editar button and no status control. That feature adds Editar to the detail and to the list rows (hidden for closed orders) and may reuse the `hm-wo-actions` / card-foot containers built here.
- Floating AI button on the detail (DESIGN.md: not on the detail screen or inside dialogs).
- API, DB, PHP, `src/`, `CONSTRAINTS.md` rules. Search, filters, sorting, pagination. Per-entry notes, roles or priority changes in the history (only timestamp, status, user).
- Live refresh of an open detail or dialog.

## Job Story

When I see an order in the list,
I want to open its full detail or just its status history,
so I can check what it says and who moved it through which status, without leaving my place in the list for a quick history look.

## Users And Permissions

Any technician with a session (one role). Guarded by `auth.js`; an expired session leads to login via `HM.api.post` (`UNAUTHENTICATED`).

## Key Decisions

1. **SUPERSEDED. Detail is its own page `public/work-order.html?id=<id>`, not a dialog.** DESIGN.md calls screen 4 a "screen" (read-only content longer than a form, "no FAB here", "Editar button opens form 6" later) and lists dialogs only for 5a, 5b, 6 and the history; screen 4 is never listed as a dialog. A page also gives a deep-linkable, reloadable URL and keeps the browser back button working. The history stays a dialog (DESIGN.md lists it). Relative URLs work in both serving modes.
2. **SUPERSEDED (Ver now opens a dialog; no navigation, no back link). "Ver" stays a `<button>`** (existing tests forbid links in the list `main`); a click handler calls `location.assign(HM.appUrl('work-order.html?id=' + id))`. Back: a static link `a.hm-back` "Volver a la lista" (`arrow_back`, `href="work-orders.html"`) at the top of the detail, plus the browser back button. The id in the query string is not a secret.
3. **SUPERSEDED (no page). Page shell:** `body data-page="work-orders"` (the detail belongs to the "Partes de trabajo" menu item, so `shell.js` marks it `aria-current` with no change to `shell.js`; the existing 96px bottom padding for that data-page is harmless). Shell block byte-identical to the other pages. `auth.js` guard in `<head>`, no FAB, no `new-ai` or `new-manual` buttons.
4. **No duplicated date parsing:** the detail page and the history component call `HM.workOrders.formatDate` / `HM.workOrders.fullName`. `work-orders.js` only wires the DOM when `#list-content` exists (an existing harness test pins this), so the detail page loads it just for the helpers. `status-history.js` reads `HM.workOrders` lazily at call time (never at load), so script order does not matter.
5. **History order: newest first in both layouts** (DESIGN.md for cards; the Stitch desktop export is a newest-first table too). The API returns oldest first, so the component makes one reversed copy (`slice().reverse()`) inside `status-history.js` only (`work-orders.js` still bans `.sort(` / `.reverse(`).
6. **SUPERSEDED (the id comes from a `data-work-order-id` the list already validated; `open` rejects a non-integer id). Client-side id check:** the query `id` must match `^[1-9]\d*$` and be a safe integer; otherwise the not-found state is shown with no request. So a 422 is never expected; if one arrives it is the generic error (branch on `error.code`, never the HTTP status).
7. **Errors:** `UNAUTHENTICATED` -> stay loading (redirect in progress). `WORK_ORDER_NOT_FOUND` -> fixed not-found copy. Everything else (including `VALIDATION_ERROR`, `NETWORK_ERROR`, `BAD_RESPONSE`, a router `NOT_FOUND`, a malformed body, a rejected promise) -> one fixed message with "Reintentar". `error.message` is never shown.

## Acceptance Scenarios

### Scenario 1: open the detail from the list (SUPERSEDED, see Change 2026-12-09)
Given the list with orders at 360px (cards) or 1200px (table)
When I press "Ver" of order #12
Then the browser goes to `work-order.html?id=12`, shows the centred spinner "Cargando…", then the detail; "Volver a la lista" and the back button return to the list.

### Scenario 2: detail content
Given a loaded order
Then I see, read-only: `#<id>`, created date (`dd/mm/yyyy HH:mm`, local time), the status tag; then in 5b order Tipología 1, Tipología 2, Tipología 3, Ubicación, Prioridad (priority tag), Técnico ("Sin asignar" in the danger colour when null), then Creado por (full name), then Descripción in full (line breaks and spaces preserved, long words wrap, text only), then "Histórico de cambios". Every value equals the `get-work-order` response; no Editar button, no FAB, no form controls.

### Scenario 3: history on the detail
Then the history shows one entry per `status_history` item, newest first. At <993px: cards with a left border in the status colour, the status tag, date and time, the user's full name. At >=993px: a table Fecha, Estado, Usuario. An empty `status_history` shows "Este parte no tiene cambios de estado registrados." instead.

### Scenario 4: Histórico dialog from the list
Given the list
When I press the history icon button of order #12
Then a dialog opens (primary header with `history` icon and the uppercase title "Histórico de cambios - #12", close button, light footer "Cerrar"), shows "Cargando…" while `get-work-order` runs, then the same history as the detail (same component and order). Focus moves into the dialog on open. Escape, the close button, "Cerrar" and an overlay click close it and focus returns to the pressed button.

### Scenario 5: failures
- Unknown id (404 `WORK_ORDER_NOT_FOUND`): detail shows "No se encontró el parte de trabajo." plus the back link; the dialog shows the same sentence.
- Network error, 5xx, malformed body: "No se pudieron cargar los datos." with "Reintentar"; pressing it repeats exactly one request and recovers.
- Missing or malformed `?id=`: the not-found message, no request.
- Expired session: stays loading while `HM.api.post` redirects to login.

### Scenario 6: one request at a time
Repeated "Reintentar" presses or a second "Histórico" click while a request is pending send no extra request. Closing the dialog while loading discards the late answer.

## Repository Research

### Files Inspected

- `AGENTS.md`, `CONSTRAINTS.md`, `PROGRESS.md` (first 234 lines), `ARCHITECTURE.md` (layout, Frontend section), `DESIGN.md` (read in full), `docs/specs/api-get-work-order.md`, `feature_list.json` (entries `ui-work-order-list`, `ui-work-order-detail`, `ui-edit-work-order`), Stitch `docs/design/stitch/desktop/04-work-order-detail.png` (the mobile PNG was not opened).
- `public/work-orders.html`, `public/assets/js/work-orders.js` (full), `public/assets/js/work-order-form.js` (header, helpers, dialog skeleton and close wiring), `public/assets/js/ai-prefill.js` (dialog class names only), `public/assets/css/app.css` (section headings and selected rules only).
- Tests: `tests/ui/work_order_list_test.php` (full), `tests/ui/frontend_js_test.php`, `tests/ui/frontend_serving_test.php`, `tests/ui/app_shell_test.php` (lines 225-300), `tests/fixtures/ui/work_orders_harness.js` (test titles and lines 535-570). Grepped `tests/` for `view-work-order`, `Histórico`, `Editar`, `inert`.
- Not inspected: `shell.js`, `auth.js` bodies, `app.css` in full, the form/ai-prefill harness internals and `work_order_form_test.php`/`ai_prefill_test.php` beyond the grep lines. The implementer must read `work_orders_harness.js` (fake DOM, `makeEnv`) before extending it.

### Existing Patterns To Follow

- Dialog skeleton: `div.w3-modal.hm-wof-modal` > `div.w3-modal-content.w3-card-4.hm-wof-dialog` (`role="dialog"`, `aria-modal`, `aria-labelledby`) with `.hm-wof-header` (icon, `h2.hm-wof-title`, `button.hm-wof-close`), `.hm-wof-body`, `.hm-wof-footer`, built with `createElement` / `textContent` on first use, `modal.style.display = 'block'`, Escape on the modal's `keydown`, overlay click when `event.target === modal`, `focusNode(trigger)` on close. Mirror `ai-prefill.js` (reuses these classes; add `hm-sh-*` modifiers).
- Tags: `span.w3-tag.w3-round.hm-tag[data-code]` with the API `name`; CSS tones already exist per code (`.hm-tag[data-code=...]`).
- States: `.hm-state[role=status]` + `.hm-spinner`, danger panel `.w3-panel.hm-panel.hm-panel-danger[role=alert]` with `.hm-retry` button, `busy` flag against double requests, `Promise.resolve(pending)` plus a throw guard around `HM.api.post`.
- Pure helpers exposed on `window.HM.*` for the node harness; DOM wiring only when the page markup exists.

### Current Gaps

- Detail page, history component, Histórico button, "Ver" wiring: all missing. Four existing tests pin the old state (see Tests to adjust).
- No manual browser check possible in the implementer session (pending, see Verification).

## Technical Approach

### Files and interfaces

**`public/assets/js/status-history.js`** (new, classic, `defer`, namespace `HM.statusHistory`):
- `parse(list)` -> array of `{changedAt, status: {code, name}, user}` in the given order (`user` = `HM.workOrders.fullName`) or `null` unless `list` is an array and every item has string `changed_at`, `status` with string `code` and `name`, and `user` with string `first_name` and `last_names`. An empty array is valid (`[]`).
- `newestFirst(entries)` -> reversed copy, input untouched.
- `parseWorkOrder(data)` -> `{id, history}` or `null` unless `data.work_order` is an object with integer `id >= 1` and a parsable `status_history` (used by the dialog; the detail page has its own fuller parse that reuses `parse`).
- `view(result)` -> `'history'` | `'notfound'` | `'redirect'` | `'error'`. Branches on `error.code` only (`'UNAUTHENTICATED'`, `'WORK_ORDER_NOT_FOUND'`); `ok` with an unparsable body is `'error'`. The detail page's view uses the same code rules.
- `tag(info)` -> the tag span (same recipe as `work-orders.js`: `w3-tag w3-round hm-tag`, `data-code`, text = name). Exported so the detail page does not copy it.
- `render(container, entries)` -> clears the container and appends `ul.hm-sh-cards` (one `li.hm-sh-card[data-code]` per entry: status tag, date `span`, user `span`) and `div.hm-sh-table-wrap > table.hm-sh-table` (`th scope="col"` Fecha, Estado, Usuario; one `tr` per entry), both from `newestFirst(entries)`; an empty list renders only the `p.hm-sh-empty` text. Dates through `HM.workOrders.formatDate(entry.changedAt)`.
- `open({workOrderId, trigger})` -> `{close()}` or `null` (already open, or `workOrderId` not an integer >= 1). Builds the dialog described under Visual Design Impact. Calls `HM.api.post('get-work-order', {id: workOrderId})` once on open and once per "Reintentar" (a `busy` flag drops presses); a request token ignores answers after close. Body states in the dialog: loading, error with retry, not found, empty, history. `redirect`: stay loading. Escape / close button / "Cerrar" / overlay close it; focus goes to the close button on open and back to `trigger` on close only when `trigger` is still in the document.

**`public/assets/js/work-order-detail.js`** (SUPERSEDED as a page script; the file stays but becomes the dialog module, see Change 2026-12-09. Original page text follows; `parse`/`view` still hold, `parseId` and the page wiring go) (new, classic, `defer`, namespace `HM.workOrderDetail`):
- `parseId(search)` -> integer or `null` from `location.search` (`^\?id=([1-9]\d*)$`-style, safe integer; any other query is `null`).
- `parse(data)` -> view model or `null`: reuse the field checks of the list `row()` (ids, `{code,name}` for status/priority, `name` for location and L1/L2/L3, assignee `null` or names) plus `creator` names, `description` string (kept verbatim, no trim) and `status_history` via `HM.statusHistory.parse`. Output: `{id, createdAt, status, priority, location, level1, level2, level3, assignee (string|null), creator, description, history}`.
- `view(result)` -> `'detail' | 'notfound' | 'redirect' | 'error'`.
- DOM wiring only when `#detail-content` exists: reads `?id=`, shows loading, posts `get-work-order` once at load and once per "Reintentar" (`busy` flag), fills the static elements with `textContent`, calls `HM.statusHistory.render(#detail-history, history)`. The description goes in one element with `white-space: pre-wrap`, never split or truncated.
- Navigation to a different order is not needed (no prev/next).

**`public/work-order.html`** (SUPERSEDED: the file is deleted; its field order and labels move into the dialog): copy the shell block verbatim from `index.html` (between the exact markers), `<body data-app="hotel-maintenance" data-page="work-orders">`, `<head>` as in `work-orders.html` with scripts in this order: `assets/js/auth.js` (`data-require-session`, no defer), then `defer`: `shell.js`, `work-orders.js`, `status-history.js`, `work-order-detail.js`. `main#hm-content.hm-content` holds, in order: `h1` "Detalle del parte" (direct child, the only `h1`), `noscript` panel, `a.hm-back[href="work-orders.html"]`, `#detail-loading` (`role="status"`, spinner, "Cargando…", visible), `#detail-error` (`role="alert"`, hidden, "No se pudieron cargar los datos." + `#detail-retry` "Reintentar"), `#detail-notfound` (hidden, `role="alert"`, "No se encontró el parte de trabajo."), `#detail-content` (hidden) with the header (`#detail-id`, `#detail-date`, `#detail-status`) and `dl.hm-detail-fields` rows (`dt` label / `dd` value, ids `detail-level1`, `detail-level2`, `detail-level3`, `detail-location`, `detail-priority`, `detail-assignee`, `detail-creator`, `detail-description`) and a `section` "Histórico de cambios" (small uppercase title) with `#detail-history`. Only the `a.hm-back` link may be an `<a>` in `main`. No FAB, no form controls, no "Editar".

**`public/assets/js/work-orders.js`** (modify, narrow):
- Add the history button next to "Ver": `button.hm-row-button[type=button][data-action="view-history"][data-work-order-id]`, `aria-label` "Histórico del parte #<id>", icon `history` (`aria-hidden`), appended after the Ver button in both the card foot and the table's actions cell.
- One delegated `click` listener on `#list-content` (the static container; created buttons keep zero listeners): `event.target.closest('button[data-action]')`; `view-work-order` -> `window.location.assign(HM.appUrl('work-order.html?id=' + id))`; `view-history` -> `HM.statusHistory.open({workOrderId: id, trigger: button})` when `HM.statusHistory` exists. The id is read with the same positive-integer rule as the rest (ignore a malformed attribute).
- Update the file header comment (Ver is no longer inert; FAB wiring statement stays). Keep `.sort(` / `.reverse(` / `getHours` and every other banned/required string rule satisfied.
- `HM.workOrders.formatDate` / `fullName` stay exactly where they are.

**`public/work-orders.html`** (modify): add `<script src="assets/js/status-history.js" defer></script>` after `work-order-form.js` and before `work-orders.js` (order: auth, shell, work-order-form, status-history, work-orders, ai-prefill). No other markup change: "Histórico" must not appear in the HTML (the button text is built by JS).

**`public/assets/css/app.css`** (modify): new section "Work order detail and status history (DESIGN.md core screen 4; feature ui-work-order-detail)" with `.hm-back`, `.hm-detail-*` (card, header, `dl` one column below 993px and two columns from 993px, `.hm-detail-description {white-space: pre-wrap; overflow-wrap: anywhere}`, detail width at most about 720px), `.hm-sh-cards` / `.hm-sh-card` (3px... left border 4px in the status colour via `[data-code="..."]` using the same hex values as `.hm-tag`, neutral `border` colour for an unknown code), `.hm-sh-table-wrap` / `.hm-sh-table` (hidden by default, shown with the cards hidden in one `@media (min-width: 993px)` block), `.hm-sh-empty`, and the dialog body (`.hm-sh-dialog` width up to about 720px, scrollable body). Also make `.hm-wo-card-foot` and `td.hm-wo-actions` lay out two 44px buttons side by side with a gap. All text pairings AA; focus-visible on the new buttons as on `.hm-row-button`. Visible focus for the dialog close.

### Dialog details (history)

`role="dialog"`, `aria-modal="true"`, `aria-labelledby` the title. Header: `history` icon + `h2` text "Histórico de cambios - #<id>" shown uppercase by CSS, close button `aria-label="Cerrar"`; body hosts the states; footer: one secondary "Cerrar" button. No discard confirmation (read-only). Only one history dialog at a time (second `open` returns `null`). No toast, no storage, no console.

## Expected File Changes

- `public/work-order.html` (new), `public/assets/js/status-history.js` (new), `public/assets/js/work-order-detail.js` (new).
- `public/work-orders.html`, `public/assets/js/work-orders.js`, `public/assets/css/app.css` (modify).
- `tests/ui/work_order_detail_test.php` (new static), `tests/fixtures/ui/status_history_harness.js` and `tests/fixtures/ui/work_order_detail_harness.js` (new), `tests/ui/frontend_js_test.php` (two harness tests), `tests/ui/frontend_serving_test.php`, `tests/ui/app_shell_test.php` (new page), `tests/ui/work_order_list_test.php`, `tests/ui/ai_prefill_test.php`, `tests/ui/work_order_form_test.php`, `tests/fixtures/ui/work_orders_harness.js` (narrow edits below).
- `ARCHITECTURE.md`, `DESIGN.md`, `feature_list.json`, `PROGRESS.md`, this spec's Implementation Notes.

### Tests to adjust (narrow, never weaken)

- `work_order_list_test.php` (d): the forbidden-word list loses `Histórico` only (keep `Editar`, `Buscar`, ...); `Histórico` must still not appear in `work-orders.html` (add a separate assertion that the HTML has no `data-action="view-history"`, i.e. buttons are JS-built). (e): the head order gains `status-history.js`, all deferred. (f): `addEventListener` count 2 -> 3 (Reintentar, new-manual, the delegated row-action click); keep the `[data-action="new-manual"]` assertion and add the two new `data-action` strings; the comment in (c) "inert buttons" keeps applying to Nuevo parte and the FAB.
- `ai_prefill_test.php` (c) head order for `work-orders.html` and (e) listener count 3; `work_order_form_test.php` (d) head order and (e) count 3 plus the "Ver stays unwired" wording (the test title and any `'Ver'` assertion now say Ver is wired by the delegated listener; the FAB must still be unwired in `work-orders.js`).
- `app_shell_test.php` (e) `$expected` gains `'work-order.html' => 'work-orders'`; (f) `$pageScripts` gains `'work-order.html' => ['assets/js/work-orders.js', 'assets/js/status-history.js', 'assets/js/work-order-detail.js']`; (d) forbidden words stay forbidden for the new page ("Nuevo parte" included).
- `work_orders_harness.js` test "Ver and the FAB are inert...": rename and rewrite as "Ver and Histórico are wired by one delegated listener; the FAB is inert": Ver/Histórico buttons themselves still have `listenerCount() === 0`, `#list-content` has exactly 1, 24 row-action buttons exist for 6 orders x 2 layouts (the old test counts 12 Ver buttons: now 12 Ver + 12 Histórico), clicks drive the new behaviour (see harness list). The fake DOM needs `closest` and `location.assign`.
- `frontend_serving_test.php`: add `/work-order.html` and `/work-order.html?id=1` to the served pages (200, `text/html`) and assert the new assets are referenced (`status-history.js`, `work-order-detail.js`, `work-orders.html` back link).

## Visual Design Impact

- UI involved: yes. Design source: `DESIGN.md` (screen 4, Row actions, Status history, Dialogs, States and Feedback) and Stitch `04-work-order-detail.png` (history only: header "HISTÓRICO DE CAMBIOS - #id", columns Fecha / Estado / Usuario, light footer "Cerrar"; ignore the Detalles column, user roles, mock data).
- Screens or states affected: list rows (new button), new detail page (loading, error, not found, content, empty history), history dialog (loading, error, not found, empty, history; mobile cards and desktop table).
- New design artifact required: no. `DESIGN.md` is updated with the built facts (below); no Stitch screen exists for the full detail.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Layout block: `work-order.html`, `status-history.js`, `work-order-detail.js`, fixtures line (new harnesses). Frontend: change "Pages" sentence; the "Work order list" bullet (Ver is wired, Histórico button, delegated listener, head script order, no longer "Inert until their feature"; keep "no Editar"); new bullets "Status history" and "Work order detail" (interfaces above, page ids, shared helpers, data-page reuse, no FAB, Editar for `ui-edit-work-order`); the "Work order form" bullet's phrase `"Ver" stays inert`; the tests line.
- `DESIGN.md`: update screen 3 (remove "Ver is inert until ui-work-order-detail", add the Histórico button), screen 4 (built facts: page, order and labels, empty and error copy, newest-first history, Editar still to come), Row actions and Status history (a sentence each that they are built, table also newest first).
- `CONSTRAINTS.md`: not needed; every rule is covered by existing ones (relative URLs, guard, shell block, `textContent`, `error.code`, no storage).
- `AGENTS.md`: not needed. Other docs: `feature_list.json` evidence/status via the workflow; `docs/build-brief.md`, `CONTEXT.md`: none.
- Note for `ui-edit-work-order` (record in this spec's final notes and in the `feature_list.json` entry notes): add "Editar" to the detail header and to the list row actions (hidden for closed orders); the detail may be reloaded after a save; `HM.workOrderForm.open` only supports `create`.

## Implementation Plan

1. `status-history.js` pure helpers, then `render`, then the dialog.
2. List changes (button, delegated listener, script tag), CSS, then adjust the four existing tests.
3. `work-order.html` + `work-order-detail.js`.
4. New static test and the two harnesses; `frontend_js_test.php` / serving / shell tests.
5. Docs, evidence, then the full gate.

## Implementation Tasks

- [ ] `status-history.js`: `parse`, `newestFirst`, `parseWorkOrder`, `view`, `tag`, `render`, `open` as specified; no `innerHTML`, no storage/cookie/console/direct fetch, no other endpoint than `get-work-order`.
- [ ] `work-orders.js`: Histórico button in both layouts, one delegated listener, header comment, no new banned token.
- [ ] `work-orders.html`: one script tag. `work-order.html`: markup above.
- [ ] `work-order-detail.js`: `parseId`, `parse`, `view`, wiring, states, retry.
- [ ] `app.css`: new section and the two-button layout.
- [ ] Adjust existing tests as listed; keep the 480 existing tests passing.
- [ ] New tests below; docs; evidence in `feature_list.json` / `PROGRESS.md` (manual check pending).

## Verification Plan

Automated (no browser, no network):

- `./init.sh` -> 0 syntax errors, 0 failures, `== Gate passed ==`, no SKIP for DB tests (database `hm_ui_work_order_detail`; create it first per AGENTS.md step 5). Also `php tests/run.php ui`. Test count grows from 480; record the new total.
- `tests/ui/work_order_detail_test.php` (static, connection-free): (a) `work-order.html` shell block equals `index.html`; `data-page="work-orders"`; one `h1` directly in `main`; (b) ids and structure above, initial states (loading visible, others `hidden`), no `<input|select|form|textarea>`, no `Editar`, no `hm-fab`, no `data-action="new-ai"` / `new-manual`, only one `<a>` in `main` with `href="work-orders.html"` (relative, no leading `/`); (c) head scripts in order, auth.js not deferred with `data-require-session`, rest `defer`, none in `<body>`; (d) JS source scans of `status-history.js` and `work-order-detail.js`: `HM.api.post`, `get-work-order`, `UNAUTHENTICATED`, `WORK_ORDER_NOT_FOUND`, `textContent`, `createElement`; absent: `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, `error.message`, `.status ===`, `Storage`, `cookie` (any case), `console.`, `fetch(`, `XMLHttpRequest`, `http://`, `https://`, `'/api`, `"/api`, `getUTC`, `Intl`, hard-coded status or priority names; `.sort(` absent; `.reverse(` only in `status-history.js`; (e) CSS has the new classes, the 993px block showing the history table and hiding the cards, status tones for the card border, `pre-wrap`; (f) `work-orders.html` loads `status-history.js` before `work-orders.js` and has no `view-history` markup.
- `tests/fixtures/ui/status_history_harness.js` (node vm, built-ins only, `OK <n>` with `n >= 60`, SKIP via `frontend_js_test.php` without node): stubbed `HM.api.post`, fake DOM (extend the pattern of `work_orders_harness.js`; load `auth.js`, `work-orders.js` for the helpers, then `status-history.js`). Cases: parse/view tables (malformed payloads rejected: non-array, missing status, non-string user, `null`); `newestFirst` does not mutate; `render` yields cards newest first with `data-code` and the table in the same order, empty history only the empty text, dates equal `HM.workOrders.formatDate` (Europe/Madrid probe like the list harness) and `—` for a bad date, API text as text only (markup string in a name creates no element); dialog: opens with loading and header/footer copy, request is exactly `get-work-order {id}`, history shown, 404 message, 422 / network error / `BAD_RESPONSE` / rejected promise / throw -> error + Reintentar, retry sends one request and recovers, repeated retry presses while pending send one, `UNAUTHENTICATED` stays loading, focus moves in on open and returns to the trigger on close, Escape / close / Cerrar / overlay close, late answer after close ignored, second `open` returns `null`, trigger removed from the document does not throw; no storage / cookie write / console / `fetch` / other endpoint.
- `tests/fixtures/ui/work_order_detail_harness.js` (`OK <n>`, `n >= 50`): builds a fake DOM from the real `work-order.html`; `parseId` table (`?id=12` ok; `?id=0`, `?id=-1`, `?id=1.5`, `?id=abc`, `?id=12&x=1`, empty, huge -> `null`); `parse`/`view` tables (malformed payloads rejected: missing field, wrong types, bad history entry); a fully populated response shows every field as text in the 5b order (Tipología 1, 2, 3, Ubicación, Prioridad, Técnico, Creado por, Descripción), id, created date and status tag; unassigned shows "Sin asignar"; a multi-line description with leading spaces is preserved verbatim; history cards newest first and table order equal; empty history; 404 -> not-found, no retry button; invalid id -> not-found with zero requests; 422, network error, `BAD_RESPONSE` -> error panel with no server text, Reintentar recovers with one request per press; `UNAUTHENTICATED` stays loading; no innerHTML-created elements; no storage / cookie / console / `fetch` / navigation.
- Extend `work_orders_harness.js` (list wiring): both buttons per card and per row with the right `aria-label` and `data-work-order-id`; clicking Ver in a card and in a table row calls `location.assign` once with `.../work-order.html?id=<id>`; clicking Histórico in a card and in a row calls the stub `HM.statusHistory.open` with the right `workOrderId` and that button as `trigger`; with no `HM.statusHistory` a click does nothing and does not throw; a click on a non-action element does nothing; the list is not reloaded and makes no API call from any of these clicks; the FAB still has zero listeners; no created element has a listener.
- Manual (PENDING, no browser in the implementer session; record as pending, do not claim): with the seeded `hm_ui_work_order_detail` database and `php -S 127.0.0.1:8126 -t public`: login; at 360px and 1200px open the list, press Ver on several orders (created by hand and by AI, assigned and unassigned, with several history entries) and compare every field and the history with the `get-work-order` response (e.g. via the browser network tab); check the full multi-line description, "Volver a la lista" and the back button; press Histórico on the list at 360px and confirm the same history newest first as cards; Escape, close and "Cerrar" return focus to the pressed button; `work-order.html?id=99999` shows not-found; stop the server and press Reintentar; repeat under XAMPP at `http://localhost/devexpertai/` after merge.
- Negative checks (temporary, reverted): history rendered oldest first fails the harness; the date helper duplicated or changed fails the formatDate assertions; `innerHTML` in a new file fails the static scan.

## Evidence To Capture

- `./init.sh` summary (files, tests, failures) and `php tests/run.php ui`; the new `OK <n>` counts of the two harnesses and the extended list harness.
- Negative check results. A statement that no browser check ran and which manual steps remain; no secrets in output; only `hm_ui_work_order_detail` touched.
- One evidence line in the `ui-work-order-detail` entry of `feature_list.json` and a `PROGRESS.md` session note (status stays `passing`, not `accepted`).

## Validator Checklist

- [ ] SUPERSEDED (use the Change 2026-12-09 checklist). Detail is a page `work-order.html?id=` with the byte-identical shell block, `auth.js` guard, relative URLs only, no FAB, no Editar, no form controls; the history is a `w3-modal` dialog.
- [ ] Every field in 5b order plus id, created date, creator, status and priority tags; the full description with whitespace preserved as text; dates through `HM.workOrders.formatDate` (no second parser).
- [ ] History: newest first on cards and table; cards with a status-coloured left border, status tag, date/time, full name; table Fecha / Estado / Usuario; only those three data; one shared component for the detail and the dialog.
- [ ] Histórico button: 44px icon button, `history` icon, `aria-label` "Histórico del parte #<id>", `data-action="view-history"`, `data-work-order-id`, next to Ver in cards and table rows; the dialog has primary header with icon and uppercase title, close button, light "Cerrar" footer; focus in on open, back to the trigger on close; Escape and overlay close.
- [ ] Errors branch on `error.code` only; fixed Spanish copy, never `error.message`; 404 not-found copy; `UNAUTHENTICATED` stays loading; one request at a time; Reintentar recovers.
- [ ] Constraints: only `HM.api.post`, no storage/cookie/console/`fetch`, no `innerHTML` family, no CDN or library, new JS passes `node --check`.
- [ ] Existing tests were narrowly updated (not weakened) and all pass; the new tests cover the cases listed; docs (`ARCHITECTURE.md`, `DESIGN.md`) updated; manual check recorded as pending.
- [ ] Scope: no edit, no status change, no API/PHP change.

## Open Questions

- None that block. Choices the user may overrule: location shows the name only (the location type is not shown, as in the list); table history is newest first like the cards.

## Implementation Notes (implementer, 2026-12-09)

- Built as specified. Deviations: the list test (d) keeps `Histórico` in its forbidden-word list (stronger than the spec, since the button text is built by JS) and adds the `data-action` assertion; harness exact `OK <n>` not read (node cannot be run directly in the session, only through the gate).
- Note for `ui-edit-work-order`: add "Editar" to the detail header and to the list row actions (hidden for closed orders); the detail may be reloaded after a save; `HM.workOrderForm.open` only supports `create`.
- Manual browser check PENDING, see the `feature_list.json` evidence.

## Change 2026-12-09 (user decisions after the browser review)

Re-opened (`in_progress`). Three changes; only the first two are built now. Frontend only, no API/PHP/DB change. Re-inspected for this change: `status-history.js`, `work-order-detail.js`, `work-orders.js` (row buttons, delegated listener), the list/shell/serving/form/ai-prefill tests (grep lines), `DESIGN.md` screens 3, 4, 6 and the Components lines, `ARCHITECTURE.md` (grep). Not re-read: `app.css` in full, the harness internals (the implementer must read `work_orders_harness.js` and `status_history_harness.js` before editing).

### Change 1: the detail is a dialog over the list

**Behaviour.** "Ver" (`data-action="view-work-order"`, cards and table) opens a `w3-modal` on top of the list. Same look and skeleton as the history dialog: primary header (`visibility` icon, `h2` "Parte #<id>" shown uppercase by CSS, close button `aria-label="Cerrar"`), scrollable body, light footer with a secondary "Cerrar". Body, once loaded: header row (`#<id>`, created date `dd/mm/yyyy HH:mm`, status tag), then one label/value pair per field in the 5b order (Tipología 1, 2, 3, Ubicación, Prioridad tag, Técnico with "Sin asignar" in the danger colour, Creado por, Descripción in full with `white-space: pre-wrap` and wrapping, text only), then the small uppercase section "Histórico de cambios" rendered by the shared `HM.statusHistory.render` (cards newest first below 993px, table from 993px; empty history shows "Este parte no tiene cambios de estado registrados."). No Editar, no FAB, no form controls. States in the body: loading ("Cargando…"), error ("No se pudieron cargar los datos." + "Reintentar"), not found ("No se encontró el parte de trabajo."), content. Branch on `error.code` only (`UNAUTHENTICATED` stays loading, `WORK_ORDER_NOT_FOUND` not found, anything else error); never `error.message`.

**Request and focus rules** (same as the history dialog): exactly one `get-work-order {id}` per open and per "Reintentar" (a `busy` flag drops presses while pending); answers after close are ignored; focus goes to the header close button on open and back to the pressed button on close (only when still connected); Escape (on the modal's `keydown`), the close button, "Cerrar" and an overlay click (`event.target === modal`) close it. **Only one detail or history dialog at a time**: both modules share one slot. Decision: `status-history.js` (loaded first) exposes `HM.statusHistory.claimDialog()` -> a release function or `null` when the slot is taken; `open` of either dialog claims it before building anything and releases it in `close()`. A second `open` returns `null`. (`ai-prefill.js` / `work-order-form.js` dialogs are out of scope; their triggers are not reachable while a modal covers the list.)

**Files (task list, in order)**

1. `public/assets/js/status-history.js` (modify): add `claimDialog()` and use it in `open` (replacing the module-level `current` check); expose `el`, `icon`, `clear`, `focusNode` as `HM.statusHistory.dom = {el, icon, clear, focusNode}` so the detail dialog reuses the skeleton instead of copying it (decision: expose rather than duplicate; keep names plain). Header comment updated. Nothing else changes.
2. `public/assets/js/work-order-detail.js` (rewrite as the dialog module, same file and namespace `HM.workOrderDetail`): keep `parse(data)` and `view(result)` unchanged (reads `HM.workOrders.fullName` and `HM.statusHistory.parse` at call time); delete `parseId`, `ID_QUERY` and all page wiring (`#detail-*`, `location.search`); add `open({workOrderId, trigger})` -> `{close()}` or `null` (slot taken, or `workOrderId` not an integer >= 1), built with `HM.statusHistory.dom` and `HM.statusHistory.tag` / `render`; `textContent` only; no `innerHTML`; request through `HM.api.post('get-work-order', {id})` with the same try/catch plus `Promise.resolve` guard as the history dialog (a rejected promise or a throw -> error). Dialog element ids must differ from the history dialog's (`hm-wod-title`). Class names: `hm-wof-*` for the skeleton as the history dialog does, plus `hm-wod-modal` / `hm-wod-dialog` / `hm-wod-body` modifiers. Header comment rewritten (no page, no `?id=`).
3. `public/assets/js/work-orders.js` (modify, narrow): `view-work-order` -> `HM.workOrderDetail.open({workOrderId: id, trigger: button})` when `HM.workOrderDetail` exists (do nothing otherwise, no throw); remove `window.location.assign` and the `work-order.html` string; keep the one delegated listener (listener count stays 3), the id rule, the FAB unwired, `.sort(` / `.reverse(` absent; header comment updated. Change 2 below also lands here.
4. `public/work-orders.html` (modify): add `<script src="assets/js/work-order-detail.js" defer></script>` right after `status-history.js` and before `work-orders.js` (order: auth, shell, work-order-form, status-history, work-order-detail, work-orders, ai-prefill). "Ver", "Histórico" and `data-action` buttons still must not appear in the HTML.
5. Delete `public/work-order.html` (`git rm`). No redirect or stub page: the URL simply 404s.
6. `public/assets/css/app.css` (modify): remove `.hm-back` and any page-only rules (detail card page width, `#detail-*` selectors); keep and reuse `.hm-detail-*` field-list rules (one column below 993px, two from 993px, full-width description) inside the dialog; add `.hm-wod-dialog` (width up to about 720px like `.hm-sh-dialog`, scrollable body, same max-height approach). All pairings AA, `:focus-visible` on close buttons as in the history dialog.
7. Docs (see below).

**Tests to rewrite (never weaken the other checks)**

- `tests/ui/work_order_detail_test.php` (static, rewrite): (a) `public/work-order.html` does not exist; no file in `public/` references `work-order.html` or `?id=` (scan `public/*.html` and `assets/js/*.js`); (b) `work-orders.html` head order auth, shell, work-order-form, status-history, work-order-detail, work-orders, ai-prefill, auth not deferred with `data-require-session`, rest `defer`; no `view-work-order`, `view-history` or "Histórico" markup in the HTML; (c) JS scans of `status-history.js` and `work-order-detail.js` as before (required: `HM.api.post`, `get-work-order`, `UNAUTHENTICATED`, `WORK_ORDER_NOT_FOUND`, `textContent`, `createElement`, `role`, `aria-modal`, `claimDialog`; absent: `innerHTML` family, `document.write`, `error.message`, `.status ===`, `Storage`, `cookie`, `console.`, `fetch(`, `XMLHttpRequest`, `http://`, `https://`, `'/api`, `getUTC`, `Intl`, hard-coded status names, `location.` / `history.pushState`); `.sort(` absent everywhere; `.reverse(` only in `status-history.js`; no `parseId` / `location.search` in `work-order-detail.js`; (d) CSS: `.hm-wod-dialog`, `.hm-detail-*`, `pre-wrap`, the 993px block; `.hm-back` gone.
- `tests/fixtures/ui/work_order_detail_harness.js` (rewrite, `OK <n>`, n >= 50; same fake-DOM style as `status_history_harness.js`, loads `auth.js`, `work-orders.js`, `status-history.js`, `work-order-detail.js`): `parse` / `view` tables (keep the malformed-payload cases); `open` builds the dialog (role, aria-modal, labelledby, header icon and "Parte #<id>", close button, footer "Cerrar"); request is exactly `get-work-order {id}`; every field as text in the 5b order plus id, date, status tag; unassigned "Sin asignar"; multi-line description with leading spaces verbatim (one text node); history cards and table newest first (shared component, via `HM.statusHistory.render`); empty history text; 404 -> not found, no Reintentar; 422 / network error / `BAD_RESPONSE` / rejected promise / throw -> error + Reintentar, no server text; Reintentar sends one request per press and recovers, repeated presses while pending send one; `UNAUTHENTICATED` stays loading; focus into the dialog on open and back to the trigger on close; Escape / close / Cerrar / overlay close; late answer after close ignored; second `open` returns `null`, and a history dialog open blocks a detail `open` and vice versa; bad id -> `null` and no request; trigger removed from the document does not throw; no storage / cookie / console / `fetch` / navigation; markup in API text creates no element.
- `tests/fixtures/ui/status_history_harness.js`: add cases for `claimDialog` (second claim `null`, release lets the next open) and `dom`; keep every existing case.
- `tests/fixtures/ui/work_orders_harness.js`: the Ver test (line ~603) becomes "clicking Ver in a card and in a table row opens the detail dialog": stub `HM.workOrderDetail.open` records `{workOrderId, trigger}` (button itself); no `location.assign` call and no navigation (keep `env.assigned` as a spy that must stay empty); no module -> no-op, no throw; the "inert" test keeps the listener counts; add the title assertions (Change 2); other-target and malformed-id cases stay.
- `tests/ui/work_order_list_test.php`: head order (e) gains `work-order-detail.js` (all deferred); (f) keeps listener count 3, now asserts `'view-work-order'`, `HM.workOrderDetail` and that `work-orders.js` has no `location.assign` and no `work-order.html`; Change 2 assertion below.
- `tests/ui/ai_prefill_test.php` (c) and `tests/ui/work_order_form_test.php` (d): head order gains `work-order-detail.js`; the "Ver goes through the delegated listener" wording stays valid (adjust the comment only if it says navigation).
- `tests/ui/app_shell_test.php`: remove `'work-order.html'` from `$expected` (line ~249) and `$pageScripts` (line ~282); `work-orders.html` `$pageScripts` gains `assets/js/work-order-detail.js` after `status-history.js`. Keep every other page check.
- `tests/ui/frontend_serving_test.php`: remove `/work-order.html` and `/work-order.html?id=1` from the served pages, keep the asset-reference assertions (`work-order-detail.js` is still referenced from `work-orders.html`); drop the "(with and without ?id=)" wording in the test title and add `assets/js/work-order-detail.js` to what must be served via `work-orders.html`; assert `/work-order.html` is not a served page (404) is optional.
- `tests/ui/frontend_js_test.php`: both harness tests stay registered; update the detail harness title to "dialog (parse/view tables, every field in order, history, states, retry, focus, one dialog at a time, text only)".

### Change 2: tooltips on the row icon buttons

`work-orders.js` `viewButton` and `historyButton` also set `title` equal to the `aria-label` ("Ver parte #<id>", "Histórico del parte #<id>"), in cards and table rows (same function, so both layouts). Pin: `work_order_list_test.php` static assertion that `work-orders.js` sets `'title'` in both builders (e.g. two `setAttribute('title'` occurrences, or one shared helper that copies the label to the title; the implementer chooses, the test must fail if either is missing); `work_orders_harness.js`: every Ver and Histórico button has `getAttribute('title') === getAttribute('aria-label')`, 12 + 12 buttons.

### Change 3: "Editar" for the next feature (docs only, do NOT build)

"Editar" will be a row icon button in the list (`edit` icon, third, after Ver and Histórico; hidden for closed orders; `title` = `aria-label` = "Editar parte #<id>"), not a button in the detail dialog. Recorded in `DESIGN.md` now; `ui-edit-work-order` builds it (the `feature_list.json` note is already done).

### Durable documentation impact (this change)

- `ARCHITECTURE.md`: update. Layout block line 11 (`work-order.html`) removed; lines 29-30: `status-history.js` (history component, Histórico dialog, shared dialog slot) and `work-order-detail.js` (the work order detail dialog opened by "Ver": `HM.workOrderDetail` parse / view / open); the "Pages" sentence (line ~183) drops `work-order.html?id=<id>`; the "Work order list" bullet (Ver opens the detail dialog, Histórico opens the history dialog, tooltips, head script order incl. `work-order-detail.js`); the "Status history" and "Work order detail" bullets (lines ~195-196) rewritten for the dialog (no page ids, no `data-page` reuse, no back link, one shared dialog slot, request and focus rules); the work order form bullet (line ~290) says Ver opens the detail dialog; the tests line 93 (harnesses now cover the dialog).
- `DESIGN.md`: screen 3 (Ver opens the detail dialog, no longer goes to a page; both icon buttons have a tooltip equal to the aria-label; "Editar" will be a third row icon button, edit icon, hidden for closed orders, same tooltip rule, built by `ui-edit-work-order`), screen 4 (a dialog opened from the list's "Ver", with header "Parte #<id>", close and "Cerrar", the same look as the history dialog; no "Editar" button, editing is the row icon; no page, no URL), screen 6 (opened from the row's edit icon, not from the detail; closed orders offer no edit icon, so there is nothing to open), Components "Row actions" line (Editar is a row icon button, tooltips), `Existing Design Assets` row for `04-work-order-detail.png` stays.
- `CONSTRAINTS.md`, `AGENTS.md`, `CONTEXT.md`, other docs: not needed (existing rules cover them).
- `PROGRESS.md` / `feature_list.json` evidence: by the implementer through the workflow (do not touch `feature_list.json` status here).

### Verification plan (this change)

- Gate: `./init.sh` (0 failures, `== Gate passed ==`, database `hm_ui_work_order_detail` created first per AGENTS.md step 5) and `php tests/run.php tests/ui/`; node harnesses run through `frontend_js_test.php` (SKIP without node; node may not run directly in the session). Record the new test total.
- Negative checks (temporary, reverted): `window.location.assign` back in `work-orders.js` fails the list tests; a `public/work-order.html` present fails the static test; `innerHTML` in the dialog fails the scan; dropping the `title` from one builder fails the list test; removing `claimDialog` use from one dialog fails the harness.
- Manual browser check (PENDING; no browser in the session, do not claim it): `php -S 127.0.0.1:8126 -t public`, login, at 360px and 1200px: Ver opens the detail dialog over the list and every field and the history match the `get-work-order` response (network tab); Histórico opens the history dialog; hovering both icon buttons shows the tooltips; Escape, the close button, "Cerrar" and an overlay click close each dialog and focus returns to the pressed button; only one dialog at a time (try pressing a second row's button with a dialog open); stop the server and press Reintentar; the long multi-line description; `work-order.html` is no longer served. Repeat under XAMPP at `http://localhost/devexpertai/` after merge.

### Validator checklist (this change)

- [ ] `public/work-order.html` deleted; no reference to it, `?id=` or `location.assign` for Ver remains in `public/`; `work-orders.html` loads `status-history.js`, `work-order-detail.js`, `work-orders.js` in the specified order.
- [ ] Ver opens a `w3-modal` (primary header with `visibility` icon and uppercase "PARTE #<id>", close, light footer "Cerrar") with id, date, status, every field in 5b order, the full description with line breaks kept, and the shared status history (newest first, cards / table).
- [ ] Loading, error + Reintentar, not found and empty history states; `error.code` only; one request per open / retry; late answers ignored; focus in and back to the pressed button; Escape / close / Cerrar / overlay; only one detail or history dialog at a time.
- [ ] Row buttons have `title` equal to `aria-label` in cards and table; pinned in a static test and the harness.
- [ ] `DESIGN.md` (screens 3, 4, 6, Row actions) and `ARCHITECTURE.md` updated; "Editar" recorded as a row icon button for `ui-edit-work-order` and not built; no edit, status change, API or PHP change.
- [ ] Existing tests rewritten, not weakened; constraints respected (vendored assets only, `HM.api.post` only, `textContent`, relative paths, Spanish copy with CONTEXT.md terms); manual browser check recorded as pending.

### Open questions

- None blocking. Choices the user may overrule: the dialog title text "Parte #<id>" (uppercase by CSS); the shared slot lives in `status-history.js` (`claimDialog`) rather than a new file.
