<?php
/**
 * DocuNest - System Maintenance (Super Administrator only)
 * Maintenance mode, backups and system health.
 */
$page_title = 'Maintenance';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/sync.php';
require_once __DIR__ . '/../includes/paymongo.php';
require_once __DIR__ . '/../includes/backup.php';

$db     = getDB();
$sqlDir = backupDir() . 'sql/';
$back   = BASE_URL . 'admin/maintenance.php';

function upsertSetting(PDO $db, string $key, string $value): void {
    $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
       ->execute([$key, $value]);
}

/** php.exe next to the loaded php.ini (Apache's PHP_BINARY is httpd.exe); null when not on Windows/XAMPP. */
function phpCli(): ?string {
    if (stripos(PHP_OS, 'WIN') !== 0 || !function_exists('exec')) return null;
    $dir = dirname((string)php_ini_loaded_file());
    foreach ([$dir . '/php.exe', 'C:/xampp/php/php.exe'] as $p) if (is_file($p)) return $p;
    return null;
}

/* ── Actions ──────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) { setFlash('error', 'Security token invalid.'); redirect($back); }
    $do = $_POST['do'] ?? '';

    if ($do === 'mode') {
        $on  = !empty($_POST['maintenance_mode']);
        $msg = mb_substr(trim($_POST['maintenance_message'] ?? ''), 0, 500);
        upsertSetting($db, 'maintenance_mode', $on ? '1' : '0');
        upsertSetting($db, 'maintenance_message', $msg);
        logAudit('UPDATE', 'Maintenance', 'Maintenance mode turned ' . ($on ? 'ON' : 'OFF'));
        setFlash($on ? 'warning' : 'success', $on
            ? 'Maintenance mode is ON. Only Super Administrators can use the system.'
            : 'Maintenance mode is OFF. Everyone can use the system again.');
    } elseif ($do === 'backup') {
        @set_time_limit(300);
        $out = [];
        if ($php = phpCli()) {
            // XAMPP: run the same script as the nightly task (it also copies to Documents)
            exec(escapeshellarg($php) . ' ' . escapeshellarg(realpath(__DIR__ . '/../cron/backup.php')) . ' 2>&1', $out, $code);
        } else {
            // Web host: no php.exe / mysqldump, so back up from this request
            $r    = runFullBackup();
            $out  = $r['lines'];
            $code = $r['ok'] ? 0 : 1;
        }
        logAudit('BACKUP', 'Maintenance', 'Ran a manual backup' . ($code === 0 ? '' : ' (with errors)'));
        setFlash($code === 0 ? 'success' : 'error', $code === 0
            ? 'Backup complete. ' . count(array_filter($out, fn($l) => str_contains($l, ' ok '))) . ' step(s) succeeded.'
            : 'Backup had problems: ' . mb_substr(implode(' ', array_filter($out, fn($l) => str_contains($l, 'FAILED'))) ?: implode(' ', $out), 0, 300));
    }
    redirect($back);
}

if (isset($_GET['download'])) {
    $name = basename($_GET['download']);
    $f    = $sqlDir . $name;
    if (!preg_match('/^docunest-db-\d{8}-\d{6}\.sql\.gz$/', $name) || !is_file($f)) { setFlash('error', 'Backup not found.'); redirect($back); }
    logAudit('EXPORT', 'Maintenance', 'Downloaded database backup ' . $name);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/gzip');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($f));
    readfile($f);
    exit;
}

/* ── Health checks ────────────────────────────────────────── */
$e = fn($s) => htmlspecialchars((string)$s);
$fmtBytes = function (float $b): string {
    foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $u) { if ($b < 1024) return round($b, $b < 10 ? 1 : 0) . ' ' . $u; $b /= 1024; }
    return round($b) . ' PB';
};
$dirSize = function (string $dir): float {
    $n = 0;
    if (!is_dir($dir)) return 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) $n += $f->getSize();
    return $n;
};

$mysqlVersion = $db->query("SELECT VERSION()")->fetchColumn();
$dbStats      = $db->query("SELECT COUNT(*) AS tables, COALESCE(SUM(data_length + index_length), 0) AS bytes
                            FROM information_schema.TABLES WHERE table_schema = DATABASE()")->fetch();
$schemaNow    = (int)getSetting('schema_version', '0');
$diskFree     = @disk_free_space(__DIR__) ?: 0;
$diskTotal    = @disk_total_space(__DIR__) ?: 0;
$uploadsSize  = $dirSize(realpath(__DIR__ . '/../assets/uploads') ?: '');
$counts       = $db->query("SELECT
    (SELECT COUNT(*) FROM users WHERE status = 'active') AS users,
    (SELECT COUNT(*) FROM residents) AS residents,
    (SELECT COUNT(*) FROM certificate_requests) AS certs,
    (SELECT COUNT(*) FROM audit_logs) AS audit")->fetch();

// Backups
$sqlBackups = glob($sqlDir . 'docunest-db-*.sql.gz') ?: [];
$encBackups = glob(backupDir() . 'docunest-*.dnbak') ?: [];
rsort($sqlBackups); rsort($encBackups);
$newest     = max(array_map('filemtime', array_merge($sqlBackups, $encBackups)) ?: [0]);
$backupAge  = $newest ? (time() - $newest) / 86400 : null;
$logLines   = is_file(backupDir() . 'backup.log') ? array_slice(file(backupDir() . 'backup.log', FILE_IGNORE_NEW_LINES), -6) : [];

// Nightly backup task (Windows Task Scheduler)
$task = null;
if (stripos(PHP_OS, 'WIN') === 0) {
    $out = [];
    @exec('schtasks /Query /TN "DocuNest Nightly Backup" /V /FO LIST 2>NUL', $out, $code);
    if ($code === 0) {
        $task = [];
        foreach ($out as $l) if (preg_match('/^(Task To Run|Last Run Time|Next Run Time|Last Result|Logon Mode):\s*(.*)$/', trim($l), $m)) $task[$m[1]] = trim($m[2]);
        $here = strtolower(str_replace('/', '\\', realpath(__DIR__ . '/../cron/backup.php')));
        $task['ours'] = str_contains(strtolower($task['Task To Run'] ?? ''), $here);
    }
}

// Recent PHP errors from the Apache and PHP logs
$errors = [];
foreach (array_unique(array_filter([ini_get('error_log'), dirname((string)php_ini_loaded_file()) . '/../apache/logs/error.log'])) as $log) {
    if (!is_readable($log)) continue;
    $fh = fopen($log, 'rb');
    fseek($fh, max(0, filesize($log) - 256 * 1024));
    $chunk = stream_get_contents($fh);
    fclose($fh);
    foreach (explode("\n", $chunk) as $l) {
        if (!preg_match('/PHP (Fatal error|Warning|Parse error|Notice|Deprecated)/', $l)) continue;
        $l = preg_replace('/\\\\n.*$/', '', $l);                     // drop stack traces
        $l = preg_replace('/,? referer: .*$/', '', $l);
        $l = preg_replace('/\[(?:pid|client) [^\]]*\]\s*/', '', $l);
        $errors[] = trim($l);
    }
}
$errors = array_slice(array_reverse(array_unique($errors)), 0, 8);

$csrf = generateCsrfToken();
$mOn  = isMaintenanceMode();
$mMsg = getSetting('maintenance_message');
?>
<div class="page-head">
  <div>
    <h1 class="page-title">Maintenance</h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0">
      <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
      <li class="breadcrumb-item active">Maintenance</li>
    </ol></nav>
  </div>
</div>

<div class="row g-3">
  <!-- Maintenance mode -->
  <div class="col-lg-6">
    <div class="card h-100">
      <div class="card-header"><div>Maintenance mode<span class="card-subtitle">Take the system offline for everyone except Super Administrators.</span></div></div>
      <div class="card-body">
        <form method="POST">
          <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
          <input type="hidden" name="do" value="mode">
          <div class="form-check form-switch mb-3">
            <input class="form-check-input" type="checkbox" role="switch" id="mmode" name="maintenance_mode" value="1" <?= $mOn ? 'checked' : '' ?>>
            <label class="form-check-label fw-600" for="mmode">Maintenance mode is <?= $mOn ? '<span class="text-warning">ON</span>' : 'OFF' ?></label>
          </div>
          <label class="form-label" for="mmsg">Message shown to users</label>
          <textarea id="mmsg" name="maintenance_message" class="form-control mb-2" rows="3" maxlength="500" placeholder="We are doing scheduled maintenance to keep the system running smoothly. Please check back shortly."><?= $e($mMsg) ?></textarea>
          <div class="form-text mb-3">While on: staff, residents and the public portal see this message. Signed-in staff are blocked on their next click. Cloud sync and Maya payment notices keep working.</div>
          <button type="submit" class="btn btn-primary">Save</button>
        </form>
      </div>
    </div>
  </div>

  <!-- Backups -->
  <div class="col-lg-6">
    <div class="card h-100">
      <div class="card-header"><div>Backups<span class="card-subtitle">Database dump plus an encrypted copy with uploaded files.</span></div></div>
      <div class="card-body">
        <?php if ($backupAge === null): ?>
          <div class="alert alert-danger py-2"><i class="fas fa-triangle-exclamation me-1"></i>No backups exist yet.</div>
        <?php elseif ($backupAge > 2): ?>
          <div class="alert alert-danger py-2"><i class="fas fa-triangle-exclamation me-1"></i>Last backup was <strong><?= (int)$backupAge ?> days ago</strong> (<?= $e(date('M j, Y g:i A', $newest)) ?>).</div>
        <?php else: ?>
          <div class="alert alert-success py-2"><i class="fas fa-circle-check me-1"></i>Last backup: <?= $e(date('M j, Y g:i A', $newest)) ?></div>
        <?php endif; ?>

        <?php if (stripos(PHP_OS, 'WIN') !== 0): ?>
          <p class="small text-muted mb-2"><i class="fas fa-clock me-1"></i>Automatic backup: once a day, in the background while staff are signed in.</p>
        <?php elseif ($task === null): ?>
          <div class="alert alert-warning py-2 small">No nightly backup task is installed. Run <code>cron\install-backup-task.ps1</code> as Administrator.</div>
        <?php elseif (!$task['ours']): ?>
          <div class="alert alert-warning py-2 small">
            The <b>DocuNest Nightly Backup</b> task backs up a <b>different folder</b>, not this system:<br>
            <code class="text-break"><?= $e($task['Task To Run'] ?? '') ?></code><br>
            This system's database is only backed up when you click <b>Back up now</b>.
          </div>
        <?php else: ?>
          <p class="small text-muted mb-2"><i class="fas fa-clock me-1"></i>Nightly task: last run <?= $e($task['Last Run Time'] ?? '?') ?>, next <?= $e($task['Next Run Time'] ?? '?') ?><?= str_contains($task['Logon Mode'] ?? '', 'Interactive') ? ' (only runs while you are signed in to Windows)' : '' ?>.</p>
        <?php endif; ?>

        <form method="POST" class="mb-3" data-loading>
          <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
          <input type="hidden" name="do" value="backup">
          <button type="submit" class="btn btn-success"><i class="fas fa-database"></i>Back up now</button>
          <a href="<?= BASE_URL ?>admin/sync.php" class="btn btn-outline-secondary ms-1">Encrypted backups &amp; key</a>
        </form>

        <?php if ($sqlBackups): ?>
          <div class="small fw-600 mb-1">Database backups (.sql.gz)</div>
          <ul class="list-unstyled small mb-3">
            <?php foreach (array_slice($sqlBackups, 0, 5) as $f): ?>
              <li class="d-flex justify-content-between align-items-center py-1 border-bottom">
                <span><?= $e(date('M j, Y g:i A', filemtime($f))) ?> <span class="text-muted">&middot; <?= $fmtBytes(filesize($f)) ?></span></span>
                <a href="?download=<?= urlencode(basename($f)) ?>">Download</a>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <?php if ($logLines): ?>
          <details class="small"><summary class="text-muted">Backup log</summary>
            <pre class="mb-0 mt-1 p-2 bg-light rounded" style="white-space:pre-wrap;font-size:.75rem;"><?= $e(implode("\n", $logLines)) ?></pre>
          </details>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- System health -->
  <div class="col-lg-6">
    <div class="card h-100">
      <div class="card-header"><div>System health</div></div>
      <div class="card-body p-0">
        <table class="table table-sm mb-0">
          <tbody>
            <tr><th class="ps-3 fw-normal text-muted">Application</th><td><?= $e(APP_NAME . ' ' . APP_VERSION) ?></td></tr>
            <tr><th class="ps-3 fw-normal text-muted">Database schema</th><td>v<?= $schemaNow ?><?= $schemaNow < SCHEMA_VERSION ? ' <span class="badge bg-warning text-dark">update pending (v' . SCHEMA_VERSION . ')</span>' : ' <span class="text-success small">up to date</span>' ?></td></tr>
            <tr><th class="ps-3 fw-normal text-muted">PHP</th><td><?= $e(PHP_VERSION) ?></td></tr>
            <tr><th class="ps-3 fw-normal text-muted">MySQL / MariaDB</th><td><?= $e($mysqlVersion) ?></td></tr>
            <tr><th class="ps-3 fw-normal text-muted">Database</th><td><?= $e(DB_NAME) ?> &middot; <?= (int)$dbStats['tables'] ?> tables &middot; <?= $fmtBytes((float)$dbStats['bytes']) ?></td></tr>
            <tr><th class="ps-3 fw-normal text-muted">Uploaded files</th><td><?= $fmtBytes($uploadsSize) ?></td></tr>
            <tr><th class="ps-3 fw-normal text-muted">Disk free</th><td><?= $fmtBytes($diskFree) ?> of <?= $fmtBytes($diskTotal) ?><?= $diskTotal && $diskFree / $diskTotal < 0.1 ? ' <span class="badge bg-danger">low</span>' : '' ?></td></tr>
            <tr><th class="ps-3 fw-normal text-muted">Records</th><td><?= (int)$counts['users'] ?> active users &middot; <?= (int)$counts['residents'] ?> residents &middot; <?= (int)$counts['certs'] ?> certificate requests &middot; <?= number_format((int)$counts['audit']) ?> audit entries</td></tr>
            <tr><th class="ps-3 fw-normal text-muted">Server role</th><td><?= isCloudNode() ? 'Cloud copy (read-only)' : 'Barangay hall server' ?></td></tr>
            <tr><th class="ps-3 fw-normal text-muted">Online payments</th><td><?= onlinePaymentEnabled() ? implode(', ', array_filter([mayaEnabled() ? 'Maya' : '', paymongoEnabled() ? 'PayMongo' : ''])) . ' <span class="badge bg-warning text-dark">demo</span>' : 'Off' ?></td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- Recent errors -->
  <div class="col-lg-6">
    <div class="card h-100">
      <div class="card-header"><div>Recent PHP errors<span class="card-subtitle">Latest problems from the server logs.</span></div></div>
      <div class="card-body">
        <?php if (!$errors): ?>
          <p class="text-muted mb-0"><i class="fas fa-circle-check text-success me-1"></i>No PHP errors in the recent logs.</p>
        <?php else: ?>
          <ul class="list-unstyled mb-0 small">
            <?php foreach ($errors as $l): ?>
              <li class="py-2 border-bottom text-break" style="font-family:Consolas,monospace;font-size:.74rem;"><?= $e($l) ?></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
