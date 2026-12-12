// Node harness for public/assets/js/work-order-form.js (feature ui-create-work-order-manual).
// Usage: node tests/fixtures/ui/work_order_form_harness.js <public dir>
// Node built-ins only (vm, fs, path, assert). Loads auth.js and then work-order-form.js into a vm context
// with a small fake DOM (document.body, createElement, selects with options and value, focus, style,
// listeners) and a scripted HM.api.post (one handler per endpoint). Fake elements throw on innerHTML /
// outerHTML / insertAdjacentHTML; document.cookie, storage, console and fetch are spied; setTimeout is
// fake so the toast timer is run by hand. Prints "OK <n>" and exits 0, or "FAIL <test>: <message>" and
// exits 1 on the first failure. All names, ids and texts here are fake test values.
'use strict';

const vm = require('vm');
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const publicDir = process.argv[2];
if (!publicDir) {
  console.log('FAIL usage: node work_order_form_harness.js <public dir>');
  process.exit(1);
}
const read = (rel) => fs.readFileSync(path.join(publicDir, rel), 'utf8');
const authSrc = read('assets/js/auth.js');
const formSrc = read('assets/js/work-order-form.js');
const ROOT = 'http://127.0.0.1:8127/';

const plain = (value) => JSON.parse(JSON.stringify(value));
let assertions = 0;
function ok(condition, message) {
  assertions++;
  assert.ok(condition, message);
}
function same(actual, expected, message) {
  assertions++;
  // Fake elements are compared by identity (they hold parent links, so they cannot be serialised).
  if ((actual && actual.tagName) || (expected && expected.tagName)) {
    assert.ok(actual === expected, message);
    return;
  }
  assert.deepStrictEqual(plain(actual), plain(expected), message);
}

const success = (data) => ({ ok: true, status: 200, data: data, error: null });
const failure = (code, status, message, fields) => {
  const error = { code: code, message: message || 'server text' };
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
    listenerCount() { return Object.values(listeners).reduce((n, list) => n + list.length, 0); },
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
    setTimeout(fn, ms) { env.timers.push({ fn: fn, ms: ms }); return env.timers.length; },
    clearTimeout() {},
    console: new Proxy({}, { get: () => () => { env.consoleCalls++; } }),
    location: { href: ROOT + 'work-orders.html', search: '', replace(url) { env.replaced.push(String(url)); } },
    history: { replaceState() {} },
    fetch() { env.fetchCalls++; return Promise.reject(new Error('no fetch')); }
  };
  if (!o.noEncoder) {
    ctx.TextEncoder = TextEncoder;
  }
  ctx.window = ctx;
  vm.createContext(ctx);
  Object.defineProperty(ctx, 'localStorage', { configurable: true, value: { getItem() { return null; }, setItem() {}, removeItem() {} } });
  vm.runInContext(authSrc, ctx, { filename: 'auth.js' });
  document.currentScript = null;
  env.replaced.length = 0;
  for (const name of ['localStorage', 'sessionStorage']) {
    Object.defineProperty(ctx, name, { configurable: true, get() { env.storageTouches++; return { getItem() { return null; }, setItem() {}, removeItem() {} }; } });
  }
  const routes = Object.assign(defaultRoutes(), o.routes || {});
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
  vm.runInContext(formSrc, ctx, { filename: 'work-order-form.js' });
  env.HM = ctx.HM;
  env.form = ctx.HM.workOrderForm;
  env.body = body;
  env.callsTo = (endpoint) => env.calls.filter((c) => c.endpoint === endpoint);
  return env;
}

const priorityOf = (code, name) => ({ code: code, name: name });
const L3 = {
  5: [
    { id: 50, name: 'Fuga', level2_typology_id: 5, default_priority: priorityOf('HIGH', 'Alta') },
    { id: 51, name: 'Grifo', level2_typology_id: 5, default_priority: priorityOf('LOW', 'Baja') }
  ],
  6: [{ id: 60, name: 'Bombilla', level2_typology_id: 6, default_priority: priorityOf('MEDIUM', 'Media') }],
  7: [{ id: 70, name: 'Raro', level2_typology_id: 7, default_priority: priorityOf('URGENT', 'Urgente') }]
};
const L2 = {
  1: [{ id: 5, name: 'Fontanería', level1_typology_id: 1 }, { id: 6, name: 'Eléctrico', level1_typology_id: 1 }],
  2: [{ id: 7, name: 'Moqueta', level1_typology_id: 2 }]
};
function defaultRoutes() {
  return {
    'get-location-types': success({ location_types: [{ id: 1, name: 'Habitación' }, { id: 2, name: 'Zona común' }] }),
    'get-locations': success({ locations: [
      { id: 11, name: '101', location_type: { id: 1, name: 'Habitación' } },
      { id: 12, name: '102', location_type: { id: 1, name: 'Habitación' } },
      { id: 21, name: 'Lobby', location_type: { id: 2, name: 'Zona común' } }
    ] }),
    'get-level-1-typologies': success({ level1_typologies: [{ id: 1, name: 'Avería' }, { id: 2, name: 'Limpieza' }] }),
    'get-users': success({ users: [{ id: 2, first_name: 'Luis', last_names: 'Fake Dos' }, { id: 3, first_name: 'Eva', last_names: '' }] }),
    'get-priorities': success({ priorities: [priorityOf('HIGH', 'Alta'), priorityOf('MEDIUM', 'Media'), priorityOf('LOW', 'Baja')] }),
    'get-level-2-typologies': (b) => success({ level2_typologies: L2[b.level1_typology_id] || [] }),
    'get-level-3-typologies': (b) => success({ level3_typologies: L3[b.level2_typology_id] || [] }),
    'create-work-order': (b) => success({ work_order: { id: 77, created_at: '2026-12-07T10:00:00Z', status: { code: b.assignee_user_id ? 'ASSIGNED' : 'PENDING', name: 'x' }, priority: { code: b.priority, name: 'x' } } })
  };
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

function clean(env, label) {
  same(env.cookieWrites, 0, label + ': document.cookie written');
  same(env.cookieReads, 0, label + ': document.cookie read');
  same(env.consoleCalls, 0, label + ': console called');
  same(env.fetchCalls, 0, label + ': fetch called');
  same(env.storageTouches, 0, label + ': storage touched');
}

async function openForm(env, extra) {
  const trigger = makeElement(env, 'button');
  const saved = [];
  const handle = env.form.open(Object.assign({ mode: 'create', trigger: trigger, onSaved: (wo) => saved.push(wo) }, extra || {}));
  await flush();
  return { handle: handle, trigger: trigger, saved: saved };
}

async function choose(env, name, value) {
  const el = field(env, name);
  el.value = value;
  el.fire('change');
  await flush();
}

async function fillValid(env, withAssignee) {
  await choose(env, 'level1', '1');
  await choose(env, 'level2', '5');
  await choose(env, 'level3', '50');
  await choose(env, 'location', '11');
  if (withAssignee) {
    await choose(env, 'assignee', '2');
  }
  field(env, 'description').value = '  Fuga en el baño  ';
}

const tests = [];
function test(name, fn) { tests.push([name, fn]); }

// ---------- pure helpers ----------

test('parseId table', () => {
  const p = makeEnv().form.parseId;
  same(p('5'), 5, '"5"');
  same(p('12345'), 12345, 'long');
  for (const bad of ['05', '0', '', '1e3', '9007199254740993', 'abc', '-1', '1.5', ' 5', '5 ', '+5']) {
    same(p(bad), null, 'parseId(' + JSON.stringify(bad) + ')');
  }
  for (const bad of [5, null, undefined, {}, []]) {
    same(p(bad), null, 'non-string ' + JSON.stringify(bad));
  }
});

test('groupLocations: type order, API order inside, orphan group last, empty groups dropped', () => {
  const g = makeEnv().form.groupLocations;
  const types = [{ id: 1, name: 'Habitación' }, { id: 2, name: 'Zona común' }, { id: 3, name: 'Vacío' }];
  const locs = [
    { id: 21, name: 'Lobby', location_type: { id: 2, name: 'Zona común' } },
    { id: 11, name: '101', location_type: { id: 1, name: 'Habitación' } },
    { id: 90, name: 'Azotea', location_type: { id: 9, name: 'Exterior' } },
    { id: 12, name: '102', location_type: { id: 1, name: 'Habitación' } },
    { id: 91, name: 'Jardín', location_type: { id: 9, name: 'Exterior' } }
  ];
  same(g(types, locs), [
    { name: 'Habitación', locations: [{ id: 11, name: '101' }, { id: 12, name: '102' }] },
    { name: 'Zona común', locations: [{ id: 21, name: 'Lobby' }] },
    { name: 'Exterior', locations: [{ id: 90, name: 'Azotea' }, { id: 91, name: 'Jardín' }] }
  ], 'groups');
  same(g([], []), [], 'nothing');
});

test('validate table', () => {
  const v = makeEnv().form.validate;
  const good = { level1: '1', level2: '5', level3: '50', location: '11', priority: 'HIGH', assignee: '', description: 'x' };
  same(v(good), { fields: {}, focus: null }, 'valid');
  const empty = v({ level1: '', level2: '', level3: '', location: '', priority: '', assignee: '', description: '' });
  same(Object.keys(empty.fields).sort(), ['description', 'level1', 'level2', 'level3', 'location', 'priority'], 'all required fields');
  same(empty.focus, 'level1', 'first field in form order');
  ok(Object.values(empty.fields).every((m) => m === 'Campo obligatorio'), 'message');
  same(v(Object.assign({}, good, { description: ' \n\t ' })).fields, { description: 'Campo obligatorio' }, 'whitespace only');
  same(v(Object.assign({}, good, { level3: '' })).focus, 'level3', 'focus L3');
  same(v(Object.assign({}, good, { location: '', priority: '' })).focus, 'location', 'focus location before priority');
  same(v(Object.assign({}, good, { description: 'a'.repeat(65535) })).fields, {}, '65535 bytes');
  same(v(Object.assign({}, good, { description: 'a'.repeat(65536) })).fields, { description: 'La descripción es demasiado larga.' }, '65536 bytes');
  same(v(Object.assign({}, good, { description: 'é'.repeat(32768) })).fields.description, 'La descripción es demasiado larga.', 'multibyte over limit');
  same(v(Object.assign({}, good, { description: 'é'.repeat(32767) })).fields, {}, 'multibyte at 65534 bytes');
  const noEncoder = makeEnv({ noEncoder: true }).form.validate;
  same(noEncoder(Object.assign({}, good, { description: 'é'.repeat(32768) })).fields.description, 'La descripción es demasiado larga.', 'without TextEncoder');
  same(noEncoder(Object.assign({}, good, { description: '😀'.repeat(16383) })).fields, {}, 'astral at 65532 bytes without TextEncoder');
  same(noEncoder(Object.assign({}, good, { description: '😀'.repeat(16384) })).fields.description, 'La descripción es demasiado larga.', 'astral at 65536 bytes without TextEncoder');
});

test('buildBody: exact keys, integers, untrimmed description, assignee only when chosen', () => {
  const b = makeEnv().form.buildBody;
  same(b({ level1: '1', level2: '5', level3: '50', location: '11', priority: 'HIGH', assignee: '', description: ' x ' }),
    { location_id: 11, level3_typology_id: 50, priority: 'HIGH', description: ' x ' }, 'without assignee');
  const withAssignee = b({ level1: '1', level2: '5', level3: '50', location: '11', priority: 'LOW', assignee: '2', description: 'd' });
  same(withAssignee, { location_id: 11, level3_typology_id: 50, assignee_user_id: 2, priority: 'LOW', description: 'd' }, 'with assignee');
  ok(Number.isInteger(withAssignee.location_id) && Number.isInteger(withAssignee.assignee_user_id), 'integers');
});

test('outcome table: code decides, never the status or the message', () => {
  const o = makeEnv().form.outcome;
  const generic = 'No se pudo guardar el parte. Inténtalo de nuevo.';
  same(o(success({ work_order: { id: 7 } })), { kind: 'saved', id: 7, fields: {}, focus: null }, '200 with id');
  for (const body of [{}, { work_order: {} }, { work_order: { id: 0 } }, { work_order: { id: '7' } }, { work_order: { id: 1.5 } }, null, { work_order: null }]) {
    same(o(success(body)).panel, generic, '200 without a valid id ' + JSON.stringify(body));
  }
  const v = o(failure('VALIDATION_ERROR', 422, 'SECRET', { description: 'SECRET', location_id: 'SECRET', bogus: 'x' }));
  same(v.kind, 'error', 'validation kind');
  same(v.panel, 'Revisa los campos marcados.', 'validation panel');
  same(v.fields, { location: 'Selecciona una ubicación válida.', description: 'La descripción es obligatoria.' }, 'known keys only, fixed messages');
  same(v.focus, 'location', 'first invalid in form order');
  same(o(failure('VALIDATION_ERROR', 422, 'x', { level3_typology_id: 'a', assignee_user_id: 'b', priority: 'c' })).fields,
    { level3: 'Selecciona una tipología válida.', assignee: 'Selecciona un técnico válido.', priority: 'Selecciona una prioridad válida.' }, 'other keys');
  same(o(failure('VALIDATION_ERROR', 422)).fields, {}, 'validation without fields');
  same(o(failure('VALIDATION_ERROR', 422, 'x', { bogus: 'y' })).focus, null, 'only unknown keys: no focus');
  same(o(failure('NETWORK_ERROR', 0)).panel, 'No se pudo conectar con el servidor. Inténtalo de nuevo.', 'network');
  for (const code of ['BAD_RESPONSE', 'INTERNAL_ERROR', 'SOMETHING_NEW', '']) {
    same(o(failure(code, 500)).panel, generic, 'generic for ' + JSON.stringify(code));
  }
  for (const status of [401, 403, 500, 0]) {
    same(o(failure('UNAUTHENTICATED', status)).kind, 'redirect', 'UNAUTHENTICATED with status ' + status);
  }
  same(o(failure('NETWORK_ERROR', 401)).kind, 'error', 'status 401 with another code is not a redirect');
  same(o(null).panel, generic, 'null');
  same(o(undefined).panel, generic, 'undefined');
  same(o({ ok: false, error: { code: 5 } }).panel, generic, 'non-string code');
});

// ---------- open and load ----------

test('open: loading state, five calls, then the form in Stitch order with no Estado field', async () => {
  const gates = { 'get-location-types': deferred() };
  const env = makeEnv({ routes: { 'get-location-types': gates['get-location-types'] } });
  const { handle, trigger } = await openForm(env);
  ok(handle && typeof handle.close === 'function', 'handle');
  const dlg = modal(env);
  ok(dlg !== null && dlg.style.display === 'block', 'modal shown');
  const shell = findAll(dlg, (n) => n.getAttribute('role') === 'dialog')[0];
  same(shell.getAttribute('aria-modal'), 'true', 'aria-modal');
  same(textOf(byId(env, 'hm-wof-title')), 'Nuevo parte', 'title');
  const loading = findAll(dlg, (n) => n.getAttribute('role') === 'status')[0];
  ok(!loading.hidden && textOf(loading) === 'Cargando…', 'loading state visible');
  ok(byClass(env, 'hm-wof-form').hidden, 'form hidden while loading');
  same(env.calls.map((c) => c.endpoint).sort(), ['get-level-1-typologies', 'get-location-types', 'get-locations', 'get-priorities', 'get-users'], 'the five initial calls');
  for (const c of env.calls) {
    same(c.body, {}, 'empty body for ' + c.endpoint);
  }
  gates['get-location-types'].resolve(success({ location_types: [{ id: 1, name: 'Habitación' }, { id: 2, name: 'Zona común' }] }));
  await flush();
  ok(loading.hidden, 'loading hidden after load');
  ok(!byClass(env, 'hm-wof-form').hidden, 'form shown');
  const labels = findAll(dlg, (n) => n.tagName === 'LABEL').map((l) => l.textContent);
  same(labels, ['Tipología 1', 'Tipología 2', 'Tipología 3', 'Ubicación', 'Prioridad', 'Técnico', 'Descripción'], 'field order');
  same(findAll(dlg, (n) => n.tagName === 'LABEL').map((l) => l.getAttribute('for')), ['level1', 'level2', 'level3', 'location', 'priority', 'assignee', 'description'].map((n) => 'hm-wof-' + n), 'label for');
  same(findAll(dlg, (n) => hasClass(n, 'hm-required')).length, 6, 'six required asterisks, none on Técnico');
  ok(!textOf(dlg).includes('Estado'), 'no Estado field');
  ok(field(env, 'level2').disabled && field(env, 'level3').disabled, 'L2 and L3 disabled');
  ok(!field(env, 'level1').disabled, 'L1 enabled');
  same(optionLabels(field(env, 'level1')), ['Selecciona una tipología', 'Avería', 'Limpieza'], 'L1 options');
  same(optionLabels(field(env, 'priority')), ['Selecciona una prioridad', 'Alta', 'Media', 'Baja'], 'priority options in the order of get-priorities');
  same(optionValues(field(env, 'priority')), ['', 'HIGH', 'MEDIUM', 'LOW'], 'priority codes');
  same(optionLabels(field(env, 'assignee')), ['Sin asignar', 'Luis Fake Dos', 'Eva'], 'assignee options, names trimmed');
  const groups = findAll(field(env, 'location'), (n) => n.tagName === 'OPTGROUP');
  same(groups.map((g) => g.getAttribute('label')), ['Habitación', 'Zona común'], 'optgroups by location type');
  same(groups[0].children.map((o) => o.textContent), ['101', '102'], 'rooms in the group');
  same(env.active, field(env, 'level1'), 'focus on L1');
  const save = byClass(env, 'hm-wof-save');
  ok(!save.hidden, 'Guardar available');
  same(textOf(save), 'save' + 'Guardar', 'Guardar text (icon + label)');
  same(textOf(byClass(env, 'hm-wof-cancel')), 'Cancelar', 'Cancelar text');
  same(field(env, 'description').getAttribute('rows'), '5', 'textarea last');
  same(trigger === env.active, false, 'focus is not on the trigger while open');
  clean(env, 'open');
});

test('clean form: Cancelar, Escape and the close button close silently and return focus to the trigger', async () => {
  for (const how of ['cancel', 'escape', 'close', 'overlay', 'handle']) {
    const env = makeEnv();
    const { handle, trigger } = await openForm(env);
    if (how === 'cancel') { byClass(env, 'hm-wof-cancel').fire('click'); }
    if (how === 'escape') { modal(env).fire('keydown', { key: 'Escape' }); }
    if (how === 'close') { byClass(env, 'hm-wof-close').fire('click'); }
    if (how === 'overlay') { modal(env).fire('click'); }
    if (how === 'handle') { handle.close(); }
    same(modal(env), null, how + ': dialog removed');
    same(confirmBox(env), null, how + ': no confirmation');
    same(env.active, trigger, how + ': focus returns to the trigger');
  }
  const env = makeEnv();
  await openForm(env);
  modal(env).fire('keydown', { key: 'Tab' });
  ok(modal(env) !== null, 'other keys do nothing');
  findAll(modal(env), (n) => hasClass(n, 'hm-wof-dialog'))[0].fire('click');
  ok(modal(env) !== null, 'clicks inside the dialog do nothing');
});

test('mode other than create returns null without opening; a second open returns the same handle', async () => {
  const env = makeEnv();
  same(env.form.open({ mode: 'edit' }), null, 'edit');
  same(env.form.open({}), null, 'no mode');
  same(env.form.open(), null, 'no options');
  same(env.form.open({ mode: 'CREATE' }), null, 'case-sensitive mode');
  same(modal(env), null, 'nothing opened');
  same(env.calls.length, 0, 'no request');
  const first = await openForm(env);
  const second = env.form.open({ mode: 'create' });
  ok(second === first.handle, 'same handle');
  same(findAll(env.body, (n) => hasClass(n, 'hm-wof-modal')).length, 1, 'one dialog');
  same(env.callsTo('get-users').length, 1, 'options loaded once');
  first.handle.close();
  const third = env.form.open({ mode: 'create' });
  ok(third !== null && third !== first.handle, 'a new handle after closing');
  await flush();
});

// ---------- cascade and priority ----------

test('cascade: L1 resets L2 and L3 and reloads L2; L2 resets L3 only; stale answers are ignored', async () => {
  const env = makeEnv();
  await openForm(env);
  await choose(env, 'level1', '1');
  same(env.callsTo('get-level-2-typologies').map((c) => c.body), [{ level1_typology_id: 1 }], 'L2 request body');
  ok(!field(env, 'level2').disabled && field(env, 'level3').disabled, 'L2 enabled, L3 disabled');
  same(optionLabels(field(env, 'level2')), ['Selecciona una tipología', 'Fontanería', 'Eléctrico'], 'L2 options');
  await choose(env, 'level2', '5');
  same(env.callsTo('get-level-3-typologies').map((c) => c.body), [{ level2_typology_id: 5 }], 'L3 request body');
  same(optionLabels(field(env, 'level3')), ['Selecciona una tipología', 'Fuga', 'Grifo'], 'L3 options');
  await choose(env, 'level3', '50');
  await choose(env, 'level2', '6');
  same(optionLabels(field(env, 'level3')), ['Selecciona una tipología', 'Bombilla'], 'L3 reloaded for the new L2, nothing stale');
  same(field(env, 'level3').value, '', 'L3 back to the placeholder');
  same(field(env, 'level2').value, '6', 'L2 kept');
  await choose(env, 'level3', '60');
  await choose(env, 'level1', '2');
  same(field(env, 'level2').value, '', 'L2 reset');
  same(field(env, 'level3').value, '', 'L3 reset');
  ok(field(env, 'level3').disabled, 'L3 disabled again');
  same(optionLabels(field(env, 'level2')), ['Selecciona una tipología', 'Moqueta'], 'L2 only lists the new L1 options');
  same(optionLabels(field(env, 'level3')), ['Selecciona una tipología'], 'L3 empty');
  await choose(env, 'level1', '');
  ok(field(env, 'level2').disabled && field(env, 'level3').disabled, 'clearing L1 disables both');
  same(optionLabels(field(env, 'level2')), ['Selecciona una tipología'], 'L2 emptied');
  same(env.callsTo('get-level-2-typologies').length, 2, 'no request for an empty L1');
});

test('a slow answer for a parent that is no longer selected is ignored', async () => {
  const slow = deferred();
  const fast = deferred();
  const env = makeEnv({ routes: { 'get-level-2-typologies': (b) => (b.level1_typology_id === 1 ? slow : fast) } });
  await openForm(env);
  field(env, 'level1').value = '1';
  field(env, 'level1').fire('change');
  field(env, 'level1').value = '2';
  field(env, 'level1').fire('change');
  fast.resolve(success({ level2_typologies: L2[2] }));
  await flush();
  slow.resolve(success({ level2_typologies: L2[1] }));
  await flush();
  same(optionLabels(field(env, 'level2')), ['Selecciona una tipología', 'Moqueta'], 'the late answer for L1=1 was dropped');
  ok(!field(env, 'level2').disabled, 'L2 enabled by the current answer');

  const slow3 = deferred();
  const env2 = makeEnv({ routes: { 'get-level-3-typologies': (b) => (b.level2_typology_id === 5 ? slow3 : success({ level3_typologies: L3[6] })) } });
  await openForm(env2);
  await choose(env2, 'level1', '1');
  field(env2, 'level2').value = '5';
  field(env2, 'level2').fire('change');
  field(env2, 'level1').value = '2';
  field(env2, 'level1').fire('change');
  await flush();
  slow3.resolve(success({ level3_typologies: L3[5] }));
  await flush();
  same(optionLabels(field(env2, 'level3')), ['Selecciona una tipología'], 'a late L3 answer after an L1 change is dropped');
  ok(field(env2, 'level3').disabled, 'L3 stays disabled');
});

test('priority comes from the chosen L3 default, stays editable and is set again by the next L3', async () => {
  const env = makeEnv();
  await openForm(env);
  await choose(env, 'level1', '1');
  await choose(env, 'level2', '5');
  same(field(env, 'priority').value, '', 'no priority before L3');
  await choose(env, 'level3', '50');
  same(field(env, 'priority').value, 'HIGH', 'default of Fuga');
  await choose(env, 'priority', 'LOW');
  same(field(env, 'priority').value, 'LOW', 'user override kept');
  await choose(env, 'level3', '51');
  same(field(env, 'priority').value, 'LOW', 'default of Grifo');
  await choose(env, 'level3', '50');
  same(field(env, 'priority').value, 'HIGH', 'set again by the next L3');
  await choose(env, 'priority', 'MEDIUM');
  await choose(env, 'level1', '1');
  same(field(env, 'priority').value, 'MEDIUM', 'clearing L3 through L1 does not alter priority');
  await choose(env, 'level2', '7');
  await choose(env, 'level2', '5');
  same(field(env, 'priority').value, 'MEDIUM', 'nor through L2');
  await choose(env, 'level1', '2');
  await choose(env, 'level2', '7');
  await choose(env, 'level3', '70');
  same(field(env, 'priority').value, 'MEDIUM', 'an unknown default code leaves the select unchanged');
});

test('a failed L2 / L3 reload leaves the select empty and disabled with fixed text; choosing the parent again retries', async () => {
  let fail = true;
  const env = makeEnv({ routes: {
    'get-level-2-typologies': (b) => (fail ? failure('INTERNAL_ERROR', 500, 'SECRET L2') : success({ level2_typologies: L2[b.level1_typology_id] })),
    'get-level-3-typologies': (b) => (fail ? failure('NETWORK_ERROR', 0, 'SECRET L3') : success({ level3_typologies: L3[b.level2_typology_id] }))
  } });
  await openForm(env);
  await choose(env, 'level1', '1');
  ok(field(env, 'level2').disabled, 'L2 disabled after the failure');
  same(optionLabels(field(env, 'level2')), ['Selecciona una tipología'], 'L2 empty');
  same(textOf(errorOf(env, 'level2')), 'No se pudieron cargar las opciones.', 'L2 error text');
  ok(!errorOf(env, 'level2').hidden, 'L2 error visible');
  fail = false;
  await choose(env, 'level1', '2');
  await choose(env, 'level1', '1');
  ok(errorOf(env, 'level2').hidden, 'error cleared after the retry');
  ok(!field(env, 'level2').disabled, 'L2 enabled after the retry');
  fail = true;
  await choose(env, 'level2', '5');
  same(textOf(errorOf(env, 'level3')), 'No se pudieron cargar las opciones.', 'L3 error text');
  ok(field(env, 'level3').disabled, 'L3 disabled');
  ok(!env.texts.some((t) => t.includes('SECRET')), 'server text never shown');
});

// ---------- saving ----------

test('save without assignee: exact body, saving state, one request, success closes, toasts, reports and focuses the trigger', async () => {
  const gate = deferred();
  const env = makeEnv({ routes: { 'create-work-order': (b) => gate } });
  const { trigger, saved } = await openForm(env);
  await fillValid(env, false);
  const save = byClass(env, 'hm-wof-save');
  save.fire('click');
  save.fire('click');
  await flush();
  same(env.callsTo('create-work-order').length, 1, 'one create request');
  same(env.callsTo('create-work-order')[0].body, { location_id: 11, level3_typology_id: 50, priority: 'HIGH', description: '  Fuga en el baño  ' }, 'exact body');
  ok(save.disabled && byClass(env, 'hm-wof-cancel').disabled && byClass(env, 'hm-wof-close').disabled, 'Guardar, Cancelar and the close button disabled');
  same(textOf(save), 'saveGuardando…', 'Guardando…');
  byClass(env, 'hm-wof-cancel').fire('click');
  byClass(env, 'hm-wof-close').fire('click');
  modal(env).fire('keydown', { key: 'Escape' });
  modal(env).fire('click');
  ok(modal(env) !== null && confirmBox(env) === null, 'nothing closes the dialog while saving');
  gate.resolve(success({ work_order: { id: 77, created_at: '2026-12-07T10:00:00Z', status: { code: 'PENDING', name: 'Pendiente' }, priority: { code: 'HIGH', name: 'Alta' } } }));
  await flush();
  same(modal(env), null, 'dialog closed');
  same(confirmBox(env), null, 'no confirmation after a save');
  const toastRegion = findAll(env.body, (n) => n.getAttribute('role') === 'status' && hasClass(n, 'hm-toast-region'))[0];
  same(textOf(toastRegion), 'Parte #77 creado', 'toast text');
  same(saved.length, 1, 'onSaved once');
  same(saved[0].id, 77, 'onSaved gets the work_order');
  same(env.active, trigger, 'trigger focused');
  same(env.timers.map((t) => t.ms), [4000], 'toast timer of about 4 s');
  env.timers[0].fn();
  same(textOf(toastRegion), '', 'toast removed after the timer');
  clean(env, 'save');
});

test('save with assignee adds assignee_user_id as an integer', async () => {
  const env = makeEnv();
  await openForm(env);
  await fillValid(env, true);
  byClass(env, 'hm-wof-save').fire('click');
  await flush();
  const body = env.callsTo('create-work-order')[0].body;
  same(body, { location_id: 11, level3_typology_id: 50, assignee_user_id: 2, priority: 'HIGH', description: '  Fuga en el baño  ' }, 'body with assignee');
  for (const forbidden of ['status', 'status_id', 'creator_user_id', 'level1_typology_id', 'level2_typology_id', 'priority_id', 'created_at']) {
    ok(!(forbidden in body), 'body has no ' + forbidden);
  }
});

test('client validation: nothing is sent, fixed messages, aria-invalid, focus on the first invalid field, values kept', async () => {
  const env = makeEnv();
  await openForm(env);
  byClass(env, 'hm-wof-save').fire('click');
  same(env.callsTo('create-work-order').length, 0, 'no request');
  for (const name of ['level1', 'level2', 'level3', 'location', 'priority', 'description']) {
    same(textOf(errorOf(env, name)), 'Campo obligatorio', name + ' message');
    ok(!errorOf(env, name).hidden, name + ' message visible');
    same(field(env, name).getAttribute('aria-invalid'), 'true', name + ' aria-invalid');
    same(field(env, name).getAttribute('aria-describedby'), 'hm-wof-' + name + '-error', name + ' aria-describedby');
  }
  ok(errorOf(env, 'assignee').hidden, 'Técnico is optional');
  same(env.active, field(env, 'level1'), 'focus on L1');
  await choose(env, 'level1', '1');
  ok(errorOf(env, 'level1').hidden && field(env, 'level1').getAttribute('aria-invalid') === null, 'changing a field clears its error');
  await choose(env, 'level2', '5');
  await choose(env, 'level3', '51');
  await choose(env, 'location', '12');
  field(env, 'description').value = ' \n ';
  byClass(env, 'hm-wof-save').fire('click');
  same(env.callsTo('create-work-order').length, 0, 'whitespace-only description rejected');
  same(env.active, field(env, 'description'), 'focus on the description');
  same(textOf(errorOf(env, 'description')), 'Campo obligatorio', 'description message');
  same(field(env, 'location').value, '12', 'values never cleared');
  field(env, 'description').value = 'a'.repeat(65536);
  byClass(env, 'hm-wof-save').fire('click');
  same(textOf(errorOf(env, 'description')), 'La descripción es demasiado larga.', 'too long message');
  same(env.callsTo('create-work-order').length, 0, 'too long: no request');
});

test('server errors: fixed panel and per-field messages, never the server text, form stays editable', async () => {
  const server = 'SECRET-SERVER-TEXT';
  const cases = [
    [failure('VALIDATION_ERROR', 422, server, { location_id: server, description: server, unknown_key: server }), 'Revisa los campos marcados.', ['location', 'description']],
    [failure('NETWORK_ERROR', 0, server), 'No se pudo conectar con el servidor. Inténtalo de nuevo.', []],
    [failure('BAD_RESPONSE', 200, server), 'No se pudo guardar el parte. Inténtalo de nuevo.', []],
    [failure('INTERNAL_ERROR', 500, server), 'No se pudo guardar el parte. Inténtalo de nuevo.', []],
    [failure('SURPRISE', 418, server), 'No se pudo guardar el parte. Inténtalo de nuevo.', []],
    [success({}), 'No se pudo guardar el parte. Inténtalo de nuevo.', []]
  ];
  for (const [result, panelText, invalid] of cases) {
    const env = makeEnv({ routes: { 'create-work-order': result } });
    await openForm(env);
    await fillValid(env, false);
    byClass(env, 'hm-wof-save').fire('click');
    await flush();
    const panel = byClass(env, 'hm-wof-panel');
    ok(!panel.hidden, 'panel visible for ' + panelText);
    same(textOf(panel), 'error' + panelText, 'panel text');
    same(panel.getAttribute('role'), 'alert', 'panel role');
    ok(!byClass(env, 'hm-wof-save').disabled && !byClass(env, 'hm-wof-cancel').disabled, 'Guardar and Cancelar enabled again');
    same(textOf(byClass(env, 'hm-wof-save')), 'saveGuardar', 'Guardar label restored');
    ok(modal(env) !== null, 'form stays open');
    same(field(env, 'description').value, '  Fuga en el baño  ', 'description kept');
    same(['location', 'description'].filter((n) => field(env, n).getAttribute('aria-invalid') === 'true'), invalid, 'invalid fields');
    ok(!env.texts.some((t) => t.includes(server) || t.includes('VALIDATION_ERROR') || t.includes('SURPRISE')), 'server text or code in the DOM');
    if (invalid.length) {
      same(textOf(errorOf(env, 'location')), 'Selecciona una ubicación válida.', 'location message');
      same(textOf(errorOf(env, 'description')), 'La descripción es obligatoria.', 'description message');
      same(env.active, field(env, 'location'), 'focus on the first invalid field');
    }
  }
});

test('after an error a second save works and clears the previous errors', async () => {
  let first = true;
  const env = makeEnv({ routes: { 'create-work-order': () => { if (first) { first = false; return failure('NETWORK_ERROR', 0); } return success({ work_order: { id: 5 } }); } } });
  const { saved } = await openForm(env);
  await fillValid(env, false);
  byClass(env, 'hm-wof-save').fire('click');
  await flush();
  ok(!byClass(env, 'hm-wof-panel').hidden, 'panel shown');
  byClass(env, 'hm-wof-save').fire('click');
  await flush();
  same(modal(env), null, 'closed after the retry');
  same(saved.map((w) => w.id), [5], 'saved once');
  same(env.callsTo('create-work-order').length, 2, 'two requests in total');
});

test('UNAUTHENTICATED on save keeps the form as it is while the page leaves for login', async () => {
  const env = makeEnv({ routes: { 'create-work-order': failure('UNAUTHENTICATED', 401) } });
  await openForm(env);
  await fillValid(env, false);
  byClass(env, 'hm-wof-save').fire('click');
  await flush();
  ok(modal(env) !== null, 'form open');
  ok(byClass(env, 'hm-wof-panel').hidden, 'no panel');
  same(env.callsTo('create-work-order').length, 1, 'no extra request');
});

// ---------- load failures ----------

test('a failed initial call shows the load error without Guardar; Reintentar repeats all five, one retry at a time', async () => {
  let fail = true;
  const gate = deferred();
  let gated = false;
  const env = makeEnv({ routes: {
    'get-users': () => {
      if (fail) { return failure('INTERNAL_ERROR', 500, 'SECRET-LOAD'); }
      if (gated) { return gate; }
      return success({ users: [{ id: 2, first_name: 'Luis', last_names: 'Fake Dos' }] });
    }
  } });
  await openForm(env);
  const err = byClass(env, 'hm-wof-load-error');
  ok(!err.hidden, 'load error visible');
  same(textOf(err), 'errorNo se pudieron cargar los datos.Reintentar', 'load error text');
  ok(byClass(env, 'hm-wof-save').hidden, 'Guardar not available');
  ok(byClass(env, 'hm-wof-form').hidden, 'form hidden');
  ok(!env.texts.some((t) => t.includes('SECRET-LOAD')), 'server text hidden');
  const retry = byClass(env, 'hm-retry');
  fail = false;
  gated = true;
  retry.fire('click');
  retry.fire('click');
  retry.fire('click');
  await flush();
  same(env.callsTo('get-users').length, 2, 'one retry in flight, presses ignored');
  same(env.callsTo('get-location-types').length, 2, 'all five repeated');
  same(env.callsTo('get-priorities').length, 2, 'get-priorities repeated');
  ok(err.hidden, 'error hidden while retrying');
  gate.resolve(success({ users: [{ id: 2, first_name: 'Luis', last_names: 'Fake Dos' }] }));
  await flush();
  ok(!byClass(env, 'hm-wof-form').hidden && !byClass(env, 'hm-wof-save').hidden, 'form and Guardar after a good retry');
  same(optionLabels(field(env, 'assignee')), ['Sin asignar', 'Luis Fake Dos'], 'fresh options');
});

test('a rejected promise or a malformed list is a load failure; UNAUTHENTICATED keeps the loading state', async () => {
  const env = makeEnv({ routes: { 'get-locations': () => Promise.reject(new Error('boom')) } });
  await openForm(env);
  ok(!byClass(env, 'hm-wof-load-error').hidden, 'rejection is a load error');
  ok(!env.texts.some((t) => t.includes('boom')), 'rejection text hidden');
  const env2 = makeEnv({ routes: { 'get-users': success({ users: [{ id: 'x' }] }) } });
  await openForm(env2);
  ok(!byClass(env2, 'hm-wof-load-error').hidden, 'malformed list is a load error');
  const env3 = makeEnv({ routes: { 'get-level-1-typologies': failure('UNAUTHENTICATED', 401) } });
  await openForm(env3);
  ok(byClass(env3, 'hm-wof-load-error').hidden, 'no load error on UNAUTHENTICATED');
  ok(byClass(env3, 'hm-wof-form').hidden, 'the form stays hidden');
});

// ---------- discard ----------

test('discard: a changed form asks first; Seguir editando returns, Descartar closes; all three entry points ask', async () => {
  for (const how of ['cancel', 'close', 'escape', 'overlay']) {
    const env = makeEnv();
    const { trigger, saved } = await openForm(env);
    field(env, 'description').value = 'algo';
    const act = () => {
      if (how === 'cancel') { byClass(env, 'hm-wof-cancel').fire('click'); }
      if (how === 'close') { byClass(env, 'hm-wof-close').fire('click'); }
      if (how === 'escape') { modal(env).fire('keydown', { key: 'Escape' }); }
      if (how === 'overlay') { modal(env).fire('click'); }
    };
    act();
    const box = confirmBox(env);
    ok(box !== null, how + ': confirmation shown');
    ok(modal(env) !== null, how + ': form still open');
    const dlg = findAll(box, (n) => n.getAttribute('role') === 'alertdialog')[0];
    ok(dlg !== undefined, how + ': alertdialog role');
    ok(textOf(box).includes('¿Descartar los cambios?'), how + ': title');
    same(env.active, byClass(env, 'hm-wof-keep'), how + ': default focus on Seguir editando');
    same(textOf(byClass(env, 'hm-wof-keep')), 'Seguir editando', how + ': keep label');
    same(textOf(byClass(env, 'hm-wof-discard')), 'Descartar', how + ': discard label');
    act();
    same(findAll(env.body, (n) => hasClass(n, 'hm-wof-confirm-modal')).length, 1, how + ': no second confirmation');
    byClass(env, 'hm-wof-keep').fire('click');
    same(confirmBox(env), null, how + ': confirmation gone');
    ok(modal(env) !== null && field(env, 'description').value === 'algo', how + ': back to the form with the values');
    act();
    byClass(env, 'hm-wof-discard').fire('click');
    same(modal(env), null, how + ': form closed');
    same(confirmBox(env), null, how + ': confirmation closed');
    same(env.active, trigger, how + ': focus to the trigger');
    same(env.callsTo('create-work-order').length, 0, how + ': nothing saved');
    same(saved.length, 0, how + ': onSaved not called');
  }
  const env = makeEnv();
  await openForm(env);
  field(env, 'description').value = 'algo';
  byClass(env, 'hm-wof-cancel').fire('click');
  confirmBox(env).fire('keydown', { key: 'Escape' });
  same(confirmBox(env), null, 'Escape in the confirmation keeps editing');
  ok(modal(env) !== null, 'form open');
  field(env, 'description').value = '';
  byClass(env, 'hm-wof-cancel').fire('click');
  same(modal(env), null, 'back to the original values: clean again, closes silently');
});

// ---------- initial values ----------

test('initial values apply after the options load; invalid ids are ignored; the form starts clean', async () => {
  const env = makeEnv();
  const { handle } = await openForm(env, { initial: {
    description: 'Prefill', level1_typology_id: 1, level2_typology_id: 5, level3_typology_id: 51, location_id: 21, assignee_user_id: 3
  } });
  same(field(env, 'level1').value, '1', 'L1');
  same(field(env, 'level2').value, '5', 'L2');
  same(field(env, 'level3').value, '51', 'L3');
  same(field(env, 'priority').value, 'LOW', 'priority from the L3 default');
  same(field(env, 'location').value, '21', 'location');
  same(field(env, 'assignee').value, '3', 'assignee');
  same(field(env, 'description').value, 'Prefill', 'description');
  ok(!field(env, 'level2').disabled && !field(env, 'level3').disabled, 'L2 and L3 enabled');
  byClass(env, 'hm-wof-cancel').fire('click');
  same(modal(env), null, 'untouched initial form closes silently');
  handle.close();

  const env2 = makeEnv();
  await openForm(env2, { initial: { level1_typology_id: 1, level2_typology_id: 5, level3_typology_id: 50, priority: 'MEDIUM' } });
  same(field(env2, 'priority').value, 'MEDIUM', 'initial priority code wins over the L3 default');

  const env3 = makeEnv();
  await openForm(env3, { initial: {
    level1_typology_id: 999, level2_typology_id: 5, level3_typology_id: 50, location_id: 4242, assignee_user_id: 77, priority: 'URGENT', description: 7
  } });
  same(field(env3, 'level1').value, '', 'unknown L1 left empty');
  same(field(env3, 'level2').value, '', 'L2 empty');
  same(field(env3, 'location').value, '', 'unknown location left empty');
  same(field(env3, 'assignee').value, '', 'unknown assignee left empty');
  same(field(env3, 'priority').value, '', 'unknown priority code left empty');
  same(field(env3, 'description').value, '', 'non-string description ignored');
  same(env3.callsTo('get-level-2-typologies').length, 0, 'no cascade request for an unknown L1');

  const env4 = makeEnv();
  await openForm(env4, { initial: { level1_typology_id: 1, level2_typology_id: 7, level3_typology_id: 70 } });
  same(field(env4, 'level2').value, '', 'an L2 of another L1 is ignored');
  same(field(env4, 'level3').value, '', 'and so is its L3');
});

// ---------- safety ----------

test('API text appears only as text: markup in names and description is never parsed', async () => {
  const evil = '<img src=x onerror=alert(1)>';
  const env = makeEnv({ routes: {
    'get-location-types': success({ location_types: [{ id: 1, name: evil }] }),
    'get-locations': success({ locations: [{ id: 11, name: evil, location_type: { id: 1, name: evil } }] }),
    'get-level-1-typologies': success({ level1_typologies: [{ id: 1, name: evil }] }),
    'get-users': success({ users: [{ id: 2, first_name: evil, last_names: evil }] }),
    'get-level-2-typologies': success({ level2_typologies: [{ id: 5, name: evil, level1_typology_id: 1 }] }),
    'get-level-3-typologies': success({ level3_typologies: [{ id: 50, name: evil, level2_typology_id: 5, default_priority: { code: 'HIGH', name: evil } }] })
  } });
  await openForm(env, { initial: { description: evil, level1_typology_id: 1, level2_typology_id: 5, level3_typology_id: 50, location_id: 11, assignee_user_id: 2 } });
  ok(env.texts.includes(evil), 'set through textContent');
  same(findAll(env.body, (n) => n.tagName === 'IMG' || n.tagName === 'SCRIPT').length, 0, 'no element created from API text');
  same(field(env, 'description').value, evil, 'description kept verbatim');
  same(optionLabels(field(env, 'level3')), ['Selecciona una tipología', evil], 'option label is text');
});

test('no storage, cookie, console, direct fetch or other endpoint at any point', async () => {
  const env = makeEnv();
  await openForm(env);
  await fillValid(env, true);
  byClass(env, 'hm-wof-save').fire('click');
  await flush();
  clean(env, 'whole flow');
  same(env.calls.map((c) => c.endpoint).sort(), [
    'create-work-order', 'get-level-1-typologies', 'get-level-2-typologies', 'get-level-3-typologies', 'get-location-types', 'get-locations', 'get-priorities', 'get-users'
  ], 'only the catalog endpoints and create-work-order');
  same(env.replaced, [], 'no navigation');
});

test('the pure helpers are exposed and there is no fixed priority list', () => {
  const env = makeEnv();
  for (const name of ['open', 'parseId', 'groupLocations', 'validate', 'buildBody', 'outcome']) {
    ok(typeof env.form[name] === 'function', name + ' exposed');
  }
  ok(!('priorities' in env.form), 'no priorities list exposed');
  same(env.form.copy.toast(9), 'Parte #9 creado', 'toast copy');
});

// ---------- priorities from get-priorities ----------

test('priority options and labels come from the get-priorities response, whatever it contains', async () => {
  const custom = success({ priorities: [priorityOf('URGENT', 'Urgente fake'), priorityOf('HIGH', 'Alta fake'), priorityOf('LOW', 'Baja fake')] });
  const env = makeEnv({ routes: { 'get-priorities': custom } });
  await openForm(env);
  same(env.callsTo('get-priorities').map((c) => c.body), [{}], 'one call with an empty body');
  same(optionValues(field(env, 'priority')), ['', 'URGENT', 'HIGH', 'LOW'], 'codes from the stub');
  same(optionLabels(field(env, 'priority')), ['Selecciona una prioridad', 'Urgente fake', 'Alta fake', 'Baja fake'], 'labels from the stub');
  await choose(env, 'level1', '1');
  await choose(env, 'level2', '5');
  await choose(env, 'level3', '50');
  same(field(env, 'priority').value, 'HIGH', 'L3 default selected by code among the loaded options');
  await choose(env, 'level3', '51');
  same(field(env, 'priority').value, 'LOW', 'another default code');

  const env2 = makeEnv({ routes: { 'get-priorities': success({ priorities: [priorityOf('LOW', 'Baja')] }) } });
  await openForm(env2);
  await choose(env2, 'level1', '1');
  await choose(env2, 'level2', '5');
  await choose(env2, 'level3', '50');
  same(field(env2, 'priority').value, '', 'a default code missing from the list leaves the select unselected');

  const env3 = makeEnv({ routes: { 'get-priorities': success({ priorities: [] }) } });
  await openForm(env3);
  same(optionValues(field(env3, 'priority')), [''], 'an empty list gives only the placeholder');
});

test('a failed or malformed get-priorities shows the load error with Reintentar, never an empty select', async () => {
  const bad = [
    failure('INTERNAL_ERROR', 500, 'SECRET-PRIO'),
    failure('NETWORK_ERROR', 0, 'SECRET-PRIO'),
    success({}),
    success({ priorities: 'x' }),
    success({ priorities: [{ code: 'LOW' }] }),
    success({ priorities: [{ name: 'Baja' }] }),
    success({ priorities: [priorityOf('LOW', 'Baja'), priorityOf('LOW', 'Otra')] }),
    () => Promise.reject(new Error('boom'))
  ];
  for (const result of bad) {
    const env = makeEnv({ routes: { 'get-priorities': typeof result === 'function' ? result : () => result } });
    await openForm(env);
    const err = byClass(env, 'hm-wof-load-error');
    ok(!err.hidden, 'load error visible');
    same(textOf(err), 'errorNo se pudieron cargar los datos.Reintentar', 'fixed Spanish text with Reintentar');
    ok(byClass(env, 'hm-wof-form').hidden && byClass(env, 'hm-wof-save').hidden, 'no form, no Guardar');
    ok(!env.texts.some((t) => t.includes('SECRET-PRIO') || t.includes('boom')), 'server text hidden');
    same(env.active, byClass(env, 'hm-retry'), 'focus on Reintentar');
  }
  let fail = true;
  const env = makeEnv({ routes: { 'get-priorities': () => (fail ? failure('INTERNAL_ERROR', 500) : success({ priorities: [priorityOf('LOW', 'Baja')] })) } });
  await openForm(env);
  fail = false;
  byClass(env, 'hm-retry').fire('click');
  await flush();
  ok(!byClass(env, 'hm-wof-form').hidden && byClass(env, 'hm-wof-load-error').hidden, 'Reintentar recovers');
  same(optionValues(field(env, 'priority')), ['', 'LOW'], 'options after the retry');

  const env2 = makeEnv({ routes: { 'get-priorities': failure('UNAUTHENTICATED', 401) } });
  await openForm(env2);
  ok(byClass(env2, 'hm-wof-load-error').hidden && byClass(env2, 'hm-wof-form').hidden, 'UNAUTHENTICATED keeps the loading state');
});

test('the submitted body carries the chosen priority code', async () => {
  const env = makeEnv({ routes: { 'get-priorities': success({ priorities: [priorityOf('URGENT', 'Urgente fake'), priorityOf('HIGH', 'Alta fake')] }) } });
  await openForm(env);
  await fillValid(env, false);
  await choose(env, 'priority', 'URGENT');
  byClass(env, 'hm-wof-save').fire('click');
  await flush();
  const body = env.callsTo('create-work-order')[0].body;
  same(body.priority, 'URGENT', 'the chosen code, not the L3 default');
  same(body, { location_id: 11, level3_typology_id: 50, priority: 'URGENT', description: '  Fuga en el baño  ' }, 'exact body');
});

test('markDirty: an untouched form asks to discard (Cancelar, close, Escape, overlay); the default is not dirty', async () => {
  for (const how of ['cancel', 'close', 'escape', 'overlay']) {
    const env = makeEnv();
    const { trigger, saved } = await openForm(env, { markDirty: true, initial: { description: 'Fuga' } });
    ok(modal(env) !== null, how + ': open');
    if (how === 'cancel') { byClass(env, 'hm-wof-cancel').fire('click'); }
    if (how === 'close') { byClass(env, 'hm-wof-close').fire('click'); }
    if (how === 'escape') { modal(env).fire('keydown', { key: 'Escape' }); }
    if (how === 'overlay') { modal(env).fire('click'); }
    ok(confirmBox(env) !== null && modal(env) !== null, how + ': confirmation shown although nothing was touched');
    byClass(env, 'hm-wof-keep').fire('click');
    ok(modal(env) !== null && confirmBox(env) === null, how + ': Seguir editando keeps the form');
    byClass(env, 'hm-wof-cancel').fire('click');
    byClass(env, 'hm-wof-discard').fire('click');
    same(modal(env), null, how + ': Descartar closes');
    same(env.active, trigger, how + ': focus to the trigger');
    same(saved.length, 0, how + ': nothing saved');
  }
  for (const flag of [undefined, false, 'true', 1]) {
    const env = makeEnv();
    await openForm(env, { markDirty: flag, initial: { description: 'Fuga' } });
    byClass(env, 'hm-wof-cancel').fire('click');
    same(modal(env), null, 'markDirty ' + JSON.stringify(flag) + ': not dirty, closes silently');
  }
  const env = makeEnv();
  const { saved } = await openForm(env, { markDirty: true });
  await fillValid(env, false);
  byClass(env, 'hm-wof-save').fire('click');
  await flush();
  same(modal(env), null, 'a dirty-marked form still saves and closes without a prompt');
  same(saved.length, 1, 'onSaved called once');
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
