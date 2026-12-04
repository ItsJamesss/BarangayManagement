<?php
/**
 * DocuNest - Sync & Backup (offline-first configuration)
 */
$page_title = 'Sync & Backup';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/sync.php';

$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) { setFlash('error', 'Security token invalid.'); redirect(BASE_URL . 'admin/sync.php'); }
    $do = $_POST['do'] ?? '';
    try {
        if ($do === 'config') {
            $role = ($_POST['node_role'] ?? 'hall') === 'cloud' ? 'cloud' : 'hall';
            $url  = rtrim(trim($_POST['sync_cloud_url'] ?? ''), '/');
            if ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) throw new RuntimeException('Cloud address must be a full URL, e.g. https://brgy-mahayahay.example.ph/arcons');
            $key = trim($_POST['sync_key'] ?? '');
            if ($key !== '' && strlen((string)base64_decode($key, true)) !== 32) throw new RuntimeException('The sync key is not valid. Generate a new one or paste the exact key from the other server.');
            syncSetSetting('node_role', $role);
            syncSetSetting('sync_cloud_url', $url);
            if ($key !== '') syncSetSetting('sync_key', $key);
            syncSetSetting('sync_enabled', !empty($_POST['sync_enabled']) && $role === 'hall' ? '1' : '0');
            syncSetSetting('sync_interval_min', (string)max(1, min(120, (int)($_POST['sync_interval_min'] ?? 5))));
            syncSetSetting('sync_backup_hours', (string)max(1, min(168, (int)($_POST['sync_backup_hours'] ?? 24))));
            $pub = rtrim(trim($_POST['public_base_url'] ?? ''), '/');
            if ($pub !== '' && !filter_var($pub, FILTER_VALIDATE_URL)) throw new RuntimeException('Public address for QR codes must be a full URL.');
            $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('public_base_url', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$pub]);
            logAudit('UPDATE', 'Sync', "Updated sync settings (role: {$role})");
            setFlash('success', 'Sync settings saved.');
        } elseif ($do === 'genkey') {
            syncSetSetting('sync_key', syncGenerateKey());
            logAudit('UPDATE', 'Sync', 'Generated a new sync/backup encryption key');
            setFlash('warning', 'New key generated. Copy it to the cloud copy\'s Sync settings, and store it somewhere safe; it is needed to restore backups.');
        } elseif ($do === 'test') {
            $t = microtime(true);
            $r = syncCall('ping', [], 10);
            setFlash('success', 'Connected to the cloud copy (' . ($r['node'] ?? '?') . ') in ' . round((microtime(true) - $t) * 1000) . ' ms. Key verified.');
        } elseif ($do === 'sync') {
            $r = runSync(true);
            logAudit('SYNC', 'Sync', 'Manual sync: ' . $r['status']);
            setFlash($r['status'] === 'ok' ? 'success' : 'warning', match ($r['status']) {
                'ok'      => "Sync complete. Sent {$r['pushed']} changes, received {$r['pulled']} online requests.",
                'offline' => 'No internet connection. Changes are queued and will sync automatically when the connection returns.',
                default   => 'Sync ' . $r['status'] . ': ' . $r['message'],
            });
        } elseif ($do === 'full') {
            $n = syncQueueFull();
            logAudit('SYNC', 'Sync', "Queued full re-sync ({$n} rows)");
            setFlash('success', "Queued {$n} records for a full re-sync.");
        } elseif ($do === 'backup') {
            $b = createBackup(!empty($_POST['upload']) && syncSetting('sync_cloud_url') !== '');
            logAudit('BACKUP', 'Sync', "Created backup {$b['name']}");
            setFlash('success', "Backup {$b['name']} created (" . round($b['size'] / 1024) . ' KB)' . ($b['uploaded'] ? ' and copied to the cloud.' : '.'));
        }
    } catch (Throwable $e) {
        setFlash('error', $e->getMessage());
    }
    redirect(BASE_URL . 'admin/sync.php');
}

if (isset($_GET['download'])) {
    $f = backupDir() . basename($_GET['download']);
    if (!preg_match('/^docunest-\d{8}-\d{6}\.dnbak$/', basename($f)) || !is_file($f)) { setFlash('error', 'Backup not found.'); redirect(BASE_URL . 'admin/sync.php'); }
    logAudit('EXPORT', 'Sync', 'Downloaded encrypted backup ' . basename($f));
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . basename($f) . '"');
    header('Content-Length: ' . filesize($f));
    readfile($f);
    exit;
}

$role     = isCloudNode() ? 'cloud' : 'hall';
$status   = syncStatus();
$log      = $db->query("SELECT * FROM sync_log ORDER BY id DESC LIMIT 15")->fetchAll();
$backups  = glob(backupDir() . ($role === 'cloud' ? 'received/' : '') . '*.dnbak') ?: [];
rsort($backups);
$csrf     = generateCsrfToken();
$lan      = gethostbyname(gethostname());
$phpBin   = str_replace('\\', '/', PHP_BINARY && str_contains(PHP_BINARY, 'php') ? PHP_BINARY : 'C:/xampp/php/php.exe');
?>
<div class="page-head">
  <div>
    <h1 class="page-title">Sync &amp; Backup</h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0"><li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li><li class="breadcrumb-item active">Sync &amp; Backup</li></ol></nav>
  </div>
  <?php if ($role === 'hall'): ?>
  <div class="d-flex gap-2">
    <form method="POST"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="do" value="backup"><input type="hidden" name="upload" value="1">
      <button class="btn btn-outline-secondary btn-sm"><i class="fas fa-box-archive"></i>Back up now</button></form>
    <form method="POST"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="do" value="sync">
      <button class="btn btn-primary btn-sm" <?= syncSetting('sync_cloud_url') === '' ? 'disabled' : '' ?>><i class="fas fa-rotate"></i>Sync now</button></form>
  </div>
  <?php endif; ?>
</div>

<!-- Architecture / status -->
<div class="card mb-3">
  <div class="card-body">
    <div class="sync-arch">
      <div class="node <?= $role === 'hall' ? 'me' : '' ?>">
        <i class="fas fa-building-columns"></i>
        <div class="n">Barangay hall server</div>
        <div class="d">LAN &middot; works without internet<?= $role === 'hall' ? '<br><b>This server</b> &middot; ' . htmlspecialchars($lan) : '' ?></div>
      </div>
      <div class="link state-<?= $status['state'] ?>">
        <div class="line"></div>
        <div class="lbl"><i class="fas fa-lock"></i> AES-256-GCM<br><span><?= htmlspecialchars($status['label']) ?></span></div>
      </div>
      <div class="node <?= $role === 'cloud' ? 'me' : '' ?>">
        <i class="fas fa-cloud"></i>
        <div class="n">Cloud copy</div>
        <div class="d">Remote access &amp; off-site backup<?= $role === 'cloud' ? '<br><b>This server</b>' : (syncSetting('sync_cloud_url') ? '<br>' . htmlspecialchars(parse_url(syncSetting('sync_cloud_url'), PHP_URL_HOST) ?: '') : '<br>not configured') ?></div>
      </div>
    </div>
    <?php if ($role === 'hall'): ?>
    <div class="row g-3 mt-2">
      <div class="col-6 col-lg-3"><div class="kpi kpi-compact"><span class="kpi-icon tone-<?= $status['pending'] ? 'amber' : 'green' ?>"><i class="fas fa-inbox"></i></span><div><span class="kpi-label">Changes waiting</span><div class="kpi-value"><?= number_format($status['pending']) ?></div></div></div></div>
      <div class="col-6 col-lg-3"><div class="kpi kpi-compact"><span class="kpi-icon tone-slate"><i class="fas fa-clock"></i></span><div><span class="kpi-label">Last successful sync</span><div class="kpi-value" style="font-size:1rem;"><?= $status['last'] ? syncAgo($status['last']) : 'Never' ?></div></div></div></div>
      <div class="col-6 col-lg-3"><div class="kpi kpi-compact"><span class="kpi-icon tone-slate"><i class="fas fa-box-archive"></i></span><div><span class="kpi-label">Last backup</span><div class="kpi-value" style="font-size:1rem;"><?= syncSetting('sync_last_backup') ? syncAgo((int)syncSetting('sync_last_backup')) : 'Never' ?></div></div></div></div>
      <div class="col-6 col-lg-3"><div class="kpi kpi-compact"><span class="kpi-icon tone-<?= $status['state'] === 'ok' ? 'green' : ($status['state'] === 'off' ? 'slate' : 'red') ?>"><i class="fas fa-signal"></i></span><div><span class="kpi-label">Cloud link</span><div class="kpi-value" style="font-size:1rem;"><?= ['ok' => 'Online', 'offline' => 'Offline', 'error' => 'Error', 'off' => 'Off'][$status['state']] ?? $status['state'] ?></div></div></div></div>
    </div>
    <?php if (!empty($status['error'])): ?><div class="alert alert-<?= $status['state'] === 'offline' ? 'warning' : 'danger' ?> mt-3 mb-0"><?= htmlspecialchars($status['error']) ?><?= $status['state'] === 'offline' ? ' — the barangay keeps working normally on the LAN; changes will sync when the connection returns.' : '' ?></div><?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<div class="row g-3">
  <div class="col-xl-7">
    <form method="POST" class="card mb-3">
      <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="do" value="config">
      <div class="card-header">Configuration</div>
      <div class="card-body">
        <div class="row g-3">
          <div class="col-12">
            <label class="form-label">This server is the…</label>
            <div class="d-flex gap-2 flex-wrap">
              <label class="purok-chip"><input type="radio" name="node_role" value="hall" <?= $role === 'hall' ? 'checked' : '' ?>> Barangay hall server (primary)</label>
              <label class="purok-chip"><input type="radio" name="node_role" value="cloud" <?= $role === 'cloud' ? 'checked' : '' ?>> Cloud copy (read-only mirror)</label>
            </div>
          </div>
          <div class="col-md-8"><label class="form-label">Cloud copy address</label>
            <input name="sync_cloud_url" class="form-control" value="<?= htmlspecialchars(syncSetting('sync_cloud_url')) ?>" placeholder="https://mahayahay.example.gov.ph/arcons">
            <div class="form-text">Where the same DocuNest is installed online. Leave blank on the cloud copy.</div></div>
          <div class="col-md-4 d-flex align-items-end">
            <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="sync_enabled" id="sen" <?= syncSetting('sync_enabled') === '1' ? 'checked' : '' ?>><label class="form-check-label" for="sen">Automatic sync</label></div>
          </div>
          <div class="col-12"><label class="form-label">Shared encryption key</label>
            <div class="input-group">
              <input name="sync_key" id="syncKey" type="password" class="form-control mono" value="<?= htmlspecialchars(syncSetting('sync_key')) ?>" placeholder="Generate on the hall server, then paste the same key on the cloud copy">
              <button class="btn btn-outline-secondary" type="button" data-toggle-password="syncKey"><i class="fas fa-eye"></i></button>
              <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(document.getElementById('syncKey').value);this.textContent='Copied'">Copy</button>
            </div>
            <div class="form-text">Encrypts all sync traffic and backups (AES-256-GCM). <strong>Keep a copy offline</strong>: without it, backups cannot be restored.</div></div>
          <div class="col-md-4"><label class="form-label">Sync every</label><div class="input-group"><input type="number" name="sync_interval_min" class="form-control" min="1" max="120" value="<?= (int)syncSetting('sync_interval_min', '5') ?>"><span class="input-group-text">min</span></div></div>
          <div class="col-md-4"><label class="form-label">Back up every</label><div class="input-group"><input type="number" name="sync_backup_hours" class="form-control" min="1" max="168" value="<?= (int)syncSetting('sync_backup_hours', '24') ?>"><span class="input-group-text">hours</span></div></div>
          <div class="col-12"><label class="form-label">Public address for QR codes</label>
            <input name="public_base_url" class="form-control" value="<?= htmlspecialchars(getSetting('public_base_url')) ?>" placeholder="https://mahayahay.example.gov.ph/arcons">
            <div class="form-text">QR codes on certificates open <code>&lt;this address&gt;/verify.php</code>. Use the cloud address so employers and police can verify from anywhere. Currently: <code><?= htmlspecialchars(rtrim(getSetting('public_base_url') ?: BASE_URL, '/')) ?></code></div></div>
        </div>
      </div>
      <div class="card-footer bg-white d-flex flex-wrap gap-2 justify-content-between">
        <div class="d-flex gap-2">
          <button class="btn btn-outline-secondary btn-sm" form="genkeyForm" data-confirm="Generate a new key? The cloud copy must be updated with the new key, and older backups still need the old key."><i class="fas fa-key"></i>Generate new key</button>
          <?php if ($role === 'hall'): ?><button class="btn btn-outline-secondary btn-sm" form="testForm"><i class="fas fa-plug"></i>Test connection</button><?php endif; ?>
        </div>
        <button class="btn btn-primary btn-sm">Save settings</button>
      </div>
    </form>
    <form method="POST" id="genkeyForm"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="do" value="genkey"></form>
    <form method="POST" id="testForm"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="do" value="test"></form>

    <?php if ($role === 'hall' && stripos(PHP_OS, 'WIN') !== 0): ?>
    <div class="card">
      <div class="card-header"><div>Background sync on a web host<span class="card-subtitle">Optional: keeps syncing even when nobody is signed in</span></div></div>
      <div class="card-body">
        <p style="font-size:.86rem;" class="mb-2">While staff are signed in, the system syncs (and backs up daily) in the background from their browsers. To also run it when nobody is signed in, add a cron job in your hosting panel that runs every 5 minutes:</p>
        <pre class="code-block">php <?= htmlspecialchars(realpath(__DIR__ . '/../cron/sync.php')) ?></pre>
      </div>
    </div>
    <?php elseif ($role === 'hall'): ?>
    <div class="card">
      <div class="card-header"><div>Background sync on Windows<span class="card-subtitle">Keeps syncing even when nobody is signed in</span></div></div>
      <div class="card-body">
        <p style="font-size:.86rem;" class="mb-2">Run this once in an <strong>Administrator</strong> Command Prompt on the hall server (or double-click <code>cron\install-task.bat</code>):</p>
        <pre class="code-block">schtasks /Create /SC MINUTE /MO 5 /TN "DocuNest Sync" /TR "\"<?= htmlspecialchars(str_replace('/', '\\', $phpBin)) ?>\" \"<?= htmlspecialchars(str_replace('/', '\\', realpath(__DIR__ . '/../cron/sync.php'))) ?>\"" /F</pre>
        <p class="text-muted mb-0" style="font-size:.8rem;">While staff are signed in, the system also syncs in the background from their browsers. LAN users can reach this server at <code>http://<?= htmlspecialchars($lan . appBasePath()) ?></code>.</p>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <div class="col-xl-5">
    <div class="card mb-3">
      <div class="card-header justify-content-between"><div>Backups<span class="card-subtitle"><?= $role === 'cloud' ? 'Received from the hall (encrypted)' : 'Encrypted: database + uploaded files' ?></span></div>
        <?php if ($role === 'hall'): ?><form method="POST"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="do" value="full"><button class="btn btn-sm btn-outline-secondary" data-confirm="Queue every record for re-sync to the cloud?">Full re-sync</button></form><?php endif; ?>
      </div>
      <div class="card-body p-0">
        <?php if (!$backups): ?><div class="empty-state py-4"><div class="empty-title">No backups yet</div></div><?php else: ?>
        <table class="table mb-0" style="font-size:.82rem;">
          <tbody>
          <?php foreach (array_slice($backups, 0, 8) as $b): ?>
            <tr><td class="mono"><?= htmlspecialchars(basename($b)) ?></td><td class="text-end text-muted"><?= round(filesize($b) / 1024) ?> KB</td>
            <td class="text-end"><?php if ($role === 'hall'): ?><a href="?download=<?= urlencode(basename($b)) ?>" class="btn btn-sm btn-outline-secondary">Download</a><?php endif; ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>
      <div class="card-footer" style="font-size:.78rem;">Restore with: <code>php cron\restore.php &lt;file.dnbak&gt;</code> (needs the encryption key).</div>
    </div>
    <div class="card">
      <div class="card-header">Activity</div>
      <div class="card-body p-0">
        <table class="table mb-0" style="font-size:.8rem;">
          <tbody>
          <?php foreach ($log as $l): ?>
            <tr>
              <td class="text-muted tabular" style="white-space:nowrap;"><?= date('M j, g:i A', strtotime($l['created_at'])) ?></td>
              <td><span class="badge <?= ['ok' => 'bg-success', 'offline' => 'bg-warning', 'error' => 'bg-danger'][$l['status']] ?? 'bg-secondary' ?>"><?= htmlspecialchars($l['kind'] . ' ' . $l['status']) ?></span></td>
              <td><?= htmlspecialchars($l['message']) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$log): ?><tr><td class="text-muted text-center py-3">No sync activity yet</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
