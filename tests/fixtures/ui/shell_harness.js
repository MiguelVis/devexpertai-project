// Node harness for public/assets/js/shell.js (feature ui-app-shell).
// Usage: node tests/fixtures/ui/shell_harness.js <public dir>
// Node built-ins only (vm, fs, path, assert). Builds a fake DOM from the real index.html /
// work-orders.html (every element after <body> with an id or a data-* attribute, in document
// order), loads auth.js then shell.js into a vm context and drives the menu with fake events.
// Fake elements throw on innerHTML / outerHTML / insertAdjacentHTML; document.cookie, storage,
// console, fetch and HM.api.post are spied.
// Prints "OK <n>" and exits 0, or "FAIL <test>: <message>" and exits 1 on the first failure.
// All tokens here are fake test values.
'use strict';

const vm = require('vm');
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const publicDir = process.argv[2];
if (!publicDir) {
  console.log('FAIL usage: node shell_harness.js <public dir>');
  process.exit(1);
}
const read = (rel) => fs.readFileSync(path.join(publicDir, rel), 'utf8');
const authSrc = read('assets/js/auth.js');
const shellSrc = read('assets/js/shell.js');
const PAGES = { 'index.html': read('index.html'), 'work-orders.html': read('work-orders.html') };

const ROOT = 'http://127.0.0.1:8123/';
const TOKEN = 'cd'.repeat(32);
const FUTURE = '2099-01-01T08:00:00Z';
const PAST = '2000-01-01T08:00:00Z';
const USER = { id: 7, first_name: 'Juan', last_names: 'García Solo' };
const GOOD = { token: TOKEN, expires_at: FUTURE, user: USER };

const plain = (value) => JSON.parse(JSON.stringify(value));
const json = (value) => JSON.stringify(value);

let assertions = 0;
function ok(condition, message) {
  assertions++;
  assert.ok(condition, message);
}
function same(actual, expected, message) {
  assertions++;
  assert.deepStrictEqual(plain(actual), plain(expected), message);
}

/** @return {{body: object, elements: object[]}} attributes of the tags after <body> */
function parsePage(html) {
  const bodyAt = html.search(/<body[\s>]/);
  if (bodyAt < 0) {
    throw new Error('no <body>');
  }
  const tags = [];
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
    tags.push({ tag: match[1], attrs: attrs });
  }
  const body = tags.shift();
  const elements = tags.filter((t) => 'id' in t.attrs || Object.keys(t.attrs).some((k) => k.startsWith('data-')));
  return { body: body, elements: elements };
}

function makeElement(env, tag, attrs) {
  const map = new Map(Object.entries(attrs));
  const classes = new Set((attrs.class || '').split(/\s+/).filter(Boolean));
  const listeners = {};
  let text = '';
  const el = {
    tagName: tag.toUpperCase(),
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
    focus() { env.focused = el; },
    get textContent() { return text; },
    set textContent(value) { text = String(value); },
    get innerHTML() { throw new Error('innerHTML read'); },
    set innerHTML(value) { throw new Error('innerHTML written'); },
    get outerHTML() { throw new Error('outerHTML read'); },
    set outerHTML(value) { throw new Error('outerHTML written'); },
    insertAdjacentHTML() { throw new Error('insertAdjacentHTML used'); },
    listenerCount(type) { return (listeners[type] || []).length; },
    fire(type, event) {
      for (const fn of (listeners[type] || []).slice()) {
        fn.call(el, event || { type: type });
      }
    }
  };
  return el;
}

/**
 * options: page ('index.html' | 'work-orders.html' | 'none'), stored (raw hm.session value),
 * mutate(elements) before shell.js runs, stubSession (replace HM.auth.getSession after auth.js
 * and spy on storage while shell.js runs).
 */
function makeEnv(options) {
  const opts = options || {};
  const env = {
    focused: null, replaced: [], cookieReads: 0, cookieWrites: 0, consoleCalls: 0,
    fetchCalls: 0, apiCalls: 0, storageTouches: 0, docListeners: {}
  };
  const store = new Map();
  if (opts.stored !== undefined) {
    store.set('hm.session', opts.stored);
  }
  const storage = {
    getItem(key) { return store.has(key) ? store.get(key) : null; },
    setItem(key, value) { store.set(key, String(value)); },
    removeItem(key) { store.delete(key); }
  };

  const parsed = opts.page === 'none'
    ? { body: { tag: 'body', attrs: {} }, elements: [] }
    : parsePage(PAGES[opts.page || 'index.html']);
  const body = makeElement(env, 'body', parsed.body.attrs);
  const elements = parsed.elements.map((t) => makeElement(env, t.tag, t.attrs));
  const byId = (id) => elements.find((e) => e.getAttribute('id') === id) || null;

  const authScript = {
    src: ROOT + 'assets/js/auth.js',
    hasAttribute(name) { return name === 'data-require-session'; }
  };
  const document = {
    currentScript: authScript,
    body: body,
    getElementById(id) { return byId(id); },
    querySelectorAll(selector) {
      const m = /^\[([a-z-]+)(?:="([^"]*)")?\]$/.exec(selector);
      if (!m) {
        throw new Error('unsupported selector ' + selector);
      }
      return elements.filter((e) => (m[2] === undefined ? e.hasAttribute(m[1]) : e.getAttribute(m[1]) === m[2]));
    },
    addEventListener(type, fn) { (env.docListeners[type] || (env.docListeners[type] = [])).push(fn); },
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
    localStorage: storage,
    location: { href: ROOT + (opts.page || 'index.html'), search: '', replace(url) { env.replaced.push(String(url)); } },
    history: { replaceState() {} },
    fetch() { env.fetchCalls++; return Promise.reject(new Error('no fetch')); }
  };
  ctx.window = ctx;
  vm.createContext(ctx);
  vm.runInContext(authSrc, ctx, { filename: 'auth.js' });
  document.currentScript = null;

  const realPost = ctx.HM.api.post;
  ctx.HM.api.post = function () { env.apiCalls++; return realPost.apply(this, arguments); };
  if (opts.stubSession !== undefined) {
    const session = opts.stubSession;
    ctx.HM.auth.getSession = () => session;
    for (const name of ['localStorage', 'sessionStorage']) {
      Object.defineProperty(ctx, name, {
        configurable: true,
        get() { env.storageTouches++; return storage; }
      });
    }
  }
  if (opts.mutate) {
    opts.mutate(elements, byId);
  }
  vm.runInContext(shellSrc, ctx, { filename: 'shell.js' });

  env.ctx = ctx;
  env.HM = ctx.HM;
  env.document = document;
  env.elements = elements;
  env.byId = byId;
  env.all = (attr) => elements.filter((e) => e.hasAttribute(attr));
  env.key = (key) => {
    for (const fn of (env.docListeners.keydown || []).slice()) {
      fn({ type: 'keydown', key: key });
    }
  };
  env.closeButton = () => env.all('data-shell-close').find((e) => e.tagName === 'BUTTON');
  return env;
}

function clean(env, label) {
  same(env.cookieWrites, 0, label + ': document.cookie written');
  same(env.cookieReads, 0, label + ': document.cookie read');
  same(env.consoleCalls, 0, label + ': console called');
  same(env.fetchCalls, 0, label + ': fetch called');
  same(env.apiCalls, 0, label + ': HM.api.post called');
}

function isClosed(env, label) {
  ok(!env.byId('hm-sidebar').classList.contains('hm-open'), label + ': sidebar open');
  ok(!env.byId('hm-overlay').classList.contains('hm-open'), label + ': overlay open');
  same(env.byId('hm-menu-toggle').getAttribute('aria-expanded'), 'false', label + ': aria-expanded');
}

function isOpen(env, label) {
  ok(env.byId('hm-sidebar').classList.contains('hm-open'), label + ': sidebar closed');
  ok(env.byId('hm-overlay').classList.contains('hm-open'), label + ': overlay closed');
  same(env.byId('hm-menu-toggle').getAttribute('aria-expanded'), 'true', label + ': aria-expanded');
}

const tests = [];
function test(name, fn) { tests.push([name, fn]); }

test('fullName and initials table', () => {
  const S = makeEnv({ page: 'none' }).HM.shell;
  const rows = [
    [['Juan', 'García Solo'], 'Juan García Solo', 'JG'],
    [['  Juan  ', '  García Solo '], 'Juan García Solo', 'JG'],
    [['Juan', ''], 'Juan', 'J'],
    [['Juan', '   '], 'Juan', 'J'],
    [['', 'García Solo'], 'García Solo', 'G'],
    [['', ''], '', '?'],
    [['  ', ' '], '', '?'],
    [['Ángel', 'Ñúñez'], 'Ángel Ñúñez', 'ÁÑ'],
    [['ana maría', 'lópez'], 'ana maría lópez', 'AL'],
    [['Juan', null], 'Juan', 'J'],
    [[undefined, 'García'], 'García', 'G'],
    [[42, {}], '', '?'],
    [['𝒜lba', 'Ruiz'], '𝒜lba Ruiz', '𝒜R']
  ];
  for (const [args, name, letters] of rows) {
    same(S.fullName(args[0], args[1]), name, 'fullName ' + json(args));
    same(S.initials(args[0], args[1]), letters, 'initials ' + json(args));
  }
});

test('user name and initials fill every target with textContent, from the session', () => {
  for (const page of Object.keys(PAGES)) {
    const env = makeEnv({ page: page, stored: json(GOOD) });
    same(env.replaced, [], page + ': redirected');
    const names = env.all('data-shell-name');
    const initials = env.all('data-shell-initials');
    same(names.length, 2, page + ': name targets');
    same(initials.length, 2, page + ': initials targets');
    for (const el of names) { same(el.textContent, 'Juan García Solo', page + ': name'); }
    for (const el of initials) { same(el.textContent, 'JG', page + ': initials'); }
    clean(env, page);
  }
  const html = makeEnv({ stored: json({ ...GOOD, user: { id: 2, first_name: '<b>Eva</b>', last_names: '<i>x</i>' } }) });
  same(html.all('data-shell-name')[0].textContent, '<b>Eva</b> <i>x</i>', 'markup stays literal text');
});

test('aria-current marks only the item named by body[data-page]', () => {
  const index = makeEnv({ page: 'index.html', stored: json(GOOD) });
  same(index.document.body.getAttribute('data-page'), 'dashboard');
  const navs = (env) => env.all('data-nav').map((e) => [e.getAttribute('data-nav'), e.getAttribute('aria-current')]);
  same(navs(index), [['dashboard', 'page'], ['work-orders', null]], 'index.html');
  const list = makeEnv({ page: 'work-orders.html', stored: json(GOOD) });
  same(navs(list), [['dashboard', null], ['work-orders', 'page']], 'work-orders.html');
  const stale = makeEnv({
    page: 'work-orders.html',
    stored: json(GOOD),
    mutate(elements) { elements.find((e) => e.getAttribute('data-nav') === 'dashboard').setAttribute('aria-current', 'page'); }
  });
  same(navs(stale), [['dashboard', null], ['work-orders', 'page']], 'stale aria-current removed');
  const unknown = makeEnv({ stored: json(GOOD), mutate() {} });
  unknown.document.body.setAttribute('data-page', 'other');
  unknown.HM.shell.init(unknown.document);
  same(navs(unknown), [['dashboard', null], ['work-orders', null]], 'unknown data-page');
});

test('menu opens and closes with the toggle, close button, overlay and Escape', () => {
  const env = makeEnv({ stored: json(GOOD) });
  const toggle = env.byId('hm-menu-toggle');
  const overlay = env.byId('hm-overlay');
  const closeButton = env.closeButton();
  ok(closeButton && closeButton.getAttribute('aria-label') === 'Cerrar menú', 'close button found');
  isClosed(env, 'initial');
  same(env.focused, null, 'initial focus');

  toggle.fire('click');
  isOpen(env, 'toggle opens');
  ok(env.focused === closeButton, 'focus moves to the close button');
  closeButton.fire('click');
  isClosed(env, 'close button closes');
  ok(env.focused === toggle, 'focus back on the toggle (close button)');

  toggle.fire('click');
  isOpen(env, 'reopen');
  overlay.fire('click');
  isClosed(env, 'overlay closes');
  ok(env.focused === toggle, 'focus back on the toggle (overlay)');

  toggle.fire('click');
  env.key('Enter');
  isOpen(env, 'other keys keep it open');
  env.key('Escape');
  isClosed(env, 'Escape closes');
  ok(env.focused === toggle, 'focus back on the toggle (Escape)');

  env.focused = null;
  env.key('Escape');
  isClosed(env, 'Escape while closed');
  same(env.focused, null, 'Escape while closed moves no focus');

  toggle.fire('click');
  toggle.fire('click');
  isClosed(env, 'toggle closes when open');
  ok(env.focused === toggle, 'focus on the toggle after toggling closed');
  same(env.docListeners.keydown.length, 1, 'one keydown listener');
  clean(env, 'menu');
});

test('init returns controls that drive the same state', () => {
  const env = makeEnv({ stored: json(GOOD) });
  const controls = env.HM.shell.init(env.document);
  same(Object.keys(controls).sort(), ['close', 'isOpen', 'open']);
  same(controls.isOpen(), false);
  controls.open();
  same(controls.isOpen(), true);
  isOpen(env, 'controls.open');
  controls.close();
  isClosed(env, 'controls.close');
});

test('no session: no wiring, no throw, guard redirects', () => {
  for (const [label, stored] of [['none', undefined], ['expired', json({ ...GOOD, expires_at: PAST })], ['malformed', '{oops']]) {
    const env = makeEnv({ stored: stored });
    same(env.replaced.length, 1, label + ': guard redirect');
    for (const el of env.all('data-shell-name').concat(env.all('data-shell-initials'))) {
      same(el.textContent, '', label + ': text filled');
    }
    same(env.byId('hm-menu-toggle').listenerCount('click'), 0, label + ': toggle wired');
    same(env.closeButton().listenerCount('click'), 0, label + ': close wired');
    ok(env.docListeners.keydown === undefined, label + ': keydown wired');
    same(env.all('data-nav').filter((e) => e.hasAttribute('aria-current')).length, 0, label + ': aria-current set');
    same(env.HM.shell.init(env.document), null, label + ': init result');
    clean(env, label);
  }
});

test('no #hm-sidebar: shell.js loads, wires nothing and init returns null', () => {
  const env = makeEnv({ page: 'none', stored: json(GOOD) });
  ok(env.HM.shell && typeof env.HM.shell.init === 'function', 'HM.shell missing');
  ok(env.docListeners.keydown === undefined, 'keydown wired');
  same(env.HM.shell.init(env.document), null, 'init result');
  const partial = makeEnv({ stored: json(GOOD), mutate(elements, byId) { byId('hm-sidebar').setAttribute('id', 'other'); } });
  same(partial.all('data-shell-name')[0].textContent, '', 'filled without the sidebar');
  same(partial.byId('hm-menu-toggle').listenerCount('click'), 0, 'wired without the sidebar');
  clean(env, 'no sidebar');
});

test('shell.js touches no storage, cookie, console, fetch or API', () => {
  const env = makeEnv({ stored: json(GOOD), stubSession: plain(GOOD) });
  same(env.replaced, [], 'guard passed');
  // Sanity check of the spy itself.
  const before = env.storageTouches;
  vm.runInContext('void localStorage; void window.sessionStorage;', env.ctx);
  same(env.storageTouches - before, 2, 'storage spy works');
  env.storageTouches = 0;
  same(env.all('data-shell-name')[0].textContent, 'Juan García Solo', 'stub session used');
  env.byId('hm-menu-toggle').fire('click');
  env.key('Escape');
  env.HM.shell.init(env.document);
  same(env.storageTouches, 0, 'shell.js touched storage');
  clean(env, 'spies');
});

test('the logout item calls HM.auth.logout once per press, prevents default and leaves the menu alone', () => {
  for (const page of Object.keys(PAGES)) {
    const env = makeEnv({ page: page, stored: json(GOOD) });
    const items = env.elements.filter((e) => e.getAttribute('data-action') === 'logout');
    same(items.length, 1, page + ': logout items');
    same(items[0].tagName, 'BUTTON', page + ': logout element');
    same(items[0].listenerCount('click'), 1, page + ': one click listener');
    let calls = 0;
    env.HM.auth.logout = () => { calls++; return Promise.resolve(); };
    env.byId('hm-menu-toggle').fire('click');
    isOpen(env, page + ': open before logout');
    let prevented = 0;
    items[0].fire('click', { type: 'click', preventDefault() { prevented++; } });
    same(calls, 1, page + ': logout calls');
    same(prevented, 1, page + ': preventDefault');
    isOpen(env, page + ': menu untouched by logout');
    clean(env, page + ' logout');
  }
});

test('no session: the logout item is not wired', () => {
  const env = makeEnv({ stored: undefined });
  const item = env.elements.find((e) => e.getAttribute('data-action') === 'logout');
  same(item.listenerCount('click'), 0, 'not wired');
});


(async () => {
  for (const [name, fn] of tests) {
    try {
      await fn();
    } catch (e) {
      console.log('FAIL ' + name + ': ' + String(e && e.message ? e.message : e).replace(/\s+/g, ' ').slice(0, 400));
      process.exit(1);
    }
  }
  console.log('OK ' + assertions);
})();
