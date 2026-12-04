<?php
/**
 * DocuNest - Nightly backup (run by the "DocuNest Nightly Backup" scheduled task, or a cron job)
 *
 *   php cron/backup.php            make both backups now
 *
 * 1. docunest-db-YYYYMMDD-HHMMSS.sql.gz  plain dump of the database (structure, data; triggers too
 *    when mysqldump is available). Needs no key: restore it with phpMyAdmin > Import, or
 *    C:\xampp\mysql\bin\mysql -u root docunest_db < file.sql   (after unzipping)
 * 2. docunest-YYYYMMDD-HHMMSS.dnbak       the existing encrypted backup (database + uploaded files).
 *    Restore with: php cron/restore.php <file.dnbak> [base64-key]. The key lives in the
 *    database, so keep a copy of it offline (Admin > Sync).
 *
 * Both are kept in storage/backups/ (newest 14 of each). On Windows they are also copied to an
 * off-XAMPP folder, "Documents\DocuNest Backups" by default (set DOCUNEST_BACKUP_COPY to change
 * it, on any OS), so a reinstall or a replaced mysql\data folder cannot take the backups with it.
 * Every run appends one line to storage/backups/backup.log.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$_SERVER['HTTP_HOST'] = 'localhost';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/schema.php';
require_once __DIR__ . '/../includes/backup.php';

$copyDir = getenv('DOCUNEST_BACKUP_COPY') ?: (stripos(PHP_OS, 'WIN') === 0
    ? ((getenv('USERPROFILE') ?: 'C:\\Users\\Public') . '\\Documents\\DocuNest Backups')
    : null);

$r = runFullBackup($copyDir);
foreach ($r['lines'] as $line) echo $line . PHP_EOL;
exit($r['ok'] ? 0 : 1);
