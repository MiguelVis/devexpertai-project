/* Work order form (features ui-create-work-order-manual and ui-edit-work-order). Needs auth.js loaded first.
   A reusable w3-modal dialog, built entirely with createElement / textContent on first use. Two modes
   share one interface (ui-ai-prefill reuses the create mode):

     HM.workOrderForm.open({
       mode: 'create',          // required: 'create' or 'edit'; any other value returns null without opening
       trigger: HTMLElement,    // optional; focus returns here when the dialog closes
       initial: { description, level1_typology_id, level2_typology_id, level3_typology_id,
                  location_id, priority, assignee_user_id },   // optional, every key optional;
                                // ids apply only when they exist in the loaded lists, priority is a code
       onSaved: function (workOrder) {},  // called once after a successful save with the API's work_order
       markDirty: true          // optional; the form counts as changed even when untouched, so Cancelar /
                                // close / Escape ask to discard (ui-ai-prefill opens it this way)
       workOrderId: integer >= 1,  // edit mode only (required there, else null and no request)
       onStale: function () {}     // edit mode only: the order changed or vanished on the server; the list reloads
     }) -> { close() } | null

   Edit mode (mode: 'edit', workOrderId): titled "Editar parte"; loads the same option lists plus
   get-work-order { id }, fills location, typology L1/L2/L3, priority, status and technician from it
   and shows creator, created date and description read-only (never sent). The status select offers only
   the statuses the API's lifecycle block allows (statusRules, assignee rules required / forbidden / any
   from the server): this file names no status code or status name. "Guardar" sends
   update-work-order { id, ...changed keys } (buildPatch: location_id, level3_typology_id, priority,
   assignee_user_id, status; never description, creator, date or L1 / L2); no change sends nothing and
   closes. The edit dialog holds the shared dialog slot (HM.statusHistory.claimDialog) so only one
   dialog is open. Errors are chosen by error.code: closed or vanished orders and refused transitions
   call onStale and show a fixed message ("Recargar" re-runs the load where useful).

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
  // Edit mode: same purpose; there is no description control (it is read-only) and a status select.
  const EDIT_ORDER = ['level1', 'level2', 'level3', 'location', 'priority', 'status', 'assignee'];
  const DASH = '—';

  const copy = {
    title: 'Nuevo parte',
    titleEdit: 'Editar parte',
    statusHint: 'Algunos estados dependen de que haya un técnico asignado o no.',
    closed: 'El parte está cerrado y ya no se puede modificar.',
    notFound: 'No se encontró el parte de trabajo.',
    transition: 'El estado del parte ha cambiado y ese cambio ya no está permitido. Recarga los datos.',
    reload: 'Recargar',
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
      description: 'Descripción',
      status: 'Estado',
      createdBy: 'Creado por',
      createdAt: 'Creado'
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
      description: 'La descripción es obligatoria.',
      status: 'Selecciona un estado válido.'
    },
    toast: function (id) {
      return 'Parte #' + id + ' creado';
    },
    toastEdit: function (id) {
      return 'Parte #' + id + ' actualizado';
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
  // The same for update-work-order: no description key, plus the status.
  const EDIT_SERVER_FIELDS = {
    location_id: 'location',
    level3_typology_id: 'level3',
    assignee_user_id: 'assignee',
    priority: 'priority',
    status: 'status'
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
  // mode 'edit': the status is required too and there is no description rule.
  function validate(values, mode) {
    const edit = mode === 'edit';
    const fields = {};
    const required = edit ? ['level1', 'level2', 'level3', 'location', 'priority', 'status'] : ['level1', 'level2', 'level3', 'location', 'priority'];
    for (let i = 0; i < required.length; i++) {
      if (typeof values[required[i]] !== 'string' || values[required[i]] === '') {
        fields[required[i]] = copy.required;
      }
    }
    if (!edit) {
      const description = typeof values.description === 'string' ? values.description : '';
      if (description.trim() === '') {
        fields.description = copy.required;
      } else if (utf8Length(description) > MAX_BYTES) {
        fields.description = copy.tooLong;
      }
    }
    const order = edit ? EDIT_ORDER : ORDER;
    let focus = null;
    for (let i = 0; i < order.length; i++) {
      if (has(fields, order[i])) {
        focus = order[i];
        break;
      }
    }
    return { fields: fields, focus: focus };
  }

  // The update-work-order request body: { id } plus only the keys whose control differs from the values
  // loaded. snapshot and values are { level3, location, priority, assignee, status } strings as read
  // from the controls (snapshot also carries id). assignee_user_id is an integer, or null for "Sin asignar".
  // Never description, creator, created date, user or L1 / L2.
  function buildPatch(snapshot, values) {
    const patch = { id: snapshot.id };
    if (values.location !== snapshot.location) {
      patch.location_id = parseId(values.location);
    }
    if (values.level3 !== snapshot.level3) {
      patch.level3_typology_id = parseId(values.level3);
    }
    if (values.priority !== snapshot.priority) {
      patch.priority = values.priority;
    }
    if (values.assignee !== snapshot.assignee) {
      patch.assignee_user_id = parseId(values.assignee);
    }
    const chosen = values.status;
    if (chosen !== snapshot.status) {
      patch.status = chosen;
    }
    return patch;
  }

  // The status options the form offers, from the API's lifecycle block (statuses: current first, then the
  // allowed ones, each with its assignee rule 'required' | 'forbidden' | 'any'; implicit: { assign, unassign }).
  // assigneeValue is the technician select's value ('' = "Sin asignar"). Options whose rule does not fit the
  // assignee are omitted. selected: the selected code when still offered, else the current status, else the
  // server-derived one for the direction (technician set: implicit.assign; cleared: implicit.unassign), else
  // the first option (null when none). unassignDisabled: the selected status needs a technician and is not
  // the current one, or the current one cannot be unassigned without choosing a status.
  // hint: fixed copy while an option is omitted, else null.
  function statusRules(lifecycle, assigneeValue, selectedCode, currentCode) {
    const none = { options: [], selected: null, unassignDisabled: false, hint: null };
    if (!isObject(lifecycle) || !Array.isArray(lifecycle.statuses)) {
      return none;
    }
    const assigned = parseId(assigneeValue) !== null;
    const known = [];
    const options = [];
    for (let i = 0; i < lifecycle.statuses.length; i++) {
      const s = lifecycle.statuses[i];
      if (!isObject(s) || typeof s.code !== 'string' || typeof s.name !== 'string') {
        continue;
      }
      known.push(s);
      const fits = s.assignee === 'any' || (s.assignee === 'required' && assigned) || (s.assignee === 'forbidden' && !assigned);
      if (fits) {
        options.push({ code: s.code, name: s.name });
      }
    }
    const offered = function (code) {
      return options.some(function (o) {
        return o.code === code;
      });
    };
    const implicit = isObject(lifecycle.implicit) ? lifecycle.implicit : {};
    let selected;
    if (offered(selectedCode)) {
      selected = selectedCode;
    } else if (offered(currentCode)) {
      selected = currentCode;
    } else {
      const derived = assigned ? implicit.assign : implicit.unassign;
      if (typeof derived === 'string' && offered(derived)) {
        selected = derived;
      } else {
        selected = options.length > 0 ? options[0].code : null;
      }
    }
    let unassignDisabled = false;
    for (let i = 0; i < known.length; i++) {
      if (known[i].code === selected && known[i].assignee === 'required') {
        unassignDisabled = selected !== currentCode || typeof implicit.unassign !== 'string';
      }
    }
    return {
      options: options,
      selected: selected,
      unassignDisabled: unassignDisabled,
      hint: options.length < known.length ? copy.statusHint : null
    };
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
  // mode 'edit' (update-work-order) also yields stale / reload / hideSave flags for the conflict codes.
  function outcome(result, mode) {
    const edit = mode === 'edit';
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
      const map = edit ? EDIT_SERVER_FIELDS : SERVER_FIELDS;
      for (const key in map) {
        if (has(map, key) && has(given, key)) {
          fields[map[key]] = copy.server[map[key]];
        }
      }
      const order = edit ? EDIT_ORDER : ORDER;
      let focus = null;
      for (let i = 0; i < order.length; i++) {
        if (has(fields, order[i])) {
          focus = order[i];
          break;
        }
      }
      return { kind: 'error', panel: copy.reviewFields, fields: fields, focus: focus };
    }
    if (edit && code === 'WORK_ORDER_CLOSED') {
      return { kind: 'error', panel: copy.closed, fields: {}, focus: null, stale: true };
    }
    if (edit && code === 'INVALID_STATUS_TRANSITION') {
      return { kind: 'error', panel: copy.transition, fields: {}, focus: null, stale: true, reload: true };
    }
    if (edit && code === 'WORK_ORDER_NOT_FOUND') {
      return { kind: 'error', panel: copy.notFound, fields: {}, focus: null, stale: true, hideSave: true };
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
    buildPatch: buildPatch,
    statusRules: statusRules,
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
    if (!options || (options.mode !== 'create' && options.mode !== 'edit')) {
      return null;
    }
    const edit = options.mode === 'edit';
    let workOrderId = null;
    let release = null; // edit mode: releases the shared dialog slot
    if (edit) {
      if (!Number.isSafeInteger(options.workOrderId) || options.workOrderId < 1 || current) {
        return null;
      }
      workOrderId = options.workOrderId;
      // Detail, history and edit dialogs share one slot (status-history.js loads after this file: resolved now).
      const slot = HM.statusHistory;
      if (slot && typeof slot.claimDialog === 'function') {
        release = slot.claimDialog();
        if (release === null) {
          return null;
        }
      }
    } else if (current) {
      return current.handle;
    }
    let initial = edit || !isObject(options.initial) ? {} : options.initial;
    const trigger = options.trigger || null;
    const onSaved = typeof options.onSaved === 'function' ? options.onSaved : null;
    const onStale = typeof options.onStale === 'function' ? options.onStale : null;
    const markDirty = options.markDirty === true;
    const order = edit ? EDIT_ORDER : ORDER;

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
      fields: {},
      lifecycle: null,     // edit mode: the order's lifecycle block from get-work-order
      currentStatus: null, // edit mode: the order's status code when loaded
      unassignOption: null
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
    const title = el('h2', 'hm-wof-title', edit ? copy.titleEdit : copy.title);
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
    const loadErrorText = el('span', null, copy.loadFailed);
    loadError.appendChild(loadErrorText);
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
    // Edit mode only: offered with the "the order changed" message; re-runs the load.
    let reloadButton = null;
    if (edit) {
      reloadButton = el('button', 'w3-button w3-white w3-border w3-round hm-retry');
      reloadButton.setAttribute('type', 'button');
      reloadButton.textContent = copy.reload;
      reloadButton.hidden = true;
      panel.appendChild(reloadButton);
    }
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
    // Edit mode: the status select sits between Prioridad and Técnico; its options are rebuilt from the lifecycle.
    let statusSelect = null;
    let statusHint = null;
    if (edit) {
      statusSelect = makeSelect('status', true);
      statusHint = el('span', 'hm-wof-hint', copy.statusHint);
      statusHint.hidden = true;
      statusSelect.parentNode.appendChild(statusHint);
    }
    const assignee = el('select', 'w3-select w3-border hm-input');
    st.valid.assignee = new Set();
    addField('assignee', assignee, false, false);
    let description = null;
    const readonly = {};
    if (edit) {
      // Shown, never sent: no form control, so nothing about them can reach a request.
      const addReadonly = function (key, label, wide) {
        const box = el('div', wide ? 'hm-wof-readonly hm-field-wide' : 'hm-wof-readonly');
        box.appendChild(el('span', 'hm-label', label));
        const value = el('span', wide ? 'hm-wof-readonly-value hm-wof-readonly-text' : 'hm-wof-readonly-value', DASH);
        box.appendChild(value);
        grid.appendChild(box);
        readonly[key] = value;
      };
      addReadonly('createdBy', copy.labels.createdBy, false);
      addReadonly('createdAt', copy.labels.createdAt, false);
      addReadonly('description', copy.labels.description, true);
    } else {
      description = el('textarea', 'w3-input w3-border hm-input hm-wof-description');
      description.setAttribute('rows', '5');
      addField('description', description, true, true);
    }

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
      for (let i = 0; i < order.length; i++) {
        clearFieldError(order[i]);
      }
      panel.hidden = true;
    }

    function showPanel(text, withReload) {
      panelText.textContent = text;
      if (reloadButton) {
        reloadButton.hidden = withReload !== true;
      }
      panel.hidden = false;
    }

    function readValues() {
      const values = {
        level1: level1.value,
        level2: level2.value,
        level3: level3.value,
        location: location.value,
        priority: priority.value,
        assignee: assignee.value
      };
      if (edit) {
        values.status = statusSelect.value;
      } else {
        values.description = description.value;
      }
      return values;
    }

    function isDirty() {
      if (markDirty) {
        return true;
      }
      if (st.snapshot === null) {
        return false;
      }
      const now = readValues();
      for (let i = 0; i < order.length; i++) {
        if (now[order[i]] !== st.snapshot[order[i]]) {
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

    // ----- edit mode: status select and technician rules (pure statusRules decides) -----
    function refreshStatus(selectedCode) {
      const rules = statusRules(st.lifecycle, assignee.value, selectedCode, st.currentStatus);
      clear(statusSelect);
      st.valid.status = new Set();
      for (let i = 0; i < rules.options.length; i++) {
        addOption(statusSelect, rules.options[i].code, rules.options[i].name);
        st.valid.status.add(rules.options[i].code);
      }
      if (rules.selected !== null) {
        statusSelect.value = rules.selected;
      }
      if (st.unassignOption) {
        st.unassignOption.disabled = rules.unassignDisabled;
      }
      statusHint.hidden = rules.hint === null;
    }

    if (edit) {
      assignee.addEventListener('change', function () {
        refreshStatus(statusSelect.value);
      });
      statusSelect.addEventListener('change', function () {
        refreshStatus(statusSelect.value);
      });
    }

    // ----- closing -----
    function removeConfirm() {
      if (st.confirm) {
        if (st.confirm.parentNode === doc.body) {
          doc.body.removeChild(st.confirm);
        }
        st.confirm = null;
      }
    }

    // refocus false: edit mode after a save, where the list rebuilds the trigger and focuses the new one.
    function close(refocus) {
      if (st.closed) {
        return;
      }
      st.closed = true;
      removeConfirm();
      if (modal.parentNode === doc.body) {
        doc.body.removeChild(modal);
      }
      current = null;
      if (release) {
        release();
      }
      if (refocus !== false) {
        focusNode(trigger);
      }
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
      for (let i = 0; i < order.length; i++) {
        if (has(fields, order[i])) {
          setFieldError(order[i], fields[order[i]], true);
        }
      }
    }

    function save() {
      if (st.busy || !st.loaded || st.closed) {
        return;
      }
      clearAllErrors();
      const values = readValues();
      const check = validate(values, options.mode);
      if (check.focus !== null) {
        showFieldErrors(check.fields);
        focusNode(st.fields[check.focus].control);
        return;
      }
      let endpoint = 'create-work-order';
      let request;
      if (edit) {
        endpoint = 'update-work-order';
        request = buildPatch(Object.assign({ id: workOrderId }, st.snapshot), values);
        if (Object.keys(request).length === 1) {
          close(); // nothing changed: nothing is sent, nothing is announced
          return;
        }
      } else {
        request = buildBody(values);
      }
      setBusy(true);
      call(endpoint, request).then(function (result) {
        const out = outcome(result, options.mode);
        if (out.kind === 'redirect') {
          return; // the page is leaving for the login page: keep the form as it is
        }
        if (out.kind === 'saved') {
          const saved = result.data.work_order;
          st.busy = false;
          if (edit) {
            close(false);
            showToast(copy.toastEdit(out.id));
          } else {
            close();
            showToast(copy.toast(out.id));
            focusNode(trigger);
          }
          if (onSaved) {
            onSaved(saved);
          }
          return;
        }
        setBusy(false);
        showPanel(out.panel, out.reload === true);
        showFieldErrors(out.fields);
        if (out.hideSave === true) {
          saveButton.hidden = true;
          cancelButton.label.textContent = copy.close;
        }
        if (out.stale === true && onStale) {
          onStale();
        }
        if (out.focus !== null) {
          focusNode(st.fields[out.focus].control);
        } else if (out.reload === true) {
          focusNode(reloadButton);
        } else {
          focusNode(out.hideSave === true ? cancelButton : saveButton);
        }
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

    // The load-error panel: text, whether "Reintentar" is offered. Without it the only action is Cerrar.
    function showLoadFailure(text, retryable) {
      loadingBox.hidden = true;
      formBox.hidden = true;
      saveButton.hidden = true;
      loadErrorText.textContent = text;
      retryButton.hidden = !retryable;
      cancelButton.label.textContent = retryable ? copy.cancel : copy.close;
      loadError.hidden = false;
      focusNode(retryable ? retryButton : cancelButton);
    }

    // The order of a successful get-work-order result as { order, lifecycle } (lifecycle null when the order is
    // closed), or null when the payload is not the documented shape.
    function editOrderOf(result) {
      if (!result || result.ok !== true || !isObject(result.data) || !isObject(result.data.work_order)) {
        return null;
      }
      const order = result.data.work_order;
      if (!isObject(order.status) || typeof order.status.code !== 'string') {
        return null;
      }
      if (order.status.is_closed !== false || !isObject(order.lifecycle)) {
        return { order: order, lifecycle: null };
      }
      const lifecycle = order.lifecycle;
      if (!Array.isArray(lifecycle.statuses) || !isObject(lifecycle.implicit)) {
        return null;
      }
      for (let i = 0; i < lifecycle.statuses.length; i++) {
        const s = lifecycle.statuses[i];
        if (!isObject(s) || typeof s.code !== 'string' || typeof s.name !== 'string' || typeof s.assignee !== 'string') {
          return null;
        }
      }
      const idOf = function (value) {
        return isObject(value) && Number.isSafeInteger(value.id) && value.id >= 1 ? value.id : null;
      };
      const l1 = idOf(order.level1_typology);
      const l2 = idOf(order.level2_typology);
      const l3 = idOf(order.level3_typology);
      const loc = idOf(order.location);
      const assigneeId = order.assignee === null ? null : idOf(order.assignee);
      if (l1 === null || l2 === null || l3 === null || loc === null || (order.assignee !== null && assigneeId === null)
        || !isObject(order.priority) || typeof order.priority.code !== 'string') {
        return null;
      }
      return {
        order: order,
        lifecycle: lifecycle,
        initial: {
          level1_typology_id: l1,
          level2_typology_id: l2,
          level3_typology_id: l3,
          location_id: loc,
          priority: order.priority.code,
          assignee_user_id: assigneeId
        }
      };
    }

    function showReadonly(order) {
      const creator = isObject(order.creator) && typeof order.creator.first_name === 'string' && typeof order.creator.last_names === 'string' ? order.creator : null;
      const list = HM.workOrders;
      readonly.createdBy.textContent = creator && list && typeof list.fullName === 'function' ? list.fullName(creator.first_name, creator.last_names) : DASH;
      readonly.createdAt.textContent = list && typeof list.formatDate === 'function' && typeof order.created_at === 'string' ? list.formatDate(order.created_at) : DASH;
      readonly.description.textContent = typeof order.description === 'string' ? order.description : DASH;
    }

    // Edit mode: every control must show the order's own value; a missing option would otherwise leave a
    // blank select that is later read as a change (a missing technician would become an unassign).
    function editFilled(initialValues) {
      if (level1.value !== String(initialValues.level1_typology_id) || level2.value !== String(initialValues.level2_typology_id)
        || level3.value !== String(initialValues.level3_typology_id) || location.value !== String(initialValues.location_id)
        || priority.value !== initialValues.priority) {
        return false;
      }
      return initialValues.assignee_user_id === null || assignee.value === String(initialValues.assignee_user_id);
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
      st.unassignOption = addOption(assignee, '', copy.unassigned);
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
      if (edit) {
        st.loaded = false;
        st.snapshot = null;
        clearAllErrors();
        cancelButton.label.textContent = copy.cancel;
      }
      showLoading();
      const requests = [
        call('get-location-types', {}),
        call('get-locations', {}),
        call('get-level-1-typologies', {}),
        call('get-users', {}),
        call('get-priorities', {})
      ];
      if (edit) {
        requests.push(call('get-work-order', { id: workOrderId }));
      }
      Promise.all(requests).then(function (results) {
        st.loading = false;
        if (st.closed || token !== st.loadToken) {
          return undefined;
        }
        for (let i = 0; i < results.length; i++) {
          if (outcome(results[i]).kind === 'redirect') {
            return undefined; // the page is leaving for the login page
          }
        }
        let loaded = null;
        if (edit) {
          const failure = results[5] && results[5].ok !== true && results[5].error && typeof results[5].error.code === 'string' ? results[5].error.code : '';
          if (failure === 'WORK_ORDER_NOT_FOUND') {
            showLoadFailure(copy.notFound, false);
            return undefined;
          }
          loaded = editOrderOf(results[5]);
          if (loaded !== null && loaded.lifecycle === null) {
            showLoadFailure(copy.closed, false);
            if (onStale) {
              onStale();
            }
            return undefined;
          }
        }
        const types = listOf(results[0], 'location_types', hasName);
        const locations = listOf(results[1], 'locations', hasLocation);
        const l1 = listOf(results[2], 'level1_typologies', hasName);
        const users = listOf(results[3], 'users', hasPerson);
        const priorities = priorityListOf(results[4]);
        if (types === null || locations === null || l1 === null || users === null || priorities === null || (edit && loaded === null)) {
          showLoadFailure(copy.loadFailed, true);
          return undefined;
        }
        fillOptions(types, locations, l1, users, priorities);
        if (edit) {
          initial = loaded.initial;
          st.lifecycle = loaded.lifecycle;
          st.currentStatus = loaded.order.status.code;
        }
        return applyInitial().then(function () {
          if (st.closed) {
            return;
          }
          if (edit) {
            if (!editFilled(loaded.initial)) {
              showLoadFailure(copy.loadFailed, true);
              return;
            }
            showReadonly(loaded.order);
            refreshStatus(st.currentStatus);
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
          showLoadFailure(copy.loadFailed, true);
        }
      });
    }

    retryButton.addEventListener('click', function () {
      if (!st.loading) {
        loadOptions();
      }
    });
    if (edit) {
      reloadButton.addEventListener('click', function () {
        if (!st.loading && !st.busy) {
          loadOptions();
        }
      });
    }

    st.handle = { close: close };
    current = st;

    doc.body.appendChild(modal);
    modal.style.display = 'block';
    focusNode(dialog);
    loadOptions();
    return st.handle;
  }
}());
