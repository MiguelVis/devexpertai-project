/* Work order detail page (feature ui-work-order-detail). Needs auth.js, work-orders.js (the date and name
   helpers: HM.workOrders.formatDate / fullName) and status-history.js (the history component, HM.statusHistory)
   loaded first. The page is work-order.html?id=<id>: it posts get-work-order { id } once at load and once per
   "Reintentar", then shows every field read-only with textContent, the description verbatim (CSS keeps its
   line breaks) and the status history newest first. Branches on error.code only: UNAUTHENTICATED stays
   loading (HM.api.post is leaving for the login page), WORK_ORDER_NOT_FOUND shows the not-found text and
   anything else the fixed error text with "Reintentar"; the server's text is never shown. A missing or malformed
   id shows the not-found text without a request. The pure helpers are exposed for the node harness; the DOM
   wiring runs only when the page has #detail-content. */
(function () {
  'use strict';

  const HM = window.HM;

  const ID_QUERY = /^\?id=([1-9]\d*)$/;

  function isObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
  }

  // The id of location.search ("?id=12") or null for anything else (extra parameters included).
  function parseId(search) {
    if (typeof search !== 'string') {
      return null;
    }
    const match = ID_QUERY.exec(search);
    if (match === null) {
      return null;
    }
    const id = Number(match[1]);
    return Number.isSafeInteger(id) ? id : null;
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

  HM.workOrderDetail = { parseId: parseId, parse: parse, view: view };

  const content = document.getElementById('detail-content');
  if (!content) {
    return;
  }

  const loading = document.getElementById('detail-loading');
  const errorPanel = document.getElementById('detail-error');
  const notFound = document.getElementById('detail-notfound');
  const retry = document.getElementById('detail-retry');
  let busy = false;

  function show(state) {
    loading.hidden = state !== 'loading';
    errorPanel.hidden = state !== 'error';
    notFound.hidden = state !== 'notfound';
    content.hidden = state !== 'detail';
  }

  function clear(node) {
    while (node.firstChild) {
      node.removeChild(node.firstChild);
    }
  }

  function setText(id, text) {
    document.getElementById(id).textContent = text;
  }

  function setNode(id, node) {
    const target = document.getElementById(id);
    clear(target);
    target.appendChild(node);
  }

  function fill(model) {
    setText('detail-id', '#' + model.id);
    setText('detail-date', HM.workOrders.formatDate(model.createdAt));
    setNode('detail-status', HM.statusHistory.tag(model.status));
    setText('detail-level1', model.level1);
    setText('detail-level2', model.level2);
    setText('detail-level3', model.level3);
    setText('detail-location', model.location);
    setNode('detail-priority', HM.statusHistory.tag(model.priority));
    const assignee = document.getElementById('detail-assignee');
    clear(assignee);
    if (model.assignee === null || model.assignee === '') {
      const none = document.createElement('span');
      none.classList.add('hm-unassigned');
      none.textContent = 'Sin asignar';
      assignee.appendChild(none);
    } else {
      assignee.textContent = model.assignee;
    }
    setText('detail-creator', model.creator);
    setText('detail-description', model.description);
    HM.statusHistory.render(document.getElementById('detail-history'), model.history);
  }

  function settle(result) {
    const next = view(result);
    if (next === 'detail') {
      fill(parse(result.data));
      show('detail');
    } else if (next === 'notfound') {
      show('notfound');
    } else if (next === 'error') {
      show('error');
    }
    // 'redirect': stay in the loading state while the page leaves.
  }

  const id = parseId(window.location.search);

  function load() {
    if (busy) {
      return;
    }
    busy = true;
    show('loading');
    let pending;
    try {
      pending = HM.api.post('get-work-order', { id: id });
    } catch (e) {
      pending = Promise.reject(e);
    }
    Promise.resolve(pending).then(
      function (result) {
        busy = false;
        settle(result);
      },
      function () {
        busy = false;
        show('error');
      }
    );
  }

  retry.addEventListener('click', load);

  if (id === null) {
    show('notfound');
  } else {
    load();
  }
}());
