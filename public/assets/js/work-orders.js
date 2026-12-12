/* Work order list (feature ui-work-order-list). Needs auth.js loaded first.
   HM.workOrders.parse / view / formatDate / fullName are pure (no DOM), so the node harness can test
   them; the DOM wiring runs only when the page has #list-content. The rows are exactly what
   get-work-orders returned, in the order returned: nothing is sorted, filtered or recomputed here, and
   the status / priority names are the API's. The error panel's copy is fixed text in work-orders.html.
   Both "Nuevo parte" buttons ([data-action="new-manual"]) open HM.workOrderForm (work-order-form.js,
   loaded before this file) and the list reloads after a save. The row buttons ("Ver" and "Histórico")
   have no listener of their own: one delegated click listener on #list-content reads their data-action;
   Ver opens the detail dialog (HM.workOrderDetail, work-order-detail.js) and Histórico opens the history
   dialog (HM.statusHistory, status-history.js), both loaded before this file. Both buttons carry a title
   (tooltip) equal to their aria-label. The floating button is not touched here (ui-ai-prefill wires it). */
(function () {
  'use strict';

  const HM = window.HM;

  const ISO_UTC = /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/;
  const DASH = '\u2014';

  function pad(n) {
    return n < 10 ? '0' + n : String(n);
  }

  // "dd/mm/yyyy HH:mm" in the browser's local time from the API's UTC value; DASH for anything else.
  function formatDate(iso) {
    if (typeof iso !== 'string' || !ISO_UTC.test(iso)) {
      return DASH;
    }
    const d = new Date(iso);
    // An impossible day (2026-02-30) rolls over in some engines: the UTC round trip rejects it.
    if (Number.isNaN(d.getTime()) || d.toISOString().slice(0, 19) + 'Z' !== iso) {
      return DASH;
    }
    return pad(d.getDate()) + '/' + pad(d.getMonth() + 1) + '/' + d.getFullYear() + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
  }

  function fullName(first, last) {
    return (String(first) + ' ' + String(last)).trim();
  }

  function isObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
  }

  function codeName(value) {
    if (!isObject(value) || typeof value.code !== 'string' || typeof value.name !== 'string') {
      return null;
    }
    return { code: value.code, name: value.name };
  }

  function nameOf(value) {
    return isObject(value) && typeof value.name === 'string' ? value.name : null;
  }

  function row(item) {
    if (!isObject(item) || !Number.isInteger(item.id) || item.id < 1 || typeof item.created_at !== 'string') {
      return null;
    }
    const status = codeName(item.status);
    const priority = codeName(item.priority);
    const location = nameOf(item.location);
    const l1 = nameOf(item.level1_typology);
    const l2 = nameOf(item.level2_typology);
    const l3 = nameOf(item.level3_typology);
    if (status === null || priority === null || location === null || l1 === null || l2 === null || l3 === null) {
      return null;
    }
    let assignee = null;
    if (item.assignee !== null) {
      if (!isObject(item.assignee) || typeof item.assignee.first_name !== 'string' || typeof item.assignee.last_names !== 'string') {
        return null;
      }
      assignee = fullName(item.assignee.first_name, item.assignee.last_names);
    }
    return {
      id: item.id,
      createdAt: item.created_at,
      // Only an explicit false is open: a missing or non-boolean flag is treated as closed (no Editar).
      closed: item.status.is_closed !== false,
      status: status,
      priority: priority,
      location: location,
      type: l1 + ' / ' + l2 + ' / ' + l3,
      assignee: assignee
    };
  }

  // Plain view rows (same order) or null when the body is not the documented shape.
  function parse(data) {
    if (!isObject(data) || !Array.isArray(data.work_orders)) {
      return null;
    }
    const out = [];
    for (let i = 0; i < data.work_orders.length; i++) {
      const r = row(data.work_orders[i]);
      if (r === null) {
        return null;
      }
      out.push(r);
    }
    return out;
  }

  // 'list', 'empty', 'redirect' (HM.api.post is already leaving for the login page) or 'error'.
  // Branches on error.code only: never on the HTTP status and never on the server text.
  function view(result) {
    if (result && result.ok === true) {
      const rows = parse(result.data);
      if (rows === null) {
        return 'error';
      }
      return rows.length === 0 ? 'empty' : 'list';
    }
    const code = result && result.error && typeof result.error.code === 'string' ? result.error.code : '';
    return code === 'UNAUTHENTICATED' ? 'redirect' : 'error';
  }

  HM.workOrders = { parse: parse, view: view, formatDate: formatDate, fullName: fullName };

  const content = document.getElementById('list-content');
  if (!content) {
    return;
  }

  const loading = document.getElementById('list-loading');
  const errorPanel = document.getElementById('list-error');
  const empty = document.getElementById('list-empty');
  const retry = document.getElementById('list-retry');
  const count = document.getElementById('list-count');
  const cards = document.getElementById('list-cards');
  const rows = document.getElementById('list-rows');
  let busy = false;
  let reloadPending = false; // a save finished while a load was in flight: load once more when it settles
  let waiters = [];          // resolvers of the reloadAfterSave promises waiting for that queued load

  function show(state) {
    loading.hidden = state !== 'loading';
    errorPanel.hidden = state !== 'error';
    empty.hidden = state !== 'empty';
    content.hidden = state !== 'list';
    if (state !== 'list') {
      count.hidden = true;
    }
  }

  function clear(node) {
    while (node.firstChild) {
      node.removeChild(node.firstChild);
    }
  }

  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) {
      node.classList.add(className);
    }
    if (text !== undefined) {
      node.textContent = text;
    }
    return node;
  }

  function tag(info) {
    const span = el('span', 'w3-tag', info.name);
    span.classList.add('w3-round');
    span.classList.add('hm-tag');
    span.setAttribute('data-code', info.code);
    return span;
  }

  function assigneeNode(r) {
    if (r.assignee === null || r.assignee === '') {
      return el('span', 'hm-unassigned', 'Sin asignar');
    }
    return el('span', null, r.assignee);
  }

  function viewButton(r) {
    const button = el('button', 'hm-row-button');
    button.setAttribute('type', 'button');
    button.setAttribute('data-action', 'view-work-order');
    button.setAttribute('data-work-order-id', String(r.id));
    button.setAttribute('aria-label', 'Ver parte #' + r.id);
    button.setAttribute('title', 'Ver parte #' + r.id);
    const icon = el('span', 'material-symbols-outlined', 'visibility');
    icon.setAttribute('aria-hidden', 'true');
    button.appendChild(icon);
    return button;
  }

  function historyButton(r) {
    const button = el('button', 'hm-row-button');
    button.setAttribute('type', 'button');
    button.setAttribute('data-action', 'view-history');
    button.setAttribute('data-work-order-id', String(r.id));
    button.setAttribute('aria-label', 'Histórico del parte #' + r.id);
    button.setAttribute('title', 'Histórico del parte #' + r.id);
    const icon = el('span', 'material-symbols-outlined', 'history');
    icon.setAttribute('aria-hidden', 'true');
    button.appendChild(icon);
    return button;
  }

  function editButton(r) {
    const button = el('button', 'hm-row-button');
    button.setAttribute('type', 'button');
    button.setAttribute('data-action', 'edit-work-order');
    button.setAttribute('data-work-order-id', String(r.id));
    button.setAttribute('aria-label', 'Editar parte #' + r.id);
    button.setAttribute('title', 'Editar parte #' + r.id);
    const icon = el('span', 'material-symbols-outlined', 'edit');
    icon.setAttribute('aria-hidden', 'true');
    button.appendChild(icon);
    return button;
  }

  function line(label, valueNode) {
    const p = el('p', 'hm-wo-line');
    p.appendChild(el('span', 'hm-wo-label', label));
    p.appendChild(valueNode);
    return p;
  }

  function card(r) {
    const li = el('li', 'hm-wo-card');
    li.setAttribute('data-work-order-id', String(r.id));
    const head = el('div', 'hm-wo-card-head');
    const who = el('div');
    who.appendChild(el('span', 'hm-wo-id', '#' + r.id));
    who.appendChild(el('span', 'hm-wo-date', formatDate(r.createdAt)));
    const tags = el('div', 'hm-wo-tags');
    tags.appendChild(tag(r.priority));
    tags.appendChild(tag(r.status));
    head.appendChild(who);
    head.appendChild(tags);
    li.appendChild(head);
    li.appendChild(line('Ubicación', el('span', null, r.location)));
    li.appendChild(line('Tipo', el('span', null, r.type)));
    li.appendChild(line('Técnico', assigneeNode(r)));
    const foot = el('div', 'hm-wo-card-foot');
    foot.appendChild(viewButton(r));
    foot.appendChild(historyButton(r));
    if (!r.closed) {
      foot.appendChild(editButton(r));
    }
    li.appendChild(foot);
    return li;
  }

  function tableRow(r) {
    const tr = el('tr');
    tr.setAttribute('data-work-order-id', String(r.id));
    function cell(child) {
      const td = el('td');
      td.appendChild(child);
      tr.appendChild(td);
      return td;
    }
    cell(el('span', 'hm-wo-id', '#' + r.id));
    cell(el('span', null, formatDate(r.createdAt)));
    cell(tag(r.priority));
    cell(el('span', null, r.location));
    cell(el('span', null, r.type));
    cell(assigneeNode(r));
    cell(tag(r.status));
    const actions = cell(viewButton(r));
    actions.classList.add('hm-wo-actions');
    actions.appendChild(historyButton(r));
    if (!r.closed) {
      actions.appendChild(editButton(r));
    }
    return tr;
  }

  function render(list) {
    clear(cards);
    clear(rows);
    for (let i = 0; i < list.length; i++) {
      cards.appendChild(card(list[i]));
      rows.appendChild(tableRow(list[i]));
    }
    count.textContent = String(list.length);
    count.setAttribute('aria-label', list.length + ' partes');
  }

  function settle(result) {
    const next = view(result);
    if (next === 'list') {
      const list = parse(result.data);
      render(list);
      show('list');
      count.hidden = false;
    } else if (next === 'empty') {
      clear(cards);
      clear(rows);
      show('empty');
    } else if (next === 'error') {
      show('error');
    }
    // 'redirect': stay in the loading state while the page leaves.
  }

  function load() {
    if (busy) {
      return Promise.resolve();
    }
    busy = true;
    show('loading');
    let pending;
    try {
      pending = HM.api.post('get-work-orders', {});
    } catch (e) {
      pending = Promise.reject(e);
    }
    // Resolves when this load has been shown (never rejects), after starting a queued reload if any.
    return Promise.resolve(pending).then(
      function (result) {
        busy = false;
        settle(result);
        loadAgain();
      },
      function () {
        busy = false;
        show('error');
        loadAgain();
      }
    ).then(undefined, function () {
      busy = false;
    });
  }

  function loadAgain() {
    if (reloadPending) {
      reloadPending = false;
      const waiting = waiters;
      waiters = [];
      load().then(function () {
        for (let i = 0; i < waiting.length; i++) {
          waiting[i]();
        }
      });
    }
  }

  // Called after the form saved a work order: the new order must not be missing from the list.
  // Returns a promise resolved when the reload that includes the save has finished (also when it had
  // to be queued behind a running load); it never rejects.
  function reloadAfterSave() {
    if (busy) {
      reloadPending = true;
      return new Promise(function (resolve) {
        waiters.push(resolve);
      });
    }
    return load();
  }

  // Walks the fake-DOM-friendly children tree for the row button with this data-action and id.
  function findRowButton(node, action, id) {
    const kids = node.children || [];
    for (let i = 0; i < kids.length; i++) {
      const child = kids[i];
      if (child.tagName === 'BUTTON' && child.getAttribute('data-action') === action && child.getAttribute('data-work-order-id') === String(id)) {
        return child;
      }
      const found = findRowButton(child, action, id);
      if (found) {
        return found;
      }
    }
    return null;
  }

  // Focus after a reload: the row's button for this action in the same layout ('cards' or 'table'); if it is
  // gone (the order closed) the row's Ver button; when the list shows its error panel the old rows are hidden,
  // so the retry button; when the row vanished too, the first "Nuevo parte" button. Returns the focused node
  // or null.
  function focusAction(action, id, kind) {
    const container = kind === 'table' ? rows : cards;
    let target = null;
    if (!errorPanel.hidden) {
      target = retry;
    } else {
      target = findRowButton(container, action, id) || findRowButton(container, 'view-work-order', id);
    }
    if (!target && newButtons.length > 0) {
      target = newButtons[0];
    }
    if (target && typeof target.focus === 'function') {
      target.focus();
    }
    return target || null;
  }

  function editedRow(id, kind) {
    reloadAfterSave().then(function () {
      focusAction('edit-work-order', id, kind);
    });
  }

  retry.addEventListener('click', function () {
    load();
  });

  // The static container is the only listener; the buttons are rebuilt on every load.
  content.addEventListener('click', function (event) {
    const target = event && event.target;
    const button = target && typeof target.closest === 'function' ? target.closest('button[data-action]') : null;
    if (!button) {
      return;
    }
    const raw = button.getAttribute('data-work-order-id');
    if (raw === null || !/^[1-9]\d*$/.test(raw) || !Number.isSafeInteger(Number(raw))) {
      return;
    }
    const id = Number(raw);
    const action = button.getAttribute('data-action');
    if (action === 'view-work-order') {
      if (HM.workOrderDetail) {
        HM.workOrderDetail.open({ workOrderId: id, trigger: button });      }
    } else if (action === 'view-history' && HM.statusHistory) {
      HM.statusHistory.open({ workOrderId: id, trigger: button });
    } else if (action === 'edit-work-order' && HM.workOrderForm) {
      // Both layouts are always in the DOM: remember which one the click came from for the focus afterwards.
      const kind = typeof button.closest === 'function' && button.closest('tr') ? 'table' : 'cards';
      HM.workOrderForm.open({
        mode: 'edit',
        workOrderId: id,
        trigger: button,
        onSaved: function () {
          editedRow(id, kind);
        },
        onStale: function () {
          reloadAfterSave();
        }
      });
    }
  });

  HM.workOrders.focusAction = focusAction;

  const newButtons = document.querySelectorAll('[data-action="new-manual"]');
  for (let i = 0; i < newButtons.length; i++) {
    const trigger = newButtons[i];
    trigger.addEventListener('click', function () {
      if (HM.workOrderForm) {
        HM.workOrderForm.open({ mode: 'create', trigger: trigger, onSaved: reloadAfterSave });
      }
    });
  }

  HM.workOrders.load = load;
  HM.workOrders.reloadAfterSave = reloadAfterSave;
  load();
}());
