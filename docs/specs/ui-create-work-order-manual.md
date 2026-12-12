# Feature Implementation Spec: Manual work order form with cascading typologies

## Source Feature

- `id`: ui-create-work-order-manual
- `area`: ui
- `depends_on`: ui-app-shell, api-create-work-order (both `accepted`)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`
- Worktree: branch `feature/ui-create-work-order-manual` (base `poc-mvp`), database `hm_ui_create_work_order_manual`, manual dev server port **8127**.

## Goal

A reusable work order form shown as a `w3-modal` dialog (DESIGN.md core screen 5b, Stitch `05-new-work-order.png`), opened from both "Nuevo parte" buttons of `work-orders.html` (`[data-action="new-manual"]`). Fields in Stitch order: L1, L2, L3 (cascaded selects), Ubicación, Prioridad, Técnico (optional), Descripción (textarea, last). Choosing L3 sets the priority from that L3's default; the user may change it. Saving posts `create-work-order`; on success the dialog closes, a toast shows "Parte #<id> creado" and the list reloads, so the new order appears with the status the API assigned (Asignado with an assignee, else Pendiente). The component exposes a small interface (`HM.workOrderForm.open(options)`) that `ui-ai-prefill` and `ui-edit-work-order` reuse; only **create** mode is implemented and tested.

## Non-Goals

- Edit mode, status field, AI Prefill call or the AI description dialog (5a), "Nuevo con IA" button (`#hm-fab-ai` stays inert), "Ver" (stays inert), Histórico / Editar buttons, attachments.
- Highlighting the new row with `primaryTint` (DESIGN.md "Success"): deferred, not required here. The toast and list reload are in scope.
- Any PHP, API, schema or seed change; no new endpoint (priorities come from the existing `get-priorities`, see Technical Approach). No libraries, no npm, no `package.json`.
- A focus trap inside the dialog (focus moves in on open, Escape closes, focus returns to the opener; Tab trapping is not required).
- Caching catalogs across opens: every `open()` reloads its options.

## Job Story

When a technician reports a problem without using AI,
I want to fill a short form (typology, location, priority, optional assignee, description),
so I can save the work order and see it at the top of the list.

## Users And Permissions

- Any logged-in technician. The creator is the token's user (server side); the form never sends a creator, status, priority id or created date.
- No session: `auth.js` guard redirects before anything renders; an `UNAUTHENTICATED` result from any call leaves the page for login (`HM.api.post` does it); the form stays in its current state meanwhile.

## Acceptance Scenarios

### Scenario 1: open and load
Given the list page and a session
When the user presses "Nuevo parte" (toolbar or empty state)
Then the dialog opens with title "Nuevo parte", a "Cargando…" state while `get-location-types`, `get-locations`, `get-level-1-typologies` and `get-users` load, then the form; L2 and L3 are disabled until their parent is chosen; no Estado field; focus moves to the L1 select; Escape or "Cancelar" on an unchanged form closes it and returns focus to the button that opened it.

### Scenario 2: cascade
Given the form is loaded and L1, L2, L3 are chosen
When L1 changes: L2 and L3 reset to their placeholder, L3 is disabled, L2 reloads via `get-level-2-typologies {level1_typology_id}`. When only L2 changes: L3 resets and reloads via `get-level-3-typologies {level2_typology_id}`.
Then no stale option from the previous parent remains; a slow response for a parent that is no longer selected is ignored.

### Scenario 3: priority from L3
When an L3 is chosen
Then Prioridad is set to that L3's `default_priority.code`; the user can change it; picking a different L3 sets it again. The code is selected among the options loaded from `get-priorities`; a default code that is not in that list leaves the select unchanged. Clearing L3 through L1/L2 changes does not alter priority.

### Scenario 4: save without assignee
Given all required fields are filled and Técnico is "Sin asignar"
When "Guardar" is pressed
Then one `create-work-order` request is sent with exactly `{location_id, level3_typology_id, priority, description}` (integers for ids, `priority` a code, `description` as typed), "Guardar" reads "Guardando…" and is disabled with "Cancelar" and the close button; on 200 the dialog closes, toast "Parte #<id> creado" (role `status`, about 4 s), the list reloads and shows the order, status "Pendiente".

### Scenario 5: save with assignee
Given a Técnico is chosen
Then the body also has `assignee_user_id` (integer) and the list shows status "Asignado" and that technician.

### Scenario 6: client validation
When "Guardar" is pressed with required fields empty (L1, L2, L3, Ubicación, Prioridad, Descripción blank after `trim`, or over 65535 UTF-8 bytes)
Then no request is sent; each invalid field shows "Campo obligatorio" (description over the limit: "La descripción es demasiado larga.") below it in the danger colour with `aria-invalid="true"`, and focus goes to the first invalid field in form order. Values are never cleared.

### Scenario 7: server errors
- 422 `VALIDATION_ERROR`: danger panel at the top "Revisa los campos marcados."; for each key of `error.fields` among `location_id`, `level3_typology_id`, `assignee_user_id`, `priority`, `description` a fixed client message under that field ("Selecciona una ubicación válida.", "Selecciona una tipología válida.", "Selecciona un técnico válido.", "Selecciona una prioridad válida.", "La descripción es obligatoria."); unknown keys are ignored; the server's strings are never shown; first invalid field gets focus.
- `NETWORK_ERROR`: panel "No se pudo conectar con el servidor. Inténtalo de nuevo."; any other code (`BAD_RESPONSE`, 500 `INTERNAL_ERROR`, unknown): panel "No se pudo guardar el parte. Inténtalo de nuevo." Never `error.message`, never the code. The form stays open and editable, "Guardar" is enabled again.
- `UNAUTHENTICATED`: the form stays as is while the page leaves for login.
- A 200 whose body lacks `work_order.id` (integer >= 1) is treated as the generic error.

### Scenario 8: option load failures
When any of the five initial calls fails (not `UNAUTHENTICATED`)
Then the dialog shows the danger panel "No se pudieron cargar los datos." with "Reintentar" (repeats all five; ignored while pending) and "Guardar" is not available. When an L2 or L3 reload fails, the dependent select stays empty and disabled-with-error text "No se pudieron cargar las opciones." under it; choosing the parent again retries.

### Scenario 9: discard confirmation
Given the user changed any field
When "Cancelar", the close button or Escape is used
Then a small confirmation dialog "¿Descartar los cambios?" with "Seguir editando" (secondary, default focus) and "Descartar" (danger) appears; "Descartar" closes the form without saving, "Seguir editando" returns to the form. Unchanged form closes without asking. While saving, none of the three closes the dialog.

### Scenario 10: layout
At 360px: one column, dialog nearly full width, scrollable body, footer always visible, no horizontal scroll, controls >= 44px high. At >= 993px: two columns (L1/L2, L3/Ubicación, Prioridad/Técnico), Descripción spanning both, dialog at most about 720px wide.

### Scenario 11: reusable interface, only create tested
`HM.workOrderForm.open({mode:'create', initial:{...}})` fills the given initial values (description, ids, priority code, assignee) after the options load; `mode: 'edit'` (or any other mode) is not implemented and `open()` returns `null` without opening. Documented in ARCHITECTURE.md.

## Repository Research

### Files Inspected

- `docs/specs/api-create-work-order.md`, `ARCHITECTURE.md` (API sections for create-work-order, location, typology, user catalogs, `HM.api.post`, Work order list), `CONSTRAINTS.md`, `DESIGN.md` (Dialogs, Components "Work order form", States and Feedback: saving, validation, success, discard; core screen 5b), `feature_list.json` (this entry), `PROGRESS.md` (head and conventions).
- `public/work-orders.html` (two `[data-action="new-manual"]` buttons, FAB is last element of `main`), `public/assets/js/work-orders.js` (IIFE, `load()` with `busy` flag, `HM.workOrders`, exactly one `addEventListener` today), `public/assets/js/login.js` (pure `validate` / `outcome`, fixed copy per field), `public/assets/css/app.css` (`.hm-field`, `.hm-label`, `.hm-input`, `.hm-field-error`, `.hm-panel-danger`, `.hm-button-primary`, `.hm-state`, `.hm-spinner`, `.hm-fab`, first `min-width: 993px` block matched by `app_shell_test` (g)).
- `docs/specs/ui-work-order-list.md`, `tests/ui/work_order_list_test.php`, `tests/ui/app_shell_test.php` ((d) and (f)), `tests/ui/frontend_js_test.php`, `tests/ui/frontend_static_test.php` (rules over every `public/assets/js/*.js`), `tests/fixtures/ui/work_orders_harness.js` (fake DOM, deferred promises, inert-button test).
- Not inspected: Stitch PNGs (not viewed; DESIGN.md text used), `config/config.php` (never read; only `db.name` may be confirmed through `App\Config`).

### Contracts that bind this feature

- Catalog calls (all POST via `HM.api.post`): `get-location-types {}` -> `{location_types:[{id,name}]}`; `get-locations {}` -> `{locations:[{id,name,location_type:{id,name}}]}`; `get-level-1-typologies {}` -> `{level1_typologies:[{id,name}]}`; `get-level-2-typologies {level1_typology_id}` -> `{level2_typologies:[{id,name,level1_typology_id}]}`; `get-level-3-typologies {level2_typology_id}` -> `{level3_typologies:[{id,name,level2_typology_id,default_priority:{code,name}}]}`; `get-users {}` -> `{users:[{id,first_name,last_names}]}`. Ids are JSON integers; ids sent back are integers taken from these lists only (never typed, never invented).
- `create-work-order` request keys: `location_id`, `level3_typology_id`, `assignee_user_id?`, `priority?` (exact code), `description`; other keys are ignored by the API, so the form sends none. Success `{work_order:{id,created_at,status:{code,name},priority:{code,name}}}`. 422 `fields` keys are exactly those five.
- Frontend rules of CONSTRAINTS.md (guard in `<head>`, `HM.api.post` only, `error.code` not HTTP status, fixed copy, `textContent`, relative URLs, no storage/cookie/console, vendored assets only). Shell tests: exactly one `main`, no scripts in `<body>`, head scripts pinned per page.

### Current Gaps

- (Superseded 2026-12-07: `get-priorities` now supplies the code -> name pairs, see Options.) No form, toast or confirm component exists. `work-orders.js` has no wiring for the buttons. Real-browser rendering cannot be checked in this session.

## Technical Approach

**Component file `public/assets/js/work-order-form.js`** (classic IIFE extending `window.HM`; loaded with `defer` after `shell.js` and **before** `work-orders.js` in `work-orders.html`; `ui-ai-prefill` loads it on the dashboard later). It builds all its DOM with `createElement` / `textContent` / `setAttribute` / `classList` and appends the dialog, the confirm dialog and a toast region to `document.body` on first use; no static markup, so the pages' shell and markup tests are untouched. Interface (documented in the file header and ARCHITECTURE.md):

```
HM.workOrderForm.open({
  mode: 'create',          // required; only 'create' is implemented, anything else -> returns null
  trigger: HTMLElement,    // optional, focus returns here on close
  initial: { description, level1_typology_id, level2_typology_id, level3_typology_id,
             location_id, priority /* code */, assignee_user_id },  // optional, every key optional
  onSaved: function (workOrder) {}  // called after a successful save with the API's work_order
}) -> { close() } | null
```

`initial` ids are applied only if they exist in the loaded lists (cascade L1 -> L2 -> L3 loaded in order; priority from `initial.priority` when present, else the L3 default); anything else is silently left empty. A second `open()` while open is ignored (returns the existing handle). Pure helpers on `HM.workOrderForm` for the harness: `parseId(string)` (`/^[1-9]\d*$/` and `Number.isSafeInteger`, else `null`), `groupLocations(types, locations)`, `validate(values)` -> `{fields, focus}`, `buildBody(values)`, `outcome(result)` -> `{kind:'saved'|'redirect'|'error', id?, panel?, fields, focus}`, `copy`.

**Options.** On `open()` call the five initial endpoints (location types, locations, L1, users, priorities) in parallel (`Promise.all`; a rejected promise is the load error). Ubicación: one select with an `optgroup` per location type, groups in the order of `get-location-types`, options in the order of `get-locations` (a location whose type is missing from the types list goes into a trailing group named by its own `location_type.name`); option label = location `name`. Técnico: first option "Sin asignar" (empty value), then users in API order, label = first name + last names trimmed. Selects hold `String(id)` values; L2 and L3 option lists are loaded per parent through a per-level request counter so late answers for a replaced parent are dropped. **Priority options (user decision 2026-12-07, supersedes the earlier fixed map):** the select is built from `get-priorities` (`{priorities:[{code,name}]}`, order HIGH, MEDIUM, LOW, no id), the fifth parallel call of the initial load. Option value = `code`, label = `name`, in the endpoint's order; the request sends the code. A failed, rejected or malformed answer (not an array, an item without string `code` / `name`, a duplicate code) is a load failure: load-error state with Reintentar, never an empty select; `UNAUTHENTICATED` keeps the loading state. The component has no fixed priority list and no priority names; a static test checks that. Choosing an L3 selects its `default_priority.code` among the loaded options; a code not in the list leaves the select as it is (unselected unless the user chose one).

**Submit.** `validate` (required: L1, L2, L3, Ubicación, Prioridad, Descripción non-blank after `trim` and <= 65535 UTF-8 bytes via `TextEncoder`, with a guard when it is missing); `buildBody` returns the keys of Scenario 4/5 with `Number(...)` of parsed ids, `assignee_user_id` only when chosen, `description` untrimmed. `busy` flag drops a second press; while busy Guardar shows "Guardando…" and is disabled with Cancelar and the close button; Escape and overlay clicks do nothing while busy. Outcome by `error.code` only. On success: close without confirm, show the toast (`role="status"`, auto-removed after about 4 s with `setTimeout`), return focus to the trigger, then `onSaved(work_order)`.

**Dirty tracking:** snapshot of the field values after options and `initial` are applied; dirty = any current value differs. Discard confirm is a second `w3-modal` (`role="alertdialog"`), default focus on "Seguir editando".

**Wiring in `work-orders.js`** (minimal edit): after the DOM wiring guard, for each `[data-action="new-manual"]` add one click listener calling `HM.workOrderForm.open({mode:'create', trigger: button, onSaved: reloadAfterSave})` when `HM.workOrderForm` exists. `reloadAfterSave` calls `load()`; if a load is in flight (`busy`), it sets a `reloadPending` flag and `load()` runs once more when the current one settles, so the new order is never missing. `#hm-fab-ai` and "Ver" stay without listeners.

**Markup in `work-orders.html`:** only the extra `<script src="assets/js/work-order-form.js" defer></script>` between `shell.js` and `work-orders.js`. Shell block untouched.

**CSS (`app.css`, new "Work order form" section, tokens only, no edits to existing rules):** dialog header `#009688` with white bold uppercase title >= 18.66px, icon `assignment`, close button `close` (44px, visible focus); body scrolls (`max-height` about 90vh), footer light (`#f5f7f8`-like neutral from DESIGN.md) with "Cancelar" secondary and "Guardar" `.hm-button-primary` + `save` icon; one-column grid by default; a new `@media (min-width: 993px)` block (separate from the shell's first one) gives two columns with `.hm-field-wide` (description) spanning both and `max-width: 720px`; red asterisk `.hm-required` (`#C62828`, `aria-hidden`, with the label text also carrying a visually clear "obligatorio" via `aria-required="true"` on the control); `.hm-toast` bottom centre above the FAB; `.w3-modal` shown by setting `style.display = 'block'`. Reuse `.hm-field`, `.hm-label`, `.hm-input`, `.hm-field-error`, `.hm-panel-danger`, `.hm-state`, `.hm-spinner`; every control has a `<label for>`. Check contrast against DESIGN.md.

## Expected File Changes

- `public/assets/js/work-order-form.js`: create.
- `public/work-orders.html`: modify (one `<script>` only).
- `public/assets/js/work-orders.js`: modify (listeners on `new-manual`, `reloadPending`).
- `public/assets/css/app.css`: modify (new section and a new 993px media block; existing rules intact).
- `tests/ui/work_order_form_test.php`: create (connection-free static checks, local `wof_` helpers).
- `tests/fixtures/ui/work_order_form_harness.js`: create (node built-ins only; vm; fake DOM with `document.body`, `createElement`, selects with options/`value`, `focus`, `style`, listeners; scripted `HM.api.post`; fake `TextEncoder`/timers if the vm lacks them).
- `tests/fixtures/ui/work_orders_harness.js`: modify (the two `new-manual` buttons now get exactly one listener each and open the form; "Ver" and the FAB stay inert; `HM.workOrderForm` stubbed; reload-after-save incl. `reloadPending`).
- `tests/ui/work_order_list_test.php`: modify narrowly ((e) head scripts include `work-order-form.js` deferred; (f) `addEventListener` count 1 -> 2, comment says the new-manual wiring; (c) stays: buttons still have no `href`/`disabled`/`onclick`).
- `tests/ui/app_shell_test.php`: modify narrowly ((f) expected head scripts for `work-orders.html`: `auth.js`, `shell.js`, `work-order-form.js`, `work-orders.js`).
- `tests/ui/frontend_js_test.php` (new harness `OK <n>`, n >= 80), `tests/ui/frontend_serving_test.php` (`work-order-form.js` served as JS): modify.
- `ARCHITECTURE.md`, `DESIGN.md`, `docs/risks-and-open-questions.md`, `feature_list.json` (this entry only), `PROGRESS.md` (append only this section).

## Visual Design Impact

- UI involved: yes. Source `DESIGN.md` (Dialogs, Components "Work order form", "Errors", States: saving, validation, success, discard) and core screen 5b; Stitch `05-new-work-order.png` for field order and the desktop two-column look only (ignore "Adjuntos", "Tomar foto", the create-time "Estado").
- Screens/states: form dialog (loading, loaded, validation, saving, error, load failure), discard confirm, toast.
- New design artifact: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Layout (`work-order-form.js`, new harness); Frontend: a "Work order form" bullet (interface, options (priorities from `get-priorities`), outcome copy, create-only, reload-after-save); the Work order list bullet no longer says "Nuevo parte" is inert; Verification lists the new tests.
- `DESIGN.md`: update core screen 5b with built facts (optgroup location select, Técnico "Sin asignar", fixed field messages, toast, discard dialog, row highlight not built).
- `CONSTRAINTS.md`: update only if the implementer judges it durable: "the frontend's priority code -> name map is pinned to `db/schema.sql` by a test" (superseded 2026-12-07: no fixed map exists, options come from `get-priorities`). Otherwise not needed. `AGENTS.md`: not needed.
- `docs/risks-and-open-questions.md`: add "Work order form not yet checked in a browser" until the manual steps pass.

## Implementation Plan

1. CSS section, then `work-order-form.js` (pure helpers first, DOM after), then the `work-orders.html` script and `work-orders.js` wiring.
2. Harness and static test; narrow edits to the other tests; run `php tests/run.php tests/ui/`.
3. Gate, smoke, negative checks, docs, `feature_list.json` evidence, `PROGRESS.md`.

## Implementation Tasks

- [ ] `work-order-form.js` per Technical Approach: interface, helpers, options loading, cascade with per-level request counters, priority from L3, validation, submit and outcome, dirty/discard, toast, focus handling, `mode !== 'create'` returns `null`.
- [ ] `work-orders.js` wiring and `reloadPending`; `work-orders.html` script tag.
- [ ] `app.css` form section; contrast check.
- [ ] `work_order_form_harness.js` (>= 80 assertions): endpoints and bodies (`get-level-2-typologies` with `{level1_typology_id: <int>}`, etc.); `parseId` table (`"5"`, `"05"`, `"0"`, `""`, `"1e3"`, `"9007199254740993"`, `"abc"`); optgroup grouping and orphan type; L1 change resets L2/L3 and reloads L2, L2 change resets L3, stale response ignored; L3 sets priority, user override kept until the next L3 choice, unknown default code leaves it; exact request body without and with assignee (no status/creator/L1/L2 keys, integer ids, untrimmed description); `validate` table incl. description 65535 vs 65536 bytes and whitespace-only; `outcome` table (200 valid, 200 without id, `VALIDATION_ERROR` with known/unknown/missing `fields`, `NETWORK_ERROR`, `BAD_RESPONSE`, `INTERNAL_ERROR`, `UNAUTHENTICATED` -> `redirect`, unknown code); server `message` never in the DOM; saving state disables Guardar/Cancelar/close and ignores Escape and a second press (one request); success closes, toast text and role, `onSaved` called once with the work order, trigger focused; failure keeps values and re-enables Guardar; load failure + Reintentar (one retry at a time); discard flow (clean closes silently; dirty asks; Seguir editando / Descartar); `initial` applied (L3 chain, priority, description) and invalid initial ids ignored; `mode: 'edit'` returns `null`; double `open()`; markup injection (`<img onerror=x>` in names and description) only as text, throwing `innerHTML` family; no storage, cookie, console, direct `fetch`.
- [ ] `work_order_form_test.php`: `work-order-form.js` source needs `HM.api.post`, the seven read endpoints, `create-work-order`, `textContent`, `createElement`, `'UNAUTHENTICATED'`; forbids `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, `error.message`, `.status ===`/`!==`, `fetch(`, `Storage`, `XMLHttpRequest`, `console`, `cookie`, `'/api`, `"/api`, `http://`, `https://`, `status_id`, `creator`, `created_at`, `priority_id`, `.sort(`; the source calls `get-priorities` once and contains no fixed priority list (no `PRIORITIES`, no `LOW`/`MEDIUM`/`HIGH` or Baja/Media/Alta literals; supersedes the earlier schema-pinned map); `work-orders.html` head order and `work-order-form.js` not loaded by other pages; `app.css` has the form classes, `.hm-required`, `.hm-toast` and a 993px block with two columns; no `<input`/`<select`/`<form` added to `work-orders.html`.
- [ ] Narrow edits to the five existing tests listed above; docs; `feature_list.json` (this entry only); `PROGRESS.md` (append only).

## Verification Plan

- Database (once): `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf -e "CREATE DATABASE IF NOT EXISTS hm_ui_create_work_order_manual CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"`; confirm `db.name` through `App\Config` printing only that value. Never `cat`, `grep`, `head` or `tail` `config/config.php`; never print secrets.
- `php tests/run.php tests/ui/` and `./init.sh`: exit 0, `== Gate passed ==`, all harnesses print `OK <n>` (node on PATH; a SKIP is a finding). `init.sh` stays non-blocking.
- Smoke (no LLM): `php -S 127.0.0.1:8127 -t public` started from a scratchpad script with array-form `proc_open`, stopped in `finally`: GET `/work-orders.html` and `/assets/js/work-order-form.js` -> 200 with the right types; unauthenticated `POST /api/create-work-order` `{}` -> 401 `UNAUTHENTICATED`. With the schema applied and seeded in `hm_ui_create_work_order_manual` through a scratch script calling `App\Db\Seeder::run()` with random in-memory passwords (never real ones), log in over HTTP and post the exact body the form builds (with and without assignee) to confirm 200 and `ASSIGNED`/`PENDING`, then re-apply the schema. Port 8127 free afterwards, no leftover `php.exe` of this session.
- Negative checks (temporary, restored sha256-identical; each must fail a test): (a) `innerHTML` in `work-order-form.js`; (b) `error.message` shown; (c) L1 change not resetting L3; (d) priority not set from L3; (e) body includes `status`; (f) Guardar not disabled while saving; (g) `outcome` branching on `result.status`; (h) a root-absolute `/api/...`; (i) `get-priorities` call removed from the initial load; (j) `new-manual` listener removed from `work-orders.js`; (k) FAB or "Ver" gets a listener.
- **Manual browser check: PENDING, not done (no browser in this session). Never mark it done.** Steps for the user: apply `db/schema.sql` to `hm_ui_create_work_order_manual`, then `php db/seed.php` with real passwords in `config/config.php` `seed.technician_passwords`; `php -S 127.0.0.1:8127 -t public`, open `http://127.0.0.1:8127/login.html`, log in, open "Partes de trabajo".
  1. 360px (DevTools device toolbar), press "Nuevo parte": dialog with "NUEVO PARTE" header, one column, order L1, L2, L3, Ubicación, Prioridad, Técnico, Descripción, red asterisks on all but Técnico, no Estado, footer "Cancelar" / "Guardar" visible, no horizontal scroll.
  2. Choose L1, L2, L3, then change L1: L2 and L3 return to their placeholder (L3 disabled) and L2 lists only the new L1's options; choose L2, L3, change L2: only L3 resets.
  3. Choose an L3: Prioridad changes to its default (compare with the `get-level-3-typologies` response in Network); change it manually, then choose another L3: it is set again.
  4. Fill location and description, leave Técnico empty, "Guardar": button shows "Guardando…", dialog closes, toast "Parte #<id> creado", the list shows the order on top with status "Pendiente" and "Sin asignar". Repeat with a Técnico: status "Asignado", their name.
  5. Validation: press "Guardar" empty: "Campo obligatorio" under each required field, focus on L1; whitespace-only description is rejected. Force a server 422 (DevTools: edit a select option value to an unknown id, or block `create-work-order` for the network error) and check the fixed messages, no server text.
  6. Discard: type something, press Escape: "¿Descartar los cambios?"; "Seguir editando" returns, "Descartar" closes. Untouched form closes silently.
  7. 1200px: two columns, Descripción full width, dialog not wider than about 720px. Press "Nuevo parte" in the empty state (fresh schema) and save: list appears. "Ver" and "Nuevo con IA" still do nothing.
  8. After merge repeat 1, 4 and 7 at `http://localhost/devexpertai/`.
- E2E: no browser E2E harness exists; the vm harness, static tests and the `php -S` smoke stand in; the manual steps cover rendering.

## Evidence To Capture

- `php tests/run.php tests/ui/` and `./init.sh` totals and exit codes; every harness `OK <n>` line.
- Negative checks (a)-(k), each with its failing test, restored sha256-identical.
- Smoke lines on 8127 (statuses, codes, counts only; never tokens or passwords), port free, no leftover `php.exe`.
- Manual steps recorded as PENDING in `feature_list.json` evidence and `PROGRESS.md`; the statement that `config/config.php` secrets were never read and only `hm_ui_create_work_order_manual` was touched.

## Validator Checklist

- [ ] Scope: only the listed files; shell block, `auth.js`, `shell.js`, `dashboard.js`, `index.html`, PHP, DB untouched; no edit mode, status field, attachments, AI call; FAB and "Ver" inert.
- [ ] Field order, required asterisks, no Estado; cascade resets; priority from the L3 default and editable; two columns at >= 993px, one at 360px.
- [ ] Request body has only the five contract keys, ids are integers from loaded lists; no status/creator/L1/L2 keys.
- [ ] Spanish loading, error and per-field messages come from `error.code` / `error.fields` keys; `error.message` never shown; Guardar disabled while saving; success closes, toasts and reloads the list (also when a load was in flight).
- [ ] Frontend rules: guard in `<head>`, `HM.api.post` only, branch on `error.code`, `textContent` only, relative URLs, vendored assets only, no storage/cookie/console.
- [ ] Interface documented; `mode: 'edit'` returns `null`; `initial` works for create.
- [ ] Tests pass with node (no SKIP); negative checks fail as stated; gate passes.
- [ ] No secret read or printed, no LLM call; manual checks recorded as PENDING, not claimed.
- [ ] Only this `feature_list.json` entry changed; `PROGRESS.md` append-only.

## Open Questions

- **Priority names in the frontend** (resolved by user decision 2026-12-07): the form loads them from `get-priorities` (feature `api-get-priorities`); the earlier fixed map is removed.
- **Location select shape** (default taken): one "Ubicación" select grouped by location type, not a separate "Tipo de ubicación" select (keeps the Stitch field order).
- **Timeout/duplicate save:** a `NETWORK_ERROR` after a request timeout may hide a save that succeeded; the copy only says to retry. Accepted for the PoC (no idempotency key in the API).
- **Row highlight and focus trap** deferred (listed in Non-Goals).
