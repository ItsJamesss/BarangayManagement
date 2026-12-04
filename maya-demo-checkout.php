<?php
/**
 * DocuNest - Simulated Maya checkout (Demo mode only).
 * Looks like a payment page so the online-payment flow can be shown without a
 * Maya account or a real transaction. Paying here marks the request as paid with
 * a DEMO receipt number. Unavailable unless Maya mode is set to Demo.
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/certificates.php';
require_once __DIR__ . '/includes/maya.php';

$ref    = strtoupper(trim($_REQUEST['ref'] ?? ''));
$return = BASE_URL . 'payment-return.php?ref=' . urlencode($ref) . '&result=';

if (!mayaEnabled() || !mayaIsDemo() || $ref === '') {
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
if (!mayaCanPay($req)) redirect($return . 'success');   // already paid

$fee   = round((float)$req['fee'], 2);
$type  = certificateType($req['cert_type']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = 'Security token mismatch. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'cancel') redirect($return . 'cancel');
        if ($action === 'fail')   redirect($return . 'failure');
        if ($action === 'pay') {
            $receipt = 'DEMO-' . strtoupper(bin2hex(random_bytes(4)));
            mayaMarkPaid($req, $fee, $receipt, (string)($req['payment_checkout_id'] ?? $receipt));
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
<title>Maya Checkout (Demo)</title>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/fontawesome/css/all.min.css">
<style>
  body { background: #f2f5f3; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; }
  .demo-banner { background: #fff3cd; color: #7a5b00; text-align: center; font-size: .85rem; padding: .5rem 1rem; border-bottom: 1px solid #f0d98a; }
  .mx-top { background: #0b0b0b; color: #fff; padding: 1rem; }
  .mx-logo { font-weight: 800; font-size: 1.4rem; letter-spacing: -.5px; color: #00d066; }
  .mx-card { max-width: 440px; margin: 1.5rem auto; background: #fff; border-radius: 16px; box-shadow: 0 6px 24px rgba(0,0,0,.08); overflow: hidden; }
  .mx-amount { font-size: 2rem; font-weight: 700; }
  .mx-method { border: 1.5px solid #dfe5e1; border-radius: 12px; padding: .75rem 1rem; display: flex; align-items: center; gap: .75rem; cursor: pointer; margin-bottom: .5rem; }
  .mx-method:has(input:checked) { border-color: #00b35a; background: #effbf4; }
  .mx-pay { background: #00b35a; border: 0; color: #fff; font-weight: 600; border-radius: 12px; padding: .8rem; width: 100%; }
  .mx-pay:hover { background: #009c4e; color: #fff; }
  .mono { font-family: ui-monospace, Consolas, monospace; }
</style>
</head>
<body>
<div class="demo-banner"><i class="fas fa-flask me-1"></i><strong>DEMO MODE</strong> &middot; simulated checkout, no real money is charged.</div>
<div class="mx-top"><div class="container" style="max-width:440px"><span class="mx-logo">maya</span> <span class="small opacity-75 ms-1">Checkout</span></div></div>

<div class="mx-card">
  <div class="p-4 border-bottom">
    <div class="text-muted small"><?= htmlspecialchars($settings['barangay_name'] ?? 'Barangay') ?></div>
    <div class="mx-amount"><?= formatCurrency($fee) ?></div>
    <div class="small"><?= htmlspecialchars($type['name'] ?? 'Barangay certificate') ?> &middot; <span class="mono"><?= htmlspecialchars($ref) ?></span></div>
    <div class="small text-muted"><?= htmlspecialchars(trim($req['first_name'] . ' ' . $req['last_name'])) ?></div>
  </div>
  <form method="POST" class="p-4">
    <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
    <input type="hidden" name="ref" value="<?= htmlspecialchars($ref) ?>">
    <?php if ($error): ?><div class="alert alert-danger py-2 small"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <div class="fw-semibold mb-2">Pay with</div>
    <label class="mx-method"><input type="radio" name="method" value="wallet" checked><i class="fas fa-wallet text-success"></i>Maya Wallet</label>
    <label class="mx-method"><input type="radio" name="method" value="card"><i class="fas fa-credit-card text-primary"></i>Credit / Debit card</label>
    <label class="mx-method"><input type="radio" name="method" value="qr"><i class="fas fa-qrcode"></i>QR Ph (GCash, banks)</label>
    <button type="submit" name="action" value="pay" class="mx-pay mt-3"><i class="fas fa-lock me-1"></i>Pay <?= formatCurrency($fee) ?></button>
    <div class="d-flex justify-content-between mt-3 small">
      <button type="submit" name="action" value="cancel" class="btn btn-link btn-sm p-0 text-muted">Cancel payment</button>
      <button type="submit" name="action" value="fail" class="btn btn-link btn-sm p-0 text-danger" title="Demo only: see what a declined payment looks like">Simulate failed payment</button>
    </div>
  </form>
</div>
</body>
</html>
