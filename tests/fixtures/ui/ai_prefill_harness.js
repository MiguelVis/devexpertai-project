// Node harness for public/assets/js/ai-prefill.js (feature ui-ai-prefill).
// Usage: node tests/fixtures/ui/ai_prefill_harness.js <public dir>
// Node built-ins only (vm, fs, path, assert). Loads auth.js and then ai-prefill.js into a vm context with a
// small fake DOM (document.body, createElement, querySelectorAll on [data-action="..."], textarea value,
// focus, style, listeners), a scripted HM.api.post and a stub HM.workOrderForm.open that records its
// options. Fake elements throw on innerHTML / outerHTML / insertAdjacentHTML; document.cookie, storage,
// console and fetch are spied. Prints "OK <n>" and exits 0, or "FAIL <test>: <message>" and exits 1 on the
// first failure. All names, ids and texts here are fake test values.
'use strict';

const vm = require('vm');
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const publicDir = process.argv[2];
if (!publicDir) {
  console.log('FAIL usage: node ai_prefill_harness.js <public dir>');
  process.exit(1);
}
const read = (rel) => fs.readFileSync(path.join(publicDir, rel), 'utf8');
const authSrc = read('assets/js/auth.js');
const aipSrc = read('assets/js/ai-prefill.js');
const ROOT = 'http://127.0.0.1:8128/';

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
const failure = (code, status, message) => ({ ok: false, status: status, data: null, error: { code: code, message: message || 'server text' } });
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
  const el = {
    tagName: tag.toUpperCase(),
    children: [],
    parentNode: null,
    hidden: false,
    disabled: false,
    style: {},
    value: '',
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
  return el;
}

// opts.noForm: HM.workOrderForm is not defined; opts.routes: scripted endpoints; opts.workOrders /
// opts.dashboard: define HM.workOrders.reloadAfterSave / HM.dashboard.load stubs; opts.noEncoder.
function makeEnv(opts) {
  const o = opts || {};
  const env = { calls: [], texts: [], focusLog: [], active: null, cookieReads: 0, cookieWrites: 0, consoleCalls: 0, fetchCalls: 0, storageTouches: 0, replaced: [], formCalls: [], order: [], fabs: [] };
  const body = makeElement(env, 'body');
  const fabs = [];
  for (let i = 0; i < (o.fabCount === undefined ? 2 : o.fabCount); i++) {
    const fab = makeElement(env, 'button');
    fab.setAttribute('data-action', 'new-ai');
    fabs.push(fab);
  }
  const document = {
    currentScript: { src: ROOT + 'assets/js/auth.js', hasAttribute(name) { return name === 'data-require-session'; } },
    body: body,
    createElement(tag) { return makeElement(env, tag); },
    getElementById() { return null; },
    querySelectorAll(selector) { return selector === '[data-action="new-ai"]' ? fabs : []; },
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
    setTimeout(fn) { return 1; },
    clearTimeout() {},
    console: new Proxy({}, { get: () => () => { env.consoleCalls++; } }),
    location: { href: ROOT + 'index.html', search: '', replace(url) { env.replaced.push(String(url)); } },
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
  const routes = Object.assign({ 'get-work-order-inference': success({ prefill: {} }) }, o.routes || {});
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
  if (!o.noForm) {
    ctx.HM.workOrderForm = {
      open(options) {
        env.formCalls.push(options);
        return { close() {} };
      }
    };
  }
  if (o.workOrders) {
    ctx.HM.workOrders = { reloadAfterSave() { env.order.push('list'); } };
  }
  if (o.dashboard) {
    ctx.HM.dashboard = { load() { env.order.push('dashboard'); } };
  }
  vm.runInContext(aipSrc, ctx, { filename: 'ai-prefill.js' });
  env.HM = ctx.HM;
  env.aip = ctx.HM.aiPrefill;
  env.body = body;
  env.fabs = fabs;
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
const byClass = (env, c) => findAll(env.body, (n) => hasClass(n, c))[0] || null;
const modal = (env) => findAll(env.body, (n) => hasClass(n, 'hm-aip-modal'))[0] || null;
const confirmBox = (env) => byClass(env, 'hm-aip-confirm-modal');
const field = (env) => byId(env, 'hm-aip-description');
const fieldError = (env) => byId(env, 'hm-aip-description-error');
const sendButton = (env) => byClass(env, 'hm-aip-send');
const cancelButton = (env) => byClass(env, 'hm-aip-cancel');
const closeButton = (env) => byClass(env, 'hm-wof-close');

function clean(env, label) {
  same(env.cookieWrites, 0, label + ': document.cookie written');
  same(env.cookieReads, 0, label + ': document.cookie read');
  same(env.consoleCalls, 0, label + ': console called');
  same(env.fetchCalls, 0, label + ': fetch called');
  same(env.storageTouches, 0, label + ': storage touched');
}

function opened(env, extra) {
  const trigger = makeElement(env, 'button');
  const saved = [];
  const handle = env.aip.open(Object.assign({ trigger: trigger, onSaved: (wo) => saved.push(wo) }, extra || {}));
  return { handle: handle, trigger: trigger, saved: saved };
}

async function send(env, text) {
  field(env).value = text;
  sendButton(env).fire('click');
  await flush();
}

const FULL = {
  location: { id: 11, name: '205', location_type: { id: 1, name: 'Habitación' } },
  level1_typology: { id: 1, name: 'Avería' },
  level2_typology: { id: 5, name: 'Fontanería' },
  level3_typology: { id: 50, name: 'Fuga' },
  priority: { code: 'HIGH', name: 'Alta' },
  assignee: { id: 2, first_name: 'Luis', last_names: 'Fake Dos' }
};
const NULLS = { location: null, level1_typology: null, level2_typology: null, level3_typology: null, priority: null, assignee: null };

const tests = [];
function test(name, fn) { tests.push([name, fn]); }

// ---------- pure helpers ----------

test('validate table: blank, whitespace, 65535 vs 65536 bytes, multi-byte', () => {
  const v = makeEnv().aip.validate;
  same(v('Fuga de agua'), { ok: true, message: '' }, 'valid');
  same(v(''), { ok: false, message: 'Campo obligatorio' }, 'empty');
  same(v(' \n\t '), { ok: false, message: 'Campo obligatorio' }, 'whitespace');
  same(v(undefined), { ok: false, message: 'Campo obligatorio' }, 'undefined');
  same(v(null), { ok: false, message: 'Campo obligatorio' }, 'null');
  same(v('a'.repeat(65535)).ok, true, '65535 bytes');
  same(v('a'.repeat(65536)), { ok: false, message: 'La descripción es demasiado larga.' }, '65536 bytes');
  same(v('é'.repeat(32767)).ok, true, '65534 bytes with 2-byte characters');
  same(v('é'.repeat(32768)).message, 'La descripción es demasiado larga.', '65536 bytes with 2-byte characters');
  same(v('€'.repeat(21845)).ok, true, '65535 bytes with 3-byte characters');
  same(v('€'.repeat(21846)).ok, false, '65538 bytes with 3-byte characters');
  same(v('😀'.repeat(16383)).ok, true, '65532 bytes with 4-byte characters');
  same(v('😀'.repeat(16384)).ok, false, '65536 bytes with 4-byte characters');
  const noEncoder = makeEnv({ noEncoder: true }).aip.validate;
  same(noEncoder('é'.repeat(32767)).ok, true, 'fallback counter: 65534 bytes');
  same(noEncoder('😀'.repeat(16384)).ok, false, 'fallback counter: 4-byte characters');
  same(noEncoder('a'.repeat(65536)).ok, false, 'fallback counter: 65536 bytes');
});

test('outcome table: code decides, never the status or the message', () => {
  const o = makeEnv().aip.outcome;
  same(o(success({ prefill: FULL })), { kind: 'prefill', prefill: FULL }, 'valid prefill');
  same(o(success({ prefill: NULLS })).kind, 'prefill', 'all-null prefill is still a prefill');
  same(o(success({ prefill: {} })).kind, 'prefill', 'empty prefill object');
  same(o(success({})).kind, 'none', 'prefill missing');
  same(o(success({ prefill: [] })).kind, 'none', 'prefill array');
  same(o(success({ prefill: 'x' })).kind, 'none', 'prefill string');
  same(o(success({ prefill: null })).kind, 'none', 'prefill null');
  same(o(success(null)).kind, 'none', 'no data');
  same(o(success([])).kind, 'none', 'data array');
  same(o(failure('UNAUTHENTICATED', 401)), { kind: 'redirect' }, 'UNAUTHENTICATED');
  same(o(failure('UNAUTHENTICATED', 200)).kind, 'redirect', 'UNAUTHENTICATED whatever the status');
  for (const code of ['AI_PREFILL_UNAVAILABLE', 'AI_PREFILL_FAILED', 'NETWORK_ERROR', 'BAD_RESPONSE', 'INTERNAL_ERROR', 'VALIDATION_ERROR', 'SOMETHING_NEW']) {
    same(o(failure(code, 503)), { kind: 'none' }, code);
  }
  same(o(failure('AI_PREFILL_FAILED', 401)).kind, 'none', 'a 401 status with another code is not a redirect');
  same(o({ ok: false, status: 401, data: null, error: null }).kind, 'none', 'no error object');
  same(o({ ok: false, error: { code: 5 } }).kind, 'none', 'non-string code');
  same(o(null).kind, 'none', 'null result');
  same(o(undefined).kind, 'none', 'undefined result');
  same(o({ ok: true, status: 500, data: { prefill: {} } }).kind, 'prefill', 'the status is ignored');
});

test('toInitial table: only well-formed non-null items, description as typed', () => {
  const t = makeEnv().aip.toInitial;
  same(t('  Fuga  ', FULL), {
    description: '  Fuga  ', location_id: 11, level1_typology_id: 1, level2_typology_id: 5,
    level3_typology_id: 50, assignee_user_id: 2, priority: 'HIGH'
  }, 'all keys, untrimmed description');
  same(t('x', NULLS), { description: 'x' }, 'all null');
  same(t('x', {}), { description: 'x' }, 'empty prefill');
  same(t('x', undefined), { description: 'x' }, 'no prefill');
  same(t('x', null), { description: 'x' }, 'null prefill');
  same(t('x', [1]), { description: 'x' }, 'array prefill');
  same(t('x', { location: { id: 11 }, priority: null, assignee: null }), { description: 'x', location_id: 11 }, 'mixed');
  same(t('x', { location: { id: 0 } }), { description: 'x' }, 'id 0');
  same(t('x', { location: { id: '3' } }), { description: 'x' }, 'id "3"');
  same(t('x', { location: { id: 1.5 } }), { description: 'x' }, 'id 1.5');
  same(t('x', { location: { id: -2 } }), { description: 'x' }, 'id -2');
  same(t('x', { location: { name: 'sin id' } }), { description: 'x' }, 'id missing');
  same(t('x', { location: 7 }), { description: 'x' }, 'item not an object');
  same(t('x', { location: [3] }), { description: 'x' }, 'item an array');
  same(t('x', { assignee: { id: 1 } }), { description: 'x', assignee_user_id: 1 }, 'smallest valid id');
  same(t('x', { priority: { code: 5 } }), { description: 'x' }, 'priority code not a string');
  same(t('x', { priority: { code: '' } }), { description: 'x' }, 'priority code empty');
  same(t('x', { priority: 'HIGH' }), { description: 'x' }, 'priority not an object');
  same(t('x', { priority: { id: 3, name: 'Alta' } }), { description: 'x' }, 'priority without code');
  same(t('x', { priority: { code: 'URGENT' } }), { description: 'x', priority: 'URGENT' }, 'priority code only');
  same(t('x', { unknown_key: { id: 4 }, creator: { id: 9 } }), { description: 'x' }, 'unknown keys never copied');
});

// ---------- dialog ----------

test('open: dialog structure, copy and focus; nothing is requested', () => {
  const env = makeEnv();
  const { handle, trigger } = opened(env);
  ok(handle && typeof handle.close === 'function', 'a handle with close()');
  const m = modal(env);
  ok(m !== null && hasClass(m, 'w3-modal') && m.style.display === 'block', 'a w3-modal that is shown');
  const dlg = findAll(m, (n) => n.getAttribute('role') === 'dialog')[0];
  ok(dlg !== undefined, 'role dialog');
  same(dlg.getAttribute('aria-modal'), 'true', 'aria-modal');
  same(dlg.getAttribute('aria-labelledby'), 'hm-aip-title', 'labelled by the title');
  same(textOf(byId(env, 'hm-aip-title')), 'Nuevo parte con IA', 'title text (uppercased by CSS)');
  ok(textOf(byClass(env, 'hm-wof-header')).includes('auto_awesome'), 'header icon');
  same(closeButton(env).getAttribute('aria-label'), 'Cerrar', 'close button label');
  const label = findAll(m, (n) => n.tagName === 'LABEL')[0];
  same(label.getAttribute('for'), 'hm-aip-description', 'label for the textarea');
  ok(textOf(label).startsWith('Descripción del parte'), 'label text');
  same(field(env).tagName, 'TEXTAREA', 'a textarea');
  same(field(env).getAttribute('aria-required'), 'true', 'aria-required');
  same(env.active, field(env), 'the textarea has focus');
  same(textOf(cancelButton(env)), 'Cancelar', 'Cancelar');
  same(textOf(sendButton(env)), 'auto_awesomeEnviar', 'Enviar with its icon');
  ok(hasClass(sendButton(env), 'hm-button-primary'), 'Enviar is the primary button');
  ok(hasClass(byClass(env, 'hm-wof-footer'), 'hm-wof-footer') && byClass(env, 'hm-wof-footer').children.includes(sendButton(env)), 'both buttons live in the footer');
  ok(fieldError(env).hidden === true, 'no error shown');
  ok(byClass(env, 'hm-spinner').hidden === true, 'no spinner yet');
  same(env.calls.length, 0, 'nothing requested');
  same(env.formCalls.length, 0, 'the form is not opened');
  clean(env, 'open');
  same(trigger.tagName, 'BUTTON', 'trigger kept');
});

test('a second open while the dialog is up returns null and adds nothing; it can open again after closing', () => {
  const env = makeEnv();
  const first = opened(env);
  same(env.aip.open({ trigger: first.trigger }), null, 'second open() returns null');
  same(findAll(env.body, (n) => hasClass(n, 'hm-aip-modal')).length, 1, 'one dialog');
  env.fabs[0].fire('click');
  env.fabs[1].fire('click');
  same(findAll(env.body, (n) => hasClass(n, 'hm-aip-modal')).length, 1, 'FAB presses while open do nothing');
  first.handle.close();
  same(modal(env), null, 'closed');
  same(env.active, first.trigger, 'focus returns to the trigger');
  env.fabs[0].fire('click');
  ok(modal(env) !== null, 'opens again from the FAB');
  same(env.active, field(env), 'textarea focused again');
});

test('FAB wiring: every [data-action="new-ai"] opens the dialog with itself as trigger; none without the form component', () => {
  const env = makeEnv();
  same(env.fabs[0].listenerCount(), 1, 'one listener on the first FAB');
  same(env.fabs[1].listenerCount(), 1, 'one listener on the second FAB');
  env.fabs[1].fire('click');
  ok(modal(env) !== null, 'FAB opens the dialog');
  byClass(env, 'hm-aip-cancel').fire('click');
  same(env.active, env.fabs[1], 'focus returns to the FAB that opened it');
  const bare = makeEnv({ noForm: true });
  same(bare.fabs[0].listenerCount(), 0, 'no wiring without HM.workOrderForm');
  bare.fabs[0].fire('click');
  same(modal(bare), null, 'the FAB stays inert');
  same(makeEnv({ fabCount: 0 }).calls.length, 0, 'no FAB on the page is fine');
});

test('client validation: blank and too long send nothing, show fixed text with aria-invalid, keep the text and the focus', async () => {
  const env = makeEnv();
  opened(env);
  sendButton(env).fire('click');
  same(env.calls.length, 0, 'blank: no request');
  same(textOf(fieldError(env)), 'Campo obligatorio', 'blank: message');
  ok(fieldError(env).hidden === false, 'blank: message visible');
  same(field(env).getAttribute('aria-invalid'), 'true', 'blank: aria-invalid');
  same(field(env).getAttribute('aria-describedby'), 'hm-aip-description-error', 'blank: described by the error');
  same(env.active, field(env), 'blank: focus on the textarea');
  await send(env, '  \n ');
  same(env.calls.length, 0, 'whitespace: no request');
  same(field(env).value, '  \n ', 'whitespace: text kept');
  const long = 'a'.repeat(65536);
  await send(env, long);
  same(env.calls.length, 0, 'too long: no request');
  same(textOf(fieldError(env)), 'La descripción es demasiado larga.', 'too long: message');
  same(field(env).value, long, 'too long: text kept');
  same(env.formCalls.length, 0, 'the form never opened');
  field(env).fire('input');
  ok(fieldError(env).hidden === true && field(env).getAttribute('aria-invalid') === null, 'typing clears the error');
  same(field(env).getAttribute('aria-describedby'), 'hm-aip-hint', 'description restored to the hint');
  await send(env, 'a'.repeat(65535));
  same(env.callsTo('get-work-order-inference').length, 1, '65535 bytes is sent');
});

test('analysing: exactly one request with only the untrimmed description; the dialog is locked until it settles', async () => {
  const gate = deferred();
  const env = makeEnv({ routes: { 'get-work-order-inference': () => gate } });
  const { trigger } = opened(env);
  const text = '  Fuga de agua en la 205  ';
  field(env).value = text;
  sendButton(env).fire('click');
  sendButton(env).fire('click');
  await flush();
  same(env.calls.length, 1, 'one request despite two presses');
  same(env.calls[0], { endpoint: 'get-work-order-inference', body: { description: text } }, 'exact endpoint and body');
  same(Object.keys(env.calls[0].body), ['description'], 'only the description key');
  same(textOf(sendButton(env)), 'auto_awesomeAnalizando…', 'Analizando… text');
  same(sendButton(env).label.textContent, 'Analizando…', 'label span');
  ok(sendButton(env).disabled === true, 'Enviar disabled');
  ok(cancelButton(env).disabled === true && closeButton(env).disabled === true && field(env).disabled === true, 'Cancelar, close and the textarea disabled');
  ok(byClass(env, 'hm-spinner').hidden === false, 'spinner visible');
  ok(findAll(env.body, (n) => n.textContent === 'auto_awesome' && n.hidden === true).length >= 1, 'the Enviar icon is hidden while the spinner shows');
  same(findAll(env.body, (n) => n.getAttribute('role') === 'dialog')[0].getAttribute('aria-busy'), 'true', 'aria-busy');
  cancelButton(env).fire('click');
  closeButton(env).fire('click');
  modal(env).fire('keydown', { key: 'Escape' });
  modal(env).fire('click');
  ok(modal(env) !== null && confirmBox(env) === null, 'Cancelar, close, Escape and the overlay are ignored while analysing');
  same(env.formCalls.length, 0, 'the form is not open yet');
  gate.resolve(success({ prefill: NULLS }));
  await flush();
  same(modal(env), null, '5a closed after the answer');
  same(env.formCalls.length, 1, 'the form opened once');
  same(env.calls.length, 1, 'still one request');
  same(env.formCalls[0].trigger, trigger, 'trigger handed to the form');
});

// ---------- hand-off to the form ----------

test('success: 5a closes and the form opens in create mode with the exact initial, markDirty and the trigger', async () => {
  const env = makeEnv({ routes: { 'get-work-order-inference': success({ prefill: FULL }) } });
  const { trigger } = opened(env);
  await send(env, 'Fuga en la 205 ');
  same(modal(env), null, '5a removed');
  same(confirmBox(env), null, 'no confirmation');
  same(env.formCalls.length, 1, 'form opened once');
  const call = env.formCalls[0];
  same(call.mode, 'create', 'create mode');
  same(call.markDirty, true, 'markDirty true');
  same(call.trigger, trigger, 'trigger passed');
  same(call.initial, {
    description: 'Fuga en la 205 ', location_id: 11, level1_typology_id: 1, level2_typology_id: 5,
    level3_typology_id: 50, assignee_user_id: 2, priority: 'HIGH'
  }, 'exact initial');
  ok(typeof call.onSaved === 'function', 'an onSaved callback');
  same(Object.keys(call).sort(), ['initial', 'markDirty', 'mode', 'onSaved', 'trigger'], 'exact option keys');
  same(env.active === trigger, false, 'focus was not given back to the FAB before the form opens');
  clean(env, 'success');
});

test('nothing determined, unknown room and mixed results open the form with the non-null fields only and no message', async () => {
  const cases = [
    [success({ prefill: NULLS }), { description: 'x' }],
    [success({ prefill: Object.assign({}, FULL, { location: null }) }), {
      description: 'x', level1_typology_id: 1, level2_typology_id: 5, level3_typology_id: 50, assignee_user_id: 2, priority: 'HIGH'
    }],
    [success({ prefill: { location: { id: 11 }, level1_typology: null, priority: { code: 'LOW' }, bad: 1 } }), { description: 'x', location_id: 11, priority: 'LOW' }],
    [success({ prefill: { location: { id: 0 }, level3_typology: { id: '4' }, assignee: 'x', priority: { code: 3 } } }), { description: 'x' }]
  ];
  for (let i = 0; i < cases.length; i++) {
    const env = makeEnv({ routes: { 'get-work-order-inference': cases[i][0] } });
    opened(env);
    await send(env, 'x');
    same(env.formCalls.length, 1, 'case ' + i + ': form opened');
    same(env.formCalls[0].initial, cases[i][1], 'case ' + i + ': initial');
    same(env.formCalls[0].markDirty, true, 'case ' + i + ': dirty');
    same(modal(env), null, 'case ' + i + ': 5a closed');
    same(findAll(env.body, () => true).length, 0, 'case ' + i + ': nothing left in the page (no message)');
  }
});

test('failure of any kind except UNAUTHENTICATED opens the form with only the description and shows nothing', async () => {
  const codes = ['AI_PREFILL_UNAVAILABLE', 'AI_PREFILL_FAILED', 'VALIDATION_ERROR', 'INTERNAL_ERROR', 'NETWORK_ERROR', 'BAD_RESPONSE', 'WHATEVER'];
  for (const code of codes) {
    const env = makeEnv({ routes: { 'get-work-order-inference': failure(code, 503, 'SECRET-SERVER-TEXT') } });
    opened(env);
    await send(env, '  Descripción  ');
    same(env.formCalls.length, 1, code + ': form opened');
    same(env.formCalls[0].initial, { description: '  Descripción  ' }, code + ': description only');
    same(env.formCalls[0].markDirty, true, code + ': dirty');
    same(modal(env), null, code + ': 5a closed');
    ok(!env.texts.some((t) => t.includes('SECRET-SERVER-TEXT')), code + ': the server text is never used');
    same(findAll(env.body, () => true).length, 0, code + ': no message of any kind');
  }
  for (const odd of [success({}), success({ prefill: [] }), success({ prefill: 'x' }), { ok: true, status: 200, data: null, error: null }, null, undefined]) {
    const env = makeEnv({ routes: { 'get-work-order-inference': odd === undefined ? () => undefined : odd } });
    opened(env);
    await send(env, 'x');
    same(env.formCalls.length, 1, 'unusable body: form opened');
    same(env.formCalls[0].initial, { description: 'x' }, 'unusable body: description only');
  }
});

test('a thrown or rejected HM.api.post is handled like an all-null result', async () => {
  const thrown = makeEnv({ routes: { 'get-work-order-inference': () => { throw new Error('boom'); } } });
  opened(thrown);
  await send(thrown, 'x');
  same(thrown.formCalls.length, 1, 'thrown: form opened');
  same(thrown.formCalls[0].initial, { description: 'x' }, 'thrown: description only');
  same(modal(thrown), null, 'thrown: 5a closed');
  const rejected = makeEnv({ routes: { 'get-work-order-inference': () => Promise.reject(new Error('boom2')) } });
  opened(rejected);
  await send(rejected, 'y');
  same(rejected.formCalls[0].initial, { description: 'y' }, 'rejected: description only');
  ok(!rejected.texts.some((t) => t.includes('boom2')), 'rejection text never shown');
});

test('UNAUTHENTICATED keeps the dialog locked and never opens the form', async () => {
  const env = makeEnv({ routes: { 'get-work-order-inference': failure('UNAUTHENTICATED', 401) } });
  opened(env);
  await send(env, 'x');
  same(env.formCalls.length, 0, 'form not opened');
  ok(modal(env) !== null, '5a stays');
  same(textOf(sendButton(env)), 'auto_awesomeAnalizando…', 'still analysing');
  ok(sendButton(env).disabled === true && cancelButton(env).disabled === true, 'still locked');
  modal(env).fire('keydown', { key: 'Escape' });
  ok(modal(env) !== null && confirmBox(env) === null, 'Escape still ignored');
  sendButton(env).fire('click');
  same(env.calls.length, 1, 'no second request');
});

test('a late answer after the dialog was closed through its handle does nothing', async () => {
  const gate = deferred();
  const env = makeEnv({ routes: { 'get-work-order-inference': () => gate } });
  const { handle } = opened(env);
  await send(env, 'x');
  handle.close();
  same(modal(env), null, 'closed through the handle');
  gate.resolve(success({ prefill: FULL }));
  await flush();
  same(env.formCalls.length, 0, 'the late answer does not open the form');
});

// ---------- discard ----------

test('discard: empty closes silently and refocuses the FAB; text asks first; Seguir editando and Descartar send nothing', async () => {
  for (const how of ['cancel', 'close', 'escape', 'overlay']) {
    const act = (env) => {
      if (how === 'cancel') { cancelButton(env).fire('click'); }
      if (how === 'close') { closeButton(env).fire('click'); }
      if (how === 'escape') { modal(env).fire('keydown', { key: 'Escape' }); }
      if (how === 'overlay') { modal(env).fire('click'); }
    };
    const empty = makeEnv();
    const e = opened(empty);
    act(empty);
    same(modal(empty), null, how + ': empty closes');
    same(confirmBox(empty), null, how + ': no confirmation when empty');
    same(empty.active, e.trigger, how + ': focus back on the FAB');

    const env = makeEnv();
    const { trigger } = opened(env);
    field(env).value = 'algo';
    act(env);
    const box = confirmBox(env);
    ok(box !== null && modal(env) !== null, how + ': confirmation over the dialog');
    ok(findAll(box, (n) => n.getAttribute('role') === 'alertdialog').length === 1, how + ': alertdialog role');
    ok(textOf(box).includes('¿Descartar los cambios?'), how + ': title');
    same(textOf(byClass(env, 'hm-aip-keep')), 'Seguir editando', how + ': keep label');
    same(textOf(byClass(env, 'hm-aip-discard')), 'Descartar', how + ': discard label');
    ok(hasClass(byClass(env, 'hm-aip-discard'), 'hm-wof-discard'), how + ': discard styled as danger');
    same(env.active, byClass(env, 'hm-aip-keep'), how + ': default focus on Seguir editando');
    act(env);
    same(findAll(env.body, (n) => hasClass(n, 'hm-aip-confirm-modal')).length, 1, how + ': no second confirmation');
    byClass(env, 'hm-aip-keep').fire('click');
    ok(confirmBox(env) === null && modal(env) !== null && field(env).value === 'algo', how + ': back to the dialog with the text');
    act(env);
    byClass(env, 'hm-aip-discard').fire('click');
    same(modal(env), null, how + ': dialog closed');
    same(confirmBox(env), null, how + ': confirmation closed');
    same(env.active, trigger, how + ': focus back on the FAB');
    same(env.calls.length, 0, how + ': no request');
    same(env.formCalls.length, 0, how + ': form not opened');
  }
  const env = makeEnv();
  opened(env);
  field(env).value = 'algo';
  cancelButton(env).fire('click');
  confirmBox(env).fire('keydown', { key: 'Escape' });
  same(confirmBox(env), null, 'Escape in the confirmation keeps editing');
  ok(modal(env) !== null, 'dialog open');
});

// ---------- save from the AI flow ----------

test('onSaved reloads the list page, else the dashboard counts, then calls the caller callback', async () => {
  const both = makeEnv({ workOrders: true, dashboard: true, routes: { 'get-work-order-inference': success({ prefill: {} }) } });
  const a = opened(both);
  await send(both, 'x');
  both.formCalls[0].onSaved({ id: 9 });
  same(both.order, ['list'], 'the list reload wins when both exist');
  same(a.saved, [{ id: 9 }], 'caller callback called with the work order');

  const dash = makeEnv({ dashboard: true });
  const b = opened(dash);
  await send(dash, 'x');
  dash.formCalls[0].onSaved({ id: 10 });
  same(dash.order, ['dashboard'], 'dashboard load on the dashboard page');
  same(b.saved, [{ id: 10 }], 'caller callback after the reload');

  const none = makeEnv();
  await (async () => { opened(none); await send(none, 'x'); })();
  none.formCalls[0].onSaved({ id: 11 });
  same(none.order, [], 'nothing to reload and no error');

  const wired = makeEnv({ workOrders: true });
  wired.fabs[0].fire('click');
  field(wired).value = 'x';
  sendButton(wired).fire('click');
  await flush();
  wired.formCalls[0].onSaved({ id: 12 });
  same(wired.order, ['list'], 'FAB flow without a caller callback still reloads');

  const late = makeEnv({ routes: { 'get-work-order-inference': success({ prefill: {} }) } });
  late.HM.workOrders = { reloadAfterSave() { late.order.push('late-list'); } };
  opened(late);
  await send(late, 'x');
  late.formCalls[0].onSaved({ id: 13 });
  same(late.order, ['late-list'], 'the reload function is looked up at save time');
});

// ---------- safety ----------

test('API and user text appear only as text: markup is never parsed', async () => {
  const markup = '<img onerror=x src=y>';
  const env = makeEnv({ routes: { 'get-work-order-inference': failure('AI_PREFILL_FAILED', 502, markup) } });
  opened(env);
  await send(env, markup);
  same(env.formCalls[0].initial, { description: markup }, 'markup travels as a plain string');
  ok(!env.texts.some((t) => t.includes('onerror')), 'nothing from the response was rendered');
  const env2 = makeEnv();
  opened(env2);
  field(env2).value = markup;
  cancelButton(env2).fire('click');
  ok(confirmBox(env2) !== null, 'discard confirmation with markup in the textarea');
  clean(env2, 'markup');
});

test('no storage, cookie, console, direct fetch or other endpoint at any point', async () => {
  const env = makeEnv({ routes: { 'get-work-order-inference': success({ prefill: FULL }) } });
  env.fabs[0].fire('click');
  sendButton(env).fire('click');
  field(env).value = 'x';
  sendButton(env).fire('click');
  await flush();
  clean(env, 'flow');
  same(env.calls.map((c) => c.endpoint), ['get-work-order-inference'], 'only the inference endpoint');
  same(env.replaced, [], 'no navigation');
  const src = aipSrc;
  ok(!/innerHTML|outerHTML|insertAdjacentHTML|document\.write|error\.message|fetch\(|console|cookie|Storage/.test(src), 'source rules');
});

test('the public interface is exposed', () => {
  const a = makeEnv().aip;
  same(Object.keys(a).sort(), ['copy', 'open', 'outcome', 'toInitial', 'validate'], 'HM.aiPrefill keys');
  same(a.copy.send, 'Enviar', 'copy.send');
  same(a.copy.analysing, 'Analizando…', 'copy.analysing');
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
