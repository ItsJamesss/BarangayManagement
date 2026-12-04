<?php
/**
 * DocuNest - Live status (JSON)
 * Polled every ~20 seconds by assets/js/live.js to keep counts, badges and the
 * activity feed current without reloading the page.
 *
 * Privacy and session rules:
 *  - Only returns numbers/rows the signed-in role is allowed to see (RBAC).
 *  - Honours the inactivity timeout but never extends it: polling is not
 *    "activity", so an idle open tab still signs out after SESSION_TIMEOUT.
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$expired = isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > SESSION_TIMEOUT;
if (!isLoggedIn() || $expired) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'reason' => 'signed_out']);
    exit;
}
session_write_close();                          // read-only: don't block the user's other requests

$out = ['ok' => true, 'now' => date('c'), 'counts' => []];
try {
    $db = getDB();
    $one = fn(string $sql) => (int)$db->query($sql)->fetchColumn();

    if (can('residents.view')) {
        $out['counts']['pendingResidents'] = $one("SELECT COUNT(*) FROM residents WHERE status='pending'");
    }
    if (can('certificates.process')) {
        $out['counts']['pendingCerts'] = $one("SELECT COUNT(*) FROM certificate_requests WHERE status='pending'");
    }
    if (can('aid.distribute')) {
        $out['counts']['openAid'] = $one("SELECT COUNT(*) FROM aid_events WHERE status='open'");
    }
    if (can('dashboard.view')) {
        $out['counts']['residents']  = $one("SELECT COUNT(*) FROM residents WHERE status='active'");
        $out['counts']['households'] = $one("SELECT COUNT(*) FROM households WHERE status='active'");
        $out['counts']['newThisMonth'] = $one("SELECT COUNT(*) FROM residents WHERE created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')");
    }
    if (can('audit.view')) {
        $rows = $db->query("SELECT id, user_name, action, module, description, created_at FROM audit_logs ORDER BY created_at DESC, id DESC LIMIT 6")->fetchAll();
        $out['activity'] = array_map(fn($r) => [
            'id'     => (int)$r['id'],
            'user'   => $r['user_name'] ?? 'System',
            'action' => strtoupper((string)$r['action']),
            'module' => (string)$r['module'],
            'detail' => truncate((string)$r['description'], 90),
            'at'     => date('c', strtotime($r['created_at'])),
        ], $rows);
    }
} catch (Exception $e) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'reason' => 'unavailable']);
    exit;
}

echo json_encode($out);
