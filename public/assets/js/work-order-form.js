/* Work order form (feature ui-create-work-order-manual). Needs auth.js loaded first.
   A reusable w3-modal dialog, built entirely with createElement / textContent on first use. Only the
   create mode exists; ui-ai-prefill and ui-edit-work-order reuse the same interface:

     HM.workOrderForm.open({
       mode: 'create',          // required; any other value returns null without opening
       trigger: HTMLElement,    // optional; focus returns here when the dialog closes
       initial: { description, level1_typology_id, level2_typology_id, level3_typology_id,
                  location_id, priority, assignee_user_id },   // optional, every key optional;
                                // ids apply only when they exist in the loaded lists, priority is a code
       onSaved: function (workOrder) {},  // called once after a successful save with the API's work_order
       markDirty: true          // optional; the form counts as changed even when untouched, so Cancelar /
                                // close / Escape ask to discard (ui-ai-prefill opens it this way)
     }) -> { close() } | null

   Options come from get-location-types, get-locations, get-level-1-typologies, get-users and
   get-priorities on every open(); L2 and L3 load per parent. Priority codes and names come only from
   get-priorities (there is no fixed priority list in this file). Only ids and codes taken from those
   lists are ever sent back. The request is exactly
   { location_id, level3_typology_id, assignee_user_id?, priority, description }: no status, no
   acting user, no L1 / L2. All copy is fixed Spanish text chosen from error.code / error.fields keys;
   the server's text is never shown. The pure helpers are exposed for the node harness. */
(function () {
  'use strict';

  const HM = window.HM;

  const MAX_BYTES = 65535;
  const TOAST_MS = 4000;
  // Form order; drives validation, focus and the discard check.
  const ORDER = ['level1', 'level2', 'level3', 'location', 'priority', 'assignee', 'description'];

  const copy = {
    title: 'Nuevo parte',
    loading: 'Cargando…',
    loadFailed: 'No se pudieron cargar los datos.',
    retry: 'Reintentar',
    optionsFailed: 'No se pudieron cargar las opciones.',
    required: 'Campo obligatorio',
    tooLong: 'La descripción es demasiado larga.',
    reviewFields: 'Revisa los campos marcados.',
    network: 'No se pudo conectar con el servidor. Inténtalo de nuevo.',
    generic: 'No se pudo guardar el parte. Inténtalo de nuevo.',
    save: 'Guardar',
    saving: 'Guardando…',
    cancel: 'Cancelar',
    close: 'Cerrar',
    discardTitle: '¿Descartar los cambios?',
    keepEditing: 'Seguir editando',
    discard: 'Descartar',
    unassigned: 'Sin asignar',
    labels: {
      level1: 'Tipología 1',
      level2: 'Tipología 2',
      level3: 'Tipología 3',
      location: 'Ubicación',
      priority: 'Prioridad',
      assignee: 'Técnico',
      description: 'Descripción'
    },
    placeholders: {
      level1: 'Selecciona una tipología',
      level2: 'Selecciona una tipología',
      level3: 'Selecciona una tipología',
      location: 'Selecciona una ubicación',
      priority: 'Selecciona una prioridad'
    },
    server: {
      location: 'Selecciona una ubicación válida.',
      level3: 'Selecciona una tipología válida.',
      assignee: 'Selecciona un técnico válido.',
      priority: 'Selecciona una prioridad válida.',
      description: 'La descripción es obligatoria.'
    },
    toast: function (id) {
      return 'Parte #' + id + ' creado';
    }
  };

  // Server field key -> form field name.
  const SERVER_FIELDS = {
    location_id: 'location',
    level3_typology_id: 'level3',
    assignee_user_id: 'assignee',
    priority: 'priority',
    description: 'description'
  };

  // ---------- pure helpers ----------

  function isObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
  }

  function has(object, key) {
    return Object.prototype.hasOwnProperty.call(object, key);
  }

  // A select value that is a positive integer, as a number; null for anything else.
  function parseId(text) {
    if (typeof text !== 'string' || !/^[1-9]\d*$/.test(text)) {
      return null;
    }
    const n = Number(text);
    return Number.isSafeInteger(n) ? n : null;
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

  // Groups in the order of the location types, locations in the order given; a location whose type is not
  // in the list goes into a trailing group named by its own location_type.name. Empty groups are dropped.
  function groupLocations(types, locations) {
    const groups = [];
    const byType = new Map();
    for (let i = 0; i < types.length; i++) {
      const group = { name: types[i].name, locations: [] };
      byType.set(types[i].id, group);
      groups.push(group);
    }
    const orphans = new Map();
    for (let i = 0; i < locations.length; i++) {
      const loc = locations[i];
      const type = isObject(loc.location_type) ? loc.location_type : {};
      let group = byType.get(type.id);
      if (!group) {
        group = orphans.get(type.id);
        if (!group) {
          group = { name: typeof type.name === 'string' ? type.name : '', locations: [] };
          orphans.set(type.id, group);
        }
      }
      group.locations.push({ id: loc.id, name: loc.name });
    }
    return groups.concat(Array.from(orphans.values())).filter(function (g) {
      return g.locations.length > 0;
    });
  }

  // values: strings as read from the controls. Returns { fields: { name: message }, focus: first name | null }.
  function validate(values) {
    const fields = {};
    const required = ['level1', 'level2', 'level3', 'location', 'priority'];
    for (let i = 0; i < required.length; i++) {
      if (typeof values[required[i]] !== 'string' || values[required[i]] === '') {
        fields[required[i]] = copy.required;
      }
    }
    const description = typeof values.description === 'string' ? values.description : '';
    if (description.trim() === '') {
      fields.description = copy.required;
    } else if (utf8Length(description) > MAX_BYTES) {
      fields.description = copy.tooLong;
    }
    let focus = null;
    for (let i = 0; i < ORDER.length; i++) {
      if (has(fields, ORDER[i])) {
        focus = ORDER[i];
        break;
      }
    }
    return { fields: fields, focus: focus };
  }

  // The create-work-order request body; ids are integers parsed from the select values.
  function buildBody(values) {
    const body = {
      location_id: parseId(values.location),
      level3_typology_id: parseId(values.level3)
    };
    const assignee = parseId(values.assignee);
    if (assignee !== null) {
      body.assignee_user_id = assignee;
    }
    body.priority = values.priority;
    body.description = values.description;
    return body;
  }

  // kind: 'saved' (id), 'redirect' (HM.api.post is leaving for the login page) or 'error' (panel, fields,
  // focus). Branches on error.code only: never on the HTTP status and never on the server text.
  function outcome(result) {
    const none = { kind: 'error', panel: copy.generic, fields: {}, focus: null };
    if (result && result.ok === true) {
      const order = isObject(result.data) ? result.data.work_order : null;
      if (isObject(order) && Number.isInteger(order.id) && order.id >= 1) {
        return { kind: 'saved', id: order.id, fields: {}, focus: null };
      }
      return none;
    }
    const code = result && isObject(result.error) && typeof result.error.code === 'string' ? result.error.code : '';
    if (code === 'UNAUTHENTICATED') {
      return { kind: 'redirect', fields: {}, focus: null };
    }
    if (code === 'NETWORK_ERROR') {
      return { kind: 'error', panel: copy.network, fields: {}, focus: null };
    }
    if (code === 'VALIDATION_ERROR') {
      const fields = {};
      const given = isObject(result.error.fields) ? result.error.fields : {};
      for (const key in SERVER_FIELDS) {
        if (has(SERVER_FIELDS, key) && has(given, key)) {
          fields[SERVER_FIELDS[key]] = copy.server[SERVER_FIELDS[key]];
        }
      }
      let focus = null;
      for (let i = 0; i < ORDER.length; i++) {
        if (has(fields, ORDER[i])) {
          focus = ORDER[i];
          break;
        }
      }
      return { kind: 'error', panel: copy.reviewFields, fields: fields, focus: focus };
    }
    return none;
  }

  HM.workOrderForm = {
    open: open,
    parseId: parseId,
    utf8Length: utf8Length,
    groupLocations: groupLocations,
    validate: validate,
    buildBody: buildBody,
    outcome: outcome,
    copy: copy
  };

  // ---------- DOM ----------

  const doc = document;
  let current = null;
  let region = null;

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
      node.appendChild(icon(iconName));
    }
    const text = el('span', null, label);
    node.appendChild(text);
    node.label = text;
    return node;
  }

  function clear(node) {
    while (node.firstChild) {
      node.removeChild(node.firstChild);
    }
  }

  function focusNode(node) {
    if (node && typeof node.focus === 'function') {
      node.focus();
    }
  }

  function addOption(parent, value, label) {
    const option = el('option', null, label);
    option.value = value;
    parent.appendChild(option);
    return option;
  }

  // Reads a list from a successful result: the array under key whose items are { id >= 1, name }.
  function listOf(result, key, extra) {
    if (!result || result.ok !== true || !isObject(result.data) || !Array.isArray(result.data[key])) {
      return null;
    }
    const list = result.data[key];
    for (let i = 0; i < list.length; i++) {
      const item = list[i];
      if (!isObject(item) || !Number.isInteger(item.id) || item.id < 1 || !extra(item)) {
        return null;
      }
    }
    return list;
  }

  // The priorities of a successful get-priorities result: items { code, name } with no id, unique codes.
  function priorityListOf(result) {
    if (!result || result.ok !== true || !isObject(result.data) || !Array.isArray(result.data.priorities)) {
      return null;
    }
    const list = result.data.priorities;
    const seen = new Set();
    for (let i = 0; i < list.length; i++) {
      const item = list[i];
      if (!isObject(item) || typeof item.code !== 'string' || item.code === '' || typeof item.name !== 'string' || seen.has(item.code)) {
        return null;
      }
      seen.add(item.code);
    }
    return list;
  }

  const hasName = function (item) {
    return typeof item.name === 'string';
  };
  const hasLocation = function (item) {
    return typeof item.name === 'string' && isObject(item.location_type);
  };
  const hasPriority = function (item) {
    return typeof item.name === 'string' && isObject(item.default_priority) && typeof item.default_priority.code === 'string';
  };
  const hasPerson = function (item) {
    return typeof item.first_name === 'string' && typeof item.last_names === 'string';
  };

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

  function toastRegion() {
    if (!region) {
      region = el('div', 'hm-toast-region');
      region.setAttribute('role', 'status');
      doc.body.appendChild(region);
    }
    return region;
  }

  function showToast(text) {
    const box = toastRegion();
    const toast = el('div', 'hm-toast', text);
    box.appendChild(toast);
    setTimeout(function () {
      if (toast.parentNode === box) {
        box.removeChild(toast);
      }
    }, TOAST_MS);
  }

  function open(options) {
    if (!options || options.mode !== 'create') {
      return null;
    }
    if (current) {
      return current.handle;
    }
    const initial = isObject(options.initial) ? options.initial : {};
    const trigger = options.trigger || null;
    const onSaved = typeof options.onSaved === 'function' ? options.onSaved : null;
    const markDirty = options.markDirty === true;

    const st = {
      busy: false,
      loading: false,
      loaded: false,
      closed: false,
      loadToken: 0,
      level2Request: 0,
      level3Request: 0,
      defaults: new Map(), // L3 id (string) -> default priority code
      valid: {},           // field name -> Set of option values that exist
      snapshot: null,
      confirm: null,
      fields: {}
    };

    toastRegion();

    // ----- skeleton -----
    const modal = el('div', 'w3-modal hm-wof-modal');
    const dialog = el('div', 'w3-modal-content w3-card-4 hm-wof-dialog');
    dialog.setAttribute('role', 'dialog');
    dialog.setAttribute('aria-modal', 'true');
    dialog.setAttribute('aria-labelledby', 'hm-wof-title');
    dialog.setAttribute('tabindex', '-1');

    const header = el('div', 'hm-wof-header');
    header.appendChild(icon('assignment'));
    const title = el('h2', 'hm-wof-title', copy.title);
    title.setAttribute('id', 'hm-wof-title');
    header.appendChild(title);
    const closeButton = el('button', 'hm-wof-close');
    closeButton.setAttribute('type', 'button');
    closeButton.setAttribute('aria-label', copy.close);
    closeButton.appendChild(icon('close'));
    header.appendChild(closeButton);

    const body = el('div', 'hm-wof-body');
    const loadingBox = el('div', 'hm-state');
    loadingBox.setAttribute('role', 'status');
    const spinner = el('span', 'hm-spinner');
    spinner.setAttribute('aria-hidden', 'true');
    loadingBox.appendChild(spinner);
    loadingBox.appendChild(el('span', null, copy.loading));

    const loadError = el('div', 'w3-panel hm-panel hm-panel-danger hm-wof-load-error');
    loadError.setAttribute('role', 'alert');
    loadError.hidden = true;
    loadError.appendChild(icon('error'));
    loadError.appendChild(el('span', null, copy.loadFailed));
    const retryButton = el('button', 'w3-button w3-white w3-border w3-round hm-retry');
    retryButton.setAttribute('type', 'button');
    retryButton.textContent = copy.retry;
    loadError.appendChild(retryButton);

    const formBox = el('div', 'hm-wof-form');
    formBox.hidden = true;
    const panel = el('div', 'w3-panel hm-panel hm-panel-danger hm-wof-panel');
    panel.setAttribute('role', 'alert');
    panel.hidden = true;
    panel.appendChild(icon('error'));
    const panelText = el('span', null, '');
    panel.appendChild(panelText);
    formBox.appendChild(panel);
    const grid = el('div', 'hm-wof-grid');
    formBox.appendChild(grid);

    body.appendChild(loadingBox);
    body.appendChild(loadError);
    body.appendChild(formBox);

    const footer = el('div', 'hm-wof-footer');
    const cancelButton = button('w3-button w3-white w3-border w3-round hm-wof-cancel', copy.cancel);
    const saveButton = button('hm-button-primary hm-wof-save', copy.save, 'save');
    saveButton.hidden = true;
    footer.appendChild(cancelButton);
    footer.appendChild(saveButton);

    dialog.appendChild(header);
    dialog.appendChild(body);
    dialog.appendChild(footer);
    modal.appendChild(dialog);

    // ----- fields -----
    function addField(name, control, requiredMark, wide) {
      const id = 'hm-wof-' + name;
      control.setAttribute('id', id);
      if (requiredMark) {
        control.setAttribute('aria-required', 'true');
      }
      const wrap = el('div', wide ? 'hm-field hm-field-wide' : 'hm-field');
      const label = el('label', 'hm-label', copy.labels[name]);
      label.setAttribute('for', id);
      if (requiredMark) {
        const star = el('span', 'hm-required', ' *');
        star.setAttribute('aria-hidden', 'true');
        label.appendChild(star);
      }
      const error = el('span', 'hm-field-error');
      error.setAttribute('id', id + '-error');
      error.hidden = true;
      wrap.appendChild(label);
      wrap.appendChild(control);
      wrap.appendChild(error);
      grid.appendChild(wrap);
      st.fields[name] = { control: control, error: error };
      control.addEventListener('change', function () {
        clearFieldError(name);
      });
    }

    function makeSelect(name, requiredMark) {
      const select = el('select', 'w3-select w3-border hm-input');
      st.valid[name] = new Set();
      if (cop(name)) {
        addOption(select, '', cop(name));
      }
      addField(name, select, requiredMark, false);
      return select;
    }

    function cop(name) {
      return has(copy.placeholders, name) ? copy.placeholders[name] : '';
    }

    const level1 = makeSelect('level1', true);
    const level2 = makeSelect('level2', true);
    const level3 = makeSelect('level3', true);
    const location = makeSelect('location', true);
    const priority = makeSelect('priority', true);
    const assignee = el('select', 'w3-select w3-border hm-input');
    st.valid.assignee = new Set();
    addField('assignee', assignee, false, false);
    const description = el('textarea', 'w3-input w3-border hm-input hm-wof-description');
    description.setAttribute('rows', '5');
    addField('description', description, true, true);

    level2.disabled = true;
    level3.disabled = true;

    // ----- field helpers -----
    function setFieldError(name, text, invalid) {
      const f = st.fields[name];
      f.error.textContent = text;
      f.error.hidden = false;
      f.control.setAttribute('aria-describedby', f.error.getAttribute('id'));
      if (invalid) {
        f.control.setAttribute('aria-invalid', 'true');
      }
    }

    function clearFieldError(name) {
      const f = st.fields[name];
      f.error.textContent = '';
      f.error.hidden = true;
      f.control.removeAttribute('aria-invalid');
      f.control.removeAttribute('aria-describedby');
    }

    function clearAllErrors() {
      for (let i = 0; i < ORDER.length; i++) {
        clearFieldError(ORDER[i]);
      }
      panel.hidden = true;
    }

    function showPanel(text) {
      panelText.textContent = text;
      panel.hidden = false;
    }

    function readValues() {
      return {
        level1: level1.value,
        level2: level2.value,
        level3: level3.value,
        location: location.value,
        priority: priority.value,
        assignee: assignee.value,
        description: description.value
      };
    }

    function isDirty() {
      if (markDirty) {
        return true;
      }
      if (st.snapshot === null) {
        return false;
      }
      const now = readValues();
      for (let i = 0; i < ORDER.length; i++) {
        if (now[ORDER[i]] !== st.snapshot[ORDER[i]]) {
          return true;
        }
      }
      return false;
    }

    // Replaces the options of a select (keeping the placeholder); records which values exist.
    function resetOptions(name, select) {
      clear(select);
      st.valid[name] = new Set();
      if (cop(name)) {
        addOption(select, '', cop(name));
      }
      select.value = '';
    }

    function fillFlat(name, select, items, label) {
      resetOptions(name, select);
      for (let i = 0; i < items.length; i++) {
        addOption(select, String(items[i].id), label(items[i]));
        st.valid[name].add(String(items[i].id));
      }
    }

    function setValue(name, select, value) {
      if (st.valid[name].has(value)) {
        select.value = value;
        return true;
      }
      return false;
    }

    // ----- cascade -----
    function loadLevel2(id) {
      const request = ++st.level2Request;
      level2.disabled = true;
      return call('get-level-2-typologies', { level1_typology_id: id }).then(function (result) {
        if (st.closed || request !== st.level2Request) {
          return false;
        }
        const list = listOf(result, 'level2_typologies', hasName);
        if (list === null) {
          if (outcome(result).kind !== 'redirect') {
            setFieldError('level2', copy.optionsFailed, false);
          }
          return false;
        }
        fillFlat('level2', level2, list, function (item) { return item.name; });
        level2.disabled = false;
        return true;
      });
    }

    function loadLevel3(id) {
      const request = ++st.level3Request;
      level3.disabled = true;
      return call('get-level-3-typologies', { level2_typology_id: id }).then(function (result) {
        if (st.closed || request !== st.level3Request) {
          return false;
        }
        const list = listOf(result, 'level3_typologies', hasPriority);
        if (list === null) {
          if (outcome(result).kind !== 'redirect') {
            setFieldError('level3', copy.optionsFailed, false);
          }
          return false;
        }
        st.defaults = new Map();
        for (let i = 0; i < list.length; i++) {
          st.defaults.set(String(list[i].id), list[i].default_priority.code);
        }
        fillFlat('level3', level3, list, function (item) { return item.name; });
        level3.disabled = false;
        return true;
      });
    }

    function resetLevel3() {
      st.level3Request++;
      st.defaults = new Map();
      resetOptions('level3', level3);
      level3.disabled = true;
      clearFieldError('level3');
    }

    function level1Changed() {
      st.level2Request++;
      resetOptions('level2', level2);
      level2.disabled = true;
      clearFieldError('level2');
      resetLevel3();
      const id = parseId(level1.value);
      return id === null ? Promise.resolve(false) : loadLevel2(id);
    }

    function level2Changed() {
      resetLevel3();
      const id = parseId(level2.value);
      return id === null ? Promise.resolve(false) : loadLevel3(id);
    }

    // Sets the priority from the chosen L3's default code, selected by code among the loaded options;
    // a code that is not in the list leaves the select as it is.
    function level3Changed() {
      const code = st.defaults.get(level3.value);
      if (typeof code === 'string' && st.valid.priority.has(code)) {
        priority.value = code;
        clearFieldError('priority');
      }
    }

    level1.addEventListener('change', function () {
      level1Changed();
    });
    level2.addEventListener('change', function () {
      level2Changed();
    });
    level3.addEventListener('change', level3Changed);

    // ----- closing -----
    function removeConfirm() {
      if (st.confirm) {
        if (st.confirm.parentNode === doc.body) {
          doc.body.removeChild(st.confirm);
        }
        st.confirm = null;
      }
    }

    function close() {
      if (st.closed) {
        return;
      }
      st.closed = true;
      removeConfirm();
      if (modal.parentNode === doc.body) {
        doc.body.removeChild(modal);
      }
      current = null;
      focusNode(trigger);
    }

    function askDiscard() {
      if (st.confirm) {
        return;
      }
      const before = doc.activeElement;
      const box = el('div', 'w3-modal hm-wof-modal hm-wof-confirm-modal');
      const content = el('div', 'w3-modal-content w3-card-4 hm-wof-confirm');
      content.setAttribute('role', 'alertdialog');
      content.setAttribute('aria-modal', 'true');
      content.setAttribute('aria-labelledby', 'hm-wof-confirm-title');
      const text = el('p', 'hm-wof-confirm-title', copy.discardTitle);
      text.setAttribute('id', 'hm-wof-confirm-title');
      const actions = el('div', 'hm-wof-confirm-actions');
      const keep = button('w3-button w3-white w3-border w3-round hm-wof-keep', copy.keepEditing);
      const drop = button('w3-button w3-round hm-wof-discard', copy.discard);
      actions.appendChild(keep);
      actions.appendChild(drop);
      content.appendChild(text);
      content.appendChild(actions);
      box.appendChild(content);
      function back() {
        removeConfirm();
        focusNode(before && before !== doc.body ? before : cancelButton);
      }
      keep.addEventListener('click', back);
      drop.addEventListener('click', function () {
        close();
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
      if (isDirty()) {
        askDiscard();
      } else {
        close();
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

    // ----- saving -----
    function setBusy(on) {
      st.busy = on;
      saveButton.disabled = on;
      cancelButton.disabled = on;
      closeButton.disabled = on;
      saveButton.label.textContent = on ? copy.saving : copy.save;
    }

    function showFieldErrors(fields) {
      for (let i = 0; i < ORDER.length; i++) {
        if (has(fields, ORDER[i])) {
          setFieldError(ORDER[i], fields[ORDER[i]], true);
        }
      }
    }

    function save() {
      if (st.busy || !st.loaded || st.closed) {
        return;
      }
      clearAllErrors();
      const values = readValues();
      const check = validate(values);
      if (check.focus !== null) {
        showFieldErrors(check.fields);
        focusNode(st.fields[check.focus].control);
        return;
      }
      setBusy(true);
      call('create-work-order', buildBody(values)).then(function (result) {
        const out = outcome(result);
        if (out.kind === 'redirect') {
          return; // the page is leaving for the login page: keep the form as it is
        }
        if (out.kind === 'saved') {
          const saved = result.data.work_order;
          st.busy = false;
          close();
          showToast(copy.toast(out.id));
          focusNode(trigger);
          if (onSaved) {
            onSaved(saved);
          }
          return;
        }
        setBusy(false);
        showPanel(out.panel);
        showFieldErrors(out.fields);
        focusNode(out.focus !== null ? st.fields[out.focus].control : saveButton);
      });
    }

    saveButton.addEventListener('click', save);

    // ----- loading the options -----
    function showLoading() {
      loadingBox.hidden = false;
      loadError.hidden = true;
      formBox.hidden = true;
      saveButton.hidden = true;
    }

    function applyInitial() {
      let chain = Promise.resolve();
      if (parseId(String(initial.level1_typology_id)) !== null && setValue('level1', level1, String(initial.level1_typology_id))) {
        chain = chain.then(function () {
          return level1Changed();
        }).then(function (ok) {
          if (ok && setValue('level2', level2, String(initial.level2_typology_id))) {
            return level2Changed().then(function (ok3) {
              if (ok3 && setValue('level3', level3, String(initial.level3_typology_id))) {
                level3Changed();
              }
            });
          }
          return undefined;
        });
      }
      return chain.then(function () {
        if (typeof initial.priority === 'string') {
          setValue('priority', priority, initial.priority);
        }
        if (initial.location_id !== undefined) {
          setValue('location', location, String(initial.location_id));
        }
        if (initial.assignee_user_id !== undefined && initial.assignee_user_id !== null) {
          setValue('assignee', assignee, String(initial.assignee_user_id));
        }
        if (typeof initial.description === 'string') {
          description.value = initial.description;
        }
      });
    }

    function fillOptions(types, locations, level1List, users, priorityList) {
      const groups = groupLocations(types, locations);
      resetOptions('priority', priority);
      for (let i = 0; i < priorityList.length; i++) {
        addOption(priority, priorityList[i].code, priorityList[i].name);
        st.valid.priority.add(priorityList[i].code);
      }
      resetOptions('location', location);
      for (let g = 0; g < groups.length; g++) {
        const group = el('optgroup');
        group.setAttribute('label', groups[g].name);
        for (let i = 0; i < groups[g].locations.length; i++) {
          const item = groups[g].locations[i];
          addOption(group, String(item.id), item.name);
          st.valid.location.add(String(item.id));
        }
        location.appendChild(group);
      }
      fillFlat('level1', level1, level1List, function (item) { return item.name; });
      clear(assignee);
      st.valid.assignee = new Set();
      addOption(assignee, '', copy.unassigned);
      for (let i = 0; i < users.length; i++) {
        addOption(assignee, String(users[i].id), (users[i].first_name + ' ' + users[i].last_names).trim());
        st.valid.assignee.add(String(users[i].id));
      }
      assignee.value = '';
      resetOptions('level2', level2);
      level2.disabled = true;
      resetLevel3();
    }

    function loadOptions() {
      if (st.loading || st.closed) {
        return;
      }
      st.loading = true;
      const token = ++st.loadToken;
      showLoading();
      Promise.all([
        call('get-location-types', {}),
        call('get-locations', {}),
        call('get-level-1-typologies', {}),
        call('get-users', {}),
        call('get-priorities', {})
      ]).then(function (results) {
        st.loading = false;
        if (st.closed || token !== st.loadToken) {
          return undefined;
        }
        for (let i = 0; i < results.length; i++) {
          if (outcome(results[i]).kind === 'redirect') {
            return undefined; // the page is leaving for the login page
          }
        }
        const types = listOf(results[0], 'location_types', hasName);
        const locations = listOf(results[1], 'locations', hasLocation);
        const l1 = listOf(results[2], 'level1_typologies', hasName);
        const users = listOf(results[3], 'users', hasPerson);
        const priorities = priorityListOf(results[4]);
        if (types === null || locations === null || l1 === null || users === null || priorities === null) {
          loadingBox.hidden = true;
          loadError.hidden = false;
          focusNode(retryButton);
          return undefined;
        }
        fillOptions(types, locations, l1, users, priorities);
        return applyInitial().then(function () {
          if (st.closed) {
            return;
          }
          st.loaded = true;
          st.snapshot = readValues();
          loadingBox.hidden = true;
          loadError.hidden = true;
          formBox.hidden = false;
          saveButton.hidden = false;
          focusNode(level1);
        });
      }).then(undefined, function () {
        // An unexpected failure while building the form is a load failure, never a frozen spinner.
        st.loading = false;
        if (!st.closed && !st.loaded) {
          loadingBox.hidden = true;
          loadError.hidden = false;
          focusNode(retryButton);
        }
      });
    }

    retryButton.addEventListener('click', function () {
      if (!st.loading) {
        loadOptions();
      }
    });

    st.handle = { close: close };
    current = st;

    doc.body.appendChild(modal);
    modal.style.display = 'block';
    focusNode(dialog);
    loadOptions();
    return st.handle;
  }
}());
