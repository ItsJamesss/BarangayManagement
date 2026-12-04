<?php
/**
 * DocuNest - Cloud sync endpoint (runs on the cloud copy, node_role = cloud)
 * Every request and response is an AES-256-GCM envelope using the shared sync key.
 *   ping   connectivity + key check
 *   push   apply replicated changes from the barangay hall
 *   pull   hand online requests (cloud_inbox) to the hall
 *   ack    mark pulled requests as delivered
 *   backup store an encrypted backup file
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/sync.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function reply(array $data, ?string $key): void {
    echo json_encode($key ? ['envelope' => syncEncrypt($data, $key)] : $data);
    exit;
}
function fail(string $msg, int $code): void {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

try {
    ensureSchema();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only.', 405);
    if (!isCloudNode()) fail('This server is not configured as the cloud copy.', 409);
    $key = syncKey();
    if (!$key) fail('Sync key not configured on the cloud copy.', 503);

    $req = json_decode(file_get_contents('php://input'), true);
    if (!is_array($req) || empty($req['envelope'])) fail('Bad request.', 400);
    try {
        $data = syncDecrypt($req['envelope'], $key);
    } catch (RuntimeException $e) {
        fail($e->getMessage(), 401);
    }

    $db = getDB();
    syncSetSetting('sync_last_received', (string)time());
    syncSetSetting('sync_hall_node', (string)($req['envelope']['node'] ?? ''));

    switch ($req['action'] ?? '') {
        case 'ping':
            reply(['ok' => true, 'node' => syncNodeId(), 'time' => time()], $key);

        case 'push':
            $n = syncApply($data['items'] ?? []);
            $db->exec("DELETE FROM sync_outbox");   // the cloud copy never pushes; keep its queue empty
            syncLog('receive', 'ok', $n, "Applied {$n} changes from the hall");
            reply(['ok' => true, 'applied' => $n], $key);

        case 'pull':
            $rows = $db->query("SELECT reference_no, kind, payload FROM cloud_inbox WHERE pulled_at IS NULL ORDER BY id LIMIT 100")->fetchAll();
            reply(['items' => array_map(fn($r) => ['reference_no' => $r['reference_no'], 'kind' => $r['kind'], 'payload' => json_decode($r['payload'], true)], $rows)], $key);

        case 'ack':
            $refs = array_slice(array_filter((array)($data['refs'] ?? []), 'is_string'), 0, 500);
            if ($refs) {
                $db->prepare("UPDATE cloud_inbox SET pulled_at = NOW() WHERE reference_no IN (" . rtrim(str_repeat('?,', count($refs)), ',') . ")")->execute($refs);
            }
            reply(['ok' => true], $key);

        case 'backup':
            $name = basename((string)($data['name'] ?? ''));
            if (!preg_match('/^docunest-\d{8}-\d{6}\.dnbak$/', $name)) fail('Invalid backup name.', 400);
            $dir = backupDir() . 'received/';
            if (!is_dir($dir)) mkdir($dir, 0700, true);
            file_put_contents($dir . $name, base64_decode($data['data'] ?? ''));   // still encrypted at rest
            $files = glob($dir . '*.dnbak'); rsort($files);
            foreach (array_slice($files, 30) as $old) @unlink($old);
            syncLog('backup', 'ok', 1, "Stored off-site backup {$name}");
            reply(['ok' => true], $key);

        default:
            fail('Unknown action.', 400);
    }
} catch (Throwable $e) {
    error_log('Sync endpoint: ' . $e->getMessage());
    fail('Server error: ' . $e->getMessage(), 500);
}
