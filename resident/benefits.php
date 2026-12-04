<?php
/**
 * DocuNest - Resident Portal: Benefits & Aid
 */
$page_title = 'Benefits & Aid';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/aid.php';

$rid = (int)($resident['id'] ?? 0);
$household = null;
$benefits = [];
$aid = [];
$upcomingAid = [];
$totalCashReceived = 0;

if ($rid) {
    $ctx = aidResolveResident($rid);
    $household = $ctx['household'] ?? null;

    $st = $db->prepare("SELECT rb.status, rb.amount_received, rb.start_date, bp.name, bp.type, bp.description
                        FROM resident_benefits rb JOIN benefit_programs bp ON bp.id = rb.benefit_program_id
                        WHERE rb.resident_id = ? ORDER BY rb.created_at DESC");
    $st->execute([$rid]);
    $benefits = $st->fetchAll();
    foreach ($benefits as $b) {
        $totalCashReceived += (float)($b['amount_received'] ?? 0);
    }

    try {
        $where = "c.override_reason IS NULL AND (c.resident_id = ? OR (c.household_id IS NOT NULL AND c.household_id = ?))";
        $args  = [$rid, $household['id'] ?? 0];
        $st = $db->prepare("SELECT e.name, e.category, e.item_desc, c.created_at FROM aid_claims c JOIN aid_events e ON e.id = c.event_id
                            WHERE $where ORDER BY c.created_at DESC");
        $st->execute($args);
        $aid = $st->fetchAll();

        if (($resident['status'] ?? '') === 'active') {
            foreach ($db->query("SELECT * FROM aid_events WHERE status = 'open' ORDER BY event_date, id")->fetchAll() as $ev) {
                if (aidCheck($ev, $rid)['state'] === 'ok') $upcomingAid[] = $ev;
            }
        }
    } catch (Exception $e) {}
}

$benefitStatus = [
    'applied' => 'badge-status-pending', 'approved' => 'badge-status-published', 'receiving' => 'badge-status-active',
    'completed' => 'badge-status-archived', 'terminated' => 'badge-status-rejected',
];

$h = fn($s) => htmlspecialchars((string)$s);
?>
<div class="dash">

  <!-- Header -->
  <div class="dash-section-head mb-4">
    <div>
      <h2>Benefits &amp; Aid</h2>
      <p>Your enrolled assistance programs, distribution claims, and upcoming relief schedules.</p>
    </div>
  </div>

  <!-- Summary Stats -->
  <div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
      <div class="dash-stat">
        <div class="dash-stat-head">
          <span class="dash-stat-icon" style="background:#EDE9FE;color:#7C3AED;"><i class="fas fa-hand-holding-heart"></i></span>
          <span class="dash-stat-label">Enrolled Programs</span>
        </div>
        <div class="dash-stat-value tabular"><?= count($benefits) ?></div>
        <div class="dash-stat-note">Assistance programs on record</div>
      </div>
    </div>
    <div class="col-sm-6 col-xl-3">
      <div class="dash-stat">
        <div class="dash-stat-head">
          <span class="dash-stat-icon" style="background:#EFF6FF;color:#2563EB;"><i class="fas fa-box-open"></i></span>
          <span class="dash-stat-label">Open Distributions</span>
        </div>
        <div class="dash-stat-value tabular"><?= count($upcomingAid) ?></div>
        <div class="dash-stat-note">Available for pickup now</div>
      </div>
    </div>
    <div class="col-sm-6 col-xl-3">
      <div class="dash-stat">
        <div class="dash-stat-head">
          <span class="dash-stat-icon" style="background:var(--warning-bg);color:var(--warning-fg);"><i class="fas fa-boxes-packing"></i></span>
          <span class="dash-stat-label">Aid Received</span>
        </div>
        <div class="dash-stat-value tabular"><?= count($aid) ?></div>
        <div class="dash-stat-note">Claims recorded for household</div>
      </div>
    </div>
    <div class="col-sm-6 col-xl-3">
      <div class="dash-stat">
        <div class="dash-stat-head">
          <span class="dash-stat-icon" style="background:var(--success-bg);color:var(--success-fg);"><i class="fas fa-peso-sign"></i></span>
          <span class="dash-stat-label">Cash Aid Received</span>
        </div>
        <div class="dash-stat-value tabular"><?= formatCurrency($totalCashReceived) ?></div>
        <div class="dash-stat-note">Total disbursement recorded</div>
      </div>
    </div>
  </div>

  <div class="row g-4">
    <!-- Left Column: Benefit Programs -->
    <div class="col-lg-6">
      <div class="dash-panel h-100">
        <div class="dash-panel-head">
          <div>
            <h3>My Benefit Programs</h3>
            <p>Official assistance programs enrolled under your record</p>
          </div>
        </div>
        <div class="dash-panel-body">
          <?php if (!$benefits): ?>
            <div class="text-center py-5 text-muted">
              <i class="fas fa-hand-holding-heart fa-3x mb-3 text-secondary opacity-50"></i>
              <h6 class="fw-semibold text-dark">No Enrolled Programs</h6>
              <p class="small mb-3">You are not currently enrolled in any barangay benefit programs.</p>
              <p class="form-text small mb-0 text-muted"><i class="fas fa-info-circle me-1"></i>To register for 4Ps, Senior Citizen, PWD, or Solo Parent benefits, please visit the barangay hall with supporting documents.</p>
            </div>
          <?php else: ?>
            <ul class="list-group list-group-flush">
              <?php foreach ($benefits as $b): ?>
              <li class="list-group-item px-0 py-3">
                <div class="d-flex align-items-start justify-content-between gap-2 mb-1">
                  <div>
                    <h6 class="mb-0 fw-bold text-dark"><?= $h($b['name']) ?></h6>
                    <span class="badge bg-light text-secondary border mt-1"><?= $h($b['type']) ?></span>
                  </div>
                  <span class="<?= $benefitStatus[$b['status']] ?? 'badge-status-archived' ?>">
                    <?= ucfirst($h($b['status'])) ?>
                  </span>
                </div>
                <?php if ($b['description']): ?>
                  <p class="small text-muted mb-2"><?= $h($b['description']) ?></p>
                <?php endif; ?>
                <div class="d-flex align-items-center justify-content-between text-muted small pt-1 border-top">
                  <span>Start: <?= $b['start_date'] ? formatDate($b['start_date']) : 'N/A' ?></span>
                  <span>Received: <strong class="text-success"><?= (float)$b['amount_received'] > 0 ? formatCurrency((float)$b['amount_received']) : 'None' ?></strong></span>
                </div>
              </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Right Column: Open Distributions & Aid History -->
    <div class="col-lg-6">
      <!-- Open Distributions -->
      <?php if ($upcomingAid): ?>
      <div class="dash-panel mb-4">
        <div class="dash-panel-head">
          <div>
            <h3>Open Distributions</h3>
            <p>Active aid distributions available for your household</p>
          </div>
        </div>
        <div class="dash-panel-body">
          <ul class="rd-events mb-0">
            <?php foreach ($upcomingAid as $ev): $d = strtotime($ev['event_date']); ?>
            <li>
              <span class="rd-date" aria-hidden="true"><b><?= date('j', $d) ?></b><?= date('M', $d) ?></span>
              <div>
                <strong><?= $h($ev['name']) ?></strong>
                <span class="small text-muted"><?= $h(aidCategories()[$ev['category']] ?? $ev['category']) ?><?= $ev['item_desc'] ? ' &middot; ' . $h($ev['item_desc']) : '' ?></span>
                <div class="mt-1"><span class="badge bg-success-subtle text-success border border-success-subtle">Ready for Claim with Citizen Pass</span></div>
              </div>
            </li>
            <?php endforeach; ?>
          </ul>
        </div>
      </div>
      <?php endif; ?>

      <!-- Historical Claims -->
      <div class="dash-panel">
        <div class="dash-panel-head">
          <div>
            <h3>Aid History</h3>
            <p>Relief packs, medicines, and assistance claimed by your household</p>
          </div>
        </div>
        <div class="dash-panel-body">
          <?php if (!$aid): ?>
            <div class="text-center py-5 text-muted">
              <i class="fas fa-boxes-packing fa-3x mb-3 text-secondary opacity-50"></i>
              <h6 class="fw-semibold text-dark">No Aid Claims Yet</h6>
              <p class="small mb-0">No past distributions or aid releases are recorded for your household.</p>
            </div>
          <?php else: ?>
            <ul class="list-group list-group-flush">
              <?php foreach ($aid as $a): ?>
              <li class="list-group-item px-0 py-3">
                <div class="d-flex align-items-center justify-content-between">
                  <strong><?= $h($a['name']) ?></strong>
                  <span class="badge bg-light text-secondary border"><?= $h(aidCategories()[$a['category']] ?? $a['category']) ?></span>
                </div>
                <div class="text-muted small mt-1">
                  <i class="far fa-calendar-check me-1"></i> Claimed on <?= formatDate($a['created_at']) ?>
                  <?php if ($a['item_desc']): ?>
                    &middot; <?= $h($a['item_desc']) ?>
                  <?php endif; ?>
                </div>
              </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

</div><!-- /.dash -->

<?php require_once __DIR__ . '/includes/footer.php'; ?>

