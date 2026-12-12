# Feature Implementation Spec: Edit work order screen

## Source Feature

- `id`: ui-edit-work-order
- `area`: ui
- `depends_on`: ui-work-order-detail, api-update-work-order (both accepted)
- `status`: not_started at planning time (`feature_list.json` `user_visible_behavior` already rewritten by the orchestrator: Editar is a row icon button in the list; closed rows show none)
- `source`: `feature_list.json`
- Worktree: branch `feature/ui-edit-work-order` (base `poc-mvp`), database `hm_ui_edit_work_order` only, manual dev server port **8130**.

## Goal

From the work order list, an "Editar" icon button on every open row (cards and table, third after "Ver" and "Histórico") opens the work order form (5b) in `edit` mode, titled "Editar parte", filled with the order's current values. The user changes location, typology (L1/L2/L3), priority, assignee and status, presses "Guardar" and the list shows the result. The status select offers only what the lifecycle allows. The lifecycle and the closed flag stay in PHP and the `statuses` table: the API now sends them as data and the JavaScript never names a status code or a status name. Closed orders show no Editar button.

## Non-Goals

- Editing description, creator or created date (shown read-only, never sent); reopening closed orders; the SOLVING back-move (stays as decided in `api-update-work-order`, open question in `docs/risks-and-open-questions.md`); optimistic concurrency tokens; a new route; any MCP or read-tool change (ADR 0002); Editar inside the detail dialog (user decision); highlighting the edited row; a focus trap.
- Changes to create mode behaviour, the AI Prefill dialog or `ai-prefill.js`.

## Job Story

When I see an open work order in the list and its assignee, status or location is wrong or has moved on,
I want to press Editar, change it in the form and see the list update,
so the order reflects reality and its history records each status change.

## Users And Permissions

Any technician with a session edits any open order (one role). The token user is the acting user (server side). Closed orders (`status.is_closed`) cannot be edited: no button, and the form refuses them if opened from a stale list.

## Key Design Decisions (read first)

**D1. One source of truth, additive API, MCP untouched.** `WorkOrderLifecycle` (PHP) gets small public pure helpers derived from its own tables and `resolve()`; the `statuses` table owns `is_closed` and the names. The two read endpoints add fields; `WorkOrderCatalog` and every MCP read tool output stay byte-identical (the enrichment is done in `src/WorkOrder/`, called from the two route closures, not in `src/Catalog/`). Reason: `get_work_order` / `list_work_orders` are for MCP clients and the LLM provider; lifecycle hints are a UI concern, the tools tests keep passing untouched. Consequence documented in ARCHITECTURE: `update-work-order` still answers with the plain catalog shape (no `is_closed`, no `lifecycle`; its accepted test pins equality with `WorkOrderCatalog::workOrder()`); the UI does not use its payload beyond `id` and reloads the list.

**D2. Fields.**
- `get-work-orders` items and the `get-work-order` detail: `status` becomes `{code, name, is_closed}` (`is_closed` JSON boolean from `statuses.is_closed`, added after `name`).
- `get-work-order` only: a final key `lifecycle`, `null` for a closed order, else
  `{"statuses": [{"code","name","assignee"}...], "implicit": {"assign": <code|null>, "unassign": <code|null>}}`.
  `statuses` = the current status first, then every status the lifecycle allows from it, in `statuses.sort_order` after the current one; `name` from the table; `assignee` is `"required"` (ASSIGNED, SOLVING, SOLVED), `"forbidden"` (PENDING) or `"any"` (CANCELLED), the assignee invariant of that status. `implicit.assign` = the status the server derives when an assignee is set and no status is sent (PENDING gives ASSIGNED, otherwise null); `implicit.unassign` likewise (ASSIGNED gives PENDING, otherwise null). The names `required|forbidden|any` and the `lifecycle` shape are the only vocabulary the JS knows.
- PHP helpers in `WorkOrderLifecycle` (additive; `resolve()` behaviour unchanged, exhaustive table test must still pass): `nextStatuses(string $current): list<string>` (from `ALLOWED`, `[]` for closed/unknown), `assigneeRule(string $code): string`, `implicitOnAssign(string $current): ?string` and `implicitOnUnassign(string $current): ?string` (both implemented by calling `resolve()` and returning the target only when it differs from the current status, `null` when equal or when it throws, so there is no second copy of the rules).
- New `src/Catalog/StatusCatalog.php` (read-only, `SELECT id, code, name, is_closed FROM statuses ORDER BY sort_order`, explicit columns, no I/O; subject to the existing `src/Catalog/` scan) and `src/WorkOrder/WorkOrderEditHints.php` (`fromConfig`, `forList(array $items): array`, `forDetail(array $item): array`; one `statuses()` read per call, status of an item looked up by `code`; a code missing from the table gets `is_closed` true and `lifecycle` null: fail-safe, no Editar). It never writes. Routes `get-work-orders` and `get-work-order` call it after the catalog (still lazy: requiring `routes.php` loads no config and no class; 404 path unchanged and before the hints).

**D3. Presenting implicit transitions and invariants (avoid avoidable 409s; server stays authoritative).** The form always sends the status explicitly when it differs from the current one, so the user sees exactly what will happen:
- Status select = `lifecycle.statuses` filtered to the options whose `assignee` rule fits the assignee currently selected (`required` needs one, `forbidden` needs "Sin asignar", `any` always). Unavailable options are omitted, not shown disabled. A one-line hint under the select ("Algunos estados dependen de que haya un técnico asignado o no.") is shown while at least one option is omitted.
- After an assignee change, if the selected status is no longer available: select the current status if available, else `implicit.assign` / `implicit.unassign` (by direction) if available, else leave it and let the server answer. Examples: PENDING order, pick a technician: the select moves to the `implicit.assign` option (the current one, forbidden, vanished); ASSIGNED order, pick "Sin asignar": it moves to `implicit.unassign`; unassigned again after reassigning: back to the current status.
- "Sin asignar" is disabled in the assignee select when the selected status is `required` and either it is not the current status or `implicit.unassign` is null (SOLVING order, or ASSIGNED with SOLVING chosen): the unassign-while-solving 409 cannot be produced from the UI.
- Valid but not yet available choices (SOLVING needs a technician first) simply appear once one is selected. The rules are computed by a pure exported helper so the harness tests them without DOM.
- The server remains the judge; the rest (stale data, races) surfaces as the 409 handling below.

**D4. PATCH body.** `{id, ...changed}` built by a pure helper from the values loaded (snapshot) and the current controls: `location_id`, `level3_typology_id`, `priority` (code), `assignee_user_id` (integer or `null` for "Sin asignar", compared with the stored assignee), `status` (code). Only keys whose control value differs from the loaded value are present; `description`, creator, `created_at`, `user_id` and L1/L2 are never sent. Justification: PATCH semantics of the API plus the server rule "L3 changed and no priority given resets the priority": untouched priority is not sent, a touched one (the form already shows the new L3's default after an L3 change, as in create) is sent explicitly. If no key changed, "Guardar" sends nothing, closes the dialog and shows no toast and no reload (nothing was saved).

**D5. Form module changes are the narrowest possible.** `open()` accepts `mode: 'create'` (path byte-for-byte as today: same `ORDER`, same `validate(values)` result, same body, same `outcome(result)` default) or `mode: 'edit'` with `workOrderId` (integer >= 1, else `null`, no request). Edit-only pieces are added next to the create code and selected by `mode`; the header comment of `work-order-form.js` and ARCHITECTURE describe the new mode, the `onStale` option and the new pure helpers. Details in Technical Approach.

## Acceptance Scenarios

1. **Editar appears only on open rows.** Given the list with open and closed orders (`status.is_closed` false/true), when it renders, then every open row (card and table) has a third 44px button after Ver and Histórico with `data-action="edit-work-order"`, `data-work-order-id`, `aria-label` and `title` both "Editar parte #<id>", icon `edit`; closed rows have none. A row whose `is_closed` is missing or not a boolean is treated as closed (no Editar).
2. **Edit status and assignee at 360px.** Given an open PENDING order, when I press Editar, then the dialog "Editar parte" loads (get-work-order plus the option lists), shows all fields filled, the description/creator/created date read-only, and the status select with the current status only plus allowed next statuses that fit "Sin asignar". When I pick a technician the status moves to the derived one and SOLVING-type options appear; Guardar sends `{id, assignee_user_id, status}`, the dialog closes, the toast "Parte #<id> actualizado" shows, the list reloads with the new assignee and status, and focus is on that row's Editar button.
3. **Closed order.** Given SOLVED or CANCELLED orders, then the list offers no Editar and no way to open the form; if one is opened from a stale list (server now closed) the dialog shows the fixed notice "El parte está cerrado y ya no se puede modificar." with only "Cerrar".
4. **Unassign.** ASSIGNED order, "Sin asignar" chosen: status switches to the PENDING option, body `{id, assignee_user_id: null, status}`. SOLVING order: "Sin asignar" is disabled.
5. **Conflict.** If the server answers `INVALID_STATUS_TRANSITION` or `WORK_ORDER_CLOSED`, the dialog stays open with the fixed panel message and a "Recargar" button; the list reloads in the background. `WORK_ORDER_NOT_FOUND`: fixed message, no "Recargar".
6. **Validation / network.** `VALIDATION_ERROR` marks the failing fields with fixed copy and focuses the first; network or other errors show the existing fixed retry copy; the form stays editable.
7. **Create mode unchanged** (all existing create-mode tests pass untouched, except the pins listed under Tests that mention `mode: 'edit'`).
8. **API.** `get-work-orders` items and `get-work-order` carry `status.is_closed`; the detail carries `lifecycle` as above; MCP read tools return exactly what they returned before.

## Repository Research

### Files Inspected

- `docs/specs/api-update-work-order.md` (contract, 409 codes, lifecycle engine, implicit transitions), `docs/domain-model.md` "States and Lifecycles", `CONSTRAINTS.md`, `docs/specs/ui-work-order-detail.md` "Change 2026-12-09" (Editar decision, shared dialog slot, tooltips), `DESIGN.md` screens 3, 4, 5b, 6, `ARCHITECTURE.md` (grep of Frontend bullets), `feature_list.json` entry.
- `public/assets/js/work-order-form.js` (whole file: `open()` returns `null` unless `mode === 'create'`; module-level `ORDER`; `applyInitial`, `outcome`, `validate`, `buildBody`; the form does not use the dialog slot), `public/assets/js/work-orders.js` (whole file: builders `viewButton` / `historyButton`, delegated click listener, `reloadAfterSave` returns nothing, cards and table both rendered), `public/assets/js/status-history.js` (`claimDialog`, `dom`), `public/assets/js/work-order-detail.js` (open pattern).
- `src/WorkOrder/WorkOrderLifecycle.php` (`ALLOWED`, `NEEDS_ASSIGNEE`, `resolve()`), `src/Catalog/WorkOrderCatalog.php` (shared item shape, no `is_closed` in `SELECT_FROM`, `workOrder()` used by the route, `UpdateWorkOrderHandler` and `WorkOrderTools`), `src/Api/routes.php`, `db/schema.sql` (`statuses.is_closed`, `sort_order`).
- Tests grep: `tests/fixtures/ui/work_order_form_harness.js:447` (`open({mode:'edit'})` is `null`), `tests/ui/work_order_form_test.php` (e) forbids `"mode: 'edit'"` in `work-orders.js` (must be changed), `tests/api/work_order_detail_test.php` (exact `detailKeys` and body equality with the catalog), `tests/api/work_order_list_test.php` (route output equal to `workOrders()`).
- Not inspected: `app.css` in full, the fake-DOM internals of the harnesses (implementer reads `work_order_form_harness.js` and `work_orders_harness.js` first), `src/Tools/*` bodies (only that they call `workOrder()` / `workOrderPage()`).

### Existing Patterns To Follow

- Pure functions exported for the node harness; DOM only with `createElement` / `textContent`; one shared dialog slot (`HM.statusHistory.claimDialog()`, resolved at call time since `status-history.js` loads after the form); `HM.api.post` through the form's `call()` wrapper; branch on `error.code` only.
- Handler-style classes in `src/WorkOrder/`; catalogs read-only in `src/Catalog/`.

### Current Gaps

- The API gives the UI neither `is_closed` nor allowed next statuses; `reloadAfterSave` returns no promise (focus after reload needs one); no edit mode in the form.

## Technical Approach

### PHP

1. `WorkOrderLifecycle`: add the four public helpers (D2) and make `resolve()` keep its exact behaviour (it may use the same constants). Add a doc line about the UI hints.
2. `StatusCatalog` + `WorkOrderEditHints` (D2). `forList` appends `is_closed` to each `status`; `forDetail` also appends `lifecycle`. `lifecycle.statuses[0]` is the current status; the remaining entries come from `nextStatuses()` mapped to the table rows (`name`) in `sort_order`.
3. `routes.php`: `get-work-orders` -> `['work_orders' => $hints->forList($catalog->workOrders())]`; `get-work-order` -> `['work_order' => $hints->forDetail($workOrder)]` after the existing 404 check. Update the route comments. No new route.
4. Update `tests/api/work_order_list_test.php`, `tests/api/work_order_detail_test.php` (and any other test asserting those two bodies, found with grep for `get-work-orders` / `get-work-order'`): expected = catalog output plus the additive fields; add new assertions. Do not touch `tests/mcp/`, `tests/tools/` or the update test.

### Work order list (`work-orders.js`, `work-orders.html` unchanged)

- `row()` adds `closed: item.status.is_closed !== false` to the view row (only an explicit `false` is open); `parse` / `view` otherwise unchanged. `editButton(r)` same as `viewButton` (icon `edit`, `data-action="edit-work-order"`, `aria-label` = `title` = "Editar parte #<id>"), appended after the history button in `card()` foot and in the table actions cell, only when `!r.closed`.
- The delegated listener (count stays 3) handles `edit-work-order`: `HM.workOrderForm.open({mode:'edit', workOrderId:id, trigger:button, onSaved:edited, onStale:reloadAfterSave})` when the module exists (no-op otherwise, no throw), with the same id rule as the other actions.
- `reloadAfterSave()` now returns a Promise resolved when the reload that includes the save has finished (also when it had to be queued behind a running load; never rejects). `edited(order)` calls it, then `focusAction('edit-work-order', id, kind)` where `kind` is 'cards' or 'table' by whether the trigger was inside an `li` or a `tr` (both layouts are always in the DOM, only one is visible): focus that row's Editar button of the same layout; if it no longer exists (order became closed or the list shows an error) focus, in order, the same row's Ver button, `#list-retry` when the error panel is shown, else the first `[data-action="new-manual"]`. Exposed as `HM.workOrders.focusAction` for the harness.

### Form (`work-order-form.js`, edit mode)

- Copy (fixed Spanish): `titleEdit` "Editar parte"; toast `Parte #<id> actualizado`; labels `status` "Estado", `createdBy` "Creado por", `createdAt` "Creado"; `statusHint` (D3); server copy `status` "Selecciona un estado válido."; `closed` "El parte está cerrado y ya no se puede modificar."; `notFound` "No se encontró el parte de trabajo."; `transition` "El estado del parte ha cambiado y ese cambio ya no está permitido. Recarga los datos."; `reload` "Recargar". No status name or code appears in the file.
- Skeleton: the same dialog; header icon `assignment`, title `h2#hm-wof-title` "Editar parte". Edit grid order: Tipología 1, 2, 3, Ubicación, Prioridad, Estado, Técnico, then read-only blocks Creado por, Creado (`HM.workOrders.formatDate` / `fullName` at call time, falling back to the em dash), Descripción (full width, `white-space: pre-wrap`, one text node, not a form control: no textarea in edit mode, so nothing about it can be sent). `EDIT_ORDER` = level1, level2, level3, location, priority, status, assignee for validation, focus and the dirty check; create keeps `ORDER`.
- Open: in edit mode claim the slot with `HM.statusHistory.claimDialog()` when it exists (a second edit open or an open detail/history returns `null`), release it in `close()`; create mode does not touch the slot (unchanged). Load: the five existing option requests plus `get-work-order {id}` in parallel, one `retry` path. Outcomes: any `UNAUTHENTICATED` -> stay as is (login redirect); `WORK_ORDER_NOT_FOUND` -> notice `notFound`, no Reintentar; order closed (`status.is_closed !== false` or `lifecycle` not an object) -> notice `closed`, no Reintentar, and `onStale()` is called; other failure or a malformed payload -> existing `loadFailed` + Reintentar. Notices reuse the load-error panel with only "Cerrar" usable.
- Fill: build `initial` from the order (L1/L2/L3 ids, location id, priority code, assignee id) and reuse `applyInitial()` (the cascade loads L2/L3 per parent; the last step sets priority after `level3Changed`, as in create). Edit-mode guard: after filling, every one of level1..location, priority and a non-null assignee must show the order's value; if any is missing from its list the load fails (`loadFailed`): never leave a select blank that would later be sent as a change (a missing assignee would otherwise become an accidental unassign). Then set the status select by D3 and take the snapshot (including the status code and the original assignee).
- Behaviour: `level3Changed` keeps prefilling priority from the L3 default (domain rule); `assignee` and `status` change handlers call the pure `statusRules(lifecycle, assigneeValue, selectedCode, currentCode)` -> `{options: [{code,name}], selected, unassignDisabled, hint}` and rebuild the status options / disable the "Sin asignar" option (D3). Exposed pure helpers: `statusRules`, `buildPatch(snapshot, values, lifecycle)` (D4), `validate(values, 'edit')` (required L1..L3, location, priority, status; no description rule), `outcome(result, 'edit')` (default stays create).
- Save: validate, `setBusy(true)`, `call('update-work-order', patch)`; no keys -> close silently. `outcome(result, 'edit')` maps: ok with `work_order.id` integer -> saved; `UNAUTHENTICATED` -> redirect; `NETWORK_ERROR` -> `network`; `VALIDATION_ERROR` -> per-field fixed copy for keys `location_id`, `level3_typology_id`, `assignee_user_id`, `priority`, `status`, panel `reviewFields`, focus first by `EDIT_ORDER`; `WORK_ORDER_CLOSED` -> panel `closed`, `stale`; `INVALID_STATUS_TRANSITION` -> panel `transition`, `stale`, with "Recargar" in the panel; `WORK_ORDER_NOT_FOUND` -> panel `notFound`, `stale`, Guardar hidden, no "Recargar"; anything else -> `generic`. For `stale` outcomes call `onStale()` once (the list reloads behind the dialog). "Recargar" re-runs the order load for this dialog (discarding the edits; a closed result shows the `closed` notice). The message never comes from `error.message`.
- Success: release the slot, close, toast `Parte #<id> actualizado`, then `onSaved(workOrder)`; focus is handled by the list (`edited`), the form itself does not focus the trigger in edit mode because the trigger is rebuilt by the reload. Discard confirmation ("¿Descartar los cambios?") on Cancelar / close / Escape / overlay when any edit field differs from the snapshot, and the saving lock (Guardar, Cancelar, close disabled while busy), exactly as in create.
- `textContent` only; relative URLs; no storage / cookie / console; the file must not contain `PENDING`, `ASSIGNED`, `SOLVING`, `SOLVED`, `CANCELLED` or the Spanish status names (also checked in `work-orders.js`).

### CSS (`app.css`)

`.hm-wof-readonly` (label/value, muted background, wrapped, pre-wrap for the description), `.hm-wof-hint` (small muted text, AA), keep `.hm-row-button` size 44px; the table actions cell and the card footer must fit three buttons at 360px (flex, gap, no overflow); focus-visible as for the other row buttons.

## Expected File Changes

- `src/WorkOrder/WorkOrderLifecycle.php` modify (helpers); `src/WorkOrder/WorkOrderEditHints.php` create; `src/Catalog/StatusCatalog.php` create; `src/Api/routes.php` modify.
- `public/assets/js/work-order-form.js`, `public/assets/js/work-orders.js`, `public/assets/css/app.css` modify.
- `tests/api/work_order_edit_hints_test.php` create (lifecycle helpers table, StatusCatalog, hints, routes, source scan, MCP unchanged); modify `tests/api/work_order_list_test.php`, `tests/api/work_order_detail_test.php` and any other test that pins those two bodies.
- `tests/ui/work_order_edit_test.php` create (static); `tests/fixtures/ui/work_order_edit_harness.js` create; modify `tests/fixtures/ui/work_orders_harness.js`, `tests/fixtures/ui/work_order_form_harness.js` (line 447 stays valid; add create-unchanged cases), `tests/ui/work_order_list_test.php`, `tests/ui/work_order_form_test.php` ((e) replaces the `"mode: 'edit'"` ban by the new assertions), `tests/ui/frontend_js_test.php` (register the new harness).
- Docs below. No change to `public/*.html`, `db/*`, `src/Tools/`, `src/Mcp/`, `mcp/`, `tests/mcp/`, `tests/tools/`.

## Visual Design Impact

- UI involved: yes. Design source: `DESIGN.md` screens 3, 5b, 6 and Components "Row actions". Screens: list (third row icon), edit dialog (loading, loaded, validation, conflict, closed/not-found notice, saving). New design artifact: no (no Stitch screen; reuse 5b styling).

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Layout lists `StatusCatalog`, `WorkOrderEditHints`, the new tests; API bullets for `get-work-orders` / `get-work-order` (the additive fields, MCP unchanged, update response unchanged and why); Work order list bullet (Editar, `closed`, `reloadAfterSave` promise, `focusAction`); Work order form bullet (edit mode, `workOrderId`, `onStale`, slot, pure helpers); tests lines.
- `DESIGN.md`: update screen 3 (third button built, tooltip, hidden for closed), screen 6 (built behaviour: read-only blocks, status/assignee rules, conflict panel, toast), Components "Row actions".
- `CONSTRAINTS.md`: update with one rule: frontend code **MUST NOT** name status codes or status names or encode lifecycle rules; closed state and allowed next statuses come only from the API (`status.is_closed`, `lifecycle`), computed by `WorkOrderLifecycle` / the `statuses` table; enforced by the static scan. Reason: one source of truth (user decision for this feature).
- `docs/risks-and-open-questions.md`: update only to note the edit UI shipped and the SOLVING back-move question is unchanged. `AGENTS.md`: not needed. `docs/domain-model.md`: not needed.

## Implementation Plan

1. PHP: lifecycle helpers + their table test, `StatusCatalog`, `WorkOrderEditHints`, routes, fix the two pinned API tests, `php tests/run.php api` and `tests/mcp tests/tools` untouched and green.
2. List: `closed`, Editar buttons, delegated action, promise reload, `focusAction`, harness and static tests.
3. Form edit mode and the new harness; CSS; docs; gate; manual check.

## Implementation Tasks

- [ ] `WorkOrderLifecycle` helpers (`nextStatuses`, `assigneeRule`, `implicitOnAssign`, `implicitOnUnassign`); test: for all 5 statuses the helpers agree with `resolve()`, every `nextStatuses` target resolves OK with a fitting assignee, closed codes give `[]` / `null`.
- [ ] `StatusCatalog`, `WorkOrderEditHints`, routes; tests: `is_closed` boolean per status, order, `lifecycle` null for SOLVED / CANCELLED, PENDING / ASSIGNED / SOLVING lifecycles exactly (statuses, assignee rules, implicit), key order, 404 still before hints, routes lazy, `src/WorkOrder` scan (no Spanish status names, no `echo`, `SELECT *`, writes only where already allowed), `get_work_order` / `list_work_orders` output equals the catalog output (no `is_closed`, no `lifecycle`).
- [ ] `work-orders.js`: view row `closed`, `editButton` (cards and table), listener branch, `reloadAfterSave` promise, `focusAction`; update header comment.
- [ ] `work-order-form.js`: edit mode per above; update header comment (mode, `workOrderId`, `onStale`, the PATCH body, copy, helpers).
- [ ] CSS, then docs (ARCHITECTURE, DESIGN, CONSTRAINTS, risks), `feature_list.json` evidence and `PROGRESS.md` only at the end.

## Verification Plan

- `./init.sh` (Git Bash): 0 failures, `== Gate passed ==`; the existing 487+ tests keep passing (gate may report about 489 before adding new ones); node tests may SKIP only when `node` is absent. DB `hm_ui_edit_work_order` only (create it first, see AGENTS.md).
- `php tests/run.php api`, `php tests/run.php tests/ui/`, `php tests/run.php tests/mcp/`, `php tests/run.php tests/tools/`: 0 failures. No browser, network or LLM in tests (stubbed `HM.api.post`, built-ins only).
- Static (`tests/ui/work_order_edit_test.php`): `work-orders.js` has `edit-work-order`, `'Editar parte #'`, `title` set, `HM.workOrderForm`, `onStale`, `focusAction`, three `addEventListener`; `work-order-form.js` has `update-work-order`, `get-work-order`, `claimDialog`, `titleEdit`, `Parte #' + id + ' actualizado`; neither frontend file contains the five status codes or the Spanish status names, `innerHTML` family, `error.message`, `Storage`, `cookie`, `console.`, `fetch(`, `'/api`; the HTML has no `edit-work-order` markup, no textarea for the description in the edit builder (read-only block class present); CSS classes exist; script order unchanged.
- Harness cases (`work_order_edit_harness.js`, `OK <n>`): (list, in `work_orders_harness.js`) Editar only for `is_closed === false` rows, absent/non-boolean/true give none, with `data-action`, `data-work-order-id`, `aria-label` = `title` = "Editar parte #<id>" in cards and table, third after Ver and Histórico, click opens the form with `{mode:'edit', workOrderId, trigger: button}` and no-op without the module, listener count 3; (form) one `get-work-order {id}` per open, all fields filled including the L1/L2/L3 cascade, location, priority, assignee; description, creator and date as text, no textarea, never in any request; status options exactly from `lifecycle.statuses` filtered by the assignee rules for PENDING, ASSIGNED, SOLVING fixtures (no codes in JS: fixtures may use arbitrary codes such as `S_A`, `S_B` to prove it); assignee pick/clear moves the status per D3 and disables "Sin asignar" for a required status that is not unassignable; PATCH body is `{id}` plus only changed keys (assign: `assignee_user_id` + `status`; unassign: `null`; location only; L3 change sends the prefilled priority; priority only; unchanged -> no request, silent close); `VALIDATION_ERROR` per field and focus, `WORK_ORDER_CLOSED`, `INVALID_STATUS_TRANSITION` (Recargar refetches and refills), `WORK_ORDER_NOT_FOUND`, `NETWORK_ERROR`, `BAD_RESPONSE` / rejected promise / throw, `UNAUTHENTICATED` leaves the form, server text never shown; load failures (missing option in a list, closed order, 404, 500 with Reintentar); stale outcomes call `onStale` once; save locks the buttons, Escape / overlay do nothing while busy, discard confirmation when edited and silent close when untouched; after a save: dialog closed, toast text, `onSaved` called once with the work order, slot released (a detail dialog can open); second edit open and open-while-detail return `null`; list `reloadAfterSave` promise resolves after the load (including queued), focus lands on the same layout's Editar, fallbacks (Ver, retry, Nuevo parte) when it is gone; create mode still passes every existing case and its body has no `status` / `id`.
- Negative checks (temporary, reverted, failing tests recorded): Editar for a closed row; `title` missing; send `description`; send all keys instead of changes; JS names a status code; status options not filtered; skip the slot; ignore `onStale`; PHP helper table diverging from `resolve()`; `is_closed` added to `WorkOrderCatalog` (MCP test must fail).
- Manual (pending, after the gate), only `hm_ui_edit_work_order`, port 8130 (`php -S 127.0.0.1:8130 -t public`; schema + `php db/seed.php` per AGENTS.md; never read `config/config.php`): at 360px and 1200px create several orders (one assigned); Editar on an open PENDING order; assign a technician (status option follows), then SOLVING, then SOLVED, checking the status options and the "Sin asignar" state at each step, the list row and Histórico after each save; a closed order has no Editar; tooltips on the three buttons; Escape and discard flows; a stale case (close the order in another tab, then Guardar). Then XAMPP at `http://localhost/devexpertai/` after merge (relative URLs hold).

## Evidence To Capture

- `./init.sh` summary and per-folder counts, negative checks with failing test names, `git diff --stat` showing `tests/mcp`, `tests/tools`, `src/Tools`, `src/Mcp` untouched, harness `OK <n>` lines, manual check notes (viewport, steps, observed options) or an explicit "pending manual check" line, statement that only `hm_ui_edit_work_order` was touched.

## Validator Checklist

- [ ] Only the files above changed; MCP read tool outputs and tests unchanged; no new route; `update-work-order` unchanged.
- [ ] `is_closed` and `lifecycle` come from `statuses` / `WorkOrderLifecycle`; the JS names no status code or name; unknown or missing flag means no Editar.
- [ ] Editar: row icon only (cards and table, third), exact attributes, never on closed rows, not in the detail dialog.
- [ ] Edit form: title, prefill, read-only description/creator/date never sent, status options exactly from the server data and the assignee rules, PATCH body changed keys only.
- [ ] Error codes handled by `error.code` with fixed Spanish copy; no `error.message`; reload offer; discard and saving lock as in create.
- [ ] After save: toast, list reload, focus on the same Editar (documented fallbacks); one dialog at a time.
- [ ] Create mode unchanged; no libraries, `textContent` only, relative URLs; docs and CONSTRAINTS rule updated; `feature_list.json` and `PROGRESS.md` updated; manual check recorded or listed as pending; nothing committed or pushed by the implementer.

## Open Questions

- None blocking. Decided here: unavailable statuses are omitted (not disabled) with a generic hint; saving with no changes closes silently; the SOLVING back-move stays out (an ASSIGNED order started by mistake can only be cancelled once SOLVING). If the user later wants the back-move it is one `ALLOWED` entry plus the domain diagram, and the UI follows automatically through `lifecycle`.
