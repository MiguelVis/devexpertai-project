// Node harness for public/assets/js/auth.js and login.js (feature ui-login).
// Usage: node tests/fixtures/ui/auth_harness.js <public dir>
// Node built-ins only (vm, fs, path, assert). Loads the scripts into a vm context with stubbed
// window, document.currentScript, localStorage, location, history, fetch and console, and a
// document.cookie spy (no flow may write a cookie; checked per env and once for the whole run).
// Prints "OK <n>" and exits 0, or "FAIL <test>: <message>" and exits 1 on the first failure.
// All tokens here are fake test values.
'use strict';

const vm = require('vm');
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const publicDir = process.argv[2];
if (!publicDir) {
  console.log('FAIL usage: node auth_harness.js <public dir>');
  process.exit(1);
}
const authSrc = fs.readFileSync(path.join(publicDir, 'assets', 'js', 'auth.js'), 'utf8');
const loginSrc = fs.readFileSync(path.join(publicDir, 'assets', 'js', 'login.js'), 'utf8');

const ROOT = 'http://127.0.0.1:8122/';
const XAMPP_ROOT = 'http://localhost/devexpertai/';
const TOKEN = 'ab'.repeat(32);
const FUTURE = '2099-01-01T08:00:00Z';
const PAST = '2000-01-01T08:00:00Z';
const USER = { id: 1, first_name: 'Juan', last_names: 'García Solo' };
const GOOD = { token: TOKEN, expires_at: FUTURE, user: USER };

const plain = (value) => JSON.parse(JSON.stringify(value));
const json = (value) => JSON.stringify(value);

let assertions = 0;
let cookieWritesTotal = 0;
function ok(condition, message) {
  assertions++;
  assert.ok(condition, message);
}
function same(actual, expected, message) {
  assertions++;
  assert.deepStrictEqual(plain(actual), plain(expected), message);
}

function response(status, text) {
  return { status: status, text: async () => text };
}

function makeEnv(options) {
  const opts = options || {};
  const root = opts.root || ROOT;
  const store = new Map();
  if (opts.stored !== undefined) {
    store.set('hm.session', opts.stored);
  }
  const env = { replaced: [], fetchCalls: [], consoleCalls: 0, store: store, historyCalls: [], cookieWrites: 0, winListeners: {} };
  const deny = () => { if (opts.storageThrows) { throw new Error('storage denied'); } };
  const localStorage = {
    getItem(key) { deny(); return store.has(key) ? store.get(key) : null; },
    setItem(key, value) { deny(); store.set(key, String(value)); },
    removeItem(key) { deny(); store.delete(key); }
  };
  const script = {
    src: root + 'assets/js/auth.js',
    hasAttribute(name) { return opts.requireSession === true && name === 'data-require-session'; }
  };
  const document = {
    currentScript: script,
    getElementById() { return null; },
    get cookie() { return ''; },
    set cookie(value) { env.cookieWrites++; cookieWritesTotal++; }
  };
  const consoleSpy = new Proxy({}, { get: () => () => { env.consoleCalls++; } });
  const ctx = {
    document: document,
    URL: URL,
    URLSearchParams: URLSearchParams,
    AbortController: AbortController,
    setTimeout: opts.setTimeout || setTimeout,
    clearTimeout: clearTimeout,
    console: consoleSpy,
    localStorage: localStorage,
    location: {
      href: root + 'index.html',
      search: '',
      replace(url) { env.replaced.push(String(url)); }
    },
    history: { replaceState(state, title, url) { env.historyCalls.push(String(url)); } },
    addEventListener(type, fn) { (env.winListeners[type] || (env.winListeners[type] = [])).push(fn); },
    fetch(url, init) {
      env.fetchCalls.push({ url: String(url), init: init });
      return opts.fetch ? opts.fetch(url, init) : Promise.reject(new Error('no fetch stub'));
    }
  };
  ctx.window = ctx;
  vm.createContext(ctx);
  vm.runInContext(authSrc, ctx, { filename: 'auth.js' });
  document.currentScript = null;
  vm.runInContext(loginSrc, ctx, { filename: 'login.js' });
  env.HM = ctx.HM;
  env.stored = () => (store.has('hm.session') ? store.get('hm.session') : null);
  return env;
}

function noTokenLeak(env, label) {
  for (const url of env.replaced.concat(env.fetchCalls.map((c) => c.url), env.historyCalls)) {
    ok(!url.includes(TOKEN), label + ': token found in a URL');
  }
  ok(env.consoleCalls === 0, label + ': console was called');
  ok(env.cookieWrites === 0, label + ': document.cookie was written');
}

const MALFORMED = {
  'not JSON': '{oops',
  'JSON null': 'null',
  'JSON list': json([GOOD]),
  'uppercase token': json({ ...GOOD, token: 'AB'.repeat(32) }),
  'short token': json({ ...GOOD, token: 'ab'.repeat(31) }),
  'token not string': json({ ...GOOD, token: 1 }),
  'expires_at offset form': json({ ...GOOD, expires_at: '2099-01-01T08:00:00+00:00' }),
  'expires_at date only': json({ ...GOOD, expires_at: '2099-01-01' }),
  'expires_at impossible date': json({ ...GOOD, expires_at: '2099-13-45T99:99:99Z' }),
  'user missing': json({ token: TOKEN, expires_at: FUTURE }),
  'user id 0': json({ ...GOOD, user: { ...USER, id: 0 } }),
  'user id string': json({ ...GOOD, user: { ...USER, id: '1' } }),
  'user id float': json({ ...GOOD, user: { ...USER, id: 1.5 } }),
  'first_name missing': json({ ...GOOD, user: { id: 1, last_names: 'x' } }),
  'last_names null': json({ ...GOOD, user: { ...USER, last_names: null } })
};

const tests = [];
function test(name, fn) { tests.push([name, fn]); }

test('appUrl resolves from the app root in both serving modes', () => {
  const dev = makeEnv();
  same(dev.HM.appUrl('login.html'), ROOT + 'login.html');
  same(dev.HM.appUrl('api/login'), ROOT + 'api/login');
  const xampp = makeEnv({ root: XAMPP_ROOT });
  same(xampp.HM.appUrl('login.html'), XAMPP_ROOT + 'login.html');
  same(xampp.HM.appUrl('index.html'), XAMPP_ROOT + 'index.html');
  noTokenLeak(dev, 'appUrl');
});

test('guard: no stored session redirects to login without notice', () => {
  const env = makeEnv({ requireSession: true });
  same(env.replaced, [ROOT + 'login.html']);
  same(env.stored(), null);
});

test('guard: malformed stored sessions redirect without notice and are removed', () => {
  for (const [label, raw] of Object.entries(MALFORMED)) {
    const env = makeEnv({ requireSession: true, stored: raw });
    same(env.replaced, [ROOT + 'login.html'], label);
    same(env.stored(), null, label + ' kept');
  }
});

test('guard: an expired session redirects with session=expired and is removed', () => {
  const env = makeEnv({ requireSession: true, stored: json({ ...GOOD, expires_at: PAST }) });
  same(env.replaced, [ROOT + 'login.html?session=expired']);
  same(env.stored(), null);
  const xampp = makeEnv({ root: XAMPP_ROOT, requireSession: true, stored: json({ ...GOOD, expires_at: PAST }) });
  same(xampp.replaced, [XAMPP_ROOT + 'login.html?session=expired']);
  noTokenLeak(env, 'expired guard');
});

test('guard: a valid session stays on the page; no attribute means no guard', () => {
  const env = makeEnv({ requireSession: true, stored: json(GOOD) });
  same(env.replaced, []);
  same(env.stored(), json(GOOD));
  same(env.HM.auth.requireSession(), GOOD);
  const unguarded = makeEnv();
  same(unguarded.replaced, []);
  const xampp = makeEnv({ root: XAMPP_ROOT, requireSession: true });
  same(xampp.replaced, [XAMPP_ROOT + 'login.html']);
});

test('getSession returns the valid session, removes invalid ones, survives storage errors', () => {
  same(makeEnv({ stored: json({ ...GOOD, extra: 1 }) }).HM.auth.getSession(), GOOD);
  const expired = makeEnv({ stored: json({ ...GOOD, expires_at: PAST }) });
  same(expired.HM.auth.getSession(), null);
  same(expired.stored(), null);
  const malformed = makeEnv({ stored: '{oops' });
  same(malformed.HM.auth.getSession(), null);
  same(malformed.stored(), null);
  same(makeEnv().HM.auth.getSession(), null);
  same(makeEnv({ storageThrows: true }).HM.auth.getSession(), null);
  const denied = makeEnv({ storageThrows: true, requireSession: true });
  same(denied.replaced, [ROOT + 'login.html']);
});

test('saveSession stores only a valid login body', () => {
  const env = makeEnv();
  same(env.HM.auth.saveSession({ ...GOOD, extra: 'x' }), true);
  same(JSON.parse(env.stored()), GOOD);
  for (const [label, raw] of Object.entries(MALFORMED)) {
    let body;
    try { body = JSON.parse(raw); } catch (e) { body = raw; }
    const fresh = makeEnv();
    same(fresh.HM.auth.saveSession(body), false, label);
    same(fresh.stored(), null, label + ' stored');
  }
  const expired = makeEnv();
  same(expired.HM.auth.saveSession({ ...GOOD, expires_at: PAST }), false);
  same(expired.stored(), null);
  same(makeEnv().HM.auth.saveSession(undefined), false);
  same(makeEnv({ storageThrows: true }).HM.auth.saveSession(GOOD), false);
  env.HM.auth.clearSession();
  same(env.stored(), null);
});

test('redirectToLogin adds the notice only for expired', () => {
  const env = makeEnv();
  env.HM.auth.redirectToLogin();
  env.HM.auth.redirectToLogin('other');
  env.HM.auth.redirectToLogin('expired');
  same(env.replaced, [ROOT + 'login.html', ROOT + 'login.html', ROOT + 'login.html?session=expired']);
});

test('api.post sends POST JSON with the Bearer token to api/<endpoint>', async () => {
  const env = makeEnv({ stored: json(GOOD), fetch: async () => response(200, '{"users":[]}') });
  const result = await env.HM.api.post('get-users');
  same(result, { ok: true, status: 200, data: { users: [] }, error: null });
  same(env.fetchCalls.length, 1);
  const call = env.fetchCalls[0];
  same(call.url, ROOT + 'api/get-users');
  same(call.init.method, 'POST');
  same(call.init.cache, 'no-store');
  same(call.init.body, '{}');
  same(call.init.headers['Content-Type'], 'application/json');
  same(call.init.headers.Authorization, 'Bearer ' + TOKEN);
  ok(call.init.signal && typeof call.init.signal.aborted === 'boolean', 'no abort signal');
  await env.HM.api.post('get-level-2-typologies', { level1_typology_id: 2 });
  same(env.fetchCalls[1].init.body, '{"level1_typology_id":2}');
  const xampp = makeEnv({ root: XAMPP_ROOT, stored: json(GOOD), fetch: async () => response(200, '{}') });
  await xampp.HM.api.post('get-users', null);
  same(xampp.fetchCalls[0].url, XAMPP_ROOT + 'api/get-users');
  same(xampp.fetchCalls[0].init.body, '{}');
  noTokenLeak(env, 'post');
});

test('api.post: UNAUTHENTICATED clears the session and redirects to the expired login', async () => {
  const body = '{"error":{"code":"UNAUTHENTICATED","message":"Tu sesión no es válida o ha caducado."}}';
  const env = makeEnv({ stored: json(GOOD), fetch: async () => response(401, body) });
  const result = await env.HM.api.post('get-users');
  same(result.ok, false);
  same(result.error.code, 'UNAUTHENTICATED');
  same(env.stored(), null);
  same(env.replaced, [ROOT + 'login.html?session=expired']);
  noTokenLeak(env, 'unauthenticated');
});

// ui-app-shell gap tests: the redirect depends on error.code only, never on the HTTP status.
test('api.post: a 401 with another code keeps the session; UNAUTHENTICATED with 403/500 still expires it', async () => {
  for (const code of ['FORBIDDEN', 'INVALID_CREDENTIALS']) {
    const body = json({ error: { code: code, message: 'x' } });
    const env = makeEnv({ stored: json(GOOD), fetch: async () => response(401, body) });
    const result = await env.HM.api.post('get-users');
    same(result.ok, false, code);
    same(result.status, 401, code);
    same(result.error.code, code, code);
    same(env.replaced, [], code + ' redirected');
    same(env.stored(), json(GOOD), code + ' session cleared');
    noTokenLeak(env, '401 ' + code);
  }
  for (const status of [403, 500]) {
    const body = '{"error":{"code":"UNAUTHENTICATED","message":"x"}}';
    const env = makeEnv({ stored: json(GOOD), fetch: async () => response(status, body) });
    const result = await env.HM.api.post('get-users');
    same(result.error.code, 'UNAUTHENTICATED', String(status));
    same(env.stored(), null, status + ' session kept');
    same(env.replaced, [ROOT + 'login.html?session=expired'], status + ' redirect');
    noTokenLeak(env, status + ' UNAUTHENTICATED');
  }
});

test('api.post with auth:false sends no token and never redirects', async () => {
  const body = '{"error":{"code":"INVALID_CREDENTIALS","message":"Usuario o contraseña incorrectos."}}';
  const env = makeEnv({ stored: json(GOOD), fetch: async () => response(401, body) });
  const result = await env.HM.api.post('login', { username: 'jgarcia', password: 'x' }, { auth: false });
  same(result.error.code, 'INVALID_CREDENTIALS');
  same(result.status, 401);
  ok(!('Authorization' in env.fetchCalls[0].init.headers), 'Authorization sent with auth:false');
  same(env.fetchCalls[0].url, ROOT + 'api/login');
  same(env.replaced, []);
  same(env.stored(), json(GOOD));
  const unauth = makeEnv({ fetch: async () => response(401, '{"error":{"code":"UNAUTHENTICATED","message":"x"}}') });
  await unauth.HM.api.post('login', {}, { auth: false });
  same(unauth.replaced, []);
});

test('api.post with auth and no session redirects without sending', async () => {
  const env = makeEnv({ fetch: async () => response(200, '{}') });
  const result = await env.HM.api.post('get-users');
  same(result.ok, false);
  same(env.fetchCalls.length, 0);
  same(env.replaced, [ROOT + 'login.html']);
  const expired = makeEnv({ stored: json({ ...GOOD, expires_at: PAST }), fetch: async () => response(200, '{}') });
  await expired.HM.api.post('get-users');
  same(expired.fetchCalls.length, 0);
  same(expired.replaced, [ROOT + 'login.html?session=expired']);
});

test('api.post passes API errors through with their fields', async () => {
  const body = '{"error":{"code":"VALIDATION_ERROR","message":"Revisa los campos marcados.","fields":{"username":"El usuario es obligatorio."}}}';
  const env = makeEnv({ fetch: async () => response(422, body) });
  const result = await env.HM.api.post('login', {}, { auth: false });
  same(result, { ok: false, status: 422, data: null, error: { code: 'VALIDATION_ERROR', message: 'Revisa los campos marcados.', fields: { username: 'El usuario es obligatorio.' } } });
  const invalid = makeEnv({ fetch: async () => response(400, '{"error":{"code":"INVALID_JSON","message":"x"}}') });
  same((await invalid.HM.api.post('login', [1], { auth: false })).error.code, 'INVALID_JSON');
});

test('api.post: network failures, aborts and unexpected bodies get synthetic codes', async () => {
  const rejected = makeEnv({ fetch: async () => { throw new TypeError('Failed to fetch'); } });
  same((await rejected.HM.api.post('login', {}, { auth: false })).error.code, 'NETWORK_ERROR');

  const aborted = makeEnv({
    setTimeout: (fn) => { fn(); return 0; },
    fetch: async (url, init) => {
      if (init.signal.aborted) { throw new Error('AbortError'); }
      return response(200, '{}');
    }
  });
  same((await aborted.HM.api.post('login', {}, { auth: false })).error.code, 'NETWORK_ERROR');

  const cases = [
    [200, '<html>oops</html>'],
    [500, '<br />Fatal error'],
    [200, '[1]'],
    [200, '"text"'],
    [200, '{"error":{"code":"X","message":"y"}}'],
    [404, '{"foo":1}'],
    [500, '{"error":{"message":"no code"}}'],
    [500, '{"error":{"code":"lower","message":"x"}}'],
    [502, '']
  ];
  for (const [status, text] of cases) {
    const env = makeEnv({ fetch: async () => response(status, text) });
    const result = await env.HM.api.post('login', {}, { auth: false });
    same(result.ok, false, status + ' ' + text);
    same(result.error.code, 'BAD_RESPONSE', status + ' ' + text);
    same(result.error.message, '', status + ' ' + text);
  }
});

test('login.validate: blank username and empty password are required', () => {
  const HM = makeEnv().HM;
  same(HM.login.validate('', ''), { fields: { username: 'Campo obligatorio', password: 'Campo obligatorio' }, focus: 'username' });
  same(HM.login.validate('   ', 'x'), { fields: { username: 'Campo obligatorio' }, focus: 'username' });
  same(HM.login.validate('jgarcia', ''), { fields: { password: 'Campo obligatorio' }, focus: 'password' });
  same(HM.login.validate('jgarcia', ' '), { fields: {}, focus: null });
});

test('login.outcome maps every row of the copy table by error.code', () => {
  const HM = makeEnv().HM;
  const generic = 'No se pudo iniciar sesión. Inténtalo de nuevo.';
  same(HM.login.outcome({ ok: true, status: 200, data: GOOD, error: null }), { success: true, panel: null, fields: {}, focus: null });
  same(HM.login.outcome({ ok: false, status: 401, error: { code: 'INVALID_CREDENTIALS', message: 'SERVER TEXT' } }),
    { success: false, panel: { kind: 'danger', text: 'Usuario o contraseña incorrectos.' }, fields: {}, focus: 'password' });
  same(HM.login.outcome({ ok: false, status: 422, error: { code: 'VALIDATION_ERROR', message: 'SERVER TEXT', fields: { username: 'a', password: 'b' } } }),
    { success: false, panel: { kind: 'danger', text: 'Revisa los campos marcados.' }, fields: { username: 'El usuario es obligatorio.', password: 'La contraseña es obligatoria.' }, focus: 'username' });
  same(HM.login.outcome({ ok: false, status: 422, error: { code: 'VALIDATION_ERROR', message: '', fields: { password: 'b' } } }),
    { success: false, panel: { kind: 'danger', text: 'Revisa los campos marcados.' }, fields: { password: 'La contraseña es obligatoria.' }, focus: 'password' });
  same(HM.login.outcome({ ok: false, status: 422, error: { code: 'VALIDATION_ERROR', message: '' } }).fields, {});
  for (const code of ['INVALID_JSON', 'METHOD_NOT_ALLOWED', 'NOT_FOUND', 'INTERNAL_ERROR', 'UNAUTHENTICATED', 'SOMETHING_NEW', 'NETWORK_ERROR', 'BAD_RESPONSE']) {
    same(HM.login.outcome({ ok: false, status: 401, error: { code: code, message: 'SERVER TEXT' } }),
      { success: false, panel: { kind: 'danger', text: generic }, fields: {}, focus: null }, code);
  }
  // The HTTP status never decides: a 401 with VALIDATION_ERROR is still the validation row.
  same(HM.login.outcome({ ok: false, status: 401, error: { code: 'VALIDATION_ERROR', message: '' } }).panel.text, 'Revisa los campos marcados.');
  same(HM.login.outcome(undefined).panel.text, generic);
});

const LOGIN = ROOT + 'login.html';

test('logout: clears the session before one bearer POST to api/logout, then replaces to login.html', async () => {
  let seenAtFetch = 'unset';
  let env = null;
  env = makeEnv({
    stored: json(GOOD),
    fetch: () => { seenAtFetch = env.stored(); return Promise.resolve(response(200, '{"logged_out":true}')); }
  });
  const pending = env.HM.auth.logout();
  same(env.replaced, [], 'no redirect before the request settles');
  await pending;
  same(env.fetchCalls.length, 1, 'one request');
  const call = env.fetchCalls[0];
  same(call.url, ROOT + 'api/logout');
  same(call.init.method, 'POST');
  same(call.init.headers.Authorization, 'Bearer ' + TOKEN);
  same(call.init.headers['Content-Type'], 'application/json');
  same(call.init.body, '{}');
  same(call.init.cache, 'no-store');
  same(seenAtFetch, null, 'session already removed when the request starts');
  same(env.stored(), null);
  same(env.replaced, [LOGIN], 'redirect to login.html with no query');
  noTokenLeak(env, 'logout');
});

test('logout: rejected fetch, 401, 500 and bad bodies still clear and redirect without a notice', async () => {
  const outcomes = {
    'network error': () => Promise.reject(new Error('down')),
    '401 UNAUTHENTICATED': () => Promise.resolve(response(401, json({ error: { code: 'UNAUTHENTICATED', message: 'x' } }))),
    '500': () => Promise.resolve(response(500, '{"error":{"code":"INTERNAL_ERROR","message":"x"}}')),
    'not JSON': () => Promise.resolve(response(200, '<html>')),
    'synchronous throw': () => { throw new Error('boom'); }
  };
  for (const [label, fetch] of Object.entries(outcomes)) {
    const env = makeEnv({ stored: json(GOOD), fetch: fetch });
    await env.HM.auth.logout();
    same(env.fetchCalls.length, 1, label + ': request');
    same(env.stored(), null, label + ': stored');
    same(env.replaced, [LOGIN], label + ': redirect');
    noTokenLeak(env, label);
  }
});

test('logout: a hung request is aborted after 5000 ms and the user still lands on login', async () => {
  const delays = [];
  const env = makeEnv({
    stored: json(GOOD),
    setTimeout: (fn, ms) => { delays.push(ms); return setTimeout(fn, 1); },
    fetch: (url, init) => new Promise((resolve, reject) => {
      init.signal.addEventListener('abort', () => reject(new Error('aborted')));
    })
  });
  await env.HM.auth.logout();
  same(delays, [5000], 'timeout delay');
  same(env.stored(), null);
  same(env.replaced, [LOGIN]);
});

test('logout: a second press while one is in flight sends nothing and shares the promise', async () => {
  let release = null;
  const env = makeEnv({
    stored: json(GOOD),
    fetch: () => new Promise((resolve) => { release = () => resolve(response(200, '{}')); })
  });
  const first = env.HM.auth.logout();
  const second = env.HM.auth.logout();
  ok(first === second, 'same promise');
  same(env.fetchCalls.length, 1, 'one request while pending');
  same(env.replaced, [], 'no redirect while pending');
  release();
  await first;
  await env.HM.auth.logout();
  same(env.fetchCalls.length, 1, 'still one request afterwards');
  same(env.replaced, [LOGIN], 'one redirect');
});

test('logout: without a session (none, expired, malformed) it only redirects', async () => {
  for (const stored of [undefined, json({ ...GOOD, expires_at: PAST }), '{oops']) {
    const env = makeEnv({ stored: stored, fetch: () => Promise.resolve(response(200, '{}')) });
    await env.HM.auth.logout();
    same(env.fetchCalls.length, 0, 'no request');
    same(env.stored(), null);
    same(env.replaced, [LOGIN], 'redirect without notice');
  }
});

test('logout: redirects even when storage throws', async () => {
  const env = makeEnv({ stored: json(GOOD), storageThrows: true, fetch: () => Promise.resolve(response(200, '{}')) });
  await env.HM.auth.logout();
  same(env.replaced, [LOGIN]);
});

test('pageshow guard: only on guarded pages, only when persisted and the session is not valid', () => {
  const plainPage = makeEnv({ stored: json(GOOD) });
  ok(plainPage.winListeners.pageshow === undefined, 'nothing registered without data-require-session');

  const env = makeEnv({ requireSession: true, stored: json(GOOD) });
  same(env.winListeners.pageshow.length, 1, 'one pageshow listener');
  same(env.replaced, [], 'valid session at load');
  const fire = (event) => env.winListeners.pageshow.forEach((fn) => fn(event));
  fire({ persisted: true });
  same(env.replaced, [], 'persisted with a valid session does nothing');
  env.store.delete('hm.session');
  fire({ persisted: false });
  same(env.replaced, [], 'not persisted does nothing');
  fire({ persisted: true });
  same(env.replaced, [LOGIN], 'persisted without a session goes to login.html, no notice');
  env.store.set('hm.session', json({ ...GOOD, expires_at: PAST }));
  fire({ persisted: true });
  same(env.replaced, [LOGIN, LOGIN + '?session=expired'], 'persisted with an expired session keeps the expired notice');
  same(env.stored(), null);
  noTokenLeak(env, 'pageshow');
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
  if (cookieWritesTotal !== 0) {
    console.log('FAIL document.cookie: written ' + cookieWritesTotal + ' time(s) during the run');
    process.exit(1);
  }
  assertions++;
  console.log('OK ' + assertions);
})();
