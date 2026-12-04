/**
 * DocuNest - Live updates
 *
 * Polls admin/live.php every 20 seconds (only while the tab is visible) and
 * updates, without a reload:
 *   - sidebar badges and the topbar bell
 *   - any element with data-live-count="<key>"        (numbers, with a brief highlight)
 *   - task cards with data-live-task="<key>"           (waiting ↔ all clear)
 *   - the dashboard summary with data-live-summary     ("3 items need your attention")
 *   - the activity feed with data-live-list="activity" (audit.view roles only)
 *   - relative times with data-live-ago                ("2 min ago", ticking)
 * and shows a toast when new registrations, certificate requests or aid events arrive.
 *
 * Keys come from live.php: pendingResidents, pendingCerts, openAid,
 * residents, households, newThisMonth.
 */
(function () {
  'use strict';

  const POLL_MS = 20000, RETRY_MS = 60000, AGO_MS = 15000;
  const base = (typeof BASE_URL !== 'undefined' ? BASE_URL : '/');
  const reduceMotion = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;

  // Sidebar link → count key
  const NAV = { 'residents.php': 'pendingResidents', 'certificates.php': 'pendingCerts', 'aid.php': 'openAid' };
  // What a rising count means, for toasts
  const NEWS = {
    pendingResidents: { one: 'new registration is waiting for approval', many: 'new registrations are waiting for approval',
                        icon: 'fa-user-clock', href: 'admin/residents.php?action=pending', cta: 'Review' },
    pendingCerts:     { one: 'new certificate request', many: 'new certificate requests',
                        icon: 'fa-file-signature', href: 'admin/certificates.php', cta: 'Open' },
    openAid:          { one: 'aid distribution just opened', many: 'aid distributions just opened',
                        icon: 'fa-box-open', href: 'admin/aid.php', cta: 'Go to aid' },
  };
  const VERBS = { CREATE: ['Added', 'fa-plus'], UPDATE: ['Updated', 'fa-pen'], DELETE: ['Deleted', 'fa-trash-can'],
                  LOGIN: ['Signed in', 'fa-right-to-bracket'], LOGOUT: ['Signed out', 'fa-right-from-bracket'],
                  VIEW: ['Viewed', 'fa-eye'], EXPORT: ['Exported', 'fa-file-export'], PRINT: ['Printed', 'fa-print'] };

  let last = null;            // previous counts (null until the first successful poll)
  let lastOkAt = 0;
  let timer = null, stopped = false;

  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const fmt = n => Number(n).toLocaleString('en-PH');

  // ── Relative time (same wording as the server-rendered list) ──
  function ago(iso) {
    const t = new Date(iso), s = Math.max(0, (Date.now() - t) / 1000);
    if (s < 60)     return 'Just now';
    if (s < 3600)   return Math.floor(s / 60) + ' min ago';
    if (s < 86400)  return Math.floor(s / 3600) + ' hr ago';
    const time = t.toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' });
    if (s < 172800) return 'Yesterday, ' + time;
    return t.toLocaleDateString('en-PH', { month: 'short', day: '2-digit', year: 'numeric' }) + ' ' + time;
  }
  function tickAgo() {
    document.querySelectorAll('[data-live-ago]').forEach(el => {
      const iso = el.getAttribute('datetime');
      if (iso) el.textContent = ago(iso);
    });
    const pill = document.getElementById('livePill');
    if (pill && lastOkAt && pill.dataset.state === 'live') {
      const s = Math.round((Date.now() - lastOkAt) / 1000);
      pill.querySelector('.live-ago').textContent = s < 5 ? 'just now' : s + 's ago';
    }
  }

  // ── Number updates ────────────────────────────────────────
  function setNumber(el, to) {
    const from = parseInt((el.textContent || '0').replace(/[^\d-]/g, ''), 10) || 0;
    if (from === to) return;
    el.classList.remove('live-bump'); void el.offsetWidth; el.classList.add('live-bump');
    if (reduceMotion) { el.textContent = fmt(to); return; }
    const t0 = performance.now(), dur = 600;
    (function step(now) {
      const p = Math.min(1, (now - t0) / dur), eased = 1 - Math.pow(1 - p, 3);
      el.textContent = fmt(Math.round(from + (to - from) * eased));
      if (p < 1) requestAnimationFrame(step);
    })(t0);
  }

  function applyCounts(c) {
    // Plain numbers anywhere on the page
    document.querySelectorAll('[data-live-count]').forEach(el => {
      const k = el.dataset.liveCount;
      if (k in c) setNumber(el, c[k]);
    });

    // Sidebar badges
    document.querySelectorAll('.sidebar .nav-link').forEach(link => {
      const file = (link.getAttribute('href') || '').split('/').pop().split('?')[0];
      const key = NAV[file];
      if (!key || !(key in c)) return;
      let badge = link.querySelector('.badge');
      if (c[key] > 0) {
        if (!badge) {
          badge = document.createElement('span');
          badge.className = 'badge ms-auto' + (key === 'openAid' ? ' badge-open' : '');
          link.appendChild(badge);
        }
        badge.textContent = c[key];
      } else if (badge) badge.remove();
    });

    // Topbar bell (pending registrations)
    const bell = document.getElementById('liveBell');
    if (bell && 'pendingResidents' in c) {
      const n = c.pendingResidents;
      bell.hidden = n === 0;
      bell.setAttribute('aria-label', n + ' registration' + (n === 1 ? '' : 's') + ' waiting for approval');
      bell.title = bell.getAttribute('aria-label');
    }

    // Task cards: switch between "waiting" and "all clear"
    document.querySelectorAll('[data-live-task]').forEach(card => {
      const k = card.dataset.liveTask;
      if (!(k in c)) return;
      const waiting = c[k] > 0;
      card.classList.toggle('is-waiting', waiting);
      card.classList.toggle('is-clear', !waiting);
      const label = card.querySelector('.dash-task-label'), cta = card.querySelector('.dash-task-cta-text'), icon = card.querySelector('.dash-task-icon i');
      if (label) label.textContent = waiting ? card.dataset.labelWaiting : card.dataset.labelClear;
      if (cta)   cta.textContent   = waiting ? card.dataset.ctaWaiting   : card.dataset.ctaClear;
      if (icon)  icon.className    = 'fas ' + (waiting ? card.dataset.icon : 'fa-check');
    });

    // Dashboard summary sentence
    const sum = document.querySelector('[data-live-summary]');
    if (sum) {
      const keys = (sum.dataset.liveSummary || '').split(',').filter(k => k in c);
      if (keys.length) {
        const n = keys.reduce((a, k) => a + c[k], 0);
        sum.innerHTML = n > 0
          ? '<strong>' + n + (n === 1 ? ' item needs' : ' items need') + ' your attention</strong> today. Start with the cards below.'
          : 'Everything is up to date. No registrations or certificate requests are waiting.';
      }
    }
  }

  // ── Activity feed ─────────────────────────────────────────
  function applyActivity(rows) {
    const list = document.querySelector('[data-live-list="activity"]');
    if (!list || !Array.isArray(rows) || !rows.length) return;
    if (String(rows[0].id) === list.dataset.topId) return;          // nothing new
    const fresh = list.dataset.topId ? rows.filter(r => r.id > Number(list.dataset.topId)).map(r => r.id) : [];
    list.innerHTML = rows.map(r => {
      const [verb, icon] = VERBS[r.action] || [r.action.charAt(0) + r.action.slice(1).toLowerCase(), 'fa-circle-info'];
      return '<li' + (fresh.includes(r.id) ? ' class="is-new"' : '') + '>' +
        '<span class="dot" aria-hidden="true"><i class="fas ' + icon + '"></i></span>' +
        '<div class="main"><div class="title">' + esc(r.user) + ' · ' + esc(verb) + ' in ' + esc(r.module) + '</div>' +
        '<div class="meta">' + esc(r.detail) + '</div></div>' +
        '<time class="meta text-nowrap" data-live-ago datetime="' + esc(r.at) + '">' + esc(ago(r.at)) + '</time></li>';
    }).join('');
    list.dataset.topId = rows[0].id;
  }

  // ── Toasts ────────────────────────────────────────────────
  function toastHost() {
    let host = document.getElementById('liveToasts');
    if (!host) {
      host = document.createElement('div');
      host.id = 'liveToasts';
      host.className = 'live-toasts';
      host.setAttribute('role', 'status');
      host.setAttribute('aria-live', 'polite');
      document.body.appendChild(host);
    }
    return host;
  }
  function toast(icon, text, href, cta) {
    const host = toastHost();
    while (host.children.length >= 3) host.firstElementChild.remove();
    const el = document.createElement('div');
    el.className = 'live-toast';
    el.innerHTML =
      '<span class="lt-icon" aria-hidden="true"><i class="fas ' + icon + '"></i></span>' +
      '<div class="lt-body"><div class="lt-title">' + esc(text) + '</div>' +
      (href ? '<div class="lt-actions"><a class="btn btn-primary btn-sm" data-spa href="' + esc(base + href) + '">' + esc(cta) + '</a></div>' : '') +
      '</div><button type="button" class="lt-close" aria-label="Dismiss"><i class="fas fa-xmark" aria-hidden="true"></i></button>';
    const close = () => { el.classList.add('is-leaving'); setTimeout(() => el.remove(), 200); };
    el.querySelector('.lt-close').addEventListener('click', close);
    el.querySelector('a') && el.querySelector('a').addEventListener('click', close);
    let t = setTimeout(close, 12000);                               // pause while hovered or focused
    el.addEventListener('mouseenter', () => clearTimeout(t));
    el.addEventListener('focusin',   () => clearTimeout(t));
    el.addEventListener('mouseleave', () => { t = setTimeout(close, 6000); });
    host.appendChild(el);
  }
  function announceNews(prev, c) {
    Object.keys(NEWS).forEach(k => {
      if (!(k in c) || !(k in prev) || c[k] <= prev[k]) return;
      const d = c[k] - prev[k], n = NEWS[k];
      toast(n.icon, d + ' ' + (d === 1 ? n.one : n.many), n.href, n.cta);
    });
  }

  // ── Polling ───────────────────────────────────────────────
  function setPill(state, text) {
    const pill = document.getElementById('livePill');
    if (!pill) return;
    pill.dataset.state = state;
    pill.querySelector('.live-text').textContent = text;
    if (state !== 'live') pill.querySelector('.live-ago').textContent = '';
    pill.title = state === 'live' ? 'Counts update automatically every 20 seconds'
               : state === 'paused' ? 'Paused while this tab is in the background'
               : state === 'signed-out' ? 'Your session has ended' : 'Cannot reach the server. Retrying…';
  }

  function schedule(ms) { clearTimeout(timer); if (!stopped) timer = setTimeout(poll, ms); }

  async function poll() {
    if (stopped) return;
    if (document.hidden) { setPill('paused', 'Paused'); return; }
    try {
      const r = await fetch(base + 'admin/live.php', { cache: 'no-store', credentials: 'same-origin' });
      if (r.status === 401) {
        stopped = true;
        setPill('signed-out', 'Signed out');
        toast('fa-lock', 'Your session has ended for your security. Please sign in again.', 'login.php', 'Sign in');
        return;
      }
      if (!r.ok) throw new Error(r.status);
      const data = await r.json();
      if (last) announceNews(last, data.counts);
      applyCounts(data.counts);
      if (data.activity) applyActivity(data.activity);
      last = data.counts;
      lastOkAt = Date.now();
      setPill('live', 'Live');
      tickAgo();
      schedule(POLL_MS);
    } catch (e) {
      setPill('offline', 'Offline');
      schedule(RETRY_MS);
    }
  }

  document.addEventListener('visibilitychange', () => {
    if (!document.hidden && !stopped) poll(); else setPill('paused', 'Paused');
  });
  // After an in-place page swap, pick up the new page's live elements right away
  document.addEventListener('spa:load', () => schedule(300));

  document.addEventListener('DOMContentLoaded', () => {
    if (!document.getElementById('sidebar')) return;
    poll();
    setInterval(tickAgo, AGO_MS);
  });
})();
