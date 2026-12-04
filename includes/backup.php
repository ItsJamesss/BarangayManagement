<?php
/**
 * DocuNest - Full backup (plain .sql.gz + encrypted .dnbak)
 * Shared by cron/backup.php, Maintenance > "Back up now" and the automatic
 * daily backup on web hosts, where no Windows scheduled task exists.
 */

require_once __DIR__ . '/sync.php';

const BACKUP_KEEP = 14;

function backupLog(string $line): string {
    $line = date('Y-m-d H:i:s') . '  ' . $line;
    @file_put_contents(backupDir() . 'backup.log', $line . PHP_EOL, FILE_APPEND);
    return $line;
}

/** Keep the newest $keep files matching $pattern. */
function backupPrune(string $pattern, int $keep): void {
    $files = glob($pattern) ?: [];
    rsort($files);
    foreach (array_slice($files, $keep) as $old) @unlink($old);
}

/** mysqldump binary, when this server has one and may run it (XAMPP); null on most web hosts. */
function backupMysqldump(): ?string {
    if (!function_exists('exec') || in_array('exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) return null;
    $bin = getenv('DOCUNEST_MYSQLDUMP') ?: (stripos(PHP_OS, 'WIN') === 0 ? 'C:\\xampp\\mysql\\bin\\mysqldump.exe' : '');
    return $bin !== '' && is_file($bin) ? $bin : null;
}

/** Newest backup time (0 when there are none). */
function backupNewest(): int {
    $files = array_merge(glob(backupDir() . 'sql/docunest-db-*.sql.gz') ?: [], glob(backupDir() . 'docunest-*.dnbak') ?: []);
    return (int)max(array_map('filemtime', $files) ?: [0]);
}

/**
 * Make both backups now. Returns ['ok' => bool, 'lines' => log lines].
 * $copyDir: extra folder to copy the files to (null = none).
 */
function runFullBackup(?string $copyDir = null): array {
    $lines  = [];
    $failed = false;
    $sqlDir = backupDir() . 'sql/';
    if (!is_dir($sqlDir)) mkdir($sqlDir, 0700, true);

    /* ── 1. Plain SQL dump (independent of the app and of the encryption key) ── */
    $sqlFile = $sqlDir . 'docunest-db-' . date('Ymd-His') . '.sql';
    try {
        if ($mysqldump = backupMysqldump()) {
            $cmd = escapeshellarg($mysqldump)
                 . ' --host=' . escapeshellarg(DB_HOST) . ' --user=' . escapeshellarg(DB_USER)
                 . (DB_PASS !== '' ? ' --password=' . escapeshellarg(DB_PASS) : '')
                 . ' --single-transaction --routines --triggers --events --default-character-set=utf8mb4'
                 . ' --result-file=' . escapeshellarg($sqlFile) . ' ' . escapeshellarg(DB_NAME) . ' 2>&1';
            exec($cmd, $out, $code);
            if ($code !== 0) throw new RuntimeException(trim(implode(' ', $out)) . ' (is MySQL running?)');
        } else {
            file_put_contents($sqlFile, dumpDatabaseSql());
        }
        if (!is_file($sqlFile) || filesize($sqlFile) < 200) throw new RuntimeException('dump is empty');
        $in = fopen($sqlFile, 'rb'); $gz = gzopen($sqlFile . '.gz', 'wb6');
        while (!feof($in)) gzwrite($gz, fread($in, 1 << 20));
        fclose($in); gzclose($gz); unlink($sqlFile);
        backupPrune($sqlDir . 'docunest-db-*.sql.gz', BACKUP_KEEP);
        $lines[] = backupLog('ok  sql   ' . basename($sqlFile) . '.gz (' . round(filesize($sqlFile . '.gz') / 1024) . ' KB)');
    } catch (Throwable $e) {
        @unlink($sqlFile);
        $lines[] = backupLog('FAILED sql dump: ' . $e->getMessage());
        $failed = true;
    }

    /* ── 2. Encrypted backup: database + uploaded photos, logos and images ── */
    try {
        $b = createBackup(syncSetting('sync_cloud_url') !== '');   // also uploads off-site when a cloud copy is set up
        $lines[] = backupLog('ok  dnbak ' . $b['name'] . ' (' . round($b['size'] / 1024) . ' KB)' . ($b['uploaded'] ? ', uploaded to cloud' : ''));
    } catch (Throwable $e) {
        $lines[] = backupLog('FAILED dnbak: ' . $e->getMessage());
        $failed = true;
    }

    /* ── 3. Copy both to a folder outside the web folder ── */
    if ($copyDir !== null) {
        if (@is_dir($copyDir) || @mkdir($copyDir, 0700, true)) {
            $copied = 0;
            foreach (array_merge(glob($sqlDir . 'docunest-db-*.sql.gz') ?: [], glob(backupDir() . 'docunest-*.dnbak') ?: []) as $f) {
                $dest = $copyDir . DIRECTORY_SEPARATOR . basename($f);
                if (!is_file($dest) && copy($f, $dest)) $copied++;
            }
            backupPrune($copyDir . DIRECTORY_SEPARATOR . 'docunest-db-*.sql.gz', BACKUP_KEEP);
            backupPrune($copyDir . DIRECTORY_SEPARATOR . 'docunest-2*.dnbak', BACKUP_KEEP);
            $lines[] = backupLog("ok  copy  {$copied} new file(s) to {$copyDir}");
        } else {
            $lines[] = backupLog("FAILED copy: cannot create {$copyDir}");
            $failed = true;
        }
    }

    return ['ok' => !$failed, 'lines' => $lines];
}

/**
 * Daily automatic backup for servers without a scheduled task (web hosts).
 * Called from the background sync tick; runs at most once a day.
 */
function autoBackupIfDue(): void {
    if (stripos(PHP_OS, 'WIN') === 0 || isCloudNode()) return;     // Windows uses the nightly scheduled task
    if (time() - backupNewest() < 86400) return;
    $db = getDB();
    if (!(int)$db->query("SELECT GET_LOCK('docunest_backup', 0)")->fetchColumn()) return;
    try {
        if (time() - backupNewest() >= 86400) runFullBackup();
    } finally {
        $db->query("SELECT RELEASE_LOCK('docunest_backup')");
    }
}
