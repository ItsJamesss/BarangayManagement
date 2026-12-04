/**
 * DocuNest - Public portal interactions
 *   1. Sliding active-route indicator (a frosted pill) in the top navigation
 *   2. Ctrl+K / Cmd+K jumps to the page's search box
 *   3. Live announcement search + category filter (home page)
 *   4. Hero counters: count up on load, refresh every 30 s while visible
 *   5. Tactile buttons: loading state on submit / navigation, no double submits
 * Everything degrades to plain links and forms without JavaScript.
 */
(function () {
  'use strict';
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const isMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);

  /* ── 1. Nav indicator ─────────────────────────────────────── */
  const routes = document.querySelector('.nav-routes');
  const bar    = routes && routes.querySelector('.nav-indicator');
  if (routes && bar) {
    const active = routes.querySelector('.nav-link.active');
    const moveTo = function (link) {
      if (!link || !window.matchMedia('(min-width: 992px)').matches) { bar.style.opacity = 0; return; }
      const r = link.getBoundingClientRect(), p = routes.getBoundingClientRect();
      // The indicator is a pill behind the link; CSS can inset it (--nav-ind-inset) for an underline style
      const inset = parseFloat(getComputedStyle(bar).getPropertyValue('--nav-ind-inset')) || 0;
      bar.style.width = r.width - inset * 2 + 'px';
      bar.style.transform = 'translateX(' + (r.left - p.left + inset) + 'px)';
      bar.style.opacity = 1;
    };
    routes.querySelectorAll('.nav-link').forEach(function (l) {
      l.addEventListener('mouseenter', function () { moveTo(l); });
      l.addEventListener('focus', function () { moveTo(l); });
    });
    routes.addEventListener('mouseleave', function () { moveTo(active); });
    window.addEventListener('resize', function () { moveTo(active); });
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(function () { moveTo(active); });
    moveTo(active);
  }

  /* ── 2. Ctrl+K ────────────────────────────────────────────── */
  const search = document.querySelector('[data-portal-search]');
  document.querySelectorAll('.kbd-hint').forEach(function (k) { k.textContent = isMac ? '⌘ K' : 'Ctrl K'; });
  document.addEventListener('keydown', function (e) {
    if (!search) return;
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
      e.preventDefault();
      search.focus(); search.select();
    } else if (e.key === 'Escape' && document.activeElement === search && search.value) {
      search.value = ''; search.dispatchEvent(new Event('input'));
    }
  });

  /* ── 3. Announcement search + category ────────────────────── */
  const annSearch = document.getElementById('annSearch');
  const chipsBar  = document.getElementById('catFilter');
  const cards     = Array.from(document.querySelectorAll('[data-category]'));
  const countEl   = document.getElementById('annCount');
  const emptyEl   = document.getElementById('annNoMatch');
  if (cards.length) {
    let cat = '*';
    const total = cards.length;
    const apply = function () {
      const q = (annSearch ? annSearch.value : '').trim().toLowerCase();
      let shown = 0;
      cards.forEach(function (c) {
        const ok = (cat === '*' || c.dataset.category === cat) && (!q || c.textContent.toLowerCase().includes(q));
        c.hidden = !ok;
        if (ok) shown++;
      });
      if (countEl) countEl.textContent = (shown === total ? total : shown + ' of ' + total) + ' notice' + (total === 1 ? '' : 's');
      if (emptyEl) emptyEl.hidden = shown > 0;
    };
    if (annSearch) annSearch.addEventListener('input', apply);
    if (chipsBar) chipsBar.addEventListener('click', function (e) {
      const chip = e.target.closest('.chip');
      if (!chip) return;
      chipsBar.querySelectorAll('.chip').forEach(function (c) { c.classList.toggle('active', c === chip); c.setAttribute('aria-pressed', c === chip); });
      cat = chip.dataset.cat;
      apply();
    });
  }

  /* ── 4. Live hero counters ────────────────────────────────── */
  const fmt = new Intl.NumberFormat('en-PH');
  function countTo(el, to) {
    const from = parseInt(el.dataset.shown || '0', 10);
    el.dataset.shown = to;
    if (reduceMotion || from === to) { el.textContent = fmt.format(to); return; }
    const start = performance.now(), dur = 900;
    (function step(now) {
      const t = Math.min(1, (now - start) / dur), e = 1 - Math.pow(1 - t, 3);
      el.textContent = fmt.format(Math.round(from + (to - from) * e));
      if (t < 1) requestAnimationFrame(step);
    })(start);
    if (from !== 0) { el.classList.remove('bump'); void el.offsetWidth; el.classList.add('bump'); }
  }
  const counters = document.querySelectorAll('[data-count]');
  counters.forEach(function (el) { countTo(el, parseInt(el.dataset.count, 10) || 0); });

  const live = document.querySelector('[data-live-stats]');
  if (live && window.fetch) {
    const stamp = live.querySelector('.live-stamp');
    const poll = function () {
      if (document.hidden) return;
      fetch(live.dataset.liveStats, { cache: 'no-store' })
        .then(function (r) { return r.ok ? r.json() : Promise.reject(); })
        .then(function (d) {
          counters.forEach(function (el) { const k = el.dataset.key; if (k && d[k] != null) countTo(el, d[k]); });
          live.dataset.state = 'live';
          if (stamp) stamp.textContent = 'Updated ' + new Date().toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' });
        })
        .catch(function () { live.dataset.state = 'offline'; if (stamp) stamp.textContent = 'Offline'; });
    };
    setInterval(poll, 30000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });
  }

  /* ── 5. Tactile buttons ───────────────────────────────────── */
  function busy(btn) {
    if (!btn || btn.classList.contains('is-loading')) return;
    btn.classList.add('is-loading');
    btn.setAttribute('aria-busy', 'true');
  }
  // Forms: show loading once the submit really goes ahead (other handlers may cancel it).
  // The button is not disabled, so its name/value is still sent; a second submit is blocked instead.
  document.querySelectorAll('form:not([data-no-loading])').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      if (form.dataset.submitting === '1') { e.preventDefault(); return; }
      const btn = e.submitter || form.querySelector('[type="submit"]');
      setTimeout(function () {
        if (e.defaultPrevented) return;
        form.dataset.submitting = '1';
        busy(btn);
      }, 0);
    });
  });
  // Primary links to another page
  document.addEventListener('click', function (e) {
    const a = e.target.closest('a.btn-primary, a.btn-ghost-light');
    if (!a || e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || a.target === '_blank') return;
    const href = a.getAttribute('href') || '';
    if (href.charAt(0) === '#' || href.indexOf('javascript:') === 0) return;
    busy(a);
  });
  // Coming back with the Back button restores the page from cache: clear loading states
  window.addEventListener('pageshow', function (e) {
    if (!e.persisted) return;
    document.querySelectorAll('.is-loading').forEach(function (b) { b.classList.remove('is-loading'); b.removeAttribute('aria-busy'); });
    document.querySelectorAll('form[data-submitting]').forEach(function (f) { delete f.dataset.submitting; });
  });
})();
