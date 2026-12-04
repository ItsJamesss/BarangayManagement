<?php
/**
 * DocuNest - Offline-first synchronization (LAN primary + cloud mirror)
 *
 *  Barangay hall server (node_role = hall)          Cloud copy (node_role = cloud)
 *  ─────────────────────────────────────────        ───────────────────────────────
 *  Works fully on the LAN, no internet needed.      Read-only mirror for remote access
 *  Triggers queue every change in sync_outbox.      and off-site backup.
 *  When online:  PUSH outbox ──(AES-256-GCM)──▶     api/sync.php applies the changes.
 *                PULL ◀── online requests ───────   Public requests submitted to the
 *                                                   cloud wait in cloud_inbox.
 *                BACKUP (encrypted .dnbak) ───────▶ stored in storage/backups/received.
 *
 * Nothing is removed from the outbox until the cloud confirms it was applied,
 * so an outage (e.g. during a typhoon) never loses data; it just waits.
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/schema.php';

const SYNC_PROTOCOL = 1;

/** Settings that describe this node and must never be replicated. */
function syncLocalOnlySetting(string $key): bool {
    return in_array($key, ['node_role', 'schema_version', 'node_id'], true) || str_starts_with($key, 'sync_');
}

function syncSetting(string $key, string $default = ''): string {
    // Read fresh (not the per-request cache) — the sync job updates these as it runs.
    $st = getDB()->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false || $v === null ? $default : (string)$v;
}

function syncSetSetting(string $key, string $value): void {
    // Node bookkeeping is never replicated, so keep it out of the change queue.
    $db = getDB();
    $db->exec("SET @sync_applying = 1");
    try {
        $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
           ->execute([$key, $value]);
    } finally {
        $db->exec("SET @sync_applying = NULL");
    }
}

function syncNodeId(): string {
    $id = syncSetting('node_id');
    if ($id === '') { $id = 'node-' . bin2hex(random_bytes(4)); syncSetSetting('node_id', $id); }
    return $id;
}

function syncKey(): ?string {
    $k = base64_decode(syncSetting('sync_key'), true);
    return ($k !== false && strlen($k) === 32) ? $k : null;
}

function syncGenerateKey(): string {
    return base64_encode(random_bytes(32));
}

/* ── Crypto envelope: AES-256-GCM, timestamp bound as AAD ─── */

function syncEncrypt(array $data, string $key): array {
    $iv  = random_bytes(12);
    $ts  = time();
    $node = syncNodeId();
    $aad = SYNC_PROTOCOL . '|' . $node . '|' . $ts;
    $ct  = openssl_encrypt(gzcompress(json_encode($data, JSON_UNESCAPED_UNICODE), 6), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
    return ['v' => SYNC_PROTOCOL, 'node' => $node, 'ts' => $ts, 'iv' => base64_encode($iv), 'tag' => base64_encode($tag), 'ct' => base64_encode($ct)];
}

/** Decrypt and authenticate an envelope; rejects stale or replayed messages. */
function syncDecrypt(array $env, string $key, bool $checkReplay = true): array {
    if (($env['v'] ?? 0) !== SYNC_PROTOCOL) throw new RuntimeException('Unsupported sync protocol.');
    if (abs(time() - (int)($env['ts'] ?? 0)) > 900) throw new RuntimeException('Message expired (check both servers\' clocks).');
    $aad = SYNC_PROTOCOL . '|' . ($env['node'] ?? '') . '|' . (int)$env['ts'];
    $pt = openssl_decrypt(base64_decode($env['ct'] ?? ''), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
                          base64_decode($env['iv'] ?? ''), base64_decode($env['tag'] ?? ''), $aad);
    if ($pt === false) throw new RuntimeException('Authentication failed: wrong sync key or tampered message.');
    if ($checkReplay) syncRememberNonce($env['iv']);
    $data = json_decode(gzuncompress($pt), true);
    if (!is_array($data)) throw new RuntimeException('Malformed payload.');
    return $data;
}

/** Keep recent IVs to refuse replayed messages within the 15-minute window. */
function syncRememberNonce(string $iv): void {
    $f = __DIR__ . '/../storage/sync_nonces.json';
    $list = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    $now = time();
    $list = array_filter($list, fn($t) => $t > $now - 1000);
    if (isset($list[$iv])) throw new RuntimeException('Replayed message rejected.');
    $list[$iv] = $now;
    @file_put_contents($f, json_encode($list), LOCK_EX);
}

/* ── HTTP to the cloud ────────────────────────────────────── */

function syncEndpoint(): string {
    return rtrim(syncSetting('sync_cloud_url'), '/') . '/api/sync.php';
}

/** POST an encrypted request; returns the decrypted response. */
function syncCall(string $action, array $data = [], int $timeout = 60): array {
    $key = syncKey();
    if (!$key || syncSetting('sync_cloud_url') === '') throw new RuntimeException('Cloud sync is not configured.');
    $body = json_encode(['action' => $action, 'envelope' => syncEncrypt($data, $key)]);
    $ch = curl_init(syncEndpoint());
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => $timeout,
    ]);
    $res  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($res === false) throw new SyncOfflineException('Cloud unreachable: ' . $err);
    $json = json_decode($res, true);
    if (!is_array($json)) throw new RuntimeException("Unexpected response from cloud (HTTP {$code}).");
    if (!empty($json['error'])) throw new RuntimeException('Cloud: ' . $json['error']);
    return syncDecrypt($json['envelope'] ?? [], $key, false);
}

class SyncOfflineException extends RuntimeException {}

function syncLog(string $kind, string $status, int $items = 0, string $message = ''): void {
    getDB()->prepare("INSERT INTO sync_log (kind, status, items, message) VALUES (?,?,?,?)")
           ->execute([$kind, $status, $items, mb_substr($message, 0, 500)]);
}

/* ── Hall side: push, pull, backup ────────────────────────── */

/** Queue every existing row (first sync or full re-sync). */
function syncQueueFull(): int {
    $db = getDB();
    $n = 0;
    foreach (syncedTables() as $t) {
        $n += $db->exec("INSERT INTO sync_outbox (tbl, pk, op) SELECT '$t', id, 'U' FROM `$t`");
    }
    syncSetSetting('sync_full_queued_at', date('c'));
    return $n;
}

function syncPush(): int {
    $db = getDB();
    $rows = $db->query("SELECT id, tbl, pk, op FROM sync_outbox ORDER BY id LIMIT 2000")->fetchAll();
    if (!$rows) return 0;
    $maxId = (int)end($rows)['id'];

    $latest = [];                                    // collapse to the last op per row
    foreach ($rows as $r) $latest[$r['tbl'] . ':' . $r['pk']] = $r;

    $items = [];
    foreach ($latest as $r) {
        if (!in_array($r['tbl'], syncedTables(), true)) continue;
        $st = $db->prepare("SELECT * FROM `{$r['tbl']}` WHERE id = ?");
        $st->execute([$r['pk']]);
        $row = $st->fetch();
        if ($r['tbl'] === 'settings' && $row && syncLocalOnlySetting($row['setting_key'])) continue;
        $items[] = $row ? ['t' => $r['tbl'], 'op' => 'U', 'row' => $row] : ['t' => $r['tbl'], 'op' => 'D', 'id' => (int)$r['pk']];
    }

    $applied = 0;
    foreach (array_chunk($items, 250) as $chunk) {
        $res = syncCall('push', ['items' => $chunk]);
        $applied += (int)($res['applied'] ?? 0);
    }
    $db->prepare("DELETE FROM sync_outbox WHERE id <= ?")->execute([$maxId]);
    return $applied;
}

/** Bring down requests residents submitted on the cloud portal. */
function syncPull(): int {
    $res = syncCall('pull');
    $db = getDB();
    $done = [];
    foreach ($res['items'] ?? [] as $it) {
        $p = $it['payload'];
        if ($it['kind'] === 'certificate') {
            $st = $db->prepare("SELECT 1 FROM certificate_requests WHERE reference_no = ?");
            $st->execute([$it['reference_no']]);
            if (!$st->fetchColumn()) {
                $cols = ['reference_no','cert_type','first_name','middle_name','last_name','suffix','sex','date_of_birth','civil_status',
                         'purok_id','sitio','contact_number','email','purpose','details','fee','status','created_at'];
                $vals = array_map(fn($c) => $p[$c] ?? null, $cols);
                $db->prepare("INSERT INTO certificate_requests (" . implode(',', $cols) . ") VALUES (" . rtrim(str_repeat('?,', count($cols)), ',') . ")")
                   ->execute($vals);
            }
        } elseif ($it['kind'] === 'registration') {
            // Already on record (e.g. registered at the hall meanwhile, or submitted twice online): skip it
            if ($dup = findExistingResident($p)) {
                syncLog('pull', 'skipped', 1, "Duplicate registration {$it['reference_no']} matches {$dup['resident_no']}");
                $done[] = $it['reference_no'];
                continue;
            }
            $p['resident_no'] = generateResidentNo();
            // Proof of identity travels inside the payload; write it to private storage here
            require_once __DIR__ . '/resident-id.php';
            $p['id_file']      = residentIdUnpack($p['id_file_data'] ?? null);
            $p['id_file_back'] = residentIdUnpack($p['id_file_back_data'] ?? null);
            if ($p['id_file']) $p['id_uploaded_at'] = $p['created_at'] ?? date('Y-m-d H:i:s');
            unset($p['id_file_data'], $p['id_file_back_data']);
            $cols = array_values(array_intersect(array_keys($p), ['resident_no','first_name','middle_name','last_name','suffix','date_of_birth','place_of_birth',
                'gender','civil_status','nationality','religion','contact_number','email','address','purok_id','employment_status','occupation',
                'monthly_income','educational_attainment','voter_status','is_pwd','is_senior','is_4ps','is_solo_parent',
                'id_type','id_number','id_file','id_file_back','id_uploaded_at','status','created_at']));
            try {
                $db->prepare("INSERT INTO residents (" . implode(',', $cols) . ") VALUES (" . rtrim(str_repeat('?,', count($cols)), ',') . ")")
                   ->execute(array_map(fn($c) => $p[$c], $cols));
            } finally {
                sequenceUnlock('resident_no');      // the rest of the sync (e.g. backup) can take minutes
            }
        }
        $done[] = $it['reference_no'];
    }
    if ($done) syncCall('ack', ['refs' => $done]);
    return count($done);
}

/**
 * Run push + pull (and backup if due). Safe to call often: uses a DB lock
 * so only one sync runs at a time across web requests and the scheduled task.
 */
function runSync(bool $force = false): array {
    $db = getDB();
    ensureSchema();
    if (isCloudNode()) return ['status' => 'skipped', 'message' => 'This is the cloud copy.'];
    if (syncSetting('sync_enabled') !== '1' && !$force) return ['status' => 'disabled', 'message' => 'Sync is turned off.'];

    $interval = max(1, (int)syncSetting('sync_interval_min', '5')) * 60;
    if (!$force && time() - (int)syncSetting('sync_last_attempt', '0') < $interval) return ['status' => 'waiting', 'message' => 'Not due yet.'];
    if (!(int)$db->query("SELECT GET_LOCK('docunest_sync', 0)")->fetchColumn()) return ['status' => 'busy', 'message' => 'Another sync is running.'];

    syncSetSetting('sync_last_attempt', (string)time());
    $result = ['status' => 'ok', 'pushed' => 0, 'pulled' => 0, 'backup' => null, 'message' => ''];
    try {
        if (syncSetting('sync_full_queued_at') === '') syncQueueFull();
        $result['pushed'] = syncPush();
        $result['pulled'] = syncPull();
        syncSetSetting('sync_last_success', (string)time());
        syncSetSetting('sync_last_error', '');
        syncLog('sync', 'ok', $result['pushed'] + $result['pulled'], "Pushed {$result['pushed']}, pulled {$result['pulled']}");

        $every = max(1, (int)syncSetting('sync_backup_hours', '24')) * 3600;
        if (time() - (int)syncSetting('sync_last_backup', '0') >= $every) {
            $result['backup'] = createBackup(true);
        }
    } catch (SyncOfflineException $e) {
        $result = ['status' => 'offline', 'message' => $e->getMessage()];
        syncSetSetting('sync_last_error', 'Offline: ' . $e->getMessage());
        syncLog('sync', 'offline', 0, $e->getMessage());
    } catch (Throwable $e) {
        $result = ['status' => 'error', 'message' => $e->getMessage()];
        syncSetSetting('sync_last_error', $e->getMessage());
        syncLog('sync', 'error', 0, $e->getMessage());
    } finally {
        $db->query("SELECT RELEASE_LOCK('docunest_sync')");
    }
    return $result;
}

/* ── Encrypted backups (database + uploaded files) ────────── */

function backupDir(): string {
    $d = __DIR__ . '/../storage/backups/';
    if (!is_dir($d)) mkdir($d, 0700, true);
    return $d;
}

/** Plain SQL dump of every table (structure + data). */
function dumpDatabaseSql(): string {
    $db = getDB();
    $out = "-- DocuNest backup " . date('c') . " (node " . syncNodeId() . ")\nSET FOREIGN_KEY_CHECKS=0;\nSET NAMES utf8mb4;\n\n";
    foreach ($db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as [$t]) {
        $create = $db->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
        $out .= "DROP TABLE IF EXISTS `$t`;\n$create;\n";
        $st = $db->query("SELECT * FROM `$t`");
        $batch = [];
        while ($row = $st->fetch(PDO::FETCH_NUM)) {
            $batch[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $db->quote((string)$v), $row)) . ')';
            if (count($batch) >= 200) { $out .= "INSERT INTO `$t` VALUES " . implode(",\n", $batch) . ";\n"; $batch = []; }
        }
        if ($batch) $out .= "INSERT INTO `$t` VALUES " . implode(",\n", $batch) . ";\n";
        $out .= "\n";
    }
    return $out . "SET FOREIGN_KEY_CHECKS=1;\n";
}

/**
 * Create an encrypted backup (.dnbak = AES-256-GCM over a ZIP of db.sql + uploads).
 * Keeps the newest 14 locally and uploads to the cloud when $upload is true.
 */
function createBackup(bool $upload = false): array {
    $key = syncKey();
    if (!$key) { syncSetSetting('sync_key', syncGenerateKey()); $key = syncKey(); }

    $tmp = tempnam(sys_get_temp_dir(), 'dnb');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    $zip->addFromString('db.sql', dumpDatabaseSql());
    $zip->addFromString('manifest.json', json_encode(['created' => date('c'), 'node' => syncNodeId(), 'app' => APP_VERSION, 'schema' => SCHEMA_VERSION]));
    $uploads = realpath(__DIR__ . '/../assets/uploads');
    if ($uploads) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploads, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) $zip->addFile($f->getPathname(), 'uploads/' . str_replace('\\', '/', substr($f->getPathname(), strlen($uploads) + 1)));
        }
    }
    $zip->close();
    $plain = file_get_contents($tmp);
    unlink($tmp);

    $iv = random_bytes(12);
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'DNBAK1');
    $name = 'docunest-' . date('Ymd-His') . '.dnbak';
    file_put_contents(backupDir() . $name, 'DNBAK1' . $iv . $tag . $ct);

    $files = glob(backupDir() . '*.dnbak');
    rsort($files);
    foreach (array_slice($files, 14) as $old) @unlink($old);

    $uploaded = false;
    if ($upload && syncSetting('sync_cloud_url') !== '') {
        try {
            syncCall('backup', ['name' => $name, 'data' => base64_encode(file_get_contents(backupDir() . $name))], 180);
            $uploaded = true;
        } catch (Throwable $e) {
            syncLog('backup', 'error', 0, 'Upload failed: ' . $e->getMessage());
        }
    }
    syncSetSetting('sync_last_backup', (string)time());
    syncLog('backup', 'ok', 1, $name . ' (' . round(strlen($ct) / 1024) . ' KB)' . ($uploaded ? ', uploaded to cloud' : ', kept locally'));
    return ['name' => $name, 'size' => strlen($ct), 'uploaded' => $uploaded];
}

/** Decrypt a .dnbak file to a ZIP (used by the restore tool). */
function decryptBackup(string $file, string $key): string {
    $raw = file_get_contents($file);
    if (substr($raw, 0, 6) !== 'DNBAK1') throw new RuntimeException('Not a DocuNest backup file.');
    $plain = openssl_decrypt(substr($raw, 34), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 6, 12), substr($raw, 18, 16), 'DNBAK1');
    if ($plain === false) throw new RuntimeException('Wrong key or corrupted backup.');
    return $plain;
}

/* ── Cloud side: apply pushed changes ─────────────────────── */

function syncApply(array $items): int {
    $db = getDB();
    static $cols = [];
    $db->exec("SET @sync_applying = 1");
    $db->exec("SET FOREIGN_KEY_CHECKS = 0");
    $db->beginTransaction();
    try {
        $n = 0;
        foreach ($items as $it) {
            $t = $it['t'] ?? '';
            if (!in_array($t, syncedTables(), true)) continue;
            if (!isset($cols[$t])) $cols[$t] = array_column($db->query("SHOW COLUMNS FROM `$t`")->fetchAll(), 'Field');

            if (($it['op'] ?? '') === 'D') {
                if ($t !== 'settings') $db->prepare("DELETE FROM `$t` WHERE id = ?")->execute([(int)$it['id']]);
                $n++;
                continue;
            }
            $row = array_intersect_key($it['row'] ?? [], array_flip($cols[$t]));
            if ($t === 'settings') {
                if (syncLocalOnlySetting($row['setting_key'] ?? '')) continue;
                $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
                   ->execute([$row['setting_key'], $row['setting_value']]);
                $n++;
                continue;
            }
            if (!$row) continue;
            $names = array_keys($row);
            $sql = "INSERT INTO `$t` (`" . implode('`,`', $names) . "`) VALUES (" . rtrim(str_repeat('?,', count($names)), ',') . ")"
                 . " ON DUPLICATE KEY UPDATE " . implode(',', array_map(fn($c) => "`$c`=VALUES(`$c`)", $names));
            $db->prepare($sql)->execute(array_values($row));
            $n++;
        }
        $db->commit();
        return $n;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    } finally {
        $db->exec("SET FOREIGN_KEY_CHECKS = 1");
        $db->exec("SET @sync_applying = NULL");
    }
}

/**
 * Human-readable sync status for the topbar pill and the Sync page.
 * $countWhenOff = false skips counting the outbox while sync is off (the topbar pill
 * does not show it, and the outbox only grows until sync is turned on).
 */
function syncStatus(bool $countWhenOff = true): array {
    $db = getDB();
    if (isCloudNode()) {
        $last = (int)syncSetting('sync_last_received', '0');
        return ['role' => 'cloud', 'state' => $last && time() - $last < 3600 ? 'ok' : 'stale', 'last' => $last, 'pending' => 0,
                'label' => 'Cloud copy' . ($last ? ' · updated ' . syncAgo($last) : ' · waiting for hall')];
    }
    $enabled = syncSetting('sync_enabled') === '1';
    if (!$enabled && !$countWhenOff) return ['role' => 'hall', 'state' => 'off', 'pending' => null, 'last' => (int)syncSetting('sync_last_success', '0'), 'label' => 'LAN server · cloud sync off'];
    $pending = (int)$db->query("SELECT COUNT(DISTINCT o.tbl, o.pk) FROM sync_outbox o
                                LEFT JOIN settings st ON o.tbl = 'settings' AND st.id = o.pk
                                WHERE o.tbl <> 'settings' OR (st.setting_key NOT LIKE 'sync\_%' AND st.setting_key NOT IN ('node_role','node_id','schema_version'))")->fetchColumn();
    $last = (int)syncSetting('sync_last_success', '0');
    $err  = syncSetting('sync_last_error');
    if (!$enabled) return ['role' => 'hall', 'state' => 'off', 'pending' => $pending, 'last' => $last, 'label' => 'LAN server · cloud sync off'];
    $state = $err === '' ? 'ok' : (str_starts_with($err, 'Offline') ? 'offline' : 'error');
    $label = match ($state) {
        'ok'      => 'Synced ' . ($last ? syncAgo($last) : '—') . ($pending ? " · {$pending} pending" : ''),
        'offline' => "Offline · {$pending} pending",
        default   => 'Sync error · ' . $pending . ' pending',
    };
    return ['role' => 'hall', 'state' => $state, 'pending' => $pending, 'last' => $last, 'label' => $label, 'error' => $err];
}

function syncAgo(int $ts): string {
    $d = time() - $ts;
    if ($d < 60) return 'just now';
    if ($d < 3600) return floor($d / 60) . 'm ago';
    if ($d < 86400) return floor($d / 3600) . 'h ago';
    return floor($d / 86400) . 'd ago';
}
