<?php
/**
 * DocuNest - Simulated PayMongo checkout (demonstration only).
 * Looks like PayMongo's hosted checkout so the online-payment flow can be shown
 * without a PayMongo account or a real transaction. Paying here marks the request
 * as paid with a PAYMONGO-DEMO receipt number.
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/certificates.php';
require_once __DIR__ . '/includes/paymongo.php';

$ref    = strtoupper(trim($_REQUEST['ref'] ?? ''));
$return = BASE_URL . 'payment-return.php?ref=' . urlencode($ref) . '&result=';

if (!paymongoEnabled() || $ref === '') {
    redirect(BASE_URL . 'track-request.php');
}
// pay.php sets this once it has checked the payer owns the request
if (empty($_SESSION['verified_refs'][$ref])) {
    setFlash('warning', 'Please look up your request with your contact number first.');
    redirect(BASE_URL . 'track-request.php');
}

ensureSchema();
$st = getDB()->prepare("SELECT * FROM certificate_requests WHERE reference_no = ?");
$st->execute([$ref]);
$req = $st->fetch();
if (!$req) redirect(BASE_URL . 'track-request.php');
if (!paymongoCanPay($req)) redirect($return . 'success');   // already paid

$fee   = round((float)$req['fee'], 2);
$type  = certificateType($req['cert_type']);
$error = '';

$methods = [
    'gcash'   => ['GCash',                 'fas fa-mobile-screen-button', '#007dfe'],
    'maya'    => ['Maya',                  'fas fa-wallet',               '#00b35a'],
    'grabpay' => ['GrabPay',               'fas fa-car-side',             '#00b14f'],
    'card'    => ['Credit / Debit card',   'fas fa-credit-card',          '#475569'],
    'qrph'    => ['QR Ph',                 'fas fa-qrcode',               '#0f172a'],
    'dob'     => ['Online banking (BPI, UnionBank)', 'fas fa-building-columns', '#b91c1c'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = 'Security token mismatch. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';
        $method = isset($methods[$_POST['method'] ?? '']) ? $_POST['method'] : 'gcash';
        if ($action === 'cancel') redirect($return . 'cancel');
        if ($action === 'fail')   redirect($return . 'failure');
        if ($action === 'pay') {
            $receipt = 'DEMO-' . strtoupper(bin2hex(random_bytes(4)));
            $txnId   = 'pay_demo_' . bin2hex(random_bytes(10));
            paymongoMarkPaid($req, $fee, $receipt, $txnId, $methods[$method][0]);
            redirect($return . 'success');
        }
    }
}

$settings = getSettings();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PayMongo Checkout (Demo)</title>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/fontawesome/css/all.min.css">
<style>
  body { background: #f4f6fb; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; color: #1f2544; }
  .demo-banner { background: #fff3cd; color: #7a5b00; text-align: center; font-size: .85rem; padding: .5rem 1rem; border-bottom: 1px solid #f0d98a; }
  .pm-top { background: #fff; border-bottom: 1px solid #e6e9f2; padding: .9rem 1rem; }
  .pm-logo { font-weight: 800; font-size: 1.35rem; letter-spacing: -.5px; color: #1f2544; }
  .pm-logo span { color: #24b47e; }
  .pm-wrap { max-width: 880px; margin: 1.5rem auto; padding: 0 1rem; display: grid; grid-template-columns: 1fr 1.25fr; gap: 1.25rem; }
  @media (max-width: 720px) { .pm-wrap { grid-template-columns: 1fr; } }
  .pm-card { background: #fff; border-radius: 14px; box-shadow: 0 4px 20px rgba(31,37,68,.07); padding: 1.5rem; }
  .pm-amount { font-size: 2rem; font-weight: 700; }
  .pm-line { display: flex; justify-content: space-between; font-size: .9rem; padding: .35rem 0; }
  .pm-method { border: 1.5px solid #e1e5ef; border-radius: 10px; padding: .7rem 1rem; display: flex; align-items: center; gap: .75rem; cursor: pointer; margin-bottom: .5rem; }
  .pm-method i { width: 1.25rem; text-align: center; }
  .pm-method:has(input:checked) { border-color: #24b47e; background: #effaf5; }
  .pm-pay { background: #24b47e; border: 0; color: #fff; font-weight: 600; border-radius: 10px; padding: .8rem; width: 100%; }
  .pm-pay:hover { background: #1e9a6b; color: #fff; }
  .mono { font-family: ui-monospace, Consolas, monospace; }
</style>
</head>
<body>
<div class="demo-banner"><i class="fas fa-flask me-1"></i><strong>DEMO MODE</strong> &middot; simulated PayMongo checkout, no real money is charged.</div>
<div class="pm-top"><div style="max-width:880px;margin:0 auto;padding:0 1rem"><span class="pm-logo">pay<span>mongo</span></span> <span class="small text-muted ms-1">Secure checkout</span></div></div>

<div class="pm-wrap">
  <div class="pm-card align-self-start">
    <div class="text-muted small"><?= htmlspecialchars($settings['barangay_name'] ?? 'Barangay') ?></div>
    <div class="pm-amount"><?= formatCurrency($fee) ?></div>
    <hr>
    <div class="pm-line"><span><?= htmlspecialchars($type['name'] ?? 'Barangay certificate') ?></span><span><?= formatCurrency($fee) ?></span></div>
    <div class="pm-line text-muted"><span>Reference</span><span class="mono"><?= htmlspecialchars($ref) ?></span></div>
    <div class="pm-line text-muted"><span>Customer</span><span><?= htmlspecialchars(trim($req['first_name'] . ' ' . $req['last_name'])) ?></span></div>
    <hr>
    <div class="pm-line fw-semibold"><span>Total</span><span><?= formatCurrency($fee) ?></span></div>
  </div>

  <form method="POST" class="pm-card">
    <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
    <input type="hidden" name="ref" value="<?= htmlspecialchars($ref) ?>">
    <?php if ($error): ?><div class="alert alert-danger py-2 small"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <div class="fw-semibold mb-2">Select a payment method</div>
    <?php $first = true; foreach ($methods as $key => [$label, $icon, $color]): ?>
      <label class="pm-method"><input type="radio" name="method" value="<?= $key ?>" <?= $first ? 'checked' : '' ?>><i class="<?= $icon ?>" style="color:<?= $color ?>"></i><?= $label ?></label>
    <?php $first = false; endforeach; ?>
    <button type="submit" name="action" value="pay" class="pm-pay mt-3"><i class="fas fa-lock me-1"></i>Pay <?= formatCurrency($fee) ?></button>
    <div class="d-flex justify-content-between mt-3 small">
      <button type="submit" name="action" value="cancel" class="btn btn-link btn-sm p-0 text-muted">Cancel and return</button>
      <button type="submit" name="action" value="fail" class="btn btn-link btn-sm p-0 text-danger" title="Demo only: see what a declined payment looks like">Simulate failed payment</button>
    </div>
    <div class="text-center text-muted small mt-3"><i class="fas fa-shield-halved me-1"></i>Payments processed by PayMongo (simulated)</div>
  </form>
</div>
</body>
</html>
