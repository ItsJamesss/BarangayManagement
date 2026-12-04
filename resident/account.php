<?php
/**
 * DocuNest - Resident Account Settings
 * Update contact details and change password (Admin Layout).
 */
$page_title = 'Account Settings';
require_once __DIR__ . '/includes/sidebar.php';

$errors  = [];
$section = $_POST['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Security token mismatch. Please try again.';
    } elseif ($section === 'profile') {
        $name    = trim($_POST['full_name'] ?? '');
        $email   = trim($_POST['email'] ?? '');
        $contact = trim($_POST['contact_number'] ?? '');
        if (mb_strlen($name) < 3) $errors[] = 'Please enter your full name.';
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please enter a valid email address.';
        } elseif ($email !== '' && strcasecmp($email, (string)$account['email']) !== 0 && residentLoginTaken('email', $email)) {
            $errors[] = 'That email address is already used by another account.';
        }
        if ($contact !== '' && !preg_match('/^[0-9+\-\s()]{7,20}$/', $contact)) $errors[] = 'Please enter a valid contact number.';
        if (!$errors) {
            $db->prepare("UPDATE resident_accounts SET full_name = ?, email = ?, contact_number = ? WHERE id = ?")
               ->execute([mb_substr($name, 0, 150), $email ?: null, $contact ?: null, $account['id']]);
            $_SESSION['resident_name'] = $name;
            setFlash('success', 'Your details have been saved.');
            redirect(BASE_URL . 'resident/account.php');
        }
    } elseif ($section === 'password') {
        $current = $_POST['current_password'] ?? '';
        $new     = $_POST['new_password'] ?? '';
        if (!password_verify($current, $account['password'])) {
            $errors[] = 'Your current password is incorrect.';
        } elseif ($err = residentPasswordError($new, $_POST['new_password_confirm'] ?? '')) {
            $errors[] = $err;
        } else {
            $db->prepare("UPDATE resident_accounts SET password = ? WHERE id = ?")
               ->execute([password_hash($new, PASSWORD_DEFAULT), $account['id']]);
            session_regenerate_id(true);
            setFlash('success', 'Your password has been changed.');
            redirect(BASE_URL . 'resident/account.php');
        }
    }
}

$csrf = generateCsrfToken();
$val  = fn($k) => htmlspecialchars((string)($section === 'profile' ? ($_POST[$k] ?? '') : ($account[$k] ?? '')));
?>
<div class="dash">

  <div class="dash-section-head mb-4">
    <div>
      <h2>Account Settings</h2>
      <p>Signed in as <span class="mono fw-bold text-primary"><?= htmlspecialchars($account['username']) ?></span> &middot; Resident No: <span class="mono"><?= htmlspecialchars($account['resident_no']) ?></span></p>
    </div>
    <a href="<?= BASE_URL ?>resident/dashboard.php" class="d-btn d-btn-outline">
      <i class="fas fa-arrow-left me-1"></i> Back to dashboard
    </a>
  </div>

  <?php if ($errors): ?>
    <div class="alert alert-danger shadow-sm rounded-3 mb-4">
      <ul class="mb-0 ps-3">
        <?php foreach ($errors as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <div class="row g-4">
    <div class="col-lg-7">

      <!-- Profile Details Panel -->
      <div class="dash-panel mb-4">
        <div class="dash-panel-head">
          <div>
            <h3>Personal Information</h3>
            <p>Update your contact and identification details</p>
          </div>
        </div>
        <div class="dash-panel-body">
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="profile">
            <div class="row g-3">
              <div class="col-12">
                <label class="form-label fw-semibold" for="full_name">Full Name</label>
                <input type="text" id="full_name" name="full_name" class="form-control" maxlength="150" value="<?= $val('full_name') ?>" required>
              </div>
              <div class="col-md-6">
                <label class="form-label fw-semibold" for="email">Email Address</label>
                <input type="email" id="email" name="email" class="form-control" maxlength="150" value="<?= $val('email') ?>">
              </div>
              <div class="col-md-6">
                <label class="form-label fw-semibold" for="contact_number">Contact Number</label>
                <input type="tel" id="contact_number" name="contact_number" class="form-control" maxlength="20" value="<?= $val('contact_number') ?>">
              </div>
              <div class="col-12 text-end pt-2">
                <button type="submit" class="d-btn d-btn-light">
                  <i class="fas fa-check me-1"></i> Save details
                </button>
              </div>
            </div>
          </form>
        </div>
      </div>

      <!-- Password Change Panel -->
      <div class="dash-panel">
        <div class="dash-panel-head">
          <div>
            <h3>Security &amp; Password</h3>
            <p>Ensure your account is using a strong password</p>
          </div>
        </div>
        <div class="dash-panel-body">
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="password">
            <div class="row g-3">
              <div class="col-12">
                <label class="form-label fw-semibold" for="current_password">Current Password</label>
                <input type="password" id="current_password" name="current_password" class="form-control" required autocomplete="current-password">
              </div>
              <div class="col-md-6">
                <label class="form-label fw-semibold" for="new_password">New Password</label>
                <input type="password" id="new_password" name="new_password" class="form-control" minlength="8" required autocomplete="new-password">
                <div class="form-text small">At least 8 characters, with letters and numbers.</div>
              </div>
              <div class="col-md-6">
                <label class="form-label fw-semibold" for="new_password_confirm">Confirm New Password</label>
                <input type="password" id="new_password_confirm" name="new_password_confirm" class="form-control" minlength="8" required autocomplete="new-password">
              </div>
              <div class="col-12 text-end pt-2">
                <button type="submit" class="d-btn d-btn-light">
                  <i class="fas fa-key me-1"></i> Update password
                </button>
              </div>
            </div>
          </form>
        </div>
      </div>

    </div>

    <!-- Right Column: Account Status -->
    <div class="col-lg-5">
      <div class="dash-panel">
        <div class="dash-panel-head">
          <div>
            <h3>Account Overview</h3>
            <p>Account credentials and status</p>
          </div>
        </div>
        <div class="dash-panel-body">
          <ul class="info-list mb-0">
            <li><i class="fas fa-user-circle"></i><span><strong>Username:</strong> <span class="mono"><?= htmlspecialchars($account['username']) ?></span></span></li>
            <li><i class="fas fa-hashtag"></i><span><strong>Resident No:</strong> <span class="mono"><?= htmlspecialchars($account['resident_no']) ?></span></span></li>
            <li><i class="fas fa-shield-check"></i><span><strong>Status:</strong> <span class="badge-status-published">Active &middot; Verified</span></span></li>
            <li><i class="fas fa-calendar-check"></i><span><strong>Account created:</strong> <?= formatDate($account['created_at']) ?></span></li>
          </ul>
        </div>
      </div>
    </div>
  </div>

</div><!-- /.dash -->

<?php require_once __DIR__ . '/includes/footer.php'; ?>
