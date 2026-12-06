/* Login screen (feature ui-login). Needs auth.js loaded first.
   HM.login.validate(username, password) and HM.login.outcome(result) are pure (no DOM), so the
   node harness can test them; the DOM wiring runs only when the page has #login-form.
   Error copy is fixed client text chosen by error.code, never the server message. */
(function () {
  'use strict';

  const HM = window.HM;

  const COPY = {
    required: 'Campo obligatorio',
    invalidCredentials: 'Usuario o contraseña incorrectos.',
    validation: 'Revisa los campos marcados.',
    usernameRequired: 'El usuario es obligatorio.',
    passwordRequired: 'La contraseña es obligatoria.',
    generic: 'No se pudo iniciar sesión. Inténtalo de nuevo.',
    expired: 'Tu sesión ha caducado. Vuelve a iniciar sesión.',
    submit: 'Iniciar sesión',
    submitting: 'Iniciando sesión…',
    showPassword: 'Mostrar contraseña',
    hidePassword: 'Ocultar contraseña'
  };

  // Client checks before any request: {fields, focus}; fields is empty when both are filled.
  function validate(username, password) {
    const fields = {};
    if (typeof username !== 'string' || username.trim() === '') {
      fields.username = COPY.required;
    }
    if (typeof password !== 'string' || password === '') {
      fields.password = COPY.required;
    }
    return { fields: fields, focus: fields.username ? 'username' : (fields.password ? 'password' : null) };
  }

  // Maps an HM.api.post result to {success, panel, fields, focus}; panel is {kind, text} or null.
  function outcome(result) {
    if (result && result.ok === true) {
      return { success: true, panel: null, fields: {}, focus: null };
    }
    const code = result && result.error && typeof result.error.code === 'string' ? result.error.code : '';
    if (code === 'INVALID_CREDENTIALS') {
      return { success: false, panel: { kind: 'danger', text: COPY.invalidCredentials }, fields: {}, focus: 'password' };
    }
    if (code === 'VALIDATION_ERROR') {
      const received = result.error.fields;
      const fields = {};
      if (received && typeof received === 'object') {
        if (Object.prototype.hasOwnProperty.call(received, 'username')) {
          fields.username = COPY.usernameRequired;
        }
        if (Object.prototype.hasOwnProperty.call(received, 'password')) {
          fields.password = COPY.passwordRequired;
        }
      }
      return {
        success: false,
        panel: { kind: 'danger', text: COPY.validation },
        fields: fields,
        focus: fields.username ? 'username' : (fields.password ? 'password' : null)
      };
    }
    return { success: false, panel: { kind: 'danger', text: COPY.generic }, fields: {}, focus: null };
  }

  HM.login = { validate: validate, outcome: outcome, copy: COPY };

  const form = document.getElementById('login-form');
  if (!form) {
    return;
  }

  // Already signed in: go straight home.
  if (HM.auth.getSession() !== null) {
    window.location.replace(HM.appUrl('index.html'));
    return;
  }

  const inputs = {
    username: document.getElementById('username'),
    password: document.getElementById('password')
  };
  const fieldErrors = {
    username: document.getElementById('username-error'),
    password: document.getElementById('password-error')
  };
  const errorPanel = document.getElementById('login-error');
  const errorText = document.getElementById('login-error-text');
  const infoPanel = document.getElementById('login-info');
  const infoText = document.getElementById('login-info-text');
  const submitButton = document.getElementById('login-submit');
  const submitText = document.getElementById('login-submit-text');
  const toggleButton = document.getElementById('toggle-password');
  const toggleIcon = document.getElementById('toggle-password-icon');
  let busy = false;

  function setFieldError(name, text) {
    const input = inputs[name];
    const message = fieldErrors[name];
    if (text) {
      message.textContent = text;
      message.hidden = false;
      input.setAttribute('aria-invalid', 'true');
      input.setAttribute('aria-describedby', message.id);
    } else {
      message.textContent = '';
      message.hidden = true;
      input.removeAttribute('aria-invalid');
      input.removeAttribute('aria-describedby');
    }
  }

  function showFields(fields) {
    setFieldError('username', fields.username || '');
    setFieldError('password', fields.password || '');
  }

  function showError(text) {
    errorText.textContent = text || '';
    errorPanel.hidden = !text;
  }

  function hideInfo() {
    infoText.textContent = '';
    infoPanel.hidden = true;
  }

  function setBusy(value) {
    busy = value;
    submitButton.disabled = value;
    submitText.textContent = value ? COPY.submitting : COPY.submit;
  }

  function focusField(name) {
    if (name && inputs[name]) {
      inputs[name].focus();
    }
  }

  // Expired-session notice, then drop the query so a reload does not repeat it.
  if (new URLSearchParams(window.location.search).get('session') === 'expired') {
    infoText.textContent = COPY.expired;
    infoPanel.hidden = false;
    if (window.history && typeof window.history.replaceState === 'function') {
      window.history.replaceState(null, '', HM.appUrl('login.html'));
    }
  }

  toggleButton.addEventListener('click', function () {
    const show = inputs.password.type === 'password';
    inputs.password.type = show ? 'text' : 'password';
    toggleButton.setAttribute('aria-pressed', show ? 'true' : 'false');
    toggleButton.setAttribute('aria-label', show ? COPY.hidePassword : COPY.showPassword);
    toggleIcon.textContent = show ? 'visibility_off' : 'visibility';
  });

  form.addEventListener('submit', async function (event) {
    event.preventDefault();
    if (busy) {
      return;
    }
    const username = inputs.username.value;
    const password = inputs.password.value;

    hideInfo();
    showError('');
    const check = validate(username, password);
    showFields(check.fields);
    if (check.focus !== null) {
      focusField(check.focus);
      return;
    }

    setBusy(true);
    let result;
    try {
      result = await HM.api.post('login', { username: username.trim(), password: password }, { auth: false });
    } catch (e) {
      result = { ok: false, status: 0, data: null, error: { code: 'NETWORK_ERROR', message: '' } };
    }

    let view = outcome(result);
    if (view.success) {
      if (HM.auth.saveSession(result.data)) {
        window.location.replace(HM.appUrl('index.html'));
        return; // stay busy while the browser navigates
      }
      view = outcome({ ok: false, status: 200, data: null, error: { code: 'BAD_RESPONSE', message: '' } });
    }

    setBusy(false);
    showError(view.panel ? view.panel.text : '');
    showFields(view.fields);
    focusField(view.focus);
  });
})();
