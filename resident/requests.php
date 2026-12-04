<?php
/**
 * DocuNest - Resident Portal: My Certificate Requests
 */
$page_title = 'My Requests';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/certificates.php';
require_once __DIR__ . '/../includes/paymongo.php';

$requests = [];
try {
    ensureCertificateSchema();
    $st = $db->prepare("SELECT a.reference_no, a.created_at, c.cert_type, c.status, c.fee, c.remarks, c.updated_at,
                               c.payment_method, c.amount_paid
                        FROM resident_account_requests a
                        LEFT JOIN certificate_requests c ON c.reference_no = a.reference_no
                        WHERE a.account_id = ? ORDER BY a.created_at DESC");
    $st->execute([$account['id']]);
    $requests = $st->fetchAll();
} catch (Exception $e) {}

$certStatuses = certificateStatuses();
$steps     = ['pending' => 0, 'approved' => 1, 'paid' => 2, 'released' => 3];
$stepNames = ['Received', 'Approved', 'Ready', 'Released'];

$h = fn($s) => htmlspecialchars((string)$s);

$totalCount = count($requests);
$inProgCount = count(array_filter($requests, fn($r) => in_array($r['status'] ?? 'pending', ['pending', 'approved'], true)));
$readyCount  = count(array_filter($requests, fn($r) => ($r['status'] ?? '') === 'paid'));
$doneCount   = count(array_filter($requests, fn($r) => ($r['status'] ?? '') === 'released'));
?>
<div class="dash">

  <!-- Header -->
  <div class="dash-section-head mb-4">
    <div>
      <h2>My Certificate Requests</h2>
      <p>Track the progress of your submitted certificates and view claim instructions.</p>
    </div>
    <a href="<?= BASE_URL ?>resident/request-certificate.php" class="d-btn d-btn-light">
      <i class="fas fa-plus"></i> Request Certificate
    </a>
  </div>

  <!-- Summary Cards -->
  <div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
      <div class="dash-stat">
        <div class="dash-stat-head">
          <span class="dash-stat-icon"><i class="fas fa-file-lines"></i></span>
          <span class="dash-stat-label">Total Requests</span>
        </div>
        <div class="dash-stat-value tabular"><?= number_format($totalCount) ?></div>
        <div class="dash-stat-note">Submitted via your account</div>
      </div>
    </div>
    <div class="col-sm-6 col-xl-3">
      <div class="dash-stat">
        <div class="dash-stat-head">
          <span class="dash-stat-icon" style="background:#EFF6FF;color:#2563EB;"><i class="fas fa-spinner fa-spin-pulse"></i></span>
          <span class="dash-stat-label">In Progress</span>
        </div>
        <div class="dash-stat-value tabular"><?= number_format($inProgCount) ?></div>
        <div class="dash-stat-note">Waiting for barangay review</div>
      </div>
    </div>
    <div class="col-sm-6 col-xl-3">
      <div class="dash-stat">
        <div class="dash-stat-head">
          <span class="dash-stat-icon" style="background:var(--success-bg);color:var(--success-fg);"><i class="fas fa-hand-holding"></i></span>
          <span class="dash-stat-label">Ready to Claim</span>
        </div>
        <div class="dash-stat-value tabular"><?= number_format($readyCount) ?></div>
        <div class="dash-stat-note">Pick up at the barangay hall</div>
      </div>
    </div>
    <div class="col-sm-6 col-xl-3">
      <div class="dash-stat">
        <div class="dash-stat-head">
          <span class="dash-stat-icon" style="background:#F1F5F9;color:#64748B;"><i class="fas fa-circle-check"></i></span>
          <span class="dash-stat-label">Completed</span>
        </div>
        <div class="dash-stat-value tabular"><?= number_format($doneCount) ?></div>
        <div class="dash-stat-note">Released and claimed certificates</div>
      </div>
    </div>
  </div>

  <!-- Panel: Requests List -->
  <div class="dash-panel">
    <div class="dash-panel-head">
      <div>
        <h3>All Requests</h3>
        <p>Real-time verification and release status</p>
      </div>
    </div>
    <div class="dash-panel-body">
      <?php if (!$requests): ?>
        <div class="dash-empty py-5">
          <span class="ic ok" aria-hidden="true"><i class="fas fa-file-circle-plus"></i></span>
          <strong>No certificate requests yet</strong>
          <p class="text-muted small mb-3">You have not submitted any certificate requests yet. You can apply online easily.</p>
          <a href="<?= BASE_URL ?>resident/request-certificate.php" class="d-btn d-btn-outline">
            <i class="fas fa-plus me-1"></i> Request your first certificate
          </a>
        </div>
      <?php else: ?>
        <ul class="rd-requests">
          <?php foreach ($requests as $r):
            $type  = $r['cert_type'] ? certificateType($r['cert_type']) : null;
            $label = $r['status'] ? ($certStatuses[$r['status']] ?? null) : null;
            $pos   = $steps[$r['status'] ?? 'pending'] ?? 0;
            $rejected = ($r['status'] ?? '') === 'rejected'; ?>
          <li>
            <div class="rd-req-head">
              <span class="rd-req-icon" aria-hidden="true"><i class="fas <?= $h($type['icon'] ?? 'fa-file-lines') ?>"></i></span>
              <div class="rd-req-name">
                <strong><?= $h($type['short'] ?? 'Certificate request') ?></strong>
                <span class="mono"><?= $h($r['reference_no']) ?></span> &middot; <?= formatDate($r['created_at']) ?>
              </div>
              <?php if ($label): ?><span class="<?= $label[1] ?>"><?= $label[0] ?></span>
              <?php else: ?><span class="badge-status-pending">Received online</span><?php endif; ?>
            </div>

            <?php if ($rejected): ?>
              <p class="rd-req-note text-danger"><i class="fas fa-circle-xmark me-1"></i><?= $h($r['remarks'] ? 'Reason: ' . $r['remarks'] : 'This request was not approved.') ?></p>
            <?php else: ?>
              <ol class="rd-progress" aria-label="Progress: <?= $h($stepNames[$pos]) ?>">
                <?php foreach ($stepNames as $i => $s): ?>
                  <li class="<?= $i < $pos || $pos === 3 ? 'done' : ($i === $pos ? 'current' : '') ?>"><span><?= $s ?></span></li>
                <?php endforeach; ?>
              </ol>
            <?php endif; ?>

            <div class="rd-req-foot">
              <?php if (onlinePaymentLabel($r['payment_method'] ?? null) !== ''): ?>
                <span class="text-muted small"><i class="fas fa-circle-check me-1 text-success"></i>Paid online via <?= onlinePaymentLabel($r['payment_method']) ?>: <strong><?= formatCurrency((float)$r['amount_paid']) ?></strong></span>
              <?php elseif (mayaCanPay($r) || paymongoCanPay($r)): ?>
                <form method="POST" action="<?= BASE_URL ?>pay.php" class="d-flex align-items-center gap-2 flex-wrap">
                  <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
                  <input type="hidden" name="ref" value="<?= $h($r['reference_no']) ?>">
                  <span class="text-muted small"><i class="fas fa-receipt me-1"></i>Fee: <strong><?= formatCurrency((float)$r['fee']) ?></strong></span>
                  <?php if (paymongoCanPay($r)): ?>
                    <button type="submit" name="gateway" value="paymongo" class="d-btn d-btn-light py-1 px-3" style="min-height:32px;font-size:.82rem;"><i class="fas fa-credit-card"></i> Pay with PayMongo</button>
                  <?php endif; ?>
                  <?php if (mayaCanPay($r)): ?>
                    <button type="submit" name="gateway" value="maya" class="d-btn d-btn-light py-1 px-3" style="min-height:32px;font-size:.82rem;"><i class="fas fa-wallet"></i> Pay online with Maya</button>
                  <?php endif; ?>
                </form>
              <?php elseif ((float)($r['fee'] ?? 0) > 0): ?>
                <span class="text-muted small"><i class="fas fa-receipt me-1"></i>Fee: <strong><?= formatCurrency((float)$r['fee']) ?></strong></span>
              <?php else: ?>
                <span class="text-muted small"><i class="fas fa-tag me-1"></i>Free of charge</span>
              <?php endif; ?>
              <a href="<?= BASE_URL ?>track-request.php?ref=<?= urlencode($r['reference_no']) ?>" class="small fw-semibold text-primary">
                View details <i class="fas fa-arrow-right" aria-hidden="true"></i>
              </a>
            </div>
          </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </div>

</div><!-- /.dash -->

<?php require_once __DIR__ . '/includes/footer.php'; ?>

