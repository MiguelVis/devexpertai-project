// Node harness for public/assets/js/work-order-detail.js (feature ui-work-order-detail).
// Usage: node tests/fixtures/ui/work_order_detail_harness.js <public dir>
// Node built-ins only (vm, fs, path, assert). Builds a fake DOM from the real work-order.html (every element
// after <body> with an id), loads auth.js, work-orders.js, status-history.js and work-order-detail.js (the
// page's script order) into a vm context and stubs HM.api.post with scripted results. Fake elements throw on
// innerHTML / outerHTML / insertAdjacentHTML and count their listeners; document.cookie, storage, console
// and fetch are spied.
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
const PAGE = read('work-order.html');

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

/** @return {Map<string, object>} id => attributes of the tags after <body> that have an id */
function parseIds(html) {
  const bodyAt = html.search(/<body[\s>]/);
  const tags = new Map();
  const tagPattern = /<([a-zA-Z][a-zA-Z0-9-]*)(\s[^>]*)?>/g;
  tagPattern.lastIndex = bodyAt;
  let match;
  while ((match = tagPattern.exec(html)) !== null) {
    const attrs = {};
    const attrPattern = /([a-zA-Z_:][-a-zA-Z0-9_:.]*)(?:\s*=\s*"([^"]*)")?/g;
    let a;
    while ((a = attrPattern.exec(match[2] || '')) !== null) {
      attrs[a[1]] = a[2] === undefined ? '' : a[2];
    }
    if ('id' in attrs) {
      tags.set(attrs.id, { tag: match[1], attrs: attrs });
    }
  }
  return tags;
}

function makeElement(env, tag, attrs) {
  const map = new Map(Object.entries(attrs || {}));
  const classes = new Set(((attrs && attrs.class) || '').split(/\s+/).filter(Boolean));
  const listeners = {};
  let text = '';
  const el = {
    tagName: tag.toUpperCase(),
    children: [],
    parentNode: null,
    hidden: !!(attrs && 'hidden' in attrs),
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
    get textContent() { return text; },
    set textContent(value) { text = String(value); env.texts.push(text); },
    get innerHTML() { throw new Error('innerHTML read'); },
    set innerHTML(value) { throw new Error('innerHTML written'); },
    get outerHTML() { throw new Error('outerHTML read'); },
    set outerHTML(value) { throw new Error('outerHTML written'); },
    insertAdjacentHTML() { throw new Error('insertAdjacentHTML used'); },
    fire(type) {
      for (const fn of (listeners[type] || []).slice()) {
        fn.call(el, { type: type, target: el });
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

/** options.script: results / deferreds / functions handed out by HM.api.post in order; options.search: location.search. */
function makeEnv(options) {
  const opts = options || {};
  const env = { calls: [], texts: [], created: [], cookieReads: 0, cookieWrites: 0, consoleCalls: 0, fetchCalls: 0, storageTouches: 0, assigned: [], replaced: [] };
  const ids = parseIds(PAGE);
  const els = new Map();
  for (const [id, t] of ids) {
    els.set(id, makeElement(env, t.tag, t.attrs));
  }
  const document = {
    currentScript: { src: ROOT + 'assets/js/auth.js', hasAttribute(name) { return name === 'data-require-session'; } },
    getElementById(id) { return els.get(id) || null; },
    querySelectorAll() { return []; },
    createElement(tag) { const made = makeElement(env, tag, {}); env.created.push(made); return made; },
    addEventListener() {},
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
      href: ROOT + 'work-order.html' + (opts.search || ''),
      search: opts.search === undefined ? '?id=12' : opts.search,
      replace(url) { env.replaced.push(String(url)); },
      assign(url) { env.assigned.push(String(url)); }
    },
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
  vm.runInContext(listSrc, ctx, { filename: 'work-orders.js' });
  vm.runInContext(historySrc, ctx, { filename: 'status-history.js' });
  if (!opts.skipLoad) {
    vm.runInContext(detailSrc, ctx, { filename: 'work-order-detail.js' });
  }
  env.ctx = ctx;
  env.HM = ctx.HM;
  env.el = (id) => els.get(id);
  env.run = () => vm.runInContext(detailSrc, ctx, { filename: 'work-order-detail.js' });
  return env;
}

function shown(env) {
  return {
    loading: !env.el('detail-loading').hidden,
    error: !env.el('detail-error').hidden,
    notfound: !env.el('detail-notfound').hidden,
    detail: !env.el('detail-content').hidden
  };
}
const LOADING = { loading: true, error: false, notfound: false, detail: false };
const ERROR = { loading: false, error: true, notfound: false, detail: false };
const NOTFOUND = { loading: false, error: false, notfound: true, detail: false };
const DETAIL = { loading: false, error: false, notfound: false, detail: true };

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

const tests = [];
function test(name, fn) { tests.push([name, fn]); }

test('the real page has the detail ids and starts in the loading state', () => {
  const ids = parseIds(PAGE);
  for (const id of ['detail-loading', 'detail-error', 'detail-retry', 'detail-notfound', 'detail-content', 'detail-id', 'detail-date', 'detail-status', 'detail-level1', 'detail-level2', 'detail-level3', 'detail-location', 'detail-priority', 'detail-assignee', 'detail-creator', 'detail-description', 'detail-history']) {
    ok(ids.has(id), 'work-order.html lacks #' + id);
  }
  ok(!('hidden' in ids.get('detail-loading').attrs), 'loading must be visible by default');
  for (const id of ['detail-error', 'detail-notfound', 'detail-content']) {
    ok('hidden' in ids.get(id).attrs, id + ' must start hidden');
  }
});

test('parseId accepts a positive integer id and nothing else', () => {
  const env = makeEnv({ skipLoad: true, script: [] });
  env.ctx.document.getElementById = () => null;
  env.run();
  const parseId = env.HM.workOrderDetail.parseId;
  same(parseId('?id=12'), 12, '?id=12');
  same(parseId('?id=1'), 1, '?id=1');
  same(parseId('?id=9007199254740991'), 9007199254740991, 'the largest safe integer');
  for (const bad of ['', '?', '?id=', '?id=0', '?id=-1', '?id=+1', '?id=01', '?id=1.5', '?id=abc', '?id=12abc', '?id=%31', '?id=12&x=1', '?x=1&id=12', '?id=12&id=13', 'id=12', '?ID=12', '?id= 12', '?id=9007199254740993', '?id=99999999999999999999999', null, undefined, 12, {}, []]) {
    same(parseId(bad), null, 'parseId must reject ' + JSON.stringify(bad));
  }
});

test('parse accepts the documented shape and yields the view model', () => {
  const env = makeEnv({ script: [new Promise(() => {})] });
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
  const env = makeEnv({ script: [new Promise(() => {})] });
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
  const env = makeEnv({ script: [new Promise(() => {})] });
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

test('loading first, one request get-work-order {id}, then every field as text in the 5b order', async () => {
  const d = deferred();
  const env = makeEnv({ search: '?id=12', script: [d] });
  same(shown(env), LOADING, 'before the promise resolves');
  same(env.calls.length, 1, 'one request at load');
  same(env.calls[0].endpoint, 'get-work-order', 'endpoint');
  same(env.calls[0].body, { id: 12 }, 'body');
  d.resolve(success(body()));
  await flush();
  same(shown(env), DETAIL, 'after success');
  same(env.el('detail-id').textContent, '#12', 'id');
  const p = (n) => (n < 10 ? '0' + n : String(n));
  const local = (iso) => { const x = new Date(iso); return p(x.getDate()) + '/' + p(x.getMonth() + 1) + '/' + x.getFullYear() + ' ' + p(x.getHours()) + ':' + p(x.getMinutes()); };
  same(env.el('detail-date').textContent, local('2026-07-01T10:00:00Z'), 'created date in local time');
  same(env.el('detail-date').textContent, env.HM.workOrders.formatDate('2026-07-01T10:00:00Z'), 'created date equals the list helper');
  if (new Date('2026-07-01T10:00:00Z').getTimezoneOffset() === -120) {
    same(env.el('detail-date').textContent, '01/07/2026 12:00', 'Europe/Madrid summer time');
  }
  const status = env.el('detail-status').children;
  same(status.length, 1, 'one status tag');
  ok(hasClass(status[0], 'w3-tag') && hasClass(status[0], 'w3-round') && hasClass(status[0], 'hm-tag'), 'status tag classes');
  same(status[0].getAttribute('data-code') + ':' + status[0].textContent, 'ASSIGNED:Asignado', 'status tag');
  same(env.el('detail-level1').textContent, 'Fontanería', 'Tipología 1');
  same(env.el('detail-level2').textContent, 'Grifería', 'Tipología 2');
  same(env.el('detail-level3').textContent, 'Fuga', 'Tipología 3');
  same(env.el('detail-location').textContent, 'Habitación 312', 'Ubicación (name only)');
  const priority = env.el('detail-priority').children;
  same(priority.length, 1, 'one priority tag');
  same(priority[0].getAttribute('data-code') + ':' + priority[0].textContent, 'HIGH:Alta', 'priority tag');
  same(env.el('detail-assignee').textContent, 'Luis Fake Dos', 'Técnico');
  same(byClass(env.el('detail-assignee'), 'hm-unassigned').length, 0, 'an assigned order is not marked');
  same(env.el('detail-creator').textContent, 'Ana Prueba', 'Creado por');
  same(env.el('detail-description').textContent, DESCRIPTION, 'Descripción verbatim');
  same(env.calls.length, 1, 'no further request');
  clean(env, 'render');
});

test('the labels of the page are in the 5b order', () => {
  const labels = [...PAGE.matchAll(/<dt>([^<]*)<\/dt>\s*<dd id="([^"]*)"/g)].map((m) => [m[1], m[2]]);
  same(labels, [
    ['Tipología 1', 'detail-level1'], ['Tipología 2', 'detail-level2'], ['Tipología 3', 'detail-level3'], ['Ubicación', 'detail-location'],
    ['Prioridad', 'detail-priority'], ['Técnico', 'detail-assignee'], ['Creado por', 'detail-creator'], ['Descripción', 'detail-description']
  ], 'label and value id per row');
});

test('an unassigned order shows "Sin asignar" marked as unassigned', async () => {
  const env = makeEnv({ script: [success(body({ assignee: null }))] });
  await flush();
  same(shown(env), DETAIL, 'detail');
  same(env.el('detail-assignee').textContent, '', 'no direct text');
  same(textOf(env.el('detail-assignee')), 'Sin asignar', 'text');
  same(byClass(env.el('detail-assignee'), 'hm-unassigned').length, 1, 'danger marker');
});

test('an assignee with no last names shows the first name only and a reload replaces the old value', async () => {
  const env = makeEnv({ script: [success(body({ assignee: null })), success(body({ assignee: { id: 3, first_name: 'Eva', last_names: '' } }))] });
  await flush();
  same(byClass(env.el('detail-assignee'), 'hm-unassigned').length, 1, 'unassigned first');
  env.el('detail-retry').fire('click'); // the only way to load again from outside the script
  await flush();
  same(textOf(env.el('detail-assignee')), 'Eva', 'first name only');
  same(byClass(env.el('detail-assignee'), 'hm-unassigned').length, 0, 'the marker is gone');
  same(env.el('detail-status').children.length, 1, 'still one status tag');
  same(env.el('detail-priority').children.length, 1, 'still one priority tag');
});

test('a multi-line description with leading spaces is kept exactly and set as text only', async () => {
  const text = '  línea 1\n\tlínea 2  \n\n<b>no</b> & "quotes"\n   ';
  const env = makeEnv({ script: [success(body({ description: text }))] });
  await flush();
  same(env.el('detail-description').textContent, text, 'verbatim, nothing trimmed or collapsed');
  ok(env.texts.includes(text), 'set through textContent');
  same(env.el('detail-description').children.length, 0, 'no child elements');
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
  await flush();
  same(shown(env), DETAIL, 'rendered');
  ok(env.texts.includes(evil), 'set through textContent');
  same(env.created.filter((n) => n.tagName === 'IMG' || n.tagName === 'SCRIPT').length, 0, 'no element created from API text');
  same(env.el('detail-level1').textContent, evil, 'kept verbatim');
});

test('the history is newest first in the cards and in the table, with the three data only', async () => {
  const env = makeEnv({ script: [success(body())] });
  await flush();
  const host = env.el('detail-history');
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
  await flush();
  same(shown(env), DETAIL, 'detail');
  const host = env.el('detail-history');
  same(host.children.length, 1, 'only the empty text');
  same(host.children[0].textContent, 'Este parte no tiene cambios de estado registrados.', 'copy');
});

test('404 WORK_ORDER_NOT_FOUND shows the not-found panel, no retry', async () => {
  const env = makeEnv({ script: [failure('WORK_ORDER_NOT_FOUND', 404, 'SECRET-SERVER-TEXT')] });
  await flush();
  same(shown(env), NOTFOUND, 'not found');
  ok(!env.texts.some((t) => t.includes('SECRET-SERVER-TEXT')), 'server text reached the DOM');
  same(env.calls.length, 1, 'no extra request');
  clean(env, 'not found');
});

test('a missing or malformed id shows the not-found panel without any request', async () => {
  for (const search of ['', '?', '?id=', '?id=abc', '?id=0', '?id=-5', '?id=1.5', '?id=12&x=1', '?x=1', '?id=99999999999999999999']) {
    const env = makeEnv({ search: search, script: [] });
    await flush();
    same(shown(env), NOTFOUND, 'not found for ' + JSON.stringify(search));
    same(env.calls.length, 0, 'no request for ' + JSON.stringify(search));
  }
});

test('every other failure shows the error panel with no server text', async () => {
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
    await flush();
    same(shown(env), ERROR, 'error state for ' + label);
    ok(!env.texts.some((t) => t.includes('server text') || t.includes('boom') || t.includes('VALIDATION') || t.includes('NETWORK')), 'server text, code or exception text reached the DOM for ' + label);
    ok(!env.texts.includes('#12'), 'nothing of a failed load was rendered for ' + label);
    clean(env, 'error ' + label);
  }
});

test('UNAUTHENTICATED keeps the loading state', async () => {
  const env = makeEnv({ script: [failure('UNAUTHENTICATED', 401)] });
  await flush();
  same(shown(env), LOADING, 'redirect state');
  same(env.calls.length, 1, 'no extra request');
});

test('Reintentar returns to loading, repeats once per press, ignores presses while pending and recovers', async () => {
  const second = deferred();
  const env = makeEnv({ script: [failure('NETWORK_ERROR', 0), second] });
  await flush();
  same(shown(env), ERROR, 'failed first');
  const retry = env.el('detail-retry');
  same(retry.listenerCount(), 1, 'Reintentar has exactly one listener');
  retry.fire('click');
  same(shown(env), LOADING, 'retry shows loading at once');
  same(env.calls.length, 2, 'one more request');
  same(env.calls[1].endpoint, 'get-work-order', 'retry endpoint');
  same(env.calls[1].body, { id: 12 }, 'retry body');
  retry.fire('click');
  retry.fire('click');
  same(env.calls.length, 2, 'presses while pending send nothing');
  second.resolve(success(body()));
  await flush();
  same(shown(env), DETAIL, 'recovered');
  same(env.el('detail-id').textContent, '#12', 'content after recovery');
  same(env.calls.length, 2, 'no further request');
});

test('a second failure after a retry shows the error again and one more press sends one more request', async () => {
  const env = makeEnv({ script: [failure('INTERNAL_ERROR', 500), failure('NETWORK_ERROR', 0), success(body())] });
  await flush();
  env.el('detail-retry').fire('click');
  await flush();
  same(shown(env), ERROR, 'error again');
  same(env.calls.length, 2, 'two requests');
  env.el('detail-retry').fire('click');
  await flush();
  same(shown(env), DETAIL, 'recovered');
  same(env.calls.length, 3, 'three requests');
});

test('no storage, cookie, console, direct fetch, navigation, form control or other endpoint at any point', async () => {
  const env = makeEnv({ script: [failure('INTERNAL_ERROR', 500), success(body())] });
  await flush();
  env.el('detail-retry').fire('click');
  await flush();
  clean(env, 'whole flow');
  same(env.calls.map((c) => c.endpoint), ['get-work-order', 'get-work-order'], 'only get-work-order');
  ok(env.created.every((n) => !['INPUT', 'SELECT', 'TEXTAREA', 'FORM', 'BUTTON', 'A'].includes(n.tagName)), 'no interactive element is created');
  ok(env.created.every((n) => n.listenerCount() === 0), 'no created element has a listener');
});

test('without the detail markup the script only exposes the pure helpers', () => {
  const env = makeEnv({ skipLoad: true, script: [] });
  env.ctx.document.getElementById = () => null;
  env.run();
  for (const name of ['parseId', 'parse', 'view']) {
    ok(typeof env.HM.workOrderDetail[name] === 'function', name + ' exposed');
  }
  same(env.calls.length, 0, 'no request without the markup');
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
