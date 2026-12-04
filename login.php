<?php
/**
 * DocuNest - Login Page
 * Reference design: eBarangay Split-Screen Portal Style
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/resident-auth.php';

$error = '';
$maintenanceMsg = 'The system is under maintenance. Only a Super Administrator can sign in right now.';

// During maintenance only a Super Administrator may stay signed in; let anyone else switch accounts here
if (isMaintenanceMode() && (isLoggedIn() || isResidentLoggedIn()) && currentRole() !== 'superadmin') {
    securityEndSession();
    session_unset();
    session_regenerate_id(true);
    $error = $maintenanceMsg;
}

if (isLoggedIn()) { redirect(BASE_URL . 'admin/dashboard.php'); }
if (isResidentLoggedIn()) { redirect(BASE_URL . 'resident/dashboard.php'); }

$rememberedUsername = '';
if (isset($_COOKIE['docunest_remember'])) {
    $rememberedUsername = htmlspecialchars($_COOKIE['docunest_remember']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $error    = '';
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $remember = isset($_POST['remember']);

    $lockMins = $username !== '' ? securityLockMinutes($username) : 0;
    if (empty($username) || empty($password)) {
        $error = 'Please enter your username/email and password.';
    } elseif ($lockMins > 0) {
        $error = "Too many failed sign-in attempts. Please try again in {$lockMins} minute" . ($lockMins === 1 ? '' : 's') . ', or ask the system administrator to unlock your account.';
    } else {
        // Staff accounts first, then resident accounts
        $dest = null;
        if (loginUser($username, $password)) {
            $dest = 'admin/dashboard.php';
        } elseif (loginResident($username, $password)) {
            $dest = 'resident/dashboard.php';
        }

        // A refusal with its own message (pending / suspended account) is not a wrong password
        if ($dest || empty($_SESSION['flash'])) {
            securityRecordAttempt($username, (bool)$dest, $dest ? (isLoggedIn() ? 'staff' : 'resident') : null);
        }

        if ($dest && isMaintenanceMode() && currentRole() !== 'superadmin') {
            securityEndSession();
            session_unset();
            session_regenerate_id(true);
            $dest  = null;
            $error = $maintenanceMsg;
        }

        if ($dest) {
            if ($remember) {
                setcookie('docunest_remember', $username, time() + (86400 * 30), '/', '', false, true);
            } else {
                setcookie('docunest_remember', '', time() - 3600, '/');
            }
            redirect(BASE_URL . $dest);
        } else {
            if (empty($_SESSION['flash']) && $error === '') {
                $error = 'Invalid credentials. Please check your username/email and password.';
            }
        }
    }
}

$settings     = getSettings();
$barangayName = $settings['barangay_name'] ?? 'Barangay Mahayahay';
$systemName   = $settings['system_name']   ?? 'DocuNest';
$logo         = $settings['barangay_logo']     ?? '';
$flash        = getFlash();
$hasLogo      = !empty($logo) && file_exists(UPLOAD_PATH . 'logos/' . $logo);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign In — <?= htmlspecialchars($systemName) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@700;800;900&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/fontawesome/css/all.min.css">
<style>
* { box-sizing: border-box; }
html, body {
  margin: 0;
  padding: 0;
  height: 100%;
  font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
  color: #1e293b;
  background: #ffffff;
}

.login-wrapper {
  display: flex;
  min-height: 100vh;
  width: 100%;
}

/* ── LEFT PANEL (52% width) ────────────────────────────────── */
.left-panel {
  flex: 1.15;
  display: none;
  position: relative;
  overflow: hidden;
  padding: 56px 64px;
  flex-direction: column;
  justify-content: space-between;
  color: #ffffff;
  background:
    linear-gradient(175deg, rgba(8, 26, 66, 0.86) 0%, rgba(12, 36, 88, 0.88) 55%, rgba(6, 18, 48, 0.94) 100%),
    url('<?= BASE_URL ?>assets/img/auth-bg.jpg') center left / cover no-repeat;
  background-attachment: fixed;
}
@media (min-width: 992px) {
  .left-panel { display: flex; }
}
.left-panel > * { position: relative; z-index: 2; }

/* Subtle dark vignette */
.left-panel::after {
  content: '';
  position: absolute;
  inset: 0;
  z-index: 1;
  background: radial-gradient(circle at 20% 50%, transparent 40%, rgba(3, 10, 30, 0.4) 100%);
  pointer-events: none;
}

/* Top brand */
.lp-brand {
  display: flex;
  align-items: center;
  gap: 12px;
  text-decoration: none;
}
.lp-logo-icon {
  color: #f59e0b;
  font-size: 1.6rem;
  line-height: 1;
  display: flex;
  align-items: center;
}
.lp-brand-name {
  font-size: 1.15rem;
  font-weight: 800;
  letter-spacing: .08em;
  color: #ffffff;
  text-transform: uppercase;
}
.lp-brand-name span {
  font-weight: 500;
  opacity: .85;
}

/* Center hero text */
.lp-body {
  max-width: 520px;
  margin: auto 0;
  padding: 40px 0;
}
.lp-heading {
  font-family: 'Cinzel', Georgia, 'Times New Roman', serif;
  font-size: 2.35rem;
  font-weight: 800;
  line-height: 1.18;
  letter-spacing: .02em;
  color: #ffffff;
  margin: 0 0 20px 0;
  text-transform: uppercase;
  text-shadow: 0 2px 10px rgba(0, 0, 0, 0.3);
}
.lp-sub {
  color: rgba(255, 255, 255, 0.76);
  font-size: 0.98rem;
  line-height: 1.65;
  margin: 0;
  font-weight: 400;
}

/* Bottom tagline */
.lp-footer {
  font-size: .82rem;
  color: rgba(255, 255, 255, 0.55);
  font-style: italic;
  letter-spacing: .02em;
}

/* ── RIGHT PANEL (48% width) ───────────────────────────────── */
.right-panel {
  flex: 1;
  background: #ffffff;
  display: flex;
  flex-direction: column;
  justify-content: center;
  align-items: center;
  padding: 48px 32px;
  overflow-y: auto;
}
@media (max-width: 991px) {
  .right-panel {
    padding: 48px 24px;
    background: #f8fafc;
  }
}
.auth-box {
  width: 100%;
  max-width: 380px;
}

/* Mobile top logo */
.mobile-brand {
  display: none;
  align-items: center;
  gap: 10px;
  margin-bottom: 24px;
  text-decoration: none;
}
@media (max-width: 991px) {
  .mobile-brand { display: flex; }
}

/* Staff Portal pill badge */
.staff-badge {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  background: #fef3c7;
  color: #92400e;
  border: 1px solid #fde68a;
  border-radius: 9999px;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  padding: 5px 13px;
  margin-bottom: 18px;
}

/* Titles */
.form-title {
  font-size: 1.75rem;
  font-weight: 700;
  letter-spacing: -0.025em;
  color: #0f172a;
  margin: 0 0 6px 0;
  line-height: 1.22;
}
.form-subtitle {
  font-size: 0.88rem;
  color: #64748b;
  margin: 0 0 28px 0;
  font-weight: 400;
}

/* Form fields */
.form-group {
  margin-bottom: 18px;
}
.form-label {
  display: block;
  font-size: 0.84rem;
  font-weight: 600;
  color: #334155;
  margin-bottom: 7px;
}
.input-wrap {
  position: relative;
}
.form-control-custom {
  width: 100%;
  padding: 11px 14px;
  border: 1.5px solid #e2e8f0;
  border-radius: 8px;
  font-size: 0.92rem;
  font-family: inherit;
  color: #0f172a;
  background: #ffffff;
  outline: none;
  min-height: 46px;
  transition: border-color .15s ease, box-shadow .15s ease;
}
.form-control-custom:hover {
  border-color: #cbd5e1;
}
.form-control-custom:focus {
  border-color: #112347;
  box-shadow: 0 0 0 3px rgba(17, 35, 71, 0.1);
}
.form-control-custom::placeholder {
  color: #94a3b8;
  font-weight: 400;
}
.form-control-custom.is-invalid {
  border-color: #ef4444;
}

/* Toggle eye button */
.btn-toggle-pw {
  position: absolute;
  right: 12px;
  top: 50%;
  transform: translateY(-50%);
  background: none;
  border: none;
  color: #94a3b8;
  cursor: pointer;
  padding: 4px;
  font-size: 0.85rem;
  display: flex;
  align-items: center;
  justify-content: center;
}
.btn-toggle-pw:hover {
  color: #475569;
}

/* Remember me row */
.remember-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 22px;
  font-size: 0.82rem;
}
.remember-label {
  display: flex;
  align-items: center;
  gap: 7px;
  color: #475569;
  cursor: pointer;
  user-select: none;
}
.remember-label input[type="checkbox"] {
  accent-color: #112347;
  width: 15px;
  height: 15px;
  cursor: pointer;
}
.forgot-pass-link {
  color: #475569;
  text-decoration: none;
  font-weight: 500;
  font-size: 0.82rem;
}
.forgot-pass-link:hover {
  color: #112347;
  text-decoration: underline;
}

/* Sign In button */
.btn-submit {
  width: 100%;
  min-height: 48px;
  background: #112347;
  border: none;
  border-radius: 8px;
  color: #ffffff;
  font-size: 0.96rem;
  font-weight: 600;
  font-family: inherit;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  transition: background .15s ease, transform .05s ease;
  box-shadow: 0 2px 4px rgba(17, 35, 71, 0.12);
  margin-bottom: 20px;
}
.btn-submit:hover {
  background: #1b356d;
}
.btn-submit:active {
  background: #0d1c3a;
  transform: translateY(1px);
}
.btn-submit:disabled {
  opacity: .75;
  cursor: not-allowed;
}


/* Sub-links */
.auth-footer-links {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
  margin-top: 24px;
  padding-top: 18px;
  border-top: 1px solid #f1f5f9;
}
.auth-sublink {
  font-size: 0.82rem;
  color: #64748b;
  text-decoration: none;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  transition: color .15s;
}
.auth-sublink:hover {
  color: #112347;
}
/* Resident sign-up: a soft outlined button so new residents notice it */
.auth-signup-link {
  display: flex;
  width: 100%;
  justify-content: center;
  padding: 10px 14px;
  border: 1.5px solid #BFDBFE;
  border-radius: 8px;
  background: #EFF6FF;
  color: #1D4ED8;
  font-size: 0.88rem;
  font-weight: 600;
  transition: background .15s, border-color .15s, color .15s;
}
.auth-signup-link:hover {
  background: #DBEAFE;
  border-color: #93C5FD;
  color: #1E3A8A;
}

/* Alerts */
.custom-alert {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 12px 14px;
  border-radius: 8px;
  font-size: 0.86rem;
  margin-bottom: 20px;
}
.custom-alert-error {
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #b91c1c;
}
.custom-alert-warning {
  background: #fffbeb;
  border: 1px solid #fde68a;
  color: #92400e;
}
.custom-alert-success {
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  color: #166534;
}
</style>
</head>
<body>

<div class="login-wrapper">

  <!-- ── LEFT PANEL ─────────────────────────────────────────── -->
  <aside class="left-panel">
    <!-- Top brand -->
    <a href="<?= BASE_URL ?>" class="lp-brand">
      <div class="lp-logo-icon">
        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
          <path d="M2.5 10.5L12 2.5L21.5 10.5V20C21.5 20.8 20.8 21.5 20 21.5H4C3.2 21.5 2.5 20.8 2.5 20V10.5Z" fill="#1D4ED8" stroke="#38BDF8" stroke-width="1.8" stroke-linejoin="round"/>
          <path d="M7.5 10C7.5 9.4 7.9 9 8.5 9H13.5L16.5 12V18C16.5 18.6 16.1 19 15.5 19H8.5C7.9 19 7.5 18.6 7.5 18V10Z" fill="#FFFFFF"/>
          <path d="M13.5 9V12H16.5" stroke="#94A3B8" stroke-width="1.2" stroke-linejoin="round"/>
          <line x1="9.5" y1="13" x2="12.5" y2="13" stroke="#2563EB" stroke-width="1.3" stroke-linecap="round"/>
          <line x1="9.5" y1="15" x2="14.5" y2="15" stroke="#2563EB" stroke-width="1.3" stroke-linecap="round"/>
          <line x1="9.5" y1="17" x2="13.5" y2="17" stroke="#2563EB" stroke-width="1.3" stroke-linecap="round"/>
        </svg>
      </div>
      <div class="lp-brand-name">
        DocuNest
      </div>
    </a>

    <!-- Center Hero content -->
    <div class="lp-body">
      <h1 class="lp-heading">DocuNest</h1>
      <h3 style="font-size: 1.25rem; font-weight: 600; color: #60A5FA; margin: 0 0 16px 0; letter-spacing: -0.01em;">Barangay E-Record Management System</h3>
      <p class="lp-sub">“Digitizing barangay records, simplifying transactions, and delivering faster, safer, and more efficient public service.”</p>
    </div>

    <!-- Bottom Location -->
    <div class="lp-footer d-flex align-items-center gap-2">
      <i class="fas fa-location-dot text-info"></i>
      <span><strong>Barangay Mahayahay</strong> &middot; Lingig, Surigao del Sur</span>
    </div>
  </aside>

  <!-- ── RIGHT PANEL ────────────────────────────────────────── -->
  <main class="right-panel">
    <div class="auth-box">

      <!-- Mobile brand header -->
      <a href="<?= BASE_URL ?>" class="mobile-brand">
        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" class="me-2">
          <path d="M2.5 10.5L12 2.5L21.5 10.5V20C21.5 20.8 20.8 21.5 20 21.5H4C3.2 21.5 2.5 20.8 2.5 20V10.5Z" fill="#1D4ED8" stroke="#38BDF8" stroke-width="1.8" stroke-linejoin="round"/>
          <path d="M7.5 10C7.5 9.4 7.9 9 8.5 9H13.5L16.5 12V18C16.5 18.6 16.1 19 15.5 19H8.5C7.9 19 7.5 18.6 7.5 18V10Z" fill="#FFFFFF"/>
          <path d="M13.5 9V12H16.5" stroke="#94A3B8" stroke-width="1.2" stroke-linejoin="round"/>
          <line x1="9.5" y1="13" x2="12.5" y2="13" stroke="#2563EB" stroke-width="1.3" stroke-linecap="round"/>
          <line x1="9.5" y1="15" x2="14.5" y2="15" stroke="#2563EB" stroke-width="1.3" stroke-linecap="round"/>
          <line x1="9.5" y1="17" x2="13.5" y2="17" stroke="#2563EB" stroke-width="1.3" stroke-linecap="round"/>
        </svg>
        <span class="fw-bold text-dark fs-5">DocuNest</span>
      </a>

      <!-- Staff Portal Badge -->
      <div class="staff-badge">
        <i class="fas fa-shield-halved" aria-hidden="true"></i>
        STAFF PORTAL
      </div>

      <h2 class="form-title">Sign in to your account</h2>
      <p class="form-subtitle">Authorized barangay personnel only.</p>

      <?php if ($flash): ?>
        <div class="custom-alert custom-alert-<?= $flash['type'] === 'success' ? 'success' : ($flash['type'] === 'warning' ? 'warning' : 'error') ?>" role="alert">
          <i class="fas fa-<?= $flash['type'] === 'success' ? 'circle-check' : 'circle-exclamation' ?> mt-1"></i>
          <div><?= htmlspecialchars($flash['message']) ?></div>
        </div>
      <?php endif; ?>

      <?php if ($error): ?>
        <div class="custom-alert custom-alert-error" role="alert">
          <i class="fas fa-circle-exclamation mt-1"></i>
          <div><?= htmlspecialchars($error) ?></div>
        </div>
      <?php endif; ?>

      <form method="POST" action="" id="loginForm" novalidate>

        <!-- Email field -->
        <div class="form-group">
          <label class="form-label" for="username">Email</label>
          <div class="input-wrap">
            <input
              type="text"
              id="username"
              name="username"
              class="form-control-custom<?= $error ? ' is-invalid' : '' ?>"
              placeholder="captain@barangay.gov.ph"
              value="<?= htmlspecialchars($rememberedUsername ?: ($_POST['username'] ?? '')) ?>"
              required
              autocomplete="username"
              autofocus
            >
          </div>
        </div>

        <!-- Password field -->
        <div class="form-group">
          <label class="form-label" for="password">Password</label>
          <div class="input-wrap">
            <input
              type="password"
              id="password"
              name="password"
              class="form-control-custom<?= $error ? ' is-invalid' : '' ?>"
              placeholder="••••••••"
              required
              autocomplete="current-password"
              style="padding-right: 42px;"
            >
            <button type="button" class="btn-toggle-pw" id="togglePasswordBtn" aria-label="Toggle password visibility">
              <i class="fas fa-eye" id="eyeIcon"></i>
            </button>
          </div>
        </div>

        <!-- Remember me and Forgot password -->
        <div class="remember-row">
          <label class="remember-label">
            <input type="checkbox" name="remember" <?= !empty($rememberedUsername) ? 'checked' : '' ?>>
            Remember me
          </label>
          <a href="<?= BASE_URL ?>forgot-password.php" class="forgot-pass-link">Forgot password?</a>
        </div>

        <!-- Submit Button -->
        <button type="submit" class="btn-submit" id="submitBtn">
          Sign In
        </button>
      </form>

      <!-- Resident and Public Portal Navigation Links -->
      <div class="auth-footer-links">
        <a href="<?= BASE_URL ?>resident/signup.php" class="auth-sublink auth-signup-link">
          <i class="fas fa-user-check"></i> Create verified resident account
        </a>
        <a href="<?= BASE_URL ?>" class="auth-sublink">
          <i class="fas fa-arrow-left"></i> Back to <?= htmlspecialchars($barangayName) ?> Portal
        </a>
      </div>

    </div>
  </main>

</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  const pwInput = document.getElementById('password');
  const toggleBtn = document.getElementById('togglePasswordBtn');
  const eyeIcon = document.getElementById('eyeIcon');
  const userInput = document.getElementById('username');
  const loginForm = document.getElementById('loginForm');
  const submitBtn = document.getElementById('submitBtn');

  // Toggle password visibility
  if (toggleBtn && pwInput) {
    toggleBtn.addEventListener('click', function () {
      const isPassword = pwInput.type === 'password';
      pwInput.type = isPassword ? 'text' : 'password';
      eyeIcon.className = isPassword ? 'fas fa-eye-slash' : 'fas fa-eye';
      toggleBtn.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
    });
  }

  // Prevent double submission
  if (loginForm && submitBtn) {
    loginForm.addEventListener('submit', function () {
      if (userInput.value && pwInput.value) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Signing in…';
      }
    });
  }
});
</script>
</body>
</html>
