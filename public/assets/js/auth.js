/* Session module shared by every page (feature ui-login; see ARCHITECTURE.md Frontend).
   Classic script, one global window.HM:
     HM.appUrl(path)            absolute URL from the app root (/ under php -S, /devexpertai/ under XAMPP)
     HM.auth.getSession()       the valid stored session or null
     HM.auth.saveSession(body)  stores a login 200 body; false if malformed or storage fails
     HM.auth.clearSession()
     HM.auth.redirectToLogin(reason)  reason 'expired' adds ?session=expired
     HM.auth.requireSession()   the session, or clears the key and redirects to login
     HM.auth.logout()           clears the session, best-effort POST api/logout (5 s), then login.html
                                (no expired notice); a second call returns the same Promise
     HM.api.post(endpoint, body, options)  Promise<{ok, status, data, error}>
   A <script> tag with the data-require-session attribute runs requireSession() at load and, on
   pageshow with event.persisted (back/forward cache), runs it again if the session is not valid.
   This is the only file that touches localStorage. The token goes only into the hm.session key
   and the Authorization header: never into a URL, the DOM, the console or an error message. */
(function () {
  'use strict';

  const SESSION_KEY = 'hm.session';
  const TOKEN_PATTERN = /^[0-9a-f]{64}$/;
  const EXPIRES_PATTERN = /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/;
  const ERROR_CODE_PATTERN = /^[A-Z][A-Z0-9_]*$/;
  const TIMEOUT_MS = 20000;
  const LOGOUT_TIMEOUT_MS = 5000;

  const script = document.currentScript;
  // auth.js lives at <root>/assets/js/auth.js, so the app root is two folders up.
  const appRoot = script && script.src
    ? new URL('../../', script.src).href
    : new URL('./', window.location.href).href;

  const HM = window.HM || (window.HM = {});

  function appUrl(path) {
    return new URL(String(path || ''), appRoot).href;
  }

  function isPlainObject(value) {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
  }

  // 'valid', 'expired' (well-formed but past expires_at) or 'malformed'.
  function classify(value) {
    if (!isPlainObject(value)) {
      return 'malformed';
    }
    const user = value.user;
    if (typeof value.token !== 'string' || !TOKEN_PATTERN.test(value.token)) {
      return 'malformed';
    }
    if (typeof value.expires_at !== 'string' || !EXPIRES_PATTERN.test(value.expires_at)) {
      return 'malformed';
    }
    const expiresMs = Date.parse(value.expires_at);
    if (Number.isNaN(expiresMs)) {
      return 'malformed';
    }
    if (!isPlainObject(user) || !Number.isInteger(user.id) || user.id < 1) {
      return 'malformed';
    }
    if (typeof user.first_name !== 'string' || typeof user.last_names !== 'string') {
      return 'malformed';
    }
    return expiresMs > Date.now() ? 'valid' : 'expired';
  }

  function normalize(value) {
    return {
      token: value.token,
      expires_at: value.expires_at,
      user: { id: value.user.id, first_name: value.user.first_name, last_names: value.user.last_names }
    };
  }

  function removeStored() {
    try {
      window.localStorage.removeItem(SESSION_KEY);
    } catch (e) {
      // Storage unavailable: nothing to remove.
    }
  }

  // {state: 'none' | 'malformed' | 'expired' | 'valid', session}
  function readStored() {
    let raw;
    try {
      raw = window.localStorage.getItem(SESSION_KEY);
    } catch (e) {
      return { state: 'none', session: null };
    }
    if (raw === null || raw === undefined) {
      return { state: 'none', session: null };
    }
    let parsed;
    try {
      parsed = JSON.parse(raw);
    } catch (e) {
      return { state: 'malformed', session: null };
    }
    const state = classify(parsed);
    return { state: state, session: state === 'valid' ? normalize(parsed) : null };
  }

  function getSession() {
    const stored = readStored();
    if (stored.state === 'malformed' || stored.state === 'expired') {
      removeStored();
    }
    return stored.session;
  }

  function saveSession(loginBody) {
    if (classify(loginBody) !== 'valid') {
      return false;
    }
    try {
      window.localStorage.setItem(SESSION_KEY, JSON.stringify(normalize(loginBody)));
    } catch (e) {
      removeStored();
      return false;
    }
    return true;
  }

  function clearSession() {
    removeStored();
  }

  function redirectToLogin(reason) {
    const target = appUrl('login.html') + (reason === 'expired' ? '?session=expired' : '');
    window.location.replace(target);
  }

  function requireSession() {
    const stored = readStored();
    if (stored.state === 'valid') {
      return stored.session;
    }
    removeStored();
    redirectToLogin(stored.state === 'expired' ? 'expired' : '');
    return null;
  }

  function failure(status, code) {
    return { ok: false, status: status, data: null, error: { code: code, message: '' } };
  }

  async function post(endpoint, body, options) {
    const opts = options || {};
    const useAuth = opts.auth !== false;
    const headers = { 'Content-Type': 'application/json' };

    if (useAuth) {
      const session = requireSession();
      if (session === null) {
        return failure(0, 'UNAUTHENTICATED');
      }
      headers.Authorization = 'Bearer ' + session.token;
    }

    const controller = new AbortController();
    const timer = setTimeout(function () { controller.abort(); }, TIMEOUT_MS);
    let result;
    try {
      let response;
      try {
        response = await window.fetch(appUrl('api/' + endpoint), {
          method: 'POST',
          headers: headers,
          body: JSON.stringify(body === undefined || body === null ? {} : body),
          cache: 'no-store',
          signal: controller.signal
        });
      } catch (e) {
        return failure(0, 'NETWORK_ERROR');
      }

      let data;
      try {
        data = JSON.parse(await response.text());
      } catch (e) {
        return failure(response.status, controller.signal.aborted ? 'NETWORK_ERROR' : 'BAD_RESPONSE');
      }

      if (response.status === 200 && isPlainObject(data) && !('error' in data)) {
        result = { ok: true, status: 200, data: data, error: null };
      } else if (response.status !== 200 && isPlainObject(data) && isPlainObject(data.error)
        && typeof data.error.code === 'string' && ERROR_CODE_PATTERN.test(data.error.code)) {
        const error = {
          code: data.error.code,
          message: typeof data.error.message === 'string' ? data.error.message : ''
        };
        if (isPlainObject(data.error.fields)) {
          error.fields = data.error.fields;
        }
        result = { ok: false, status: response.status, data: null, error: error };
      } else {
        result = failure(response.status, 'BAD_RESPONSE');
      }
    } finally {
      clearTimeout(timer);
    }

    // Branch on the error code, never on the HTTP status (login's own 401 is INVALID_CREDENTIALS).
    if (useAuth && !result.ok && result.error.code === 'UNAUTHENTICATED') {
      clearSession();
      redirectToLogin('expired');
    }
    return result;
  }

  let logoutPromise = null;

  // Local logout first (it cannot be blocked), then a best-effort revoke that swallows every
  // outcome, then always the login screen without an expired notice. Not HM.api.post: its 401
  // handling would send the user to login.html?session=expired.
  function logout() {
    if (logoutPromise !== null) {
      return logoutPromise;
    }
    const session = getSession();
    clearSession();
    logoutPromise = (async function () {
      const timer = { id: null };
      try {
        if (session !== null) {
          const controller = new AbortController();
          timer.id = setTimeout(function () { controller.abort(); }, LOGOUT_TIMEOUT_MS);
          await window.fetch(appUrl('api/logout'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + session.token },
            body: '{}',
            cache: 'no-store',
            signal: controller.signal
          });
        }
      } catch (e) {
        // Server unreachable, timeout or any error: the local session is already gone.
      } finally {
        if (timer.id !== null) {
          clearTimeout(timer.id);
        }
        redirectToLogin('');
      }
    })();
    return logoutPromise;
  }

  HM.appUrl = appUrl;
  HM.auth = {
    getSession: getSession,
    saveSession: saveSession,
    clearSession: clearSession,
    redirectToLogin: redirectToLogin,
    requireSession: requireSession,
    logout: logout
  };
  HM.api = { post: post };

  if (script && typeof script.hasAttribute === 'function' && script.hasAttribute('data-require-session')) {
    requireSession();
    // A page restored from the back/forward cache does not re-run the guard above.
    if (typeof window.addEventListener === 'function') {
      window.addEventListener('pageshow', function (event) {
        if (event && event.persisted && readStored().state !== 'valid') {
          requireSession();
        }
      });
    }
  }
})();
