/* Dashboard (feature ui-dashboard). Needs auth.js loaded first.
   HM.dashboard.parse / view / tileMeta are pure (no DOM), so the node harness can test them; the DOM
   wiring runs only when the page has #dashboard-tiles. The tiles are exactly what
   get-work-orders-summary returned, in the order returned: nothing is sorted, summed or recomputed
   here, and the names shown are the API's. The error panel's copy is fixed text in index.html. */
(function () {
  'use strict';

  const HM = window.HM;

  // Icon and tone per status / priority code (DESIGN.md tokens; the tone drives the CSS top border).
  const META = {
    PENDING: { icon: 'schedule', tone: 'PENDING' },
    ASSIGNED: { icon: 'person', tone: 'ASSIGNED' },
    SOLVING: { icon: 'build', tone: 'SOLVING' },
    SOLVED: { icon: 'check_circle', tone: 'SOLVED' },
    CANCELLED: { icon: 'cancel', tone: 'CANCELLED' },
    HIGH: { icon: 'priority_high', tone: 'HIGH' },
    MEDIUM: { icon: 'remove', tone: 'MEDIUM' },
    LOW: { icon: 'arrow_downward', tone: 'LOW' }
  };
  const NEUTRAL = { icon: 'label', tone: 'neutral' };

  // Icon and tone for a code; an unknown code gets the neutral icon and never fails.
  function tileMeta(code) {
    if (typeof code === 'string' && Object.prototype.hasOwnProperty.call(META, code)) {
      return { icon: META[code].icon, tone: META[code].tone };
    }
    return { icon: NEUTRAL.icon, tone: NEUTRAL.tone };
  }

  function entries(list) {
    if (!Array.isArray(list)) {
      return null;
    }
    const out = [];
    for (let i = 0; i < list.length; i++) {
      const item = list[i];
      if (item === null || typeof item !== 'object' || Array.isArray(item)) {
        return null;
      }
      if (typeof item.code !== 'string' || typeof item.name !== 'string' || !Number.isInteger(item.count) || item.count < 0) {
        return null;
      }
      out.push({ code: item.code, name: item.name, count: item.count });
    }
    return out;
  }

  // {status, priority} (copies, same order) or null when the body is not the documented shape.
  function parse(data) {
    if (data === null || typeof data !== 'object') {
      return null;
    }
    const status = entries(data.by_status);
    const priority = entries(data.open_by_priority);
    if (status === null || priority === null) {
      return null;
    }
    return { status: status, priority: priority };
  }

  // 'tiles', 'redirect' (HM.api.post is already leaving for the login page) or 'error'.
  // Branches on error.code only: never on the HTTP status and never on the server text.
  function view(result) {
    if (result && result.ok === true) {
      return parse(result.data) !== null ? 'tiles' : 'error';
    }
    const code = result && result.error && typeof result.error.code === 'string' ? result.error.code : '';
    return code === 'UNAUTHENTICATED' ? 'redirect' : 'error';
  }

  HM.dashboard = { parse: parse, view: view, tileMeta: tileMeta };

  const tiles = document.getElementById('dashboard-tiles');
  if (!tiles) {
    return;
  }

  const loading = document.getElementById('dashboard-loading');
  const errorPanel = document.getElementById('dashboard-error');
  const retry = document.getElementById('dashboard-retry');
  const statusList = document.getElementById('tiles-status');
  const priorityList = document.getElementById('tiles-priority');
  let busy = false;

  function show(state) {
    loading.hidden = state !== 'loading';
    errorPanel.hidden = state !== 'error';
    tiles.hidden = state !== 'tiles';
  }

  function clear(list) {
    while (list.firstChild) {
      list.removeChild(list.firstChild);
    }
  }

  function render(list, items) {
    clear(list);
    for (let i = 0; i < items.length; i++) {
      const item = items[i];
      const meta = tileMeta(item.code);
      const tile = document.createElement('li');
      tile.classList.add('hm-tile');
      tile.setAttribute('data-code', item.code);
      const label = document.createElement('span');
      label.classList.add('hm-tile-label');
      label.textContent = item.name;
      const icon = document.createElement('span');
      icon.classList.add('material-symbols-outlined');
      icon.setAttribute('aria-hidden', 'true');
      icon.textContent = meta.icon;
      const count = document.createElement('span');
      count.classList.add('hm-tile-count');
      count.textContent = String(item.count);
      tile.appendChild(label);
      tile.appendChild(icon);
      tile.appendChild(count);
      list.appendChild(tile);
    }
  }

  function settle(result) {
    const next = view(result);
    if (next === 'tiles') {
      const parsed = parse(result.data);
      render(statusList, parsed.status);
      render(priorityList, parsed.priority);
      show('tiles');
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
      pending = HM.api.post('get-work-orders-summary', {});
    } catch (e) {
      pending = Promise.reject(e);
    }
    return Promise.resolve(pending).then(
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

  retry.addEventListener('click', function () {
    load();
  });

  HM.dashboard.load = load;
  load();
}());
