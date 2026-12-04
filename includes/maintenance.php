<?php
/**
 * DocuNest - Maintenance mode
 * While it is on, only Super Administrators can use the system. Everyone else
 * (staff, residents and the public portal) sees a "under maintenance" page.
 * Loaded from config/app.php so it covers every page.
 */

/** Maintenance settings read straight from the database (functions.php may not be loaded yet). */
function maintenanceSettings(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = ['on' => false, 'message' => ''];
    try {
        $rows = getDB()->query("SELECT setting_key, setting_value FROM settings
                                WHERE setting_key IN ('maintenance_mode', 'maintenance_message', 'system_name', 'barangay_name')")
                       ->fetchAll(PDO::FETCH_KEY_PAIR);
        $cache = [
            'on'       => ($rows['maintenance_mode'] ?? '0') === '1',
            'message'  => (string)($rows['maintenance_message'] ?? ''),
            'system'   => (string)($rows['system_name'] ?? 'DocuNest'),
            'barangay' => (string)($rows['barangay_name'] ?? 'Barangay Mahayahay'),
        ];
    } catch (Throwable $e) {
        // No database yet (e.g. during setup): never lock anyone out
    }
    return $cache;
}

function isMaintenanceMode(): bool {
    return maintenanceSettings()['on'];
}

/** Show the maintenance page and stop, unless this request is allowed through. */
function enforceMaintenanceMode(): void {
    if (PHP_SAPI === 'cli' || !isMaintenanceMode()) return;
    if (($_SESSION['user_role'] ?? '') === 'superadmin') return;

    // Signing in/out, machine-to-machine sync and payment notifications keep working
    $script = str_replace('\\', '/', realpath($_SERVER['SCRIPT_FILENAME'] ?? '') ?: '');
    $root   = str_replace('\\', '/', realpath(__DIR__ . '/..'));
    $rel    = ltrim(substr($script, strlen($root)), '/');
    if (in_array($rel, ['login.php', 'logout.php', 'api/sync.php', 'api/maya-webhook.php'], true)) return;

    $m = maintenanceSettings();
    $e = fn($s) => htmlspecialchars(html_entity_decode((string)$s), ENT_QUOTES, 'UTF-8');
    $message = $m['message'] !== '' ? $m['message']
        : 'We are doing scheduled maintenance to keep the system running smoothly. Please check back shortly.';

    // API and AJAX callers get JSON instead of a page
    $wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
              || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';

    http_response_code(503);
    header('Retry-After: 1800');
    if ($wantsJson) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'maintenance', 'message' => $message]);
        exit;
    }
    $base = defined('BASE_URL') ? BASE_URL : '/';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Under maintenance · <?= $e($m['system']) ?></title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 16px;
         background: #F3F6FB; color: #1E293B; font: 16px/1.6 'Segoe UI', system-ui, -apple-system, sans-serif; }
  .card { max-width: 480px; width: 100%; background: #fff; border: 1px solid #E2E8F0; border-radius: 16px;
          padding: 36px 32px; text-align: center; box-shadow: 0 10px 30px rgba(15, 23, 42, .08); }
  .icon { width: 64px; height: 64px; margin: 0 auto 18px; border-radius: 50%; background: #FFF7ED; color: #C2410C;
          display: grid; place-items: center; }
  h1 { font-size: 1.4rem; margin: 0 0 8px; }
  p { margin: 0 0 22px; color: #475569; }
  .who { font-size: .85rem; color: #64748B; margin-bottom: 0; }
  a { color: #1D4ED8; font-weight: 600; text-decoration: none; font-size: .85rem; }
  a:hover { text-decoration: underline; }
</style>
</head>
<body>
  <main class="card">
    <div class="icon" aria-hidden="true">
      <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>
    </div>
    <h1>We'll be right back</h1>
    <p><?= nl2br($e($message)) ?></p>
    <p class="who"><?= $e($m['system']) ?> &middot; <?= $e($m['barangay']) ?></p>
    <p class="who" style="margin-top:14px;"><a href="<?= $e($base) ?>login.php">Super Administrator sign in</a></p>
  </main>
</body>
</html>
<?php
    exit;
}
