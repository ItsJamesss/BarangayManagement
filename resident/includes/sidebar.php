<?php
/**
 * DocuNest - Resident Portal Sidebar & Layout Header
 * Matches the admin dashboard layout, styling, and navigation.
 */
ob_start();

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/resident-auth.php';

requireResident();
$account = currentResidentAccount();
if (!$account) {
    setFlash('warning', 'Your account is not active. Please contact the barangay hall.');
    redirect(BASE_URL . 'login.php');
}
if (!$account['resident_no']) {
    $account['resident_no'] = assignResidentNo((int)$account['id']);
}

$db           = getDB();
$settings     = getSettings();
$barangayName = $settings['barangay_name'] ?? 'Barangay Mahayahay';
$systemName   = $settings['system_name']   ?? 'DocuNest';
$logo         = $settings['barangay_logo']     ?? '';
$logo2        = $settings['municipality_logo'] ?? '';

// Resident record details
$resident = null;
if (!empty($account['resident_id'])) {
    $st = $db->prepare("SELECT r.*, p.name AS purok_name FROM residents r LEFT JOIN puroks p ON p.id = r.purok_id WHERE r.id = ?");
    $st->execute([$account['resident_id']]);
    $resident = $st->fetch() ?: null;
} elseif (!empty($account['id'])) {
    $st = $db->prepare("SELECT r.*, p.name AS purok_name FROM residents r LEFT JOIN puroks p ON p.id = r.purok_id WHERE r.user_id = ?");
    $st->execute([$account['id']]);
    $resident = $st->fetch() ?: null;
}

// In-progress certificate requests count
$inProgressCount = 0;
try {
    $st = $db->prepare("SELECT COUNT(*) FROM resident_account_requests a
                        JOIN certificate_requests c ON c.reference_no = a.reference_no
                        WHERE a.account_id = ? AND c.status IN ('pending', 'approved', 'paid')");
    $st->execute([$account['id']]);
    $inProgressCount = (int)$st->fetchColumn();
} catch (Exception $e) {}

$currentScript = basename($_SERVER['PHP_SELF']);
function isResidentPageActive(string $page): bool {
    global $currentScript;
    return $currentScript === $page;
}

// User Initials
$initials = '';
$fullName = trim($account['full_name'] ?? 'Resident');
foreach (preg_split('/\s+/', $fullName) as $w) {
    $initials .= mb_strtoupper(mb_substr($w, 0, 1));
    if (mb_strlen($initials) >= 2) break;
}
$firstName = explode(' ', $fullName)[0];

$navGroups = [
    'Main' => [
        ['dashboard.php', 'fa-gauge-high', 'Dashboard', 0],
        ['citizen-pass.php', 'fa-id-card', 'My Citizen Pass', 0],
        ['family.php', 'fa-people-roof', 'My Family', 0],
    ],
    'Services' => [
        ['request-certificate.php', 'fa-file-signature', 'Request Certificate', 0],
        ['requests.php', 'fa-file-lines', 'My Requests', $inProgressCount],
        ['benefits.php', 'fa-hand-holding-heart', 'Benefits & Aid', 0],
    ],
    'Community' => [
        ['announcements.php', 'fa-bullhorn', 'Announcements', 0],
        ['household.php', 'fa-house-chimney', 'Household', 0],
    ],
    'Account' => [
        ['account.php', 'fa-user-gear', 'Account Settings', 0],
    ],
];
?>
<!DOCTYPE html>
<html lang="en" data-theme="light" data-bs-theme="light">
<head>
<meta charset="UTF-8">
<meta name="color-scheme" content="light">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<title><?= htmlspecialchars($page_title ?? 'Resident Portal') ?>  -  <?= htmlspecialchars($systemName) ?></title>
<!-- Bootstrap 5.3 -->
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/bootstrap/bootstrap.min.css">
<!-- Font Awesome 6 -->
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/fontawesome/css/all.min.css">
<!-- App styles (tokens in theme.css) -->
<link rel="stylesheet" href="<?= asset('assets/css/style.css') ?>">
<!-- Dashboard styles (scoped under .dash) -->
<link rel="stylesheet" href="<?= asset('assets/css/dashboard.css') ?>">
<!-- Citizen Pass styles -->
<link rel="stylesheet" href="<?= asset('assets/css/citizen-pass.css') ?>">
<!-- Resident-specific helper styles -->
<link rel="stylesheet" href="<?= asset('assets/css/resident.css') ?>">
<!-- SweetAlert2 -->
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/sweetalert2/sweetalert2.min.css">
<!-- jQuery -->
<script src="<?= BASE_URL ?>assets/vendor/jquery/jquery.min.js"></script>
<script>const BASE_URL = '<?= BASE_URL ?>'; const CSRF_TOKEN = '<?= generateCsrfToken() ?>';</script>
</head>
<body>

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
  <a href="<?= BASE_URL ?>resident/dashboard.php" class="sidebar-brand text-decoration-none">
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

  <!-- Navigation -->
  <nav class="sidebar-nav">
    <ul class="list-unstyled m-0">
      <?php foreach ($navGroups as $group => $items): ?>
      <li><div class="nav-section-label"><?= $group ?></div></li>
      <?php foreach ($items as $i):
        $isExternal = str_starts_with($i[0], '..');
        $href = $isExternal ? BASE_URL . ltrim($i[0], './') : (str_contains($i[0], '#') ? (basename($_SERVER['PHP_SELF']) === 'dashboard.php' ? $i[0] : BASE_URL . 'resident/' . $i[0]) : BASE_URL . 'resident/' . $i[0]);
        $active = isResidentPageActive($i[0]);
      ?>
      <li class="nav-item">
        <a href="<?= $href ?>" class="nav-link <?= $active ? 'active' : '' ?>">
          <span class="nav-icon"><i class="fas <?= $i[1] ?>"></i></span><?= $i[2] ?>
          <?php if (!empty($i[3])): ?><span class="badge ms-auto"><?= (int)$i[3] ?></span><?php endif; ?>
        </a>
      </li>
      <?php endforeach; endforeach; ?>
    </ul>
  </nav>

  <!-- Sidebar Footer -->
  <div class="sidebar-footer">
    <a href="<?= BASE_URL ?>resident/account.php" class="sidebar-user text-decoration-none" title="My account">
      <div class="user-avatar-text"><?= htmlspecialchars($initials) ?></div>
      <div class="user-info">
        <span class="user-name"><?= htmlspecialchars($fullName) ?></span>
        <span class="user-role">Resident &middot; <?= !empty($resident['status']) ? ucfirst(htmlspecialchars($resident['status'])) : 'Active' ?></span>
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
      <span class="sync-pill d-none d-xl-inline-flex" title="Online Portal">
        <span class="sync-dot" style="background:#10B981;"></span><span class="sync-text">LAN server &middot; cloud sync off</span>
      </span>

      <span class="live-pill d-none d-sm-inline-flex" id="livePill" data-state="live" title="Portal is live">
        <span class="live-dot" aria-hidden="true"></span><span class="live-text">Live</span><span class="live-ago d-none d-lg-inline">just now</span>
      </span>

      <span class="topbar-date d-none d-xxl-inline" id="topbar-clock"></span>

      <!-- Public portal link -->
      <a href="<?= BASE_URL ?>" target="_blank"
         class="topbar-icon-btn d-none d-sm-flex" title="Public Portal"
         data-bs-toggle="tooltip" data-bs-placement="bottom">
        <i class="fas fa-arrow-up-right-from-square" style="font-size:.8rem;"></i>
      </a>

      <!-- User pill -->
      <a href="<?= BASE_URL ?>resident/account.php" class="topbar-user">
        <div class="user-initials"><?= htmlspecialchars($initials) ?></div>
        <span class="topbar-user-name d-none d-lg-inline"><?= htmlspecialchars($firstName) ?></span>
      </a>
    </div>
  </div><!-- /topbar -->

  <!-- Page content -->
  <div class="page-content">

