<?php
/**
 * DocuNest - Start an online (Maya or PayMongo) payment for an approved certificate request.
 * Only the requester can start it: a signed-in resident who owns the request, or
 * someone who looked it up on track-request.php with the matching contact number.
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/resident-auth.php';
require_once __DIR__ . '/includes/paymongo.php';

$ref  = strtoupper(trim($_POST['ref'] ?? ''));
$gateway = ($_POST['gateway'] ?? '') === 'paymongo' ? 'paymongo' : 'maya';
$back = BASE_URL . 'track-request.php?ref=' . urlencode($ref);

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $ref === '') {
    redirect(BASE_URL . 'track-request.php');
}
if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    setFlash('error', 'Security token mismatch. Please try again.');
    redirect($back);
}

$allowed = !empty($_SESSION['verified_refs'][$ref]);
if (!$allowed && isResidentLoggedIn()) {
    ensureResidentAccountSchema();
    $st = getDB()->prepare("SELECT 1 FROM resident_account_requests WHERE account_id = ? AND reference_no = ?");
    $st->execute([$_SESSION['resident_account_id'], $ref]);
    $allowed = (bool)$st->fetchColumn();
}
if (!$allowed) {
    setFlash('warning', 'Please look up your request with your contact number first.');
    redirect(BASE_URL . 'track-request.php');
}

try {
    ensureSchema();
    $st = getDB()->prepare("SELECT * FROM certificate_requests WHERE reference_no = ?");
    $st->execute([$ref]);
    $req = $st->fetch();
    if (!$req) throw new RuntimeException('Request not found.');

    // Paid in another tab or at the hall already?
    if (mayaConfirmPayment($ref)) {
        setFlash('success', 'This request is already paid.');
        redirect($back);
    }

    $_SESSION['verified_refs'][$ref] = true;   // so the return page can show the request
    $url = $gateway === 'paymongo' ? paymongoStartCheckout($req) : mayaStartCheckout($req);
    header('Location: ' . $url);
    exit;
} catch (Throwable $e) {
    setFlash('error', $e->getMessage());
    redirect($back);
}
