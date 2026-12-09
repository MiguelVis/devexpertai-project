// Node harness for public/assets/js/status-history.js (feature ui-work-order-detail).
// Usage: node tests/fixtures/ui/status_history_harness.js <public dir>
// Node built-ins only (vm, fs, path, assert). Loads auth.js, work-orders.js (for HM.workOrders.formatDate /
// fullName) and then status-history.js into a vm context with a small fake DOM (the dialog is built by the
// script, so there is no page to parse) and a stubbed HM.api.post. Fake elements throw on innerHTML /
// outerHTML / insertAdjacentHTML; document.cookie, storage, console and fetch are spied.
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
  console.log('FAIL usage: node status_history_harness.js <public dir>');
  process.exit(1);
}
const read = (rel) => fs.readFileSync(path.join(publicDir, rel), 'utf8');
const authSrc = read('assets/js/auth.js');
const listSrc = read('assets/js/work-orders.js');
const historySrc = read('assets/js/status-history.js');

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
  entry('2026-01-11T10:30:00Z', 'ASSIGNED', 'Asignado', 'Luis', 'Fake Dos'),
  entry('2026-07-01T10:00:00Z', 'SOLVED', 'Resuelto', 'Eva', '')
];
const orderBody = (id, history) => ({ work_order: { id: id, description: 'Texto', status_history: history } });
const clone = (value) => JSON.parse(JSON.stringify(value));
const success = (data) => ({ ok: true, status: 200, data: data, error: null });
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
    disabled: false,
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

function makeEnv(options) {
  const opts = options || {};
  const env = { calls: [], texts: [], cookieReads: 0, cookieWrites: 0, consoleCalls: 0, fetchCalls: 0, storageTouches: 0, focused: [], active: null };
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
    location: { href: ROOT + 'work-orders.html', search: '', replace() {}, assign() {} },
    history: { replaceState() {} },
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
  for (const name of ['localStorage', 'sessionStorage']) {
    Object.defineProperty(ctx, name, {
      configurable: true,
      get() { env.storageTouches++; return { getItem() { return null; }, setItem() {}, removeItem() {} }; }
    });
  }
  const script = (opts.script || []).slice();
  ctx.HM.api.post = function (endpoint, body, options2) {
    env.calls.push({ endpoint: endpoint, body: body, options: options2 });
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
  // The load order of the real pages: work-orders.js (helpers) and status-history.js. The order is free:
  // status-history.js reads HM.workOrders only when it is called.
  if (opts.historyFirst) {
    vm.runInContext(historySrc, ctx, { filename: 'status-history.js' });
    vm.runInContext(listSrc, ctx, { filename: 'work-orders.js' });
  } else {
    vm.runInContext(listSrc, ctx, { filename: 'work-orders.js' });
    vm.runInContext(historySrc, ctx, { filename: 'status-history.js' });
  }
  env.ctx = ctx;
  env.HM = ctx.HM;
  return env;
}

function clean(env, label) {
  same(env.cookieWrites, 0, label + ': document.cookie written');
  same(env.cookieReads, 0, label + ': document.cookie read');
  same(env.consoleCalls, 0, label + ': console called');
  same(env.fetchCalls, 0, label + ': fetch called');
  same(env.storageTouches, 0, label + ': storage touched');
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

/** The dialog modal currently in the body, or undefined. */
const modalOf = (env) => env.body.children.find((n) => hasClass(n, 'hm-sh-modal'));
const parts = (env) => {
  const modal = modalOf(env);
  const dialog = modal.children[0];
  const [header, body, footer] = dialog.children;
  return {
    modal, dialog, header, body, footer,
    title: byClass(header, 'hm-wof-title')[0],
    closeX: byClass(header, 'hm-wof-close')[0],
    closeFooter: byClass(footer, 'hm-sh-close')[0],
    loading: body.children[0],
    error: body.children[1],
    notFound: body.children[2],
    history: body.children[3],
    retry: byClass(body, 'hm-retry')[0]
  };
};
const visible = (p) => ({ loading: !p.loading.hidden, error: !p.error.hidden, notfound: !p.notFound.hidden, history: !p.history.hidden });
const LOADING = { loading: true, error: false, notfound: false, history: false };
const ERROR = { loading: false, error: true, notfound: false, history: false };
const NOTFOUND = { loading: false, error: false, notfound: true, history: false };
const HISTORY_SHOWN = { loading: false, error: false, notfound: false, history: true };

const tests = [];
function test(name, fn) { tests.push([name, fn]); }

test('the component is exposed and the script order does not matter', () => {
  for (const historyFirst of [false, true]) {
    const env = makeEnv({ historyFirst: historyFirst });
    for (const name of ['parse', 'newestFirst', 'parseWorkOrder', 'view', 'tag', 'render', 'open']) {
      ok(typeof env.HM.statusHistory[name] === 'function', name + ' exposed (historyFirst=' + historyFirst + ')');
    }
    same(env.HM.statusHistory.parse(clone(HISTORY)).length, 3, 'parse works with either load order');
  }
});

test('parse keeps the order given and shapes the entries', () => {
  const env = makeEnv();
  const entries = env.HM.statusHistory.parse(clone(HISTORY));
  same(entries.map((e) => e.status.code), ['PENDING', 'ASSIGNED', 'SOLVED'], 'order as given');
  same(entries[0], { changedAt: '2026-01-10T09:00:00Z', status: { code: 'PENDING', name: 'Pendiente' }, user: 'Ana Prueba' }, 'first entry');
  same(entries[2].user, 'Eva', 'last_names empty is trimmed');
  same(env.HM.statusHistory.parse([]), [], 'an empty history is valid');
  const extra = clone(HISTORY);
  extra[0].note = 'x';
  extra[0].user.username = 'x';
  same(env.HM.statusHistory.parse(extra).length, 3, 'extra keys are ignored');
});

test('parse table', () => {
  const env = makeEnv();
  const parse = env.HM.statusHistory.parse;
  const good = () => entry('2026-01-10T09:00:00Z', 'PENDING', 'Pendiente', 'Ana', 'Prueba');
  const mutate = (fn) => { const o = good(); fn(o); return [o]; };
  const bad = [
    ['null', null], ['undefined', undefined], ['string', 'x'], ['object', {}], ['number', 5],
    ['null item', [null]], ['array item', [[1]]], ['string item', ['x']],
    ['no changed_at', mutate((o) => { delete o.changed_at; })],
    ['numeric changed_at', mutate((o) => { o.changed_at = 5; })],
    ['no status', mutate((o) => { delete o.status; })],
    ['status null', mutate((o) => { o.status = null; })],
    ['status without code', mutate((o) => { delete o.status.code; })],
    ['status without name', mutate((o) => { delete o.status.name; })],
    ['numeric status name', mutate((o) => { o.status.name = 3; })],
    ['no user', mutate((o) => { delete o.user; })],
    ['user null', mutate((o) => { o.user = null; })],
    ['user string', mutate((o) => { o.user = 'Ana'; })],
    ['user without first_name', mutate((o) => { delete o.user.first_name; })],
    ['non-string user first_name', mutate((o) => { o.user.first_name = 7; })],
    ['user without last_names', mutate((o) => { delete o.user.last_names; })],
    ['one bad among good', [good(), { changed_at: 'x' }]]
  ];
  for (const [label, data] of bad) {
    same(parse(data), null, 'parse must reject: ' + label);
  }
});

test('newestFirst reverses a copy and leaves the input alone', () => {
  const env = makeEnv();
  const entries = env.HM.statusHistory.parse(clone(HISTORY));
  const before = plain(entries);
  const out = env.HM.statusHistory.newestFirst(entries);
  same(out.map((e) => e.status.code), ['SOLVED', 'ASSIGNED', 'PENDING'], 'reversed');
  same(entries, before, 'input untouched');
  ok(out !== entries, 'a new array');
  same(env.HM.statusHistory.newestFirst([]), [], 'empty stays empty');
});

test('parseWorkOrder and view tables: code decides, never the status or the message', () => {
  const env = makeEnv();
  const sh = env.HM.statusHistory;
  same(sh.parseWorkOrder(orderBody(12, clone(HISTORY))).id, 12, 'id');
  same(sh.parseWorkOrder(orderBody(12, clone(HISTORY))).history.length, 3, 'history');
  same(sh.parseWorkOrder(orderBody(12, []))  .history, [], 'empty history');
  for (const [label, data] of [
    ['null', null], ['array', []], ['empty object', {}], ['work_order null', { work_order: null }], ['work_order array', { work_order: [] }],
    ['id 0', orderBody(0, [])], ['id string', orderBody('1', [])], ['id 1.5', orderBody(1.5, [])],
    ['no history', { work_order: { id: 1 } }], ['history not an array', orderBody(1, {})], ['bad entry', orderBody(1, [{ changed_at: 'x' }])]
  ]) {
    same(sh.parseWorkOrder(data), null, 'parseWorkOrder must reject: ' + label);
  }
  same(sh.view(success(orderBody(1, clone(HISTORY)))), 'history', 'ok with a history');
  same(sh.view(success(orderBody(1, []))), 'history', 'ok with an empty history');
  same(sh.view(success({})), 'error', 'malformed ok body');
  same(sh.view(success(null)), 'error', 'no body');
  same(sh.view(failure('WORK_ORDER_NOT_FOUND', 404)), 'notfound', 'not found');
  same(sh.view(failure('WORK_ORDER_NOT_FOUND', 500)), 'notfound', 'the code decides, not the status');
  for (const status of [401, 403, 500, 0]) {
    same(sh.view(failure('UNAUTHENTICATED', status)), 'redirect', 'UNAUTHENTICATED with status ' + status);
  }
  for (const code of ['NETWORK_ERROR', 'BAD_RESPONSE', 'VALIDATION_ERROR', 'NOT_FOUND', 'INTERNAL_ERROR', 'SOMETHING_NEW', '']) {
    same(sh.view(failure(code, 404)), 'error', 'code ' + JSON.stringify(code));
  }
  same(sh.view({ ok: false, status: 404, data: null, error: null }), 'error', 'no error object');
  same(sh.view(null), 'error', 'null result');
  same(sh.view(undefined), 'error', 'undefined result');
  same(sh.view({ ok: false, error: { code: 5 } }), 'error', 'non-string code');
});

test('tag builds the same recipe as the list', () => {
  const env = makeEnv();
  const tag = env.HM.statusHistory.tag({ code: 'SOLVED', name: 'Resuelto' });
  same(tag.tagName, 'SPAN', 'span');
  ok(hasClass(tag, 'w3-tag') && hasClass(tag, 'w3-round') && hasClass(tag, 'hm-tag'), 'classes');
  same(tag.getAttribute('data-code'), 'SOLVED', 'data-code');
  same(tag.textContent, 'Resuelto', 'text is the API name');
});

test('render: cards and table, newest first, with the dates of the list helper', () => {
  const env = makeEnv();
  const container = env.ctx.document.createElement('div');
  const entries = env.HM.statusHistory.parse(clone(HISTORY));
  env.HM.statusHistory.render(container, entries);
  same(container.children.length, 2, 'cards list and table wrapper');
  const cards = container.children[0];
  same(cards.tagName, 'UL', 'cards list');
  ok(hasClass(cards, 'hm-sh-cards'), 'cards class');
  same(cards.children.length, 3, 'one card per entry');
  same(cards.children.map((c) => c.tagName), ['LI', 'LI', 'LI'], 'cards are li');
  same(cards.children.map((c) => c.getAttribute('data-code')), ['SOLVED', 'ASSIGNED', 'PENDING'], 'cards newest first with the status code');
  ok(cards.children.every((c) => hasClass(c, 'hm-sh-card')), 'card class');
  const fmt = env.HM.workOrders.formatDate;
  same(byClass(cards.children[0], 'hm-sh-date')[0].textContent, fmt('2026-07-01T10:00:00Z'), 'card date equals formatDate');
  if (new Date('2026-07-01T10:00:00Z').getTimezoneOffset() === -120) {
    same(byClass(cards.children[0], 'hm-sh-date')[0].textContent, '01/07/2026 12:00', 'summer time in Europe/Madrid');
  }
  same(byClass(cards.children[1], 'hm-sh-date')[0].textContent, fmt('2026-01-11T10:30:00Z'), 'second card date');
  same(byClass(cards.children[0], 'hm-sh-user')[0].textContent, 'Eva', 'card user');
  same(byClass(cards.children[1], 'hm-sh-user')[0].textContent, 'Luis Fake Dos', 'card user full name');
  const tags = byClass(cards.children[1], 'hm-tag');
  same(tags.map((t) => t.getAttribute('data-code') + ':' + t.textContent), ['ASSIGNED:Asignado'], 'card tag');

  const wrap = container.children[1];
  ok(hasClass(wrap, 'hm-sh-table-wrap'), 'table wrapper');
  const table = wrap.children[0];
  same(table.tagName, 'TABLE', 'table');
  ok(hasClass(table, 'hm-sh-table'), 'table class');
  const ths = findAll(table, (n) => n.tagName === 'TH');
  same(ths.map((t) => t.textContent), ['Fecha', 'Estado', 'Usuario'], 'headings');
  ok(ths.every((t) => t.getAttribute('scope') === 'col'), 'th scope');
  const trs = findAll(table, (n) => n.tagName === 'TR').filter((tr) => tr.children[0].tagName === 'TD');
  same(trs.length, 3, 'one row per entry');
  same(trs.map((tr) => tr.children.length), [3, 3, 3], 'three cells per row');
  same(trs.map((tr) => textOf(tr.children[0])), [fmt('2026-07-01T10:00:00Z'), fmt('2026-01-11T10:30:00Z'), fmt('2026-01-10T09:00:00Z')], 'table dates newest first');
  same(trs.map((tr) => textOf(tr.children[1])), ['Resuelto', 'Asignado', 'Pendiente'], 'table statuses newest first');
  same(trs.map((tr) => textOf(tr.children[2])), ['Eva', 'Luis Fake Dos', 'Ana Prueba'], 'table users newest first');
  same(trs.map((tr) => tr.getAttribute('data-code')), cards.children.map((c) => c.getAttribute('data-code')), 'table and cards in the same order');
  ok(env.texts.indexOf('Observaciones') < 0 && !textOf(container).includes('Observ'), 'only date, status and user are shown');
  same(entries.map((e) => e.status.code), ['PENDING', 'ASSIGNED', 'SOLVED'], 'render did not reorder the input');
  clean(env, 'render');
});

test('render: an empty history shows only the empty text; a second render replaces the first', () => {
  const env = makeEnv();
  const container = env.ctx.document.createElement('div');
  env.HM.statusHistory.render(container, env.HM.statusHistory.parse(clone(HISTORY)));
  env.HM.statusHistory.render(container, []);
  same(container.children.length, 1, 'only the empty text');
  same(container.children[0].tagName, 'P', 'paragraph');
  ok(hasClass(container.children[0], 'hm-sh-empty'), 'empty class');
  same(container.children[0].textContent, 'Este parte no tiene cambios de estado registrados.', 'empty copy');
  env.HM.statusHistory.render(container, env.HM.statusHistory.parse(clone(HISTORY).slice(0, 1)));
  same(container.children.length, 2, 'rendered again, nothing left over');
  same(byClass(container, 'hm-sh-card').length, 1, 'one card');
});

test('render: a bad date shows a dash and API text is only ever text', () => {
  const env = makeEnv();
  const container = env.ctx.document.createElement('div');
  const evil = '<img src=x onerror=alert(1)>';
  const list = [entry('not-a-date', 'PENDING', evil, evil, evil), entry('2026-02-30T10:00:00Z', 'X_NEW', '"><script>x</script>', 'A', 'B')];
  env.HM.statusHistory.render(container, env.HM.statusHistory.parse(list));
  same(byClass(container, 'hm-sh-date').map((n) => n.textContent), ['—', '—'], 'bad dates');
  ok(textOf(container).includes(evil), 'markup kept verbatim as text');
  ok(env.texts.includes(evil), 'set through textContent');
  same(findAll(container, (n) => n.tagName === 'IMG' || n.tagName === 'SCRIPT').length, 0, 'no element created from API text');
  same(byClass(container, 'hm-sh-card').map((c) => c.getAttribute('data-code')), ['X_NEW', 'PENDING'], 'an unknown code keeps its data-code');
});

test('open builds the dialog: role, labelled title, history icon, close button, light footer, loading state, one request', async () => {
  const d = deferred();
  const env = makeEnv({ script: [d] });
  const trigger = env.ctx.document.createElement('button');
  env.body.appendChild(trigger);
  const handle = env.HM.statusHistory.open({ workOrderId: 12, trigger: trigger });
  ok(handle && typeof handle.close === 'function', 'a handle with close()');
  const p = parts(env);
  same(p.modal.style.display, 'block', 'modal shown');
  ok(hasClass(p.modal, 'w3-modal') && hasClass(p.modal, 'hm-wof-modal'), 'modal classes');
  ok(hasClass(p.dialog, 'w3-modal-content') && hasClass(p.dialog, 'w3-card-4') && hasClass(p.dialog, 'hm-wof-dialog') && hasClass(p.dialog, 'hm-sh-dialog'), 'dialog classes');
  same(p.dialog.getAttribute('role'), 'dialog', 'role');
  same(p.dialog.getAttribute('aria-modal'), 'true', 'aria-modal');
  same(p.dialog.getAttribute('aria-labelledby'), p.title.getAttribute('id'), 'labelled by the title');
  same(p.title.tagName, 'H2', 'title is an h2');
  same(p.title.textContent, 'Histórico de cambios - #12', 'title text (uppercase by CSS)');
  same(byClass(p.header, 'material-symbols-outlined')[0].textContent, 'history', 'header icon');
  same(p.closeX.getAttribute('aria-label'), 'Cerrar', 'close button label');
  same(p.closeX.getAttribute('type'), 'button', 'close type');
  same(p.closeFooter.textContent, 'Cerrar', 'footer button');
  ok(hasClass(p.footer, 'hm-wof-footer'), 'footer class');
  same(visible(p), LOADING, 'loading first');
  same(textOf(p.loading).trim(), 'Cargando…', 'loading text');
  same(p.loading.getAttribute('role'), 'status', 'loading role');
  same(env.calls.length, 1, 'one request');
  same(env.calls[0].endpoint, 'get-work-order', 'endpoint');
  same(env.calls[0].body, { id: 12 }, 'body');
  ok(env.active === p.closeX, 'focus moves into the dialog (the close button)');
  d.resolve(success(orderBody(12, clone(HISTORY))));
  await flush();
  same(visible(p), HISTORY_SHOWN, 'history shown');
  same(byClass(p.history, 'hm-sh-card').length, 3, 'three cards');
  same(byClass(p.history, 'hm-sh-card').map((c) => c.getAttribute('data-code')), ['SOLVED', 'ASSIGNED', 'PENDING'], 'newest first');
  same(env.calls.length, 1, 'no further request');
  clean(env, 'open');
});

test('an empty history shows the empty text in the dialog', async () => {
  const env = makeEnv({ script: [success(orderBody(3, []))] });
  env.HM.statusHistory.open({ workOrderId: 3, trigger: null });
  await flush();
  const p = parts(env);
  same(visible(p), HISTORY_SHOWN, 'history area shown');
  same(textOf(p.history), 'Este parte no tiene cambios de estado registrados.', 'empty copy');
});

test('404 WORK_ORDER_NOT_FOUND shows the not-found text without a retry', async () => {
  const env = makeEnv({ script: [failure('WORK_ORDER_NOT_FOUND', 404, 'SECRET-SERVER-TEXT')] });
  env.HM.statusHistory.open({ workOrderId: 99999, trigger: null });
  await flush();
  const p = parts(env);
  same(visible(p), NOTFOUND, 'not found');
  same(textOf(p.notFound).trim(), 'errorNo se encontró el parte de trabajo.', 'not found copy (icon name, then the sentence)');
  same(byClass(p.notFound, 'hm-retry').length, 0, 'no retry in the not-found panel');
  ok(!env.texts.some((t) => t.includes('SECRET-SERVER-TEXT')), 'server text reached the DOM');
});

test('every other failure shows the fixed error with Reintentar and no server text', async () => {
  const cases = [
    ['NETWORK_ERROR', failure('NETWORK_ERROR', 0)],
    ['BAD_RESPONSE', failure('BAD_RESPONSE', 200)],
    ['VALIDATION_ERROR', failure('VALIDATION_ERROR', 422)],
    ['INTERNAL_ERROR', failure('INTERNAL_ERROR', 500)],
    ['router NOT_FOUND', failure('NOT_FOUND', 404)],
    ['malformed ok body', success({ work_order: { id: 1 } })],
    ['rejected promise', () => Promise.reject(new Error('boom'))],
    ['synchronous throw', () => { throw new Error('sync boom'); }]
  ];
  for (const [label, scripted] of cases) {
    const env = makeEnv({ script: [scripted] });
    env.HM.statusHistory.open({ workOrderId: 5, trigger: null });
    await flush();
    const p = parts(env);
    same(visible(p), ERROR, 'error state for ' + label);
    ok(textOf(p.error).includes('No se pudieron cargar los datos.'), 'error copy for ' + label);
    same(p.retry.textContent, 'Reintentar', 'retry label for ' + label);
    ok(!env.texts.some((t) => t.includes('server text') || t.includes('boom') || t.includes('VALIDATION') || t.includes('NETWORK')), 'server text, code or exception text reached the DOM for ' + label);
  }
});

test('Reintentar sends one request per press, ignores presses while pending and recovers', async () => {
  const second = deferred();
  const env = makeEnv({ script: [failure('NETWORK_ERROR', 0), second] });
  env.HM.statusHistory.open({ workOrderId: 8, trigger: null });
  await flush();
  const p = parts(env);
  same(visible(p), ERROR, 'failed first');
  p.retry.fire('click');
  same(visible(p), LOADING, 'retry shows loading at once');
  same(env.calls.length, 2, 'one more request');
  same(env.calls[1].endpoint, 'get-work-order', 'retry endpoint');
  same(env.calls[1].body, { id: 8 }, 'retry body');
  p.retry.fire('click');
  p.retry.fire('click');
  same(env.calls.length, 2, 'presses while pending send nothing');
  second.resolve(success(orderBody(8, clone(HISTORY))));
  await flush();
  same(visible(p), HISTORY_SHOWN, 'recovered');
  same(env.calls.length, 2, 'no further request');
});

test('UNAUTHENTICATED keeps the dialog loading', async () => {
  const env = makeEnv({ script: [failure('UNAUTHENTICATED', 401)] });
  env.HM.statusHistory.open({ workOrderId: 4, trigger: null });
  await flush();
  same(visible(parts(env)), LOADING, 'redirect state');
  same(env.calls.length, 1, 'no extra request');
});

test('Escape, the close button, the footer button and an overlay click each close it and return focus to the trigger', async () => {
  const ways = [
    ['Escape', (p) => p.modal.fire('keydown', { key: 'Escape' })],
    ['close button', (p) => p.closeX.fire('click')],
    ['Cerrar', (p) => p.closeFooter.fire('click')],
    ['overlay click', (p) => p.modal.fire('click', { target: p.modal })]
  ];
  for (const [label, close] of ways) {
    const env = makeEnv({ script: [success(orderBody(1, clone(HISTORY)))] });
    const trigger = env.ctx.document.createElement('button');
    env.body.appendChild(trigger);
    env.HM.statusHistory.open({ workOrderId: 1, trigger: trigger });
    await flush();
    const p = parts(env);
    close(p);
    ok(modalOf(env) === undefined, label + ': dialog removed');
    ok(env.active === trigger, label + ': focus back on the pressed button');
    same(env.body.children.length, 1, label + ': only the trigger is left in the body');
  }
});

test('other keys and clicks inside the dialog do not close it', async () => {
  const env = makeEnv({ script: [success(orderBody(1, clone(HISTORY)))] });
  env.HM.statusHistory.open({ workOrderId: 1, trigger: null });
  await flush();
  const p = parts(env);
  p.modal.fire('keydown', { key: 'Enter' });
  p.modal.fire('keydown', { key: 'Tab' });
  p.modal.fire('click', { target: p.dialog });
  p.modal.fire('click', { target: p.history });
  ok(modalOf(env) !== undefined, 'still open');
});

test('a second open while one is open returns null and sends no request; reopening after close works', async () => {
  const env = makeEnv({ script: [success(orderBody(1, clone(HISTORY))), success(orderBody(2, []))] });
  const first = env.HM.statusHistory.open({ workOrderId: 1, trigger: null });
  ok(first !== null, 'first open');
  same(env.HM.statusHistory.open({ workOrderId: 2, trigger: null }), null, 'second open');
  same(env.HM.statusHistory.open({ workOrderId: 1, trigger: null }), null, 'second open of the same order');
  same(env.calls.length, 1, 'no extra request');
  same(env.body.children.filter((n) => hasClass(n, 'hm-sh-modal')).length, 1, 'one dialog');
  first.close();
  first.close(); // closing twice is harmless
  const again = env.HM.statusHistory.open({ workOrderId: 2, trigger: null });
  ok(again !== null, 'open after close');
  same(env.calls.length, 2, 'new request');
  same(parts(env).title.textContent, 'Histórico de cambios - #2', 'new title');
});

test('open refuses anything but a positive integer order id', () => {
  const env = makeEnv();
  for (const bad of [0, -1, 1.5, '12', null, undefined, NaN, Infinity, {}, []]) {
    same(env.HM.statusHistory.open({ workOrderId: bad, trigger: null }), null, 'workOrderId ' + JSON.stringify(bad));
  }
  same(env.HM.statusHistory.open(), null, 'no options');
  same(env.HM.statusHistory.open(null), null, 'null options');
  same(env.calls.length, 0, 'no request');
  ok(modalOf(env) === undefined, 'no dialog');
});

test('closing while loading discards the late answer', async () => {
  const d = deferred();
  const env = makeEnv({ script: [d] });
  const handle = env.HM.statusHistory.open({ workOrderId: 6, trigger: null });
  const p = parts(env);
  handle.close();
  d.resolve(success(orderBody(6, clone(HISTORY))));
  await flush();
  ok(modalOf(env) === undefined, 'the dialog stays closed');
  same(byClass(p.history, 'hm-sh-card').length, 0, 'the late answer was not rendered');
  const d2 = deferred();
  const env2 = makeEnv({ script: [d2] });
  const h2 = env2.HM.statusHistory.open({ workOrderId: 6, trigger: null });
  h2.close();
  d2.reject(new Error('late'));
  await flush();
  ok(modalOf(env2) === undefined, 'a late rejection changes nothing');
});

test('a late answer of a closed dialog does not touch a newly opened one', async () => {
  const slow = deferred();
  const env = makeEnv({ script: [slow, success(orderBody(2, []))] });
  const first = env.HM.statusHistory.open({ workOrderId: 1, trigger: null });
  first.close();
  env.HM.statusHistory.open({ workOrderId: 2, trigger: null });
  const p = parts(env);
  slow.resolve(success(orderBody(1, clone(HISTORY))));
  await flush();
  same(byClass(p.history, 'hm-sh-card').length, 0, 'the first order did not leak into the second dialog');
  same(textOf(p.history), 'Este parte no tiene cambios de estado registrados.', 'the second dialog shows its own answer');
});

test('a trigger that left the document is not focused and does not throw', async () => {
  const env = makeEnv({ script: [success(orderBody(1, clone(HISTORY)))] });
  const trigger = env.ctx.document.createElement('button');
  env.body.appendChild(trigger);
  const handle = env.HM.statusHistory.open({ workOrderId: 1, trigger: trigger });
  await flush();
  env.body.removeChild(trigger); // e.g. the list was reloaded under the dialog
  const focusedBefore = env.focused.length;
  handle.close();
  same(env.focused.length, focusedBefore, 'nothing focused');
  ok(modalOf(env) === undefined, 'closed');
  const noTrigger = env.HM.statusHistory.open({ workOrderId: 1, trigger: null });
  env.calls.length = 0;
  noTrigger.close(); // no trigger at all
});

test('no storage, cookie, console, direct fetch or other endpoint at any point', async () => {
  const env = makeEnv({ script: [failure('INTERNAL_ERROR', 500), success(orderBody(1, clone(HISTORY)))] });
  const handle = env.HM.statusHistory.open({ workOrderId: 1, trigger: null });
  await flush();
  parts(env).retry.fire('click');
  await flush();
  handle.close();
  clean(env, 'whole flow');
  same(env.calls.map((c) => c.endpoint), ['get-work-order', 'get-work-order'], 'only get-work-order');
  ok(env.body.children.length === 0, 'the dialog removed itself');
});

test('claimDialog hands out one slot: a second claim is null, release (once) frees it, open uses it', async () => {
  const env = makeEnv({ script: [success(orderBody(1, clone(HISTORY))), success(orderBody(2, []))] });
  const sh = env.HM.statusHistory;
  ok(typeof sh.claimDialog === 'function', 'claimDialog exposed');
  const release = sh.claimDialog();
  ok(typeof release === 'function', 'the first claim returns a release function');
  same(sh.claimDialog(), null, 'a second claim while taken');
  same(sh.open({ workOrderId: 1, trigger: null }), null, 'open is blocked by a claim held elsewhere');
  same(env.calls.length, 0, 'a blocked open sends no request');
  ok(modalOf(env) === undefined, 'a blocked open builds nothing');
  release();
  release(); // releasing twice is harmless
  const handle = sh.open({ workOrderId: 1, trigger: null });
  ok(handle !== null, 'open works after the release');
  same(sh.claimDialog(), null, 'an open history dialog holds the slot');
  handle.close();
  const again = sh.claimDialog();
  ok(typeof again === 'function', 'closing releases the slot');
  again();
  // A stale release function cannot free a slot that a newer claim holds.
  const a = sh.claimDialog();
  a();
  const b = sh.claimDialog();
  a();
  same(sh.claimDialog(), null, 'a stale release does not free the newer claim');
  b();
  ok(sh.claimDialog() !== null, 'the newer release frees it');
});

test('a bad id does not take the slot', () => {
  const env = makeEnv();
  same(env.HM.statusHistory.open({ workOrderId: 0, trigger: null }), null, 'bad id');
  ok(typeof env.HM.statusHistory.claimDialog() === 'function', 'the slot is still free');
});

test('dom exposes the skeleton helpers el, icon, clear and focusNode', () => {
  const env = makeEnv();
  const dom = env.HM.statusHistory.dom;
  for (const name of ['el', 'icon', 'clear', 'focusNode']) {
    ok(typeof dom[name] === 'function', name + ' exposed');
  }
  const node = dom.el('div', 'a b', 'texto');
  same(node.tagName, 'DIV', 'el tag');
  ok(hasClass(node, 'a') && hasClass(node, 'b'), 'el classes');
  same(node.textContent, 'texto', 'el text');
  const icon = dom.icon('close');
  same(icon.textContent, 'close', 'icon name');
  same(icon.getAttribute('aria-hidden'), 'true', 'icon is hidden from assistive tech');
  ok(hasClass(icon, 'material-symbols-outlined'), 'icon class');
  node.appendChild(dom.el('span'));
  dom.clear(node);
  same(node.children.length, 0, 'clear');
  dom.focusNode(node);
  ok(env.active === node, 'focusNode focuses');
  dom.focusNode(null); // no throw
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
