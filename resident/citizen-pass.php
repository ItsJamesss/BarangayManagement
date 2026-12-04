<?php
/**
 * DocuNest - Resident Portal: My Citizen Pass
 */
$page_title = 'My Citizen Pass';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/citizen-pass.php';

$passHtml = null;
$passError = null;

if (!empty($resident['id']) && ($resident['status'] ?? '') === 'active') {
    try {
        $passHtml = citizenPassHtml($resident);
    } catch (Throwable $e) {
        error_log('Citizen pass error: ' . $e->getMessage());
        $passError = 'Your Citizen Pass cannot be displayed right now. Please try again later or ask at the barangay hall.';
    }
}

$h = fn($s) => htmlspecialchars((string)$s);
?>
<div class="dash">

  <!-- Header -->
  <div class="dash-section-head mb-4">
    <div>
      <h2>My Citizen Pass</h2>
      <p>Official digital resident credential and verification QR pass.</p>
    </div>
    <?php if ($passHtml): ?>
      <button type="button" class="d-btn d-btn-light" data-bs-toggle="modal" data-bs-target="#citizenPassPrintModal">
        <i class="fas fa-print me-1"></i> Print Pass
      </button>
    <?php endif; ?>
  </div>

  <div class="row g-4 justify-content-center">
    <div class="col-lg-6 col-xl-5">
      <!-- Pass Display Panel -->
      <div class="dash-panel text-center">
        <div class="dash-panel-head justify-content-center">
          <div>
            <h3>Digital Resident Pass</h3>
            <p>ID-1 Standard Barcode Credential</p>
          </div>
        </div>
        <div class="dash-panel-body py-4 d-flex flex-column align-items-center">
          <?php if ($passHtml): ?>
            <div id="citizenPassViewCard" class="mb-3" style="max-width: 100%;">
              <?= $passHtml ?>
            </div>
            <div class="d-flex gap-2 mt-2">
              <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#citizenPassPrintModal">
                <i class="fas fa-print me-1"></i> Print ID-Card
              </button>
              <a href="<?= BASE_URL ?>resident/dashboard.php" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left me-1"></i> Back to Dashboard
              </a>
            </div>
          <?php elseif ($passError): ?>
            <div class="alert alert-warning py-3">
              <i class="fas fa-circle-exclamation me-2"></i><?= $h($passError) ?>
            </div>
          <?php else: ?>
            <div class="py-5 text-muted">
              <i class="fas fa-id-card-clip fa-4x mb-3 text-secondary opacity-50"></i>
              <h5 class="fw-semibold text-dark">Citizen Pass Pending</h5>
              <p class="small mb-0">Your pass will become available once your resident registration is reviewed and approved by barangay staff.</p>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="col-lg-6 col-xl-5">
      <!-- Usage & Security Guide -->
      <div class="dash-panel mb-4">
        <div class="dash-panel-head">
          <div>
            <h3>How to Use Your Pass</h3>
            <p>Where and when to present your Citizen Pass</p>
          </div>
        </div>
        <div class="dash-panel-body">
          <div class="d-flex flex-column gap-3">
            <div class="d-flex align-items-start gap-3">
              <div class="rounded-circle bg-primary-subtle text-primary p-2 flex-shrink-0" style="width:36px;height:36px;display:flex;align-items:center;justify-content:center;">
                <i class="fas fa-qrcode"></i>
              </div>
              <div>
                <strong class="d-block text-dark">Express Verification</strong>
                <p class="small text-muted mb-0">Show this QR pass at assemblies, aid distributions, and the health center for instant verification.</p>
              </div>
            </div>

            <div class="d-flex align-items-start gap-3">
              <div class="rounded-circle bg-success-subtle text-success p-2 flex-shrink-0" style="width:36px;height:36px;display:flex;align-items:center;justify-content:center;">
                <i class="fas fa-box-open"></i>
              </div>
              <div>
                <strong class="d-block text-dark">Relief &amp; Assistance Claims</strong>
                <p class="small text-muted mb-0">Present your pass to claim relief packs, cash subsidies, or educational supplies allocated to your family.</p>
              </div>
            </div>

            <div class="d-flex align-items-start gap-3">
              <div class="rounded-circle bg-warning-subtle text-warning-emphasis p-2 flex-shrink-0" style="width:36px;height:36px;display:flex;align-items:center;justify-content:center;">
                <i class="fas fa-print"></i>
              </div>
              <div>
                <strong class="d-block text-dark">Wallet-Sized Print</strong>
                <p class="small text-muted mb-0">Standard ID-1 format (3.375" &times; 2.125"). You can print and laminate it to keep in your wallet.</p>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>

</div><!-- /.dash -->

<?php if ($passHtml): ?>
<!-- Citizen Pass Print Modal (Pops on screen) -->
<div class="modal fade" id="citizenPassPrintModal" tabindex="-1" aria-labelledby="citizenPassModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" style="max-width: 440px;">
    <div class="modal-content border-0 shadow-lg" style="border-radius: 16px; overflow: hidden;">
      <div class="modal-header bg-light py-3 px-4 border-bottom">
        <div class="d-flex align-items-center gap-2">
          <div class="rounded-circle bg-primary-subtle text-primary d-flex align-items-center justify-content-center" style="width: 36px; height: 36px; font-size: 1rem;">
            <i class="fas fa-id-card"></i>
          </div>
          <div>
            <h5 class="modal-title fw-bold mb-0 text-dark" id="citizenPassModalTitle" style="font-size: 1.05rem;">My Citizen Pass</h5>
            <small class="text-muted">Printable ID-Card Credential</small>
          </div>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body p-4 text-center">
        <div class="d-flex justify-content-center mb-3">
          <div id="modalPrintCardSlot" style="width: 3.375in; max-width: 100%;">
            <!-- Pass card and QR mirrored here -->
          </div>
        </div>
        <div class="alert alert-info py-2 px-3 small d-inline-flex align-items-center gap-2 text-start mb-0" style="border-radius: 10px;">
          <i class="fas fa-circle-info flex-shrink-0 text-info"></i>
          <span>Standard ID-1 format (<strong>3.375" &times; 2.125"</strong>). Ready to print directly from your browser.</span>
        </div>
      </div>

      <div class="modal-footer bg-light py-3 px-4 border-top d-flex justify-content-between">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
        <button type="button" class="btn btn-primary" id="btnPrintPassNow" onclick="printCitizenPassPopup()">
          <i class="fas fa-print me-1"></i> Print ID Pass
        </button>
      </div>
    </div>
  </div>
</div>

<script src="<?= BASE_URL ?>assets/vendor/qrcode/qrcode.min.js"></script>
<?= citizenPassScript() ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
  const modal = document.getElementById('citizenPassPrintModal');
  if (modal) {
    modal.addEventListener('show.bs.modal', function () {
      const srcCard = document.querySelector('#citizenPassViewCard .cp-card');
      const targetSlot = document.getElementById('modalPrintCardSlot');
      if (srcCard && targetSlot && !targetSlot.hasChildNodes()) {
        const clone = srcCard.cloneNode(true);
        targetSlot.appendChild(clone);
      }
    });
  }
});

function printCitizenPassPopup() {
  const btn = document.getElementById('btnPrintPassNow');
  const originalHtml = btn ? btn.innerHTML : '';
  if (btn) {
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Preparing...';
  }

  let iframe = document.getElementById('citizenPassPrintIframe');
  if (!iframe) {
    iframe = document.createElement('iframe');
    iframe.id = 'citizenPassPrintIframe';
    iframe.style.position = 'fixed';
    iframe.style.right = '0';
    iframe.style.bottom = '0';
    iframe.style.width = '0';
    iframe.style.height = '0';
    iframe.style.border = '0';
    iframe.style.visibility = 'hidden';
    document.body.appendChild(iframe);
  }

  iframe.onload = function () {
    setTimeout(function () {
      try {
        iframe.contentWindow.focus();
        iframe.contentWindow.print();
      } catch (e) {
        console.error('Iframe print failed, falling back:', e);
        window.print();
      }
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = originalHtml;
      }
    }, 350);
  };

  iframe.src = BASE_URL + 'resident/pass.php?print_mode=direct&_t=' + Date.now();
}
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

