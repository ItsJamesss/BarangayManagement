<?php
/**
 * DocuNest - Maya / PayMongo redirect the payer here after checkout.
 * The ?result= value only picks the message; the payment itself is confirmed
 * from the request's status (and, for Maya, its API) before it is reported as paid.
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/paymongo.php';
require_once __DIR__ . '/includes/resident-auth.php';

$ref    = strtoupper(trim($_GET['ref'] ?? ''));
$result = $_GET['result'] ?? '';
// signed-in residents go back to their dashboard; guests to the tracking page
$back   = isResidentLoggedIn()
    ? BASE_URL . 'resident/dashboard.php'
    : BASE_URL . 'track-request.php?ref=' . urlencode($ref);

if ($ref === '') redirect(isResidentLoggedIn() ? $back : BASE_URL . 'track-request.php');

try {
    $paid = mayaConfirmPayment($ref);
} catch (Throwable $e) {
    error_log('Maya confirm error: ' . $e->getMessage());
    $paid = false;
}

if ($paid) {
    setFlash('success', "Payment received for {$ref}. Thank you! Your certificate is being prepared — claim it at the barangay hall with a valid ID.");
} elseif ($result === 'success') {
    // the gateway can take a moment to settle; the webhook or the next visit will confirm it
    setFlash('warning', 'Your payment is still being confirmed. Please refresh this page in a minute.');
} elseif ($result === 'cancel') {
    setFlash('warning', 'Payment was cancelled. You can try again or pay at the barangay hall.');
} else {
    setFlash('error', 'The payment did not go through. You can try again or pay at the barangay hall.');
}
redirect($back);
