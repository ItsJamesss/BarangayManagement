<?php
/**
 * DocuNest - Build the upload package for a web host (e.g. Hostinger)
 *
 *   C:\xampp\php\php.exe deploy\build-package.php            with the current records
 *   C:\xampp\php\php.exe deploy\build-package.php --empty    without records (fresh install only)
 *
 * Writes deploy/docunest-hostinger.zip: the application without backups, test
 * scripts and Windows-only tools, plus database/initial-data.sql (a snapshot of
 * this computer's database) that setup.php offers to import on the host.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$root    = realpath(__DIR__ . '/..');
$zipPath = __DIR__ . '/docunest-hostinger.zip';
$withData = !in_array('--empty', $argv, true);

// Paths (relative, forward slashes) that never go to the web host
$exclude = [
    '#^(backups|scratch|docs|deploy|\.git|\.vscode|\.claude)(/|$)#',
    '#^storage/(backups|cache|ui-backup-[^/]+)(/|$)#',
    '#^storage/sync_nonces\.json$#',
    '#^config/local\.php$#',
    '#^\.env$#',                       // mail credentials: create .env on the host from .env.example
    '#^storage/logs(/|$)#',
    '#^database/initial-data\.sql$#',
    '#^cron/.*\.(bat|ps1)$#',
    '#(^|/)(Thumbs\.db|desktop\.ini|\.DS_Store)$#i',
];

/* ── 1. Snapshot of the records ── */
$dataSql = null;
if ($withData) {
    $_SERVER['HTTP_HOST'] = 'localhost';
    require $root . '/config/database.php';
    $db = getDB();
    // Machine-specific logs and queues are left out (structure only)
    $skipData = ['user_sessions', 'login_attempts', 'sync_outbox', 'sync_log', 'password_resets'];
    $dataSql = "-- DocuNest records exported " . date('c') . " for setup.php (import into an empty database)\n"
             . "SET FOREIGN_KEY_CHECKS=0;\nSET NAMES utf8mb4;\n\n";
    foreach ($db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as [$t]) {
        $create = $db->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
        $dataSql .= "DROP TABLE IF EXISTS `$t`;\n" . preg_replace('/ AUTO_INCREMENT=\d+/', '', $create) . ";\n";
        if (!in_array($t, $skipData, true)) {
            $st = $db->query("SELECT * FROM `$t`");
            $batch = [];
            while ($row = $st->fetch(PDO::FETCH_NUM)) {
                $batch[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $db->quote((string)$v), $row)) . ')';
                if (count($batch) >= 200) { $dataSql .= "INSERT INTO `$t` VALUES " . implode(",\n", $batch) . ";\n"; $batch = []; }
            }
            if ($batch) $dataSql .= "INSERT INTO `$t` VALUES " . implode(",\n", $batch) . ";\n";
        }
        $dataSql .= "\n";
    }
    $dataSql .= "DELETE FROM `settings` WHERE `setting_key` IN ('sync_last_backup', 'sync_last_attempt', 'sync_last_success', 'sync_last_error', 'sync_full_queued_at');\n"
              . "SET FOREIGN_KEY_CHECKS=1;\n";
}

/* ── 2. Zip (forward-slash paths, so it unpacks correctly on Linux hosts) ── */
@unlink($zipPath);
$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE) !== true) exit("Cannot create $zipPath\n");
$count = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($it as $f) {
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
    foreach ($exclude as $re) if (preg_match($re, $rel)) continue 2;
    if ($f->isDir()) { $zip->addEmptyDir($rel); continue; }
    $zip->addFile($f->getPathname(), $rel);
    $count++;
}
foreach (['storage/backups', 'storage/cache'] as $d) $zip->addEmptyDir($d);   // writable folders the app expects
if ($dataSql !== null) { $zip->addFromString('database/initial-data.sql', $dataSql); $count++; }
$zip->close();

printf("Built %s\n%d files, %.1f MB%s\n", $zipPath, $count, filesize($zipPath) / 1048576,
       $withData ? ', includes the current records' : ', no records (fresh install)');
