// Node harness for public/assets/js/work-order-detail.js, the work order detail dialog (feature
// ui-work-order-detail, Change 2026-12-09: the detail is a dialog opened by "Ver", not a page).
// Usage: node tests/fixtures/ui/work_order_detail_harness.js <public dir>
// Node built-ins only (vm, fs, path, assert). Loads auth.js, work-orders.js (helpers), status-history.js
// (component, shared dialog slot, DOM helpers) and work-order-detail.js into a vm context with a small fake
// DOM (the dialog is built by the script) and a stubbed HM.api.post. Fake elements throw on innerHTML /
// outerHTML / insertAdjacentHTML; document.cookie, storage, console, fetch and navigation are spied.
// Prints "OK <n>" and exits 0, or "FAIL <test>: <message>" and exits 1 on the first failure.
// All names, tokens and ids here are fake test values.
'use strict';

// Must be set before any Date is created so the local-time checks run in a known zone.
process.env.TZ = 'Europe/Madrid';

const vm = require('vm');
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const publicDir = process.argv[2];
if (!publicDir) {
  console.log('FAIL usage: node work_order_detail_harness.js <public dir>');
  process.exit(1);
}
const read = (rel) => fs.readFileSync(path.join(publicDir, rel), 'utf8');
const authSrc = read('assets/js/auth.js');
const listSrc = read('assets/js/work-orders.js');
const historySrc = read('assets/js/status-history.js');
const detailSrc = read('assets/js/work-order-detail.js');

const ROOT = 'http://127.0.0.1:8126/';

const plain = (value) => JSON.parse(JSON.stringify(value));

let assertions = 0;
function ok(condition, message) {
  assertions++;
  assert.ok(condition, message);
}
function same(actual, expected, message) {
  assertions++;
  assert.deepStrictEqual(plain(actual), plain(expected), message);
}

const entry = (changedAt, code, name, first, last) => ({
  changed_at: changedAt,
  status: { code: code, name: name },
  user: { id: 1, first_name: first, last_names: last }
});

// Oldest first, as the API returns it.
const HISTORY = [
  entry('2026-01-10T09:00:00Z', 'PENDING', 'Pendiente', 'Ana', 'Prueba'),
  entry('2026-01-11T10:30:00Z', 'ASSIGNED', 'Asignado', 'Luis', 'Fake Dos')
];
const DESCRIPTION = '  Fuga en el baño.\nSegunda línea con  dos espacios.\n\n    Cuarta línea con sangría.\n' + 'palabraMuyLarga'.repeat(12);

const order = (over) => Object.assign({
  id: 12,
  created_at: '2026-07-01T10:00:00Z',
  status: { code: 'ASSIGNED', name: 'Asignado' },
  priority: { code: 'HIGH', name: 'Alta' },
  location: { id: 3, name: 'Habitación 312', location_type: 'Habitación' },
  level1_typology: { id: 1, name: 'Fontanería' },
  level2_typology: { id: 2, name: 'Grifería' },
  level3_typology: { id: 3, name: 'Fuga' },
  creator: { id: 1, first_name: 'Ana', last_names: 'Prueba' },
  assignee: { id: 2, first_name: 'Luis', last_names: 'Fake Dos' },
  description: DESCRIPTION,
  status_history: HISTORY
}, over || {});
const body = (over) => ({ work_order: order(over) });
const clone = (value) => JSON.parse(JSON.stringify(value));
const success = (data) => ({ ok: true, status: 200, data: clone(data), error: null });
const failure = (code, status, message) => ({ ok: false, status: status, data: null, error: { code: code, message: message || 'server text' } });

function makeElement(env, tag) {
  const map = new Map();
  const classes = new Set();
  const listeners = {};
  let text = '';
  const el = {
    tagName: tag.toUpperCase(),
    children: [],
    parentNode: null,
    hidden: false,
    style: {},
    classList: {
      add(c) { classes.add(c); },
      remove(c) { classes.delete(c); },
      contains(c) { return classes.has(c); }
    },
    getAttribute(name) { return map.has(name) ? map.get(name) : null; },
    setAttribute(name, value) { map.set(name, String(value)); },
    removeAttribute(name) { map.delete(name); },
    hasAttribute(name) { return map.has(name); },
    addEventListener(type, fn) { (listeners[type] || (listeners[type] = [])).push(fn); },
    listenerCount() { return Object.values(listeners).reduce((n, list) => n + list.length, 0); },
    appendChild(child) { child.parentNode = el; el.children.push(child); env.created.push(child); return child; },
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
    get isConnected() {
      for (let n = el; n; n = n.parentNode) {
        if (n === env.body) { return true; }
      }
      return false;
    },
    focus() { env.focused.push(el); env.active = el; },
    get textContent() { return text; },
    set textContent(value) { text = String(value); env.texts.push(text); },
    get innerHTML() { throw new Error('innerHTML read'); },
    set innerHTML(value) { throw new Error('innerHTML written'); },
    get outerHTML() { throw new Error('outerHTML read'); },
    set outerHTML(value) { throw new Error('outerHTML written'); },
    insertAdjacentHTML() { throw new Error('insertAdjacentHTML used'); },
    fire(type, extra) {
      for (const fn of (listeners[type] || []).slice()) {
        fn.call(el, Object.assign({ type: type, target: el }, extra || {}));
      }
    }
  };
  return el;
}

/** A promise that the test settles by hand. */
function deferred() {
  const d = {};
  d.promise = new Promise((resolve, reject) => { d.resolve = resolve; d.reject = reject; });
  return d;
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

/** options.script: results / deferreds / functions handed out by HM.api.post in order. */
function makeEnv(options) {
  const opts = options || {};
  const env = { calls: [], texts: [], created: [], cookieReads: 0, cookieWrites: 0, consoleCalls: 0, fetchCalls: 0, storageTouches: 0, assigned: [], replaced: [], focused: [], active: null };
  env.body = makeElement(env, 'body');
  const document = {
    currentScript: { src: ROOT + 'assets/js/auth.js', hasAttribute(name) { return name === 'data-require-session'; } },
    body: env.body,
    getElementById() { return null; },
    querySelectorAll() { return []; },
    createElement(tag) { return makeElement(env, tag); },
    addEventListener() {},
    get activeElement() { return env.active; },
    get cookie() { env.cookieReads++; return ''; },
    set cookie(value) { env.cookieWrites++; },
    write() { throw new Error('document.write used'); }
  };
  const ctx = {
    document: document,
    URL: URL,
    Date: Date,
    AbortController: AbortController,
    setTimeout: setTimeout,
    clearTimeout: clearTimeout,
    console: new Proxy({}, { get: () => () => { env.consoleCalls++; } }),
    location: {
      href: ROOT + 'work-orders.html',
      search: '',
      replace(url) { env.replaced.push(String(url)); },
      assign(url) { env.assigned.push(String(url)); }
    },
    history: { replaceState() {}, pushState() { env.assigned.push('pushState'); } },
    fetch() { env.fetchCalls++; return Promise.reject(new Error('no fetch')); }
  };
  ctx.window = ctx;
  vm.createContext(ctx);
  Object.defineProperty(ctx, 'localStorage', {
    configurable: true,
    value: { getItem() { return null; }, setItem() {}, removeItem() {} }
  });
  vm.runInContext(authSrc, ctx, { filename: 'auth.js' });
  document.currentScript = null;
  env.replaced.length = 0;
  for (const name of ['localStorage', 'sessionStorage']) {
    Object.defineProperty(ctx, name, {
      configurable: true,
      get() { env.storageTouches++; return { getItem() { return null; }, setItem() {}, removeItem() {} }; }
    });
  }
  const script = (opts.script || []).slice();
  ctx.HM.api.post = function (endpoint, requestBody, options2) {
    env.calls.push({ endpoint: endpoint, body: requestBody, options: options2 });
    const next = script.shift();
    if (next === undefined) {
      return Promise.reject(new Error('unscripted call'));
    }
    if (typeof next === 'function') {
      return next();
    }
    if (next && next.promise) {
      return next.promise;
    }
    return Promise.resolve(next);
  };
  // The load order of work-orders.html: work-orders.js (helpers; no list markup here), status-history.js, work-order-detail.js.
  vm.runInContext(listSrc, ctx, { filename: 'work-orders.js' });
  vm.runInContext(historySrc, ctx, { filename: 'status-history.js' });
  vm.runInContext(detailSrc, ctx, { filename: 'work-order-detail.js' });
  env.ctx = ctx;
  env.HM = ctx.HM;
  env.trigger = () => {
    const t = ctx.document.createElement('button');
    env.body.appendChild(t);
    return t;
  };
  return env;
}

function clean(env, label) {
  same(env.cookieWrites, 0, label + ': document.cookie written');
  same(env.cookieReads, 0, label + ': document.cookie read');
  same(env.consoleCalls, 0, label + ': console called');
  same(env.fetchCalls, 0, label + ': fetch called');
  same(env.storageTouches, 0, label + ': storage touched');
  same(env.assigned, [], label + ': navigated');
  same(env.replaced, [], label + ': redirected');
}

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
const byClass = (node, c) => findAll(node, (n) => hasClass(n, c));

/** The detail dialog modal currently in the body, or undefined. */
const modalOf = (env) => env.body.children.find((n) => hasClass(n, 'hm-wod-modal'));
const historyModalOf = (env) => env.body.children.find((n) => hasClass(n, 'hm-sh-modal'));
const parts = (env) => {
  const modal = modalOf(env);
  const dialog = modal.children[0];
  const [header, bodyNode, footer] = dialog.children;
  return {
    modal, dialog, header, body: bodyNode, footer,
    title: byClass(header, 'hm-wof-title')[0],
    closeX: byClass(header, 'hm-wof-close')[0],
    closeFooter: byClass(footer, 'hm-wod-close')[0],
    loading: bodyNode.children[0],
    error: bodyNode.children[1],
    notFound: bodyNode.children[2],
    content: bodyNode.children[3],
    retry: byClass(bodyNode, 'hm-retry')[0]
  };
};
const visible = (p) => ({ loading: !p.loading.hidden, error: !p.error.hidden, notfound: !p.notFound.hidden, detail: !p.content.hidden });
const LOADING = { loading: true, error: false, notfound: false, detail: false };
const ERROR = { loading: false, error: true, notfound: false, detail: false };
const NOTFOUND = { loading: false, error: false, notfound: true, detail: false };
const DETAIL = { loading: false, error: false, notfound: false, detail: true };

/** [label, value node] of each dl row of the loaded content, in order. */
const fieldsOf = (p) => {
  const dl = byClass(p.content, 'hm-detail-fields')[0];
  return dl.children.map((row) => [row.children[0].textContent, row.children[1].children[0]]);
};

const tests = [];
function test(name, fn) { tests.push([name, fn]); }

test('the module is exposed and the page markup is not needed', () => {
  const env = makeEnv();
  for (const name of ['parse', 'view', 'open']) {
    ok(typeof env.HM.workOrderDetail[name] === 'function', name + ' exposed');
  }
  ok(env.HM.workOrderDetail.parseId === undefined, 'the page-era parseId is gone');
  same(env.calls.length, 0, 'no request at load');
  ok(modalOf(env) === undefined, 'no dialog at load');
});

test('parse accepts the documented shape and yields the view model', () => {
  const env = makeEnv();
  const model = env.HM.workOrderDetail.parse(body());
  same(model, {
    id: 12,
    createdAt: '2026-07-01T10:00:00Z',
    status: { code: 'ASSIGNED', name: 'Asignado' },
    priority: { code: 'HIGH', name: 'Alta' },
    location: 'Habitación 312',
    level1: 'Fontanería',
    level2: 'Grifería',
    level3: 'Fuga',
    assignee: 'Luis Fake Dos',
    creator: 'Ana Prueba',
    description: DESCRIPTION,
    history: [
      { changedAt: '2026-01-10T09:00:00Z', status: { code: 'PENDING', name: 'Pendiente' }, user: 'Ana Prueba' },
      { changedAt: '2026-01-11T10:30:00Z', status: { code: 'ASSIGNED', name: 'Asignado' }, user: 'Luis Fake Dos' }
    ]
  }, 'full model');
  same(env.HM.workOrderDetail.parse(body({ assignee: null })).assignee, null, 'unassigned is null');
  same(env.HM.workOrderDetail.parse(body({ status_history: [] })).history, [], 'empty history is valid');
  same(env.HM.workOrderDetail.parse(body({ description: '' })).description, '', 'an empty description is valid');
  same(env.HM.workOrderDetail.parse(body({ description: '  keep  \n' })).description, '  keep  \n', 'the description is kept verbatim');
  const extra = body();
  extra.more = 1;
  extra.work_order.unknown_key = true;
  ok(env.HM.workOrderDetail.parse(extra) !== null, 'extra keys are ignored');
});

test('parse table', () => {
  const env = makeEnv();
  const parse = env.HM.workOrderDetail.parse;
  const mutate = (fn) => { const b = clone(body()); fn(b.work_order); return b; };
  const bad = [
    ['null', null], ['string', 'x'], ['array', []], ['empty object', {}],
    ['work_order null', { work_order: null }], ['work_order array', { work_order: [] }],
    ['no id', mutate((o) => { delete o.id; })],
    ['string id', mutate((o) => { o.id = '1'; })],
    ['id 0', mutate((o) => { o.id = 0; })],
    ['id 1.5', mutate((o) => { o.id = 1.5; })],
    ['no created_at', mutate((o) => { delete o.created_at; })],
    ['numeric created_at', mutate((o) => { o.created_at = 5; })],
    ['no description', mutate((o) => { delete o.description; })],
    ['null description', mutate((o) => { o.description = null; })],
    ['numeric description', mutate((o) => { o.description = 5; })],
    ['no status', mutate((o) => { delete o.status; })],
    ['status without name', mutate((o) => { delete o.status.name; })],
    ['status without code', mutate((o) => { delete o.status.code; })],
    ['priority without name', mutate((o) => { o.priority = { code: 'LOW' }; })],
    ['no location', mutate((o) => { delete o.location; })],
    ['location without name', mutate((o) => { o.location = { id: 1 }; })],
    ['level1 without name', mutate((o) => { o.level1_typology = {}; })],
    ['level2 missing', mutate((o) => { delete o.level2_typology; })],
    ['level3 numeric name', mutate((o) => { o.level3_typology = { name: 3 }; })],
    ['no creator', mutate((o) => { delete o.creator; })],
    ['creator without names', mutate((o) => { o.creator = { id: 1 }; })],
    ['creator string', mutate((o) => { o.creator = 'Ana'; })],
    ['assignee undefined', mutate((o) => { delete o.assignee; })],
    ['assignee without names', mutate((o) => { o.assignee = { id: 1 }; })],
    ['assignee string', mutate((o) => { o.assignee = 'Luis'; })],
    ['no status_history', mutate((o) => { delete o.status_history; })],
    ['status_history not an array', mutate((o) => { o.status_history = {}; })],
    ['bad history entry', mutate((o) => { o.status_history = [{ changed_at: 'x' }]; })],
    ['history entry without user', mutate((o) => { delete o.status_history[0].user; })]
  ];
  for (const [label, data] of bad) {
    same(parse(data), null, 'parse must reject: ' + label);
  }
});

test('view table: code decides, never the status or the message', () => {
  const env = makeEnv();
  const view = env.HM.workOrderDetail.view;
  same(view(success(body())), 'detail', 'ok with an order');
  same(view(success({})), 'error', 'malformed body');
  same(view(success(null)), 'error', 'no body');
  same(view(failure('WORK_ORDER_NOT_FOUND', 404)), 'notfound', 'not found');
  same(view(failure('WORK_ORDER_NOT_FOUND', 500)), 'notfound', 'the code decides, not the status');
  for (const code of ['NETWORK_ERROR', 'BAD_RESPONSE', 'VALIDATION_ERROR', 'NOT_FOUND', 'INTERNAL_ERROR', 'SOMETHING_NEW', '']) {
    same(view(failure(code, 404)), 'error', 'code ' + JSON.stringify(code));
  }
  for (const status of [401, 403, 500, 0]) {
    same(view(failure('UNAUTHENTICATED', status)), 'redirect', 'UNAUTHENTICATED with status ' + status);
  }
  same(view(failure('NETWORK_ERROR', 401)), 'error', 'status 401 with another code is not a redirect');
  same(view({ ok: false, status: 404, data: null, error: null }), 'error', 'no error object');
  same(view(null), 'error', 'null result');
  same(view(undefined), 'error', 'undefined result');
  same(view({ ok: false, error: { code: 5 } }), 'error', 'non-string code');
});

test('open builds the dialog: role, labelled title, visibility icon, close button, light footer, loading, one request', async () => {
  const d = deferred();
  const env = makeEnv({ script: [d] });
  const trigger = env.trigger();
  const handle = env.HM.workOrderDetail.open({ workOrderId: 12, trigger: trigger });
  ok(handle && typeof handle.close === 'function', 'a handle with close()');
  const p = parts(env);
  same(p.modal.style.display, 'block', 'modal shown');
  ok(hasClass(p.modal, 'w3-modal') && hasClass(p.modal, 'hm-wof-modal'), 'modal classes');
  ok(hasClass(p.dialog, 'w3-modal-content') && hasClass(p.dialog, 'w3-card-4') && hasClass(p.dialog, 'hm-wof-dialog') && hasClass(p.dialog, 'hm-wod-dialog'), 'dialog classes');
  ok(hasClass(p.body, 'hm-wof-body') && hasClass(p.body, 'hm-wod-body'), 'body classes');
  same(p.dialog.getAttribute('role'), 'dialog', 'role');
  same(p.dialog.getAttribute('aria-modal'), 'true', 'aria-modal');
  same(p.dialog.getAttribute('aria-labelledby'), p.title.getAttribute('id'), 'labelled by the title');
  same(p.title.getAttribute('id'), 'hm-wod-title', 'title id differs from the history dialog');
  same(p.title.tagName, 'H2', 'title is an h2');
  same(p.title.textContent, 'Parte #12', 'title text (uppercase by CSS)');
  same(byClass(p.header, 'material-symbols-outlined')[0].textContent, 'visibility', 'header icon');
  same(p.closeX.getAttribute('aria-label'), 'Cerrar', 'close button label');
  same(p.closeX.getAttribute('type'), 'button', 'close type');
  same(p.closeFooter.textContent, 'Cerrar', 'footer button');
  same(p.closeFooter.getAttribute('type'), 'button', 'footer button type');
  ok(hasClass(p.footer, 'hm-wof-footer'), 'footer class');
  same(visible(p), LOADING, 'loading first');
  same(textOf(p.loading).trim(), 'Cargando…', 'loading text');
  same(p.loading.getAttribute('role'), 'status', 'loading role');
  same(p.error.getAttribute('role'), 'alert', 'error role');
  same(p.notFound.getAttribute('role'), 'alert', 'not found role');
  same(env.calls.length, 1, 'one request');
  same(env.calls[0].endpoint, 'get-work-order', 'endpoint');
  same(env.calls[0].body, { id: 12 }, 'body');
  ok(env.active === p.closeX, 'focus moves into the dialog (the close button)');
  d.resolve(success(body()));
  await flush();
  same(visible(p), DETAIL, 'detail shown');
  same(env.calls.length, 1, 'no further request');
  clean(env, 'open');
});

test('every field is shown as text in the 5b order, with the id, the date and the status tag', async () => {
  const env = makeEnv({ script: [success(body())] });
  env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
  await flush();
  const p = parts(env);
  same(visible(p), DETAIL, 'detail');
  const head = byClass(p.content, 'hm-detail-header')[0];
  same(byClass(head, 'hm-wo-id')[0].textContent, '#12', 'id');
  const p2 = (n) => (n < 10 ? '0' + n : String(n));
  const local = (iso) => { const x = new Date(iso); return p2(x.getDate()) + '/' + p2(x.getMonth() + 1) + '/' + x.getFullYear() + ' ' + p2(x.getHours()) + ':' + p2(x.getMinutes()); };
  const date = byClass(head, 'hm-wo-date')[0].textContent;
  same(date, local('2026-07-01T10:00:00Z'), 'created date in local time');
  same(date, env.HM.workOrders.formatDate('2026-07-01T10:00:00Z'), 'created date equals the list helper');
  if (new Date('2026-07-01T10:00:00Z').getTimezoneOffset() === -120) {
    same(date, '01/07/2026 12:00', 'Europe/Madrid summer time');
  }
  const status = byClass(head, 'hm-tag');
  same(status.length, 1, 'one status tag');
  ok(hasClass(status[0], 'w3-tag') && hasClass(status[0], 'w3-round'), 'status tag classes');
  same(status[0].getAttribute('data-code') + ':' + status[0].textContent, 'ASSIGNED:Asignado', 'status tag');

  const fields = fieldsOf(p);
  same(fields.map((f) => f[0]), ['Tipología 1', 'Tipología 2', 'Tipología 3', 'Ubicación', 'Prioridad', 'Técnico', 'Creado por', 'Descripción'], 'labels in the 5b order');
  same(fields[0][1].textContent, 'Fontanería', 'Tipología 1');
  same(fields[1][1].textContent, 'Grifería', 'Tipología 2');
  same(fields[2][1].textContent, 'Fuga', 'Tipología 3');
  same(fields[3][1].textContent, 'Habitación 312', 'Ubicación (name only)');
  same(fields[4][1].getAttribute('data-code') + ':' + fields[4][1].textContent, 'HIGH:Alta', 'priority tag');
  ok(hasClass(fields[4][1], 'hm-tag'), 'priority is a tag');
  same(fields[5][1].textContent, 'Luis Fake Dos', 'Técnico');
  ok(!hasClass(fields[5][1], 'hm-unassigned'), 'an assigned order is not marked');
  same(fields[6][1].textContent, 'Ana Prueba', 'Creado por');
  same(fields[7][1].textContent, DESCRIPTION, 'Descripción verbatim');
  ok(hasClass(fields[7][1], 'hm-detail-description'), 'description class (pre-wrap by CSS)');
  same(fields[7][1].children.length, 0, 'the description is one text node, no children');
  const wide = byClass(byClass(p.content, 'hm-detail-fields')[0], 'hm-detail-field-wide');
  same(wide.length, 1, 'only the description is wide');
  same(byClass(p.content, 'hm-detail-section-title')[0].textContent, 'Histórico de cambios', 'history section title');
  same(findAll(p.content, (n) => ['INPUT', 'SELECT', 'TEXTAREA', 'FORM', 'BUTTON', 'A'].includes(n.tagName)).length, 0, 'no control, link or Editar in the content');
  same(findAll(p.dialog, (n) => n.tagName === 'BUTTON').map((b) => b.textContent), ['', 'Reintentar', 'Cerrar'], 'buttons: close icon, Reintentar, Cerrar; no Editar');
});

test('an unassigned order shows "Sin asignar" marked as unassigned', async () => {
  const env = makeEnv({ script: [success(body({ assignee: null }))] });
  env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
  await flush();
  const p = parts(env);
  same(visible(p), DETAIL, 'detail');
  const node = fieldsOf(p)[5][1];
  same(node.textContent, 'Sin asignar', 'text');
  ok(hasClass(node, 'hm-unassigned'), 'danger marker');
});

test('an assignee with no last names shows the first name only; a retry replaces the old content', async () => {
  const env = makeEnv({ script: [failure('NETWORK_ERROR', 0), success(body({ assignee: { id: 3, first_name: 'Eva', last_names: '' } }))] });
  env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
  await flush();
  const p = parts(env);
  p.retry.fire('click');
  await flush();
  same(fieldsOf(p)[5][1].textContent, 'Eva', 'first name only');
  same(byClass(p.content, 'hm-detail-header').length, 1, 'one header');
  same(byClass(p.content, 'hm-detail-fields').length, 1, 'one field list');
});

test('a multi-line description with leading spaces is kept exactly and set as text only', async () => {
  const text = '  línea 1\n\tlínea 2  \n\n<b>no</b> & "quotes"\n   ';
  const env = makeEnv({ script: [success(body({ description: text }))] });
  env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
  await flush();
  const node = fieldsOf(parts(env))[7][1];
  same(node.textContent, text, 'verbatim, nothing trimmed or collapsed');
  ok(env.texts.includes(text), 'set through textContent');
  same(node.children.length, 0, 'no child elements');
});

test('API text appears only as text: markup in names is never parsed', async () => {
  const evil = '<img src=x onerror=alert(1)>';
  const data = body({
    status: { code: 'ASSIGNED', name: evil },
    priority: { code: 'HIGH', name: '"><script>x</script>' },
    location: { name: evil },
    level1_typology: { name: evil },
    creator: { id: 1, first_name: evil, last_names: evil },
    assignee: { id: 2, first_name: evil, last_names: evil },
    status_history: [entry('2026-01-10T09:00:00Z', 'PENDING', evil, evil, evil)]
  });
  const env = makeEnv({ script: [success(data)] });
  env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
  await flush();
  const p = parts(env);
  same(visible(p), DETAIL, 'rendered');
  ok(env.texts.includes(evil), 'set through textContent');
  same(env.created.filter((n) => n.tagName === 'IMG' || n.tagName === 'SCRIPT').length, 0, 'no element created from API text');
  same(fieldsOf(p)[0][1].textContent, evil, 'kept verbatim');
});

test('the history is the shared component: newest first in the cards and in the table, with the three data only', async () => {
  const env = makeEnv({ script: [success(body())] });
  env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
  await flush();
  const host = byClass(parts(env).content, 'hm-detail-history')[0];
  const cards = byClass(host, 'hm-sh-card');
  same(cards.map((c) => c.getAttribute('data-code')), ['ASSIGNED', 'PENDING'], 'cards newest first');
  const fmt = env.HM.workOrders.formatDate;
  same(byClass(cards[0], 'hm-sh-date')[0].textContent, fmt('2026-01-11T10:30:00Z'), 'newest date');
  same(byClass(cards[0], 'hm-sh-user')[0].textContent, 'Luis Fake Dos', 'newest user');
  same(byClass(cards[1], 'hm-sh-user')[0].textContent, 'Ana Prueba', 'oldest user');
  const rows = findAll(host, (n) => n.tagName === 'TR').filter((tr) => tr.children[0].tagName === 'TD');
  same(rows.map((tr) => textOf(tr.children[1])), ['Asignado', 'Pendiente'], 'table newest first');
  same(rows.map((tr) => textOf(tr.children[2])), ['Luis Fake Dos', 'Ana Prueba'], 'table users');
  same(rows.map((tr) => textOf(tr.children[0])), [fmt('2026-01-11T10:30:00Z'), fmt('2026-01-10T09:00:00Z')], 'table dates');
  same(findAll(host, (n) => n.tagName === 'TH').map((t) => t.textContent), ['Fecha', 'Estado', 'Usuario'], 'table headings');
});

test('an empty history shows the empty text instead', async () => {
  const env = makeEnv({ script: [success(body({ status_history: [] }))] });
  env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
  await flush();
  const p = parts(env);
  same(visible(p), DETAIL, 'detail');
  const host = byClass(p.content, 'hm-detail-history')[0];
  same(byClass(host, 'hm-sh-empty')[0].textContent, 'Este parte no tiene cambios de estado registrados.', 'copy');
  same(byClass(host, 'hm-sh-card').length, 0, 'no cards');
  same(findAll(host, (n) => n.tagName === 'TABLE').length, 0, 'no table');
});

test('404 WORK_ORDER_NOT_FOUND shows the not-found text, no retry', async () => {
  const env = makeEnv({ script: [failure('WORK_ORDER_NOT_FOUND', 404, 'SECRET-SERVER-TEXT')] });
  env.HM.workOrderDetail.open({ workOrderId: 99999, trigger: null });
  await flush();
  const p = parts(env);
  same(visible(p), NOTFOUND, 'not found');
  same(textOf(p.notFound).trim(), 'errorNo se encontró el parte de trabajo.', 'copy (icon name, then the sentence)');
  same(byClass(p.notFound, 'hm-retry').length, 0, 'no retry in the not-found panel');
  ok(!env.texts.some((t) => t.includes('SECRET-SERVER-TEXT')), 'server text reached the DOM');
  same(env.calls.length, 1, 'no extra request');
  clean(env, 'not found');
});

test('every other failure shows the fixed error with Reintentar and no server text', async () => {
  const cases = [
    ['NETWORK_ERROR', failure('NETWORK_ERROR', 0)],
    ['BAD_RESPONSE', failure('BAD_RESPONSE', 200)],
    ['VALIDATION_ERROR (422)', failure('VALIDATION_ERROR', 422)],
    ['INTERNAL_ERROR (500)', failure('INTERNAL_ERROR', 500)],
    ['router NOT_FOUND (404)', failure('NOT_FOUND', 404)],
    ['malformed ok body', success({ work_order: { id: 12 } })],
    ['rejected promise', () => Promise.reject(new Error('boom'))],
    ['synchronous throw', () => { throw new Error('sync boom'); }]
  ];
  for (const [label, scripted] of cases) {
    const env = makeEnv({ script: [scripted] });
    env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
    await flush();
    const p = parts(env);
    same(visible(p), ERROR, 'error state for ' + label);
    ok(textOf(p.error).includes('No se pudieron cargar los datos.'), 'error copy for ' + label);
    same(p.retry.textContent, 'Reintentar', 'retry label for ' + label);
    ok(!env.texts.some((t) => t.includes('server text') || t.includes('boom') || t.includes('VALIDATION') || t.includes('NETWORK')), 'server text, code or exception text reached the DOM for ' + label);
    same(byClass(p.content, 'hm-detail-header').length, 0, 'nothing of a failed load was rendered for ' + label);
    clean(env, 'error ' + label);
  }
});

test('UNAUTHENTICATED keeps the dialog loading', async () => {
  const env = makeEnv({ script: [failure('UNAUTHENTICATED', 401)] });
  env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
  await flush();
  same(visible(parts(env)), LOADING, 'redirect state');
  same(env.calls.length, 1, 'no extra request');
});

test('Reintentar returns to loading, repeats once per press, ignores presses while pending and recovers', async () => {
  const second = deferred();
  const env = makeEnv({ script: [failure('NETWORK_ERROR', 0), second] });
  env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
  await flush();
  const p = parts(env);
  same(visible(p), ERROR, 'failed first');
  same(p.retry.listenerCount(), 1, 'Reintentar has exactly one listener');
  p.retry.fire('click');
  same(visible(p), LOADING, 'retry shows loading at once');
  same(env.calls.length, 2, 'one more request');
  same(env.calls[1].endpoint, 'get-work-order', 'retry endpoint');
  same(env.calls[1].body, { id: 12 }, 'retry body');
  p.retry.fire('click');
  p.retry.fire('click');
  same(env.calls.length, 2, 'presses while pending send nothing');
  second.resolve(success(body()));
  await flush();
  same(visible(p), DETAIL, 'recovered');
  same(byClass(p.content, 'hm-wo-id')[0].textContent, '#12', 'content after recovery');
  same(env.calls.length, 2, 'no further request');
});

test('a second failure after a retry shows the error again and one more press sends one more request', async () => {
  const env = makeEnv({ script: [failure('INTERNAL_ERROR', 500), failure('NETWORK_ERROR', 0), success(body())] });
  env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
  await flush();
  const p = parts(env);
  p.retry.fire('click');
  await flush();
  same(visible(p), ERROR, 'error again');
  same(env.calls.length, 2, 'two requests');
  p.retry.fire('click');
  await flush();
  same(visible(p), DETAIL, 'recovered');
  same(env.calls.length, 3, 'three requests');
});

test('Escape, the close button, the footer button and an overlay click each close it and return focus to the trigger', async () => {
  const ways = [
    ['Escape', (p) => p.modal.fire('keydown', { key: 'Escape' })],
    ['close button', (p) => p.closeX.fire('click')],
    ['Cerrar', (p) => p.closeFooter.fire('click')],
    ['overlay click', (p) => p.modal.fire('click', { target: p.modal })]
  ];
  for (const [label, close] of ways) {
    const env = makeEnv({ script: [success(body())] });
    const trigger = env.trigger();
    env.HM.workOrderDetail.open({ workOrderId: 12, trigger: trigger });
    await flush();
    const p = parts(env);
    close(p);
    ok(modalOf(env) === undefined, label + ': dialog removed');
    ok(env.active === trigger, label + ': focus back on the pressed button');
    same(env.body.children.length, 1, label + ': only the trigger is left in the body');
  }
});

test('other keys and clicks inside the dialog do not close it', async () => {
  const env = makeEnv({ script: [success(body())] });
  env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
  await flush();
  const p = parts(env);
  p.modal.fire('keydown', { key: 'Enter' });
  p.modal.fire('keydown', { key: 'Tab' });
  p.modal.fire('click', { target: p.dialog });
  p.modal.fire('click', { target: p.content });
  ok(modalOf(env) !== undefined, 'still open');
});

test('only one dialog at a time: a second detail open returns null; a history dialog blocks a detail open and vice versa', async () => {
  const env = makeEnv({ script: [success(body()), success(body()), success({ work_order: { id: 7, description: 'x', status_history: [] } })] });
  const first = env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
  ok(first !== null, 'first open');
  same(env.HM.workOrderDetail.open({ workOrderId: 13, trigger: null }), null, 'second detail open');
  same(env.HM.statusHistory.open({ workOrderId: 12, trigger: null }), null, 'a history open while a detail is open');
  same(env.calls.length, 1, 'no extra request');
  same(env.body.children.filter((n) => hasClass(n, 'hm-wod-modal')).length, 1, 'one detail dialog');
  ok(historyModalOf(env) === undefined, 'no history dialog');
  first.close();
  first.close(); // closing twice is harmless
  const history = env.HM.statusHistory.open({ workOrderId: 7, trigger: null });
  ok(history !== null, 'history opens once the detail is closed');
  same(env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null }), null, 'a detail open while a history dialog is open');
  same(env.calls.length, 2, 'the blocked open sent no request');
  ok(modalOf(env) === undefined, 'no detail dialog built');
  history.close();
  const again = env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
  ok(again !== null, 'detail opens again after the history dialog closed');
  same(env.calls.length, 3, 'new request');
  same(parts(env).title.textContent, 'Parte #12', 'title');
});

test('a held claim blocks open; releasing it lets the next one in', () => {
  const env = makeEnv({ script: [new Promise(() => {})] });
  const release = env.HM.statusHistory.claimDialog();
  same(env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null }), null, 'blocked');
  same(env.calls.length, 0, 'no request');
  release();
  ok(env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null }) !== null, 'opens after the release');
});

test('open refuses anything but a positive integer order id, without a request or taking the slot', () => {
  const env = makeEnv();
  for (const bad of [0, -1, 1.5, '12', null, undefined, NaN, Infinity, {}, []]) {
    same(env.HM.workOrderDetail.open({ workOrderId: bad, trigger: null }), null, 'workOrderId ' + JSON.stringify(bad));
  }
  same(env.HM.workOrderDetail.open(), null, 'no options');
  same(env.HM.workOrderDetail.open(null), null, 'null options');
  same(env.calls.length, 0, 'no request');
  ok(modalOf(env) === undefined, 'no dialog');
  ok(typeof env.HM.statusHistory.claimDialog() === 'function', 'the slot is still free');
});

test('closing while loading discards the late answer', async () => {
  const d = deferred();
  const env = makeEnv({ script: [d] });
  const handle = env.HM.workOrderDetail.open({ workOrderId: 6, trigger: null });
  const p = parts(env);
  handle.close();
  d.resolve(success(body({ id: 6 })));
  await flush();
  ok(modalOf(env) === undefined, 'the dialog stays closed');
  same(byClass(p.content, 'hm-detail-header').length, 0, 'the late answer was not rendered');
  const d2 = deferred();
  const env2 = makeEnv({ script: [d2] });
  const h2 = env2.HM.workOrderDetail.open({ workOrderId: 6, trigger: null });
  h2.close();
  d2.reject(new Error('late'));
  await flush();
  ok(modalOf(env2) === undefined, 'a late rejection changes nothing');
});

test('a late answer of a closed dialog does not touch a newly opened one', async () => {
  const slow = deferred();
  const env = makeEnv({ script: [slow, success(body({ id: 2, description: 'second' }))] });
  const first = env.HM.workOrderDetail.open({ workOrderId: 1, trigger: null });
  first.close();
  env.HM.workOrderDetail.open({ workOrderId: 2, trigger: null });
  const p = parts(env);
  slow.resolve(success(body({ id: 1, description: 'first' })));
  await flush();
  same(fieldsOf(p)[7][1].textContent, 'second', 'the second dialog shows its own answer');
  same(byClass(p.content, 'hm-wo-id')[0].textContent, '#2', 'its own id');
});

test('a trigger that left the document is not focused and does not throw', async () => {
  const env = makeEnv({ script: [success(body())] });
  const trigger = env.trigger();
  const handle = env.HM.workOrderDetail.open({ workOrderId: 12, trigger: trigger });
  await flush();
  env.body.removeChild(trigger); // e.g. the list was reloaded under the dialog
  const focusedBefore = env.focused.length;
  handle.close();
  same(env.focused.length, focusedBefore, 'nothing focused');
  ok(modalOf(env) === undefined, 'closed');
  const noTrigger = env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
  noTrigger.close(); // no trigger at all
});

test('no storage, cookie, console, direct fetch, navigation, form control or other endpoint at any point', async () => {
  const env = makeEnv({ script: [failure('INTERNAL_ERROR', 500), success(body())] });
  const handle = env.HM.workOrderDetail.open({ workOrderId: 12, trigger: null });
  await flush();
  parts(env).retry.fire('click');
  await flush();
  handle.close();
  clean(env, 'whole flow');
  same(env.calls.map((c) => c.endpoint), ['get-work-order', 'get-work-order'], 'only get-work-order');
  ok(env.created.every((n) => !['INPUT', 'SELECT', 'TEXTAREA', 'FORM', 'A'].includes(n.tagName)), 'no form control or link is created');
  ok(env.body.children.length === 0, 'the dialog removed itself');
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
