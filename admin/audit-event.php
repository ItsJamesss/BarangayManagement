<?php
/**
 * DocuNest - Audit endpoint for client-side actions (CSV exports, prints).
 * Called with navigator.sendBeacon from assets/js/app.js.
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';

header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isLoggedIn() || !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    exit;
}
$action = strtoupper($_POST['action'] ?? '');
if (!in_array($action, ['EXPORT', 'PRINT'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false]);
    exit;
}
$page   = mb_substr(strip_tags($_POST['page'] ?? ''), 0, 80);
$detail = mb_substr(strip_tags($_POST['detail'] ?? ''), 0, 200);
logAudit($action, 'Data Access', trim("{$page}: {$detail}", ': '));
echo json_encode(['ok' => true]);
