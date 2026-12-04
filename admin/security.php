<?php
/**
 * DocuNest - Login Security (Super Administrator only)
 * Who is signed in, remote sign-out, locked usernames and recent sign-in attempts.
 */
$page_title = 'Login Security';
require_once __DIR__ . '/includes/sidebar.php';

$db   = getDB();
$back = BASE_URL . 'admin/security.php';
$mine = $_SESSION['sec_token'] ?? '';

/* ── Actions ──────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) { setFlash('error', 'Security token invalid.'); redirect($back); }
    $do = $_POST['do'] ?? '';

    if ($do === 'revoke') {
        $id = (int)($_POST['session_id'] ?? 0);
        $st = $db->prepare("SELECT username, token FROM user_sessions WHERE id = ?");
        $st->execute([$id]);
        $s = $st->fetch();
        if (!$s) {
            setFlash('error', 'Session not found.');
        } elseif ($s['token'] === $mine) {
            setFlash('error', 'That is your own session. Use Sign out instead.');
        } elseif (securityRevokeSession($id, (int)$currentUser['id'])) {
            logAudit('UPDATE', 'Security', "Signed out session of {$s['username']} remotely", $id);
            setFlash('success', "{$s['username']} will be signed out on their next click.");
        } else {
            setFlash('warning', 'That session had already ended.');
        }
    } elseif ($do === 'revoke_all') {
        $st = $db->prepare("UPDATE user_sessions SET revoked_at = NOW(), revoked_by = ?
                            WHERE ended_at IS NULL AND revoked_at IS NULL AND token != ?");
        $st->execute([(int)$currentUser['id'], $mine]);
        logAudit('UPDATE', 'Security', "Signed out all other sessions ({$st->rowCount()})");
        setFlash('success', "Signed out {$st->rowCount()} other session(s). You are still signed in.");
    } elseif ($do === 'unlock') {
        $u = trim($_POST['username'] ?? '');
        if ($u !== '') {
            securityUnlock($u);
            logAudit('UPDATE', 'Security', "Unlocked sign-in for {$u}");
            setFlash('success', "{$u} can sign in again.");
        }
    }
    redirect($back);
}

/* ── Data ─────────────────────────────────────────────────── */
$filter   = ($_GET['show'] ?? '') === 'failed' ? 'failed' : 'all';
$sessions = securityActiveSessions();
$locked   = securityLockedUsernames();
$attempts = [];
$stats    = ['ok' => 0, 'fail' => 0, 'ips' => 0];
try {
    $attempts = $db->query("SELECT * FROM login_attempts" . ($filter === 'failed' ? " WHERE success = 0" : '') . " ORDER BY id DESC LIMIT 50")->fetchAll();
    $stats = $db->query("SELECT SUM(success = 1) AS ok, SUM(success = 0) AS fail,
                                COUNT(DISTINCT CASE WHEN success = 0 THEN ip END) AS ips
                         FROM login_attempts WHERE created_at > NOW() - INTERVAL 1 DAY")->fetch();
} catch (Exception $e) {}

$e   = fn($s) => htmlspecialchars((string)$s);
$ago = function (string $dt): string {
    $s = max(0, time() - strtotime($dt));
    if ($s < 60)    return 'just now';
    if ($s < 3600)  return floor($s / 60) . ' min ago';
    if ($s < 86400) return floor($s / 3600) . ' hr ago';
    return formatDateTime($dt);
};
$csrf = generateCsrfToken();
?>
<div class="page-head">
  <div>
    <h1 class="page-title">Login Security</h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0">
      <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
      <li class="breadcrumb-item active">Login Security</li>
    </ol></nav>
  </div>
</div>

<!-- Summary -->
<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3"><div class="kpi kpi-compact"><span class="kpi-icon tone-green"><i class="fas fa-signal"></i></span><div><span class="kpi-label">Signed in now</span><div class="kpi-value"><?= count($sessions) ?></div></div></div></div>
  <div class="col-6 col-lg-3"><div class="kpi kpi-compact"><span class="kpi-icon <?= $locked ? 'tone-red' : 'tone-slate' ?>"><i class="fas fa-lock"></i></span><div><span class="kpi-label">Locked usernames</span><div class="kpi-value"><?= count($locked) ?></div></div></div></div>
  <div class="col-6 col-lg-3"><div class="kpi kpi-compact"><span class="kpi-icon tone-slate"><i class="fas fa-right-to-bracket"></i></span><div><span class="kpi-label">Sign-ins (24 h)</span><div class="kpi-value"><?= (int)$stats['ok'] ?></div></div></div></div>
  <div class="col-6 col-lg-3"><div class="kpi kpi-compact"><span class="kpi-icon <?= (int)$stats['fail'] ? 'tone-amber' : 'tone-slate' ?>"><i class="fas fa-triangle-exclamation"></i></span><div><span class="kpi-label">Failed (24 h)</span><div class="kpi-value"><?= (int)$stats['fail'] ?><?php if ((int)$stats['ips']): ?> <small class="text-muted" style="font-size:.75rem;">from <?= (int)$stats['ips'] ?> IP<?= (int)$stats['ips'] === 1 ? '' : 's' ?></small><?php endif; ?></div></div></div></div>
</div>

<?php if ($locked): ?>
<div class="card mb-3 border-danger">
  <div class="card-header"><div><i class="fas fa-lock text-danger me-1"></i>Locked usernames<span class="card-subtitle"><?= LOCK_MAX_FAILS ?> wrong passwords within <?= LOCK_WINDOW_MIN ?> minutes locks a username for <?= LOCK_WINDOW_MIN ?> minutes.</span></div></div>
  <div class="card-body p-0">
    <table class="table mb-0 align-middle">
      <thead><tr><th>Username</th><th>Failed attempts</th><th>Last IP</th><th>Unlocks in</th><th class="text-end">Action</th></tr></thead>
      <tbody>
      <?php foreach ($locked as $u => $l): ?>
        <tr>
          <td><code><?= $e($u) ?></code></td>
          <td><?= $l['fails'] ?></td>
          <td class="mono small"><?= $e($l['ip']) ?></td>
          <td><?= $l['minutes'] ?> min</td>
          <td class="text-end">
            <form method="POST" class="d-inline">
              <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="do" value="unlock"><input type="hidden" name="username" value="<?= $e($u) ?>">
              <button class="btn btn-sm btn-outline-success"><i class="fas fa-lock-open"></i>Unlock</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<!-- Active sessions -->
<div class="card mb-3">
  <div class="card-header d-flex align-items-center justify-content-between gap-2 flex-wrap">
    <div>Signed in now<span class="card-subtitle">Active in the last <?= (int)(SESSION_TIMEOUT / 60) ?> minutes. Signing someone out takes effect on their next click.</span></div>
    <?php if (count($sessions) > 1): ?>
    <form method="POST">
      <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="do" value="revoke_all">
      <button class="btn btn-sm btn-outline-danger" data-confirm="Sign out everyone except you?"><i class="fas fa-right-from-bracket"></i>Sign out everyone else</button>
    </form>
    <?php endif; ?>
  </div>
  <div class="card-body p-0">
    <?php if (!$sessions): ?>
      <p class="text-muted p-3 mb-0">Nobody is signed in.</p>
    <?php else: ?>
    <div class="table-responsive">
    <table class="table mb-0 align-middle">
      <thead><tr><th>User</th><th>Role</th><th>Device</th><th>IP address</th><th>Signed in</th><th>Last active</th><th class="text-end">Action</th></tr></thead>
      <tbody>
      <?php foreach ($sessions as $s): $isMe = $s['token'] === $mine; ?>
        <tr>
          <td>
            <span class="fw-semibold"><?= $e($s['display_name'] ?: $s['username']) ?></span>
            <?php if ($isMe): ?><span class="badge bg-primary-subtle text-primary ms-1">You</span><?php endif; ?>
            <div class="small text-muted"><code><?= $e($s['username']) ?></code></div>
          </td>
          <td><span class="badge badge-role-<?= $e($s['role']) ?>"><?= $e(roleLabel($s['role'])) ?></span></td>
          <td class="small"><?= $e(securityDevice($s['user_agent'])) ?></td>
          <td class="mono small"><?= $e($s['ip']) ?></td>
          <td class="small"><?= $e(formatDateTime($s['created_at'])) ?></td>
          <td class="small"><?= $e($ago($s['last_seen'])) ?></td>
          <td class="text-end">
            <?php if (!$isMe): ?>
            <form method="POST" class="d-inline">
              <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="do" value="revoke"><input type="hidden" name="session_id" value="<?= (int)$s['id'] ?>">
              <button class="btn btn-sm btn-outline-danger" data-confirm="Sign out <?= $e($s['username']) ?>?"><i class="fas fa-right-from-bracket"></i>Sign out</button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php endif; ?>
  </div>
</div>

<!-- Recent attempts -->
<div class="card">
  <div class="card-header d-flex align-items-center justify-content-between gap-2 flex-wrap">
    <div>Recent sign-in attempts<span class="card-subtitle">Latest 50, staff and residents.</span></div>
    <div class="btn-group btn-group-sm">
      <a href="?show=all" class="btn btn-outline-secondary <?= $filter === 'all' ? 'active' : '' ?>">All</a>
      <a href="?show=failed" class="btn btn-outline-secondary <?= $filter === 'failed' ? 'active' : '' ?>">Failed only</a>
    </div>
  </div>
  <div class="card-body p-0">
    <?php if (!$attempts): ?>
      <p class="text-muted p-3 mb-0">No sign-in attempts recorded yet.</p>
    <?php else: ?>
    <div class="table-responsive">
    <table class="table table-sm mb-0 align-middle">
      <thead><tr><th class="ps-3">When</th><th>Username</th><th>Result</th><th>Device</th><th>IP address</th></tr></thead>
      <tbody>
      <?php foreach ($attempts as $a): ?>
        <tr>
          <td class="ps-3 small text-nowrap"><?= $e(formatDateTime($a['created_at'])) ?></td>
          <td><code><?= $e($a['username']) ?></code></td>
          <td>
            <?php if ($a['success']): ?><span class="badge badge-status-active">Signed in<?= $a['kind'] === 'resident' ? ' (resident)' : '' ?></span>
            <?php else: ?><span class="badge badge-status-rejected">Wrong password</span><?php if ($a['cleared']): ?> <small class="text-muted">cleared</small><?php endif; ?><?php endif; ?>
          </td>
          <td class="small"><?= $e(securityDevice($a['user_agent'])) ?></td>
          <td class="mono small"><?= $e($a['ip']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php endif; ?>
  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
