
/**
 * DocuNest - Persistent sidebar navigation
 *
 * Sidebar links load the next admin page in the background and swap ONLY the
 * .page-content container. The sidebar, topbar and footer stay on screen.
 *
 * No PHP changes are needed: each admin page still renders a full document, so
 * direct visits, refreshes, bookmarks and "open in new tab" keep working. This
 * script just lifts .page-content out of that document.
 *
 * Loaded in <head> (before page scripts) so it can record page-level timers.
 *
 * Opt out on any link with data-no-spa. Opt other in-content links in with data-spa.
 */
(function () {
  'use strict';

  const CONTENT_SEL = '.page-content';
  const LINK_SEL    = '.sidebar a.nav-link, .sidebar a.sidebar-brand, .sidebar a.sidebar-user, a[data-spa]';

  // ── Page-level interval tracking ──────────────────────────
  // A setInterval started by a script inside .page-content (e.g. aid.php's 4s
  // poll) belongs to that page and is cleared when the page is swapped out.
  // Layout timers (clock, sync pill) run from the footer and are left alone.
  const pageIntervals = new Set();
  const nativeSetInterval   = window.setInterval.bind(window);
  const nativeClearInterval = window.clearInterval.bind(window);
  window.setInterval = function () {
    const id = nativeSetInterval.apply(null, arguments);
    const s  = document.currentScript;
    if (s && s.closest && s.closest(CONTENT_SEL)) pageIntervals.add(id);
    return id;
  };
  window.clearInterval = function (id) {
    pageIntervals.delete(id);
    return nativeClearInterval(id);
  };

  // ── Leaflet map tracking (so maps can be removed cleanly) ─
  const maps = new Set();
  function hookLeaflet() {
    if (window.L && L.Map && !L.Map.__spaHooked) {
      L.Map.__spaHooked = true;
      L.Map.addInitHook(function () { maps.add(this); });
    }
  }

  const loadedScripts = new Set();   // external scripts already executed once
  let controller = null;             // aborts an in-flight load when another link is clicked

  let currentPage = location.pathname + location.search;   // page now shown in .page-content

  // BASE_URL is a global `const` (sidebar.php <head>), so it is not a window property.
  function adminBase() { return new URL((typeof BASE_URL !== 'undefined' ? BASE_URL : '/') + 'admin/', location.href); }

  function isInternalAdminUrl(url) {
    return url.origin === location.origin && url.pathname.startsWith(adminBase().pathname);
  }

  // ── Link interception ─────────────────────────────────────
  function onClick(e) {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    const a = e.target.closest('a');
    if (!a || !a.matches(LINK_SEL) || a.hasAttribute('data-no-spa') || a.hasAttribute('download')) return;
    if (a.target && a.target !== '_self') return;

    const url = new URL(a.href, location.href);
    if (!isInternalAdminUrl(url)) return;

    e.preventDefault();
    navigate(url.href, true);
  }

  // ── Core: fetch → swap → re-init ──────────────────────────
  async function navigate(href, push) {
    const content = document.querySelector(CONTENT_SEL);
    if (!content) { location.href = href; return; }

    if (controller) controller.abort();
    controller = new AbortController();
    const signal = controller.signal;

    content.classList.add('spa-loading');
    document.body.classList.add('spa-busy');

    let res, html;
    try {
      res  = await fetch(href, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }, signal });
      html = await res.text();
    } catch (err) {
      if (err.name === 'AbortError') return;          // superseded by a newer click
      location.href = href;                           // network error → normal navigation
      return;
    }

    const finalUrl = new URL(res.url || href, location.href);
    const isHtml   = (res.headers.get('content-type') || '').includes('text/html');

    // Redirected to login (session expired), a non-admin page, or a server error:
    // let the browser handle it as a full page load.
    if (!res.ok || !isHtml || !isInternalAdminUrl(finalUrl)) { location.href = finalUrl.href; return; }

    const doc        = new DOMParser().parseFromString(html, 'text/html');
    const newContent = doc.querySelector(CONTENT_SEL);
    if (!newContent) { location.href = finalUrl.href; return; }

    teardown(content);

    // Swap the content
    content.innerHTML = newContent.innerHTML;
    content.classList.remove('spa-loading');
    document.body.classList.remove('spa-busy');
    restartAnimation(content);

    // Update everything around the content that is page-specific
    document.title = doc.title;
    syncText('.topbar-title span:last-child', doc);
    syncFlash(doc);
    syncSidebar(doc, finalUrl);

    if (push) history.pushState({ spa: true }, '', finalUrl.href);
    else if (finalUrl.href !== location.href) history.replaceState({ spa: true }, '', finalUrl.href);
    currentPage = finalUrl.pathname + finalUrl.search;

    window.scrollTo({ top: 0, left: 0, behavior: 'instant' });

    await runScripts(content);
    if (window.initPageContent) window.initPageContent(content);

    // Accessibility: announce the new page to keyboard / screen-reader users
    const heading = content.querySelector('h1');
    if (heading) { heading.setAttribute('tabindex', '-1'); heading.focus({ preventScroll: true }); }

    if (window.resetSessionTimer)  window.resetSessionTimer();
    if (window.closeMobileSidebar) window.closeMobileSidebar();

    document.dispatchEvent(new CustomEvent('spa:load', { detail: { url: finalUrl.href } }));
  }

  // ── Clean up the page being replaced ──────────────────────
  function teardown(root) {
    pageIntervals.forEach(id => nativeClearInterval(id));
    pageIntervals.clear();

    if (window.Chart) root.querySelectorAll('canvas').forEach(c => { const ch = Chart.getChart(c); if (ch) ch.destroy(); });

    if (window.$ && $.fn && $.fn.DataTable) {
      $(root).find('table').each(function () { if ($.fn.DataTable.isDataTable(this)) $(this).DataTable().destroy(); });
    }

    maps.forEach(m => { if (root.contains(m.getContainer())) { m.remove(); maps.delete(m); } });

    // Stop cameras (QR scanner on the aid page)
    root.querySelectorAll('video').forEach(v => {
      if (v.srcObject && v.srcObject.getTracks) v.srcObject.getTracks().forEach(t => t.stop());
    });

    if (window.bootstrap) {
      root.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => { const t = bootstrap.Tooltip.getInstance(el); if (t) t.dispose(); });
      root.querySelectorAll('.modal.show').forEach(el => { const m = bootstrap.Modal.getInstance(el); if (m) m.dispose(); });
    }
    // Leftover modal backdrop / scroll lock
    document.querySelectorAll('.modal-backdrop').forEach(b => b.remove());
    document.body.classList.remove('modal-open');
    document.body.style.removeProperty('overflow');
    document.body.style.removeProperty('padding-right');
  }

  // ── Execute scripts in the swapped-in content, in order ───
  // Scripts added through innerHTML never run, so each is re-created.
  async function runScripts(root) {
    const scripts = Array.from(root.querySelectorAll('script'));
    for (const old of scripts) {
      const type = (old.getAttribute('type') || '').trim().toLowerCase();
      const isJs = type === '' || type === 'text/javascript' || type === 'application/javascript' || type === 'module';
      if (!isJs) continue;                                   // JSON data blocks etc.

      if (old.src) {
        if (loadedScripts.has(old.src)) { old.remove(); continue; }   // Leaflet, gis.js… already loaded
        await new Promise(resolve => {
          const s = cloneScript(old);
          s.onload = s.onerror = resolve;
          old.replaceWith(s);
        });
        loadedScripts.add(old.src);
        hookLeaflet();
      } else {
        const s = cloneScript(old);
        // Wrap classic inline scripts in a block so a top-level const/let can
        // run again on a later visit without "already declared" errors.
        s.textContent = type === 'module' ? old.textContent : '{\n' + old.textContent + '\n}';
        old.replaceWith(s);                                  // runs synchronously on insert
      }
    }
  }

  function cloneScript(old) {
    const s = document.createElement('script');
    for (const attr of old.attributes) s.setAttribute(attr.name, attr.value);
    s.async = false;
    return s;
  }

  // ── Keep the surrounding layout in sync ───────────────────
  function syncText(sel, doc) {
    const here = document.querySelector(sel), there = doc.querySelector(sel);
    if (here && there) here.textContent = there.textContent;
  }

  function syncFlash(doc) {
    const old = document.getElementById('flashMessage');
    if (old) old.remove();
    const flash = doc.getElementById('flashMessage');
    if (!flash) return;
    const node = document.importNode(flash, true);
    document.body.insertBefore(node, document.getElementById('sidebar'));
    if (window.initPageContent) window.initPageContent(node);
  }

  function syncSidebar(doc, url) {
    const path = url.pathname;
    document.querySelectorAll('.sidebar .nav-link').forEach(link => {
      const linkUrl = new URL(link.href, location.href);
      link.classList.toggle('active', linkUrl.pathname === path);

      // Refresh pending-count badges from the freshly rendered sidebar
      const fresh    = doc.querySelector('.sidebar .nav-link[href="' + link.getAttribute('href') + '"]');
      const oldBadge = link.querySelector('.badge');
      const newBadge = fresh && fresh.querySelector('.badge');
      if (oldBadge && !newBadge) oldBadge.remove();
      else if (newBadge && !oldBadge) link.appendChild(document.importNode(newBadge, true));
      else if (oldBadge && newBadge) oldBadge.replaceWith(document.importNode(newBadge, true));
    });
  }

  function restartAnimation(el) {
    el.style.animation = 'none';
    void el.offsetHeight;          // force reflow
    el.style.animation = '';
  }

  // ── Boot ──────────────────────────────────────────────────
  document.addEventListener('DOMContentLoaded', function () {
    if (!document.querySelector(CONTENT_SEL) || !document.getElementById('sidebar')) return;
    if (!window.fetch || !window.history || !history.pushState) return;   // very old browser: normal links

    document.querySelectorAll('script[src]').forEach(s => loadedScripts.add(s.src));
    hookLeaflet();

    // Keep any state this entry already has (e.g. after a refresh); otherwise mark it as ours.
    const prior = history.state && history.state.spa ? history.state : null;
    history.replaceState(prior || { spa: true, root: isAdminStart() }, '', location.href);
    setUpStartGuard();
    document.addEventListener('click', onClick);

    // Back / Forward buttons
    window.addEventListener('popstate', function (e) {
      // Back from the guard onto the first admin page: stay, and explain once.
      if (e.state && e.state.root && location.pathname + location.search === currentPage) { showStartNotice(); return; }
      if (location.pathname + location.search === currentPage) return;   // only the #hash changed
      navigate(location.href, false);
    });
  });

  // ── Start-of-panel guard ──────────────────────────────────
  // After signing in, the page before the first admin page is the public portal
  // (the login step redirects out of history). Without this, pressing Back after
  // a click that doesn't change pages (a tab, a filter, a dialog) jumps straight
  // to the portal. On the user's first interaction we add one same-URL entry, so
  // the first Back at the start stays here with a notice; a second Back leaves
  // normally. The entry is added during a real click/keypress, as browsers require.
  function isAdminStart() {
    let ref = null;
    try { ref = document.referrer ? new URL(document.referrer) : null; } catch (e) {}
    const nav = performance.getEntriesByType && performance.getEntriesByType('navigation')[0];
    if (nav && nav.type === 'back_forward') return false;
    return !ref || !isInternalAdminUrl(ref);                // arrived from the portal, sign-in page, or elsewhere
  }

  function setUpStartGuard() {
    if (!history.state || !history.state.root) return;
    const arm = function () {
      document.removeEventListener('pointerdown', arm, true);
      document.removeEventListener('keydown', arm, true);
      if (history.state && history.state.root) history.pushState({ spa: true, guard: true }, '', location.href);
    };
    document.addEventListener('pointerdown', arm, true);
    document.addEventListener('keydown', arm, true);
  }

  function showStartNotice() {
    const old = document.getElementById('startNotice');
    if (old) old.remove();
    let host = document.getElementById('liveToasts');
    if (!host) {
      host = document.createElement('div');
      host.id = 'liveToasts'; host.className = 'live-toasts';
      host.setAttribute('role', 'status'); host.setAttribute('aria-live', 'polite');
      document.body.appendChild(host);
    }
    const el = document.createElement('div');
    el.id = 'startNotice'; el.className = 'live-toast';
    el.innerHTML =
      '<span class="lt-icon" aria-hidden="true"><i class="fas fa-house"></i></span>' +
      '<div class="lt-body"><div class="lt-title">This is the first page of the admin panel.</div>' +
      '<div class="text-muted" style="font-size:var(--fs-sm);margin-top:2px;">Press Back again to go to the public portal, or keep working here.</div>' +
      '<div class="lt-actions"><button type="button" class="btn btn-primary btn-sm" data-close>Stay here</button></div></div>' +
      '<button type="button" class="lt-close" aria-label="Dismiss" data-close><i class="fas fa-xmark" aria-hidden="true"></i></button>';
    el.querySelectorAll('[data-close]').forEach(b => b.addEventListener('click', () => el.remove()));
    host.appendChild(el);
    setTimeout(() => el.remove(), 10000);
  }
})();
