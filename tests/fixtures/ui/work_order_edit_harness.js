// Node harness for the edit mode of public/assets/js/work-order-form.js (feature ui-edit-work-order).
// Usage: node tests/fixtures/ui/work_order_edit_harness.js <public dir>
// Node built-ins only (vm, fs, path, assert). Same approach as work_order_form_harness.js: auth.js and
// work-order-form.js run in a vm context with a small fake DOM and a scripted HM.api.post. The status codes
// and names used here are ARBITRARY (S_A, S_B, ...): the form must work from the lifecycle block alone and
// never name a real status. Prints "OK <n>" and exits 0, or "FAIL <test>: <message>" and exits 1.
// All names, ids and texts here are fake test values.
'use strict';

const vm = require('vm');
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const publicDir = process.argv[2];
if (!publicDir) {
  console.log('FAIL usage: node work_order_edit_harness.js <public dir>');
  process.exit(1);
}
const read = (rel) => fs.readFileSync(path.join(publicDir, rel), 'utf8');
const authSrc = read('assets/js/auth.js');
const formSrc = read('assets/js/work-order-form.js');
const ROOT = 'http://127.0.0.1:8131/';

const plain = (value) => JSON.parse(JSON.stringify(value));
let assertions = 0;
function ok(condition, message) {
  assertions++;
  assert.ok(condition, message);
}
function same(actual, expected, message) {
  assertions++;
  if ((actual && actual.tagName) || (expected && expected.tagName)) {
    assert.ok(actual === expected, message);
    return;
  }
  assert.deepStrictEqual(plain(actual), plain(expected), message);
}

const success = (data) => ({ ok: true, status: 200, data: data, error: null });
const failure = (code, status, message, fields) => {
  const error = { code: code, message: message || 'SECRET server text' };
  if (fields) {
    error.fields = fields;
  }
  return { ok: false, status: status, data: null, error: error };
};
function deferred() {
  const d = {};
  d.promise = new Promise((resolve, reject) => { d.resolve = resolve; d.reject = reject; });
  return d;
}
const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

// ---------- fake DOM ----------

function makeElement(env, tag) {
  const attrs = new Map();
  const classes = new Set();
  const listeners = {};
  let text = '';
  let stored = '';
  const el = {
    tagName: tag.toUpperCase(),
    children: [],
    parentNode: null,
    hidden: false,
    disabled: false,
    style: {},
    classList: {
      add(c) { classes.add(c); },
      remove(c) { classes.delete(c); },
      contains(c) { return classes.has(c); }
    },
    getAttribute(name) { return attrs.has(name) ? attrs.get(name) : null; },
    setAttribute(name, value) { attrs.set(name, String(value)); },
    removeAttribute(name) { attrs.delete(name); },
    hasAttribute(name) { return attrs.has(name); },
    addEventListener(type, fn) { (listeners[type] || (listeners[type] = [])).push(fn); },
    appendChild(child) { child.parentNode = el; el.children.push(child); return child; },
    removeChild(child) {
      const at = el.children.indexOf(child);
      if (at < 0) {
        throw new Error('removeChild: not a child');
      }
      el.children.splice(at, 1);
      child.parentNode = null;
      return child;
    },
    get firstChild() { return el.children.length ? el.children[0] : null; },
    get textContent() { return text; },
    set textContent(value) { text = String(value); env.texts.push(text); },
    get innerHTML() { throw new Error('innerHTML read'); },
    set innerHTML(value) { throw new Error('innerHTML written'); },
    get outerHTML() { throw new Error('outerHTML read'); },
    set outerHTML(value) { throw new Error('outerHTML written'); },
    insertAdjacentHTML() { throw new Error('insertAdjacentHTML used'); },
    focus() { env.active = el; env.focusLog.push(el); },
    fire(type, event) {
      const e = Object.assign({ type: type, target: el }, event || {});
      for (const fn of (listeners[type] || []).slice()) {
        fn.call(el, e);
      }
    }
  };
  if (tag === 'select') {
    const options = () => {
      const out = [];
      (function walk(n) {
        for (const c of n.children) {
          if (c.tagName === 'OPTION') { out.push(c); }
          walk(c);
        }
      }(el));
      return out;
    };
    el.optionList = options;
    Object.defineProperty(el, 'value', {
      get() {
        const list = options();
        if (list.some((o) => o.value === stored)) { return stored; }
        return list.length ? list[0].value : '';
      },
      set(v) { stored = String(v); }
    });
  } else {
    el.value = '';
  }
  return el;
}

const priorityOf = (code, name) => ({ code: code, name: name });
const L3 = {
  5: [
    { id: 50, name: 'Fuga', level2_typology_id: 5, default_priority: priorityOf('HIGH', 'Alta') },
    { id: 51, name: 'Grifo', level2_typology_id: 5, default_priority: priorityOf('LOW', 'Baja') }
  ],
  6: [{ id: 60, name: 'Bombilla', level2_typology_id: 6, default_priority: priorityOf('MEDIUM', 'Media') }]
};
const L2 = {
  1: [{ id: 5, name: 'Fontanería', level1_typology_id: 1 }, { id: 6, name: 'Eléctrico', level1_typology_id: 1 }],
  2: [{ id: 7, name: 'Moqueta', level1_typology_id: 2 }]
};

// Arbitrary status vocabulary: the form may only use what the lifecycle block says.
const S = {
  A: { code: 'S_A', name: 'Estado A', assignee: 'forbidden' },
  B: { code: 'S_B', name: 'Estado B', assignee: 'required' },
  C: { code: 'S_C', name: 'Estado C', assignee: 'required' },
  D: { code: 'S_D', name: 'Estado D', assignee: 'any' },
  E: { code: 'S_E', name: 'Estado E', assignee: 'required' }
};
// Order without technician: may become B (required) or D (any).
const LC_UNASSIGNED = () => ({ statuses: [S.A, S.B, S.D], implicit: { assign: 'S_B', unassign: null } });
// Order with technician in B: may go back to A (forbidden), on to C, or D.
const LC_ASSIGNED = () => ({ statuses: [S.B, S.A, S.C, S.D], implicit: { assign: null, unassign: 'S_A' } });
// Order in C: only E or D; cannot be unassigned.
const LC_RUNNING = () => ({ statuses: [S.C, S.E, S.D], implicit: { assign: null, unassign: null } });

const USER_2 = { id: 2, first_name: 'Luis', last_names: 'Fake Dos' };
const DESCRIPTION = 'Fuga <b>en</b> el baño\nsegunda línea';

function orderOf(over) {
  const o = Object.assign({
    id: 42,
    created_at: '2026-12-01T10:00:00Z',
    status: { code: 'S_A', name: 'Estado A', is_closed: false },
    priority: priorityOf('MEDIUM', 'Media'),
    location: { id: 12, name: '102', location_type: { id: 1, name: 'Habitación' } },
    level1_typology: { id: 1, name: 'Avería' },
    level2_typology: { id: 5, name: 'Fontanería' },
    level3_typology: { id: 50, name: 'Fuga' },
    creator: { id: 1, first_name: 'Ana', last_names: 'Prueba' },
    assignee: null,
    description: DESCRIPTION,
    status_history: [],
    lifecycle: LC_UNASSIGNED()
  }, over || {});
  return o;
}
const assignedOrder = (over) => orderOf(Object.assign({ status: { code: 'S_B', name: 'Estado B', is_closed: false }, assignee: USER_2, lifecycle: LC_ASSIGNED() }, over || {}));
const runningOrder = (over) => orderOf(Object.assign({ status: { code: 'S_C', name: 'Estado C', is_closed: false }, assignee: USER_2, lifecycle: LC_RUNNING() }, over || {}));
const closedOrder = () => orderOf({ status: { code: 'S_X', name: 'Cerrado', is_closed: true }, lifecycle: null });

function defaultRoutes(order) {
  return {
    'get-location-types': success({ location_types: [{ id: 1, name: 'Habitación' }, { id: 2, name: 'Zona común' }] }),
    'get-locations': success({ locations: [
      { id: 11, name: '101', location_type: { id: 1, name: 'Habitación' } },
      { id: 12, name: '102', location_type: { id: 1, name: 'Habitación' } },
      { id: 21, name: 'Lobby', location_type: { id: 2, name: 'Zona común' } }
    ] }),
    'get-level-1-typologies': success({ level1_typologies: [{ id: 1, name: 'Avería' }, { id: 2, name: 'Limpieza' }] }),
    'get-users': success({ users: [USER_2, { id: 3, first_name: 'Eva', last_names: '' }] }),
    'get-priorities': success({ priorities: [priorityOf('HIGH', 'Alta'), priorityOf('MEDIUM', 'Media'), priorityOf('LOW', 'Baja')] }),
    'get-level-2-typologies': (b) => success({ level2_typologies: L2[b.level1_typology_id] || [] }),
    'get-level-3-typologies': (b) => success({ level3_typologies: L3[b.level2_typology_id] || [] }),
    'get-work-order': () => success({ work_order: order }),
    'update-work-order': (b) => success({ work_order: { id: b.id, status: { code: 'whatever', name: 'x' } } })
  };
}

function makeEnv(opts) {
  const o = opts || {};
  const env = { calls: [], texts: [], focusLog: [], active: null, cookieReads: 0, cookieWrites: 0, consoleCalls: 0, fetchCalls: 0, storageTouches: 0, timers: [], replaced: [] };
  const body = makeElement(env, 'body');
  const document = {
    currentScript: { src: ROOT + 'assets/js/auth.js', hasAttribute(name) { return name === 'data-require-session'; } },
    body: body,
    createElement(tag) { return makeElement(env, tag); },
    getElementById() { return null; },
    addEventListener() {},
    get activeElement() { return env.active || body; },
    get cookie() { env.cookieReads++; return ''; },
    set cookie(value) { env.cookieWrites++; },
    write() { throw new Error('document.write used'); }
  };
  const ctx = {
    document: document,
    URL: URL,
    Date: Date,
    AbortController: AbortController,
    TextEncoder: TextEncoder,
    setTimeout(fn, ms) { env.timers.push({ fn: fn, ms: ms }); return env.timers.length; },
    clearTimeout() {},
    console: new Proxy({}, { get: () => () => { env.consoleCalls++; } }),
    location: { href: ROOT + 'work-orders.html', search: '', replace(url) { env.replaced.push(String(url)); } },
    history: { replaceState() {} },
    fetch() { env.fetchCalls++; return Promise.reject(new Error('no fetch')); }
  };
  ctx.window = ctx;
  vm.createContext(ctx);
  Object.defineProperty(ctx, 'localStorage', { configurable: true, value: { getItem() { return null; }, setItem() {}, removeItem() {} } });
  vm.runInContext(authSrc, ctx, { filename: 'auth.js' });
  document.currentScript = null;
  env.replaced.length = 0;
  for (const name of ['localStorage', 'sessionStorage']) {
    Object.defineProperty(ctx, name, { configurable: true, get() { env.storageTouches++; return { getItem() { return null; }, setItem() {}, removeItem() {} }; } });
  }
  const routes = Object.assign(defaultRoutes(o.order || orderOf()), o.routes || {});
  env.routes = routes;
  ctx.HM.api.post = function (endpoint, requestBody) {
    env.calls.push({ endpoint: endpoint, body: plain(requestBody) });
    const route = routes[endpoint];
    if (route === undefined) {
      return Promise.reject(new Error('unscripted ' + endpoint));
    }
    const result = typeof route === 'function' ? route(requestBody) : route;
    if (result && result.promise) {
      return result.promise;
    }
    return result instanceof Promise ? result : Promise.resolve(result);
  };
  // The shared dialog slot (status-history.js) and the list's formatters, as the real page provides them.
  env.slot = { taken: false, claims: 0 };
  if (!o.noSlot) {
    ctx.HM.statusHistory = {
      claimDialog() {
        if (env.slot.taken) { return null; }
        env.slot.taken = true;
        env.slot.claims++;
        let released = false;
        return function release() { if (!released) { released = true; env.slot.taken = false; } };
      }
    };
  }
  if (!o.noList) {
    ctx.HM.workOrders = { formatDate: (iso) => 'FECHA(' + iso + ')', fullName: (a, b) => (String(a) + ' ' + String(b)).trim() };
  }
  vm.runInContext(formSrc, ctx, { filename: 'work-order-form.js' });
  env.HM = ctx.HM;
  env.form = ctx.HM.workOrderForm;
  env.body = body;
  env.callsTo = (endpoint) => env.calls.filter((c) => c.endpoint === endpoint);
  return env;
}

// ---------- DOM queries ----------

const textOf = (node) => node.textContent + node.children.map(textOf).join('');
const findAll = (node, pred) => {
  const out = [];
  (function walk(n) {
    for (const c of n.children) {
      if (pred(c)) { out.push(c); }
      walk(c);
    }
  }(node));
  return out;
};
const hasClass = (node, c) => node.classList.contains(c);
const byId = (env, id) => findAll(env.body, (n) => n.getAttribute('id') === id)[0] || null;
const field = (env, name) => byId(env, 'hm-wof-' + name);
const errorOf = (env, name) => byId(env, 'hm-wof-' + name + '-error');
const byClass = (env, c) => findAll(env.body, (n) => hasClass(n, c))[0] || null;
const modal = (env) => findAll(env.body, (n) => hasClass(n, 'hm-wof-modal') && !hasClass(n, 'hm-wof-confirm-modal'))[0] || null;
const confirmBox = (env) => byClass(env, 'hm-wof-confirm-modal');
const optionValues = (select) => select.optionList().map((o) => o.value);
const optionLabels = (select) => select.optionList().map((o) => o.textContent);
const saveButton = (env) => byClass(env, 'hm-wof-save');
const cancelButton = (env) => byClass(env, 'hm-wof-cancel');
const panelOf = (env) => byClass(env, 'hm-wof-panel');
const loadErrorBox = (env) => byClass(env, 'hm-wof-load-error');
const hint = (env) => byClass(env, 'hm-wof-hint');
const toastText = (env) => {
  const region = findAll(env.body, (n) => hasClass(n, 'hm-toast-region'))[0];
  return region ? textOf(region) : '';
};

function clean(env, label) {
  same(env.cookieWrites, 0, label + ': document.cookie written');
  same(env.cookieReads, 0, label + ': document.cookie read');
  same(env.consoleCalls, 0, label + ': console called');
  same(env.fetchCalls, 0, label + ': fetch called');
  same(env.storageTouches, 0, label + ': storage touched');
}

async function openEdit(env, extra) {
  const trigger = makeElement(env, 'button');
  const saved = [];
  const stale = [];
  const handle = env.form.open(Object.assign({ mode: 'edit', workOrderId: 42, trigger: trigger, onSaved: (wo) => saved.push(wo), onStale: () => stale.push(1) }, extra || {}));
  await flush();
  return { handle: handle, trigger: trigger, saved: saved, stale: stale };
}

async function choose(env, name, value) {
  const el = field(env, name);
  el.value = value;
  el.fire('change');
  await flush();
}

const tests = [];
function test(name, fn) { tests.push([name, fn]); }

// ---------- pure helpers ----------

test('statusRules: options filtered by the assignee rule, selection per D3, "Sin asignar" lock, hint', () => {
  const r = makeEnv().form.statusRules;
  const codes = (x) => x.options.map((o) => o.code);
  // Unassigned order (current A).
  let x = r(LC_UNASSIGNED(), '', 'S_A', 'S_A');
  same(codes(x), ['S_A', 'S_D'], 'no technician: forbidden and any');
  same(x.options[0], { code: 'S_A', name: 'Estado A' }, 'option shape');
  same(x.selected, 'S_A', 'current kept');
  same(x.unassignDisabled, false, 'forbidden status: nothing to lock');
  same(x.hint, 'Algunos estados dependen de que haya un técnico asignado o no.', 'hint while an option is omitted');
  // A technician is picked: current vanishes, the derived assign status is selected.
  x = r(LC_UNASSIGNED(), '2', 'S_A', 'S_A');
  same(codes(x), ['S_B', 'S_D'], 'technician: required and any');
  same(x.selected, 'S_B', 'implicit.assign');
  same(x.unassignDisabled, true, 'S_B is required and not the current status: "Sin asignar" locked');
  // The technician is cleared again: back to the current status.
  x = r(LC_UNASSIGNED(), '', 'S_B', 'S_A');
  same(x.selected, 'S_A', 'back to the current status');
  // A selected status that is still offered stays (any).
  x = r(LC_UNASSIGNED(), '2', 'S_D', 'S_A');
  same(x.selected, 'S_D', 'still offered: kept');
  same(x.unassignDisabled, false, 'any status does not lock');
  // Assigned order: the current is required and unassignable (implicit.unassign).
  x = r(LC_ASSIGNED(), '2', 'S_B', 'S_B');
  same(codes(x), ['S_B', 'S_C', 'S_D'], 'assigned: forbidden omitted');
  same(x.selected, 'S_B', 'current');
  same(x.unassignDisabled, false, 'current status with implicit.unassign: "Sin asignar" allowed');
  x = r(LC_ASSIGNED(), '2', 'S_C', 'S_B');
  same(x.unassignDisabled, true, 'another required status chosen: locked');
  x = r(LC_ASSIGNED(), '', 'S_B', 'S_B');
  same(codes(x), ['S_A', 'S_D'], 'unassigned: forbidden and any');
  same(x.selected, 'S_A', 'implicit.unassign');
  // Running order: cannot be unassigned at all.
  x = r(LC_RUNNING(), '2', 'S_C', 'S_C');
  same(codes(x), ['S_C', 'S_E', 'S_D'], 'all offered with a technician');
  same(x.hint, null, 'no hint when nothing is omitted');
  same(x.unassignDisabled, true, 'implicit.unassign is null: locked');
  x = r(LC_RUNNING(), '', 'S_C', 'S_C');
  same(codes(x), ['S_D'], 'without a technician only any is left');
  same(x.selected, 'S_D', 'no current, no implicit: the first option');
  // Unknown assignee rules and malformed input fail closed.
  x = r({ statuses: [{ code: 'Q', name: 'Q', assignee: 'weird' }, S.D], implicit: {} }, '', 'Q', 'Q');
  same(codes(x), ['S_D'], 'an unknown rule is never offered');
  same(r(null, '', '', ''), { options: [], selected: null, unassignDisabled: false, hint: null }, 'null lifecycle');
  same(r({ statuses: 'x' }, '', '', '').options, [], 'statuses not a list');
  same(r({ statuses: [] , implicit: {} }, '2', '', '').selected, null, 'nothing offered: no selection');
});

test('buildPatch: {id} plus only the changed keys; ids as integers; null for "Sin asignar"; nothing else', () => {
  const b = makeEnv().form.buildPatch;
  const snap = { id: 42, level1: '1', level2: '5', level3: '50', location: '12', priority: 'MEDIUM', assignee: '', status: 'S_A' };
  same(b(snap, Object.assign({}, snap)), { id: 42 }, 'unchanged');
  same(b(snap, Object.assign({}, snap, { assignee: '2', status: 'S_B' })), { id: 42, assignee_user_id: 2, status: 'S_B' }, 'assign');
  same(b(Object.assign({}, snap, { assignee: '2', status: 'S_B' }), Object.assign({}, snap, { assignee: '', status: 'S_A' })), { id: 42, assignee_user_id: null, status: 'S_A' }, 'unassign sends null');
  same(b(snap, Object.assign({}, snap, { location: '11' })), { id: 42, location_id: 11 }, 'location only');
  same(b(snap, Object.assign({}, snap, { level3: '51', priority: 'LOW' })), { id: 42, level3_typology_id: 51, priority: 'LOW' }, 'L3 with the prefilled priority');
  same(b(snap, Object.assign({}, snap, { priority: 'HIGH' })), { id: 42, priority: 'HIGH' }, 'priority only');
  same(b(snap, Object.assign({}, snap, { level1: '2', level2: '7' })), { id: 42 }, 'L1 / L2 are never sent');
  const all = b(snap, { level1: '2', level2: '7', level3: '51', location: '11', priority: 'LOW', assignee: '3', status: 'S_D', description: 'x', creator: 'y' });
  same(Object.keys(all).sort(), ['assignee_user_id', 'id', 'level3_typology_id', 'location_id', 'priority', 'status'], 'at most these six keys');
  ok(Number.isInteger(all.location_id) && Number.isInteger(all.assignee_user_id) && Number.isInteger(all.level3_typology_id), 'integers');
});

test('validate (edit): L1..location, priority and status are required; no description rule; focus in form order', () => {
  const v = makeEnv().form.validate;
  const good = { level1: '1', level2: '5', level3: '50', location: '12', priority: 'HIGH', status: 'S_A', assignee: '' };
  same(v(good, 'edit'), { fields: {}, focus: null }, 'valid');
  same(v(Object.assign({}, good, { description: '' }), 'edit'), { fields: {}, focus: null }, 'description ignored');
  const empty = v({ level1: '', level2: '', level3: '', location: '', priority: '', status: '', assignee: '' }, 'edit');
  same(Object.keys(empty.fields).sort(), ['level1', 'level2', 'level3', 'location', 'priority', 'status'], 'required set');
  same(empty.focus, 'level1', 'first in form order');
  same(v(Object.assign({}, good, { status: '', priority: '' }), 'edit').focus, 'priority', 'priority before status');
  same(v(Object.assign({}, good, { status: '' }), 'edit').fields, { status: 'Campo obligatorio' }, 'status message');
  same(v({ level1: '1', level2: '5', level3: '50', location: '12', priority: 'HIGH', assignee: '', description: 'x' }).fields, {}, 'create mode unchanged by the new argument');
});

test('outcome (edit): codes decide; conflict flags; fixed copy; the default mode is unchanged', () => {
  const o = makeEnv().form.outcome;
  const generic = 'No se pudo guardar el parte. Inténtalo de nuevo.';
  same(o(success({ work_order: { id: 7 } }), 'edit'), { kind: 'saved', id: 7, fields: {}, focus: null }, 'saved');
  same(o(success({ work_order: {} }), 'edit').panel, generic, '200 without id');
  const v = o(failure('VALIDATION_ERROR', 422, 'SECRET', { status: 'x', assignee_user_id: 'y', description: 'z', location_id: 'w' }), 'edit');
  same(v.fields, { status: 'Selecciona un estado válido.', assignee: 'Selecciona un técnico válido.', location: 'Selecciona una ubicación válida.' }, 'edit keys only, fixed copy');
  same(v.focus, 'location', 'first in the edit order');
  same(v.panel, 'Revisa los campos marcados.', 'panel');
  same(o(failure('VALIDATION_ERROR', 422, 'x', { status: 'a', priority: 'b' }), 'edit').focus, 'priority', 'priority before status');
  const closed = o(failure('WORK_ORDER_CLOSED', 409), 'edit');
  same([closed.panel, closed.stale, closed.reload, closed.hideSave], ['El parte está cerrado y ya no se puede modificar.', true, undefined, undefined], 'closed');
  const transition = o(failure('INVALID_STATUS_TRANSITION', 409), 'edit');
  same([transition.panel, transition.stale, transition.reload], ['El estado del parte ha cambiado y ese cambio ya no está permitido. Recarga los datos.', true, true], 'transition offers Recargar');
  const gone = o(failure('WORK_ORDER_NOT_FOUND', 404), 'edit');
  same([gone.panel, gone.stale, gone.reload, gone.hideSave], ['No se encontró el parte de trabajo.', true, undefined, true], 'not found hides Guardar, no Recargar');
  same(o(failure('NETWORK_ERROR', 0), 'edit').panel, 'No se pudo conectar con el servidor. Inténtalo de nuevo.', 'network');
  for (const code of ['BAD_RESPONSE', 'INTERNAL_ERROR', 'SOMETHING_NEW', '']) {
    same(o(failure(code, 500), 'edit').panel, generic, 'generic for ' + JSON.stringify(code));
  }
  for (const status of [401, 403, 500, 0]) {
    same(o(failure('UNAUTHENTICATED', status), 'edit').kind, 'redirect', 'UNAUTHENTICATED with status ' + status);
  }
  same(o(failure('WORK_ORDER_CLOSED', 409)).panel, generic, 'create mode does not know the edit codes');
  same(o(failure('VALIDATION_ERROR', 422, 'x', { status: 'a' })).fields, {}, 'create mode ignores a status key');
});

// ---------- open and load ----------

test('open (edit): an invalid workOrderId returns null without opening or requesting', async () => {
  const env = makeEnv();
  for (const bad of [undefined, null, 0, -1, 1.5, '5', NaN, Infinity, {}, [5], true]) {
    same(env.form.open({ mode: 'edit', workOrderId: bad }), null, 'workOrderId ' + String(bad));
  }
  same(env.form.open({ mode: 'edit' }), null, 'no id at all');
  same(modal(env), null, 'nothing opened');
  same(env.calls.length, 0, 'no request');
  same(env.slot.claims, 0, 'the slot was not claimed');
});

test('open (edit): one get-work-order per open with the id, titled Editar parte, grid order, no description control', async () => {
  const env = makeEnv();
  const { handle } = await openEdit(env);
  ok(handle && typeof handle.close === 'function', 'handle');
  same(env.callsTo('get-work-order').map((c) => c.body), [{ id: 42 }], 'one request with the id');
  same(env.calls.map((c) => c.endpoint).sort(), ['get-level-1-typologies', 'get-level-2-typologies', 'get-level-3-typologies', 'get-location-types', 'get-locations', 'get-priorities', 'get-users', 'get-work-order'], 'the option requests plus the order');
  same(textOf(byId(env, 'hm-wof-title')), 'Editar parte', 'title');
  const dlg = modal(env);
  ok(dlg.style.display === 'block', 'shown');
  const labels = findAll(dlg, (n) => n.tagName === 'LABEL').map((l) => l.textContent);
  same(labels, ['Tipología 1', 'Tipología 2', 'Tipología 3', 'Ubicación', 'Prioridad', 'Estado', 'Técnico'], 'edit grid order');
  same(findAll(dlg, (n) => hasClass(n, 'hm-required')).length, 6, 'six required marks');
  same(findAll(dlg, (n) => n.tagName === 'TEXTAREA').length, 0, 'no textarea in edit mode');
  same(field(env, 'description'), null, 'no description control');
  const blocks = findAll(dlg, (n) => hasClass(n, 'hm-wof-readonly'));
  same(blocks.map((b) => b.children[0].textContent), ['Creado por', 'Creado', 'Descripción'], 'read-only blocks after the controls');
  same(blocks.map((b) => b.children[1].textContent), ['Ana Prueba', 'FECHA(2026-12-01T10:00:00Z)', DESCRIPTION], 'creator, date (list formatters) and the description as one text node');
  ok(hasClass(blocks[2], 'hm-field-wide') && hasClass(blocks[2].children[1], 'hm-wof-readonly-text'), 'description is wide and pre-wrapped');
  ok(blocks.every((b) => findAll(b, (n) => ['INPUT', 'SELECT', 'TEXTAREA', 'BUTTON'].includes(n.tagName)).length === 0), 'no control inside a read-only block');
  ok(!byClass(env, 'hm-wof-form').hidden && !saveButton(env).hidden, 'form and Guardar shown');
  same(env.active, field(env, 'level1'), 'focus on L1');
  ok(findAll(dlg, (n) => n.tagName === 'B').length === 0, 'markup in the description was not parsed');
  clean(env, 'open');
});

test('open (edit): every field is filled from the order, including the L1 / L2 / L3 cascade, and priority stays the order\'s own', async () => {
  const env = makeEnv({ order: assignedOrder({ location: { id: 21, name: 'Lobby', location_type: { id: 2, name: 'Zona común' } }, priority: priorityOf('LOW', 'Baja') }) });
  await openEdit(env);
  same(field(env, 'level1').value, '1', 'L1');
  same(field(env, 'level2').value, '5', 'L2');
  same(field(env, 'level3').value, '50', 'L3');
  same(optionLabels(field(env, 'level2')), ['Selecciona una tipología', 'Fontanería', 'Eléctrico'], 'L2 options for the order\'s L1');
  same(optionLabels(field(env, 'level3')), ['Selecciona una tipología', 'Fuga', 'Grifo'], 'L3 options for the order\'s L2');
  ok(!field(env, 'level2').disabled && !field(env, 'level3').disabled, 'L2 and L3 enabled');
  same(field(env, 'location').value, '21', 'location');
  same(field(env, 'priority').value, 'LOW', 'priority is the order\'s, not the L3 default (HIGH)');
  same(field(env, 'assignee').value, '2', 'assignee');
  same(field(env, 'status').value, 'S_B', 'status');
  same(env.callsTo('get-level-2-typologies').length, 1, 'one L2 request');
  same(env.callsTo('get-level-3-typologies').length, 1, 'one L3 request');
});

test('status options come only from lifecycle.statuses, filtered by the assignee in the select (arbitrary codes)', async () => {
  let env = makeEnv({ order: orderOf() });
  await openEdit(env);
  same(optionValues(field(env, 'status')), ['S_A', 'S_D'], 'unassigned order: forbidden + any');
  same(optionLabels(field(env, 'status')), ['Estado A', 'Estado D'], 'names from the lifecycle');
  same(field(env, 'status').value, 'S_A', 'current selected');
  ok(!hint(env).hidden && textOf(hint(env)) === 'Algunos estados dependen de que haya un técnico asignado o no.', 'hint shown while an option is omitted');
  ok(!field(env, 'assignee').optionList()[0].disabled, '"Sin asignar" enabled');

  env = makeEnv({ order: assignedOrder() });
  await openEdit(env);
  same(optionValues(field(env, 'status')), ['S_B', 'S_C', 'S_D'], 'assigned order');
  same(field(env, 'status').value, 'S_B', 'current selected');
  ok(!field(env, 'assignee').optionList()[0].disabled, '"Sin asignar" enabled while the current status can be unassigned');

  env = makeEnv({ order: runningOrder() });
  await openEdit(env);
  same(optionValues(field(env, 'status')), ['S_C', 'S_E', 'S_D'], 'running order: everything with a technician');
  ok(hint(env).hidden, 'no hint: nothing omitted');
  ok(field(env, 'assignee').optionList()[0].disabled, '"Sin asignar" disabled: that status cannot be unassigned');
});

test('picking and clearing the technician moves the status as the server would derive it', async () => {
  const env = makeEnv({ order: orderOf() });
  await openEdit(env);
  await choose(env, 'assignee', '2');
  same(optionValues(field(env, 'status')), ['S_B', 'S_D'], 'current (forbidden) vanished, required appears');
  same(field(env, 'status').value, 'S_B', 'moved to implicit.assign');
  ok(field(env, 'assignee').optionList()[0].disabled, '"Sin asignar" locked while a required status other than the current one is selected');
  await choose(env, 'assignee', '3');
  same(field(env, 'status').value, 'S_B', 'another technician keeps the status');
  await choose(env, 'status', 'S_D');
  ok(!field(env, 'assignee').optionList()[0].disabled, '"Sin asignar" free again with an "any" status');
  await choose(env, 'assignee', '');
  same(optionValues(field(env, 'status')), ['S_A', 'S_D'], 'cleared: forbidden + any');
  same(field(env, 'status').value, 'S_D', 'an offered selection stays');
  await choose(env, 'status', 'S_A');
  await choose(env, 'assignee', '2');
  await choose(env, 'assignee', '');
  same(field(env, 'status').value, 'S_A', 'back to the current status');
  const assigned = makeEnv({ order: assignedOrder() });
  await openEdit(assigned);
  await choose(assigned, 'assignee', '');
  same(optionValues(field(assigned, 'status')), ['S_A', 'S_D'], 'unassigned: forbidden + any');
  same(field(assigned, 'status').value, 'S_A', 'moved to implicit.unassign');
  await choose(assigned, 'assignee', '2');
  same(field(assigned, 'status').value, 'S_B', 'reassigned: back to the current status');
  await choose(assigned, 'status', 'S_C');
  ok(field(assigned, 'assignee').optionList()[0].disabled, 'choosing another required status locks "Sin asignar"');
  await choose(assigned, 'status', 'S_B');
  ok(!field(assigned, 'assignee').optionList()[0].disabled, 'choosing the current one unlocks it');
});

// ---------- the request ----------

test('save: assign sends {id, assignee_user_id, status}; the dialog closes, toast, onSaved once, slot released, focus left to the list', async () => {
  const env = makeEnv({ order: orderOf() });
  const { trigger, saved, stale } = await openEdit(env);
  same(env.slot.taken, true, 'the dialog holds the slot');
  await choose(env, 'assignee', '2');
  const gate = deferred();
  env.routes['update-work-order'] = () => gate;
  saveButton(env).fire('click');
  saveButton(env).fire('click');
  await flush();
  same(env.callsTo('update-work-order').length, 1, 'one request');
  same(env.callsTo('update-work-order')[0].body, { id: 42, assignee_user_id: 2, status: 'S_B' }, 'exact body');
  ok(saveButton(env).disabled && cancelButton(env).disabled && byClass(env, 'hm-wof-close').disabled, 'buttons locked');
  same(textOf(saveButton(env)), 'saveGuardando…', 'Guardando…');
  cancelButton(env).fire('click');
  byClass(env, 'hm-wof-close').fire('click');
  modal(env).fire('keydown', { key: 'Escape' });
  modal(env).fire('click');
  ok(modal(env) !== null && confirmBox(env) === null, 'nothing closes the dialog while saving');
  gate.resolve(success({ work_order: { id: 42, status: { code: 'x', name: 'x' } } }));
  await flush();
  same(modal(env), null, 'closed');
  same(confirmBox(env), null, 'no confirmation');
  same(toastText(env), 'Parte #42 actualizado', 'toast');
  same(saved.length, 1, 'onSaved once');
  same(saved[0].id, 42, 'onSaved gets the API work_order');
  same(stale.length, 0, 'not stale');
  same(env.slot.taken, false, 'slot released');
  ok(env.active !== trigger, 'the form does not focus the trigger (the list rebuilds it)');
  same(env.timers.map((t) => t.ms), [4000], 'toast timer');
  clean(env, 'save');
});

test('save bodies: location only, L3 change sends the prefilled priority, priority only, unassign sends null', async () => {
  let env = makeEnv({ order: assignedOrder() });
  await openEdit(env);
  await choose(env, 'location', '11');
  saveButton(env).fire('click');
  await flush();
  same(env.callsTo('update-work-order')[0].body, { id: 42, location_id: 11 }, 'location only');

  env = makeEnv({ order: assignedOrder() });
  await openEdit(env);
  await choose(env, 'level3', '51');
  same(field(env, 'priority').value, 'LOW', 'the form shows the new L3 default');
  saveButton(env).fire('click');
  await flush();
  same(env.callsTo('update-work-order')[0].body, { id: 42, level3_typology_id: 51, priority: 'LOW' }, 'L3 and its default priority');

  env = makeEnv({ order: assignedOrder({ priority: priorityOf('LOW', 'Baja'), level3_typology: { id: 51, name: 'Grifo' } }) });
  await openEdit(env);
  await choose(env, 'priority', 'HIGH');
  saveButton(env).fire('click');
  await flush();
  same(env.callsTo('update-work-order')[0].body, { id: 42, priority: 'HIGH' }, 'priority only');

  env = makeEnv({ order: assignedOrder() });
  await openEdit(env);
  await choose(env, 'assignee', '');
  saveButton(env).fire('click');
  await flush();
  same(env.callsTo('update-work-order')[0].body, { id: 42, assignee_user_id: null, status: 'S_A' }, 'unassign');
  ok(env.callsTo('update-work-order').every((c) => !('description' in c.body) && !('creator' in c.body) && !('created_at' in c.body) && !('user_id' in c.body)), 'never description, creator, date or user');
});

test('save without any change sends nothing, closes silently, announces nothing and reloads nothing', async () => {
  const env = makeEnv({ order: orderOf() });
  const { saved, stale, trigger } = await openEdit(env);
  saveButton(env).fire('click');
  await flush();
  same(env.callsTo('update-work-order').length, 0, 'no request');
  same(modal(env), null, 'closed');
  same(toastText(env), '', 'no toast');
  same(saved.length + stale.length, 0, 'no callbacks');
  same(env.slot.taken, false, 'slot released');
  same(env.active, trigger, 'focus back on the trigger (nothing was rebuilt)');
});

test('an assignee or status touched and put back is not a change', async () => {
  const env = makeEnv({ order: orderOf() });
  await openEdit(env);
  await choose(env, 'assignee', '2');
  await choose(env, 'assignee', '');
  saveButton(env).fire('click');
  await flush();
  same(env.callsTo('update-work-order').length, 0, 'no request');
  same(modal(env), null, 'closed without a confirmation');
});

// ---------- errors ----------

test('VALIDATION_ERROR marks the failing fields with fixed copy and focuses the first; the form stays editable', async () => {
  const env = makeEnv({ order: orderOf(), routes: { 'update-work-order': () => failure('VALIDATION_ERROR', 422, 'SECRET', { status: 'bad', location_id: 'bad', description: 'bad' }) } });
  const { stale } = await openEdit(env);
  await choose(env, 'location', '11');
  saveButton(env).fire('click');
  await flush();
  ok(modal(env) !== null, 'still open');
  same(textOf(panelOf(env)).includes('Revisa los campos marcados.'), true, 'panel');
  same(textOf(errorOf(env, 'location')), 'Selecciona una ubicación válida.', 'location copy');
  same(textOf(errorOf(env, 'status')), 'Selecciona un estado válido.', 'status copy');
  same(field(env, 'location').getAttribute('aria-invalid'), 'true', 'aria-invalid');
  same(env.active, field(env, 'location'), 'focus on the first failing field in form order');
  ok(!saveButton(env).disabled && !cancelButton(env).disabled, 'editable again');
  same(stale.length, 0, 'not stale');
  ok(!env.texts.some((t) => t.includes('SECRET')), 'server text never shown');
  field(env, 'location').fire('change');
  ok(errorOf(env, 'location').hidden, 'the error clears on change');
});

test('local validation: an empty required select is flagged and nothing is sent', async () => {
  const env = makeEnv({ order: orderOf() });
  await openEdit(env);
  await choose(env, 'location', '');
  saveButton(env).fire('click');
  await flush();
  same(env.callsTo('update-work-order').length, 0, 'no request');
  ok(env.callsTo('get-work-order').length === 1, 'no reload');
});

test('WORK_ORDER_CLOSED: fixed panel, dialog stays, onStale once, no Recargar', async () => {
  const env = makeEnv({ order: orderOf(), routes: { 'update-work-order': () => failure('WORK_ORDER_CLOSED', 409, 'SECRET closed') } });
  const { stale } = await openEdit(env);
  await choose(env, 'location', '11');
  saveButton(env).fire('click');
  await flush();
  ok(modal(env) !== null, 'dialog stays');
  ok(textOf(panelOf(env)).includes('El parte está cerrado y ya no se puede modificar.'), 'closed copy');
  same(stale.length, 1, 'onStale once');
  ok(findAll(panelOf(env), (n) => n.tagName === 'BUTTON' && !n.hidden).length === 0, 'no Recargar');
  ok(!env.texts.some((t) => t.includes('SECRET')), 'server text never shown');
});

test('INVALID_STATUS_TRANSITION: fixed panel with Recargar, onStale once; Recargar refetches the order and refills the form', async () => {
  let reads = 0;
  const env = makeEnv({
    order: orderOf(),
    routes: {
      'update-work-order': () => failure('INVALID_STATUS_TRANSITION', 409, 'SECRET transition'),
      'get-work-order': () => { reads++; return success({ work_order: reads === 1 ? orderOf() : assignedOrder() }); }
    }
  });
  const { stale } = await openEdit(env);
  await choose(env, 'location', '11');
  saveButton(env).fire('click');
  await flush();
  ok(modal(env) !== null, 'dialog stays');
  ok(textOf(panelOf(env)).includes('El estado del parte ha cambiado y ese cambio ya no está permitido. Recarga los datos.'), 'transition copy');
  same(stale.length, 1, 'onStale once');
  const reload = findAll(panelOf(env), (n) => n.tagName === 'BUTTON' && !n.hidden)[0];
  ok(reload && reload.textContent === 'Recargar', 'Recargar offered');
  same(env.active, reload, 'focus on Recargar');
  ok(!env.texts.some((t) => t.includes('SECRET')), 'server text never shown');
  reload.fire('click');
  await flush();
  same(env.callsTo('get-work-order').length, 2, 'the order was fetched again');
  ok(panelOf(env).hidden, 'panel cleared');
  same(field(env, 'location').value, '12', 'the edit was discarded');
  same(field(env, 'assignee').value, '2', 'refilled from the fresh order');
  same(optionValues(field(env, 'status')), ['S_B', 'S_C', 'S_D'], 'status options rebuilt from the fresh lifecycle');
  same(field(env, 'status').value, 'S_B', 'fresh status');
  ok(!saveButton(env).hidden, 'Guardar back');
  cancelButton(env).fire('click');
  same(modal(env), null, 'refilled form is clean: closes silently');
});

test('Recargar that finds the order closed shows the closed notice and calls onStale again', async () => {
  let reads = 0;
  const env = makeEnv({
    order: orderOf(),
    routes: {
      'update-work-order': () => failure('INVALID_STATUS_TRANSITION', 409),
      'get-work-order': () => { reads++; return success({ work_order: reads === 1 ? orderOf() : closedOrder() }); }
    }
  });
  const { stale } = await openEdit(env);
  await choose(env, 'location', '11');
  saveButton(env).fire('click');
  await flush();
  findAll(panelOf(env), (n) => n.tagName === 'BUTTON' && !n.hidden)[0].fire('click');
  await flush();
  ok(!loadErrorBox(env).hidden && textOf(loadErrorBox(env)).includes('El parte está cerrado y ya no se puede modificar.'), 'closed notice');
  same(stale.length, 2, 'onStale for the save and for the reload');
});

test('WORK_ORDER_NOT_FOUND on save: fixed panel, Guardar hidden, no Recargar, onStale once', async () => {
  const env = makeEnv({ order: orderOf(), routes: { 'update-work-order': () => failure('WORK_ORDER_NOT_FOUND', 404, 'SECRET gone') } });
  const { stale } = await openEdit(env);
  await choose(env, 'location', '11');
  saveButton(env).fire('click');
  await flush();
  ok(modal(env) !== null, 'dialog stays');
  ok(textOf(panelOf(env)).includes('No se encontró el parte de trabajo.'), 'copy');
  ok(saveButton(env).hidden, 'Guardar hidden');
  ok(findAll(panelOf(env), (n) => n.tagName === 'BUTTON' && !n.hidden).length === 0, 'no Recargar');
  same(stale.length, 1, 'onStale once');
  ok(!env.texts.some((t) => t.includes('SECRET')), 'server text never shown');
});

test('network, BAD_RESPONSE, a rejected promise and a throw show fixed retry copy and keep the form editable', async () => {
  const cases = [
    ['NETWORK_ERROR', () => failure('NETWORK_ERROR', 0, 'SECRET net'), 'No se pudo conectar con el servidor. Inténtalo de nuevo.'],
    ['BAD_RESPONSE', () => failure('BAD_RESPONSE', 200, 'SECRET bad'), 'No se pudo guardar el parte. Inténtalo de nuevo.'],
    ['rejected', () => Promise.reject(new Error('SECRET reject')), 'No se pudo guardar el parte. Inténtalo de nuevo.'],
    ['throw', () => { throw new Error('SECRET throw'); }, 'No se pudo guardar el parte. Inténtalo de nuevo.'],
    ['unknown code', () => failure('SOMETHING_NEW', 500, 'SECRET new'), 'No se pudo guardar el parte. Inténtalo de nuevo.']
  ];
  for (const [label, route, copyText] of cases) {
    const env = makeEnv({ order: orderOf(), routes: { 'update-work-order': route } });
    const { stale } = await openEdit(env);
    await choose(env, 'location', '11');
    saveButton(env).fire('click');
    await flush();
    ok(modal(env) !== null, label + ': stays open');
    ok(textOf(panelOf(env)).includes(copyText), label + ': fixed copy');
    ok(!env.texts.some((t) => t.includes('SECRET')), label + ': server text never shown');
    ok(!saveButton(env).disabled && !cancelButton(env).disabled, label + ': editable again');
    same(stale.length, 0, label + ': not stale');
    same(field(env, 'location').value, '11', label + ': the edit is kept');
    clean(env, label);
  }
});

test('UNAUTHENTICATED on save keeps the form as it is (the page is leaving for the login)', async () => {
  const env = makeEnv({ order: orderOf(), routes: { 'update-work-order': () => failure('UNAUTHENTICATED', 401) } });
  await openEdit(env);
  await choose(env, 'location', '11');
  saveButton(env).fire('click');
  await flush();
  ok(modal(env) !== null && panelOf(env).hidden, 'no message, form kept');
  same(toastText(env), '', 'no toast');
});

// ---------- load failures ----------

test('load: order not found is a notice without Reintentar; only Cerrar remains', async () => {
  const env = makeEnv({ routes: { 'get-work-order': () => failure('WORK_ORDER_NOT_FOUND', 404, 'SECRET 404') } });
  const { stale } = await openEdit(env);
  ok(!loadErrorBox(env).hidden && textOf(loadErrorBox(env)).includes('No se encontró el parte de trabajo.'), 'notice');
  const retry = findAll(loadErrorBox(env), (n) => hasClass(n, 'hm-retry'))[0];
  ok(retry.hidden, 'no Reintentar');
  same(textOf(cancelButton(env)), 'Cerrar', 'only Cerrar');
  ok(saveButton(env).hidden && byClass(env, 'hm-wof-form').hidden, 'no form, no Guardar');
  same(stale.length, 0, 'nothing to reload for a vanished order');
  ok(!env.texts.some((t) => t.includes('SECRET')), 'server text never shown');
  cancelButton(env).fire('click');
  same(modal(env), null, 'Cerrar closes without a confirmation');
  same(env.slot.taken, false, 'slot released');
});

test('load: a closed order (flag or no lifecycle) shows the fixed notice with only Cerrar and calls onStale once', async () => {
  for (const order of [closedOrder(), orderOf({ lifecycle: null }), orderOf({ status: { code: 'S_A', name: 'x' } }), orderOf({ status: { code: 'S_A', name: 'x', is_closed: 'false' } })]) {
    const env = makeEnv({ order: order });
    const { stale } = await openEdit(env);
    ok(!loadErrorBox(env).hidden && textOf(loadErrorBox(env)).includes('El parte está cerrado y ya no se puede modificar.'), 'closed notice');
    ok(findAll(loadErrorBox(env), (n) => hasClass(n, 'hm-retry'))[0].hidden, 'no Reintentar');
    same(textOf(cancelButton(env)), 'Cerrar', 'Cerrar');
    ok(saveButton(env).hidden, 'no Guardar');
    same(stale.length, 1, 'onStale once');
    same(env.callsTo('update-work-order').length, 0, 'nothing sent');
  }
});

test('load: a missing option for any field fails the load instead of leaving a blank select', async () => {
  const cases = {
    'location not in the list': orderOf({ location: { id: 999, name: 'x', location_type: { id: 1, name: 'Habitación' } } }),
    'assignee not in the list': assignedOrder({ assignee: { id: 77, first_name: 'Zoe', last_names: 'X' } }),
    'priority not in the list': orderOf({ priority: priorityOf('URGENT', 'Urgente') }),
    'L1 not in the list': orderOf({ level1_typology: { id: 99, name: 'x' } }),
    'L2 not in the list': orderOf({ level2_typology: { id: 99, name: 'x' } }),
    'L3 not in the list': orderOf({ level3_typology: { id: 99, name: 'x' } })
  };
  for (const label of Object.keys(cases)) {
    const env = makeEnv({ order: cases[label] });
    await openEdit(env);
    ok(!loadErrorBox(env).hidden && textOf(loadErrorBox(env)).includes('No se pudieron cargar los datos.'), label + ': load failure');
    ok(!findAll(loadErrorBox(env), (n) => hasClass(n, 'hm-retry'))[0].hidden, label + ': Reintentar offered');
    ok(saveButton(env).hidden && byClass(env, 'hm-wof-form').hidden, label + ': no form');
    same(env.callsTo('update-work-order').length, 0, label + ': nothing sent');
  }
});

test('load: 500, rejected, malformed payloads and failing option lists show Reintentar; retry refetches and recovers', async () => {
  const bad = [
    ['500', () => failure('INTERNAL_ERROR', 500, 'SECRET 500')],
    ['network', () => failure('NETWORK_ERROR', 0)],
    ['rejected', () => Promise.reject(new Error('SECRET'))],
    ['no work_order', () => success({})],
    ['work_order null', () => success({ work_order: null })],
    ['status missing', () => success({ work_order: Object.assign(orderOf(), { status: null }) })],
    ['lifecycle statuses missing', () => success({ work_order: Object.assign(orderOf(), { lifecycle: { implicit: {} } }) })],
    ['lifecycle status without assignee rule', () => success({ work_order: Object.assign(orderOf(), { lifecycle: { statuses: [{ code: 'a', name: 'b' }], implicit: {} } }) })],
    ['no location id', () => success({ work_order: Object.assign(orderOf(), { location: {} }) })],
    ['assignee without id', () => success({ work_order: Object.assign(orderOf(), { assignee: { first_name: 'x' } }) })]
  ];
  for (const [label, route] of bad) {
    let fail = true;
    const env = makeEnv({ order: orderOf(), routes: { 'get-work-order': () => (fail ? route() : success({ work_order: orderOf() })) } });
    const { stale } = await openEdit(env);
    ok(!loadErrorBox(env).hidden && textOf(loadErrorBox(env)).includes('No se pudieron cargar los datos.'), label + ': fixed load failure');
    ok(!env.texts.some((t) => t.includes('SECRET')), label + ': server text never shown');
    const retry = findAll(loadErrorBox(env), (n) => hasClass(n, 'hm-retry'))[0];
    ok(!retry.hidden, label + ': Reintentar');
    same(env.active, retry, label + ': focus on Reintentar');
    same(stale.length, 0, label + ': not stale');
    fail = false;
    retry.fire('click');
    await flush();
    same(env.callsTo('get-work-order').length, 2, label + ': refetched');
    ok(loadErrorBox(env).hidden && !byClass(env, 'hm-wof-form').hidden, label + ': recovered');
    same(textOf(cancelButton(env)), 'Cancelar', label + ': Cancelar label restored');
    same(field(env, 'location').value, '12', label + ': filled after the retry');
  }
  const lists = makeEnv({ order: orderOf(), routes: { 'get-users': failure('INTERNAL_ERROR', 500) } });
  await openEdit(lists);
  ok(!loadErrorBox(lists).hidden, 'a failing option list is a load failure too');
});

test('load: UNAUTHENTICATED from any request leaves the dialog as it is', async () => {
  for (const endpoint of ['get-work-order', 'get-users']) {
    const env = makeEnv({ routes: { [endpoint]: failure('UNAUTHENTICATED', 401) } });
    await openEdit(env);
    ok(loadErrorBox(env).hidden && byClass(env, 'hm-wof-form').hidden, endpoint + ': no failure message and no form');
  }
});

// ---------- close, discard, slot ----------

test('discard: untouched closes silently; any edit asks "¿Descartar los cambios?" on Cancelar, close, Escape and the overlay', async () => {
  for (const how of ['cancel', 'close', 'escape', 'overlay']) {
    const env = makeEnv({ order: orderOf() });
    const { trigger } = await openEdit(env);
    const act = () => {
      if (how === 'cancel') { cancelButton(env).fire('click'); }
      if (how === 'close') { byClass(env, 'hm-wof-close').fire('click'); }
      if (how === 'escape') { modal(env).fire('keydown', { key: 'Escape' }); }
      if (how === 'overlay') { modal(env).fire('click'); }
    };
    await choose(env, 'location', '11');
    act();
    ok(confirmBox(env) !== null && textOf(confirmBox(env)).includes('¿Descartar los cambios?'), how + ': confirmation');
    ok(modal(env) !== null, how + ': still open');
    byClass(env, 'hm-wof-keep').fire('click');
    ok(confirmBox(env) === null && modal(env) !== null, how + ': keep editing');
    await choose(env, 'location', '12');
    act();
    same(modal(env), null, how + ': back to the loaded values is clean: closes silently');
    same(env.slot.taken, false, how + ': slot released');
    same(env.active, trigger, how + ': focus returns to the trigger');
  }
  const env = makeEnv({ order: orderOf() });
  await openEdit(env);
  await choose(env, 'assignee', '2');
  cancelButton(env).fire('click');
  ok(confirmBox(env) !== null, 'a technician change counts as an edit');
  byClass(env, 'hm-wof-discard').fire('click');
  same(modal(env), null, 'Descartar closes');
  same(env.slot.taken, false, 'slot released');
  same(env.callsTo('update-work-order').length, 0, 'nothing sent');
});

test('the dialog slot: one edit dialog, none while a detail / history dialog is open, released on every close path; a detail can open after a save', async () => {
  const env = makeEnv({ order: orderOf() });
  const first = await openEdit(env);
  ok(first.handle !== null, 'first open');
  same(env.slot.claims, 1, 'slot claimed once');
  same(env.form.open({ mode: 'edit', workOrderId: 42 }), null, 'a second edit open returns null');
  same(env.callsTo('get-work-order').length, 1, 'and requests nothing');
  same(findAll(env.body, (n) => hasClass(n, 'hm-wof-modal')).length, 1, 'one dialog');
  first.handle.close();
  same(env.slot.taken, false, 'handle.close releases the slot');
  const claim = env.HM.statusHistory.claimDialog();
  ok(typeof claim === 'function', 'a detail dialog can claim it now');
  const before = env.calls.length;
  same(env.form.open({ mode: 'edit', workOrderId: 42 }), null, 'open while a detail / history dialog holds the slot returns null');
  same(env.calls.length, before, 'no request');
  claim();
  const again = await openEdit(env);
  ok(again.handle !== null, 'opens once the slot is free');
  await choose(env, 'location', '11');
  saveButton(env).fire('click');
  await flush();
  same(env.slot.taken, false, 'released by a successful save');
  ok(typeof env.HM.statusHistory.claimDialog() === 'function', 'a detail dialog opens after the save');
});

test('without a slot provider the edit dialog still opens (the real page always has one)', async () => {
  const env = makeEnv({ order: orderOf(), noSlot: true });
  const { handle } = await openEdit(env);
  ok(handle !== null && modal(env) !== null, 'opened');
});

test('without the list formatters the creator and date fall back to the em dash', async () => {
  const env = makeEnv({ order: orderOf(), noList: true });
  await openEdit(env);
  const blocks = findAll(modal(env), (n) => hasClass(n, 'hm-wof-readonly'));
  same(blocks.map((b) => b.children[1].textContent), ['—', '—', DESCRIPTION], 'dashes, description still shown');
});

test('the description, creator and created date never appear in any request; only relative endpoints are used', async () => {
  const env = makeEnv({ order: assignedOrder() });
  await openEdit(env);
  await choose(env, 'assignee', '');
  await choose(env, 'location', '21');
  await choose(env, 'priority', 'HIGH');
  saveButton(env).fire('click');
  await flush();
  const json = JSON.stringify(env.calls);
  for (const secret of ['Fuga <b>', 'segunda', 'Ana', 'Prueba', '2026-12-01', 'creator', 'created_at']) {
    ok(!json.includes(secret), 'request data contains ' + secret);
  }
  same(env.calls.map((c) => c.endpoint).filter((e) => !/^[a-z0-9]+(-[a-z0-9]+)*$/.test(e)), [], 'endpoint names are plain');
  clean(env, 'whole flow');
});

(async () => {
  for (const [name, fn] of tests) {
    try {
      await fn();
    } catch (e) {
      console.log('FAIL ' + name + ': ' + (e && e.message ? e.message : e));
      process.exit(1);
    }
  }
  console.log('OK ' + assertions);
  process.exit(0);
})();
