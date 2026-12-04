<?php
/**
 * DocuNest - Resident Portal: My Family
 * A household head or parent views and acts for family members who cannot use
 * their own account: children under 18, and adults who gave consent at the hall.
 */
$page_title = 'My Family';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/family.php';
require_once __DIR__ . '/../includes/citizen-pass.php';
require_once __DIR__ . '/../includes/audit.php';

$rid    = (int)($resident['id'] ?? 0);
$family = $rid && ($resident['status'] ?? '') === 'active' ? familyContext($rid) : ['household' => null, 'is_manager' => false, 'members' => []];
$manageable = array_values(array_filter($family['members'], fn($m) => $m['manageable']));

// Benefits for each family member this account can manage
$benefitsBy = [];
if ($family['is_manager'] && $manageable) {
    $ids = array_map(fn($m) => (int)$m['id'], $manageable);
    $st = $db->prepare("SELECT rb.resident_id, rb.status, bp.name FROM resident_benefits rb
                        JOIN benefit_programs bp ON bp.id = rb.benefit_program_id
                        WHERE rb.resident_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") ORDER BY rb.created_at DESC");
    $st->execute($ids);
    foreach ($st->fetchAll() as $b) $benefitsBy[(int)$b['resident_id']][] = $b;
    logAudit('VIEW', 'Family', 'Opened My Family (' . count($manageable) . ' managed member' . (count($manageable) === 1 ? '' : 's') . ')', $rid);
}

$h = fn($s) => htmlspecialchars((string)$s);
?>
<div class="dash">

  <div class="dash-section-head mb-4">
    <div>
      <h2>My Family</h2>
      <p>Request certificates and show Citizen Passes for family members who can't use their own account.</p>
    </div>
  </div>

  <?php if (!$rid || ($resident['status'] ?? '') !== 'active'): ?>
    <div class="dash-panel"><div class="dash-panel-body">
      <div class="dash-empty py-5">
        <span class="ic" aria-hidden="true"><i class="fas fa-id-card"></i></span>
        <strong>Your resident record isn't linked yet</strong>
        <p class="text-muted small mb-0">Once the barangay approves your resident record, your household's family members will appear here.</p>
      </div>
    </div></div>

  <?php elseif (!$family['household']): ?>
    <div class="dash-panel"><div class="dash-panel-body">
      <div class="dash-empty py-5">
        <span class="ic" aria-hidden="true"><i class="fas fa-house-chimney"></i></span>
        <strong>You're not in a household yet</strong>
        <p class="text-muted small mb-3">Family members are taken from your household in the barangay records.</p>
        <a href="<?= BASE_URL ?>resident/household.php" class="d-btn d-btn-outline">Go to Household</a>
      </div>
    </div></div>

  <?php elseif (!$family['is_manager']): ?>
    <div class="alert alert-info d-flex gap-2 align-items-start">
      <i class="fas fa-circle-info mt-1"></i>
      <span>Only the <strong>household head</strong> or a <strong>parent or spouse</strong> in Household <?= $h($family['household']['household_no']) ?> can manage family members here. If that should be you, ask the barangay hall to update your role in the household.</span>
    </div>

  <?php elseif (!$family['members']): ?>
    <div class="dash-panel"><div class="dash-panel-body">
      <div class="dash-empty py-5">
        <span class="ic ok" aria-hidden="true"><i class="fas fa-people-roof"></i></span>
        <strong>No other members in your household</strong>
        <p class="text-muted small mb-0">Household <?= $h($family['household']['household_no']) ?> has no other active members on record.</p>
      </div>
    </div></div>

  <?php else: ?>
    <div class="alert alert-light border d-flex gap-2 align-items-start small mb-4">
      <i class="fas fa-shield-halved mt-1 text-primary"></i>
      <span>You can act for <strong>children under 18</strong> in Household <?= $h($family['household']['household_no']) ?>. For <strong>adults</strong> such as elderly parents, the barangay hall must first record their consent. Everything you do here is recorded in the barangay's audit log.</span>
    </div>

    <div class="row g-3">
      <?php foreach ($family['members'] as $m):
        $mid  = (int)$m['id'];
        $name = trim($m['first_name'] . ' ' . ($m['middle_name'] ? mb_substr($m['middle_name'], 0, 1) . '. ' : '') . $m['last_name'] . ' ' . ($m['suffix'] ?? ''));
        $initials = mb_strtoupper(mb_substr($m['first_name'], 0, 1) . mb_substr($m['last_name'], 0, 1));
        $bens = $benefitsBy[$mid] ?? []; ?>
      <div class="col-md-6 col-xl-4">
        <div class="dash-panel family-card <?= $m['manageable'] ? '' : 'is-locked' ?>">
          <div class="dash-panel-body">
            <div class="d-flex align-items-center gap-3 mb-3">
              <span class="family-avatar" aria-hidden="true"><?= $h($initials) ?></span>
              <div class="min-w-0">
                <strong class="d-block text-truncate"><?= $h($name) ?></strong>
                <span class="small text-muted"><?= $h($m['role']) ?><?= $m['age'] !== null ? ' &middot; ' . (int)$m['age'] . ' yrs' : '' ?></span>
                <?php if ($m['manageable'] && ($m['age'] === null || $m['age'] >= FAMILY_ADULT_AGE)): ?>
                  <span class="d-block small text-success"><i class="fas fa-file-signature me-1"></i>Consent on file at the barangay hall</span>
                <?php endif; ?>
              </div>
            </div>

            <?php if ($m['manageable']): ?>
              <div class="small text-muted mb-1"><i class="fas fa-hashtag me-1"></i><span class="mono"><?= $h($m['resident_no']) ?></span></div>
              <div class="small text-muted mb-3">
                <i class="fas fa-hand-holding-heart me-1"></i>
                <?= $bens ? $h(implode(', ', array_unique(array_column($bens, 'name')))) : 'No benefit programs' ?>
              </div>
              <div class="d-flex flex-wrap gap-2">
                <button type="button" class="d-btn d-btn-outline family-pass-btn" data-member="<?= $mid ?>" data-name="<?= $h($name) ?>" style="min-height:36px;padding:0 12px;font-size:.8rem;">
                  <i class="fas fa-id-card me-1"></i> Citizen Pass
                </button>
                <a href="<?= BASE_URL ?>resident/request-certificate.php?for=<?= $mid ?>" class="d-btn d-btn-light" style="min-height:36px;padding:0 12px;font-size:.8rem;">
                  <i class="fas fa-file-signature me-1"></i> Request certificate
                </a>
              </div>
              <template id="family-pass-<?= $mid ?>"><?= citizenPassHtml($m) ?></template>
            <?php else: ?>
              <p class="small text-muted mb-0"><i class="fas fa-lock me-1"></i><?= $h($m['reason']) ?></p>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

<?php if ($family['is_manager'] && $manageable): ?>
<style>
  .family-avatar { width: 44px; height: 44px; flex-shrink: 0; border-radius: 50%; display: grid; place-items: center;
                   background: #EFF6FF; color: #1D4ED8; font-weight: 700; }
  .family-card.is-locked { background: #F8FAFC; }
  .family-card.is-locked .family-avatar { background: #F1F5F9; color: #94A3B8; }
  .min-w-0 { min-width: 0; }
  #familyPassModal .modal-content { background: #0F172A; color: #E2E8F0; border: 0; }
  #familyPassModal .modal-header, #familyPassModal .modal-footer { border-color: rgba(255,255,255,.08); }
  #familyPassModal .modal-body { display: flex; align-items: center; justify-content: center; padding: 16px; }
  #familyPassSlot { width: min(100%, calc((100vh - 170px) * 3.375 / 2.125), 1000px); }
  #familyPassSlot .cp-card { box-shadow: 0 20px 60px rgba(0,0,0,.45); }
</style>
<div class="modal fade" id="familyPassModal" tabindex="-1" aria-labelledby="familyPassTitle" aria-hidden="true">
  <div class="modal-dialog modal-fullscreen">
    <div class="modal-content">
      <div class="modal-header px-4 py-3">
        <h5 class="modal-title fw-bold mb-0 text-white" id="familyPassTitle" style="font-size:1.05rem;"><i class="fas fa-id-card me-2"></i><span>Citizen Pass</span></h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body"><div id="familyPassSlot"></div></div>
      <div class="modal-footer px-4 py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <small style="color:#94A3B8;"><i class="fas fa-sun me-1"></i>Turn up your screen brightness so the QR code scans easily.</small>
        <a href="#" class="btn btn-light btn-sm px-3 fw-semibold" id="familyPassPrint" target="_blank" rel="noopener"><i class="fas fa-print me-1"></i>Print Pass</a>
      </div>
    </div>
  </div>
</div>
<script src="<?= BASE_URL ?>assets/vendor/qrcode/qrcode.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  const modalEl = document.getElementById('familyPassModal');
  const slot = document.getElementById('familyPassSlot');
  document.querySelectorAll('.family-pass-btn').forEach(btn => btn.addEventListener('click', function () {
    const tpl = document.getElementById('family-pass-' + btn.dataset.member);
    if (!tpl) return;
    slot.innerHTML = tpl.innerHTML;
    const qr = slot.querySelector('.cp-qr');
    if (qr && qr.dataset.text) new QRCode(qr, { text: qr.dataset.text, width: 512, height: 512, correctLevel: QRCode.CorrectLevel.M });
    modalEl.querySelector('#familyPassTitle span').textContent = 'Citizen Pass: ' + btn.dataset.name;
    document.getElementById('familyPassPrint').href = BASE_URL + 'resident/pass.php?for=' + encodeURIComponent(btn.dataset.member);
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
  }));
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
