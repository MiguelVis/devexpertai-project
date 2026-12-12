// Node harness for public/assets/js/work-orders.js (feature ui-work-order-list).
// Usage: node tests/fixtures/ui/work_orders_harness.js <public dir>
// Node built-ins only (vm, fs, path, assert). Builds a fake DOM from the real work-orders.html (every
// element after <body> with an id), loads auth.js and then work-orders.js into a vm context and
// stubs HM.api.post with scripted results. Fake elements throw on innerHTML / outerHTML /
// insertAdjacentHTML and count their listeners; document.cookie, storage, console and fetch are spied.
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
  console.log('FAIL usage: node work_orders_harness.js <public dir>');
  process.exit(1);
}
const read = (rel) => fs.readFileSync(path.join(publicDir, rel), 'utf8');
const authSrc = read('assets/js/auth.js');
const listSrc = read('assets/js/work-orders.js');
const PAGE = read('work-orders.html');

const ROOT = 'http://127.0.0.1:8125/';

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

const item = (id, createdAt, statusCode, statusName, priorityCode, priorityName, assignee, extra) => Object.assign({
  id: id,
  created_at: createdAt,
  status: { code: statusCode, name: statusName },
  priority: { code: priorityCode, name: priorityName },
  location: { id: 10 + id, name: 'Habitación ' + (100 + id), location_type: 'Habitación' },
  level1_typology: { id: 1, name: 'Fontanería' },
  level2_typology: { id: 2, name: 'Grifería' },
  level3_typology: { id: 3, name: 'Fuga' + id },
  creator: { id: 1, first_name: 'Ana', last_names: 'Prueba' },
  assignee: assignee,
  description: 'Descripción ' + id
}, extra || {});

// A realistic response, newest first: every status and priority code, assigned and unassigned, an unknown code.
const REAL = {
  work_orders: [
    item(9, '2026-07-01T10:00:00Z', 'PENDING', 'Pendiente', 'HIGH', 'Alta', null),
    item(8, '2026-01-15T10:00:00Z', 'ASSIGNED', 'Asignado', 'MEDIUM', 'Media', { id: 2, first_name: 'Luis', last_names: 'Fake Dos' }),
    item(7, '2026-01-14T09:05:00Z', 'SOLVING', 'En resolución', 'LOW', 'Baja', { id: 3, first_name: 'Eva', last_names: '' }),
    item(6, '2026-01-13T09:05:00Z', 'SOLVED', 'Resuelto', 'HIGH', 'Alta', { id: 2, first_name: 'Luis', last_names: 'Fake Dos' }),
    item(5, '2026-01-12T09:05:00Z', 'CANCELLED', 'Cancelado', 'MEDIUM', 'Media', null),
    item(4, '2026-01-11T09:05:00Z', 'ON_HOLD', 'En espera', 'URGENT', 'Urgente', null)
  ]
};
const clone = () => JSON.parse(JSON.stringify(REAL));
const success = (data) => ({ ok: true, status: 200, data: data, error: null });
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
    appendChild(child) { child.parent = el; el.children.push(child); return child; },
    removeChild(child) {
      const at = el.children.indexOf(child);
      if (at < 0) {
        throw new Error('removeChild: not a child');
      }
      el.children.splice(at, 1);
      child.parent = null;
      return child;
    },
    parent: null,
    // Only the selectors the list script uses; walks up the parents the fake DOM tracks.
    closest(selector) {
      const matches = {
        'button[data-action]': (n) => n.tagName === 'BUTTON' && n.hasAttribute('data-action'),
        tr: (n) => n.tagName === 'TR',
        li: (n) => n.tagName === 'LI'
      }[selector];
      if (!matches) {
        throw new Error('unsupported closest selector ' + selector);
      }
      for (let n = el; n; n = n.parent) {
        if (matches(n)) {
          return n;
        }
      }
      return null;
    },
    focus() { env.focusLog.push(el); },
    get firstChild() { return el.children.length ? el.children[0] : null; },
    get textContent() { return text; },
    set textContent(value) { text = String(value); env.texts.push(text); },
    get innerHTML() { throw new Error('innerHTML read'); },
    set innerHTML(value) { throw new Error('innerHTML written'); },
    get outerHTML() { throw new Error('outerHTML read'); },
    set outerHTML(value) { throw new Error('outerHTML written'); },
    insertAdjacentHTML() { throw new Error('insertAdjacentHTML used'); },
    // extra: event fields such as target (a click on a descendant bubbles to the delegated listener).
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
  const env = { calls: [], texts: [], created: [], focusLog: [], cookieReads: 0, cookieWrites: 0, consoleCalls: 0, fetchCalls: 0, storageTouches: 0, replaced: [], assigned: [] };
  const ids = parseIds(PAGE);
  const els = new Map();
  for (const [id, t] of ids) {
    els.set(id, makeElement(env, t.tag, t.attrs));
  }
  const document = {
    currentScript: { src: ROOT + 'assets/js/auth.js', hasAttribute(name) { return name === 'data-require-session'; } },
    getElementById(id) { return els.get(id) || null; },
    // Only the [attribute="value"] selector the page script uses (the page's elements that have an id).
    querySelectorAll(selector) {
      const m = /^\[([\w-]+)="([^"]*)"\]$/.exec(selector);
      if (!m) {
        throw new Error('unsupported selector ' + selector);
      }
      return Array.from(els.values()).filter((n) => n.getAttribute(m[1]) === m[2]);
    },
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
    location: { href: ROOT + 'work-orders.html', search: '', replace(url) { env.replaced.push(String(url)); }, assign(url) { env.assigned.push(String(url)); } },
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
  ctx.HM.api.post = function (endpoint, body, options2) {
    env.calls.push({ endpoint: endpoint, body: body, options: options2 });
    const next = script.shift();
    if (next === undefined) {
      return Promise.reject(new Error('unscripted call'));
    }
    if (typeof next === 'function') {
      return next();
    }
    if (next && typeof next.then === 'function') {
      return next;
    }
    if (next && next.promise) {
      return next.promise;
    }
    return Promise.resolve(next);
  };
  if (!opts.skipLoad) {
    vm.runInContext(listSrc, ctx, { filename: 'work-orders.js' });
  }
  env.ctx = ctx;
  env.HM = ctx.HM;
  env.el = (id) => els.get(id);
  env.run = () => vm.runInContext(listSrc, ctx, { filename: 'work-orders.js' });
  return env;
}

function shown(env) {
  return {
    loading: !env.el('list-loading').hidden,
    error: !env.el('list-error').hidden,
    empty: !env.el('list-empty').hidden,
    list: !env.el('list-content').hidden,
    count: !env.el('list-count').hidden
  };
}
const LOADING = { loading: true, error: false, empty: false, list: false, count: false };
const ERROR = { loading: false, error: true, empty: false, list: false, count: false };
const EMPTY = { loading: false, error: false, empty: true, list: false, count: false };
const LIST = { loading: false, error: false, empty: false, list: true, count: true };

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

const tests = [];
function test(name, fn) { tests.push([name, fn]); }

test('the real page has the list ids and starts in the loading state', () => {
  const ids = parseIds(PAGE);
  for (const id of ['list-loading', 'list-error', 'list-retry', 'list-empty', 'list-empty-new', 'list-content', 'list-cards', 'list-rows', 'list-count', 'hm-new-work-order', 'hm-fab-ai']) {
    ok(ids.has(id), 'work-orders.html lacks #' + id);
  }
  ok(!('hidden' in ids.get('list-loading').attrs), 'loading must be visible by default');
  for (const id of ['list-error', 'list-empty', 'list-content', 'list-count']) {
    ok('hidden' in ids.get(id).attrs, id + ' must start hidden');
  }
});

test('parse accepts the documented shape and yields plain rows in order', () => {
  const env = makeEnv({ script: [new Promise(() => {})] });
  const rows = env.HM.workOrders.parse(clone());
  same(rows.map((r) => r.id), [9, 8, 7, 6, 5, 4], 'ids in order');
  same(rows[0], {
    id: 9, createdAt: '2026-07-01T10:00:00Z', closed: true, status: { code: 'PENDING', name: 'Pendiente' }, priority: { code: 'HIGH', name: 'Alta' },
    location: 'Habitación 109', type: 'Fontanería / Grifería / Fuga9', assignee: null
  }, 'first row (no is_closed flag: treated as closed)');
  same(rows[1].assignee, 'Luis Fake Dos', 'assignee full name');
  same(rows[2].assignee, 'Eva', 'last_names empty is trimmed');
  same(env.HM.workOrders.parse({ work_orders: [] }), [], 'empty list is valid');
  const extra = clone();
  extra.more = 1;
  extra.work_orders[0].unknown_key = true;
  same(env.HM.workOrders.parse(extra).length, 6, 'extra keys are ignored');
});

test('parse table', () => {
  const env = makeEnv({ script: [new Promise(() => {})] });
  const parse = env.HM.workOrders.parse;
  const good = () => item(1, '2026-01-01T00:00:00Z', 'PENDING', 'Pendiente', 'LOW', 'Baja', null);
  const mutate = (fn) => { const o = good(); fn(o); return { work_orders: [o] }; };
  const bad = [
    ['null', null], ['string', 'x'], ['array', []], ['empty object', {}],
    ['work_orders not an array', { work_orders: {} }],
    ['null item', { work_orders: [null] }],
    ['array item', { work_orders: [[1]] }],
    ['no id', mutate((o) => { delete o.id; })],
    ['string id', mutate((o) => { o.id = '1'; })],
    ['id 0', mutate((o) => { o.id = 0; })],
    ['id 1.5', mutate((o) => { o.id = 1.5; })],
    ['no created_at', mutate((o) => { delete o.created_at; })],
    ['numeric created_at', mutate((o) => { o.created_at = 5; })],
    ['no status', mutate((o) => { delete o.status; })],
    ['status without name', mutate((o) => { delete o.status.name; })],
    ['status without code', mutate((o) => { delete o.status.code; })],
    ['priority without name', mutate((o) => { o.priority = { code: 'LOW' }; })],
    ['no location', mutate((o) => { delete o.location; })],
    ['location without name', mutate((o) => { o.location = { id: 1 }; })],
    ['level1 without name', mutate((o) => { o.level1_typology = {}; })],
    ['level2 missing', mutate((o) => { delete o.level2_typology; })],
    ['level3 numeric name', mutate((o) => { o.level3_typology = { name: 3 }; })],
    ['assignee undefined', mutate((o) => { delete o.assignee; })],
    ['assignee without names', mutate((o) => { o.assignee = { id: 1 }; })],
    ['assignee string', mutate((o) => { o.assignee = 'Luis'; })],
    ['one bad among good', { work_orders: [good(), { id: 2 }] }]
  ];
  for (const [label, data] of bad) {
    same(parse(data), null, 'parse must reject: ' + label);
  }
});

test('view table: code decides, never the status or the message', () => {
  const env = makeEnv({ script: [new Promise(() => {})] });
  const view = env.HM.workOrders.view;
  same(view(success(clone())), 'list', 'ok with rows');
  same(view(success({ work_orders: [] })), 'empty', 'ok with no rows');
  same(view(success({})), 'error', 'malformed body');
  same(view(success(null)), 'error', 'no body');
  for (const code of ['NETWORK_ERROR', 'BAD_RESPONSE', 'INTERNAL_ERROR', 'INVALID_JSON', 'SOMETHING_NEW', '']) {
    same(view(failure(code, 500)), 'error', 'code ' + JSON.stringify(code));
  }
  for (const status of [401, 403, 500, 0]) {
    same(view(failure('UNAUTHENTICATED', status)), 'redirect', 'UNAUTHENTICATED with status ' + status);
  }
  same(view(failure('NETWORK_ERROR', 401)), 'error', 'status 401 with another code is not a redirect');
  same(view({ ok: false, status: 401, data: null, error: null }), 'error', 'no error object');
  same(view(null), 'error', 'null result');
  same(view(undefined), 'error', 'undefined result');
  same(view({ ok: false, error: { code: 5 } }), 'error', 'non-string code');
});

test('formatDate converts UTC to local time (Europe/Madrid probe) and never throws', () => {
  const env = makeEnv({ script: [new Promise(() => {})] });
  const fmt = env.HM.workOrders.formatDate;
  const p = (n) => (n < 10 ? '0' + n : String(n));
  const local = (iso) => {
    const d = new Date(iso);
    return p(d.getDate()) + '/' + p(d.getMonth() + 1) + '/' + d.getFullYear() + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
  };
  const honoured = new Date('2026-07-01T10:00:00Z').getTimezoneOffset() === -120;
  if (honoured) {
    same(fmt('2026-07-01T10:00:00Z'), '01/07/2026 12:00', 'summer');
    same(fmt('2026-01-15T10:00:00Z'), '15/01/2026 11:00', 'winter');
    same(fmt('2026-12-31T23:30:00Z'), '01/01/2027 00:30', 'midnight rollover');
  } else {
    same(fmt('2026-07-01T10:00:00Z'), local('2026-07-01T10:00:00Z'), 'summer (TZ not honoured, local getters)');
    same(fmt('2026-12-31T23:30:00Z'), local('2026-12-31T23:30:00Z'), 'rollover (TZ not honoured, local getters)');
  }
  for (const bad of ['', 'x', '2026-07-01', '2026-07-01 10:00:00', '2026-07-01T10:00:00', '2026-07-01T10:00:00+02:00', '2026-13-45T25:61:61Z', '2026-02-30T10:00:00Z', null, undefined, 5, {}, []]) {
    same(fmt(bad), '—', 'invalid input ' + JSON.stringify(bad));
  }
});

test('fullName trims', () => {
  const env = makeEnv({ script: [new Promise(() => {})] });
  same(env.HM.workOrders.fullName('Luis', 'Fake Dos'), 'Luis Fake Dos', 'both');
  same(env.HM.workOrders.fullName('Eva', ''), 'Eva', 'no last names');
});

test('loading first, then one card and one row per item in the API order with the cell content', async () => {
  const d = deferred();
  const env = makeEnv({ script: [d] });
  same(shown(env), LOADING, 'before the promise resolves');
  same(env.calls.length, 1, 'one request at load');
  same(env.calls[0].endpoint, 'get-work-orders', 'endpoint');
  same(env.calls[0].body, {}, 'body');
  d.resolve(success(clone()));
  await flush();
  same(shown(env), LIST, 'after success');
  const cards = env.el('list-cards').children;
  const rows = env.el('list-rows').children;
  same(cards.length, 6, 'cards');
  same(rows.length, 6, 'rows');
  same(cards.map((c) => c.getAttribute('data-work-order-id')), ['9', '8', '7', '6', '5', '4'], 'card order');
  same(rows.map((r) => r.getAttribute('data-work-order-id')), ['9', '8', '7', '6', '5', '4'], 'row order');
  same(env.el('list-count').textContent, '6', 'count text');
  same(env.el('list-count').getAttribute('aria-label'), '6 partes', 'count aria-label');

  const card = cards[0];
  const cardText = textOf(card);
  for (const part of ['#9', '01/07/2026 12:00', 'Alta', 'Pendiente', 'Ubicación', 'Habitación 109', 'Tipo', 'Fontanería / Grifería / Fuga9', 'Técnico', 'Sin asignar']) {
    ok(cardText.includes(part), 'card 9 lacks ' + part);
  }
  ok(textOf(cards[1]).includes('Luis Fake Dos'), 'card 8 assignee');
  ok(textOf(cards[2]).includes('Eva') && !textOf(cards[2]).includes('Sin asignar'), 'card 7 assignee without last names');

  const row = rows[0];
  same(row.children.length, 8, 'eight cells');
  same(row.children.map((td) => td.tagName), Array(8).fill('TD'), 'cells are td');
  same(textOf(row.children[0]), '#9', 'Parte');
  same(textOf(row.children[1]), '01/07/2026 12:00', 'Fecha');
  same(textOf(row.children[2]), 'Alta', 'Prioridad');
  same(textOf(row.children[3]), 'Habitación 109', 'Ubicación');
  same(textOf(row.children[4]), 'Fontanería / Grifería / Fuga9', 'Tipo');
  same(textOf(row.children[5]), 'Sin asignar', 'Técnico');
  same(textOf(row.children[6]), 'Pendiente', 'Estado');
  same(textOf(rows[1].children[5]), 'Luis Fake Dos', 'Técnico assigned');

  for (const r of rows) {
    const tags = findAll(r, (n) => hasClass(n, 'hm-tag'));
    same(tags.length, 2, 'two tags per row');
    ok(tags.every((t) => hasClass(t, 'w3-tag') && hasClass(t, 'w3-round') && t.hasAttribute('data-code')), 'tag classes and data-code');
  }
  const tags0 = findAll(rows[0], (n) => hasClass(n, 'hm-tag'));
  same(tags0.map((t) => t.getAttribute('data-code') + ':' + t.textContent), ['HIGH:Alta', 'PENDING:Pendiente'], 'priority tag then status tag');
  const unknown = findAll(rows[5], (n) => hasClass(n, 'hm-tag'));
  same(unknown.map((t) => t.getAttribute('data-code') + ':' + t.textContent), ['URGENT:Urgente', 'ON_HOLD:En espera'], 'unknown codes keep the API names');
  const unassigned = findAll(rows[0], (n) => hasClass(n, 'hm-unassigned'));
  same(unassigned.length, 1, 'unassigned marked');
  same(findAll(rows[1], (n) => hasClass(n, 'hm-unassigned')).length, 0, 'assigned not marked');
  clean(env, 'render');
});

test('a reversed response keeps the order it was given', async () => {
  const data = clone();
  data.work_orders.reverse();
  const env = makeEnv({ script: [success(data)] });
  await flush();
  same(env.el('list-rows').children.map((r) => r.getAttribute('data-work-order-id')), ['4', '5', '6', '7', '8', '9'], 'rows as given');
  same(env.el('list-cards').children.map((r) => r.getAttribute('data-work-order-id')), ['4', '5', '6', '7', '8', '9'], 'cards as given');
});

test('a one-item list shows count 1', async () => {
  const env = makeEnv({ script: [success({ work_orders: [REAL.work_orders[0]] })] });
  await flush();
  same(shown(env), LIST, 'one item');
  same(env.el('list-count').textContent, '1', 'count 1');
});

test('empty list shows the empty state, no badge', async () => {
  const env = makeEnv({ script: [success({ work_orders: [] })] });
  await flush();
  same(shown(env), EMPTY, 'empty');
  same(env.el('list-cards').children.length, 0, 'no cards');
  same(env.el('list-rows').children.length, 0, 'no rows');
});

test('every failure shows the error panel with no server text', async () => {
  for (const code of ['NETWORK_ERROR', 'BAD_RESPONSE', 'INTERNAL_ERROR', 'INVALID_JSON', 'WHATEVER']) {
    const message = 'SECRET-SERVER-TEXT ' + code;
    const env = makeEnv({ script: [failure(code, 500, message)] });
    await flush();
    same(shown(env), ERROR, 'error state for ' + code);
    ok(!env.texts.some((t) => t.includes(message) || t.includes(code)), 'server text or code reached the DOM for ' + code);
    clean(env, 'error ' + code);
  }
  const malformed = makeEnv({ script: [success({ work_orders: [{ id: 'x' }] })] });
  await flush();
  same(shown(malformed), ERROR, 'malformed ok body is an error');
  same(malformed.el('list-rows').children.length, 0, 'a malformed body renders no row');
});

test('a rejected promise and a synchronous throw are the error state', async () => {
  const d = deferred();
  const env = makeEnv({ script: [d] });
  d.reject(new Error('boom'));
  await flush();
  same(shown(env), ERROR, 'rejected');
  ok(!env.texts.some((t) => t.includes('boom')), 'rejection text reached the DOM');
  const env2 = makeEnv({ script: [() => { throw new Error('sync boom'); }] });
  await flush();
  same(shown(env2), ERROR, 'sync throw');
});

test('UNAUTHENTICATED keeps the loading state', async () => {
  const env = makeEnv({ script: [failure('UNAUTHENTICATED', 401)] });
  await flush();
  same(shown(env), LOADING, 'redirect state');
  same(env.calls.length, 1, 'no extra request');
});

test('Reintentar returns to loading, repeats once per press, recovers and clears the panel', async () => {
  const second = deferred();
  const env = makeEnv({ script: [failure('NETWORK_ERROR', 0), second, success({ work_orders: [] })] });
  await flush();
  same(shown(env), ERROR, 'failed first');
  const retry = env.el('list-retry');
  retry.fire('click');
  same(shown(env), LOADING, 'retry shows loading at once');
  same(env.calls.length, 2, 'one more request');
  same(env.calls[1].endpoint, 'get-work-orders', 'retry endpoint');
  retry.fire('click');
  retry.fire('click');
  same(env.calls.length, 2, 'clicks while pending send nothing');
  second.resolve(success(clone()));
  await flush();
  same(shown(env), LIST, 'success removes the panel');
  same(env.el('list-rows').children.length, 6, 'rows after recovery');
  same(env.calls.length, 2, 'no further request');
});

test('a second load replaces the rows instead of appending, and a failure then empty clears them', async () => {
  const next = clone();
  next.work_orders = next.work_orders.slice(0, 2);
  const env = makeEnv({ script: [success(clone()), success(next), success({ work_orders: [] })] });
  await flush();
  env.HM.workOrders.load();
  await flush();
  same(env.el('list-rows').children.length, 2, 'two rows');
  same(env.el('list-cards').children.length, 2, 'two cards');
  same(env.el('list-count').textContent, '2', 'fresh count');
  env.HM.workOrders.load();
  await flush();
  same(shown(env), EMPTY, 'empty after a list');
  same(env.el('list-rows').children.length, 0, 'rows cleared');
});

test('API text appears only as text: markup in names is never parsed', async () => {
  const evil = '<img src=x onerror=alert(1)>';
  const data = { work_orders: [item(1, '2026-01-01T00:00:00Z', 'PENDING', evil, 'HIGH', '"><script>x</script>', { id: 1, first_name: evil, last_names: evil },
    { location: { name: evil }, level1_typology: { name: evil } })] };
  const env = makeEnv({ script: [success(data)] });
  await flush();
  const row = env.el('list-rows').children[0];
  ok(textOf(row).includes(evil), 'name kept verbatim as text');
  ok(env.texts.includes(evil), 'set through textContent');
  same(findAll(row, (n) => n.tagName === 'IMG' || n.tagName === 'SCRIPT').length, 0, 'no element created from API text');
});

const actionButtons = (env, action) => {
  const is = (n) => n.getAttribute('data-action') === action;
  return findAll(env.el('list-cards'), is).concat(findAll(env.el('list-rows'), is));
};

test('Ver and Histórico are wired by one delegated listener; the FAB is inert; Nuevo parte buttons have one listener each', async () => {
  const env = makeEnv({ script: [success(clone())] });
  await flush();
  const views = actionButtons(env, 'view-work-order');
  const histories = actionButtons(env, 'view-history');
  same(views.length, 12, 'one Ver button per card and per row');
  same(histories.length, 12, 'one Histórico button per card and per row');
  for (const b of views.concat(histories)) {
    same(b.tagName, 'BUTTON', 'row action is a button');
    same(b.getAttribute('type'), 'button', 'row action type');
    ok(/^\d+$/.test(b.getAttribute('data-work-order-id')), 'row action data-work-order-id');
    same(b.listenerCount(), 0, 'row action has no listener of its own');
    ok(!b.hasAttribute('disabled') && !b.hasAttribute('href'), 'row action not disabled, no href');
  }
  for (const b of views) {
    ok(/^Ver parte #\d+$/.test(b.getAttribute('aria-label')), 'Ver aria-label');
    same(b.getAttribute('title'), b.getAttribute('aria-label'), 'Ver tooltip equals its aria-label');
  }
  for (const b of histories) {
    same(b.getAttribute('aria-label'), 'Histórico del parte #' + b.getAttribute('data-work-order-id'), 'Histórico aria-label');
    same(b.getAttribute('title'), b.getAttribute('aria-label'), 'Histórico tooltip equals its aria-label');
    const icons = findAll(b, (n) => hasClass(n, 'material-symbols-outlined'));
    same(icons.map((n) => n.textContent), ['history'], 'Histórico icon');
    same(icons[0].getAttribute('aria-hidden'), 'true', 'icon is decorative');
    ok(textOf(b) === 'history', 'Histórico has no visible text');
  }
  // Both buttons sit together: Ver first, then Histórico, in the card foot and in the actions cell.
  const foot = findAll(env.el('list-cards').children[0], (n) => hasClass(n, 'hm-wo-card-foot'))[0];
  same(foot.children.map((b) => b.getAttribute('data-action')), ['view-work-order', 'view-history'], 'card foot buttons');
  const actions = findAll(env.el('list-rows').children[0], (n) => hasClass(n, 'hm-wo-actions'))[0];
  same(actions.children.map((b) => b.getAttribute('data-action')), ['view-work-order', 'view-history'], 'actions cell buttons');
  same(env.el('list-content').listenerCount(), 1, '#list-content has the one delegated listener');
  same(env.el('hm-fab-ai').listenerCount(), 0, 'the FAB has no listener');
  for (const id of ['hm-new-work-order', 'list-empty-new']) {
    same(env.el(id).listenerCount(), 1, id + ' has exactly one listener');
  }
  same(env.el('list-retry').listenerCount(), 1, 'Reintentar has one listener');
  ok(env.created.every((n) => n.listenerCount() === 0), 'no created element has a listener');
  ok(env.HM.workOrderForm === undefined, 'the form component is not part of this page script');
  for (const id of ['hm-new-work-order', 'list-empty-new', 'hm-fab-ai']) {
    env.el(id).fire('click'); // without HM.workOrderForm a click must do nothing and not throw
  }
  same(env.calls.length, 1, 'no API call from those clicks');
  same(env.assigned, [], 'no navigation from those clicks');
});

test('clicking Ver in a card and in a table row opens the detail dialog with the order id and that button as the trigger', async () => {
  const env = makeEnv({ script: [success(clone())] });
  await flush();
  const opened = [];
  env.HM.workOrderDetail = { open(options) { opened.push(options); return { close() {} }; } };
  const content = env.el('list-content');
  const cardView = findAll(env.el('list-cards').children[1], (n) => n.getAttribute('data-action') === 'view-work-order')[0];
  content.fire('click', { target: cardView });
  same(opened.length, 1, 'card Ver opens once');
  ok(opened[0].workOrderId === 8 && opened[0].trigger === cardView, 'card Ver: id 8 and the pressed button');
  const rowView = findAll(env.el('list-rows').children[0], (n) => n.getAttribute('data-action') === 'view-work-order')[0];
  content.fire('click', { target: rowView });
  same(opened.length, 2, 'row Ver opens once');
  ok(opened[1].workOrderId === 9 && opened[1].trigger === rowView, 'row Ver: id 9 and the pressed button');
  // A click on the icon inside the button reaches the button through closest().
  const icon = findAll(rowView, (n) => hasClass(n, 'material-symbols-outlined'))[0];
  content.fire('click', { target: icon });
  same(opened.length, 3, 'icon click counts as a button click');
  ok(opened[2].workOrderId === 9 && opened[2].trigger === rowView, 'icon click: the button is the trigger');
  same(env.calls.length, 1, 'no API call, the list is not reloaded');
  same(env.assigned, [], 'no navigation: the detail is a dialog');
  same(env.replaced, [], 'no redirect');
  clean(env, 'Ver');
});

test('without HM.workOrderDetail a Ver click does nothing and does not throw', async () => {
  const env = makeEnv({ script: [success(clone())] });
  await flush();
  ok(env.HM.workOrderDetail === undefined, 'work-order-detail.js is not loaded in this harness');
  const content = env.el('list-content');
  for (const view of actionButtons(env, 'view-work-order')) {
    content.fire('click', { target: view });
  }
  same(env.assigned, [], 'no navigation');
  same(env.calls.length, 1, 'no API call');
  clean(env, 'Ver without the module');
});

test('clicking Histórico opens the history dialog with the order id and that button as the trigger', async () => {
  const env = makeEnv({ script: [success(clone())] });
  await flush();
  const opened = [];
  env.HM.statusHistory = { open(options) { opened.push(options); return { close() {} }; } };
  const content = env.el('list-content');
  const cardHistory = findAll(env.el('list-cards').children[2], (n) => n.getAttribute('data-action') === 'view-history')[0];
  const rowHistory = findAll(env.el('list-rows').children[3], (n) => n.getAttribute('data-action') === 'view-history')[0];
  content.fire('click', { target: cardHistory });
  content.fire('click', { target: rowHistory });
  same(opened.length, 2, 'one open per click');
  ok(opened[0].workOrderId === 7 && opened[0].trigger === cardHistory, 'card Histórico: id 7 and the pressed button');
  ok(opened[1].workOrderId === 6 && opened[1].trigger === rowHistory, 'row Histórico: id 6 and the pressed button');
  same(env.calls.length, 1, 'the list itself makes no API call for the dialog');
  same(env.assigned, [], 'no navigation for Histórico');
});

test('without HM.statusHistory a Histórico click does nothing; other targets and malformed ids are ignored', async () => {
  const env = makeEnv({ script: [success(clone())] });
  await flush();
  const content = env.el('list-content');
  const history = actionButtons(env, 'view-history')[0];
  ok(env.HM.statusHistory === undefined, 'status-history.js is not loaded in this harness');
  content.fire('click', { target: history }); // must not throw
  const opened = [];
  env.HM.statusHistory = { open(options) { opened.push(options); } };
  const card = env.el('list-cards').children[0];
  content.fire('click', { target: card }); // a non-action element
  content.fire('click', { target: findAll(card, (n) => hasClass(n, 'hm-wo-id'))[0] });
  content.fire('click', {});
  content.fire('click', { target: null });
  history.setAttribute('data-work-order-id', 'abc');
  content.fire('click', { target: history });
  history.setAttribute('data-work-order-id', '0');
  content.fire('click', { target: history });
  history.setAttribute('data-work-order-id', '1.5');
  content.fire('click', { target: history });
  history.removeAttribute('data-work-order-id');
  content.fire('click', { target: history });
  same(opened, [], 'nothing opened');
  const detailOpened = [];
  env.HM.workOrderDetail = { open(options) { detailOpened.push(options); } };
  const view = actionButtons(env, 'view-work-order')[0];
  view.setAttribute('data-work-order-id', '-3');
  content.fire('click', { target: view });
  view.setAttribute('data-work-order-id', 'abc');
  content.fire('click', { target: view });
  same(detailOpened, [], 'a malformed id never opens the detail');
  const other = env.created.find((n) => n.tagName === 'BUTTON');
  other.setAttribute('data-action', 'something-else');
  content.fire('click', { target: other });
  same(env.assigned, [], 'no navigation');
  same(env.calls.length, 1, 'no API call');
});

test('Nuevo parte opens the form in create mode with the pressed button as trigger; onSaved reloads the list', async () => {
  const env = makeEnv({ script: [success(clone()), success({ work_orders: [] })] });
  await flush();
  const opened = [];
  env.HM.workOrderForm = { open(options) { opened.push(options); return { close() {} }; } };
  env.el('hm-new-work-order').fire('click');
  env.el('list-empty-new').fire('click');
  same(opened.length, 2, 'one open per press');
  ok(opened[0].mode === 'create' && opened[0].trigger === env.el('hm-new-work-order'), 'toolbar button: create mode and trigger');
  ok(opened[1].mode === 'create' && opened[1].trigger === env.el('list-empty-new'), 'empty-state button: create mode and trigger');
  ok(typeof opened[0].onSaved === 'function' && opened[0].initial === undefined, 'onSaved given, no initial values');
  same(env.calls.length, 1, 'opening the form calls no endpoint from the page script');
  opened[0].onSaved({ id: 1 });
  await flush();
  same(env.calls.length, 2, 'onSaved reloads the list');
  same(env.calls[1].endpoint, 'get-work-orders', 'reload endpoint');
  same(shown(env), EMPTY, 'the reloaded list is rendered');
});

test('a save finishing while a load is in flight reloads once more when that load settles', async () => {
  const slow = deferred();
  const env = makeEnv({ script: [success(clone()), slow, success({ work_orders: [] })] });
  await flush();
  const opened = [];
  env.HM.workOrderForm = { open(options) { opened.push(options); return { close() {} }; } };
  env.el('hm-new-work-order').fire('click');
  env.HM.workOrders.load();
  same(env.calls.length, 2, 'a load is in flight');
  opened[0].onSaved({ id: 1 });
  opened[0].onSaved({ id: 2 });
  same(env.calls.length, 2, 'no concurrent request while busy');
  slow.resolve(success(clone()));
  await flush();
  same(env.calls.length, 3, 'exactly one extra load after the first settles');
  same(shown(env), EMPTY, 'the last load wins');
  await flush();
  same(env.calls.length, 3, 'nothing further is pending');
});

test('a save finishing while a load fails still reloads once', async () => {
  const slow = deferred();
  const env = makeEnv({ script: [success(clone()), slow, success(clone())] });
  await flush();
  let saved = null;
  env.HM.workOrderForm = { open(options) { saved = options.onSaved; return { close() {} }; } };
  env.el('hm-new-work-order').fire('click');
  env.HM.workOrders.load();
  saved({ id: 1 });
  slow.reject(new Error('boom'));
  await flush();
  same(env.calls.length, 3, 'one extra load after the failed one');
  same(shown(env), LIST, 'the list is shown again');
});

// ---------- ui-edit-work-order: Editar row button, form opening, reload promise, focus ----------

// Open orders carry status.is_closed === false; closed or malformed flags give no Editar.
const flagged = () => {
  const data = clone();
  const flags = { 9: false, 8: false, 7: false, 6: true, 5: true, 4: 'false' };
  for (const w of data.work_orders) {
    w.status.is_closed = flags[w.id];
  }
  return data;
};

test('Editar: a third 44px-style icon button only on rows whose status.is_closed is exactly false, in cards and table', async () => {
  const env = makeEnv({ script: [success(flagged())] });
  await flush();
  const edits = actionButtons(env, 'edit-work-order');
  same(edits.length, 6, 'three open orders, a card and a row each');
  same(edits.map((b) => b.getAttribute('data-work-order-id')).sort(), ['7', '7', '8', '8', '9', '9'], 'only the open orders');
  for (const b of edits) {
    const id = b.getAttribute('data-work-order-id');
    same(b.tagName, 'BUTTON', 'a button');
    same(b.getAttribute('type'), 'button', 'type');
    same(b.getAttribute('aria-label'), 'Editar parte #' + id, 'aria-label');
    same(b.getAttribute('title'), 'Editar parte #' + id, 'tooltip equals the aria-label');
    ok(hasClass(b, 'hm-row-button'), 'same row button class');
    same(findAll(b, (n) => hasClass(n, 'material-symbols-outlined')).map((n) => n.textContent), ['edit'], 'icon');
    same(textOf(b), 'edit', 'no visible text beyond the icon name');
    same(b.listenerCount(), 0, 'no listener of its own');
  }
  const foot = findAll(env.el('list-cards').children[0], (n) => hasClass(n, 'hm-wo-card-foot'))[0];
  same(foot.children.map((b) => b.getAttribute('data-action')), ['view-work-order', 'view-history', 'edit-work-order'], 'card foot: Editar is third');
  const actions = findAll(env.el('list-rows').children[0], (n) => hasClass(n, 'hm-wo-actions'))[0];
  same(actions.children.map((b) => b.getAttribute('data-action')), ['view-work-order', 'view-history', 'edit-work-order'], 'actions cell: Editar is third');
  for (const idx of [3, 4, 5]) { // ids 6, 5, 4: closed, closed, malformed flag
    const closedFoot = findAll(env.el('list-cards').children[idx], (n) => hasClass(n, 'hm-wo-card-foot'))[0];
    same(closedFoot.children.map((b) => b.getAttribute('data-action')), ['view-work-order', 'view-history'], 'no Editar on card index ' + idx);
    const closedActions = findAll(env.el('list-rows').children[idx], (n) => hasClass(n, 'hm-wo-actions'))[0];
    same(closedActions.children.map((b) => b.getAttribute('data-action')), ['view-work-order', 'view-history'], 'no Editar on row index ' + idx);
  }
  same(env.el('list-content').listenerCount(), 1, 'still one delegated listener');
  const views = env.HM.workOrders.parse(flagged());
  same(views.map((r) => r.closed), [false, false, false, true, true, true], 'view rows: closed unless exactly false');
});

test('a missing, null, numeric, string or true is_closed gives no Editar; false gives one', async () => {
  const data = { work_orders: [] };
  const flags = [undefined, null, 0, 'false', true, false];
  flags.forEach((flag, i) => {
    const o = item(i + 1, '2026-01-01T00:00:00Z', 'PENDING', 'Pendiente', 'LOW', 'Baja', null);
    if (flag !== undefined) {
      o.status.is_closed = flag;
    }
    data.work_orders.push(o);
  });
  const env = makeEnv({ script: [success(data)] });
  await flush();
  same(actionButtons(env, 'edit-work-order').map((b) => b.getAttribute('data-work-order-id')), ['6', '6'], 'only the explicit false');
});

test('clicking Editar opens the form in edit mode with the id, the pressed button and the stale/saved callbacks', async () => {
  const env = makeEnv({ script: [success(flagged())] });
  await flush();
  const opened = [];
  env.HM.workOrderForm = { open(options) { opened.push(options); return { close() {} }; } };
  const content = env.el('list-content');
  const cardEdit = findAll(env.el('list-cards').children[1], (n) => n.getAttribute('data-action') === 'edit-work-order')[0];
  const rowEdit = findAll(env.el('list-rows').children[0], (n) => n.getAttribute('data-action') === 'edit-work-order')[0];
  content.fire('click', { target: cardEdit });
  content.fire('click', { target: rowEdit });
  const icon = findAll(rowEdit, (n) => hasClass(n, 'material-symbols-outlined'))[0];
  content.fire('click', { target: icon });
  same(opened.length, 3, 'one open per click');
  ok(opened[0].mode === 'edit' && opened[0].workOrderId === 8 && opened[0].trigger === cardEdit, 'card Editar: mode, id 8 and the pressed button');
  ok(opened[1].mode === 'edit' && opened[1].workOrderId === 9 && opened[1].trigger === rowEdit, 'row Editar: id 9 and the pressed button');
  ok(opened[2].trigger === rowEdit, 'an icon click reaches the button');
  ok(typeof opened[0].onSaved === 'function' && typeof opened[0].onStale === 'function' && opened[0].initial === undefined, 'callbacks given, no initial values');
  same(env.calls.length, 1, 'opening the form calls no endpoint from the list');
  same(env.assigned, [], 'no navigation');
  clean(env, 'Editar');
});

test('without HM.workOrderForm an Editar click does nothing and does not throw; a malformed id never opens the form', async () => {
  const env = makeEnv({ script: [success(flagged())] });
  await flush();
  const content = env.el('list-content');
  const edit = actionButtons(env, 'edit-work-order')[0];
  ok(env.HM.workOrderForm === undefined, 'no form module in this harness');
  content.fire('click', { target: edit });
  const opened = [];
  env.HM.workOrderForm = { open(options) { opened.push(options); } };
  for (const bad of ['abc', '0', '-2', '1.5', '']) {
    edit.setAttribute('data-work-order-id', bad);
    content.fire('click', { target: edit });
  }
  edit.removeAttribute('data-work-order-id');
  content.fire('click', { target: edit });
  same(opened, [], 'nothing opened');
  same(env.calls.length, 1, 'no API call');
});

test('onStale reloads the list once without moving focus', async () => {
  const env = makeEnv({ script: [success(flagged()), success(flagged())] });
  await flush();
  let options = null;
  env.HM.workOrderForm = { open(o) { options = o; return { close() {} }; } };
  const edit = actionButtons(env, 'edit-work-order')[0];
  env.el('list-content').fire('click', { target: edit });
  env.focusLog.length = 0;
  options.onStale();
  await flush();
  same(env.calls.map((c) => c.endpoint), ['get-work-orders', 'get-work-orders'], 'one reload');
  same(env.focusLog.length, 0, 'focus is left to the dialog');
});

test('onSaved reloads and then focuses the same row\'s Editar button in the layout it was pressed in', async () => {
  const env = makeEnv({ script: [success(flagged()), success(flagged()), success(flagged())] });
  await flush();
  let options = null;
  env.HM.workOrderForm = { open(o) { options = o; return { close() {} }; } };
  const content = env.el('list-content');
  const rowEdit = findAll(env.el('list-rows').children[1], (n) => n.getAttribute('data-action') === 'edit-work-order')[0];
  content.fire('click', { target: rowEdit });
  options.onSaved({ id: 8 });
  await flush();
  same(env.calls.length, 2, 'the list reloaded');
  let focused = env.focusLog[env.focusLog.length - 1];
  ok(focused && focused !== rowEdit, 'the old trigger was rebuilt: a new element is focused');
  same(focused.getAttribute('data-action'), 'edit-work-order', 'an Editar button');
  same(focused.getAttribute('data-work-order-id'), '8', 'of the same order');
  ok(focused.closest('tr') !== null, 'in the table layout');
  const cardEdit = findAll(env.el('list-cards').children[2], (n) => n.getAttribute('data-action') === 'edit-work-order')[0];
  content.fire('click', { target: cardEdit });
  options.onSaved({ id: 7 });
  await flush();
  focused = env.focusLog[env.focusLog.length - 1];
  same(focused.getAttribute('data-work-order-id'), '7', 'second order');
  ok(focused.closest('li') !== null && focused.closest('tr') === null, 'in the cards layout');
});

test('reloadAfterSave returns a promise resolved after the load, also when queued behind a running load; it never rejects', async () => {
  const slow = deferred();
  const env = makeEnv({ script: [success(flagged()), slow, success({ work_orders: [] }), failure('NETWORK_ERROR', 0)] });
  await flush();
  env.HM.workOrders.load();
  let queued = false;
  const p = env.HM.workOrders.reloadAfterSave();
  ok(p && typeof p.then === 'function', 'a promise');
  p.then(() => { queued = true; });
  await flush();
  same(queued, false, 'not resolved while the first load runs');
  same(env.calls.length, 2, 'no concurrent request');
  slow.resolve(success(flagged()));
  await flush();
  await flush();
  same(env.calls.length, 3, 'the queued reload ran');
  same(queued, true, 'resolved after the queued reload finished');
  same(shown(env), EMPTY, 'the queued reload is what is shown');
  // Idle: resolves after its own load; a failing load still resolves.
  let done = false;
  env.HM.workOrders.reloadAfterSave().then(() => { done = true; });
  await flush();
  same(done, true, 'resolved after a failed load too');
  same(shown(env), ERROR, 'the failure is shown');
});

test('focusAction fallbacks: Ver when the order closed, retry when the list errors, Nuevo parte when the row is gone', async () => {
  const closedNow = flagged();
  closedNow.work_orders.find((w) => w.id === 8).status.is_closed = true;
  const env = makeEnv({ script: [success(flagged()), success(closedNow), failure('INTERNAL_ERROR', 500), success({ work_orders: [] })] });
  await flush();
  let options = null;
  env.HM.workOrderForm = { open(o) { options = o; return { close() {} }; } };
  const content = env.el('list-content');
  const cardEdit = () => findAll(env.el('list-cards').children[1], (n) => n.getAttribute('data-action') === 'edit-work-order')[0];
  content.fire('click', { target: cardEdit() });
  options.onSaved({ id: 8 });
  await flush();
  let focused = env.focusLog[env.focusLog.length - 1];
  same(focused.getAttribute('data-action'), 'view-work-order', 'closed now: the same row\'s Ver');
  same(focused.getAttribute('data-work-order-id'), '8', 'same order');
  // The list now errors: the old rows are hidden, so the retry button takes the focus.
  const open9 = findAll(env.el('list-cards').children[0], (n) => n.getAttribute('data-action') === 'edit-work-order')[0];
  content.fire('click', { target: open9 });
  options.onSaved({ id: 9 });
  await flush();
  same(shown(env), ERROR, 'error panel shown');
  ok(env.focusLog[env.focusLog.length - 1] === env.el('list-retry'), 'retry focused');
  env.el('list-retry').fire('click');
  await flush();
  const trigger = env.created.find((n) => n.tagName === 'BUTTON');
  env.HM.workOrders.focusAction('edit-work-order', 9, 'cards');
  focused = env.focusLog[env.focusLog.length - 1];
  same(focused.getAttribute('data-action'), 'new-manual', 'row gone: the first Nuevo parte button');
  ok(trigger !== undefined, 'fixture sanity');
});

test('no storage, cookie, console, direct fetch or other endpoint at any point', async () => {
  const env = makeEnv({ script: [failure('INTERNAL_ERROR', 500), success(clone())] });
  await flush();
  env.el('list-retry').fire('click');
  await flush();
  clean(env, 'whole flow');
  same(env.calls.map((c) => c.endpoint), ['get-work-orders', 'get-work-orders'], 'only the list endpoint');
  same(env.replaced, [], 'no navigation from work-orders.js');
});

test('without the list markup the script only exposes the pure helpers', () => {
  const env = makeEnv({ skipLoad: true });
  env.ctx.document.getElementById = () => null;
  env.run();
  for (const name of ['parse', 'view', 'formatDate', 'fullName']) {
    ok(typeof env.HM.workOrders[name] === 'function', name + ' exposed');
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
