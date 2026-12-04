<?php
/**
 * DocuNest - Reset Password
 * Opened from the link in the password reset email (see forgot-password.php).
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/audit.php';
require_once __DIR__ . '/includes/resident-auth.php';
require_once __DIR__ . '/includes/password-reset.php';
require_once __DIR__ . '/includes/notifications.php';

if (isLoggedIn()) {
    redirect(BASE_URL . 'admin/dashboard.php');
}
if (isResidentLoggedIn()) {
    redirect(BASE_URL . 'resident/dashboard.php');
}

$settings     = getSettings();
$systemName   = $settings['system_name']   ?? 'DocuNest';
$barangayName = $settings['barangay_name'] ?? 'Barangay Mahayahay';

$token = trim($_POST['token'] ?? $_GET['token'] ?? '');
$error = '';

// Find the unused, unexpired reset for this token (only its hash is stored) and its account
$reset = null;
if (preg_match('/^[a-f0-9]{64}$/', $token)) {
    try {
        ensurePasswordResetSchema();
        $st = getDB()->prepare("SELECT email, account_type FROM password_resets WHERE token = ? AND used = 0 AND expires_at > NOW() LIMIT 1");
        $st->execute([hash('sha256', $token)]);
        if ($row = $st->fetch()) $reset = findResetAccount($row['email'], $row['account_type']);
    } catch (Exception $e) {
        error_log('Password reset lookup failed: ' . $e->getMessage());
    }
}

if ($reset && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $pass    = $_POST['password'] ?? '';
    $confirm = $_POST['password_confirm'] ?? '';
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = 'Security token invalid. Please try again.';
    } elseif ($ruleError = resetPasswordError($reset, $pass, $confirm)) {
        $error = $ruleError;
    } else {
        try {
            applyPasswordReset($reset, $pass);
            getDB()->prepare("UPDATE password_resets SET used = 1 WHERE email = ?")->execute([$reset['email']]);
            logAudit('PASSWORD_RESET', 'Auth', 'Password reset by email link for ' . ($reset['type'] === 'resident' ? 'resident account ' : '') . $reset['email'], $reset['id']);
            sendPasswordChangedEmail($reset);   // failures go to storage/logs/mail.log; the new password is already saved
            setFlash('success', 'Your password has been changed. You can now sign in with your new password.');
            redirect(BASE_URL . 'login.php');
        } catch (Exception $e) {
            error_log('Password reset failed: ' . $e->getMessage());
            $error = 'Your password could not be changed. Please try again or contact the administrator.';
        }
    }
}
$csrf = generateCsrfToken();
?>
<!DOCTYPE html>
<html lang="en" data-theme="portal" data-bs-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Choose a New Password — <?= htmlspecialchars($systemName) ?></title>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/fontawesome/css/all.min.css">
<link rel="stylesheet" href="<?= asset('assets/css/public.css') ?>">
</head>
<body class="center-body">

<div style="width:100%;max-width:420px;">
  <div class="brand-lockup justify-content-center mb-4">
    <div class="brand-mark"><i class="fas fa-building-columns"></i></div>
    <div>
      <span class="brand-name"><?= htmlspecialchars($systemName) ?></span>
      <span class="brand-sub" style="color:var(--text-muted);opacity:1;"><?= htmlspecialchars($barangayName) ?></span>
    </div>
  </div>

  <div class="auth-card">
    <div class="auth-icon"><i class="fas fa-lock"></i></div>
    <?php if (!$reset): ?>
      <h1>Link expired or invalid</h1>
      <p class="lead-text">This password reset link has already been used, has expired, or is incomplete. Please request a new one.</p>
      <a href="<?= BASE_URL ?>forgot-password.php" class="btn btn-primary w-100" style="min-height:42px;">Request a new link</a>
    <?php else: ?>
      <h1>Choose a new password</h1>
      <p class="lead-text">For <?= htmlspecialchars($reset['email']) ?>. <?= resetPasswordRulesText($reset) ?></p>

      <?php if ($error): ?>
        <div class="alert alert-danger d-flex gap-2 align-items-start mb-3">
          <i class="fas fa-circle-exclamation" style="margin-top:3px;"></i>
          <span><?= htmlspecialchars($error) ?></span>
        </div>
      <?php endif; ?>

      <form method="POST" action="<?= BASE_URL ?>reset-password.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
        <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
        <div class="mb-3">
          <label class="form-label" for="password">New password</label>
          <input type="password" id="password" name="password" class="form-control" required minlength="8" autocomplete="new-password" autofocus>
        </div>
        <div class="mb-3">
          <label class="form-label" for="password_confirm">Confirm new password</label>
          <input type="password" id="password_confirm" name="password_confirm" class="form-control" required minlength="8" autocomplete="new-password">
        </div>
        <button type="submit" class="btn btn-primary w-100" style="min-height:42px;">Change password</button>
      </form>
    <?php endif; ?>

    <div class="card-foot">
      Remembered it? <a href="<?= BASE_URL ?>login.php" class="fw-600">Sign in</a>
    </div>
  </div>
</div>

</body>
</html>
