<?php
/**
 * DocuNest - Scheduled sync (Windows Task Scheduler / cron)
 *   php cron/sync.php          run push + pull (+ backup when due) if the interval has passed
 *   php cron/sync.php --now    run immediately
 *   php cron/sync.php --backup create an encrypted backup now
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$_SERVER['HTTP_HOST'] = 'localhost';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sync.php';

$args = array_slice($argv, 1);
if (in_array('--backup', $args, true)) {
    $b = createBackup(true);
    echo date('c') . " backup {$b['name']} (" . round($b['size'] / 1024) . " KB)" . ($b['uploaded'] ? ' uploaded' : ' local only') . PHP_EOL;
    exit(0);
}
$r = runSync(in_array('--now', $args, true));
echo date('c') . ' ' . $r['status'] . (isset($r['pushed']) ? " pushed={$r['pushed']} pulled={$r['pulled']}" : '') . ($r['message'] ? ' ' . $r['message'] : '') . PHP_EOL;
exit(in_array($r['status'], ['ok', 'waiting', 'disabled', 'skipped', 'busy'], true) ? 0 : 1);
