<?php
/**
 * DocuNest - PayMongo online payment for certificate requests
 *
 * Works alongside Maya (includes/maya.php): an approved request with a fee can be
 * paid with either gateway that is switched on in Settings.
 *
 * DEMONSTRATION ONLY: no PayMongo API is called and no real money moves. pay.php
 * sends the resident to a local look-alike checkout (paymongo-demo-checkout.php),
 * which marks the request paid with a PAYMONGO-DEMO-… receipt.
 */

require_once __DIR__ . '/maya.php';

function paymongoEnabled(): bool {
    // on by default (demo only); saving Settings stores '0' when switched off
    return getSetting('paymongo_enabled', '1') === '1';
}

/** Can this request be paid through PayMongo right now? */
function paymongoCanPay(array $req): bool {
    return paymongoEnabled() && ($req['status'] ?? '') === 'approved' && (float)($req['fee'] ?? 0) > 0;
}

/** Start a (simulated) PayMongo checkout session and return the URL to send the payer to. */
function paymongoStartCheckout(array $req): string {
    if (!paymongoCanPay($req)) {
        throw new RuntimeException('This request cannot be paid with PayMongo.');
    }
    // PayMongo checkout session ids look like cs_xxxxxxxxxxxxxxxxxxxxxxxx
    $checkoutId = 'cs_demo_' . bin2hex(random_bytes(10));
    getDB()->prepare("UPDATE certificate_requests SET payment_checkout_id = ? WHERE id = ?")
           ->execute([$checkoutId, $req['id']]);
    return BASE_URL . 'paymongo-demo-checkout.php?ref=' . urlencode($req['reference_no']);
}

/** Mark an approved request as paid through PayMongo. Returns true if this call changed it. */
function paymongoMarkPaid(array $req, float $amount, string $receipt, string $txnId, string $channel): bool {
    $upd = getDB()->prepare(
        "UPDATE certificate_requests
         SET status = 'paid', amount_paid = ?, or_number = ?, payment_method = 'paymongo', payment_txn_ref = ?,
             paid_at = NOW(), issue_date = COALESCE(issue_date, CURDATE())
         WHERE id = ? AND status = 'approved'"
    );
    $upd->execute([$amount, mb_substr('PAYMONGO-' . $receipt, 0, 50), mb_substr($txnId, 0, 64), $req['id']]);
    if ($upd->rowCount() === 0) return false;
    logAudit('UPDATE', 'Certificates', "Online payment received via PayMongo ({$channel}) for {$req['reference_no']} (" . formatCurrency($amount) . ") [DEMO, no real money]", (int)$req['id']);
    require_once __DIR__ . '/notifications.php';
    notifyCertificateRequest((int)$req['id'], 'ready');   // failures go to storage/logs/mail.log
    return true;
}

/** Is any online payment gateway switched on? */
function onlinePaymentEnabled(): bool {
    return mayaEnabled() || paymongoEnabled();
}

/** Human label for an online payment_method value, or '' for hall (cash) payments. */
function onlinePaymentLabel(?string $method): string {
    return ['maya' => 'Maya', 'paymongo' => 'PayMongo'][$method ?? ''] ?? '';
}
