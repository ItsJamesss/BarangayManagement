<?php
/**
 * DocuNest - Restore an encrypted backup (.dnbak)
 *   php cron/restore.php <file.dnbak> [base64-key]            decrypt + extract to storage/restore/<time>/
 *   php cron/restore.php <file.dnbak> [base64-key] --apply    ALSO replace the current database (asks to confirm)
 * If no key is given, the sync key stored in this installation is used.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$_SERVER['HTTP_HOST'] = 'localhost';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sync.php';

$file = $argv[1] ?? '';
if (!is_file($file)) exit("Usage: php cron/restore.php <file.dnbak> [base64-key] [--apply]\n");
$keyArg = (isset($argv[2]) && $argv[2] !== '--apply') ? $argv[2] : null;
$key = $keyArg ? base64_decode($keyArg, true) : syncKey();
if (!$key || strlen($key) !== 32) exit("No valid encryption key. Pass the base64 key as the second argument.\n");

try {
    $zipData = decryptBackup($file, $key);
} catch (RuntimeException $e) {
    exit('Restore failed: ' . $e->getMessage() . PHP_EOL);
}
$dir = __DIR__ . '/../storage/restore/' . date('Ymd-His') . '/';
mkdir($dir, 0700, true);
file_put_contents($dir . 'backup.zip', $zipData);
$zip = new ZipArchive();
$zip->open($dir . 'backup.zip');
$zip->extractTo($dir);
$zip->close();
echo "Decrypted and extracted to " . realpath($dir) . PHP_EOL;
echo "  db.sql       database dump\n  uploads/     uploaded photos, logos and images\n";

if (in_array('--apply', $argv, true)) {
    echo "\nThis will REPLACE the current database '" . DB_NAME . "' with the backup. Type YES to continue: ";
    if (trim(fgets(STDIN)) !== 'YES') exit("Cancelled.\n");
    $db = getDB();
    $sql = file_get_contents($dir . 'db.sql');
    $sql = preg_replace('/^--.*$/m', '', $sql);          // drop comment lines
    $db->exec("SET @sync_applying = 1");
    foreach (preg_split('/;\n(?=(?:DROP TABLE|CREATE TABLE|INSERT INTO|SET ))/', $sql) as $stmt) {
        $stmt = trim($stmt);
        if ($stmt !== '') $db->exec(rtrim($stmt, ';'));
    }
    installSyncTriggers($db);
    echo "Database restored. Copy the uploads/ folder to assets/uploads/ to restore files.\n";
}
