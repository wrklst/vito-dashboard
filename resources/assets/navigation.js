/* Dashboard for VitoDeploy — runs on Vito's own pages.
 *
 * It adds an entry "Dashboard" at the top of Vito's main navigation, with the number of things to do: red when
 * something is urgent. The entry opens the plugin's page inside Vito's layout, in place of the page's content. The
 * page runs in a frame of its own address, so neither side's styles or scripts can disturb the other.
 *
 * From Vito 4.4 on, Vito shows the entry itself (data-native): it leads to the plugin's own page, and this script
 * only adds the icon and the number and opens the page inside the layout instead. If the script fails, the entry
 * still works.
 *
 * Up to Vito 4.3 there is no place for plugins in the navigation. The entry is then put in place after each render
 * and borrows the markup of Vito's own entries to look native. If Vito's markup changes and the navigation is not
 * found, nothing happens: the page stays reachable at its own address and from the Features of every server. */
(() => {
  'use strict';

  const me = document.currentScript;
  if (!me || window.__vitoDashboard) return;
  window.__vitoDashboard = true;

  const OVERVIEW = me.dataset.overview;
  const PAGE = me.dataset.page;
  const SUMMARY = me.dataset.summary;
  const NATIVE = me.hasAttribute('data-native');
  const PARAM = 'attention';
  // The pages of these plugins open the same way. Only one can be shown.
  const SIBLINGS = ['wordpress-overview', 'docker-overview', 'ssh-access', 'site-monitor'];
  const SIBLING_ITEMS = '[data-wordpress-overview-item], [data-docker-overview-item], [data-ssh-access-item], [data-site-monitor-item]';
  const ITEM = 'data-vito-dashboard-item';
  const HOST = 'vito-dashboard-host';
  const OPEN = 'vito-dashboard-open';
  const ALL = 'all';
  let summary = null; // {urgent, todo} once known
  let summaryAt = 0;
  let scheduled = false;

  // A list with a check mark, drawn for this plugin in the manner of Vito's outlined icons.
  const ICON =
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6l2 2 3-4M3 17l2 2 3-4M12 6h9M12 12h9M12 18h9"/></svg>';

  const STYLE = `
html.${OPEN} main[data-slot="sidebar-inset"] > :not(header):not(#${HOST}) { display: none !important; }
#${HOST} { display: flex; flex: 1 1 auto; min-height: 0; }
#${HOST} > iframe { flex: 1 1 auto; width: 100%; height: calc(100svh - 3rem); border: 0; background: transparent; }
[${ITEM}] a { position: relative; }
[${ITEM}] svg { width: 1rem !important; height: 1rem !important; flex: none; }
[${ITEM}="main"] [data-label] { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
[${ITEM}="main"] [data-count] { position: absolute; top: 1px; right: 1px; min-width: 14px; height: 14px; padding: 0 3px; border-radius: 999px;
  background: #71717a; color: #fff; font: 600 9px/14px ui-sans-serif, system-ui, sans-serif; text-align: center; pointer-events: none; }
[${ITEM}] [data-count][data-urgent] { background: #dc2626; }
[${ITEM}] [data-count]:empty { display: none; }`;

  /** What is open: "all" or null. */
  function opened() {
    return new URLSearchParams(location.search).get(PARAM) === null ? null : ALL;
  }

  function path(link) {
    return new URL(link.href, location.href).pathname.replace(/\/+$/, '');
  }

  /** The entry Vito shows for the plugin (from 4.4 on): the one that leads to the page. */
  function nativeEntry() {
    const page = new URL(PAGE, location.href).pathname;
    for (const link of document.querySelectorAll('ul[data-slot="sidebar-menu"] a[href]')) {
      if (path(link) === page) return link.closest('li');
    }
    return null;
  }

  /** The entry of Vito's navigation whose address is the wanted one; ours goes right before it (up to 4.3). */
  function entry(wanted) {
    for (const link of document.querySelectorAll('ul[data-slot="sidebar-menu"] a[data-slot="sidebar-menu-button"]')) {
      if (path(link) === wanted && !link.closest(`[${ITEM}]`) && !link.closest(SIBLING_ITEMS)) {
        return link.closest('li');
      }
    }
    return null;
  }

  function withParam(value) {
    const url = new URL(location.href);
    value === null ? url.searchParams.delete(PARAM) : url.searchParams.set(PARAM, value);
    if (value !== null) SIBLINGS.forEach((other) => url.searchParams.delete(other));
    return url.pathname + url.search + url.hash;
  }

  function onClick(event) {
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) return;
    event.preventDefault();
    event.stopPropagation();
    open(event.currentTarget.dataset.opens);
  }

  /** Vito's own entry, with the plugin's icon, the number and the click that opens the page in place (from 4.4 on). */
  function nativeItem(kind) {
    const item = nativeEntry();
    const link = item && item.querySelector('a');
    if (!link) return null;
    if (item.getAttribute(ITEM) !== kind) item.setAttribute(ITEM, kind);
    // Vito offers plugins only Lucide icons; the entry gets the plugin's own in place of the stand-in.
    if (!link.querySelector('svg[data-vito-dashboard-icon]')) {
      const stand = link.querySelector('svg');
      const icon = ICON.replace('<svg ', '<svg data-vito-dashboard-icon ');
      if (stand) stand.outerHTML = icon;
      else link.insertAdjacentHTML('afterbegin', icon);
    }
    if (!link.querySelector('[data-count]')) link.insertAdjacentHTML('beforeend', '<span data-count></span>');
    // React may put a new element in its place; that one gets the click, too.
    if (!link.__vitoDashboard) {
      link.__vitoDashboard = true;
      link.addEventListener('click', onClick);
    }
    return item;
  }

  /** Up to Vito 4.3: a copy of one of Vito's entries, made into ours and put right before it. */
  function createItem(kind, next) {
    const item = next.cloneNode(true);
    item.setAttribute(ITEM, kind);
    item.hidden = false;
    const link = item.querySelector('a');
    if (!link) return null;
    link.removeAttribute('data-state');
    link.title = 'Dashboard';
    link.setAttribute('aria-label', 'Dashboard');
    // Only the icon takes up room, as in Vito's own entries.
    link.innerHTML = `${ICON}<span data-label>Dashboard</span><span data-count></span>`;
    link.addEventListener('click', onClick);
    next.before(item);
    return item;
  }

  /** Find or make the entry and keep it up to date. value: what the entry opens. next: up to 4.3, Vito's entry ours precedes. */
  function addEntry(kind, next, value) {
    let item;

    if (NATIVE) {
      item = nativeItem(kind);
    } else if (next && next.parentElement) {
      item = next.parentElement.querySelector(`[${ITEM}="${kind}"]`) || createItem(kind, next);
    }
    if (!item || !item.parentElement) return;

    const list = item.parentElement;
    // Only real changes are written: this runs after every change to the page, and writing would be one.
    const link = item.querySelector('a');
    if (!link) return;
    const active = String(opened() === value);
    if (link.dataset.opens !== value) link.dataset.opens = value;
    // The page's own address, not this one with a parameter: the scripts of the other plugins look for Vito's
    // entries by their path and would take ours for the entry of the page it is on.
    if (link.getAttribute('href') !== PAGE) link.setAttribute('href', PAGE);
    if (link.dataset.active !== active) link.dataset.active = active;

    const count = item.querySelector('[data-count]');
    const total = summary ? summary.urgent + summary.todo : 0;
    const number = total > 99 ? '99+' : total > 0 ? String(total) : '';
    if (count && count.textContent !== number) count.textContent = number;
    if (count && count.hasAttribute('data-urgent') !== Boolean(summary && summary.urgent)) count.toggleAttribute('data-urgent');

    // While the overview is open, the entry of the page underneath is not the active one.
    if (opened() === value) {
      for (const other of list.querySelectorAll('a[data-active="true"]')) {
        if (other !== link) {
          other.dataset.active = 'false';
          other.dataset.vitoDashboardWasActive = '';
        }
      }
    } else {
      for (const other of list.querySelectorAll('a[data-vito-dashboard-was-active]')) {
        other.dataset.active = 'true';
        delete other.dataset.vitoDashboardWasActive;
      }
    }
  }

  function addEntries() {
    if (NATIVE) {
      addEntry('main', null, ALL);
      return;
    }
    // At the top of the list that holds Sites. The logo above it is a list of its own and leads to the servers too.
    const sites = entry('/sites');
    addEntry('main', sites && sites.parentElement.firstElementChild, ALL);
  }

  function open(value) {
    // The Backups pages belong to another plugin by their address, whatever its parameters say.
    if (/\/backups\/*$/.test(location.pathname)) {
      location.assign(`/servers?${PARAM}=${value}`);
      return;
    }
    if (opened() !== value) history.pushState(history.state, '', withParam(value));
    render();
  }

  /** Show or remove the frame, depending on the address. */
  function render() {
    const main = document.querySelector('main[data-slot="sidebar-inset"]');
    let host = document.getElementById(HOST);
    const value = opened();

    if (value !== null && main) {
      const src = OVERVIEW;
      if (host && host.dataset.src !== src) {
        host.remove();
        host = null;
      }
      if (!host) {
        host = document.createElement('div');
        host.id = HOST;
        host.dataset.src = src;
        const frame = document.createElement('iframe');
        frame.title = 'Dashboard';
        frame.src = src;
        host.append(frame);
        const header = main.querySelector(':scope > header');
        header ? header.after(host) : main.prepend(host);
      }
      document.documentElement.classList.add(OPEN);
    } else {
      if (host) host.remove();
      document.documentElement.classList.remove(OPEN);
    }

    addEntries();
  }

  async function loadSummary() {
    if (Date.now() - summaryAt < 60000) return;
    summaryAt = Date.now();
    try {
      const response = await fetch(SUMMARY, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      if (!response.ok || !(response.headers.get('content-type') || '').includes('json')) return;
      summary = await response.json();
      addEntries();
    } catch {
      // Not signed in, or offline: the entry simply has no number.
    }
  }

  function schedule() {
    if (scheduled) return;
    scheduled = true;
    requestAnimationFrame(() => {
      scheduled = false;
      try {
        render();
        if (NATIVE ? nativeEntry() : entry('/sites')) loadSummary();
      } catch {
        // Vito's markup is not what this script expects. It stays out of the way.
      }
    });
  }

  const style = document.createElement('style');
  style.textContent = STYLE;
  document.head.append(style);

  window.addEventListener('message', (event) => {
    if (event.origin !== location.origin) return;
    // The frame reports every time it was loaded, so the number in the navigation follows what it shows.
    if (event.data === 'attention:changed') {
      summaryAt = 0;
      loadSummary();
    }
  });
  // The other overviews are opened by a click on their entry, which keeps the rest of the address. Ours leaves first.
  document.addEventListener(
    'click',
    (event) => {
      const target = event.target instanceof Element ? event.target.closest(SIBLING_ITEMS) : null;
      if (target && opened() !== null) history.replaceState(history.state, '', withParam(null));
    },
    true,
  );
  window.addEventListener('popstate', schedule);
  new MutationObserver(schedule).observe(document.documentElement, { childList: true, subtree: true });
  document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', schedule) : schedule();
})();
