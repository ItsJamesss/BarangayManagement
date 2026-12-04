<?php
/**
 * DocuNest - Public portal header: government strip + navigation.
 * Include right after <body> on public pages (index, register, request-certificate,
 * track-request, verify). The menu only links Home: the online services are reached
 * from the resident dashboard after signing in. verify.php is not linked in the menus: it is reached by
 * scanning the QR code on a certificate or resident pass. Needs config/app.php and includes/functions.php loaded.
 */
$ph          = getSettings();
$phBarangay  = $ph['barangay_name'] ?? 'Barangay Mahayahay';
$phSystem    = $ph['system_name']   ?? 'DocuNest';
$phLogo      = $ph['barangay_logo']     ?? '';
$phLogo2     = $ph['municipality_logo'] ?? '';
$phHasLogo   = $phLogo  && file_exists(UPLOAD_PATH . 'logos/' . $phLogo);
$phHasLogo2  = $phLogo2 && file_exists(UPLOAD_PATH . 'logos/' . $phLogo2);
$phPage      = basename($_SERVER['PHP_SELF']);
$phStaff     = !empty($_SESSION['user_id']) ? ($_SESSION['user_name'] ?? 'Staff') : null;
$phResident  = !$phStaff && !empty($_SESSION['resident_account_id']) ? ($_SESSION['resident_name'] ?? 'Resident') : null;
// Where "back" and "cancel" links go: a signed-in resident returns to their dashboard
$phHomeUrl   = $phResident ? BASE_URL . 'resident/dashboard.php' : BASE_URL;
$phHomeLabel = $phResident ? 'My dashboard' : $phBarangay . ' Portal';

$phInitials = '';
if ($phStaff || $phResident) {
    foreach (preg_split('/\s+/', trim($phStaff ?? $phResident)) as $w) {
        $phInitials .= strtoupper(mb_substr($w, 0, 1));
        if (strlen($phInitials) >= 2) break;
    }
}
?>
<a class="skip-link" href="#main">Skip to main content</a>

<!-- Government strip -->
<div class="gov-strip pt-strip">
  <div class="container d-flex justify-content-between align-items-center gap-2">
    <span class="gov-mark"><span class="ph-flag" aria-hidden="true"></span>Republic of the Philippines</span>
    <span class="d-none d-md-inline">A united community. A progressive Barangay.</span>
  </div>
</div>

<!-- Navigation -->
<nav class="navbar navbar-expand-lg site-nav pt-nav sticky-top" aria-label="Main">
  <div class="container">
    <a class="navbar-brand brand-lockup pt-brand" href="<?= BASE_URL ?>">
      <span class="pt-brand-logos">
        <?php if ($phHasLogo): ?>
          <img src="<?= UPLOAD_URL ?>logos/<?= htmlspecialchars($phLogo) ?>" class="brand-logo" alt="Barangay logo">
        <?php endif; ?>
        <span class="brand-mark docunest-brand-mark" title="DocuNest Digital Records">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
            <path d="M2.5 10.5L12 2.5L21.5 10.5V20C21.5 20.8 20.8 21.5 20 21.5H4C3.2 21.5 2.5 20.8 2.5 20V10.5Z" fill="#1D4ED8" stroke="#38BDF8" stroke-width="1.8" stroke-linejoin="round"/>
            <path d="M7.5 10C7.5 9.4 7.9 9 8.5 9H13.5L16.5 12V18C16.5 18.6 16.1 19 15.5 19H8.5C7.9 19 7.5 18.6 7.5 18V10Z" fill="#FFFFFF"/>
            <path d="M13.5 9V12H16.5" stroke="#94A3B8" stroke-width="1.2" stroke-linejoin="round"/>
            <line x1="9.5" y1="13" x2="12.5" y2="13" stroke="#2563EB" stroke-width="1.3" stroke-linecap="round"/>
            <line x1="9.5" y1="15" x2="14.5" y2="15" stroke="#2563EB" stroke-width="1.3" stroke-linecap="round"/>
            <line x1="9.5" y1="17" x2="13.5" y2="17" stroke="#2563EB" stroke-width="1.3" stroke-linecap="round"/>
          </svg>
        </span>
        <?php if ($phHasLogo2): ?>
          <img src="<?= UPLOAD_URL ?>logos/<?= htmlspecialchars($phLogo2) ?>" class="brand-logo" alt="Municipality logo">
        <?php endif; ?>
      </span>
      <span class="pt-brand-divider" aria-hidden="true"></span>
      <span>
        <span class="brand-name">DocuNest</span>
        <span class="brand-sub">Barangay E-Record Management System</span>
      </span>
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#portalNav" aria-controls="portalNav" aria-expanded="false" aria-label="Open menu">
      <i class="fas fa-bars" aria-hidden="true"></i>
    </button>
    <div class="collapse navbar-collapse" id="portalNav">
      <div class="ms-auto"></div>
      <div class="nav-account mt-2 mt-lg-0 pb-3 pb-lg-0">
        <?php if ($phStaff): ?>
        <div class="dropdown">
          <button class="profile-btn dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
            <span class="profile-avatar"><?= htmlspecialchars($phInitials) ?></span>
            <span class="profile-name"><?= htmlspecialchars(explode(' ', $phStaff)[0]) ?></span>
          </button>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><span class="dropdown-item-text small text-muted">Signed in as<br><strong class="text-body"><?= htmlspecialchars($phStaff) ?></strong></span></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="<?= BASE_URL ?>admin/dashboard.php"><i class="fas fa-gauge-high" aria-hidden="true"></i>Admin panel</a></li>
            <li><a class="dropdown-item" href="<?= BASE_URL ?>admin/profile.php"><i class="fas fa-user" aria-hidden="true"></i>My profile</a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="<?= BASE_URL ?>logout.php"><i class="fas fa-arrow-right-from-bracket" aria-hidden="true"></i>Sign out</a></li>
          </ul>
        </div>
        <?php elseif ($phResident): ?>
        <div class="dropdown">
          <button class="profile-btn dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
            <span class="profile-avatar"><?= htmlspecialchars($phInitials) ?></span>
            <span class="profile-name"><?= htmlspecialchars(explode(' ', $phResident)[0]) ?></span>
          </button>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><span class="dropdown-item-text small text-muted">Signed in as<br><strong class="text-body"><?= htmlspecialchars($phResident) ?></strong></span></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="<?= BASE_URL ?>resident/dashboard.php"><i class="fas fa-gauge-high" aria-hidden="true"></i>My dashboard</a></li>
            <li><a class="dropdown-item" href="<?= BASE_URL ?>resident/account.php"><i class="fas fa-user-gear" aria-hidden="true"></i>Account settings</a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="<?= BASE_URL ?>logout.php"><i class="fas fa-arrow-right-from-bracket" aria-hidden="true"></i>Sign out</a></li>
          </ul>
        </div>
        <?php else: ?>
        <a class="btn btn-primary pt-login" href="<?= BASE_URL ?>login.php"><i class="fas fa-user" aria-hidden="true"></i>Sign in</a>
        <?php endif; ?>
      </div>
    </div>
  </div>
</nav>
