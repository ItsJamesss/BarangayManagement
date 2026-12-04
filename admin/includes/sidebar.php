<?php
/**
 * DocuNest - Admin Sidebar + Auth Gate  v2.0
 * Include this at the top of every admin page.
 */

// Buffer all output so header() calls remain valid even after HTML is written.
// Always start our own unlimited buffer: php.ini's output_buffering (e.g. 4096 on
// XAMPP) flushes once the page grows past that size, which breaks redirect().
ob_start();

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/schema.php';

// ── Auth ──────────────────────────────────────────────────
requireLogin();
checkSessionTimeout();
ensureSchema();

$currentScript = basename($_SERVER['PHP_SELF']);

// ── Page-level permissions (RBAC) ─────────────────────────
// Every admin page is checked here; pages may add finer checks per action.
$pagePermissions = [
    'dashboard.php'     => 'dashboard.view',
    'residents.php'     => 'residents.view',
    'residents-import.php' => 'residents.manage',
    'verifications.php' => 'verifications.manage',
    'households.php'    => 'residents.view',
    'puroks.php'        => 'puroks.manage',
    'certificates.php'  => 'certificates.process',
    'benefits.php'      => 'benefits.manage',
    'announcements.php' => 'announcements.manage',
    'reports.php'       => 'reports.view',
    'audit.php'         => 'audit.view',
    'users.php'         => 'users.manage',
    'settings.php'      => 'settings.manage',
    'test-email.php'    => 'settings.manage',
    'sync.php'          => 'sync.manage',
    'maintenance.php'   => 'maintenance.manage',
    'security.php'      => 'security.manage',
    'aid.php'           => 'aid.distribute',
    'gis.php'           => 'gis.view',
    'resident-pass.php' => 'passes.print',
];
if (isset($pagePermissions[$currentScript])) {
    requirePermission($pagePermissions[$currentScript]);
}

// ── Cloud mirror is read-only ─────────────────────────────
// Changes are made at the barangay hall server and synced up; the cloud copy
// is for remote viewing and off-site backup.
if (isCloudNode() && !in_array($currentScript, ['profile.php', 'sync.php'], true)
    && ($_SERVER['REQUEST_METHOD'] === 'POST' || isset($_GET['csrf']))) {
    setFlash('warning', 'This is the read-only cloud copy. Please make changes on the barangay hall server; they will sync here automatically.');
    redirect(BASE_URL . 'admin/' . $currentScript);
}

$currentUser  = getCurrentUser();
$settings     = getSettings();
$barangayName = $settings['barangay_name'] ?? 'Barangay Mahayahay';
$systemName   = $settings['system_name']   ?? 'DocuNest';
$logo         = $settings['barangay_logo']     ?? '';
$logo2        = $settings['municipality_logo'] ?? '';

// Pending badge
$pendingCount = 0;
try {
    $db = getDB();
    $pendingCount = (int)$db->query("SELECT COUNT(*) FROM residents WHERE status='pending'")->fetchColumn();
} catch (Exception $e) {}

// Certificate requests waiting for review
$pendingCerts = 0;
try {
    $pendingCerts = (int)$db->query("SELECT COUNT(*) FROM certificate_requests WHERE status='pending'")->fetchColumn();
} catch (Exception $e) {}

// Account verification requests waiting for review
$pendingVerifications = 0;
try {
    $pendingVerifications = (int)$db->query("SELECT COUNT(*) FROM resident_account_verifications WHERE status='pending'")->fetchColumn();
} catch (Exception $e) {}

function isActivePage(array $pages): bool {
    global $currentScript;
    // Sub-pages light up their parent menu item
    $parent = ['residents-import.php' => 'residents.php'][$currentScript] ?? $currentScript;
    return in_array($currentScript, $pages) || in_array($parent, $pages);
}

// User initials
$initials = '';
if ($currentUser) {
    foreach (explode(' ', $currentUser['name']) as $p) {
        $initials .= strtoupper(mb_substr($p, 0, 1));
        if (strlen($initials) >= 2) break;
    }
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="light" data-bs-theme="light">
<head>
<meta charset="UTF-8">
<meta name="color-scheme" content="light">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<title><?= htmlspecialchars($page_title ?? 'Admin') ?>  -  <?= htmlspecialchars($systemName) ?></title>
<!-- Bootstrap 5.3 -->
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/bootstrap/bootstrap.min.css">
<!-- Font Awesome 6 -->
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/fontawesome/css/all.min.css">
<!-- DataTables Bootstrap 5 -->
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/datatables/dataTables.bootstrap5.min.css">
<!-- SweetAlert2 -->
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/sweetalert2/sweetalert2.min.css">
<!-- App styles (tokens in theme.css) -->
<link rel="stylesheet" href="<?= asset('assets/css/style.css') ?>">
<!-- Dashboard (scoped under .dash; loaded here so in-place navigation never shows it unstyled) -->
<link rel="stylesheet" href="<?= asset('assets/css/dashboard.css') ?>">
<!-- jQuery -->
<script src="<?= BASE_URL ?>assets/vendor/jquery/jquery.min.js"></script>
<!-- App globals: defined in <head> so every page script (which runs before the footer) can use them -->
<script>const BASE_URL = '<?= BASE_URL ?>'; const CSRF_TOKEN = '<?= generateCsrfToken() ?>';</script>
<!-- Persistent sidebar: swaps only .page-content on navigation (must load before page scripts) -->
<script src="<?= asset('assets/js/spa-nav.js') ?>"></script>
<!-- Chart.js (loaded in <head> so inline page scripts can use it) -->
<script src="<?= BASE_URL ?>assets/vendor/chartjs/chart.umd.min.js"></script>
<script>
// Charts read their colors from theme.css (--chart-1…6, --chart-text, --chart-grid), so they
// match whichever mode is active. applyChartTheme() re-colors live charts after a theme switch.
(function () {
  function read() {
    var cs = getComputedStyle(document.documentElement), v = function (n) { return cs.getPropertyValue(n).trim(); };
    return {
      palette: [1, 2, 3, 4, 5, 6].map(function (i) { return v('--chart-' + i); }),
      text: v('--chart-text'), grid: v('--chart-grid'), tooltip: v('--chart-tooltip'), surface: v('--surface-solid')
    };
  }
  window.applyChartTheme = function (repaint) {
    if (!window.Chart) return;
    var old = window.CHART_PALETTE || [], t = read();
    window.CHART_PALETTE = t.palette;
    Chart.defaults.color = t.text;
    Chart.defaults.borderColor = t.grid;
    Chart.defaults.scale.grid.color = t.grid;
    Chart.defaults.plugins.legend.labels.color = t.text;
    Chart.defaults.plugins.tooltip.backgroundColor = t.tooltip;
    Chart.defaults.elements.arc.borderColor = t.surface;
    if (!repaint) return;
    var swap = function (c) { var i = old.indexOf(c); return i > -1 ? t.palette[i] : c; };
    Object.values(Chart.instances).forEach(function (ch) {
      ch.data.datasets.forEach(function (d) {
        ['backgroundColor', 'borderColor', 'hoverBackgroundColor', 'pointBorderColor'].forEach(function (k) {
          if (typeof d[k] === 'string') d[k] = swap(d[k]);
          else if (Array.isArray(d[k])) d[k] = d[k].map(swap);
        });
        if (d.borderWidth && ch.config.type === 'doughnut') d.borderColor = t.surface;
      });
      ch.update('none');
    });
  };
  if (window.Chart) {
    Chart.defaults.font.family = "'Manrope','Inter','Segoe UI',system-ui,sans-serif";
    Chart.defaults.font.size = 13;
    Chart.defaults.plugins.legend.labels.usePointStyle = true;
    Chart.defaults.plugins.legend.labels.pointStyle = 'circle';
    Chart.defaults.plugins.legend.labels.boxWidth = 9;
    Chart.defaults.plugins.legend.labels.boxHeight = 9;
    Chart.defaults.plugins.legend.labels.padding = 14;
    Chart.defaults.plugins.tooltip.padding = 12;
    Chart.defaults.plugins.tooltip.cornerRadius = 10;
    Chart.defaults.plugins.tooltip.titleFont = { weight: '600' };
    Chart.defaults.plugins.tooltip.boxPadding = 4;
    Chart.defaults.elements.bar.borderRadius = 6;
    Chart.defaults.elements.arc.borderWidth = 2;
    Chart.defaults.elements.line.borderWidth = 2;
    Chart.defaults.elements.point.radius = 3;
    Chart.defaults.elements.point.hoverRadius = 5;
    Chart.defaults.scale.border = { display: false };
  }
  window.applyChartTheme(false);
})();
</script>
</head>
<body>

<!-- Loading Overlay -->
<div class="loading-overlay" id="loadingOverlay">
  <div class="spinner-border text-primary" style="width:2.5rem;height:2.5rem;" role="status">
    <span class="visually-hidden">Loading…</span>
  </div>
  <p>Please wait…</p>
</div>

<!-- Sidebar Overlay (mobile) -->
<div class="sidebar-overlay" id="sidebarOverlay"></div>

<?php $flash = getFlash(); if ($flash): ?>
<div id="flashMessage" class="position-fixed top-0 start-50 translate-middle-x mt-3" style="z-index:9998;min-width:320px;max-width:520px;">
  <div class="alert alert-<?= $flash['type'] === 'error' ? 'danger' : htmlspecialchars($flash['type']) ?> alert-auto-dismiss shadow-lg d-flex align-items-center gap-2" role="alert" style="border-radius:12px;">
    <?php if ($flash['type']==='success'): ?><i class="fas fa-check-circle fa-lg flex-shrink-0"></i>
    <?php elseif (in_array($flash['type'],['error','danger'])): ?><i class="fas fa-exclamation-circle fa-lg flex-shrink-0"></i>
    <?php elseif ($flash['type']==='warning'): ?><i class="fas fa-exclamation-triangle fa-lg flex-shrink-0"></i>
    <?php else: ?><i class="fas fa-info-circle fa-lg flex-shrink-0"></i>
    <?php endif; ?>
    <span><?= htmlspecialchars($flash['message']) ?></span>
    <button type="button" class="btn-close ms-auto flex-shrink-0" data-bs-dismiss="alert" aria-label="Close"></button>
  </div>
</div>
<?php endif; ?>

<!-- ════════════════ SIDEBAR ════════════════ -->
<div class="sidebar" id="sidebar">

  <!-- Brand -->
  <a href="<?= BASE_URL ?>admin/dashboard.php" class="sidebar-brand text-decoration-none">
    <?php if (!empty($logo) && file_exists(UPLOAD_PATH . 'logos/' . $logo)): ?>
      <img src="<?= UPLOAD_URL ?>logos/<?= htmlspecialchars($logo) ?>" width="38" height="38" alt=""
           style="border-radius:50%;object-fit:cover;border:2px solid rgba(255,255,255,.2);flex-shrink:0;">
    <?php else: ?>
      <div class="sidebar-brand-logo"><i class="fas fa-building-columns"></i></div>
    <?php endif; ?>
    <?php if (!empty($logo2) && file_exists(UPLOAD_PATH . 'logos/' . $logo2)): ?>
      <img src="<?= UPLOAD_URL ?>logos/<?= htmlspecialchars($logo2) ?>" width="34" height="34" alt=""
           style="border-radius:50%;object-fit:cover;border:2px solid rgba(255,255,255,.18);flex-shrink:0;margin-left:-10px;">
    <?php endif; ?>
    <div class="sidebar-brand-text">
      <span class="app-name"><?= htmlspecialchars($systemName) ?></span>
      <span class="brgy-name"><?= htmlspecialchars($barangayName) ?></span>
    </div>
  </a>

  <!-- Navigation (items are shown only if the role has permission) -->
  <?php
  // Aid badge: open events that still have eligible households/residents waiting.
  // An event where everyone has received drops off, even before it is closed.
  // Working this out reads the whole population, so it is shared for a minute rather than run on every page.
  $pendingAidEvents = 0; $aidWaiting = 0;
  if (can('aid.distribute')) {
    try {
      $openEvents = $db->query("SELECT * FROM aid_events WHERE status='open' ORDER BY id")->fetchAll();
      if ($openEvents) {
        [$pendingAidEvents, $aidWaiting] = cacheRemember('aid_badge_' . implode('-', array_column($openEvents, 'id')), 60, function () use ($openEvents) {
          require_once __DIR__ . '/../../includes/aid.php';
          $events = $waiting = 0;
          foreach ($openEvents as $ev) {
            $left = aidOutstanding($ev);
            if ($left > 0) { $events++; $waiting += $left; }
          }
          return [$events, $waiting];
        });
      }
    } catch (Exception $e) {}
  }
  $aidBadgeTitle = $pendingAidEvents
    ? $pendingAidEvents . ' open event' . ($pendingAidEvents > 1 ? 's' : '') . ' · ' . $aidWaiting . ' still to receive'
    : '';
  $navGroups = [
    'Main' => [
      ['dashboard.php',     'fa-gauge-high',        'Dashboard',        'dashboard.view'],
      ['gis.php',           'fa-map',               'GIS Map',          'gis.view'],
    ],
    'Records' => [
      ['residents.php',     'fa-users',             'Residents',        'residents.view', $pendingCount],
      ['verifications.php', 'fa-user-check',        'Verifications',    'verifications.manage', $pendingVerifications],
      ['households.php',    'fa-house-chimney',     'Households',       'residents.view'],
      ['puroks.php',        'fa-map-location-dot',  'Puroks',           'puroks.manage'],
    ],
    'Services' => [
      ['certificates.php',  'fa-file-signature',    'Certificates',     'certificates.process', $pendingCerts],
      ['aid.php',           'fa-box-open',          'Aid Distribution', 'aid.distribute', $pendingAidEvents, 'info', $aidBadgeTitle],
      ['blotter.php',       'fa-scale-balanced',    'Blotter',          can('blotter.view') ? 'blotter.view' : 'blotter.create'],
      ['benefits.php',      'fa-hand-holding-heart','Benefits',         'benefits.manage'],
    ],
    'Communication' => [
      ['announcements.php', 'fa-bullhorn',          'Announcements',    'announcements.manage'],
    ],
    'Reports' => [
      ['reports.php',       'fa-chart-bar',         'Reports',          'reports.view'],
      ['audit.php',         'fa-clock-rotate-left', 'Audit Log',        'audit.view'],
    ],
    'Administration' => [
      ['users.php',         'fa-user-shield',       'Users & Roles',    'users.manage'],
      ['settings.php',      'fa-sliders',           'Settings',         'settings.manage'],
      ['sync.php',          'fa-cloud-arrow-up',    'Sync & Backup',    'sync.manage'],
      ['maintenance.php',   'fa-screwdriver-wrench','Maintenance',      'maintenance.manage'],
      ['security.php',      'fa-shield-halved',     'Login Security',   'security.manage', can('security.manage') ? count(securityLockedUsernames()) : 0],
    ],
  ];
  ?>
  <nav class="sidebar-nav">
    <ul class="list-unstyled m-0">
      <?php foreach ($navGroups as $group => $items):
        $items = array_filter($items, fn($i) => can($i[3]));
        if (!$items) continue; ?>
      <li><div class="nav-section-label"><?= $group ?></div></li>
      <?php foreach ($items as $i): ?>
      <li class="nav-item">
        <a href="<?= BASE_URL ?>admin/<?= $i[0] ?>" class="nav-link <?= isActivePage([$i[0]]) ? 'active' : '' ?>">
          <span class="nav-icon"><i class="fas <?= $i[1] ?>"></i></span><?= $i[2] ?>
          <?php if (!empty($i[4])): ?><span class="badge ms-auto <?= ($i[5] ?? '') === 'info' ? 'badge-open' : '' ?>"<?= !empty($i[6]) ? ' title="' . htmlspecialchars($i[6]) . '"' : '' ?>><?= (int)$i[4] ?></span><?php endif; ?>
        </a>
      </li>
      <?php endforeach; endforeach; ?>
    </ul>
  </nav>

  <!-- Sidebar Footer -->
  <div class="sidebar-footer">
    <a href="<?= BASE_URL ?>admin/profile.php" class="sidebar-user text-decoration-none" title="My profile">
      <?php if (!empty($currentUser['profile_photo']) && file_exists(UPLOAD_PATH . 'profiles/' . $currentUser['profile_photo'])): ?>
        <img src="<?= UPLOAD_URL ?>profiles/<?= htmlspecialchars($currentUser['profile_photo']) ?>"
             class="user-avatar" alt="">
      <?php else: ?>
        <div class="user-avatar-text"><?= htmlspecialchars($initials) ?></div>
      <?php endif; ?>
      <div class="user-info">
        <span class="user-name"><?= htmlspecialchars($currentUser['name'] ?? 'User') ?></span>
        <span class="user-role"><?= ucfirst(htmlspecialchars($currentUser['role'] ?? 'staff')) ?></span>
      </div>
    </a>
    <a href="<?= BASE_URL ?>logout.php" class="btn-logout" title="Sign out" aria-label="Sign out">
      <i class="fas fa-arrow-right-from-bracket"></i>
    </a>
  </div>

</div><!-- /sidebar -->

<!-- ════════════════ MAIN CONTENT ════════════════ -->
<div class="main-content" id="mainContent">

  <!-- Topbar -->
  <div class="topbar">
    <button class="btn-sidebar-toggle" id="sidebarToggle" title="Toggle sidebar">
      <i class="fas fa-bars"></i>
    </button>

    <!-- Breadcrumb / title -->
    <div class="topbar-title d-none d-md-flex">
      <span class="crumb-root"><?= htmlspecialchars($systemName) ?></span>
      <i class="fas fa-chevron-right crumb-sep"></i>
      <span><?= htmlspecialchars($page_title ?? 'Dashboard') ?></span>
    </div>

    <div class="topbar-actions ms-auto">
      <!-- Offline-first status: LAN server + cloud sync state -->
      <a href="<?= can('sync.manage') ? BASE_URL . 'admin/sync.php' : '#' ?>" class="sync-pill d-none d-xl-inline-flex" id="syncPill" title="Sync status">
        <span class="sync-dot"></span><span class="sync-text"><?= isCloudNode() ? 'Cloud copy' : 'LAN server' ?></span>
      </a>
      <!-- Live updates status (assets/js/live.js) -->
      <span class="live-pill d-none d-sm-inline-flex" id="livePill" data-state="live" title="Counts update automatically">
        <span class="live-dot" aria-hidden="true"></span><span class="live-text">Live</span><span class="live-ago d-none d-lg-inline"></span>
      </span>
      <!-- Date / time -->
      <span class="topbar-date d-none d-xxl-inline" id="topbar-clock"></span>

      <!-- Public portal link -->
      <a href="<?= BASE_URL ?>" target="_blank"
         class="topbar-icon-btn d-none d-sm-flex" title="Public Portal"
         data-bs-toggle="tooltip" data-bs-placement="bottom">
        <i class="fas fa-arrow-up-right-from-square" style="font-size:.8rem;"></i>
      </a>

      <!-- Pending registrations (shown and hidden live by live.js) -->
      <a href="<?= BASE_URL ?>admin/residents.php?action=pending" id="liveBell"
         class="topbar-icon-btn"<?= $pendingCount > 0 ? '' : ' hidden' ?>
         aria-label="<?= $pendingCount ?> registration<?= $pendingCount === 1 ? '' : 's' ?> waiting for approval"
         title="<?= $pendingCount ?> registration<?= $pendingCount === 1 ? '' : 's' ?> waiting for approval">
        <i class="fas fa-bell" aria-hidden="true"></i>
        <span class="notif-dot"></span>
      </a>

      <!-- User pill -->
      <a href="<?= BASE_URL ?>admin/profile.php" class="topbar-user">
        <?php if (!empty($currentUser['profile_photo']) && file_exists(UPLOAD_PATH . 'profiles/' . $currentUser['profile_photo'])): ?>
          <img src="<?= UPLOAD_URL ?>profiles/<?= htmlspecialchars($currentUser['profile_photo']) ?>" alt="">
        <?php else: ?>
          <div class="user-initials"><?= htmlspecialchars($initials) ?></div>
        <?php endif; ?>
        <span class="topbar-user-name d-none d-lg-inline"><?= htmlspecialchars(explode(' ', $currentUser['name'] ?? 'User')[0]) ?></span>
      </a>
    </div>
  </div><!-- /topbar -->

  <?php if (isCloudNode()): ?>
  <div class="cloud-banner"><i class="fas fa-cloud"></i> You are viewing the <strong>read-only cloud copy</strong>. Records are updated automatically from the barangay hall server.</div>
  <?php endif; ?>

  <!-- Page content -->
  <div class="page-content">
  <?php if (isMaintenanceMode()): ?>
    <div class="alert alert-warning d-flex align-items-center gap-2 mb-3" role="status">
      <i class="fas fa-screwdriver-wrench flex-shrink-0"></i>
      <span><strong>Maintenance mode is on.</strong> Only Super Administrators can use the system right now.</span>
      <a href="<?= BASE_URL ?>admin/maintenance.php" class="ms-auto fw-semibold text-nowrap">Turn off</a>
    </div>
  <?php endif; ?>
