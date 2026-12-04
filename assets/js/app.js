/**
 * DocuNest - Application JavaScript
 * Barangay Mahayahay E-Record Management System
 *
 * Two kinds of setup live here:
 *  - Layout setup (sidebar, session timer, global helpers) runs ONCE per full page load.
 *  - Content setup (initPageContent) runs on first load AND every time spa-nav.js
 *    swaps a new page into .page-content, scoped to that new content only.
 */

// ════════════════ CONTENT SETUP (re-runnable) ════════════════
// Make a list table fit its panel instead of scrolling sideways. Tightens step by step
// until it fits: fit-1 (tighter cells, no minimum widths) → fit-2 (14px text, short
// values and headers may wrap) → fit-3 (13px, the smallest allowed) → stack (rows become
// "Label: value" cards on narrow screens, so there is never a sideways scrollbar). Re-checks when the
// panel changes size (window resize, zoom, sidebar toggle) and after every redraw.
// dt-hide-optional: drop low-priority columns (see OPTIONAL in columnLayout) so laptops keep a real table;
// dt-stack: each row becomes a card (always fits) — only reached on genuinely narrow screens
const FIT_LEVELS = ['dt-fit-1', 'dt-fit-2', 'dt-fit-3', 'dt-hide-optional', 'dt-hide-optional-2', 'dt-stack'];
function fitTable(table) {
    const box = table.parentElement;                         // the DataTables column that would scroll
    if (!box || table.__fitWatched) return;
    table.__fitWatched = true;
    const outer = table.closest('.table-responsive');        // some pages also wrap the whole list in one
    const overflows = () => box.scrollWidth > box.clientWidth + 1 || (outer && outer.scrollWidth > outer.clientWidth + 1);
    // Each cell carries its column name, shown as the label when rows are stacked
    const label = () => {
        const heads = [...table.querySelectorAll('thead th')].map(th => th.textContent.replace(/\s+/g, ' ').trim());
        table.querySelectorAll('tbody tr').forEach(tr => [...tr.children].forEach((td, i) => {
            if (heads[i] && !td.hasAttribute('data-label')) td.setAttribute('data-label', heads[i]);
        }));
        // Dates may only break between the date and the time: "May 24, 2026" / "06:57 PM"
        table.querySelectorAll('tbody td.dt-date').forEach(td => {
            const walk = document.createTreeWalker(td, NodeFilter.SHOW_TEXT);
            for (let n = walk.nextNode(); n; n = walk.nextNode()) {
                n.nodeValue = n.nodeValue
                    .replace(/([A-Za-z]{3,9}) (\d{1,2}), (\d{4})/g, '$1 $2, $3')
                    .replace(/(\d{1,2}:\d{2}) ?([AaPp][Mm])/g, '$1 $2');
            }
        });
    };
    // Hysteresis: a more compact level is always taken when needed, but a roomier one only once the
    // panel has really grown. Otherwise a page scrollbar appearing/disappearing (~17px, caused by the
    // level change itself making rows taller/shorter) flips the table between two levels forever.
    const RELAX_PX = 32;
    let level = -1, levelWidth = 0, lastBoxWidth = -1;
    const apply = n => { table.classList.remove(...FIT_LEVELS); table.classList.add(...FIT_LEVELS.slice(0, n + 1)); };
    const fit = () => {
        label();
        const width = box.clientWidth;
        table.classList.remove(...FIT_LEVELS);
        let need = -1;
        for (let i = 0; i < FIT_LEVELS.length; i++) {
            if (!overflows()) break;
            table.classList.add(FIT_LEVELS[i]);
            need = i;
        }
        if (need < level && width - levelWidth < RELAX_PX) { apply(level); return; }   // not enough new room: stay put
        level = need;
        levelWidth = width;
    };
    let raf = 0;
    const schedule = () => { cancelAnimationFrame(raf); raf = requestAnimationFrame(fit); };
    if (window.ResizeObserver) {
        // React to the panel's width only; height changes (more/fewer rows, wrapping) never need a refit
        new ResizeObserver(() => {
            if (box.clientWidth === lastBoxWidth) return;
            lastBoxWidth = box.clientWidth;
            schedule();
        }).observe(box);
    } else window.addEventListener('resize', schedule);
    $(table).on('draw.dt', schedule);                         // new page of rows / search results
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(schedule);   // web font changed text widths
    fit();
}

// Size list-table columns by what they hold, read from the header text, so every
// list page fits its panel without per-page tweaks:
//   main text (title, name, address…) → wraps, but keeps a readable minimum width
//   short values (status, codes, numbers…) → stay on one line;  dates → date / time on two lines at most
//   actions → shrink to the buttons;  "#" row counters → hidden
function columnLayout(table) {
    const WIDE = /^(title|description|address|note|remarks?)$/i;
    const TEXT = /^(name|full name|requester|resident|program|complainant|respondent|head|certificate|user|author|email|released by|created by|household)$/i;
    const DATE = /(date|time|published|registered|submitted|last login|created|updated)/i;   // may break between date and time
    // Hidden first when a table is too wide (still shown in the stacked-card view and on the record's own page)
    const OPTIONAL  = /^(registered|gender|sex|age|purok|created|updated|submitted|last login|joined)$/i;
    const OPTIONAL2 = /^(household no\.?|family role|relationship|category|type|email)$/i;   // second round, before stacking
    const defs = [];
    $(table).find('thead th').each(function (i) {
        const label = $(this).text().replace(/\s+/g, ' ').trim();
        const opt = OPTIONAL.test(label) ? ' dt-optional' : OPTIONAL2.test(label) ? ' dt-optional-2' : '';
        if (label === '#')                    defs.push({ targets: i, visible: false });
        else if (/^actions?$/i.test(label))   defs.push({ targets: i, className: 'dt-actions', orderable: false });
        else if (WIDE.test(label))            defs.push({ targets: i, className: 'dt-wide' + opt });
        else if (TEXT.test(label))            defs.push({ targets: i, className: 'dt-text' + opt });
        else if (DATE.test(label))            defs.push({ targets: i, className: 'dt-date' + opt });
        else                                  defs.push({ targets: i, className: 'dt-short' + opt });
    });
    return defs;
}

window.initPageContent = function (root) {
    root = root || document;

    // ── Search-as-you-type pickers ──────────────────────────
    // <select data-lookup="url"> holds only the chosen option; a search box above it
    // fetches up to 20 matches, so the page never lists every resident or household.
    root.querySelectorAll('select[data-lookup]').forEach(function (sel) {
        if (sel.dataset.lookupReady) return;
        sel.dataset.lookupReady = '1';
        const placeholder = sel.options[0] && sel.options[0].value === '' ? sel.options[0].text : '';
        const box = document.createElement('input');
        box.type = 'search';
        box.className = 'form-control form-control-sm mb-1';
        box.placeholder = 'Type a name or number to search…';
        box.setAttribute('aria-label', 'Search ' + (sel.name || 'options'));
        sel.parentNode.insertBefore(box, sel);
        let timer = null, seq = 0;
        box.addEventListener('input', function () {
            clearTimeout(timer);
            const q = box.value.trim();
            if (q.length < 2) return;
            timer = setTimeout(function () {
                const mine = ++seq;
                fetch(sel.dataset.lookup + '&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (rows) {
                        if (mine !== seq) return;                // a newer search has started
                        sel.innerHTML = '';
                        sel.add(new Option(rows.length ? (placeholder || 'Select') + ' (' + rows.length + (rows.length === 20 ? '+' : '') + ' found)' : 'No matches', ''));
                        rows.forEach(function (row) { sel.add(new Option(row.label, row.id)); });
                        if (rows.length === 1) sel.selectedIndex = 1;
                    })
                    .catch(function () {});
            }, 250);
        });
    });

    // ── DataTables Initialization ───────────────────────────
    if (typeof $ !== 'undefined' && typeof $.fn !== 'undefined' && typeof $.fn.DataTable !== 'undefined') {
        $(root).find('.datatable').each(function () {
            if (!$.fn.DataTable.isDataTable(this)) {
                // Server-paged lists hold one page only: searching or sorting it here would hide other pages' rows
                const server = this.hasAttribute('data-server-paged');
                $(this).DataTable({
                    paging: !server, searching: !server, info: !server, ordering: !server,
                    pageLength: 25,
                    responsive: true,
                    autoWidth: false,          // size columns to content; frozen pixel widths overflow the panel
                    order: [],
                    columnDefs: columnLayout(this),
                    language: {
                        search:         'Search:',
                        lengthMenu:     'Show _MENU_ entries',
                        info:           'Showing _START_ to _END_ of _TOTAL_ entries',
                        infoEmpty:      'No entries found',
                        infoFiltered:   '(filtered from _MAX_ total entries)',
                        paginate: {
                            first:    '&laquo;',
                            last:     '&raquo;',
                            next:     '&rsaquo;',
                            previous: '&lsaquo;',
                        }
                    },
                    dom: "<'row'<'col-sm-12 col-md-6'l><'col-sm-12 col-md-6'f>>" +
                         "<'row'<'col-sm-12'tr>>" +
                         "<'row'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>",
                });
                fitTable(this);
            }
        });
    }

    // ── Plain tables: scroll sideways inside their card on phones instead of clipping ──
    root.querySelectorAll('table.table, table.dash-table').forEach(t => {
        if (t.classList.contains('datatable') || t.closest('.table-responsive, .dataTables_wrapper')) return;
        const wrap = document.createElement('div');
        wrap.className = 'table-responsive';
        t.parentNode.insertBefore(wrap, t);
        wrap.appendChild(t);
    });

    // ── SweetAlert2 Confirm Delete ──────────────────────────
    root.querySelectorAll('[data-confirm-delete]').forEach(btn => {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            const href    = this.getAttribute('href') || this.getAttribute('data-href');
            const name    = this.getAttribute('data-confirm-delete') || 'this record';
            const message = this.getAttribute('data-message') || `Are you sure you want to delete ${name}?`;

            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title:             'Confirm Delete',
                    text:              message,
                    icon:              'warning',
                    showCancelButton:  true,
                    confirmButtonColor:'#DC2626',
                    cancelButtonColor: '#334155',
                    confirmButtonText: 'Yes, Delete',
                    cancelButtonText:  'Cancel',
                    reverseButtons:    true,
                }).then(result => {
                    if (result.isConfirmed && href) {
                        window.location.href = href;
                    }
                });
            } else if (confirm(message) && href) {
                window.location.href = href;
            }
        });
    });

    // Generic confirm action
    root.querySelectorAll('[data-confirm]').forEach(btn => {
        btn.addEventListener('click', function (e) {
            const message = this.getAttribute('data-confirm');
            const href    = this.getAttribute('href') || this.getAttribute('data-href');
            if (!message) return;
            e.preventDefault();
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title:             'Confirm Action',
                    text:              message,
                    icon:              'question',
                    showCancelButton:  true,
                    confirmButtonColor:'#1E3A8A',
                    cancelButtonColor: '#334155',
                    confirmButtonText: 'Yes, Proceed',
                    reverseButtons:    true,
                }).then(result => {
                    if (!result.isConfirmed) return;
                    if (href) window.location.href = href;
                    else if (this.form) this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit();
                });
            } else if (confirm(message)) {
                if (href) window.location.href = href;
                else if (this.form) this.form.submit();
            }
        });
    });

    // ── Auto-dismiss Alerts ─────────────────────────────────
    root.querySelectorAll('.alert-auto-dismiss').forEach(alert => {
        setTimeout(() => {
            alert.style.transition = 'opacity 0.5s ease';
            alert.style.opacity = '0';
            setTimeout(() => alert.remove(), 500);
        }, 5000);
    });

    // ── Form Loading State ──────────────────────────────────
    root.querySelectorAll('form[data-loading]').forEach(form => {
        form.addEventListener('submit', function () {
            const btn = this.querySelector('[type="submit"]');
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Processing...';
            }
        });
    });

    // ── Image Preview ───────────────────────────────────────
    root.querySelectorAll('input[type="file"][data-preview]').forEach(input => {
        input.addEventListener('change', function () {
            const previewId = this.getAttribute('data-preview');
            const preview   = document.getElementById(previewId);
            if (!preview) return;
            const file = this.files[0];
            if (file && file.type.startsWith('image/')) {
                const reader = new FileReader();
                reader.onload = e => {
                    preview.src = e.target.result;
                    preview.style.display = 'block';
                };
                reader.readAsDataURL(file);
            }
        });
    });

    // ── Character Counter ───────────────────────────────────
    root.querySelectorAll('textarea[maxlength], textarea[data-maxlength]').forEach(textarea => {
        const max     = textarea.maxLength || parseInt(textarea.getAttribute('data-maxlength'));
        const counter = document.createElement('div');
        counter.className = 'form-text text-end mt-1';
        counter.textContent = `0 / ${max}`;
        textarea.parentNode.insertBefore(counter, textarea.nextSibling);
        textarea.addEventListener('input', () => {
            const len = textarea.value.length;
            counter.textContent = `${len} / ${max}`;
            counter.classList.toggle('text-danger', len >= max * 0.9);
        });
    });

    // ── Password Strength ───────────────────────────────────
    root.querySelectorAll('input[type="password"][data-strength]').forEach(input => {
        const strengthId = input.getAttribute('data-strength');
        const bar = document.getElementById(strengthId);
        if (!bar) return;
        input.addEventListener('input', () => {
            const val = input.value;
            let score = 0;
            if (val.length >= 8) score++;
            if (/[A-Z]/.test(val)) score++;
            if (/[a-z]/.test(val)) score++;
            if (/[0-9]/.test(val)) score++;
            if (/[^A-Za-z0-9]/.test(val)) score++;
            const colors = ['#b42318','#c4320a','#b54708','#15803d','#067647'];
            const labels = ['Very Weak','Weak','Fair','Strong','Very Strong'];
            bar.style.width  = (score * 20) + '%';
            bar.style.background = colors[score - 1] || '#e5e7eb';
            bar.setAttribute('title', labels[score - 1] || '');
        });
    });

    // ── Show/Hide Password ──────────────────────────────────
    root.querySelectorAll('[data-toggle-password]').forEach(btn => {
        btn.addEventListener('click', function () {
            const inputId = this.getAttribute('data-toggle-password');
            const input   = document.getElementById(inputId);
            if (!input) return;
            const isPassword = input.type === 'password';
            input.type = isPassword ? 'text' : 'password';
            const icon = this.querySelector('i');
            if (icon) {
                icon.className = isPassword ? 'fas fa-eye-slash' : 'fas fa-eye';
            }
        });
    });

    // ── Bootstrap Tooltip Init ──────────────────────────────
    if (typeof bootstrap !== 'undefined') {
        root.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => {
            bootstrap.Tooltip.getOrCreateInstance(el);
        });
    }
};

// ════════════════ LAYOUT SETUP (once per full load) ════════════════
document.addEventListener('DOMContentLoaded', function () {

    // ── Sidebar Toggle ──────────────────────────────────────
    const sidebar        = document.getElementById('sidebar');
    const mainContent    = document.getElementById('mainContent');
    const sidebarToggle  = document.getElementById('sidebarToggle');
    const sidebarOverlay = document.getElementById('sidebarOverlay');

    function openSidebar() {
        if (!sidebar) return;
        if (window.innerWidth <= 768) {
            sidebar.classList.add('mobile-open');
            if (sidebarOverlay) sidebarOverlay.classList.add('show');
        } else {
            sidebar.classList.remove('collapsed');
            if (mainContent) mainContent.classList.remove('expanded');
        }
    }

    function closeSidebar() {
        if (!sidebar) return;
        if (window.innerWidth <= 768) {
            sidebar.classList.remove('mobile-open');
            if (sidebarOverlay) sidebarOverlay.classList.remove('show');
        } else {
            sidebar.classList.add('collapsed');
            if (mainContent) mainContent.classList.add('expanded');
        }
    }

    function toggleSidebar() {
        if (!sidebar) return;
        if (window.innerWidth <= 768) {
            sidebar.classList.contains('mobile-open') ? closeSidebar() : openSidebar();
        } else {
            sidebar.classList.contains('collapsed') ? openSidebar() : closeSidebar();
        }
    }

    if (sidebarToggle) {
        sidebarToggle.addEventListener('click', toggleSidebar);
    }
    if (sidebarOverlay) {
        sidebarOverlay.addEventListener('click', closeSidebar);
    }
    // spa-nav.js closes the mobile drawer after an in-place navigation
    window.closeMobileSidebar = function () {
        if (sidebar && window.innerWidth <= 768) closeSidebar();
    };

    // ── Active Menu Highlighting ────────────────────────────
    // sidebar.php already marks the active link; spa-nav.js updates it after each swap.

    // ── Submenu Toggles ─────────────────────────────────────
    document.querySelectorAll('[data-submenu]').forEach(toggle => {
        toggle.addEventListener('click', function (e) {
            e.preventDefault();
            const targetId = this.getAttribute('data-submenu');
            const submenu  = document.getElementById(targetId);
            if (submenu) {
                const isOpen = submenu.classList.contains('show');
                submenu.classList.toggle('show', !isOpen);
                this.setAttribute('aria-expanded', !isOpen);
                const chevron = this.querySelector('.submenu-chevron');
                if (chevron) chevron.style.transform = isOpen ? '' : 'rotate(90deg)';
            }
        });
    });

    // ── Session Timeout Warning ─────────────────────────────
    const sessionTimeoutMinutes = 20;
    const warningMinutes        = 18;
    const baseUrl = typeof BASE_URL !== 'undefined' ? BASE_URL : '/';
    let warningShown = false;
    let warnTimer = null, logoutTimer = null;

    function setupSessionTimer() {
        clearTimeout(warnTimer);
        clearTimeout(logoutTimer);

        // Warning at 18 minutes
        warnTimer = setTimeout(() => {
            if (!warningShown && typeof Swal !== 'undefined') {
                warningShown = true;
                let countdown = (sessionTimeoutMinutes - warningMinutes) * 60;
                Swal.fire({
                    title:             'Session Expiring Soon',
                    html:              `Your session will expire in <strong id="countdown">${countdown}</strong> seconds due to inactivity.`,
                    icon:              'warning',
                    showCancelButton:  true,
                    confirmButtonText: 'Stay Logged In',
                    cancelButtonText:  'Log Out',
                    confirmButtonColor:'#1E3A8A',
                    allowOutsideClick: false,
                    didOpen: () => {
                        const interval = setInterval(() => {
                            countdown--;
                            const el = document.getElementById('countdown');
                            if (el) el.textContent = countdown;
                            if (countdown <= 0) {
                                clearInterval(interval);
                                Swal.close();
                                window.location.href = baseUrl + 'logout.php';
                            }
                        }, 1000);
                    },
                }).then(result => {
                    if (result.isConfirmed) {
                        // Ping server to refresh session
                        fetch(baseUrl + 'admin/ping.php', { method: 'POST' });
                        warningShown = false;
                        setupSessionTimer();
                    } else {
                        window.location.href = baseUrl + 'logout.php';
                    }
                });
            }
        }, warningMinutes * 60 * 1000);

        // Force redirect at 20 minutes
        logoutTimer = setTimeout(() => {
            window.location.href = baseUrl + 'logout.php';
        }, sessionTimeoutMinutes * 60 * 1000);
    }

    // Only set up timer if user appears logged in (sidebar exists)
    if (document.getElementById('sidebar')) {
        setupSessionTimer();
        // Every in-place navigation is a server request that refreshes the session,
        // so restart the client-side countdown too.
        window.resetSessionTimer = function () {
            if (!warningShown) setupSessionTimer();
        };
    }

    // ── Audit client-side actions (exports / prints) ────────
    // Data Privacy Act accountability: every export and print is logged server-side.
    window.logClientEvent = function (action, detail) {
        if (typeof BASE_URL === 'undefined' || typeof CSRF_TOKEN === 'undefined') return;
        const body = new URLSearchParams({ action, detail, page: document.title, csrf_token: CSRF_TOKEN });
        try { navigator.sendBeacon(BASE_URL + 'admin/audit-event.php', body); } catch (e) {}
    };

    // ── Export CSV ──────────────────────────────────────────
    window.exportTableCSV = function (tableId, filename) {
        const table = document.getElementById(tableId);
        if (!table) return;
        logClientEvent('EXPORT', (filename || tableId) + ' (' + Math.max(0, table.querySelectorAll('tbody tr').length) + ' rows)');
        const rows  = table.querySelectorAll('tr');
        const csv   = [];
        rows.forEach(row => {
            const cells = row.querySelectorAll('th, td');
            const rowData = [];
            cells.forEach(cell => {
                let text = cell.innerText.replace(/"/g, '""').replace(/\n/g, ' ').trim();
                rowData.push(`"${text}"`);
            });
            csv.push(rowData.join(','));
        });
        const blob = new Blob([csv.join('\n')], { type: 'text/csv;charset=utf-8;' });
        const url  = URL.createObjectURL(blob);
        const a    = document.createElement('a');
        a.href     = url;
        a.download = (filename || 'export') + '_' + new Date().toISOString().slice(0,10) + '.csv';
        a.click();
        URL.revokeObjectURL(url);
    };

    // ── Print Page ──────────────────────────────────────────
    window.printPage = function () {
        logClientEvent('PRINT', location.pathname.split('/').pop() + location.search);
        window.print();
    };

    // Topbar + flash message live outside .page-content, so the first run covers the whole document.
    initPageContent(document);
});
