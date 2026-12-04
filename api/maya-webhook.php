<?php
/**
 * DocuNest - Maya webhook (PAYMENT_SUCCESS / CHECKOUT_SUCCESS).
 * Register https://<your-domain>/api/maya-webhook.php (add the folder name if installed in a subfolder) in the
 * Maya Manager. The body is only used to find the reference number; the payment
 * is re-checked with Maya's API before anything is updated.
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/maya.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true) ?: [];
$ref  = strtoupper(trim((string)($body['requestReferenceNumber'] ?? '')));

if (!preg_match('/^CR-\d{4}-[0-9A-F]{6}$/', $ref)) {
    // Not one of ours; acknowledge so Maya does not keep retrying
    echo json_encode(['ok' => true]);
    exit;
}

try {
    $paid = mayaConfirmPayment($ref);
    echo json_encode(['ok' => true, 'paid' => $paid]);
} catch (Throwable $e) {
    error_log('Maya webhook error: ' . $e->getMessage());
    http_response_code(500);   // Maya retries later
    echo json_encode(['ok' => false]);
}
