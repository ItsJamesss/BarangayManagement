<?php
/**
 * DocuNest - Background sync tick + status (JSON)
 * Polled by signed-in browsers every couple of minutes. Returns the status
 * immediately, then runs the sync after the response is sent (if it is due),
 * so the barangay's work is never slowed down by the internet connection.
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/sync.php';

if (!isLoggedIn()) { http_response_code(401); exit; }
session_write_close();                         // don't block the user's other requests

$status = syncStatus(false);
$body = json_encode($status);
ignore_user_abort(true);
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('Connection: close');
header('Content-Length: ' . strlen($body));
echo $body;
while (ob_get_level()) ob_end_flush();
flush();

if (!isCloudNode() && syncSetting('sync_enabled') === '1') {
    set_time_limit(300);
    runSync(false);                             // no-op unless due and not already running
}

// Web hosts have no nightly backup task: back up once a day from here instead
require_once __DIR__ . '/../includes/backup.php';
try {
    @set_time_limit(300);
    autoBackupIfDue();
} catch (Throwable $e) {
    error_log('Automatic backup failed: ' . $e->getMessage());
}
