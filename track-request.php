<?php
/**
 * DocuNest - Track a Certificate Request
 * Residents look up their request with the reference number + contact number.
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/certificates.php';
require_once __DIR__ . '/includes/resident-auth.php';
require_once __DIR__ . '/includes/paymongo.php';

$settings     = getSettings();
$barangayName = $settings['barangay_name'] ?? 'Barangay Mahayahay';
$systemName   = $settings['system_name']   ?? 'DocuNest';

$ref     = strtoupper(trim($_REQUEST['ref'] ?? ''));
$phone   = trim($_POST['contact_number'] ?? '');
$request = null;
$awaitingHall = false;
$error   = '';

// A signed-in resident can open their own requests without the contact number
$owned = false;
if ($ref !== '' && isResidentLoggedIn()) {
    try {
        ensureResidentAccountSchema();
        $st = getDB()->prepare("SELECT 1 FROM resident_account_requests WHERE account_id = ? AND reference_no = ?");
        $st->execute([$_SESSION['resident_account_id'], $ref]);
        $owned = (bool)$st->fetchColumn();
    } catch (Exception $e) {}
}
// Already looked up with the contact number in this session (e.g. coming back from Maya)
if ($ref !== '' && !empty($_SESSION['verified_refs'][$ref])) {
    $owned = true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' || $owned) {
    // Light throttling against guessing
    $_SESSION['track_attempts'] = array_filter($_SESSION['track_attempts'] ?? [], fn($t) => $t > time() - 300);
    if (count($_SESSION['track_attempts']) >= 10) {
        $error = 'Too many attempts. Please wait a few minutes and try again.';
    } elseif ($ref === '' || ($phone === '' && !$owned)) {
        $error = 'Enter both your reference number and contact number.';
    } else {
        try {
            ensureCertificateSchema();
            $stmt = getDB()->prepare(
                "SELECT c.*, p.name AS purok_name FROM certificate_requests c
                 LEFT JOIN puroks p ON p.id = c.purok_id WHERE c.reference_no = ?"
            );
            $stmt->execute([$ref]);
            $row = $stmt->fetch();
            if (!$row && isCloudNode()) {
                // Submitted on the cloud portal, not yet downloaded by the barangay hall
                $st2 = getDB()->prepare("SELECT payload FROM cloud_inbox WHERE reference_no = ? AND kind = 'certificate'");
                $st2->execute([$ref]);
                if ($p = $st2->fetchColumn()) {
                    $row = json_decode($p, true) + ['purok_name' => null, 'released_at' => null, 'remarks' => null];
                    $row['status'] = 'pending';
                    $awaitingHall = true;
                }
            }
            if ($row && ($owned || normalizePhone($row['contact_number']) === normalizePhone($phone))) {
                $request = $row;
                if (!$awaitingHall) $_SESSION['verified_refs'][$ref] = true;
            } else {
                $_SESSION['track_attempts'][] = time();
                $error = 'No request matches that reference number and contact number.';
            }
        } catch (Exception $e) {
            $error = 'Unable to look up requests right now. Please try again later.';
        }
    }
}

$statuses = certificateStatuses();
$flash    = getFlash();
?>
<!DOCTYPE html>
<html lang="en" data-theme="portal" data-bs-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Track Request — <?= htmlspecialchars($systemName) ?></title>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/fontawesome/css/all.min.css">
<link rel="stylesheet" href="<?= asset('assets/css/public.css') ?>">
</head>
<body>
<?php require __DIR__ . '/includes/portal-header.php'; ?>

<header class="page-banner" id="main" tabindex="-1">
  <div class="container">
    <div class="row justify-content-center">
      <div class="col-lg-7">
        <a href="<?= $phHomeUrl ?>" class="back"><i class="fas fa-arrow-left" style="font-size:.7rem;"></i><?= htmlspecialchars($phHomeLabel) ?></a>
        <h1>Track Your Request</h1>
        <p>Check the status of your certificate request.</p>
      </div>
    </div>
  </div>
</header>

<div class="container pb-5 banner-overlap">
  <div class="row justify-content-center">
    <div class="col-lg-7">

      <?php if ($flash): $ok = $flash['type'] === 'success'; ?>
        <div class="alert alert-<?= $ok ? 'success' : ($flash['type'] === 'warning' ? 'warning' : 'danger') ?> d-flex gap-2 align-items-start">
          <i class="fas fa-<?= $ok ? 'circle-check' : 'circle-exclamation' ?>" style="margin-top:3px;"></i><span><?= htmlspecialchars($flash['message']) ?></span>
        </div>
      <?php endif; ?>

      <div class="form-card">
        <div class="section-body">
          <?php if ($error): ?>
            <div class="alert alert-danger d-flex gap-2 align-items-start"><i class="fas fa-circle-exclamation" style="margin-top:3px;"></i><span><?= htmlspecialchars($error) ?></span></div>
          <?php endif; ?>
          <form method="POST" class="row g-3 align-items-end">
            <div class="col-md-5">
              <label class="form-label">Reference Number</label>
              <input type="text" name="ref" class="form-control text-uppercase mono" value="<?= htmlspecialchars($ref) ?>" placeholder="CR-2026-XXXXXX" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Contact Number</label>
              <input type="tel" name="contact_number" class="form-control" value="<?= htmlspecialchars($phone) ?>" placeholder="Used in your request" required>
            </div>
            <div class="col-md-3 d-grid">
              <button type="submit" class="btn btn-primary" style="min-height:40px;">Check status</button>
            </div>
          </form>
        </div>
      </div>

      <?php if ($request):
        $type   = certificateType($request['cert_type']);
        $st     = $request['status'];
        $label  = $statuses[$st] ?? [$st, 'badge-status-draft', ''];
        $order  = ['pending' => 0, 'approved' => 1, 'paid' => 2, 'released' => 3];
        $pos    = $order[$st] ?? -1;
        $isFree = (float)$request['fee'] <= 0;
        if ($st === 'approved' && !$awaitingHall && (mayaCanPay($request) || paymongoCanPay($request))) {
            $label[2] = 'Approved. Pay the fee online below or at the barangay hall to receive your certificate.';
        }
      ?>
      <div class="form-card">
        <div class="section-title justify-content-between">
          <div>
            <?= htmlspecialchars($type['name'] ?? $request['cert_type']) ?>
            <small class="mono"><?= htmlspecialchars($request['reference_no']) ?> &middot; submitted <?= formatDate($request['created_at']) ?></small>
          </div>
          <span class="<?= $label[1] ?>"><?= htmlspecialchars($label[0]) ?></span>
        </div>
        <div class="section-body">
          <p class="mb-4" style="color:var(--text-secondary);"><?= htmlspecialchars($label[2]) ?></p>
          <?php if ($awaitingHall): ?><div class="alert alert-info"><i class="fas fa-cloud-arrow-down me-1"></i>Received online. It will appear in the barangay hall's system at the next sync.</div><?php endif; ?>

          <?php if ($st === 'rejected'): ?>
            <?php if (!empty($request['remarks'])): ?>
              <div class="alert alert-danger"><strong>Reason:</strong> <?= htmlspecialchars($request['remarks']) ?></div>
            <?php endif; ?>
            <a href="<?= BASE_URL ?>request-certificate.php?type=<?= urlencode($request['cert_type']) ?>" class="btn btn-outline-secondary">Submit a new request</a>
          <?php else: ?>
            <ol class="track-steps">
              <li class="<?= $pos > 0 ? 'done' : 'current' ?>">
                <span class="track-dot"><?= $pos > 0 ? '<i class="fas fa-check"></i>' : '' ?></span>
                <div><div class="t-title">Request received</div><div class="t-sub">Waiting for review by barangay staff</div></div>
              </li>
              <li class="<?= $pos > 1 ? 'done' : ($pos === 1 ? 'current' : '') ?>">
                <span class="track-dot"><?= $pos > 1 ? '<i class="fas fa-check"></i>' : '' ?></span>
                <div>
                  <div class="t-title"><?= $isFree ? 'Approved' : (onlinePaymentEnabled() ? 'Approved &middot; pay online or at the barangay hall' : 'Approved &middot; pay at the barangay hall') ?></div>
                  <div class="t-sub">
                    <?php if ($isFree): ?>No fee for this certificate
                    <?php elseif (onlinePaymentLabel($request['payment_method'] ?? null) !== ''): ?>Paid online via <?= onlinePaymentLabel($request['payment_method']) ?>: <strong><?= formatCurrency((float)$request['amount_paid']) ?></strong> &middot; receipt <span class="mono"><?= htmlspecialchars($request['or_number']) ?></span>
                    <?php else: ?>Fee: <strong><?= formatCurrency((float)$request['fee']) ?></strong>. Present your reference number when paying.<?php endif; ?>
                  </div>
                  <?php if (!$awaitingHall && (mayaCanPay($request) || paymongoCanPay($request))): ?>
                    <form method="POST" action="<?= BASE_URL ?>pay.php" class="mt-2 d-flex flex-wrap gap-2">
                      <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
                      <input type="hidden" name="ref" value="<?= htmlspecialchars($request['reference_no']) ?>">
                      <?php if (paymongoCanPay($request)): ?>
                        <button type="submit" name="gateway" value="paymongo" class="btn btn-primary btn-sm"><i class="fas fa-credit-card me-1"></i>Pay <?= formatCurrency((float)$request['fee']) ?> with PayMongo</button>
                      <?php endif; ?>
                      <?php if (mayaCanPay($request)): ?>
                        <button type="submit" name="gateway" value="maya" class="btn btn-success btn-sm"><i class="fas fa-wallet me-1"></i>Pay <?= formatCurrency((float)$request['fee']) ?> online with Maya</button>
                      <?php endif; ?>
                    </form>
                    <?php if (paymongoCanPay($request)): ?><div class="small text-muted mt-1">PayMongo accepts GCash, Maya, GrabPay, cards, QR Ph and online banking.</div><?php endif; ?>
                  <?php endif; ?>
                </div>
              </li>
              <li class="<?= $pos > 2 ? 'done' : ($pos === 2 ? 'current' : '') ?>">
                <span class="track-dot"><?= $pos > 2 ? '<i class="fas fa-check"></i>' : '' ?></span>
                <div><div class="t-title">Ready for release</div><div class="t-sub">Claim at the barangay hall with a valid ID</div></div>
              </li>
              <li class="<?= $pos >= 3 ? 'done' : '' ?>">
                <span class="track-dot"><?= $pos >= 3 ? '<i class="fas fa-check"></i>' : '' ?></span>
                <div><div class="t-title">Released</div><div class="t-sub"><?= $request['released_at'] ? formatDate($request['released_at']) : 'Certificate handed to the requester' ?></div></div>
              </li>
            </ol>
          <?php endif; ?>
        </div>
      </div>
      <?php endif; ?>

      <p class="text-center text-muted small mt-3">
        Need a certificate? <a href="<?= BASE_URL ?>request-certificate.php">Request one online</a>.
      </p>
    </div>
  </div>
</div>

<?php require __DIR__ . '/includes/portal-footer.php'; ?>
</body>
</html>
