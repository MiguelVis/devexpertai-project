/* Work order detail dialog (feature ui-work-order-detail). Needs auth.js, work-orders.js (the date and name
   helpers: HM.workOrders.formatDate / fullName) and status-history.js (the history component, the shared
   dialog slot and the DOM helpers: HM.statusHistory) loaded first. "Ver" in the list opens it over the list:
   HM.workOrderDetail.open({ workOrderId, trigger }) posts get-work-order { id } once on open and once per
   "Reintentar", then shows every field read-only with textContent, the description verbatim (CSS keeps its
   line breaks) and the status history newest first (HM.statusHistory.render). Branches on error.code only:
   UNAUTHENTICATED stays loading (HM.api.post is leaving for the login page), WORK_ORDER_NOT_FOUND shows the
   not-found text and anything else the fixed error text with "Reintentar"; the server's text is never shown.
   Only one detail or history dialog at a time (HM.statusHistory.claimDialog). Focus goes to the close button
   on open and back to the pressed button on close. The pure helpers are exposed for the node harness.

     HM.workOrderDetail.parse(data) -> view model | null
     HM.workOrderDetail.view(result) -> 'detail' | 'notfound' | 'redirect' | 'error'
     HM.workOrderDetail.open({ workOrderId, trigger }) -> { close() } | null (slot taken or bad id) */
(function () {
  'use strict';

  const HM = window.HM;
  const doc = document;

  const copy = {
    title: 'Parte',
    close: 'Cerrar',
    loading: 'Cargando…',
    error: 'No se pudieron cargar los datos.',
    retry: 'Reintentar',
    notFound: 'No se encontró el parte de trabajo.',
    unassigned: 'Sin asignar',
    history: 'Histórico de cambios'
  };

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

  function personName(value) {
    if (!isObject(value) || typeof value.first_name !== 'string' || typeof value.last_names !== 'string') {
      return null;
    }
    return HM.workOrders.fullName(value.first_name, value.last_names);
  }

  // The view model of a get-work-order body, or null when it is not the documented shape.
  function parse(data) {
    if (!isObject(data) || !isObject(data.work_order)) {
      return null;
    }
    const order = data.work_order;
    if (!Number.isInteger(order.id) || order.id < 1 || typeof order.created_at !== 'string' || typeof order.description !== 'string') {
      return null;
    }
    const status = codeName(order.status);
    const priority = codeName(order.priority);
    const location = nameOf(order.location);
    const level1 = nameOf(order.level1_typology);
    const level2 = nameOf(order.level2_typology);
    const level3 = nameOf(order.level3_typology);
    const creator = personName(order.creator);
    const history = HM.statusHistory.parse(order.status_history);
    if (status === null || priority === null || location === null || level1 === null || level2 === null || level3 === null || creator === null || history === null) {
      return null;
    }
    let assignee = null;
    if (order.assignee !== null) {
      assignee = personName(order.assignee);
      if (assignee === null) {
        return null;
      }
    }
    return {
      id: order.id,
      createdAt: order.created_at,
      status: status,
      priority: priority,
      location: location,
      level1: level1,
      level2: level2,
      level3: level3,
      assignee: assignee,
      creator: creator,
      description: order.description,
      history: history
    };
  }

  // 'detail', 'notfound', 'redirect' (HM.api.post is already leaving for the login page) or 'error'.
  function view(result) {
    if (result && result.ok === true) {
      return parse(result.data) === null ? 'error' : 'detail';
    }
    const code = result && result.error && typeof result.error.code === 'string' ? result.error.code : '';
    if (code === 'UNAUTHENTICATED') {
      return 'redirect';
    }
    return code === 'WORK_ORDER_NOT_FOUND' ? 'notfound' : 'error';
  }

  function open(options) {
    const opts = isObject(options) ? options : {};
    const workOrderId = opts.workOrderId;
    if (!Number.isInteger(workOrderId) || workOrderId < 1) {
      return null;
    }
    const release = HM.statusHistory.claimDialog();
    if (release === null) {
      return null;
    }
    const trigger = opts.trigger || null;
    const st = { busy: false, closed: false };
    const dom = HM.statusHistory.dom;
    const el = dom.el;

    const modal = el('div', 'w3-modal hm-wof-modal hm-wod-modal');
    const dialog = el('div', 'w3-modal-content w3-card-4 hm-wof-dialog hm-wod-dialog');
    dialog.setAttribute('role', 'dialog');
    dialog.setAttribute('aria-modal', 'true');
    dialog.setAttribute('aria-labelledby', 'hm-wod-title');
    dialog.setAttribute('tabindex', '-1');

    const header = el('div', 'hm-wof-header');
    header.appendChild(dom.icon('visibility'));
    const title = el('h2', 'hm-wof-title', copy.title + ' #' + workOrderId);
    title.setAttribute('id', 'hm-wod-title');
    header.appendChild(title);
    const closeButton = el('button', 'hm-wof-close');
    closeButton.setAttribute('type', 'button');
    closeButton.setAttribute('aria-label', copy.close);
    closeButton.appendChild(dom.icon('close'));
    header.appendChild(closeButton);

    const body = el('div', 'hm-wof-body hm-wod-body');
    const loadingNode = el('div', 'hm-state');
    loadingNode.setAttribute('role', 'status');
    const spinner = el('span', 'hm-spinner');
    spinner.setAttribute('aria-hidden', 'true');
    loadingNode.appendChild(spinner);
    loadingNode.appendChild(el('span', null, copy.loading));
    const errorNode = el('div', 'w3-panel hm-panel hm-panel-danger');
    errorNode.setAttribute('role', 'alert');
    errorNode.appendChild(dom.icon('error'));
    errorNode.appendChild(el('span', null, copy.error));
    const retryButton = el('button', 'w3-button w3-white w3-border w3-round hm-retry', copy.retry);
    retryButton.setAttribute('type', 'button');
    errorNode.appendChild(retryButton);
    const notFoundNode = el('div', 'w3-panel hm-panel hm-panel-danger');
    notFoundNode.setAttribute('role', 'alert');
    notFoundNode.appendChild(dom.icon('error'));
    notFoundNode.appendChild(el('span', null, copy.notFound));
    const contentNode = el('div', 'hm-detail');
    body.appendChild(loadingNode);
    body.appendChild(errorNode);
    body.appendChild(notFoundNode);
    body.appendChild(contentNode);

    const footer = el('div', 'hm-wof-footer');
    const footerClose = el('button', 'w3-button w3-white w3-border w3-round hm-wod-close', copy.close);
    footerClose.setAttribute('type', 'button');
    footer.appendChild(footerClose);

    dialog.appendChild(header);
    dialog.appendChild(body);
    dialog.appendChild(footer);
    modal.appendChild(dialog);

    function field(label, valueNode, wide) {
      const wrap = el('div', wide ? 'hm-detail-field hm-detail-field-wide' : 'hm-detail-field');
      wrap.appendChild(el('dt', null, label));
      const dd = el('dd');
      dd.appendChild(valueNode);
      wrap.appendChild(dd);
      return wrap;
    }

    function textNode(text) {
      return el('span', null, text);
    }

    function fill(model) {
      dom.clear(contentNode);      const head = el('div', 'hm-detail-header');
      const who = el('div');
      who.appendChild(el('span', 'hm-wo-id', '#' + model.id));
      who.appendChild(el('span', 'hm-wo-date', HM.workOrders.formatDate(model.createdAt)));
      head.appendChild(who);
      const statusWrap = el('div', 'hm-detail-status');
      statusWrap.appendChild(HM.statusHistory.tag(model.status));
      head.appendChild(statusWrap);
      contentNode.appendChild(head);

      const list = el('dl', 'hm-detail-fields');
      list.appendChild(field('Tipología 1', textNode(model.level1), false));
      list.appendChild(field('Tipología 2', textNode(model.level2), false));
      list.appendChild(field('Tipología 3', textNode(model.level3), false));
      list.appendChild(field('Ubicación', textNode(model.location), false));
      list.appendChild(field('Prioridad', HM.statusHistory.tag(model.priority), false));
      const assigneeNode = model.assignee === null || model.assignee === ''
        ? el('span', 'hm-unassigned', copy.unassigned)
        : textNode(model.assignee);
      list.appendChild(field('Técnico', assigneeNode, false));
      list.appendChild(field('Creado por', textNode(model.creator), false));
      list.appendChild(field('Descripción', el('span', 'hm-detail-description', model.description), true));
      contentNode.appendChild(list);

      const section = el('section', 'hm-detail-history');
      section.appendChild(el('h3', 'hm-detail-section-title', copy.history));
      const historyHost = el('div');
      HM.statusHistory.render(historyHost, model.history);
      section.appendChild(historyHost);
      contentNode.appendChild(section);
    }

    function show(state) {
      loadingNode.hidden = state !== 'loading';
      errorNode.hidden = state !== 'error';
      notFoundNode.hidden = state !== 'notfound';
      contentNode.hidden = state !== 'detail';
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
        dom.focusNode(trigger);
      }
    }

    function settle(result) {
      st.busy = false;
      if (st.closed) {
        return; // late answer of a dialog that was closed meanwhile
      }
      const next = view(result);
      if (next === 'detail') {
        fill(parse(result.data));
        show('detail');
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
    dom.focusNode(closeButton);
    load();
    return { close: close };
  }

  HM.workOrderDetail = { parse: parse, view: view, open: open, copy: copy };
}());
