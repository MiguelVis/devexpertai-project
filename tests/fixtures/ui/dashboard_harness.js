// Node harness for public/assets/js/dashboard.js (feature ui-dashboard).
// Usage: node tests/fixtures/ui/dashboard_harness.js <public dir>
// Node built-ins only (vm, fs, path, assert). Builds a fake DOM from the real index.html (every
// element after <body> with an id), loads auth.js and then dashboard.js into a vm context and
// stubs HM.api.post with scripted results. Fake elements throw on innerHTML / outerHTML /
// insertAdjacentHTML; document.cookie, storage, console and fetch are spied.
// Prints "OK <n>" and exits 0, or "FAIL <test>: <message>" and exits 1 on the first failure.
// All names, tokens and ids here are fake test values.
'use strict';

const vm = require('vm');
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const publicDir = process.argv[2];
if (!publicDir) {
  console.log('FAIL usage: node dashboard_harness.js <public dir>');
  process.exit(1);
}
const read = (rel) => fs.readFileSync(path.join(publicDir, rel), 'utf8');
const authSrc = read('assets/js/auth.js');
const dashSrc = read('assets/js/dashboard.js');
const PAGE = read('index.html');

const ROOT = 'http://127.0.0.1:8124/';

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

// The exact shape and order get-work-orders-summary documents.
const REAL = {
  by_status: [
    { code: 'PENDING', name: 'Pendiente', count: 4 },
    { code: 'ASSIGNED', name: 'Asignado', count: 0 },
    { code: 'SOLVING', name: 'En resolución', count: 2 },
    { code: 'SOLVED', name: 'Resuelto', count: 11 },
    { code: 'CANCELLED', name: 'Cancelado', count: 1 }
  ],
  open_by_priority: [
    { code: 'HIGH', name: 'Alta', count: 3 },
    { code: 'MEDIUM', name: 'Media', count: 0 },
    { code: 'LOW', name: 'Baja', count: 3 }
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
    appendChild(child) { el.children.push(child); return child; },
    removeChild(child) {
      const at = el.children.indexOf(child);
      if (at < 0) {
        throw new Error('removeChild: not a child');
      }
      el.children.splice(at, 1);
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
        fn.call(el, { type: type });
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

/**
 * options.script: array of results / deferreds / functions handed out by HM.api.post in order
 * (a plain result is wrapped in a resolved promise, a deferred's promise is returned, a function is
 * called and its return value used).
 */
function makeEnv(options) {
  const opts = options || {};
  const env = { calls: [], texts: [], cookieReads: 0, cookieWrites: 0, consoleCalls: 0, fetchCalls: 0, storageTouches: 0, replaced: [] };
  const ids = parseIds(PAGE);
  const els = new Map();
  for (const [id, t] of ids) {
    els.set(id, makeElement(env, t.tag, t.attrs));
  }
  const document = {
    currentScript: { src: ROOT + 'assets/js/auth.js', hasAttribute(name) { return name === 'data-require-session'; } },
    getElementById(id) { return els.get(id) || null; },
    createElement(tag) { return makeElement(env, tag, {}); },
    addEventListener() {},
    get cookie() { env.cookieReads++; return ''; },
    set cookie(value) { env.cookieWrites++; },
    write() { throw new Error('document.write used'); }
  };
  const ctx = {
    document: document,
    URL: URL,
    AbortController: AbortController,
    setTimeout: setTimeout,
    clearTimeout: clearTimeout,
    console: new Proxy({}, { get: () => () => { env.consoleCalls++; } }),
    location: { href: ROOT + 'index.html', search: '', replace(url) { env.replaced.push(String(url)); } },
    history: { replaceState() {} },
    fetch() { env.fetchCalls++; return Promise.reject(new Error('no fetch')); }
  };
  ctx.window = ctx;
  for (const name of ['localStorage', 'sessionStorage']) {
    Object.defineProperty(ctx, name, {
      configurable: true,
      get() { env.storageTouches++; return { getItem() { return null; }, setItem() {}, removeItem() {} }; }
    });
  }
  vm.createContext(ctx);
  // auth.js reads no storage at load: the guard only runs with data-require-session, which the
  // fake script has, so build the env first and zero the spy afterwards.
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
    vm.runInContext(dashSrc, ctx, { filename: 'dashboard.js' });
  }
  env.ctx = ctx;
  env.HM = ctx.HM;
  env.el = (id) => els.get(id);
  env.run = () => vm.runInContext(dashSrc, ctx, { filename: 'dashboard.js' });
  return env;
}

function shownState(env) {
  const loading = !env.el('dashboard-loading').hidden;
  const error = !env.el('dashboard-error').hidden;
  const tiles = !env.el('dashboard-tiles').hidden;
  return { loading: loading, error: error, tiles: tiles };
}

function tilesOf(env, listId) {
  return env.el(listId).children.map((li) => ({
    tag: li.tagName,
    code: li.getAttribute('data-code'),
    classes: li.classList.contains('hm-tile'),
    label: li.children[0].textContent,
    icon: li.children[1].textContent,
    iconHidden: li.children[1].getAttribute('aria-hidden'),
    iconClass: li.children[1].classList.contains('material-symbols-outlined'),
    count: li.children[2].textContent
  }));
}

function clean(env, label) {
  same(env.cookieWrites, 0, label + ': document.cookie written');
  same(env.cookieReads, 0, label + ': document.cookie read');
  same(env.consoleCalls, 0, label + ': console called');
  same(env.fetchCalls, 0, label + ': fetch called');
  same(env.storageTouches, 0, label + ': storage touched');
}

const tests = [];
function test(name, fn) { tests.push([name, fn]); }

test('the real page has the dashboard ids and starts in the loading state', () => {
  const ids = parseIds(PAGE);
  for (const id of ['dashboard-loading', 'dashboard-error', 'dashboard-retry', 'dashboard-tiles', 'tiles-status', 'tiles-priority']) {
    ok(ids.has(id), 'index.html lacks #' + id);
  }
  ok(!('hidden' in ids.get('dashboard-loading').attrs), 'loading must be visible by default');
  ok('hidden' in ids.get('dashboard-error').attrs, 'error panel must start hidden');
  ok('hidden' in ids.get('dashboard-tiles').attrs, 'tiles must start hidden');
});

test('parse accepts the documented shape and copies it in order', () => {
  const D = makeEnv({ skipLoad: true }).HM;
  ok(D.dashboard === undefined, 'dashboard.js not loaded yet');
  const env = makeEnv({ script: [new Promise(() => {})] });
  const parsed = env.HM.dashboard.parse(clone());
  same(parsed, {
    status: REAL.by_status,
    priority: REAL.open_by_priority
  }, 'parse of the real shape');
  const input = clone();
  const out = env.HM.dashboard.parse(input);
  out.status[0].count = 99;
  same(input.by_status[0].count, 4, 'parse must return copies');
});

test('parse table', () => {
  const env = makeEnv({ script: [new Promise(() => {})] });
  const parse = env.HM.dashboard.parse;
  const withStatus = (items) => ({ by_status: items, open_by_priority: [] });
  const item = { code: 'X', name: 'Equis', count: 1 };
  const bad = [
    ['null', null],
    ['string', 'x'],
    ['number', 7],
    ['empty object', {}],
    ['missing by_status', { open_by_priority: [] }],
    ['missing open_by_priority', { by_status: [] }],
    ['by_status not an array', { by_status: {}, open_by_priority: [] }],
    ['open_by_priority not an array', { by_status: [], open_by_priority: 'x' }],
    ['count as string', withStatus([{ code: 'X', name: 'Equis', count: '1' }])],
    ['count -1', withStatus([{ code: 'X', name: 'Equis', count: -1 }])],
    ['count 1.5', withStatus([{ code: 'X', name: 'Equis', count: 1.5 }])],
    ['count NaN', withStatus([{ code: 'X', name: 'Equis', count: NaN }])],
    ['count null', withStatus([{ code: 'X', name: 'Equis', count: null }])],
    ['null item', withStatus([null])],
    ['array item', withStatus([[1, 2]])],
    ['missing code', withStatus([{ name: 'Equis', count: 1 }])],
    ['missing name', withStatus([{ code: 'X', count: 1 }])],
    ['numeric code', withStatus([{ code: 1, name: 'Equis', count: 1 }])],
    ['numeric name', withStatus([{ code: 'X', name: 1, count: 1 }])],
    ['one bad among good', withStatus([item, { code: 'Y', name: 'Ye', count: 'x' }])]
  ];
  for (const [label, data] of bad) {
    same(parse(data), null, 'parse must reject: ' + label);
  }
  const extra = parse({ by_status: [{ code: 'X', name: 'Equis', count: 0, extra: true }], open_by_priority: [], more: 1 });
  same(extra, { status: [{ code: 'X', name: 'Equis', count: 0 }], priority: [] }, 'extra keys are ignored');
  same(parse({ by_status: [], open_by_priority: [] }), { status: [], priority: [] }, 'empty arrays are valid');
});

test('view table: code decides, never the status or the message', () => {
  const env = makeEnv({ script: [new Promise(() => {})] });
  const view = env.HM.dashboard.view;
  same(view(success(clone())), 'tiles', 'ok with the real shape');
  same(view(success({ by_status: [], open_by_priority: [] })), 'tiles', 'ok with empty groups');
  same(view(success({})), 'error', 'ok with a malformed body');
  same(view(success(null)), 'error', 'ok with no body');
  same(view({ ok: true, status: 200, data: { by_status: 1, open_by_priority: [] } }), 'error', 'ok with a non-list group');
  for (const code of ['NETWORK_ERROR', 'BAD_RESPONSE', 'INTERNAL_ERROR', 'INVALID_JSON', 'VALIDATION_ERROR', 'SOMETHING_NEW', '']) {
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

test('tileMeta: fixed map by code, neutral fallback, never fails', () => {
  const env = makeEnv({ script: [new Promise(() => {})] });
  const meta = env.HM.dashboard.tileMeta;
  for (const code of ['PENDING', 'ASSIGNED', 'SOLVING', 'SOLVED', 'CANCELLED', 'HIGH', 'MEDIUM', 'LOW']) {
    const m = meta(code);
    ok(typeof m.icon === 'string' && m.icon !== '' && m.icon !== 'label', code + ' has its own icon');
    same(m.tone, code, code + ' tone');
  }
  for (const unknown of ['NEW_STATUS', '', 'constructor', '__proto__', 'toString', null, undefined, 5]) {
    same(meta(unknown), { icon: 'label', tone: 'neutral' }, 'unknown code ' + String(unknown));
  }
});

test('loading is shown first, then the tiles equal the response in the given order', async () => {
  const d = deferred();
  const env = makeEnv({ script: [d] });
  same(shownState(env), { loading: true, error: false, tiles: false }, 'before the promise resolves');
  same(env.calls.length, 1, 'one request at load');
  same(env.calls[0].endpoint, 'get-work-orders-summary', 'endpoint');
  same(env.calls[0].body, {}, 'body');
  same(tilesOf(env, 'tiles-status'), [], 'no status tiles while loading');
  same(tilesOf(env, 'tiles-priority'), [], 'no priority tiles while loading');
  d.resolve(success(clone()));
  await flush();
  same(shownState(env), { loading: false, error: false, tiles: true }, 'after success');
  const status = tilesOf(env, 'tiles-status');
  const priority = tilesOf(env, 'tiles-priority');
  same(status.map((t) => t.code), ['PENDING', 'ASSIGNED', 'SOLVING', 'SOLVED', 'CANCELLED'], 'status codes in order');
  same(status.map((t) => t.label), ['Pendiente', 'Asignado', 'En resolución', 'Resuelto', 'Cancelado'], 'status names are the API names');
  same(status.map((t) => t.count), ['4', '0', '2', '11', '1'], 'status counts as text, 0 included');
  same(priority.map((t) => t.code), ['HIGH', 'MEDIUM', 'LOW'], 'priority codes in order');
  same(priority.map((t) => t.label), ['Alta', 'Media', 'Baja'], 'priority names');
  same(priority.map((t) => t.count), ['3', '0', '3'], 'priority counts');
  for (const t of status.concat(priority)) {
    same(t.tag, 'LI', t.code + ' tile element');
    ok(t.classes, t.code + ' has hm-tile');
    same(t.iconHidden, 'true', t.code + ' icon aria-hidden');
    ok(t.iconClass, t.code + ' icon class');
    ok(t.icon !== '', t.code + ' icon name');
  }
  clean(env, 'render');
});

test('a reversed or shuffled response keeps the order it was given, nothing is sorted or summed', async () => {
  const data = {
    by_status: [REAL.by_status[3], REAL.by_status[0], REAL.by_status[4], REAL.by_status[1]],
    open_by_priority: [REAL.open_by_priority[2], REAL.open_by_priority[0]]
  };
  const env = makeEnv({ script: [success(data)] });
  await flush();
  same(tilesOf(env, 'tiles-status').map((t) => t.code), ['SOLVED', 'PENDING', 'CANCELLED', 'ASSIGNED'], 'status order as given');
  same(tilesOf(env, 'tiles-priority').map((t) => t.code), ['LOW', 'HIGH'], 'priority order as given');
  same(env.el('tiles-status').children.length, 4, 'no tile the response lacks');
  same(env.el('tiles-priority').children.length, 2, 'no tile the response lacks (priority)');
  ok(!env.texts.includes('21'), 'no client-side total');
});

test('empty groups render no tiles and still show the tiles area', async () => {
  const env = makeEnv({ script: [success({ by_status: [], open_by_priority: [] })] });
  await flush();
  same(shownState(env), { loading: false, error: false, tiles: true }, 'empty groups');
  same(env.el('tiles-status').children.length, 0, 'no status tiles');
});

test('every failure shows the error panel with no server text; the copy is fixed', async () => {
  for (const code of ['NETWORK_ERROR', 'BAD_RESPONSE', 'INTERNAL_ERROR', 'INVALID_JSON', 'WHATEVER']) {
    const message = 'SECRET-SERVER-TEXT ' + code;
    const env = makeEnv({ script: [failure(code, 500, message)] });
    await flush();
    same(shownState(env), { loading: false, error: true, tiles: false }, 'error state for ' + code);
    ok(!env.texts.some((t) => t.includes(message) || t.includes(code)), 'server text or code reached the DOM for ' + code);
    clean(env, 'error ' + code);
  }
  const malformed = makeEnv({ script: [success({ by_status: [], open_by_priority: [{ code: 'X', name: 'Y', count: '1' }] })] });
  await flush();
  same(shownState(malformed), { loading: false, error: true, tiles: false }, 'malformed ok body is an error');
  same(malformed.el('tiles-status').children.length, 0, 'a malformed body renders no tile');
});

test('a rejected promise is the error state too', async () => {
  const d = deferred();
  const env = makeEnv({ script: [d] });
  d.reject(new Error('boom'));
  await flush();
  same(shownState(env), { loading: false, error: true, tiles: false }, 'rejected');
  ok(!env.texts.some((t) => t.includes('boom')), 'rejection text reached the DOM');
});

test('a post that throws synchronously is the error state', async () => {
  const env = makeEnv({ script: [() => { throw new Error('sync boom'); }] });
  await flush();
  same(shownState(env), { loading: false, error: true, tiles: false }, 'sync throw');
});

test('UNAUTHENTICATED keeps the loading state: no tiles, no error panel', async () => {
  const env = makeEnv({ script: [failure('UNAUTHENTICATED', 401)] });
  await flush();
  same(shownState(env), { loading: true, error: false, tiles: false }, 'redirect state');
  same(env.calls.length, 1, 'no extra request');
});

test('Reintentar returns to loading, repeats the call once per press and recovers', async () => {
  const second = deferred();
  const env = makeEnv({ script: [failure('NETWORK_ERROR', 0), second] });
  await flush();
  same(shownState(env), { loading: false, error: true, tiles: false }, 'failed first');
  const retry = env.el('dashboard-retry');
  retry.fire('click');
  same(shownState(env), { loading: true, error: false, tiles: false }, 'retry shows loading at once');
  same(env.calls.length, 2, 'one more request');
  same(env.calls[1].endpoint, 'get-work-orders-summary', 'retry endpoint');
  second.resolve(success(clone()));
  await flush();
  same(shownState(env), { loading: false, error: false, tiles: true }, 'success removes the panel');
  same(env.el('tiles-status').children.length, 5, 'tiles after recovery');
  same(env.calls.length, 2, 'no further request');
});

test('pressing Reintentar repeatedly while loading sends one request at a time', async () => {
  const second = deferred();
  const env = makeEnv({ script: [failure('NETWORK_ERROR', 0), second, success(clone())] });
  await flush();
  const retry = env.el('dashboard-retry');
  retry.fire('click');
  retry.fire('click');
  retry.fire('click');
  same(env.calls.length, 2, 'a second and third click while pending sends nothing');
  second.resolve(failure('BAD_RESPONSE', 200));
  await flush();
  same(shownState(env), { loading: false, error: true, tiles: false }, 'failed again');
  retry.fire('click');
  await flush();
  same(env.calls.length, 3, 'a press after settling sends one more');
  same(shownState(env), { loading: false, error: false, tiles: true }, 'recovered');
});

test('a second load replaces the tiles instead of appending', async () => {
  const next = clone();
  next.by_status[0].count = 9;
  const env = makeEnv({ script: [success(clone()), success(next)] });
  await flush();
  env.HM.dashboard.load();
  await flush();
  same(env.el('tiles-status').children.length, 5, 'still five status tiles');
  same(env.el('tiles-priority').children.length, 3, 'still three priority tiles');
  same(tilesOf(env, 'tiles-status')[0].count, '9', 'fresh count');
});

test('API text appears only as text: markup in a name is never parsed', async () => {
  const evil = '<img src=x onerror=alert(1)>';
  const data = { by_status: [{ code: 'PENDING', name: evil, count: 1 }], open_by_priority: [{ code: 'HIGH', name: '"><script>x</script>', count: 2 }] };
  const env = makeEnv({ script: [success(data)] });
  await flush();
  const tile = tilesOf(env, 'tiles-status')[0];
  same(tile.label, evil, 'name kept verbatim as text');
  same(env.el('tiles-status').children[0].children.length, 3, 'no element created from the name');
  same(tilesOf(env, 'tiles-priority')[0].label, '"><script>x</script>', 'second name verbatim');
});

test('an unknown code gets the neutral tile and its name, never the code as text', async () => {
  const data = { by_status: [{ code: 'ON_HOLD', name: 'En espera', count: 5 }], open_by_priority: [] };
  const env = makeEnv({ script: [success(data)] });
  await flush();
  const tile = tilesOf(env, 'tiles-status')[0];
  same(tile.icon, 'label', 'neutral icon');
  same(tile.label, 'En espera', 'API name shown');
  same(tile.count, '5', 'count');
  ok(!env.texts.includes('ON_HOLD'), 'the code was shown as text');
});

test('no storage, cookie, console, direct fetch or other endpoint at any point', async () => {
  const env = makeEnv({ script: [failure('INTERNAL_ERROR', 500), success(clone())] });
  await flush();
  env.el('dashboard-retry').fire('click');
  await flush();
  clean(env, 'whole flow');
  same(env.calls.map((c) => c.endpoint), ['get-work-orders-summary', 'get-work-orders-summary'], 'only the summary endpoint');
  same(env.replaced, [], 'no navigation from dashboard.js');
});

test('without the dashboard markup the script only exposes the pure helpers', () => {
  // A page with no #dashboard-tiles: re-run the script against an env whose element is gone.
  const env = makeEnv({ skipLoad: true });
  const document = env.ctx.document;
  document.getElementById = () => null;
  env.run();
  ok(typeof env.HM.dashboard.parse === 'function', 'parse exposed');
  ok(typeof env.HM.dashboard.view === 'function', 'view exposed');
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
