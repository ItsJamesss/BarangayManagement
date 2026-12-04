<?php
/**
 * DocuNest - Maya (PayMaya) online payment for certificate requests
 *
 * Flow: an approved request with a fee -> mayaStartCheckout() sends the resident to
 * Maya's hosted checkout -> Maya redirects back to payment-return.php (and, when the
 * site is reachable from the internet, also calls api/maya-webhook.php) ->
 * mayaConfirmPayment() asks Maya's API with the secret key whether the payment
 * really succeeded before marking the request as paid. Redirect parameters and
 * webhook bodies are never trusted on their own.
 *
 * DEMONSTRATION ONLY: mayaIsDemo() is always true, so no Maya API is called and no
 * real money moves. The resident is sent to a local look-alike checkout
 * (maya-demo-checkout.php) instead. The real API code below is kept but unused.
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/certificates.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/schema.php';

function mayaEnabled(): bool {
    if (getSetting('maya_enabled') !== '1') return false;
    if (mayaIsDemo()) return true;
    return getSetting('maya_public_key') !== ''
        && getSetting('maya_secret_key') !== '';
}

/** Online payment is for demonstration only: simulated checkout, never a real transaction. */
function mayaIsDemo(): bool {
    return true;
}

function mayaIsSandbox(): bool {
    return getSetting('maya_env', 'sandbox') !== 'production';
}

function mayaBaseUrl(): string {
    return mayaIsSandbox() ? 'https://pg-sandbox.paymaya.com' : 'https://pg.maya.ph';
}

/** Can this request be paid online right now? */
function mayaCanPay(array $req): bool {
    return mayaEnabled() && ($req['status'] ?? '') === 'approved' && (float)($req['fee'] ?? 0) > 0;
}

/**
 * Call the Maya API. $keyType is 'public' (create checkout) or 'secret' (read payments).
 * Returns [httpCode, decodedBody]. Throws on network errors.
 */
function mayaRequest(string $method, string $path, string $keyType, ?array $body = null): array {
    $key = getSetting($keyType === 'secret' ? 'maya_secret_key' : 'maya_public_key');
    $ch  = curl_init(mayaBaseUrl() . $path);
    $headers = ['Accept: application/json', 'Authorization: Basic ' . base64_encode($key . ':')];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $raw  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException('Could not reach Maya: ' . $err);
    }
    return [$code, json_decode($raw, true) ?? []];
}

/**
 * Create a Maya checkout for an approved request and return the URL to send the payer to.
 */
function mayaStartCheckout(array $req): string {
    if (!mayaCanPay($req)) {
        throw new RuntimeException('This request cannot be paid online.');
    }
    $type   = certificateType($req['cert_type']);
    $fee    = round((float)$req['fee'], 2);
    $ref    = $req['reference_no'];

    if (mayaIsDemo()) {
        $checkoutId = 'DEMO-' . strtoupper(bin2hex(random_bytes(6)));
        getDB()->prepare("UPDATE certificate_requests SET payment_checkout_id = ? WHERE id = ?")
               ->execute([$checkoutId, $req['id']]);
        return BASE_URL . 'maya-demo-checkout.php?ref=' . urlencode($ref);
    }

    $return = BASE_URL . 'payment-return.php?ref=' . urlencode($ref) . '&result=';

    $contact = ['phone' => $req['contact_number']];
    if (!empty($req['email'])) $contact['email'] = $req['email'];

    [$code, $res] = mayaRequest('POST', '/checkout/v1/checkouts', 'public', [
        'totalAmount' => ['value' => $fee, 'currency' => 'PHP'],
        'buyer'       => [
            'firstName' => $req['first_name'],
            'lastName'  => $req['last_name'],
            'contact'   => $contact,
        ],
        'items' => [[
            'name'        => $type['name'] ?? 'Barangay certificate',
            'quantity'    => 1,
            'code'        => $req['cert_type'],
            'description' => 'Request ' . $ref,
            'amount'      => ['value' => $fee],
            'totalAmount' => ['value' => $fee],
        ]],
        'redirectUrl' => [
            'success' => $return . 'success',
            'failure' => $return . 'failure',
            'cancel'  => $return . 'cancel',
        ],
        'requestReferenceNumber' => $ref,
        'metadata' => ['certificate_request_id' => (int)$req['id']],
    ]);

    if ($code >= 300 || empty($res['checkoutId']) || empty($res['redirectUrl'])) {
        error_log('Maya checkout failed (' . $code . '): ' . json_encode($res));
        throw new RuntimeException('Maya did not accept the payment request. Please try again later.');
    }

    getDB()->prepare("UPDATE certificate_requests SET payment_checkout_id = ? WHERE id = ?")
           ->execute([$res['checkoutId'], $req['id']]);

    return $res['redirectUrl'];
}

/**
 * Ask Maya whether the request has been paid and, if so, mark it paid.
 * Safe to call any number of times. Returns true when the request is (now) paid.
 */
function mayaConfirmPayment(string $referenceNo): bool {
    ensureSchema();
    $db = getDB();
    $st = $db->prepare("SELECT * FROM certificate_requests WHERE reference_no = ?");
    $st->execute([$referenceNo]);
    $req = $st->fetch();
    if (!$req) return false;
    if (in_array($req['status'], ['paid', 'released'], true)) return true;
    if ($req['status'] !== 'approved' || !mayaEnabled()) return false;
    if (mayaIsDemo()) return false;   // demo payments are recorded by maya-demo-checkout.php

    [$code, $res] = mayaRequest('GET', '/payments/v1/payment-rrns/' . rawurlencode($referenceNo), 'secret');
    if ($code >= 300) {
        if ($code !== 404) error_log('Maya payment lookup failed (' . $code . '): ' . json_encode($res));
        return false;
    }

    $fee = round((float)$req['fee'], 2);
    foreach ((isset($res[0]) ? $res : [$res]) as $p) {
        if (!is_array($p) || (($p['status'] ?? '') !== 'PAYMENT_SUCCESS' && ($p['isPaid'] ?? false) !== true)) continue;
        $amount   = (float)($p['amount'] ?? ($p['totalAmount']['value'] ?? 0));
        $currency = $p['currency'] ?? ($p['totalAmount']['currency'] ?? 'PHP');
        if ($currency !== 'PHP' || $amount + 0.001 < $fee) continue;

        mayaMarkPaid($req, $amount, (string)($p['receiptNumber'] ?? $p['id'] ?? ''), (string)($p['id'] ?? ''));
        return true;
    }
    return false;
}

/** Mark an approved request as paid online. Returns true if this call changed it. */
function mayaMarkPaid(array $req, float $amount, string $receipt, string $txnId): bool {
    $upd = getDB()->prepare(
        "UPDATE certificate_requests
         SET status = 'paid', amount_paid = ?, or_number = ?, payment_method = 'maya', payment_txn_ref = ?,
             paid_at = NOW(), issue_date = COALESCE(issue_date, CURDATE())
         WHERE id = ? AND status = 'approved'"
    );
    $upd->execute([$amount, mb_substr('MAYA-' . $receipt, 0, 50), mb_substr($txnId, 0, 64), $req['id']]);
    if ($upd->rowCount() === 0) return false;
    $demo = mayaIsDemo() ? ' [DEMO, no real money]' : '';
    logAudit('UPDATE', 'Certificates', "Online payment received via Maya for {$req['reference_no']} (" . formatCurrency($amount) . "){$demo}", (int)$req['id']);
    require_once __DIR__ . '/notifications.php';
    notifyCertificateRequest((int)$req['id'], 'ready');   // failures go to storage/logs/mail.log
    return true;
}
