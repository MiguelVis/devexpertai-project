/* AI Prefill dialog (feature ui-ai-prefill). Needs auth.js loaded first; opens HM.workOrderForm.
   The floating AI button ([data-action="new-ai"]) opens a small w3-modal built with createElement /
   textContent on first use: one description field, Cancelar and Enviar. Enviar posts
   get-work-order-inference { description } through HM.api.post; while it runs the dialog is locked and
   Enviar reads "Analizando…". When the request settles the dialog closes and the work order form opens in
   create mode with the description and the fields the AI determined; everything the AI did not determine
   stays empty. Any failure other than an expired session opens the form with only the description, and
   nothing about the failure is shown. UNAUTHENTICATED leaves the dialog locked while HM.api.post sends
   the page to the login page. The server's text is never shown; only error.code decides.

     HM.aiPrefill.open({ trigger: HTMLElement, onSaved: function (workOrder) {} }) -> { close() } | null
       (null when the dialog is already open). The pure helpers are exposed for the node harness. */
(function () {
  'use strict';

  const HM = window.HM;

  const MAX_BYTES = 65535;

  const copy = {
    title: 'Nuevo parte con IA',
    label: 'Descripción del parte',
    hint: 'Describe el problema y la ubicación.',
    send: 'Enviar',
    analysing: 'Analizando…',
    cancel: 'Cancelar',
    close: 'Cerrar',
    required: 'Campo obligatorio',
    tooLong: 'La descripción es demasiado larga.',
    discardTitle: '¿Descartar los cambios?',
    keepEditing: 'Seguir editando',
    discard: 'Descartar'
  };

  // ---------- pure helpers ----------

  function isObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
  }

  function utf8Length(text) {
    if (typeof TextEncoder === 'function') {
      return new TextEncoder().encode(text).length;
    }
    let bytes = 0;
    for (let i = 0; i < text.length; i++) {
      const c = text.charCodeAt(i);
      if (c < 0x80) {
        bytes += 1;
      } else if (c < 0x800) {
        bytes += 2;
      } else if (c >= 0xd800 && c <= 0xdbff && i + 1 < text.length && text.charCodeAt(i + 1) >= 0xdc00 && text.charCodeAt(i + 1) <= 0xdfff) {
        bytes += 4;
        i++;
      } else {
        bytes += 3; // BMP character or a lone surrogate (encoded as U+FFFD)
      }
    }
    return bytes;
  }

  // { ok, message }: blank after trim is required; more than 65535 UTF-8 bytes is too long.
  function validate(text) {
    const value = typeof text === 'string' ? text : '';
    if (value.trim() === '') {
      return { ok: false, message: copy.required };
    }
    if (utf8Length(value) > MAX_BYTES) {
      return { ok: false, message: copy.tooLong };
    }
    return { ok: true, message: '' };
  }

  // kind: 'prefill' (200 with a prefill object), 'redirect' (HM.api.post is leaving for the login page) or
  // 'none' (every other result). Branches on error.code only: never on the HTTP status or the server text.
  function outcome(result) {
    if (result && result.ok === true && isObject(result.data) && isObject(result.data.prefill)) {
      return { kind: 'prefill', prefill: result.data.prefill };
    }
    if (result && result.ok !== true && isObject(result.error) && result.error.code === 'UNAUTHENTICATED') {
      return { kind: 'redirect' };
    }
    return { kind: 'none' };
  }

  function idOf(item) {
    return isObject(item) && Number.isInteger(item.id) && item.id >= 1 ? item.id : null;
  }

  // The initial option of the work order form: the description as typed plus only the well-formed items of
  // the prefill object (ids >= 1, a string priority code); everything else is left out.
  function toInitial(description, prefill) {
    const initial = { description: description };
    const data = isObject(prefill) ? prefill : {};
    const keys = [
      ['location', 'location_id'],
      ['level1_typology', 'level1_typology_id'],
      ['level2_typology', 'level2_typology_id'],
      ['level3_typology', 'level3_typology_id'],
      ['assignee', 'assignee_user_id']
    ];
    for (let i = 0; i < keys.length; i++) {
      const id = idOf(data[keys[i][0]]);
      if (id !== null) {
        initial[keys[i][1]] = id;
      }
    }
    if (isObject(data.priority) && typeof data.priority.code === 'string' && data.priority.code !== '') {
      initial.priority = data.priority.code;
    }
    return initial;
  }

  HM.aiPrefill = {
    open: open,
    validate: validate,
    outcome: outcome,
    toInitial: toInitial,
    copy: copy
  };

  // ---------- DOM ----------

  const doc = document;
  let current = null;

  function el(tag, className, text) {
    const node = doc.createElement(tag);
    if (className) {
      const names = className.split(' ');
      for (let i = 0; i < names.length; i++) {
        node.classList.add(names[i]);
      }
    }
    if (text !== undefined) {
      node.textContent = text;
    }
    return node;
  }

  function icon(name) {
    const span = el('span', 'material-symbols-outlined', name);
    span.setAttribute('aria-hidden', 'true');
    return span;
  }

  function button(className, label, iconName) {
    const node = el('button', className);
    node.setAttribute('type', 'button');
    if (iconName) {
      node.icon = icon(iconName);
      node.appendChild(node.icon);
    }
    const text = el('span', null, label);
    node.appendChild(text);
    node.label = text;
    return node;
  }

  function focusNode(node) {
    if (node && typeof node.focus === 'function') {
      node.focus();
    }
  }

  function call(endpoint, body) {
    let pending;
    try {
      pending = HM.api.post(endpoint, body);
    } catch (e) {
      pending = Promise.reject(e);
    }
    return Promise.resolve(pending).then(
      function (result) {
        return result;
      },
      function () {
        return { ok: false, data: null, error: { code: 'BAD_RESPONSE' } };
      }
    );
  }

  // Runs when the form saved the work order: refresh whatever the page shows, then the caller's callback.
  function afterSave(onSaved) {
    return function (workOrder) {
      if (HM.workOrders && typeof HM.workOrders.reloadAfterSave === 'function') {
        HM.workOrders.reloadAfterSave();
      } else if (HM.dashboard && typeof HM.dashboard.load === 'function') {
        HM.dashboard.load();
      }
      if (onSaved) {
        onSaved(workOrder);
      }
    };
  }

  function open(options) {
    if (current) {
      return null;
    }
    const opts = isObject(options) ? options : {};
    const trigger = opts.trigger || null;
    const onSaved = typeof opts.onSaved === 'function' ? opts.onSaved : null;

    const st = { busy: false, closed: false, confirm: null };

    const modal = el('div', 'w3-modal hm-wof-modal hm-aip-modal');
    const dialog = el('div', 'w3-modal-content w3-card-4 hm-wof-dialog hm-aip-dialog');
    dialog.setAttribute('role', 'dialog');
    dialog.setAttribute('aria-modal', 'true');
    dialog.setAttribute('aria-labelledby', 'hm-aip-title');
    dialog.setAttribute('tabindex', '-1');

    const header = el('div', 'hm-wof-header');
    header.appendChild(icon('auto_awesome'));
    const title = el('h2', 'hm-wof-title', copy.title);
    title.setAttribute('id', 'hm-aip-title');
    header.appendChild(title);
    const closeButton = el('button', 'hm-wof-close');
    closeButton.setAttribute('type', 'button');
    closeButton.setAttribute('aria-label', copy.close);
    closeButton.appendChild(icon('close'));
    header.appendChild(closeButton);

    const body = el('div', 'hm-wof-body');
    const wrap = el('div', 'hm-field');
    const label = el('label', 'hm-label', copy.label);
    label.setAttribute('for', 'hm-aip-description');
    const star = el('span', 'hm-required', ' *');
    star.setAttribute('aria-hidden', 'true');
    label.appendChild(star);
    const hint = el('p', 'hm-aip-hint', copy.hint);
    hint.setAttribute('id', 'hm-aip-hint');
    const description = el('textarea', 'w3-input w3-border hm-input hm-aip-description');
    description.setAttribute('id', 'hm-aip-description');
    description.setAttribute('rows', '5');
    description.setAttribute('aria-required', 'true');
    description.setAttribute('aria-describedby', 'hm-aip-hint');
    const error = el('span', 'hm-field-error');
    error.setAttribute('id', 'hm-aip-description-error');
    error.hidden = true;
    wrap.appendChild(label);
    wrap.appendChild(hint);
    wrap.appendChild(description);
    wrap.appendChild(error);
    body.appendChild(wrap);

    const footer = el('div', 'hm-wof-footer');
    const cancelButton = button('w3-button w3-white w3-border w3-round hm-aip-cancel', copy.cancel);
    const sendButton = button('hm-button-primary hm-aip-send', copy.send, 'auto_awesome');
    const spinner = el('span', 'hm-spinner');
    spinner.setAttribute('aria-hidden', 'true');
    spinner.hidden = true;
    sendButton.appendChild(spinner);
    footer.appendChild(cancelButton);
    footer.appendChild(sendButton);

    dialog.appendChild(header);
    dialog.appendChild(body);
    dialog.appendChild(footer);
    modal.appendChild(dialog);

    // ----- field error -----
    function showError(text) {
      error.textContent = text;
      error.hidden = false;
      description.setAttribute('aria-invalid', 'true');
      description.setAttribute('aria-describedby', 'hm-aip-description-error');
    }

    function clearError() {
      error.textContent = '';
      error.hidden = true;
      description.removeAttribute('aria-invalid');
      description.setAttribute('aria-describedby', 'hm-aip-hint');
    }

    description.addEventListener('input', clearError);

    // ----- closing -----
    function removeConfirm() {
      if (st.confirm) {
        if (st.confirm.parentNode === doc.body) {
          doc.body.removeChild(st.confirm);
        }
        st.confirm = null;
      }
    }

    // Removes the dialog; returnFocus is false when the work order form takes over.
    function dispose(returnFocus) {
      if (st.closed) {
        return;
      }
      st.closed = true;
      removeConfirm();
      if (modal.parentNode === doc.body) {
        doc.body.removeChild(modal);
      }
      current = null;
      if (returnFocus) {
        focusNode(trigger);
      }
    }

    function askDiscard() {
      if (st.confirm) {
        return;
      }
      const before = doc.activeElement;
      const box = el('div', 'w3-modal hm-wof-modal hm-wof-confirm-modal hm-aip-confirm-modal');
      const content = el('div', 'w3-modal-content w3-card-4 hm-wof-confirm');
      content.setAttribute('role', 'alertdialog');
      content.setAttribute('aria-modal', 'true');
      content.setAttribute('aria-labelledby', 'hm-aip-confirm-title');
      const text = el('p', 'hm-wof-confirm-title', copy.discardTitle);
      text.setAttribute('id', 'hm-aip-confirm-title');
      const actions = el('div', 'hm-wof-confirm-actions');
      const keep = button('w3-button w3-white w3-border w3-round hm-aip-keep', copy.keepEditing);
      const drop = button('w3-button w3-round hm-wof-discard hm-aip-discard', copy.discard);
      actions.appendChild(keep);
      actions.appendChild(drop);
      content.appendChild(text);
      content.appendChild(actions);
      box.appendChild(content);
      function back() {
        removeConfirm();
        focusNode(before && before !== doc.body ? before : description);
      }
      keep.addEventListener('click', back);
      drop.addEventListener('click', function () {
        dispose(true);
      });
      box.addEventListener('keydown', function (event) {
        if (event && event.key === 'Escape') {
          back();
        }
      });
      st.confirm = box;
      doc.body.appendChild(box);
      box.style.display = 'block';
      focusNode(keep);
    }

    function requestClose() {
      if (st.busy || st.closed || st.confirm) {
        return;
      }
      if (description.value !== '') {
        askDiscard();
      } else {
        dispose(true);
      }
    }

    closeButton.addEventListener('click', requestClose);
    cancelButton.addEventListener('click', requestClose);
    modal.addEventListener('keydown', function (event) {
      if (event && event.key === 'Escape') {
        requestClose();
      }
    });
    modal.addEventListener('click', function (event) {
      if (event && event.target === modal) {
        requestClose();
      }
    });

    // ----- sending -----
    function setBusy(on) {
      st.busy = on;
      sendButton.disabled = on;
      cancelButton.disabled = on;
      closeButton.disabled = on;
      description.disabled = on;
      sendButton.label.textContent = on ? copy.analysing : copy.send;
      sendButton.icon.hidden = on;
      spinner.hidden = !on;
      if (on) {
        dialog.setAttribute('aria-busy', 'true');
      } else {
        dialog.removeAttribute('aria-busy');
      }
    }

    function send() {
      if (st.busy || st.closed) {
        return;
      }
      const text = description.value;
      const check = validate(text);
      if (!check.ok) {
        showError(check.message);
        focusNode(description);
        return;
      }
      clearError();
      setBusy(true);
      call('get-work-order-inference', { description: text }).then(function (result) {
        if (st.closed) {
          return;
        }
        const out = outcome(result);
        if (out.kind === 'redirect') {
          return; // the page is leaving for the login page: keep the dialog as it is
        }
        dispose(false);
        if (HM.workOrderForm && typeof HM.workOrderForm.open === 'function') {
          HM.workOrderForm.open({
            mode: 'create',
            trigger: trigger,
            initial: toInitial(text, out.kind === 'prefill' ? out.prefill : {}),
            markDirty: true,
            onSaved: afterSave(onSaved)
          });
        }
      });
    }

    sendButton.addEventListener('click', send);

    st.handle = {
      close: function () {
        dispose(true);
      }
    };
    current = st;

    doc.body.appendChild(modal);
    modal.style.display = 'block';
    focusNode(description);
    return st.handle;
  }

  // ---------- wiring ----------

  if (HM.workOrderForm) {
    const triggers = doc.querySelectorAll('[data-action="new-ai"]');
    for (let i = 0; i < triggers.length; i++) {
      const trigger = triggers[i];
      trigger.addEventListener('click', function () {
        open({ trigger: trigger });
      });
    }
  }
}());
