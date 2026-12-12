# Feature Implementation Spec: AI creation prefills the form for review

## Source Feature

- `id`: ui-ai-prefill
- `area`: ui
- `depends_on`: ui-create-work-order-manual, api-work-order-inference (both accepted per `git log` / `feature_list.json` at planning time)
- `status`: not_started (at planning time)
- `source`: `feature_list.json`
- Environment (confirmed by the implementer, 2026-12-07): worktree `devexpertai-project-worktrees/ui-ai-prefill`, branch `feature/ui-ai-prefill` (base `poc-mvp`), database `hm_ui_ai_prefill` (created), manual dev server port **8128** (kept; no server needed for the automated checks beyond the `php -S` smoke).

## Goal

Make the floating AI button (`#hm-fab-ai`, `data-action="new-ai"`, on `index.html` and `work-orders.html`) work. It opens DESIGN.md core screen 5a: a small `w3-modal` "Nuevo parte con IA" with one textarea "Descripción del parte", "Cancelar" and "Enviar". "Enviar" posts `get-work-order-inference {description}`; while waiting, the button is disabled and reads "Analizando…" with a spinner. When the request ends, 5a closes and the existing work order form 5b opens (create mode) with the description and whatever fields the AI determined; the rest stay empty, with no highlight, label or message. If the AI call fails in any way except an expired session, 5b opens with only the description. The user reviews, completes and saves through the existing form. This completes the MVP slice.

## Non-Goals

- No PHP, API, schema, seed or config change; no new endpoint. No change to `auth.js` (its 20 s request timeout is kept), `shell.js`, or the shell block.
- No highlight of AI-filled fields, no "IA" label, no notes or "AI could not" message (DESIGN.md "AI-prefilled fields", "AI Prefill failure").
- No voice input, attachments, retry button, abort of an in-flight request, or history of previous descriptions.
- No edit mode, no work order detail, no highlight of the new list row (still deferred).
- No change to the manual flow ("Nuevo parte" still opens an empty form and is not dirty).

## Job Story

When I notice a problem and want to report it quickly from my phone,
I want to describe it in my own words and have the form prefilled,
so I can review, correct and save the work order in a few taps.

## Users And Permissions

- Any logged-in technician. The creator is the token's user (server side). The client sends only `description` to the inference endpoint and never an id, priority or user.
- `UNAUTHENTICATED` from any call: `HM.api.post` leaves for login; the dialog stays as it is meanwhile (no form opens).

## Acceptance Scenarios

### Scenario 1: open 5a
Given the dashboard or the list and a session
When the user presses the floating AI button
Then a dialog (`role="dialog"`, header "NUEVO PARTE CON IA", icon `auto_awesome`, close button) opens with the textarea "Descripción del parte" focused, "Cancelar" and "Enviar" (`auto_awesome` icon) in a light footer. A second press while it is open does nothing. Nothing is requested yet.

### Scenario 2: client validation
When "Enviar" is pressed with a blank (after `trim`) description, or one over 65535 UTF-8 bytes
Then no request is sent; "Campo obligatorio" (or "La descripción es demasiado larga.") shows under the field in the danger colour with `aria-invalid="true"`, focus stays/returns on the textarea, the text is kept.

### Scenario 3: analysing
Given a valid description
When "Enviar" is pressed
Then exactly one `get-work-order-inference` request is sent, body exactly `{"description": <text as typed, untrimmed>}`; "Enviar" is disabled and reads "Analizando…" with a `hm-spinner`; the textarea, "Cancelar", the close button, Escape and overlay clicks are disabled/ignored until the request settles (at most the 20 s `HM.api.post` timeout); a second press sends nothing.

### Scenario 4: prefill success
Given a 200 `{prefill:{location, level1_typology, level2_typology, level3_typology, priority, assignee}}` where each key is an object or `null`
When the request settles
Then 5a closes and `HM.workOrderForm.open({mode:'create', ...})` opens with `initial` built only from the non-null keys: `description` (the typed text), `location_id` (`location.id`), `level1_typology_id`, `level2_typology_id`, `level3_typology_id`, `priority` (`priority.code`), `assignee_user_id` (`assignee.id`). The form applies what exists in its lists (cascade L1 -> L2 -> L3, priority from the L3 default or `initial.priority`); null fields stay at their placeholder ("Sin asignar" for Técnico); no highlight or message. The form counts as changed: Cancelar / close / Escape ask "¿Descartar los cambios?" even if the user touched nothing (DESIGN.md "Discarding changes").

### Scenario 5: nothing determined / unknown room
Given a 200 whose `prefill` values are all `null`, or `location` is `null` because the room does not exist
Then the form opens with the description and the non-null fields only; an empty location select shows no message.

### Scenario 6: AI failure
Given any non-200 result with `error.code` other than `UNAUTHENTICATED` (`AI_PREFILL_UNAVAILABLE` 503, `AI_PREFILL_FAILED` 502, `VALIDATION_ERROR`, `INTERNAL_ERROR`, `NETWORK_ERROR` incl. timeout, `BAD_RESPONSE`, unknown), a thrown/rejected call, or a 200 whose body has no usable `prefill` object
Then it is handled like an all-`null` result: 5a closes, the form opens with only the description, no message of any kind, and the form is dirty as in Scenario 4. The server `error.message` is never shown. Items inside `prefill` that are not objects with an integer `id >= 1` (or a string `code` for priority) are ignored individually.

### Scenario 7: expired session while analysing
Given the request returns `UNAUTHENTICATED`
Then the form does not open and 5a stays in its analysing state while the page leaves for login.

### Scenario 8: discard 5a
Given the textarea is empty
When "Cancelar", the close button or Escape is used (not while analysing)
Then 5a closes silently and focus returns to the FAB. Given the textarea has text, the same actions show the small confirmation "¿Descartar los cambios?" with "Seguir editando" (default focus) and "Descartar" (danger); "Descartar" closes without a request.

### Scenario 9: save from the AI flow
Given the prefilled form is saved
Then the existing save path runs unchanged (`create-work-order`, toast "Parte #<id> creado"). `onSaved` reloads the visible data: on `work-orders.html` through the list's reload (`reloadAfterSave`, so the order appears), on `index.html` through `HM.dashboard.load()` so tile counts update. Focus returns to the FAB.

### Scenario 10: layout
At 360px: dialog nearly full width, controls >= 44px, no horizontal scroll, footer visible; at >= 993px at most about 560px wide. The 5b form behaves as built by `ui-create-work-order-manual`.

## Repository Research

### Files Inspected

- `docs/specs/ui-create-work-order-manual.md` and `public/assets/js/work-order-form.js` (interface `open({mode,trigger,initial,onSaved})`, `initial` applied only to ids in the loaded lists, dirty snapshot taken after `initial`, ids `hm-wof-*`, helpers `validate`/`utf8Length` internals, `call()` wrapper, toast region, `current` single-dialog guard).
- `public/assets/js/work-orders.js` (`load()`, `reloadAfterSave`, `HM.workOrders.load`; exactly 2 `addEventListener`; never mentions `hm-fab-ai`/`new-ai`), `public/assets/js/dashboard.js` (`HM.dashboard.load`, one listener), `public/assets/js/auth.js` (`HM.api.post`, `TIMEOUT_MS = 20000`, no per-call timeout option).
- `public/index.html`, `public/work-orders.html` (FAB `button#hm-fab-ai.hm-fab[data-action="new-ai"]` last in `main`; head scripts), `public/assets/css/app.css` (`.hm-wof-*`, `.hm-toast*`, `.hm-field`, `.hm-field-error`, `.hm-spinner`, `.hm-state`, `.hm-button-primary`, `.hm-fab`, 993px blocks).
- `ARCHITECTURE.md` (Work order inference paragraph: request, response shape, 503/502 codes; Frontend sections), `CONSTRAINTS.md` (frontend rules), `DESIGN.md` (Components, States "AI Prefill failure", "Discarding changes", core screen 5a), `docs/risks-and-open-questions.md` (about 15 s acceptable).
- Tests: `tests/ui/work_order_form_test.php` ((d) forbids the form on `index.html`), `tests/ui/dashboard_test.php` ((d) head scripts, (b) inert FAB markup), `tests/ui/work_order_list_test.php` ((e) head scripts), `tests/ui/app_shell_test.php` ((f) page scripts at line ~281), `tests/ui/frontend_js_test.php`, `tests/ui/frontend_serving_test.php`, `tests/fixtures/ui/work_orders_harness.js` (FAB has no listener), `tests/ui/frontend_static_test.php`.
- Not inspected: Stitch PNGs, `config/config.php` (never read), any live LLM behaviour.

### Contracts that bind this feature

- `get-work-order-inference` (protected): body `{description}`; success `{prefill:{location,level1_typology,level2_typology,level3_typology,priority,assignee}}` with `get-work-orders`-shaped items or `null`; ids are already validated by the backend, but the form still applies them only if they exist in its own lists. Errors 422 / 503 / 502 as listed in ARCHITECTURE.md.
- Frontend rules of CONSTRAINTS.md: guard in `<head>`, only `HM.api.post`, branch on `error.code` (never HTTP status), fixed copy (never `error.message`), `textContent` only, relative URLs, no storage/cookie/console, shell tests (no scripts in `<body>`, head scripts pinned per page).

### Current Gaps

- No 5a dialog; the FAB is inert. `work-order-form.js` has no way to open pre-dirty, and `work-orders.js` does not expose `reloadAfterSave`. Real-browser rendering and a live LLM run cannot be checked by the agent.

## Technical Approach

**New `public/assets/js/ai-prefill.js`** (classic IIFE on `window.HM`, `defer`, loaded after `work-order-form.js` and the page script). It builds its DOM with `createElement`/`textContent`/`setAttribute` on first use (no static markup, shell and markup tests untouched), reusing `.w3-modal`, `.hm-wof-*` header/footer/confirm classes and the `hm-field` classes; only new styles go in a small "AI Prefill dialog" CSS section. At load it wires one click listener on each `[data-action="new-ai"]` (the FAB) calling `HM.aiPrefill.open({trigger})` when `HM.workOrderForm` exists (otherwise the FAB stays inert). Interface for the harness and later reuse:

```
HM.aiPrefill.open({ trigger: HTMLElement, onSaved: fn? }) -> { close() } | null   // null if already open
HM.aiPrefill = { open, validate(text)->{ok,message}, toInitial(description, data)->initial, outcome(result)->{kind:'prefill'|'none'|'redirect', prefill?}, copy }
```

- `validate`: blank after `trim` -> "Campo obligatorio"; UTF-8 length > 65535 -> "La descripción es demasiado larga." (use `TextEncoder` with a guard like the form's `utf8Length`; either export `utf8Length` from `HM.workOrderForm` in a one-line edit, or duplicate the small function, implementer's choice).
- `outcome(result)`: `ok` with `data.prefill` a plain object -> `prefill`; `error.code === 'UNAUTHENTICATED'` -> `redirect`; everything else -> `none`. Never reads `status` or `error.message`.
- `toInitial`: `initial = {description}`; add `location_id`, `level1_typology_id`, `level2_typology_id`, `level3_typology_id`, `assignee_user_id` only from `prefill.<key>` objects whose `id` is an integer >= 1, and `priority` only from a string `code`. Descriptions are passed as typed (untrimmed).
- On `prefill`/`none`: close 5a (no discard prompt, no focus restore to FAB first), then `HM.workOrderForm.open({mode:'create', trigger, initial, markDirty:true, onSaved: pageReload})`. `pageReload` calls, at save time, `HM.workOrders.reloadAfterSave` if it is a function, else `HM.dashboard.load` if it is a function, then the caller's `onSaved`. If `open` returns `null`, nothing else happens.
- The call is `HM.api.post('get-work-order-inference', {description})` wrapped like the form's `call()` (a throw or rejection becomes a `none` outcome). A busy flag drops a second press; a closed flag guards late answers.
- Discard confirm: own small `alertdialog` with ids `hm-aip-*` (ids differ from the form's, only one of the two dialogs is ever open), default focus "Seguir editando".
- Copy (fixed Spanish): "Nuevo parte con IA", "Descripción del parte", "Enviar", "Analizando…", "Cancelar", "Cerrar", "Campo obligatorio", "La descripción es demasiado larga.", "¿Descartar los cambios?", "Seguir editando", "Descartar". A hint line under the textarea is optional; if added, one short sentence ("Describe el problema y la ubicación.") and it must not claim anything about AI results.

**Edits to `work-order-form.js` (narrow):** accept `options.markDirty === true`: store it in the open-state and make `isDirty()` return `true` when it is set (after the snapshot logic; the manual flow is unchanged). Document the option in the file header and keep every existing static rule (no fixed priorities, no `console`, etc.). Optionally export `utf8Length`.

**Edit to `work-orders.js`:** add one line `HM.workOrders.reloadAfterSave = reloadAfterSave;` (no new listener; the `addEventListener` count stays 2).

**HTML:** `work-orders.html` head gets `<script src="assets/js/ai-prefill.js" defer></script>` after `work-orders.js`. `index.html` head gets `work-order-form.js` and `ai-prefill.js` (both `defer`) after `dashboard.js`, order `auth, shell, dashboard, work-order-form, ai-prefill`. Shell block, FAB markup and the two FAB buttons otherwise untouched (FAB keeps no `href`/`disabled`/`onclick`). On the dashboard the form's own toast region is created on demand.

**CSS (`app.css`, new section, tokens only, existing rules intact):** `.hm-aip-dialog` (max-width about 560px at >= 993px, in a new or the existing 993px block only if the shell test (g) still matches its first block: prefer a separate block), textarea at least 120px tall and 44px+ controls, "Enviar" uses `.hm-button-primary` with a `.hm-spinner` inside while analysing, visible focus. Check the white-on-primary contrast against DESIGN.md.

## Expected File Changes

- `public/assets/js/ai-prefill.js`: create.
- `public/assets/js/work-order-form.js`: modify (`markDirty`, header doc, optional `utf8Length` export).
- `public/assets/js/work-orders.js`: modify (expose `reloadAfterSave`).
- `public/index.html`, `public/work-orders.html`: modify (script tags only).
- `public/assets/css/app.css`: modify (new section).
- `tests/ui/ai_prefill_test.php`: create (static checks, local `aip_` helpers).
- `tests/fixtures/ui/ai_prefill_harness.js`: create (node built-ins only, vm, fake DOM like `work_order_form_harness.js`, scripted `HM.api.post` and a stub `HM.workOrderForm.open`).
- `tests/fixtures/ui/work_order_form_harness.js`: modify (markDirty: untouched form asks to discard; default not dirty).
- `tests/ui/work_order_form_test.php` ((d): `index.html` may load the form, must load it once, still not `login.html`; assert `markDirty` documented), `tests/ui/dashboard_test.php` ((d) head scripts list), `tests/ui/work_order_list_test.php` ((e) head scripts), `tests/ui/app_shell_test.php` ((f) page scripts for both pages), `tests/ui/frontend_js_test.php` (new harness `OK <n>`), `tests/ui/frontend_serving_test.php` (`ai-prefill.js` served as JS): modify narrowly.
- `ARCHITECTURE.md`, `DESIGN.md`, `docs/risks-and-open-questions.md`, `feature_list.json` (this entry only), `PROGRESS.md` (append only this section).

## Visual Design Impact

- UI involved: yes. Source `DESIGN.md` (Dialogs, Loading state for AI Prefill, States, core screen 5a) and Stitch `05-new-work-order-with-ai.png` (ignore the "Asistente activo" microphone label).
- States: 5a idle, validation error, analysing, discard confirm; 5b prefilled (no visual difference from manual).
- New design artifact: no.

## Durable Documentation Impact

- `ARCHITECTURE.md`: update. Layout (`ai-prefill.js`, new harness), Frontend: an "AI Prefill dialog" bullet (interface, flow, failure handling, `markDirty`, which pages load it), the form bullet gains `markDirty`, the dashboard/list bullets no longer call the FAB inert.
- `DESIGN.md`: update core screens 2, 3 and 5a with built facts (FAB opens 5a, dialog copy, locked while analysing, failure opens 5b with description only).
- `CONSTRAINTS.md`: not needed (no new durable rule beyond the existing frontend ones). `AGENTS.md`: not needed.
- `docs/risks-and-open-questions.md`: add "AI Prefill UI not checked in a browser / against a live LLM" until the manual steps pass.

## Implementation Plan

1. `work-order-form.js` `markDirty` and `work-orders.js` exposure, with their harness updates.
2. CSS section, then `ai-prefill.js` (pure helpers first, DOM after), then the two HTML pages.
3. New harness and static test, narrow edits to the five existing tests, run `php tests/run.php tests/ui/`.
4. Gate, smoke, negative checks, docs, `feature_list.json` evidence, `PROGRESS.md`.

## Implementation Tasks

- [ ] `work-order-form.js`: `markDirty` option (header doc; dirty even when untouched); manual flow unchanged.
- [ ] `work-orders.js`: `HM.workOrders.reloadAfterSave`; listener count stays 2.
- [ ] `ai-prefill.js` per Technical Approach (FAB wiring, 5a dialog, validate, analysing lock, outcome, toInitial, form open, discard confirm, single-open guard, late-answer guard).
- [ ] `app.css` section; contrast check.
- [ ] `index.html` / `work-orders.html` script tags.
- [ ] `ai_prefill_harness.js` (>= 60 assertions): `validate` table (blank, whitespace, 65535 vs 65536 bytes with multi-byte); `outcome` table (valid, `prefill` missing, array, non-object, `UNAUTHENTICATED` -> redirect, `AI_PREFILL_UNAVAILABLE`, `AI_PREFILL_FAILED`, `NETWORK_ERROR`, `BAD_RESPONSE`, `INTERNAL_ERROR`, unknown, HTTP status ignored); `toInitial` table (all keys, all null, mixed, id `0`/`"3"`/`1.5`/missing, priority non-string, description untrimmed); open + focus; exact request body and endpoint, one request, double press ignored; analysing state (button text, disabled, Cancelar/close/Escape/overlay ignored); success opens the form with `markDirty: true`, trigger and the exact `initial`, 5a removed; failure/none opens it with `{description}` only and no message in the DOM; `redirect` leaves 5a in place and never opens the form; thrown `post` handled; discard flow (empty closes silently and refocuses; text asks; Seguir editando / Descartar sends nothing); `pageReload` calls `HM.workOrders.reloadAfterSave`, else `HM.dashboard.load`, then the caller's `onSaved`; second FAB press while open ignored; no FAB wiring when `HM.workOrderForm` is missing; server `message` and markup (`<img onerror=x>`) only as text, throwing `innerHTML` family; no storage, cookie, console, direct `fetch`.
- [ ] `ai_prefill_test.php`: `ai-prefill.js` needs `HM.api.post`, `'get-work-order-inference'`, `textContent`, `createElement`, `'UNAUTHENTICATED'`, `markDirty`, `[data-action="new-ai"]`; forbids `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, `error.message`, `.status ===`/`!==`, `fetch(`, `Storage`, `XMLHttpRequest`, `console`, `cookie`, `'/api`, `"/api`, `http://`, `https://`, `eval(`, `creator`, `user_id`, `status_id`, `priority_id`; head script order and single load on `index.html` and `work-orders.html`, not on `login.html`; FAB markup unchanged (button, no `href`/`disabled`/`onclick`); `app.css` has the new classes; no `<input`/`<textarea`/`<form` added to either HTML page.
- [ ] Narrow edits to the existing tests and harnesses listed above; docs; `feature_list.json` (this entry only); `PROGRESS.md` (append only).

## Verification Plan

- Database (once): `/c/xampp/mysql/bin/mysql.exe --defaults-extra-file=config/mysql.cnf -e "CREATE DATABASE IF NOT EXISTS hm_ui_ai_prefill CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"`; confirm `db.name` through `App\Config` printing only that value. Never `cat`/`grep`/`head`/`tail` `config/config.php`; never print secrets.
- `php tests/run.php tests/ui/` and `./init.sh`: exit 0, `== Gate passed ==`, all harnesses print `OK <n>` (node on PATH; a SKIP is a finding). `init.sh` stays non-blocking and starts no server.
- Smoke (no LLM, no key needed): `php -S 127.0.0.1:8128 -t public` started from a scratchpad script with array-form `proc_open`, stopped in `finally`: GET `/`, `/work-orders.html`, `/assets/js/ai-prefill.js` -> 200 with right types; unauthenticated `POST /api/get-work-order-inference` `{}` -> 401 `UNAUTHENTICATED`. Automated tests never call a live LLM (CONSTRAINTS).
- Negative checks (temporary, restored sha256-identical; each must fail a test): (a) `innerHTML` in `ai-prefill.js`; (b) `error.message` shown; (c) failure path shows a message or does not open the form; (d) `redirect` opens the form; (e) request body includes extra keys or a trimmed description; (f) Enviar not disabled while analysing; (g) `markDirty` dropped from the form open call; (h) `outcome` branching on `result.status`; (i) FAB wiring removed; (j) script tag removed from `index.html`; (k) `markDirty` ignored in `work-order-form.js`.
- **Manual browser end-to-end check: PENDING (no browser and no LLM key in the agent session). Never mark it done.** Steps for the user (needs `config/config.php` LLM key, schema applied to `hm_ui_ai_prefill`, `php db/seed.php`, `php -S 127.0.0.1:8128 -t public`, log in at `/login.html`), at 360px:
  1. Dashboard -> "Partes de trabajo" list -> FAB: 5a opens, textarea focused; empty "Enviar" shows "Campo obligatorio".
  2. Type "Fuga de agua en el baño de la habitación 205" -> "Enviar": "Analizando…" with spinner, controls locked, ~15 s tolerated; 5b opens with description, typology chain, location, priority and possibly technician filled, others empty, no highlight or message; Escape asks to discard even untouched.
  3. Review, change a field, "Guardar": toast "Parte #<id> creado", the list shows the order (and from the dashboard the tile counts change).
  4. Unknown room ("habitación 999"): location stays empty with no message. Failure: stop the LLM (invalid key in config, or block `get-work-order-inference` in DevTools): 5b opens with only the description and no message. Expired token: login with the expired-session panel.
  5. Repeat steps 1-3 at 1200px (dialog about 560px, form two columns) and after merge at `http://localhost/devexpertai/`.
- E2E: no browser harness exists; vm harness, static tests and the `php -S` smoke stand in; manual steps cover rendering and the real LLM.

## Evidence To Capture

- `php tests/run.php tests/ui/` and `./init.sh` totals and exit codes; each harness `OK <n>`.
- Negative checks (a)-(k) with their failing tests, restored sha256-identical.
- Smoke lines on 8128 (status codes only), port free afterwards, no leftover `php.exe` of this session.
- Manual steps recorded as PENDING in `feature_list.json` evidence and `PROGRESS.md`; statement that `config/config.php` secrets were never read and only `hm_ui_ai_prefill` was touched.

## Validator Checklist

- [ ] Scope: only listed files; shell block, `auth.js`, `shell.js`, PHP, DB untouched; "Nuevo parte" manual flow unchanged and not pre-dirty.
- [ ] 5a copy, validation, single request with only `description`, analysing lock; failure and all-null paths open 5b with only the description and show no message; `UNAUTHENTICATED` never opens the form.
- [ ] 5b gets `initial` only from non-null, well-formed prefill items; the AI-opened form is dirty; save reloads the list (list page) or dashboard counts (dashboard).
- [ ] Frontend rules: guard in `<head>`, `HM.api.post` only, branch on `error.code`, `textContent` only, relative URLs, no storage/cookie/console, vendored assets only; head scripts as specified on both pages.
- [ ] Tests pass with node (no SKIP); negative checks fail as stated; gate passes.
- [ ] No secret read or printed, no live LLM call in automated tests; manual checks recorded as PENDING, not claimed.
- [ ] Only this `feature_list.json` entry changed; `PROGRESS.md` append-only.

## Open Questions

- **Cancel while analysing** (default taken, approved by the user 2026-12-07; the silent failure fallback and the accepted staleness below were approved too): not allowed; the dialog is locked for at most the 20 s client timeout, matching the "Cancelar disabled while saving" rule. Alternative is cancelling by ignoring the late answer (the log row is written server-side either way). The user may want this changed.
- **Dashboard refresh after save** (default taken): `HM.dashboard.load()` is called; if a load is in flight it returns without reloading, so counts could be one load stale in that rare case.
- **Environment values** (branch, DB `hm_ui_ai_prefill`, port 8128): resolved, confirmed against the real worktree on 2026-12-07.
- **Timeout vs LLM latency:** `HM.api.post` aborts at 20 s while the server LLM timeout is up to 60 s; a slow run becomes the silent failure path. Accepted for the PoC.
