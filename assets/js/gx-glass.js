/* ============================================================
   GX Glass  v1.0 — behavior layer (vanilla, no dependencies)
   Everything is wired by data-attributes; window.GX exposes the API.

     data-gx-sidebar-toggle         collapse rail (desktop) / open drawer (mobile)
     data-gx-menu="menuId"          dropdown trigger
     data-gx-open="dialogId"        open a <dialog class="gx-modal">
     data-gx-close                  close the enclosing dialog
     data-gx-cmd-open               open the command palette (also Ctrl/⌘+K)
     data-gx-table                  sortable / filterable / selectable / paged table
     data-gx-toast='{"title":…}'    fire a toast on click
     data-gx-copy="text"            copy to clipboard + toast
     [role=tablist]                 arrow-key tabs with aria-controls panels
     .gx-range                      keeps --gx-range-pct + linked <output> in sync
   ============================================================ */
(function () {
  'use strict';

  const $  = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const desktop = window.matchMedia('(min-width: 1024px)');
  const store = {
    get(k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
    set(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
  };
  const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  /* ── Sidebar ─────────────────────────────────────────── */
  const Sidebar = {
    app: null,
    init() {
      this.app = $('.gx-app');
      if (!this.app) return;
      if (desktop.matches && store.get('gx.sidebar') === 'collapsed') this.app.dataset.sidebar = 'collapsed';
      document.addEventListener('click', (e) => {
        if (e.target.closest('[data-gx-sidebar-toggle]')) this.toggle();
        else if (e.target.closest('.gx-scrim')) this.close();
        else if (!desktop.matches && e.target.closest('.gx-sidebar a[href]')) this.close();
      });
      document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && this.app.dataset.sidebar === 'open') this.close(true); });
      desktop.addEventListener('change', () => {
        this.app.dataset.sidebar = desktop.matches && store.get('gx.sidebar') === 'collapsed' ? 'collapsed' : 'expanded';
        this.sync();
      });
      this.sync();
    },
    toggle() {
      if (desktop.matches) {
        const collapsed = this.app.dataset.sidebar !== 'collapsed';
        this.app.dataset.sidebar = collapsed ? 'collapsed' : 'expanded';
        store.set('gx.sidebar', collapsed ? 'collapsed' : 'expanded');
      } else if (this.app.dataset.sidebar === 'open') {
        this.close(true);
      } else {
        this.lastFocus = document.activeElement;
        this.app.dataset.sidebar = 'open';
        setTimeout(() => { const a = $('.gx-sidebar [aria-current="page"], .gx-sidebar a', this.app); a && a.focus(); }, 60);
      }
      this.sync();
    },
    close(restoreFocus) {
      this.app.dataset.sidebar = 'expanded';
      this.sync();
      if (restoreFocus && this.lastFocus) this.lastFocus.focus();
    },
    sync() {
      const state = this.app.dataset.sidebar;
      $$('[data-gx-sidebar-toggle]').forEach((b) => {
        const expanded = desktop.matches ? state !== 'collapsed' : state === 'open';
        b.setAttribute('aria-expanded', String(expanded));
      });
    }
  };

  /* ── Dropdown menus ──────────────────────────────────── */
  const Menu = {
    open: null,
    init() {
      document.addEventListener('click', (e) => {
        const trigger = e.target.closest('[data-gx-menu]');
        if (trigger) { e.preventDefault(); this.toggle(trigger); return; }
        if (this.open && !e.target.closest('.gx-menu')) this.hide();
        else if (this.open && e.target.closest('.gx-menu-item')) this.hide();
      });
      document.addEventListener('keydown', (e) => {
        if (!this.open) return;
        const items = $$('.gx-menu-item:not([disabled])', this.open.menu);
        const i = items.indexOf(document.activeElement);
        if (e.key === 'Escape') { this.hide(true); }
        else if (e.key === 'ArrowDown') { e.preventDefault(); items[(i + 1) % items.length].focus(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); items[(i - 1 + items.length) % items.length].focus(); }
        else if (e.key === 'Tab') { this.hide(); }
      });
    },
    toggle(trigger) {
      const menu = document.getElementById(trigger.dataset.gxMenu);
      if (!menu) return;
      const wasOpen = this.open && this.open.menu === menu;
      this.hide();
      if (wasOpen) return;
      menu.hidden = false;
      trigger.setAttribute('aria-expanded', 'true');
      this.open = { menu, trigger };
      const first = $('.gx-menu-item', menu);
      first && first.focus({ preventScroll: true });
    },
    hide(restoreFocus) {
      if (!this.open) return;
      this.open.menu.hidden = true;
      this.open.trigger.setAttribute('aria-expanded', 'false');
      if (restoreFocus) this.open.trigger.focus();
      this.open = null;
    }
  };

  /* ── Modals (native <dialog>) ────────────────────────── */
  const Modal = {
    init() {
      document.addEventListener('click', (e) => {
        const opener = e.target.closest('[data-gx-open]');
        if (opener) { e.preventDefault(); this.open(opener.dataset.gxOpen); return; }
        const closer = e.target.closest('[data-gx-close]');
        if (closer) { const d = closer.closest('dialog'); d && this.close(d); return; }
        // Click on the backdrop (the dialog element itself, outside its content box)
        if (e.target.matches('dialog.gx-modal[open]')) {
          const r = e.target.getBoundingClientRect();
          const inside = e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom;
          if (!inside && !e.target.hasAttribute('data-gx-static')) this.close(e.target);
        }
      });
      // Esc: animate out instead of the abrupt native close
      document.addEventListener('cancel', (e) => {
        if (e.target.matches('dialog.gx-modal')) { e.preventDefault(); if (!e.target.hasAttribute('data-gx-static')) this.close(e.target); }
      }, true);
    },
    open(idOrEl) {
      const d = typeof idOrEl === 'string' ? document.getElementById(idOrEl) : idOrEl;
      if (!d || d.open) return d;
      Menu.hide();
      d.classList.remove('is-closing');
      d.showModal();
      const auto = $('[autofocus]', d) || $('.gx-modal-body :is(input, select, textarea, button)', d);
      auto && auto.focus();
      d.dispatchEvent(new CustomEvent('gx:open'));
      return d;
    },
    close(idOrEl, returnValue) {
      const d = typeof idOrEl === 'string' ? document.getElementById(idOrEl) : idOrEl;
      if (!d || !d.open || d.classList.contains('is-closing')) return;
      const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      const finish = () => { d.classList.remove('is-closing'); d.close(returnValue); };
      if (reduce) return finish();
      d.classList.add('is-closing');
      d.addEventListener('animationend', finish, { once: true });
      setTimeout(() => d.open && d.classList.contains('is-closing') && finish(), 400);
    }
  };

  /* ── Toasts ──────────────────────────────────────────── */
  const ICONS = {
    success: 'fa-solid fa-check', warning: 'fa-solid fa-triangle-exclamation',
    danger: 'fa-solid fa-circle-exclamation', info: 'fa-solid fa-circle-info', accent: 'fa-solid fa-bolt'
  };
  function toaster() {
    let t = $('.gx-toaster');
    if (!t) {
      t = document.createElement('section');
      t.className = 'gx-toaster';
      t.setAttribute('aria-label', 'Notifications');
      // A manual popover lives in the top layer, so toasts stay visible above open <dialog>s
      if (typeof t.showPopover === 'function') t.setAttribute('popover', 'manual');
      document.body.appendChild(t);
    }
    return t;
  }
  // Re-insert into the top layer so the stack sits above whatever opened last
  function raise(t) {
    if (!t.hasAttribute('popover')) return;
    try { if (t.matches(':popover-open')) t.hidePopover(); t.showPopover(); } catch (e) {}
  }
  /**
   * GX.toast({ title, message, tone: 'success'|'warning'|'danger'|'info'|'accent',
   *            duration: ms (0 = sticky), action: { label, onClick } }) → dismiss()
   * Pauses while hovered or focused. Danger toasts are announced assertively.
   */
  function toast(opts) {
    const o = Object.assign({ tone: 'accent', duration: 6000 }, typeof opts === 'string' ? { title: opts } : opts);
    const el = document.createElement('div');
    el.className = 'gx-toast';
    el.dataset.tone = o.tone;
    el.setAttribute('role', o.tone === 'danger' ? 'alert' : 'status');
    el.setAttribute('aria-live', o.tone === 'danger' ? 'assertive' : 'polite');
    if (o.duration) el.style.setProperty('--gx-toast-dur', o.duration + 'ms');
    el.innerHTML =
      '<div class="gx-toast-icon" aria-hidden="true"><i class="' + (o.icon || ICONS[o.tone] || ICONS.accent) + '"></i></div>' +
      '<div><div class="gx-toast-title">' + esc(o.title || '') + '</div>' +
      (o.message ? '<div class="gx-toast-msg">' + esc(o.message) + '</div>' : '') +
      (o.action ? '<div class="gx-toast-actions"><button type="button" class="gx-btn gx-btn-sm" data-act>' + esc(o.action.label) + '</button></div>' : '') +
      '</div>' +
      '<button type="button" class="gx-btn gx-btn-ghost gx-btn-icon gx-btn-sm gx-toast-close" aria-label="Dismiss notification"><i class="fa-solid fa-xmark"></i></button>' +
      (o.duration ? '<div class="gx-toast-timer" aria-hidden="true"></div>' : '');

    let remaining = o.duration, started = Date.now(), timer = null, gone = false;
    const dismiss = () => {
      if (gone) return; gone = true; clearTimeout(timer);
      el.classList.add('is-leaving');
      el.addEventListener('animationend', () => el.remove(), { once: true });
      setTimeout(() => el.remove(), 400);
    };
    const run = () => { if (o.duration) { started = Date.now(); timer = setTimeout(dismiss, remaining); } };
    const pause = () => { if (!o.duration || el.classList.contains('is-paused')) return; clearTimeout(timer); remaining -= Date.now() - started; el.classList.add('is-paused'); };
    const resume = () => { if (el.matches(':hover') || el.contains(document.activeElement)) return; el.classList.remove('is-paused'); run(); };

    el.addEventListener('mouseenter', pause);
    el.addEventListener('focusin', pause);
    el.addEventListener('mouseleave', resume);
    el.addEventListener('focusout', () => setTimeout(resume, 0));
    $('.gx-toast-close', el).addEventListener('click', dismiss);
    const act = $('[data-act]', el);
    if (act) act.addEventListener('click', () => { o.action.onClick && o.action.onClick(); dismiss(); });

    const host = toaster();
    host.appendChild(el);
    raise(host);
    // Keep the stack short: oldest leaves first
    const live = $$('.gx-toast:not(.is-leaving)', host);
    if (live.length > 4) live[0].querySelector('.gx-toast-close').click();
    run();
    return dismiss;
  }

  /* ── Tabs ────────────────────────────────────────────── */
  function initTabs() {
    $$('[role="tablist"]').forEach((list) => {
      const tabs = $$('[role="tab"]', list);
      const select = (tab, focus) => {
        tabs.forEach((t) => {
          const on = t === tab;
          t.setAttribute('aria-selected', String(on));
          t.tabIndex = on ? 0 : -1;
          const p = document.getElementById(t.getAttribute('aria-controls'));
          if (p) p.hidden = !on;
        });
        if (focus) tab.focus();
        list.dispatchEvent(new CustomEvent('gx:tab', { detail: { tab } }));
      };
      tabs.forEach((t) => {
        t.tabIndex = t.getAttribute('aria-selected') === 'true' ? 0 : -1;
        t.addEventListener('click', () => select(t));
      });
      list.addEventListener('keydown', (e) => {
        const i = tabs.indexOf(document.activeElement);
        if (i < 0) return;
        const n = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 }[e.key];
        if (n === undefined) return;
        e.preventDefault();
        select(tabs[(n + tabs.length) % tabs.length], true);
      });
    });
  }

  /* ── Range sliders ───────────────────────────────────── */
  function initRanges() {
    const sync = (r) => {
      const pct = ((r.value - (r.min || 0)) / ((r.max || 100) - (r.min || 0))) * 100;
      r.style.setProperty('--gx-range-pct', pct + '%');
      const out = r.id && $('output[for="' + r.id + '"]');
      if (out) out.textContent = (r.dataset.prefix || '') + r.value + (r.dataset.suffix || '');
    };
    $$('.gx-range').forEach((r) => { sync(r); r.addEventListener('input', () => sync(r)); });
  }

  /* ── Data table ──────────────────────────────────────── */
  /* <div class="gx-table-card" data-gx-table data-page-size="8">
       input[data-gx-table-search], [data-gx-table-filter="col:value"] chips,
       th[data-key][data-type=number|text] > button.gx-sort,
       tbody tr with td[data-key] (data-value for sort), .gx-bulkbar [data-gx-bulk-count],
       [data-gx-table-info], .gx-pagination, select[data-gx-density] */
  function initTable(card) {
    const table = $('table', card);
    const tbody = $('tbody', table);
    const rows = $$('tr', tbody);
    const all = $('thead .gx-check', table);
    const bulk = $('.gx-bulkbar', card);
    const info = $('[data-gx-table-info]', card);
    const pager = $('.gx-pagination', card);
    const empty = $('[data-gx-table-empty]', card);
    const size = parseInt(card.dataset.pageSize, 10) || rows.length;
    const state = { q: '', filter: null, key: null, dir: 1, page: 1 };

    const cellVal = (tr, key) => {
      const td = $('td[data-key="' + key + '"]', tr);
      return td ? (td.dataset.value !== undefined ? td.dataset.value : td.textContent.trim()) : '';
    };

    function visibleRows() {
      let list = rows.filter((tr) => {
        if (state.q && !tr.textContent.toLowerCase().includes(state.q)) return false;
        if (state.filter) { const [k, v] = state.filter.split(':'); if (cellVal(tr, k) !== v) return false; }
        return true;
      });
      if (state.key) {
        const th = $('th[data-key="' + state.key + '"]', table);
        const num = th && th.dataset.type === 'number';
        list = list.slice().sort((a, b) => {
          const x = cellVal(a, state.key), y = cellVal(b, state.key);
          return (num ? parseFloat(x) - parseFloat(y) : x.localeCompare(y, undefined, { numeric: true })) * state.dir;
        });
      }
      return list;
    }

    function render() {
      const list = visibleRows();
      const pages = Math.max(1, Math.ceil(list.length / size));
      state.page = Math.min(state.page, pages);
      const start = (state.page - 1) * size;
      const shown = list.slice(start, start + size);
      rows.forEach((tr) => { tr.hidden = true; });
      shown.forEach((tr) => { tr.hidden = false; tbody.appendChild(tr); });
      if (empty) empty.hidden = list.length > 0;
      if (info) info.textContent = list.length
        ? 'Showing ' + (start + 1) + '–' + (start + shown.length) + ' of ' + list.length
        : 'No results';
      if (pager) {
        let html = '<button type="button" class="gx-page-btn" data-page="' + (state.page - 1) + '" aria-label="Previous page"' + (state.page === 1 ? ' disabled' : '') + '><i class="fa-solid fa-chevron-left"></i></button>';
        for (let p = 1; p <= pages; p++) html += '<button type="button" class="gx-page-btn" data-page="' + p + '"' + (p === state.page ? ' aria-current="page"' : '') + ' aria-label="Page ' + p + '">' + p + '</button>';
        html += '<button type="button" class="gx-page-btn" data-page="' + (state.page + 1) + '" aria-label="Next page"' + (state.page === pages ? ' disabled' : '') + '><i class="fa-solid fa-chevron-right"></i></button>';
        pager.innerHTML = html;
      }
      syncSelection();
    }

    function syncSelection() {
      const checks = rows.filter((tr) => !tr.hidden).map((tr) => $('.gx-check', tr)).filter(Boolean);
      const picked = rows.filter((tr) => { const c = $('.gx-check', tr); return c && c.checked; });
      rows.forEach((tr) => { const c = $('.gx-check', tr); if (c) tr.setAttribute('aria-selected', String(c.checked)); });
      if (all) {
        const on = checks.filter((c) => c.checked).length;
        all.checked = checks.length > 0 && on === checks.length;
        all.indeterminate = on > 0 && on < checks.length;
      }
      if (bulk) {
        bulk.hidden = picked.length === 0;
        const n = $('[data-gx-bulk-count]', bulk);
        if (n) n.textContent = picked.length + (picked.length === 1 ? ' row selected' : ' rows selected');
      }
    }

    card.addEventListener('input', (e) => {
      if (e.target.matches('[data-gx-table-search]')) { state.q = e.target.value.trim().toLowerCase(); state.page = 1; render(); }
    });
    card.addEventListener('change', (e) => {
      if (e.target === all) { rows.filter((tr) => !tr.hidden).forEach((tr) => { const c = $('.gx-check', tr); if (c) c.checked = all.checked; }); syncSelection(); }
      else if (e.target.matches('tbody .gx-check')) syncSelection();
      else if (e.target.matches('[data-gx-density]')) table.dataset.density = e.target.value;
    });
    card.addEventListener('click', (e) => {
      const sort = e.target.closest('.gx-sort');
      if (sort) {
        const th = sort.closest('th');
        state.dir = state.key === th.dataset.key ? -state.dir : 1;
        state.key = th.dataset.key;
        $$('th[aria-sort]', table).forEach((h) => h.setAttribute('aria-sort', 'none'));
        th.setAttribute('aria-sort', state.dir === 1 ? 'ascending' : 'descending');
        render();
        return;
      }
      const pg = e.target.closest('.gx-page-btn[data-page]');
      if (pg && !pg.disabled) { state.page = parseInt(pg.dataset.page, 10); render(); return; }
      const chip = e.target.closest('[data-gx-table-filter]');
      if (chip) {
        const on = chip.getAttribute('aria-pressed') !== 'true';
        $$('[data-gx-table-filter]', card).forEach((c) => c.setAttribute('aria-pressed', 'false'));
        chip.setAttribute('aria-pressed', String(on));
        state.filter = on ? chip.dataset.gxTableFilter : null;
        state.page = 1;
        render();
        return;
      }
      if (e.target.closest('[data-gx-bulk-clear]')) { rows.forEach((tr) => { const c = $('.gx-check', tr); if (c) c.checked = false; }); syncSelection(); }
    });

    card.gx = { render, selected: () => rows.filter((tr) => { const c = $('.gx-check', tr); return c && c.checked; }) };
    render();
  }

  /* ── Command palette ─────────────────────────────────── */
  function initCommandPalette() {
    const d = $('dialog.gx-cmd');
    if (!d) return;
    const input = $('input', d);
    const list = $('.gx-cmd-list', d);
    const empty = $('.gx-cmd-empty', d);
    const items = () => $$('.gx-cmd-item', list).filter((i) => !i.closest('li').hidden);
    let active = 0;

    const highlight = (i) => {
      const vis = items();
      if (!vis.length) return;
      active = (i + vis.length) % vis.length;
      vis.forEach((el, n) => el.setAttribute('aria-selected', String(n === active)));
      input.setAttribute('aria-activedescendant', vis[active].id);
      vis[active].scrollIntoView({ block: 'nearest' });
    };
    const filter = () => {
      const q = input.value.trim().toLowerCase();
      $$('.gx-cmd-item', list).forEach((it) => {
        const hay = (it.textContent + ' ' + (it.dataset.keywords || '')).toLowerCase();
        it.closest('li').hidden = q && !hay.includes(q);
      });
      $$('.gx-cmd-group', list).forEach((g) => {
        let n = g.nextElementSibling, any = false;
        while (n && !n.classList.contains('gx-cmd-group')) { if (!n.hidden) any = true; n = n.nextElementSibling; }
        g.hidden = !any;
      });
      if (empty) empty.hidden = items().length > 0;
      highlight(0);
    };
    $$('.gx-cmd-item', list).forEach((it, i) => { it.id = it.id || 'gx-cmd-' + i; it.setAttribute('role', 'option'); it.tabIndex = -1; });

    input.addEventListener('input', filter);
    input.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowDown') { e.preventDefault(); highlight(active + 1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); highlight(active - 1); }
      else if (e.key === 'Enter') { e.preventDefault(); const it = items()[active]; it && it.click(); }
    });
    list.addEventListener('mousemove', (e) => { const it = e.target.closest('.gx-cmd-item'); if (it) highlight(items().indexOf(it)); });
    list.addEventListener('click', (e) => { if (e.target.closest('.gx-cmd-item')) Modal.close(d); });
    d.addEventListener('gx:open', () => { input.value = ''; filter(); input.focus(); });

    document.addEventListener('keydown', (e) => {
      if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); d.open ? Modal.close(d) : Modal.open(d); }
    });
    document.addEventListener('click', (e) => { if (e.target.closest('[data-gx-cmd-open]')) Modal.open(d); });
  }

  /* ── Declarative toasts & copy ───────────────────────── */
  function initDeclarative() {
    document.addEventListener('click', (e) => {
      const t = e.target.closest('[data-gx-toast]');
      if (t) { try { toast(JSON.parse(t.dataset.gxToast)); } catch (err) { toast({ title: t.dataset.gxToast }); } }
      const c = e.target.closest('[data-gx-copy]');
      if (c) {
        const done = () => toast({ title: 'Copied to clipboard', message: c.dataset.gxCopy, tone: 'success', duration: 2500 });
        if (navigator.clipboard) navigator.clipboard.writeText(c.dataset.gxCopy).then(done, done); else done();
      }
    });
  }

  function init() {
    Sidebar.init();
    Menu.init();
    Modal.init();
    initTabs();
    initRanges();
    $$('[data-gx-table]').forEach(initTable);
    initCommandPalette();
    initDeclarative();
  }

  window.GX = {
    toast,
    modal: { open: (x) => Modal.open(x), close: (x, v) => Modal.close(x, v) },
    sidebar: { toggle: () => Sidebar.toggle(), close: () => Sidebar.close() },
    table: initTable,
    init
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
