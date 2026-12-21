/* Shared notification bell. Does not depend on the dashboard's JavaScript router. */
(() => {
  'use strict';
  const currentScript = document.currentScript;
  const csrf = currentScript?.dataset.csrf || window.SPP_SESSION?.csrf || '';
  const endpoint = 'api/academic_notifications.php';
  function init() {
    const main = document.querySelector('main.main-content');
    if (!main || !csrf || document.getElementById('spp-notification-toolbar')) return;
    const toolbar = document.createElement('div');
    toolbar.id = 'spp-notification-toolbar';
    toolbar.className = 'ac-no-print';
    toolbar.innerHTML = `<div class="spp-notify">
      <button class="spp-notify-button" type="button" aria-label="Notifications" title="Notifications" aria-expanded="false" aria-controls="spp-notify-panel">
        <svg class="spp-notify-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
          <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"></path><path d="M10 21a2 2 0 0 0 4 0"></path>
        </svg>
        <span class="spp-notify-count" aria-hidden="true" hidden></span>
      </button>
      <section class="spp-notify-panel" id="spp-notify-panel" aria-label="Notifications" hidden>
        <div class="spp-notify-head"><div><div class="spp-notify-title">Notifications</div><div class="spp-notify-meta" role="status">Loading…</div></div>
          <button type="button" class="spp-notify-text-btn spp-notify-all" disabled>Mark all as read</button>
        </div>
        <div class="spp-notify-error" role="alert" hidden></div>
        <div class="spp-notify-list" aria-label="Latest notifications"></div>
        <a class="spp-notify-footer" href="academic.php?view=notifications">View all notifications →</a>
      </section></div>`;
    main.prepend(toolbar);
    const bell = toolbar.querySelector('.spp-notify-button');
    const count = toolbar.querySelector('.spp-notify-count');
    const panel = toolbar.querySelector('.spp-notify-panel');
    const list = toolbar.querySelector('.spp-notify-list');
    const meta = toolbar.querySelector('.spp-notify-meta');
    const all = toolbar.querySelector('.spp-notify-all');
    const errorBox = toolbar.querySelector('.spp-notify-error');
    let notices = [], unread = 0, loaded = false, busy = false, version = 0;

    function el(tag, cls, value) {
      const node = document.createElement(tag);
      if (cls) node.className = cls;
      if (value !== undefined) node.textContent = String(value);
      return node;
    }
    function showError(message) {
      errorBox.textContent = message;
      errorBox.hidden = !message;
    }
    function render() {
      count.hidden = unread < 1;
      count.textContent = unread > 99 ? '99+' : String(unread);
      bell.setAttribute('aria-label', unread ? `Notifications, ${unread} unread` : 'Notifications');
      meta.textContent = loaded ? `${unread} unread` : 'Loading…';
      all.disabled = !loaded || !unread || busy;
      list.replaceChildren();
      if (!loaded || !notices.length) {
        list.append(el('div','spp-notify-empty',loaded ? 'You have no notifications.' : 'Checking for notifications…'));
        return;
      }
      for (const n of notices) {
        const row = el('article','spp-notify-row' + (n.read ? '' : ' is-unread'));
        const icon = el('span','spp-notify-type' + (n.type === 'High Risk' ? ' is-risk' : ''),
          n.type === 'High Risk' ? '⚠️' : n.type === 'Assessment' ? '📝' : '📢');
        icon.setAttribute('aria-hidden','true');
        const content = el('div','spp-notify-content');
        const title = el('div','spp-notify-item-title',n.title);
        if (!n.read) {
          const dot = el('span','spp-notify-dot');
          dot.setAttribute('aria-label','Unread');
          title.append(dot);
        }
        const bottom = el('div','spp-notify-item-bottom');
        bottom.append(el('span','spp-notify-item-date',n.date || ''));
        if (!n.read && typeof n.key === 'string') {
          const mark = el('button','spp-notify-text-btn','Mark read');
          mark.type = 'button';
          mark.disabled = busy;
          mark.setAttribute('aria-label','Mark notification as read: ' + String(n.title));
          mark.addEventListener('click',() => markRead(n.key));
          bottom.append(mark);
        }
        content.append(title,el('div','spp-notify-item-body',n.body),bottom);
        row.append(icon,content);
        list.append(row);
      }
    }
    async function request(body) {
      const opts = {credentials:'same-origin', cache:'no-store', headers:{'Accept':'application/json'}};
      if (body) {
        opts.method = 'POST';
        opts.headers['Content-Type'] = 'application/json';
        opts.headers['X-CSRF-Token'] = csrf;
        opts.body = JSON.stringify(body);
      }
      const res = await fetch(endpoint,opts);
      if (res.status === 401) throw new Error('Your session has expired. Please sign in again.');
      const data = await res.json().catch(() => null);
      if (!res.ok || !data || data.ok !== true) throw new Error(data?.error || 'Unable to load notifications.');
      return data;
    }
    function accept(data) {
      unread = Math.max(0, Number.isFinite(Number(data.unread)) ? Math.trunc(Number(data.unread)) : 0);
      notices = Array.isArray(data.notices) ? data.notices : [];
      loaded = true;
      showError('');
    }
    async function refresh() {
      if (busy) return;
      const v = ++version;
      try {
        const d = await request();
        if (v !== version) return;
        accept(d);
        render();
      } catch (err) {
        if (v !== version) return;
        showError(err.message || 'Unable to load notifications.');
        if (!loaded) { meta.textContent = 'Unable to load'; list.replaceChildren(); }
      }
    }
    async function markRead(key) {
      if (busy) return;
      busy = true;
      ++version; // Invalidate any older GET that might return after this write.
      render();
      try {
        accept(await request(key === null ? {action:'mark_all'} : {action:'mark_read',key}));
      } catch (err) {
        showError(err.message || 'Unable to mark notifications as read.');
      } finally {
        busy = false;
        render();
        if (!panel.hidden) (all.disabled ? bell : all).focus();
      }
    }
    function close(restoreFocus = false) {
      panel.hidden = true;
      bell.setAttribute('aria-expanded','false');
      if (restoreFocus) bell.focus();
    }
    bell.addEventListener('click',() => {
      if (!panel.hidden) { close(); return; }
      panel.hidden = false;
      bell.setAttribute('aria-expanded','true');
      refresh();
    });
    all.addEventListener('click',() => markRead(null));
    document.addEventListener('pointerdown',e => { if (!panel.hidden && !toolbar.contains(e.target)) close(); });
    document.addEventListener('keydown',e => { if (!panel.hidden && e.key === 'Escape') {e.preventDefault();close(true);} });
    document.addEventListener('visibilitychange',() => { if (!document.hidden) refresh(); });
    window.addEventListener('pageshow',e => { if (e.persisted) refresh(); });
    render();
    refresh();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',init,{once:true});
  else init();
})();
