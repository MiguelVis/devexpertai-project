/* Status history of a work order (feature ui-work-order-detail). Needs auth.js loaded; the date and name
   helpers come from work-orders.js (HM.workOrders.formatDate / fullName), read at call time so the script
   order does not matter. One component shared by the detail dialog (render, work-order-detail.js) and the
   list's "Histórico" dialog (open). Both dialogs share one slot (claimDialog) so only one is open at a
   time, and the detail dialog reuses this file's DOM helpers (dom). The API returns the entries oldest first; the component shows them newest first, in
   cards below 993px and in a table from 993px (CSS picks one). Only the timestamp, the status and the user
   are shown. All API text goes in through textContent; the dialog's copy is fixed client text.

     HM.statusHistory.parse(list) -> [{ changedAt, status: {code, name}, user }] | null
     HM.statusHistory.newestFirst(entries) -> reversed copy
     HM.statusHistory.parseWorkOrder(data) -> { id, history } | null
     HM.statusHistory.view(result) -> 'history' | 'notfound' | 'redirect' | 'error'
     HM.statusHistory.tag(info) -> the status tag span
     HM.statusHistory.render(container, entries)
     HM.statusHistory.open({ workOrderId, trigger }) -> { close() } | null (slot taken or bad id)
     HM.statusHistory.claimDialog() -> release function | null (slot taken)
     HM.statusHistory.dom -> { el, icon, clear, focusNode } */
(function () {
  'use strict';

  const HM = window.HM;
  const doc = document;

  const copy = {
    title: 'Histórico de cambios',
    close: 'Cerrar',
    loading: 'Cargando…',
    error: 'No se pudieron cargar los datos.',
    retry: 'Reintentar',
    notFound: 'No se encontró el parte de trabajo.',
    empty: 'Este parte no tiene cambios de estado registrados.',
    date: 'Fecha',
    status: 'Estado',
    user: 'Usuario'
  };

  // ---------- pure helpers ----------

  function isObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
  }

  function entry(item) {
    if (!isObject(item) || typeof item.changed_at !== 'string' || !isObject(item.status) || !isObject(item.user)) {
      return null;
    }
    if (typeof item.status.code !== 'string' || typeof item.status.name !== 'string') {
      return null;
    }
    if (typeof item.user.first_name !== 'string' || typeof item.user.last_names !== 'string') {
      return null;
    }
    return {
      changedAt: item.changed_at,
      status: { code: item.status.code, name: item.status.name },
      user: HM.workOrders.fullName(item.user.first_name, item.user.last_names)
    };
  }

  // Entries in the order given, or null unless every item has the documented shape. [] is valid.
  function parse(list) {
    if (!Array.isArray(list)) {
      return null;
    }
    const out = [];
    for (let i = 0; i < list.length; i++) {
      const e = entry(list[i]);
      if (e === null) {
        return null;
      }
      out.push(e);
    }
    return out;
  }

  // A reversed copy: the input is left untouched.
  function newestFirst(entries) {
    return entries.slice().reverse();
  }

  function parseWorkOrder(data) {
    if (!isObject(data) || !isObject(data.work_order)) {
      return null;
    }
    const order = data.work_order;
    if (!Number.isInteger(order.id) || order.id < 1) {
      return null;
    }
    const history = parse(order.status_history);
    if (history === null) {
      return null;
    }
    return { id: order.id, history: history };
  }

  // Branches on error.code only: never on the HTTP status and never on the server text.
  function view(result) {
    if (result && result.ok === true) {
      return parseWorkOrder(result.data) === null ? 'error' : 'history';
    }
    const code = result && result.error && typeof result.error.code === 'string' ? result.error.code : '';
    if (code === 'UNAUTHENTICATED') {
      return 'redirect';
    }
    return code === 'WORK_ORDER_NOT_FOUND' ? 'notfound' : 'error';
  }

  // ---------- DOM ----------

  function el(tagName, className, text) {
    const node = doc.createElement(tagName);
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

  function tag(info) {
    const span = el('span', 'w3-tag w3-round hm-tag', info.name);
    span.setAttribute('data-code', info.code);
    return span;
  }

  function cardNode(e) {
    const li = el('li', 'hm-sh-card');
    li.setAttribute('data-code', e.status.code);
    li.appendChild(tag(e.status));
    li.appendChild(el('span', 'hm-sh-date', HM.workOrders.formatDate(e.changedAt)));
    li.appendChild(el('span', 'hm-sh-user', e.user));
    return li;
  }

  function tableNode(list) {
    const wrap = el('div', 'hm-sh-table-wrap');
    const table = el('table', 'hm-sh-table');
    const head = el('tr');
    const labels = [copy.date, copy.status, copy.user];
    for (let i = 0; i < labels.length; i++) {
      const th = el('th', null, labels[i]);
      th.setAttribute('scope', 'col');
      head.appendChild(th);
    }
    const thead = el('thead');
    thead.appendChild(head);
    const tbody = el('tbody');
    for (let i = 0; i < list.length; i++) {
      const tr = el('tr');
      tr.setAttribute('data-code', list[i].status.code);
      const dateCell = el('td');
      dateCell.appendChild(el('span', null, HM.workOrders.formatDate(list[i].changedAt)));
      const statusCell = el('td');
      statusCell.appendChild(tag(list[i].status));
      const userCell = el('td');
      userCell.appendChild(el('span', null, list[i].user));
      tr.appendChild(dateCell);
      tr.appendChild(statusCell);
      tr.appendChild(userCell);
      tbody.appendChild(tr);
    }
    table.appendChild(thead);
    table.appendChild(tbody);
    wrap.appendChild(table);
    return wrap;
  }

  // Clears the container, then adds the newest-first cards and table, or only the empty text.
  function render(container, entries) {
    clear(container);
    if (entries.length === 0) {
      container.appendChild(el('p', 'hm-sh-empty', copy.empty));
      return;
    }
    const list = newestFirst(entries);
    const cards = el('ul', 'hm-sh-cards');
    for (let i = 0; i < list.length; i++) {
      cards.appendChild(cardNode(list[i]));
    }
    container.appendChild(cards);
    container.appendChild(tableNode(list));
  }

  // One slot for the list's dialogs (this history dialog and the detail dialog of work-order-detail.js):
  // claimDialog() returns a release function, or null while another dialog holds the slot.
  let slotTaken = false;

  function claimDialog() {
    if (slotTaken) {
      return null;
    }
    slotTaken = true;
    let released = false;
    return function release() {
      if (!released) {
        released = true;
        slotTaken = false;
      }
    };
  }

  function open(options) {
    const opts = isObject(options) ? options : {};
    const workOrderId = opts.workOrderId;
    if (!Number.isInteger(workOrderId) || workOrderId < 1) {
      return null;
    }
    const release = claimDialog();
    if (release === null) {
      return null;
    }
    const trigger = opts.trigger || null;
    const st = { busy: false, closed: false };

    const modal = el('div', 'w3-modal hm-wof-modal hm-sh-modal');
    const dialog = el('div', 'w3-modal-content w3-card-4 hm-wof-dialog hm-sh-dialog');
    dialog.setAttribute('role', 'dialog');
    dialog.setAttribute('aria-modal', 'true');
    dialog.setAttribute('aria-labelledby', 'hm-sh-title');
    dialog.setAttribute('tabindex', '-1');

    const header = el('div', 'hm-wof-header');
    header.appendChild(icon('history'));
    const title = el('h2', 'hm-wof-title', copy.title + ' - #' + workOrderId);
    title.setAttribute('id', 'hm-sh-title');
    header.appendChild(title);
    const closeButton = el('button', 'hm-wof-close');
    closeButton.setAttribute('type', 'button');
    closeButton.setAttribute('aria-label', copy.close);
    closeButton.appendChild(icon('close'));
    header.appendChild(closeButton);

    const body = el('div', 'hm-wof-body hm-sh-body');
    const loadingNode = el('div', 'hm-state');
    loadingNode.setAttribute('role', 'status');
    const spinner = el('span', 'hm-spinner');
    spinner.setAttribute('aria-hidden', 'true');
    loadingNode.appendChild(spinner);
    loadingNode.appendChild(el('span', null, copy.loading));
    const errorNode = el('div', 'w3-panel hm-panel hm-panel-danger hm-sh-error');
    errorNode.setAttribute('role', 'alert');
    errorNode.appendChild(icon('error'));
    errorNode.appendChild(el('span', null, copy.error));
    const retryButton = el('button', 'w3-button w3-white w3-border w3-round hm-retry', copy.retry);
    retryButton.setAttribute('type', 'button');
    errorNode.appendChild(retryButton);
    const notFoundNode = el('div', 'w3-panel hm-panel hm-panel-danger');
    notFoundNode.setAttribute('role', 'alert');
    notFoundNode.appendChild(icon('error'));
    notFoundNode.appendChild(el('span', null, copy.notFound));
    const historyNode = el('div', 'hm-sh-history');
    body.appendChild(loadingNode);
    body.appendChild(errorNode);
    body.appendChild(notFoundNode);
    body.appendChild(historyNode);

    const footer = el('div', 'hm-wof-footer');
    const footerClose = el('button', 'w3-button w3-white w3-border w3-round hm-sh-close', copy.close);
    footerClose.setAttribute('type', 'button');
    footer.appendChild(footerClose);

    dialog.appendChild(header);
    dialog.appendChild(body);
    dialog.appendChild(footer);
    modal.appendChild(dialog);

    function show(state) {
      loadingNode.hidden = state !== 'loading';
      errorNode.hidden = state !== 'error';
      notFoundNode.hidden = state !== 'notfound';
      historyNode.hidden = state !== 'history';
      if (state === 'loading') {
        dialog.setAttribute('aria-busy', 'true');
      } else {
        dialog.removeAttribute('aria-busy');
      }
    }

    function close() {
      if (st.closed) {
        return;
      }
      st.closed = true;
      if (modal.parentNode === doc.body) {
        doc.body.removeChild(modal);
      }
      release();
      if (trigger && trigger.isConnected !== false) {
        focusNode(trigger);
      }
    }

    function settle(result) {
      st.busy = false;
      if (st.closed) {
        return; // late answer of a dialog that was closed meanwhile
      }
      const next = view(result);
      if (next === 'history') {
        render(historyNode, parseWorkOrder(result.data).history);
        show('history');
      } else if (next === 'notfound') {
        show('notfound');
      } else if (next === 'error') {
        show('error');
      }
      // 'redirect': stay in the loading state while the page leaves for the login page.
    }

    function load() {
      if (st.busy || st.closed) {
        return;
      }
      st.busy = true;
      show('loading');
      let pending;
      try {
        pending = HM.api.post('get-work-order', { id: workOrderId });
      } catch (e) {
        pending = Promise.reject(e);
      }
      Promise.resolve(pending).then(
        function (result) {
          settle(result);
        },
        function () {
          settle(null);
        }
      );
    }

    closeButton.addEventListener('click', close);
    footerClose.addEventListener('click', close);
    retryButton.addEventListener('click', load);
    modal.addEventListener('keydown', function (event) {
      if (event && event.key === 'Escape') {
        close();
      }
    });
    modal.addEventListener('click', function (event) {
      if (event && event.target === modal) {
        close();
      }
    });

    doc.body.appendChild(modal);
    modal.style.display = 'block';
    focusNode(closeButton);
    load();
    return { close: close };
  }

  HM.statusHistory = {
    parse: parse,
    newestFirst: newestFirst,
    parseWorkOrder: parseWorkOrder,
    view: view,
    tag: tag,
    render: render,
    open: open,
    claimDialog: claimDialog,
    dom: { el: el, icon: icon, clear: clear, focusNode: focusNode },
    copy: copy
  };
}());
