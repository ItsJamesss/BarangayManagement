<?php
/**
 * DocuNest - Session Keep-Alive Ping
 * Called via AJAX to refresh session when user confirms "Stay Logged In"
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['status' => 'expired']);
    exit;
}

// Refresh activity timestamp
$_SESSION['last_activity'] = time();
echo json_encode(['status' => 'ok', 'time' => time()]);
