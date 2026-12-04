<?php
/**
 * DocuNest - Send a test email (Settings permission)
 * Shows the mail configuration as the app reads it and sends a test message.
 * Command-line version: php cron/test-email.php you@example.com
 */
$page_title = 'Test Email';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/mailer.php';

$back   = BASE_URL . 'admin/test-email.php';
$config = mailConfig();
$errors = mailConfigErrors($config);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('error', 'Security token invalid. Please try again.');
        redirect($back);
    }
    $to = trim($_POST['to'] ?? '');
    [$html, $text] = renderEmail(
        'Test email',
        '<p>This is a test message from ' . htmlspecialchars(APP_NAME) . '. If you can read it, email sending works.</p>',
        ['Sent by' => $currentUser['name'], 'Sent at' => date('M d, Y h:i A'), 'SMTP server' => $config['host'] . ':' . $config['port']],
        appUrl('admin/dashboard.php'), 'Open ' . APP_NAME
    );
    if (sendMail($to, APP_NAME . ': Test email', $html, $text, $mailError)) {
        logAudit('UPDATE', 'Settings', "Sent a test email to {$to}");
        setFlash('success', $config['mailer'] === 'log'
            ? "MAIL_MAILER is \"log\", so nothing was sent. The message was written to storage/logs/mail.log."
            : "Test email sent to {$to}. Check the inbox (and spam folder).");
    } else {
        setFlash('error', 'Test email failed: ' . $mailError);
    }
    redirect($back);
}

// Last lines of the mail log, newest first
$logLines = is_readable(MAIL_LOG_FILE) ? array_reverse(array_slice(file(MAIL_LOG_FILE, FILE_IGNORE_NEW_LINES), -40)) : [];
$csrf = generateCsrfToken();
$show = fn($v) => $v === '' ? '<span class="text-danger">not set</span>' : htmlspecialchars((string)$v);
?>
<div class="page-head">
  <div>
    <h1 class="page-title">Test Email</h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0">
      <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
      <li class="breadcrumb-item active">Test Email</li>
    </ol></nav>
  </div>
</div>

<div class="row g-3">
  <div class="col-lg-5">
    <div class="card h-100">
      <div class="card-header"><div>Mail configuration<span class="card-subtitle">Read from the .env file or server environment.</span></div></div>
      <div class="card-body">
        <table class="table table-sm mb-3">
          <tr><th>MAIL_MAILER</th><td><?= $show($config['mailer']) ?></td></tr>
          <tr><th>MAIL_HOST</th><td><?= $show($config['host']) ?></td></tr>
          <tr><th>MAIL_PORT</th><td><?= $show($config['port'] ?: '') ?></td></tr>
          <tr><th>MAIL_ENCRYPTION</th><td><?= $show($config['encryption'] ?: 'none') ?></td></tr>
          <tr><th>MAIL_USERNAME</th><td><?= $show($config['username']) ?></td></tr>
          <tr><th>MAIL_PASSWORD</th><td><?= $config['password'] === '' ? $show('') : 'set (' . strlen(str_replace(' ', '', $config['password'])) . ' characters)' ?></td></tr>
          <tr><th>MAIL_FROM_ADDRESS</th><td><?= $show($config['from']) ?></td></tr>
          <tr><th>MAIL_FROM_NAME</th><td><?= $show($config['from_name']) ?></td></tr>
          <tr><th>Links in emails</th><td><?= htmlspecialchars(appUrl()) ?></td></tr>
        </table>
        <?php if ($errors): ?>
          <div class="alert alert-danger mb-0"><strong>Emails will not send until this is fixed:</strong>
            <ul class="mb-0 mt-1"><?php foreach ($errors as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?></ul>
          </div>
        <?php else: ?>
          <div class="alert alert-success mb-0">Configuration looks complete. Send a test to confirm the server accepts it.</div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="col-lg-7">
    <div class="card mb-3">
      <div class="card-header"><div>Send a test email</div></div>
      <div class="card-body">
        <form method="POST" class="d-flex gap-2 flex-wrap">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
          <input type="email" name="to" class="form-control" style="max-width:320px;" required placeholder="you@example.com" value="<?= htmlspecialchars($currentUser['email'] ?? '') ?>">
          <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane"></i> Send test</button>
        </form>
      </div>
    </div>
    <div class="card">
      <div class="card-header"><div>Mail log<span class="card-subtitle">storage/logs/mail.log, newest first</span></div></div>
      <div class="card-body">
        <?php if ($logLines): ?>
          <pre class="small mb-0" style="max-height:360px;overflow:auto;white-space:pre-wrap;"><?= htmlspecialchars(implode("\n", $logLines)) ?></pre>
        <?php else: ?>
          <p class="text-muted mb-0">No emails have been attempted yet.</p>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
