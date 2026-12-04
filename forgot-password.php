<?php
/**
 * DocuNest - Forgot Password
 * Barangay Mahayahay E-Record Management System
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/resident-auth.php';
require_once __DIR__ . '/includes/notifications.php';
require_once __DIR__ . '/includes/password-reset.php';

// Already logged in? Redirect
if (isLoggedIn()) {
    redirect(BASE_URL . 'admin/dashboard.php');
}
if (isResidentLoggedIn()) {
    redirect(BASE_URL . 'resident/dashboard.php');
}

$settings     = getSettings();
$systemName   = $settings['system_name']   ?? 'DocuNest';
$barangayName = $settings['barangay_name'] ?? 'Barangay Mahayahay';

$message = '';
$msgType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');

    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $message = 'Please enter a valid email address.';
        $msgType = 'danger';
    } elseif (mailConfigErrors()) {
        // Not set up on this server: say so plainly instead of promising an email
        mailLog('ERROR', 'Password reset requested but email is not configured: ' . implode(' ', mailConfigErrors()));
        $message = 'Password reset by email is not available on this server right now. Please contact your system administrator to reset your password.';
        $msgType = 'danger';
    } else {
        try {
            $db = getDB();
            ensurePasswordResetSchema();
            $user = findResetAccount($email);   // staff account first, then resident account

            // Same answer whether or not the address is registered, to prevent email enumeration
            $message = 'If that email address is registered, a password reset link has been sent to it. Check your inbox and spam folder.';
            $msgType = 'success';

            // At most 3 reset emails per address every 15 minutes
            $recent = $db->prepare("SELECT COUNT(*) FROM password_resets WHERE email = ? AND created_at > NOW() - INTERVAL 15 MINUTE");
            $recent->execute([$email]);

            if ($user && (int)$recent->fetchColumn() < 3) {
                require_once __DIR__ . '/includes/audit.php';
                logAudit('PASSWORD_RESET_REQUEST', 'Auth', 'Password reset requested for: ' . $email);

                // Only a hash of the token is stored; the token itself is only in the email
                $token = bin2hex(random_bytes(32));
                $db->prepare("UPDATE password_resets SET used = 1 WHERE email = ? AND used = 0")->execute([$user['email']]);
                $db->prepare("INSERT INTO password_resets (email, account_type, token, expires_at) VALUES (?, ?, ?, NOW() + INTERVAL " . RESET_MINUTES . " MINUTE)")
                   ->execute([$user['email'], $user['type'], hash('sha256', $token)]);

                $link = appUrl('reset-password.php?token=' . $token);
                if (!sendPasswordResetEmail($user, $link, RESET_MINUTES, $mailError)) {
                    $message = 'We could not send the reset email right now. Please try again in a few minutes, or contact your system administrator.';
                    $msgType = 'danger';
                }
            }
        } catch (Exception $e) {
            error_log('Password reset request failed: ' . $e->getMessage());
            $message = 'An error occurred. Please try again or contact the administrator.';
            $msgType = 'danger';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="portal" data-bs-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Reset Password — <?= htmlspecialchars($systemName) ?></title>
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
    <div class="auth-icon"><i class="fas fa-key"></i></div>
    <h1>Forgot your password?</h1>
    <p class="lead-text">Enter the email address linked to your staff or resident account and we'll email you a link to reset your password.</p>

    <?php if ($message): ?>
      <div class="alert alert-<?= $msgType ?> d-flex gap-2 align-items-start mb-3">
        <i class="fas fa-<?= $msgType === 'success' ? 'circle-check' : 'circle-exclamation' ?>" style="margin-top:3px;"></i>
        <span><?= htmlspecialchars($message) ?></span>
      </div>
    <?php endif; ?>

    <?php if ($msgType !== 'success'): ?>
    <form method="POST" action="">
      <div class="mb-3">
        <label class="form-label" for="email">Email address</label>
        <input
          type="email"
          id="email"
          name="email"
          class="form-control"
          placeholder="you@example.com"
          value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"
          required
          autocomplete="email"
          autofocus
        >
      </div>
      <button type="submit" class="btn btn-primary w-100" style="min-height:42px;">Send reset link</button>
    </form>
    <?php else: ?>
      <div class="alert alert-info d-flex gap-2 align-items-start">
        <i class="fas fa-circle-info" style="margin-top:3px;"></i>
        <span>The link expires in <?= RESET_MINUTES ?> minutes. Didn't get it? Check your spam folder, or contact your system administrator.</span>
      </div>
      <a href="<?= BASE_URL ?>login.php" class="btn btn-primary w-100" style="min-height:42px;">Return to sign in</a>
    <?php endif; ?>

    <div class="card-foot">
      Remembered it? <a href="<?= BASE_URL ?>login.php" class="fw-600">Sign in</a>
    </div>
  </div>

  <div class="auth-below">
    <a href="<?= BASE_URL ?>" class="back-link"><i class="fas fa-arrow-left" style="font-size:.75rem;"></i>Back to public portal</a>
  </div>
</div>

</body>
</html>
