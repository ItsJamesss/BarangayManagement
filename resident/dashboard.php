<?php
/**
 * DocuNest - Resident Dashboard
 * Admin-styled dashboard for signed-in residents.
 */
$page_title = 'Dashboard';
require_once __DIR__ . '/includes/sidebar.php';

require_once __DIR__ . '/../includes/certificates.php';
require_once __DIR__ . '/../includes/citizen-pass.php';
require_once __DIR__ . '/../includes/aid.php';
require_once __DIR__ . '/../includes/household-qr.php';

// Link an existing resident record action
$linkError = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'link' && !$account['resident_id']) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $linkError = 'Security token mismatch. Please try again.';
    } elseif (trim($_POST['resident_no'] ?? '') === '' || !isValidDate($_POST['date_of_birth'] ?? '')) {
        $linkError = 'Enter your resident number and date of birth.';
    } else {
        $linkError = linkResidentRecord((int)$account['id'], $_POST['resident_no'], $_POST['date_of_birth']);
    }
    if (!$linkError) {
        setFlash('success', 'Your resident record is now linked to your account.');
        redirect(BASE_URL . 'resident/dashboard.php');
    }
}

/* ── Resident record, household, pass, benefits, aid ─────────────────────── */
$household = null;
$activeQr = null;
$dynamicMemberCount = 0;
$members = $benefits = $aid = $upcomingAid = [];
$aidTotal = 0;
$passHtml = $passError = null;

if (!empty($resident['id'])) {
    $rid = (int)$resident['id'];
    $ctx = aidResolveResident($rid);
    $household = $ctx['household'] ?? null;
    $resident['household_no'] = $household['household_no'] ?? null;
    if ($household) {
        $hhId = (int)$household['id'];
        $activeQr = getHouseholdActiveInvitation($hhId);
        $dynamicMemberCount = getHouseholdDynamicMemberCount($hhId);
        $st = $db->prepare("SELECT resident_id, relationship FROM household_members WHERE household_id = ?");
        $st->execute([$household['id']]);
        $rel = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($ctx['members'] as $m) {
            $members[] = [
                'name' => trim($m['first_name'] . ' ' . $m['last_name']),
                'role' => (int)$m['id'] === (int)$household['head_resident_id'] ? 'Head of household' : ($rel[$m['id']] ?? 'Member'),
                'me'   => (int)$m['id'] === $rid,
                'head' => (int)$m['id'] === (int)$household['head_resident_id'],
            ];
        }
        usort($members, fn($a, $b) => $b['head'] <=> $a['head']);
    }

    if ($resident['status'] === 'active') {
        try {
            $passHtml = citizenPassHtml($resident);
        } catch (Throwable $e) {
            error_log('Citizen pass error: ' . $e->getMessage());
            $passError = 'Your Citizen Pass cannot be shown right now. Please try again later or ask at the barangay hall.';
        }
    }

    $st = $db->prepare("SELECT rb.status, rb.amount_received, rb.start_date, bp.name, bp.type
                        FROM resident_benefits rb JOIN benefit_programs bp ON bp.id = rb.benefit_program_id
                        WHERE rb.resident_id = ? ORDER BY rb.created_at DESC");
    $st->execute([$rid]);
    $benefits = $st->fetchAll();

    try {
        $where = "c.override_reason IS NULL AND (c.resident_id = ? OR (c.household_id IS NOT NULL AND c.household_id = ?))";
        $args  = [$rid, $household['id'] ?? 0];
        $st = $db->prepare("SELECT e.name, e.category, e.item_desc, c.created_at FROM aid_claims c JOIN aid_events e ON e.id = c.event_id
                            WHERE $where ORDER BY c.created_at DESC LIMIT 5");
        $st->execute($args);
        $aid = $st->fetchAll();
        $st = $db->prepare("SELECT COUNT(*) FROM aid_claims c WHERE $where");
        $st->execute($args);
        $aidTotal = (int)$st->fetchColumn();

        if ($resident['status'] === 'active') {
            foreach ($db->query("SELECT * FROM aid_events WHERE status = 'open' ORDER BY event_date, id")->fetchAll() as $ev) {
                if (aidCheck($ev, $rid)['state'] === 'ok') $upcomingAid[] = $ev;
            }
        }
    } catch (Exception $e) {}
}

/* ── Certificate requests made from this account ─────────────────────────── */
$requests = [];
try {
    ensureCertificateSchema();
    $st = $db->prepare("SELECT a.reference_no, a.created_at, c.cert_type, c.status, c.fee, c.remarks, c.updated_at
                        FROM resident_account_requests a
                        LEFT JOIN certificate_requests c ON c.reference_no = a.reference_no
                        WHERE a.account_id = ? ORDER BY a.created_at DESC LIMIT 20");
    $st->execute([$account['id']]);
    $requests = $st->fetchAll();
} catch (Exception $e) {}

$announcements = [];
try {
    $announcements = $db->query("SELECT title, category, is_pinned, published_at FROM announcements WHERE status = 'published'
                                 ORDER BY is_pinned DESC, published_at DESC LIMIT 4")->fetchAll();
} catch (Exception $e) {}

/* ── Summary figures and "what to do next" ───────────────────────────────── */
$inProgress = count(array_filter($requests, fn($r) => in_array($r['status'] ?? 'pending', ['pending', 'approved', 'paid'], true)));
$readyCount = count(array_filter($requests, fn($r) => ($r['status'] ?? '') === 'paid'));
$activeBenefits = count(array_filter($benefits, fn($b) => in_array($b['status'], ['approved', 'receiving'], true)));

$todo = [];
if (!$resident) {
    $todo[] = ['primary', 'fa-user-plus', 'Complete your resident registration',
               'Your account is not linked to a resident record yet. Register so the barangay can approve your record and issue your Citizen Pass.',
               BASE_URL . 'register.php', 'Register now'];
} elseif ($resident['status'] === 'pending') {
    $todo[] = ['info', 'fa-hourglass-half', 'Registration waiting for approval',
               'Barangay staff will review your registration. Bring your valid ID when visiting the barangay hall.', null, null];
} elseif ($resident['status'] === 'inactive') {
    $todo[] = ['warning', 'fa-circle-exclamation', 'Your resident record is inactive',
               'Please visit the barangay hall to have your record reactivated.', null, null];
}
foreach ($requests as $r) {
    $name = certificateType((string)$r['cert_type'])['short'] ?? 'Certificate';
    $track = BASE_URL . 'track-request.php?ref=' . urlencode($r['reference_no']);
    if ($r['status'] === 'paid') {
        $todo[] = ['success', 'fa-hand-holding', "Ready to claim: {$name}",
                   "Your certificate ({$r['reference_no']}) is ready. Claim it at the barangay hall with a valid ID.", $track, 'View'];
    } elseif ($r['status'] === 'approved') {
        $fee = (float)$r['fee'];
        $todo[] = ['warning', 'fa-peso-sign', $fee > 0 ? "Pay " . formatCurrency($fee) . " for {$name}" : "{$name} approved",
                   $fee > 0 ? "Your request ({$r['reference_no']}) was approved. Pay the fee at the barangay hall to receive your certificate."
                            : "Your request ({$r['reference_no']}) was approved and is being prepared.", $track, 'View'];
    } elseif ($r['status'] === 'rejected' && strtotime((string)$r['updated_at']) > strtotime('-14 days')) {
        $todo[] = ['danger', 'fa-circle-xmark', "Request not approved: {$name}",
                   $r['remarks'] ? 'Reason: ' . $r['remarks'] : "See the details of {$r['reference_no']}.", $track, 'View'];
    }
}
foreach ($upcomingAid as $ev) {
    $todo[] = ['primary', 'fa-box-open', $ev['name'],
               'You are eligible for this distribution (' . formatDate($ev['event_date']) . ($ev['item_desc'] ? ', ' . $ev['item_desc'] : '')
               . '). Bring your Citizen Pass so staff can scan it.', $passHtml ? '#pass' : null, $passHtml ? 'Show my pass' : null];
}

$certStatuses = certificateStatuses();
$recordStatus = [
    'active'   => ['Active',           'badge-status-active'],
    'pending'  => ['Pending approval', 'badge-status-pending'],
    'inactive' => ['Inactive',         'badge-status-archived'],
];
$benefitStatus = [
    'applied' => 'badge-status-pending', 'approved' => 'badge-status-published', 'receiving' => 'badge-status-active',
    'completed' => 'badge-status-archived', 'terminated' => 'badge-status-rejected',
];
$steps     = ['pending' => 0, 'approved' => 1, 'paid' => 2, 'released' => 3];
$stepNames = ['Received', 'Approved', 'Ready', 'Released'];

$hour     = (int)date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$csrf     = generateCsrfToken();
$h        = fn($s) => htmlspecialchars((string)$s);
?>
<div class="dash">

  <!-- ══ 1. Welcome Hero Banner ══════════════════════════ -->
  <section class="dash-hero" aria-labelledby="dashTitle">
    <div>
      <div class="dash-hero-date"><i class="far fa-calendar" aria-hidden="true"></i><?= date('l, F j, Y') ?></div>
      <h1 id="dashTitle"><?= $greeting ?>, <?= $h($firstName) ?></h1>
      <p class="dash-hero-summary">
        <?php if (!empty($todo)): ?>
          <strong><?= count($todo) ?> <?= count($todo) === 1 ? 'item needs' : 'items need' ?> your attention</strong> today. Start with the cards below.
        <?php else: ?>
          <strong>You're all caught up.</strong> No pending requests or registrations require your action today.
        <?php endif; ?>
      </p>
    </div>
    <div class="dash-hero-actions">
      <a href="<?= BASE_URL ?>resident/request-certificate.php" class="d-btn d-btn-light">
        <i class="fas fa-plus" aria-hidden="true"></i>Request a certificate
      </a>
      <?php if ($passHtml): ?>
      <a href="<?= BASE_URL ?>resident/citizen-pass.php" class="d-btn d-btn-ghost">
        <i class="fas fa-qrcode" aria-hidden="true"></i>My Citizen Pass
      </a>
      <?php endif; ?>
    </div>
  </section>

  <!-- ══ 2. Needs your attention ═════════════════════════ -->
  <section class="dash-section" aria-labelledby="tasksTitle">
    <div class="dash-section-head">
      <div>
        <h2 id="tasksTitle">Needs your attention</h2>
        <p>Work waiting for you. Click a card to open it.</p>
      </div>
    </div>
    <div class="dash-tasks">

      <!-- Card 1: Certificate Requests -->
      <?php $waitingCerts = array_filter($requests, fn($r) => in_array($r['status'] ?? '', ['approved', 'paid'], true)); ?>
      <?php if ($waitingCerts): ?>
      <a href="<?= BASE_URL ?>resident/requests.php" class="dash-task is-waiting">
        <div class="dash-task-top">
          <span class="dash-task-icon" aria-hidden="true"><i class="fas fa-file-signature"></i></span>
          <span class="dash-task-count tabular"><?= count($waitingCerts) ?></span>
        </div>
        <span class="dash-task-label"><?= count($waitingCerts) === 1 ? 'Certificate request ready or waiting for payment' : count($waitingCerts) . ' requests waiting for payment or claim' ?></span>
        <span class="dash-task-cta"><span class="dash-task-cta-text">Review requests</span> <i class="fas fa-arrow-right" aria-hidden="true"></i></span>
      </a>
      <?php else: ?>
      <a href="<?= BASE_URL ?>resident/request-certificate.php" class="dash-task is-clear">
        <div class="dash-task-top">
          <span class="dash-task-icon" aria-hidden="true"><i class="fas fa-check"></i></span>
          <span class="dash-task-count tabular">0</span>
        </div>
        <span class="dash-task-label">No certificate requests waiting</span>
        <span class="dash-task-cta"><span class="dash-task-cta-text">Request certificate</span> <i class="fas fa-arrow-right" aria-hidden="true"></i></span>
      </a>
      <?php endif; ?>

      <!-- Card 2: Resident Registration / Record status -->
      <?php if ($resident && $resident['status'] === 'active'): ?>
      <a href="<?= BASE_URL ?>resident/citizen-pass.php" class="dash-task is-clear">
        <div class="dash-task-top">
          <span class="dash-task-icon" aria-hidden="true"><i class="fas fa-check"></i></span>
          <span class="dash-task-count tabular">0</span>
        </div>
        <span class="dash-task-label">Resident record active &middot; <?= $h($resident['resident_no']) ?></span>
        <span class="dash-task-cta"><span class="dash-task-cta-text">View Citizen Pass</span> <i class="fas fa-arrow-right" aria-hidden="true"></i></span>
      </a>
      <?php elseif ($resident && $resident['status'] === 'pending'): ?>
      <a href="#record" class="dash-task is-waiting">
        <div class="dash-task-top">
          <span class="dash-task-icon" aria-hidden="true"><i class="fas fa-hourglass-half"></i></span>
          <span class="dash-task-count tabular">1</span>
        </div>
        <span class="dash-task-label">Registration waiting for barangay approval</span>
        <span class="dash-task-cta"><span class="dash-task-cta-text">Check details</span> <i class="fas fa-arrow-right" aria-hidden="true"></i></span>
      </a>
      <?php else: ?>
      <a href="<?= BASE_URL ?>register.php" class="dash-task is-waiting">
        <div class="dash-task-top">
          <span class="dash-task-icon" aria-hidden="true"><i class="fas fa-user-plus"></i></span>
          <span class="dash-task-count tabular">1</span>
        </div>
        <span class="dash-task-label">Complete your resident registration</span>
        <span class="dash-task-cta"><span class="dash-task-cta-text">Register now</span> <i class="fas fa-arrow-right" aria-hidden="true"></i></span>
      </a>
      <?php endif; ?>

      <!-- Card 3: Aid Distributions -->
      <?php if ($upcomingAid): ?>
      <a href="<?= BASE_URL ?>resident/benefits.php" class="dash-task is-waiting">
        <div class="dash-task-top">
          <span class="dash-task-icon" aria-hidden="true"><i class="fas fa-box-open"></i></span>
          <span class="dash-task-count tabular"><?= count($upcomingAid) ?></span>
        </div>
        <span class="dash-task-label"><?= count($upcomingAid) === 1 ? 'Aid distribution open for your household' : count($upcomingAid) . ' distributions open right now' ?></span>
        <span class="dash-task-cta"><span class="dash-task-cta-text">View aid details</span> <i class="fas fa-arrow-right" aria-hidden="true"></i></span>
      </a>
      <?php else: ?>
      <a href="<?= BASE_URL ?>resident/benefits.php" class="dash-task is-clear">
        <div class="dash-task-top">
          <span class="dash-task-icon" aria-hidden="true"><i class="fas fa-check"></i></span>
          <span class="dash-task-count tabular">0</span>
        </div>
        <span class="dash-task-label">No aid distribution open</span>
        <span class="dash-task-cta"><span class="dash-task-cta-text">View benefits</span> <i class="fas fa-arrow-right" aria-hidden="true"></i></span>
      </a>
      <?php endif; ?>

    </div>
  </section>

  <!-- ══ 3. Barangay at a glance / My Overview ═══════════ -->
  <section class="dash-section" aria-labelledby="statsTitle">
    <div class="dash-section-head">
      <div>
        <h2 id="statsTitle">Barangay at a glance</h2>
        <p>Active records as of today.</p>
      </div>
    </div>
    <div class="dash-stats">

      <!-- Stat 1: Requests in Progress -->
      <a href="<?= BASE_URL ?>resident/requests.php" class="dash-stat dash-stat-link">
        <div class="dash-stat-head">
          <span class="dash-stat-icon" aria-hidden="true"><i class="fas fa-file-lines"></i></span>
          <span class="dash-stat-label">In progress</span>
          <i class="fas fa-chevron-right dash-stat-chev" aria-hidden="true"></i>
        </div>
        <div class="dash-stat-value tabular"><?= number_format($inProgress) ?></div>
        <div class="dash-stat-note">Certificate requests being processed</div>
      </a>

      <!-- Stat 2: Ready to Claim -->
      <a href="<?= BASE_URL ?>resident/requests.php" class="dash-stat dash-stat-link">
        <div class="dash-stat-head">
          <span class="dash-stat-icon" aria-hidden="true" style="background:var(--success-bg);color:var(--success-fg);"><i class="fas fa-hand-holding"></i></span>
          <span class="dash-stat-label">Ready to claim</span>
          <i class="fas fa-chevron-right dash-stat-chev" aria-hidden="true"></i>
        </div>
        <div class="dash-stat-value tabular"><?= number_format($readyCount) ?></div>
        <div class="dash-stat-note"><?= $readyCount > 0 ? 'Ready for pickup at hall' : 'No certificates to pick up' ?></div>
      </a>

      <!-- Stat 3: Active Benefits -->
      <a href="<?= BASE_URL ?>resident/benefits.php" class="dash-stat dash-stat-link">
        <div class="dash-stat-head">
          <span class="dash-stat-icon" aria-hidden="true" style="background:#EDE9FE;color:#7C3AED;"><i class="fas fa-hand-holding-heart"></i></span>
          <span class="dash-stat-label">Active benefits</span>
          <i class="fas fa-chevron-right dash-stat-chev" aria-hidden="true"></i>
        </div>
        <div class="dash-stat-value tabular"><?= number_format($activeBenefits) ?></div>
        <div class="dash-stat-note">Enrolled assistance programs</div>
      </a>

      <!-- Stat 4: Aid Received -->
      <a href="<?= BASE_URL ?>resident/benefits.php" class="dash-stat dash-stat-link">
        <div class="dash-stat-head">
          <span class="dash-stat-icon" aria-hidden="true" style="background:var(--warning-bg);color:var(--warning-fg);"><i class="fas fa-box-open"></i></span>
          <span class="dash-stat-label">Aid received</span>
          <i class="fas fa-chevron-right dash-stat-chev" aria-hidden="true"></i>
        </div>
        <div class="dash-stat-value tabular"><?= number_format($aidTotal) ?></div>
        <div class="dash-stat-note">Relief packages and aid claimed</div>
      </a>

    </div>
  </section>

  <!-- ══ 4. Detailed Content Grid ════════════════════════ -->
  <div class="row g-4 mt-2">

    <!-- Left Column: Primary Services -->
    <div class="col-lg-8">

      <!-- Certificate Requests Panel -->
      <div class="dash-panel mb-4" id="requests">
        <div class="dash-panel-head">
          <div>
            <h3>My certificate requests</h3>
            <p>Requests you submitted while signed in</p>
          </div>
          <a href="<?= BASE_URL ?>request-certificate.php" class="d-btn d-btn-light" style="min-height:40px;padding:0 16px;font-size:0.875rem;">
            <i class="fas fa-plus"></i> New request
          </a>
        </div>
        <div class="dash-panel-body">
          <?php if (!$requests): ?>
            <div class="dash-empty">
              <span class="ic ok" aria-hidden="true"><i class="fas fa-file-circle-plus"></i></span>
              <strong>No certificate requests yet</strong>
              <p class="text-muted small mb-3">Request barangay clearances, indigency, residency, or business permits online.</p>
              <a href="<?= BASE_URL ?>request-certificate.php" class="d-btn d-btn-outline">Request your first certificate</a>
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
                  <?php if ((float)($r['fee'] ?? 0) > 0): ?><span class="text-muted small">Fee: <?= formatCurrency((float)$r['fee']) ?></span><?php else: ?><span class="text-muted small"><?= $r['status'] ? 'Free of charge' : '' ?></span><?php endif; ?>
                  <a href="<?= BASE_URL ?>track-request.php?ref=<?= urlencode($r['reference_no']) ?>" class="small fw-semibold text-primary">View details <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
                </div>
              </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>
      </div>

      <!-- Benefits and Aid History Panel -->
      <div class="dash-panel mb-4" id="benefits">
        <div class="dash-panel-head">
          <div>
            <h3>Benefits &amp; Aid History</h3>
            <p>Your assistance programs and distribution claims</p>
          </div>
        </div>
        <div class="dash-panel-body">
          <div class="row g-4">
            <div class="col-md-6">
              <h6 class="fw-bold mb-3"><i class="fas fa-hand-holding-heart me-2 text-primary"></i>My benefit programs</h6>
              <?php if (!$benefits): ?>
                <p class="text-muted small mb-0">You are not enrolled in any benefit programs.</p>
              <?php else: ?>
                <ul class="list-group list-group-flush small">
                  <?php foreach ($benefits as $b): ?>
                  <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                    <div>
                      <strong><?= $h($b['name']) ?></strong>
                      <?php if ((float)$b['amount_received'] > 0): ?><br><span class="text-muted"><?= formatCurrency((float)$b['amount_received']) ?> received</span><?php endif; ?>
                    </div>
                    <span class="<?= $benefitStatus[$b['status']] ?? 'badge-status-archived' ?>"><?= ucfirst($b['status']) ?></span>
                  </li>
                  <?php endforeach; ?>
                </ul>
              <?php endif; ?>
            </div>
            <div class="col-md-6">
              <h6 class="fw-bold mb-3"><i class="fas fa-box-open me-2 text-warning"></i>Aid claims on record</h6>
              <?php if (!$aid): ?>
                <p class="text-muted small mb-0">No aid releases recorded for your account.</p>
              <?php else: ?>
                <ul class="list-group list-group-flush small">
                  <?php foreach ($aid as $a): ?>
                  <li class="list-group-item px-0">
                    <strong><?= $h($a['name']) ?></strong>
                    <div class="text-muted"><?= formatDate($a['created_at']) ?><?= $a['item_desc'] ? ' &middot; ' . $h($a['item_desc']) : '' ?></div>
                  </li>
                  <?php endforeach; ?>
                </ul>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>

      <!-- Resident Record Panel -->
      <div class="dash-panel" id="record">
        <div class="dash-panel-head">
          <div>
            <h3>My resident record</h3>
            <p>Official information kept by Barangay Mahayahay</p>
          </div>
          <?php if ($resident): ?>
            <span class="<?= $recordStatus[$resident['status']][1] ?? 'badge-status-active' ?>">
              <?= $recordStatus[$resident['status']][0] ?? 'Active' ?>
            </span>
          <?php endif; ?>
        </div>
        <div class="dash-panel-body">
          <?php if ($resident): ?>
            <dl class="rd-record">
              <div><dt>Full name</dt><dd><?= $h(trim($resident['first_name'] . ' ' . ($resident['middle_name'] ?? '') . ' ' . $resident['last_name'] . ' ' . ($resident['suffix'] ?? ''))) ?></dd></div>
              <div><dt>Resident number</dt><dd class="mono fw-bold text-primary"><?= $h($resident['resident_no']) ?></dd></div>
              <div><dt>Date of birth</dt><dd><?= formatDate($resident['date_of_birth']) ?><?= $resident['date_of_birth'] ? ' (' . getAge($resident['date_of_birth']) . ' yrs)' : '' ?></dd></div>
              <div><dt>Sex &middot; Civil status</dt><dd><?= $h($resident['gender']) ?> &middot; <?= $h($resident['civil_status']) ?></dd></div>
              <div><dt>Purok</dt><dd><?= $h($resident['purok_name'] ?? 'N/A') ?></dd></div>
              <div><dt>Address</dt><dd><?= $h($resident['address'] ?? 'N/A') ?></dd></div>
              <div><dt>Contact number</dt><dd><?= $h($resident['contact_number'] ?: 'Not provided') ?></dd></div>
              <div><dt>Voter status</dt><dd><?= $h($resident['voter_status'] ?? 'N/A') ?></dd></div>
            </dl>
            <?php
              $cats = array_keys(array_filter(['PWD' => $resident['is_pwd'], 'Senior Citizen' => $resident['is_senior'],
                                               '4Ps' => $resident['is_4ps'], 'Solo Parent' => $resident['is_solo_parent'] ?? 0]));
            ?>
            <?php if ($cats): ?>
              <div class="mt-3"><?php foreach ($cats as $c): ?><span class="badge-status-published me-1"><?= $c ?></span><?php endforeach; ?></div>
            <?php endif; ?>
            <p class="form-text mt-3 mb-0 text-muted"><i class="fas fa-circle-info me-1" aria-hidden="true"></i>To update or correct official details, visit the barangay hall with a government ID.</p>
          <?php else: ?>
            <div class="rd-record-empty">
              <div>
                <div class="form-label mb-0">Your resident number</div>
                <div class="mono fs-5 fw-bold text-primary"><?= $h($account['resident_no']) ?></div>
                <p class="small text-muted mt-1 mb-3">Assigned automatically. Your record will use this number when you register.</p>
                <a href="<?= BASE_URL ?>register.php" class="d-btn d-btn-light"><i class="fas fa-user-plus me-1" aria-hidden="true"></i>Register as resident</a>
              </div>
              <div class="mt-4 pt-3 border-top">
                <div class="fw-bold mb-1">Already registered at the barangay hall?</div>
                <p class="small text-muted mb-2">Enter the number on your existing physical record to link it directly.</p>
                <?php if ($linkError): ?><div class="alert alert-danger py-2 small"><?= $h($linkError) ?></div><?php endif; ?>
                <form method="POST" class="row g-2">
                  <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
                  <input type="hidden" name="action" value="link">
                  <div class="col-sm-6">
                    <label class="form-label small mb-1" for="resident_no">Resident number</label>
                    <input type="text" id="resident_no" name="resident_no" class="form-control form-control-sm mono text-uppercase" placeholder="RES-2026-00001" required value="<?= $h($_POST['resident_no'] ?? '') ?>">
                  </div>
                  <div class="col-sm-6">
                    <label class="form-label small mb-1" for="date_of_birth">Date of birth</label>
                    <input type="date" id="date_of_birth" name="date_of_birth" class="form-control form-control-sm" max="<?= date('Y-m-d') ?>" required value="<?= $h($_POST['date_of_birth'] ?? '') ?>">
                  </div>
                  <div class="col-12"><button type="submit" class="d-btn d-btn-outline" style="min-height:38px;padding:0 16px;">Link my record</button></div>
                </form>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </div>

    </div>

    <!-- Right Column: Pass, Household & Announcements -->
    <div class="col-lg-4">

      <!-- Citizen Pass Panel -->
      <div class="dash-panel mb-4" id="pass">
        <div class="dash-panel-head">
          <div>
            <h3>MY CITIZEN PASS</h3>
            <p>Digital resident credential</p>
          </div>
          <?php if ($passHtml): ?>
            <div class="d-flex gap-2">
              <button type="button" class="d-btn d-btn-outline" data-bs-toggle="modal" data-bs-target="#citizenPassViewModal" style="min-height:36px;padding:0 14px;font-size:0.8rem;">
                <i class="fas fa-expand me-1"></i> View
              </button>
              <button type="button" class="d-btn d-btn-outline" data-bs-toggle="modal" data-bs-target="#citizenPassPrintModal" style="min-height:36px;padding:0 14px;font-size:0.8rem;">
                <i class="fas fa-print me-1"></i> Print
              </button>
            </div>
          <?php endif; ?>
        </div>
        <div class="dash-panel-body">
          <?php if ($passHtml): ?>
            <div class="cp-open" role="button" tabindex="0" data-bs-toggle="modal" data-bs-target="#citizenPassViewModal" aria-label="View your Citizen Pass full screen" title="Tap to view full screen">
              <?= $passHtml ?>
            </div>
            <p class="form-text mt-3 mb-0 text-muted text-center small">Show this QR pass at assemblies, aid distributions, and the health center.</p>
          <?php elseif ($passError): ?>
            <p class="text-muted small mb-0"><?= $h($passError) ?></p>
          <?php else: ?>
            <div class="text-center py-4 text-muted">
              <i class="fas fa-id-card-clip fa-3x mb-3 text-secondary opacity-50"></i>
              <p class="small mb-0">Your pass will appear here once the barangay approves your resident record.</p>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Household Panel -->
      <?php if ($household): ?>
      <div class="dash-panel mb-4" id="household">
        <div class="dash-panel-head d-flex justify-content-between align-items-center">
          <div>
            <h3>My household</h3>
            <p class="mono mb-0"># <?= $h($household['household_no']) ?></p>
          </div>
          <?php if ($activeQr): ?>
            <button type="button" class="d-btn d-btn-outline" data-bs-toggle="modal" data-bs-target="#dashHouseholdQrModal" style="min-height:36px;padding:0 12px;font-size:0.8rem;">
              <i class="fas fa-qrcode me-1"></i>QR Code
            </button>
          <?php endif; ?>
        </div>
        <div class="dash-panel-body">
          <?php if ($activeQr): ?>
            <div class="d-flex align-items-center gap-3 p-3 bg-light rounded mb-3 border">
              <div id="dashHhQrThumb" class="bg-white p-1 rounded border shadow-sm" style="width:72px;height:72px;display:flex;align-items:center;justify-content:center;"></div>
              <div class="small flex-grow-1">
                <div class="fw-bold text-dark">Household QR Invitation</div>
                <div class="text-muted" style="font-size:0.8rem;">Invite children & family members to join #<?= $h($household['household_no']) ?>.</div>
                <div class="mt-1 d-flex gap-2">
                  <a href="javascript:void(0)" onclick="downloadDashHhQr()" class="text-primary fw-semibold" style="font-size:0.8rem;"><i class="fas fa-download me-1"></i>Save PNG</a>
                  <a href="javascript:void(0)" onclick="printDashHhSheet()" class="text-dark fw-semibold" style="font-size:0.8rem;"><i class="fas fa-print me-1"></i>Print</a>
                  <a href="<?= BASE_URL ?>resident/household.php" class="text-secondary" style="font-size:0.8rem;"><i class="fas fa-arrow-right me-1"></i>Details</a>
                </div>
              </div>
            </div>
          <?php endif; ?>

          <ul class="rd-members mb-0">
            <?php foreach ($members as $m): ?>
            <li>
              <span class="rd-member-avatar<?= $m['head'] ? ' is-head' : '' ?>" aria-hidden="true"><?= $h(mb_strtoupper(mb_substr($m['name'], 0, 1))) ?></span>
              <div>
                <strong><?= $h($m['name']) ?><?= $m['me'] ? ' <span class="text-muted fw-normal">(you)</span>' : '' ?></strong>
                <span class="small text-muted"><?= $h($m['role']) ?></span>
              </div>
            </li>
            <?php endforeach; ?>
          </ul>
        </div>
      </div>
      <?php endif; ?>

      <!-- Upcoming Aid Distributions for Resident -->
      <?php if ($upcomingAid): ?>
      <div class="dash-panel mb-4" id="aid">
        <div class="dash-panel-head">
          <div>
            <h3>Upcoming distributions</h3>
            <p>Open aid events for your household</p>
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
              </div>
            </li>
            <?php endforeach; ?>
          </ul>
        </div>
      </div>
      <?php endif; ?>

      <!-- Latest Announcements -->
      <div class="dash-panel mb-4" id="announcements">
        <div class="dash-panel-head">
          <div>
            <h3>Latest announcements</h3>
            <p>Official community notices</p>
          </div>
        </div>
        <div class="dash-panel-body">
          <?php if (!$announcements): ?>
            <p class="text-muted small mb-0">No announcements posted at this time.</p>
          <?php else: ?>
            <div class="link-list">
              <?php foreach ($announcements as $an): ?>
                <a href="<?= BASE_URL ?>#announcements" target="_blank">
                  <span>
                    <?php if ($an['is_pinned']): ?><i class="fas fa-thumbtack text-warning me-1" aria-label="Pinned"></i><?php endif; ?><?= $h($an['title']) ?>
                    <br><small class="text-muted fw-normal"><?= $h($an['category'] ?: 'General') ?> &middot; <?= formatDate($an['published_at']) ?></small>
                  </span>
                  <i class="fas fa-chevron-right text-muted"></i>
                </a>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Account Summary Card -->
      <div class="dash-panel">
        <div class="dash-panel-head">
          <div>
            <h3>Account details</h3>
            <p>Portal login information</p>
          </div>
          <a href="<?= BASE_URL ?>resident/account.php" class="d-btn d-btn-outline" style="min-height:36px;padding:0 12px;font-size:0.8rem;">
            <i class="fas fa-gear me-1"></i> Edit
          </a>
        </div>
        <div class="dash-panel-body">
          <ul class="info-list mb-0">
            <li><i class="fas fa-user" aria-hidden="true"></i><span><?= $h($account['full_name']) ?></span></li>
            <li><i class="fas fa-at" aria-hidden="true"></i><span class="mono"><?= $h($account['username']) ?></span></li>
            <?php if ($account['email']): ?><li><i class="fas fa-envelope" aria-hidden="true"></i><span><?= $h($account['email']) ?></span></li><?php endif; ?>
            <li><i class="fas fa-calendar" aria-hidden="true"></i><span>Member since <?= formatDate($account['created_at']) ?></span></li>
          </ul>
        </div>
      </div>

    </div>

  </div><!-- /.row -->

</div><!-- /.dash -->

<?php if ($passHtml): ?>
<!-- Citizen Pass full-screen view (large card + QR for scanning) -->
<style>
  .cp-open { cursor: zoom-in; border-radius: 12px; }
  .cp-open:focus-visible { outline: 2px solid #2563EB; outline-offset: 4px; }
  #citizenPassViewModal .modal-content { background: #0F172A; color: #E2E8F0; border: 0; }
  #citizenPassViewModal .modal-header, #citizenPassViewModal .modal-footer { border-color: rgba(255,255,255,.08); }
  #citizenPassViewModal .modal-body { display: flex; align-items: center; justify-content: center; padding: 16px; }
  /* Card scales with its width (citizen-pass.css uses cqw), so fit it to the screen keeping ID-1 proportions */
  #modalViewCardSlot { width: min(100%, calc((100vh - 170px) * 3.375 / 2.125), 1000px); }
  #modalViewCardSlot .cp-card { box-shadow: 0 20px 60px rgba(0,0,0,.45); }
</style>
<div class="modal fade" id="citizenPassViewModal" tabindex="-1" aria-labelledby="citizenPassViewTitle" aria-hidden="true">
  <div class="modal-dialog modal-fullscreen">
    <div class="modal-content">
      <div class="modal-header px-4 py-3">
        <h5 class="modal-title fw-bold mb-0 text-white" id="citizenPassViewTitle" style="font-size:1.05rem;"><i class="fas fa-id-card me-2"></i>My Citizen Pass</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div id="modalViewCardSlot"></div>
      </div>
      <div class="modal-footer px-4 py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <small style="color:#94A3B8;"><i class="fas fa-sun me-1"></i>Turn up your screen brightness so the QR code scans easily.</small>
        <button type="button" class="btn btn-light btn-sm px-3 fw-semibold" onclick="printCitizenPassPopup()">
          <i class="fas fa-print me-1"></i>Print Pass
        </button>
      </div>
    </div>
  </div>
</div>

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

      <div class="modal-footer bg-light border-top py-3 px-4 d-flex justify-content-between align-items-center">
        <button type="button" class="btn btn-outline-secondary btn-sm px-3" data-bs-dismiss="modal">
          <i class="fas fa-times me-1"></i>Close
        </button>
        <button type="button" class="btn btn-primary btn-sm px-4 fw-semibold" id="btnPrintPassNow" onclick="printCitizenPassPopup()">
          <i class="fas fa-print me-1"></i>Print Pass
        </button>
      </div>
    </div>
  </div>
</div>

<script src="<?= BASE_URL ?>assets/vendor/qrcode/qrcode.min.js"></script>
<?= citizenPassScript() ?>
<script>
/** Copy the dashboard's pass card (including its QR code) into a modal slot. */
function mirrorCitizenPass(slot) {
  const orig = document.querySelector('#pass .cp-wrap');
  if (!orig || !slot) return;
  slot.innerHTML = orig.outerHTML;
  const origQr = orig.querySelector('.cp-qr');
  const modalQr = slot.querySelector('.cp-qr');
  if (!origQr || !modalQr) return;
  const img = origQr.querySelector('img');
  const canvas = origQr.querySelector('canvas');
  if (img && img.src) {
    modalQr.innerHTML = '<img src="' + img.src + '" style="width:100%;height:100%;image-rendering:pixelated;" alt="QR Code">';
  } else if (canvas) {
    modalQr.innerHTML = '<img src="' + canvas.toDataURL() + '" style="width:100%;height:100%;image-rendering:pixelated;" alt="QR Code">';
  } else if (typeof QRCode !== 'undefined' && modalQr.dataset.text) {
    modalQr.innerHTML = '';
    new QRCode(modalQr, { text: modalQr.dataset.text, width: 512, height: 512, correctLevel: QRCode.CorrectLevel.M });
  }
}

document.addEventListener('DOMContentLoaded', function () {
  // Full-screen view: a sharper QR is drawn for the large card
  const viewEl = document.getElementById('citizenPassViewModal');
  if (viewEl) {
    viewEl.addEventListener('show.bs.modal', function () {
      const slot = document.getElementById('modalViewCardSlot');
      mirrorCitizenPass(slot);
      const qr = slot && slot.querySelector('.cp-qr');
      if (qr && qr.dataset.text && typeof QRCode !== 'undefined') {
        qr.innerHTML = '';
        new QRCode(qr, { text: qr.dataset.text, width: 512, height: 512, correctLevel: QRCode.CorrectLevel.M });
      }
    });
  }
  // The card itself opens the full view with Enter / Space too
  document.querySelectorAll('.cp-open').forEach(el => el.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); el.click(); }
  }));

  const modalEl = document.getElementById('citizenPassPrintModal');
  if (modalEl) {
    modalEl.addEventListener('show.bs.modal', function () {
      mirrorCitizenPass(document.getElementById('modalPrintCardSlot'));
    });

    // Auto-open modal if URL has ?open_pass=1 or #print-pass
    if (window.location.search.includes('open_pass=1') || window.location.hash === '#print-pass') {
      if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    }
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

<?php if ($household && $activeQr): ?>
<!-- Household QR Code Modal on Dashboard -->
<div class="modal fade" id="dashHouseholdQrModal" tabindex="-1" aria-labelledby="dashHhModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" style="max-width: 420px;">
    <div class="modal-content border-0 shadow-lg" style="border-radius: 16px; overflow: hidden;">
      <div class="modal-header bg-primary text-white py-3 px-4">
        <h5 class="modal-title fs-6 fw-bold" id="dashHhModalTitle">
          <i class="fas fa-qrcode me-2"></i>Household QR Invitation
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body p-4 text-center">
        <div class="badge bg-primary-subtle text-primary border border-primary-subtle px-3 py-1 mb-2 font-monospace fs-6">
          <?= $h($household['household_no']) ?>
        </div>
        <p class="small text-muted mb-3">
          Family members can scan this QR code or click the invitation link to join this household.
        </p>

        <div id="dashModalQrContainer" class="d-flex justify-content-center my-3 p-3 bg-light rounded border"></div>

        <div class="input-group input-group-sm mb-3">
          <input type="text" class="form-control font-monospace" id="dashInviteLinkInput" value="<?= $h($activeQr['join_url']) ?>" readonly>
          <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(document.getElementById('dashInviteLinkInput').value); alert('Invitation link copied!');">
            <i class="fas fa-copy"></i>
          </button>
        </div>

        <div class="d-flex justify-content-center gap-2">
          <button type="button" class="btn btn-primary btn-sm" onclick="downloadDashHhQr()">
            <i class="fas fa-download me-1"></i>Download PNG
          </button>
          <button type="button" class="btn btn-outline-dark btn-sm" onclick="printDashHhSheet()">
            <i class="fas fa-print me-1"></i>Print Sheet
          </button>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Hidden Household Sheet for Printing -->
<div id="dashPrintSheet" style="display:none;">
  <div style="font-family:'Segoe UI',sans-serif;padding:30px;text-align:center;max-width:600px;margin:0 auto;border:2px solid #0f172a;border-radius:12px;">
    <div style="font-size:14px;color:#64748b;text-transform:uppercase;letter-spacing:1px;font-weight:600;">Republic of the Philippines &middot; Province of Surigao del Sur</div>
    <div style="font-size:22px;font-weight:800;color:#0f172a;margin-top:4px;">BARANGAY MAHAYAHAY</div>
    <div style="font-size:13px;color:#475569;margin-bottom:18px;">Official DocuNest E-Record Registry</div>
    <hr style="border:0;border-top:2px solid #cbd5e1;margin:16px 0;">
    <div style="font-size:12px;color:#64748b;text-transform:uppercase;font-weight:700;">Official Household Invitation</div>
    <div style="font-size:28px;font-weight:900;font-family:monospace;color:#2563eb;margin:8px 0;"><?= $h($household['household_no']) ?></div>
    <div style="font-size:15px;color:#1e293b;margin-bottom:12px;">Head of Family: <strong><?= $h($members[0]['name'] ?? 'Designated Head') ?></strong></div>
    <div style="font-size:14px;color:#64748b;margin-bottom:20px;"><?= $h($household['address'] ?: 'Barangay Mahayahay') ?>, <?= $h($resident['purok_name'] ?? 'Mahayahay') ?></div>
    
    <div id="dashPrintQrTarget" style="display:inline-block;padding:12px;background:#fff;border:1px solid #e2e8f0;border-radius:8px;"></div>
    
    <div style="margin-top:20px;font-size:13px;color:#334155;line-height:1.5;">
      <strong>Instructions for Family Members:</strong><br>
      1. Open your smartphone camera or visit <code><?= $h(BASE_URL) ?></code><br>
      2. Scan this QR code to join this household registry.<br>
      3. Your identity will be verified against the official barangay records.
    </div>
    <div style="margin-top:20px;font-size:11px;color:#94a3b8;">
      Generated on <?= date('F j, Y') ?> &middot; Valid until <?= formatDate($activeQr['expires_at']) ?> &middot; DocuNest System
    </div>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  const dashHhUrl = <?= json_encode($activeQr['join_url']) ?>;
  const thumbEl = document.getElementById('dashHhQrThumb');
  if (thumbEl && typeof QRCode !== 'undefined') {
    new QRCode(thumbEl, { text: dashHhUrl, width: 64, height: 64, correctLevel: QRCode.CorrectLevel.M });
  }

  const modalQrEl = document.getElementById('dashModalQrContainer');
  if (modalQrEl && typeof QRCode !== 'undefined') {
    new QRCode(modalQrEl, { text: dashHhUrl, width: 220, height: 220, correctLevel: QRCode.CorrectLevel.M });
  }

  const printQrEl = document.getElementById('dashPrintQrTarget');
  if (printQrEl && typeof QRCode !== 'undefined') {
    new QRCode(printQrEl, { text: dashHhUrl, width: 200, height: 200, correctLevel: QRCode.CorrectLevel.M });
  }
});

function downloadDashHhQr() {
  const container = document.getElementById('dashModalQrContainer') || document.getElementById('dashHhQrThumb');
  if (!container) return;
  const canvas = container.querySelector('canvas');
  const img = container.querySelector('img');
  let dataUrl = canvas ? canvas.toDataURL('image/png') : (img ? img.src : '');
  if (dataUrl) {
    const a = document.createElement('a');
    a.href = dataUrl;
    a.download = 'Household-<?= $household['household_no'] ?? 'QR' ?>.png';
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
  }
}

function printDashHhSheet() {
  const content = document.getElementById('dashPrintSheet').innerHTML;
  const win = window.open('', '_blank');
  win.document.write('<html><head><title>Household QR Sheet</title></head><body style="margin:20px;">' + content + '</body></html>');
  win.document.close();
  setTimeout(() => { win.print(); }, 400);
}
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
