<?php
/**
 * DocuNest - Admin Dashboard  v4.0 (styles: assets/css/dashboard.css)
 */
$page_title = 'Dashboard';
require_once __DIR__ . '/includes/sidebar.php';

$db = getDB();

// ── Stats ─────────────────────────────────────────────────
$totalResidents   = (int)$db->query("SELECT COUNT(*) FROM residents WHERE status='active'")->fetchColumn();
$totalHouseholds  = (int)$db->query("SELECT COUNT(*) FROM households WHERE status='active'")->fetchColumn();
$pendingResidents = (int)$db->query("SELECT COUNT(*) FROM residents WHERE status='pending'")->fetchColumn();
$totalPuroks      = (int)$db->query("SELECT COUNT(*) FROM puroks")->fetchColumn();
$activePrograms   = (int)$db->query("SELECT COUNT(*) FROM benefit_programs WHERE status='active'")->fetchColumn();
$publishedAnns    = (int)$db->query("SELECT COUNT(*) FROM announcements WHERE status='published'")->fetchColumn();
$totalUsers       = (int)$db->query("SELECT COUNT(*) FROM users WHERE status='active'")->fetchColumn();
$thisMonthReg     = (int)$db->query("SELECT COUNT(*) FROM residents WHERE created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')")->fetchColumn();
$lastMonthReg     = (int)$db->query("SELECT COUNT(*) FROM residents WHERE created_at >= DATE_FORMAT(NOW() - INTERVAL 1 MONTH, '%Y-%m-01') AND created_at < DATE_FORMAT(NOW(), '%Y-%m-01')")->fetchColumn();
$verifiedResidents   = (int)$db->query("SELECT COUNT(*) FROM residents WHERE status='active' AND user_id IS NOT NULL")->fetchColumn();
// ── Population charts: each scans every resident/household, so they are shared for a minute ──
extract(cacheRemember('dashboard_charts', 60, function () use ($db) {
    $hhBrackets = ['1–2' => 0, '3–4' => 0, '5–6' => 0, '7+' => 0];
    $hhDistRows = $db->query("SELECT h.id, COUNT(DISTINCT m.resident_id) as member_count
                              FROM households h
                              LEFT JOIN (
                                  SELECT household_id, resident_id FROM household_members
                                  UNION
                                  SELECT id AS household_id, head_resident_id AS resident_id FROM households WHERE head_resident_id IS NOT NULL
                              ) m ON m.household_id = h.id
                              WHERE h.status = 'active'
                              GROUP BY h.id");
    $hhBracketTotal = 0;
    foreach ($hhDistRows as $row) {
        $mc = (int)$row['member_count'];
        if ($mc <= 2) $hhBrackets['1–2']++;
        elseif ($mc <= 4) $hhBrackets['3–4']++;
        elseif ($mc <= 6) $hhBrackets['5–6']++;
        else $hhBrackets['7+']++;
        $hhBracketTotal++;
    }
    return [
        'unassignedResidents' => (int)$db->query("SELECT COUNT(*) FROM residents r WHERE r.status='active' AND r.id NOT IN (SELECT head_resident_id FROM households WHERE status='active' AND head_resident_id IS NOT NULL) AND r.id NOT IN (SELECT resident_id FROM household_members)")->fetchColumn(),
        'genderData'     => $db->query("SELECT gender, COUNT(*) as cnt FROM residents WHERE status='active' GROUP BY gender")->fetchAll(),
        'purokData'      => $db->query("SELECT p.name, COUNT(r.id) as cnt FROM puroks p LEFT JOIN residents r ON r.purok_id=p.id AND r.status='active' GROUP BY p.id ORDER BY cnt DESC")->fetchAll(),
        'houseTypeData'  => $db->query("SELECT COALESCE(NULLIF(house_type, ''), 'Not specified') as house_type, COUNT(*) as cnt FROM households WHERE status='active' GROUP BY house_type ORDER BY cnt DESC")->fetchAll(),
        'hhBrackets'     => $hhBrackets,
        'hhBracketTotal' => $hhBracketTotal,
    ];
}));

// ── Charts data ───────────────────────────────────────────
$genderLabels = array_column($genderData, 'gender');
$genderValues = array_column($genderData, 'cnt');

$purokLabels = array_column($purokData, 'name');
$purokValues = array_column($purokData, 'cnt');

$monthlyData   = $db->query("SELECT DATE_FORMAT(created_at,'%b %Y') as month, COUNT(*) as cnt FROM residents WHERE created_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH) GROUP BY YEAR(created_at), MONTH(created_at) ORDER BY created_at")->fetchAll();
$monthlyLabels = array_column($monthlyData, 'month');
$monthlyValues = array_column($monthlyData, 'cnt');

// ── House types distribution ──────────────────────────────
$houseTypeLabels = array_column($houseTypeData, 'house_type');
$houseTypeValues = array_column($houseTypeData, 'cnt');
$houseTypeTotal  = array_sum(array_map('intval', $houseTypeValues));

// ── Household member count distribution brackets (1-2, 3-4, 5-6, 7+) ──
$hhBracketLabels = array_keys($hhBrackets);
$hhBracketValues = array_values($hhBrackets);

// ── Recent data ───────────────────────────────────────────
$recentPending = $db->query("SELECT r.*, p.name as purok_name FROM residents r LEFT JOIN puroks p ON r.purok_id=p.id WHERE r.status='pending' ORDER BY r.created_at DESC LIMIT 5")->fetchAll();
$recentAnnouncements = $db->query("SELECT * FROM announcements ORDER BY created_at DESC LIMIT 5")->fetchAll();
$recentAudit = $db->query("SELECT * FROM audit_logs ORDER BY created_at DESC LIMIT 6")->fetchAll();

// Month-over-month trend
$monthTrend = $lastMonthReg > 0 ? round((($thisMonthReg - $lastMonthReg) / $lastMonthReg) * 100) : 0;
$trendUp = $monthTrend >= 0;

// Greeting
$hour = (int)date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');

// ── Dashboard view model ──────────────────────────────────
$firstName = explode(' ', $currentUser['name'])[0];
$canManageResidents = can('residents.manage');

// "Needs your attention": only the queues this role can act on
$tasks = [];
if ($canManageResidents) {
    $tasks[] = ['key' => 'pendingResidents', 'count' => $pendingResidents, 'icon' => 'fa-user-clock',
                'label' => 'Resident registrations waiting for approval', 'done' => 'No registrations waiting',
                'cta_wait' => 'Review registrations', 'cta_clear' => 'Open residents',
                'url' => 'admin/residents.php?action=pending'];
}
if (can('certificates.process')) {
    $tasks[] = ['key' => 'pendingCerts', 'count' => (int)($pendingCerts ?? 0), 'icon' => 'fa-file-signature',
                'label' => 'Certificate requests waiting for review', 'done' => 'No certificate requests waiting',
                'cta_wait' => 'Review requests', 'cta_clear' => 'Open certificates',
                'url' => 'admin/certificates.php'];
}
if (can('aid.distribute')) {
    $tasks[] = ['key' => 'openAid', 'count' => (int)($pendingAidEvents ?? 0), 'icon' => 'fa-box-open',
                'label' => 'Aid distributions open right now', 'done' => 'No aid distribution open',
                'cta_wait' => 'Go to aid distribution', 'cta_clear' => 'Open aid distribution',
                'url' => 'admin/aid.php'];
}
$attention = ($canManageResidents ? $pendingResidents : 0) + (can('certificates.process') ? (int)($pendingCerts ?? 0) : 0);

// Quick actions: plain verbs + one-line description, filtered by role
$actions = array_filter([
    ['residents.manage',     'fa-user-plus',         'Add a resident',        'Register a new person in the barangay',       'admin/residents.php?action=add'],
    ['residents.manage',     'fa-house-chimney',     'Add a household',       'Create a household and list its members',     'admin/households.php?action=add'],
    ['certificates.process', 'fa-file-signature',    'Issue a certificate',   'Clearances, indigency and other documents',   'admin/certificates.php'],
    ['aid.manage',           'fa-box-open',          'Start aid distribution','Set up a relief or cash-aid release',         'admin/aid.php?action=add'],
    ['announcements.manage', 'fa-bullhorn',          'Post an announcement',  'Share news on the public portal',             'admin/announcements.php?action=add'],
    ['gis.view',             'fa-map',               'Open the GIS map',      'Puroks, vulnerable residents and hotspots',   'admin/gis.php'],
], fn($a) => can($a[0]));

// Gender legend with counts and percentages (so the chart does not rely on color)
$genderColors = ['var(--chart-1)', 'var(--chart-5)', 'var(--chart-2)', 'var(--chart-3)'];
$genderTotal  = array_sum(array_map('intval', $genderValues));
$chartColors  = ['var(--chart-1)', 'var(--chart-2)', 'var(--chart-3)', 'var(--chart-4)', 'var(--chart-5)', 'var(--chart-6)'];

// Text summaries for screen readers and anyone who prefers numbers to charts
$monthlyTotal = array_sum(array_map('intval', $monthlyValues));
$monthlyPeak  = $monthlyValues ? $monthlyLabels[array_search(max($monthlyValues), $monthlyValues)] : '';
$purokTop     = $purokValues ? $purokLabels[0] . ' (' . (int)$purokValues[0] . ')' : '';

// Audit trail is limited to roles with audit.view (Data Privacy Act)
$showActivity = can('audit.view');
$verbs = ['CREATE' => ['Added', 'fa-plus'], 'UPDATE' => ['Updated', 'fa-pen'], 'DELETE' => ['Deleted', 'fa-trash-can'],
          'LOGIN' => ['Signed in', 'fa-right-to-bracket'], 'LOGOUT' => ['Signed out', 'fa-right-from-bracket'],
          'VIEW' => ['Viewed', 'fa-eye'], 'EXPORT' => ['Exported', 'fa-file-export'], 'PRINT' => ['Printed', 'fa-print']];

$ago = function (string $ts): string {
    $s = time() - strtotime($ts);
    if ($s < 60)     return 'Just now';
    if ($s < 3600)   return floor($s / 60) . ' min ago';
    if ($s < 86400)  return floor($s / 3600) . ' hr ago';
    if ($s < 172800) return 'Yesterday, ' . date('g:i A', strtotime($ts));
    return formatDateTime($ts);
};
?>
<div class="dash">

  <!-- ══ 1. Welcome ══════════════════════════════════════ -->
  <section class="dash-hero" aria-labelledby="dashTitle">
    <div>
      <div class="dash-hero-date"><i class="far fa-calendar" aria-hidden="true"></i><?= date('l, F j, Y') ?></div>
      <h1 id="dashTitle"><?= $greeting ?>, <?= htmlspecialchars($firstName) ?></h1>
      <p class="dash-hero-summary" aria-live="polite" data-live-summary="<?= implode(',', array_filter([$canManageResidents ? 'pendingResidents' : '', can('certificates.process') ? 'pendingCerts' : ''])) ?>">
        <?php if ($attention > 0): ?>
          <strong><?= $attention ?> <?= $attention === 1 ? 'item needs' : 'items need' ?> your attention</strong> today. Start with the cards below.
        <?php else: ?>
          Everything is up to date. No registrations or certificate requests are waiting.
        <?php endif; ?>
      </p>
    </div>
    <div class="dash-hero-actions">
      <?php if ($canManageResidents): ?>
      <a href="<?= BASE_URL ?>admin/residents.php?action=add" class="d-btn d-btn-light"><i class="fas fa-user-plus" aria-hidden="true"></i>Add a resident</a>
      <?php endif; ?>
      <?php if (can('reports.view')): ?>
      <a href="<?= BASE_URL ?>admin/reports.php" class="d-btn d-btn-ghost"><i class="fas fa-chart-column" aria-hidden="true"></i>View reports</a>
      <?php endif; ?>
    </div>
  </section>

  <!-- ══ 2. Needs your attention ═════════════════════════ -->
  <?php if ($tasks): ?>
  <section class="dash-section" aria-labelledby="tasksTitle">
    <div class="dash-section-head">
      <div>
        <h2 id="tasksTitle">Needs your attention</h2>
        <p>Work waiting for you. Click a card to open it.</p>
      </div>
    </div>
    <div class="dash-tasks">
      <?php foreach ($tasks as $t): $waiting = $t['count'] > 0; ?>
      <a href="<?= BASE_URL . $t['url'] ?>" class="dash-task <?= $waiting ? 'is-waiting' : 'is-clear' ?>"
         data-live-task="<?= $t['key'] ?>" data-icon="<?= $t['icon'] ?>"
         data-label-waiting="<?= htmlspecialchars($t['label']) ?>" data-label-clear="<?= htmlspecialchars($t['done']) ?>"
         data-cta-waiting="<?= htmlspecialchars($t['cta_wait']) ?>" data-cta-clear="<?= htmlspecialchars($t['cta_clear']) ?>">
        <div class="dash-task-top">
          <span class="dash-task-icon" aria-hidden="true"><i class="fas <?= $waiting ? $t['icon'] : 'fa-check' ?>"></i></span>
          <span class="dash-task-count tabular" data-live-count="<?= $t['key'] ?>"><?= number_format($t['count']) ?></span>
        </div>
        <span class="dash-task-label"><?= $waiting ? $t['label'] : $t['done'] ?></span>
        <span class="dash-task-cta"><span class="dash-task-cta-text"><?= $waiting ? $t['cta_wait'] : $t['cta_clear'] ?></span> <i class="fas fa-arrow-right" aria-hidden="true"></i></span>
      </a>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <!-- ══ 3. Barangay at a glance ═════════════════════════ -->
  <section class="dash-section" aria-labelledby="statsTitle">
    <div class="dash-section-head">
      <div>
        <h2 id="statsTitle">Barangay at a glance</h2>
        <p>Active records as of today.</p>
      </div>
    </div>
    <div class="dash-stats">

      <?php /* ── Residents ── */ $canViewResidents = can('residents.view'); ?>
      <?php if ($canViewResidents): ?>
      <a href="<?= BASE_URL ?>admin/residents.php?status=active"
         class="dash-stat dash-stat-link"
         aria-label="View residents, <?= number_format($totalResidents) ?> active">
      <?php else: ?>
      <div class="dash-stat">
      <?php endif; ?>
        <div class="dash-stat-head">
          <span class="dash-stat-icon" aria-hidden="true"><i class="fas fa-users"></i></span>
          <span class="dash-stat-label">Residents</span>
          <?php if ($canViewResidents): ?><i class="fas fa-chevron-right dash-stat-chev" aria-hidden="true"></i><?php endif; ?>
        </div>
        <div class="dash-stat-value tabular" data-live-count="residents"><?= number_format($totalResidents) ?></div>
        <div class="dash-stat-note">Active residents on record</div>
      <?php echo $canViewResidents ? '</a>' : '</div>'; ?>

      <?php /* ── Households ── */ $canViewHouseholds = can('residents.view'); ?>
      <?php if ($canViewHouseholds): ?>
      <a href="<?= BASE_URL ?>admin/households.php"
         class="dash-stat dash-stat-link"
         aria-label="View households, <?= number_format($totalHouseholds) ?> active">
      <?php else: ?>
      <div class="dash-stat">
      <?php endif; ?>
        <div class="dash-stat-head">
          <span class="dash-stat-icon" aria-hidden="true"><i class="fas fa-house-chimney"></i></span>
          <span class="dash-stat-label">Households</span>
          <?php if ($canViewHouseholds): ?><i class="fas fa-chevron-right dash-stat-chev" aria-hidden="true"></i><?php endif; ?>
        </div>
        <div class="dash-stat-value tabular" data-live-count="households"><?= number_format($totalHouseholds) ?></div>
        <div class="dash-stat-note">
          <?= $totalHouseholds ? 'About ' . number_format($totalResidents / $totalHouseholds, 1) . ' people per household' : 'No households yet' ?>
          <?php if ($unassignedResidents > 0): ?> · <span class="text-warning"><?= number_format($unassignedResidents) ?> unassigned</span><?php endif; ?>
        </div>
      <?php echo $canViewHouseholds ? '</a>' : '</div>'; ?>

      <?php /* ── New this month ── */ ?>
      <?php if ($canViewResidents): ?>
      <a href="<?= BASE_URL ?>admin/residents.php?registered=this-month"
         class="dash-stat dash-stat-link"
         aria-label="View residents registered this month, <?= number_format($thisMonthReg) ?> total">
      <?php else: ?>
      <div class="dash-stat">
      <?php endif; ?>
        <div class="dash-stat-head">
          <span class="dash-stat-icon" aria-hidden="true"><i class="fas fa-user-plus"></i></span>
          <span class="dash-stat-label">New this month</span>
          <?php if ($canViewResidents): ?><i class="fas fa-chevron-right dash-stat-chev" aria-hidden="true"></i><?php endif; ?>
        </div>
        <div class="dash-stat-value tabular" data-live-count="newThisMonth"><?= number_format($thisMonthReg) ?></div>
        <div class="dash-stat-note">
          <?php if ($lastMonthReg > 0): ?>
            <span class="dash-trend <?= $monthTrend > 0 ? 'up' : ($monthTrend < 0 ? 'down' : 'flat') ?>">
              <i class="fas fa-arrow-<?= $monthTrend > 0 ? 'up' : ($monthTrend < 0 ? 'down' : 'right') ?>" aria-hidden="true"></i>
              <?= $monthTrend > 0 ? 'Up' : ($monthTrend < 0 ? 'Down' : 'Same as') ?><?= $monthTrend != 0 ? ' ' . abs($monthTrend) . '%' : '' ?>
            </span>
            <?= $monthTrend != 0 ? 'from last month' : 'last month' ?>
          <?php else: ?>
            No registrations last month
          <?php endif; ?>
        </div>
      <?php echo $canViewResidents ? '</a>' : '</div>'; ?>

      <?php /* ── Puroks ── */ $canManagePuroks = can('puroks.manage'); ?>
      <?php if ($canManagePuroks): ?>
      <a href="<?= BASE_URL ?>admin/puroks.php"
         class="dash-stat dash-stat-link"
         aria-label="Manage puroks, <?= number_format($totalPuroks) ?> configured">
      <?php else: ?>
      <div class="dash-stat">
      <?php endif; ?>
        <div class="dash-stat-head">
          <span class="dash-stat-icon" aria-hidden="true"><i class="fas fa-map-location-dot"></i></span>
          <span class="dash-stat-label">Puroks</span>
          <?php if ($canManagePuroks): ?><i class="fas fa-chevron-right dash-stat-chev" aria-hidden="true"></i><?php endif; ?>
        </div>
        <div class="dash-stat-value tabular"><?= number_format($totalPuroks) ?></div>
        <div class="dash-stat-note">Coverage zones</div>
      <?php echo $canManagePuroks ? '</a>' : '</div>'; ?>

    </div><!-- /.dash-stats -->

    <div class="dash-minor">
      <?php /* ── Verified resident accounts ── */ ?>
      <?php if (can('residents.view')): ?>
      <a href="<?= BASE_URL ?>admin/residents.php?status=active"
         class="dash-minor-link"
         aria-label="View verified resident accounts, <?= number_format($verifiedResidents) ?> active">
        <i class="fas fa-user-check text-success" aria-hidden="true"></i>Verified accounts <strong class="tabular"><?= number_format($verifiedResidents) ?></strong>
      </a>
      <a href="<?= BASE_URL ?>admin/residents.php?role=None"
         class="dash-minor-link"
         aria-label="View unassigned residents, <?= number_format($unassignedResidents) ?> unassigned">
        <i class="fas fa-user-slash text-warning" aria-hidden="true"></i>Unassigned residents <strong class="tabular"><?= number_format($unassignedResidents) ?></strong>
      </a>
      <?php else: ?>
      <span><i class="fas fa-user-check text-success" aria-hidden="true"></i>Verified accounts <strong class="tabular"><?= number_format($verifiedResidents) ?></strong></span>
      <span><i class="fas fa-user-slash text-warning" aria-hidden="true"></i>Unassigned residents <strong class="tabular"><?= number_format($unassignedResidents) ?></strong></span>
      <?php endif; ?>

      <?php /* ── Active benefit programs ── */ ?>
      <?php if (can('benefits.manage')): ?>
      <a href="<?= BASE_URL ?>admin/benefits.php?status=active"
         class="dash-minor-link"
         aria-label="View active benefit programs, <?= number_format($activePrograms) ?> active">
        <i class="fas fa-hand-holding-heart" aria-hidden="true"></i>Active benefit programs <strong class="tabular"><?= number_format($activePrograms) ?></strong>
      </a>
      <?php else: ?>
      <span><i class="fas fa-hand-holding-heart" aria-hidden="true"></i>Active benefit programs <strong class="tabular"><?= number_format($activePrograms) ?></strong></span>
      <?php endif; ?>

      <?php /* ── Published announcements ── */ ?>
      <?php if (can('announcements.manage')): ?>
      <a href="<?= BASE_URL ?>admin/announcements.php?status=published"
         class="dash-minor-link"
         aria-label="View published announcements, <?= number_format($publishedAnns) ?> published">
        <i class="fas fa-bullhorn" aria-hidden="true"></i>Published announcements <strong class="tabular"><?= number_format($publishedAnns) ?></strong>
      </a>
      <?php else: ?>
      <span><i class="fas fa-bullhorn" aria-hidden="true"></i>Published announcements <strong class="tabular"><?= number_format($publishedAnns) ?></strong></span>
      <?php endif; ?>

      <?php /* ── System users ── */ ?>
      <?php if (can('users.manage')): ?>
      <a href="<?= BASE_URL ?>admin/users.php"
         class="dash-minor-link"
         aria-label="Manage system users, <?= number_format($totalUsers) ?> active">
        <i class="fas fa-user-shield" aria-hidden="true"></i>System users <strong class="tabular"><?= number_format($totalUsers) ?></strong>
      </a>
      <?php else: ?>
      <span><i class="fas fa-user-shield" aria-hidden="true"></i>System users <strong class="tabular"><?= number_format($totalUsers) ?></strong></span>
      <?php endif; ?>
    </div><!-- /.dash-minor -->
  </section>

  <!-- ══ 4. Quick actions ════════════════════════════════ -->
  <?php if ($actions): ?>
  <section class="dash-section" aria-labelledby="actionsTitle">
    <div class="dash-section-head">
      <div>
        <h2 id="actionsTitle">Quick actions</h2>
        <p>Common tasks, one click away.</p>
      </div>
    </div>
    <div class="dash-actions">
      <?php foreach ($actions as $a): ?>
      <a href="<?= BASE_URL . $a[4] ?>" class="dash-action">
        <span class="dash-action-icon" aria-hidden="true"><i class="fas <?= $a[1] ?>"></i></span>
        <span>
          <span class="dash-action-title"><?= $a[2] ?></span>
          <span class="dash-action-desc"><?= $a[3] ?></span>
        </span>
        <i class="fas fa-chevron-right dash-action-chev" aria-hidden="true"></i>
      </a>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <!-- ══ 5. Pending registrations ════════════════════════ -->
  <?php if ($canManageResidents): ?>
  <section class="dash-section" aria-labelledby="pendingTitle">
    <div class="dash-panel">
      <div class="dash-panel-head">
        <div>
          <h3 id="pendingTitle">Registrations to approve
            <?php if ($pendingResidents > 0): ?><span class="dash-count-pill" aria-label="<?= $pendingResidents ?> waiting"><?= $pendingResidents ?></span><?php endif; ?>
          </h3>
          <p>Newest first. Check the details before approving.</p>
        </div>
        <a href="<?= BASE_URL ?>admin/residents.php?action=pending" class="d-btn d-btn-outline">See all registrations</a>
      </div>
      <div class="dash-panel-body flush">
        <?php if (empty($recentPending)): ?>
          <div class="dash-empty">
            <span class="ic ok" aria-hidden="true"><i class="fas fa-check"></i></span>
            <strong>You're all caught up</strong>
            No registrations are waiting for review.
          </div>
        <?php else: ?>
          <table class="dash-table">
            <thead><tr><th scope="col">Name</th><th scope="col">Purok</th><th scope="col">Submitted</th><th scope="col" class="text-end">Decision</th></tr></thead>
            <tbody>
              <?php foreach ($recentPending as $r): $full = $r['first_name'] . ' ' . $r['last_name']; ?>
              <tr>
                <td class="name"><?= htmlspecialchars($full) ?></td>
                <td><?= htmlspecialchars($r['purok_name'] ?? 'No purok') ?></td>
                <td class="tabular"><?= formatDate($r['created_at']) ?></td>
                <td>
                  <div class="acts">
                    <a href="<?= BASE_URL ?>admin/residents.php?action=approve&id=<?= $r['id'] ?>&csrf=<?= generateCsrfToken() ?>"
                       class="d-btn d-btn-approve" data-confirm="Approve <?= htmlspecialchars($full) ?> as a resident?"
                       aria-label="Approve <?= htmlspecialchars($full) ?>"><i class="fas fa-check" aria-hidden="true"></i>Approve</a>
                    <a href="<?= BASE_URL ?>admin/residents.php?action=reject&id=<?= $r['id'] ?>&csrf=<?= generateCsrfToken() ?>"
                       class="d-btn d-btn-reject" data-confirm="Reject the registration of <?= htmlspecialchars($full) ?>?"
                       aria-label="Reject <?= htmlspecialchars($full) ?>"><i class="fas fa-xmark" aria-hidden="true"></i>Reject</a>
                  </div>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    </div>
  </section>
  <?php endif; ?>

  <!-- ══ 6. Trends ═══════════════════════════════════════ -->
  <section class="dash-section" aria-labelledby="trendsTitle">
    <div class="dash-section-head">
      <div>
        <h2 id="trendsTitle">Trends</h2>
        <p>How the population is changing.</p>
      </div>
    </div>
    <div class="row g-4">
      <div class="col-lg-8">
        <div class="dash-panel">
          <div class="dash-panel-head">
            <div><h3>New residents per month</h3><p>Last 6 months<?= $monthlyTotal ? ' · ' . number_format($monthlyTotal) . ' in total' : '' ?></p></div>
          </div>
          <div class="dash-panel-body">
            <?php if (empty($monthlyValues)): ?>
              <div class="dash-empty"><span class="ic" aria-hidden="true"><i class="fas fa-chart-line"></i></span><strong>No registrations yet</strong>This chart fills in as residents are registered.</div>
            <?php else: ?>
              <div class="dash-chart">
                <canvas id="monthlyChart" role="img"
                        aria-label="Line chart: <?= number_format($monthlyTotal) ?> new residents in the last 6 months, highest in <?= htmlspecialchars($monthlyPeak) ?>."></canvas>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <div class="col-lg-4">
        <div class="dash-panel">
          <div class="dash-panel-head"><div><h3>Residents by sex</h3><p>Active residents</p></div></div>
          <div class="dash-panel-body">
            <?php if (!$genderTotal): ?>
              <div class="dash-empty"><span class="ic" aria-hidden="true"><i class="fas fa-chart-pie"></i></span><strong>No data yet</strong></div>
            <?php else: ?>
              <div class="dash-chart sm"><canvas id="genderChart" role="img" aria-label="Doughnut chart of residents by sex. Exact numbers are listed below."></canvas></div>
              <ul class="dash-legend">
                <?php foreach ($genderLabels as $i => $g): $n = (int)$genderValues[$i]; ?>
                <li>
                  <span class="sw" style="background:<?= $genderColors[$i % count($genderColors)] ?>" aria-hidden="true"></span>
                  <?= htmlspecialchars(ucfirst($g ?: 'Not specified')) ?>
                  <span class="val tabular"><?= number_format($n) ?></span>
                  <span class="pct tabular"><?= round($n / $genderTotal * 100) ?>%</span>
                </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <div class="col-12">
        <div class="dash-panel">
          <div class="dash-panel-head">
            <div><h3>Residents per purok</h3><p>Active residents in each coverage zone<?= $purokTop ? ' · largest: ' . htmlspecialchars($purokTop) : '' ?></p></div>
            <?php if (can('puroks.manage')): ?><a href="<?= BASE_URL ?>admin/puroks.php" class="d-btn d-btn-outline">Manage puroks</a><?php endif; ?>
          </div>
          <div class="dash-panel-body">
            <?php if (empty($purokValues)): ?>
              <div class="dash-empty"><span class="ic" aria-hidden="true"><i class="fas fa-map"></i></span><strong>No puroks set up yet</strong></div>
            <?php else: ?>
              <div class="dash-chart sm"><canvas id="purokChart" role="img" aria-label="Bar chart of residents per purok. Largest is <?= htmlspecialchars($purokTop) ?>."></canvas></div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- House Construction Types -->
      <div class="col-lg-6">
        <div class="dash-panel">
          <div class="dash-panel-head">
            <div>
              <h3>House Construction Types</h3>
              <p>Active households<?= $houseTypeTotal ? ' · ' . number_format($houseTypeTotal) . ' total' : '' ?></p>
            </div>
            <?php if (can('residents.view')): ?><a href="<?= BASE_URL ?>admin/households.php" class="d-btn d-btn-outline">Manage households</a><?php endif; ?>
          </div>
          <div class="dash-panel-body">
            <?php if (!$houseTypeTotal): ?>
              <div class="dash-empty"><span class="ic" aria-hidden="true"><i class="fas fa-house"></i></span><strong>No household data yet</strong>House types will be charted as households are created.</div>
            <?php else: ?>
              <div class="dash-chart sm"><canvas id="houseTypeChart" role="img" aria-label="Doughnut chart of house types"></canvas></div>
              <ul class="dash-legend">
                <?php foreach ($houseTypeLabels as $i => $ht): $n = (int)$houseTypeValues[$i]; ?>
                <li>
                  <span class="sw" style="background:<?= $chartColors[$i % count($chartColors)] ?>" aria-hidden="true"></span>
                  <?= htmlspecialchars($ht) ?>
                  <span class="val tabular"><?= number_format($n) ?></span>
                  <span class="pct tabular"><?= round($n / $houseTypeTotal * 100) ?>%</span>
                </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- Household Member Distribution -->
      <div class="col-lg-6">
        <div class="dash-panel">
          <div class="dash-panel-head">
            <div>
              <h3>Household Member Distribution</h3>
              <p>Dynamic members per household (1-2, 3-4, 5-6, 7+)</p>
            </div>
            <?php if (can('residents.view')): ?><a href="<?= BASE_URL ?>admin/households.php" class="d-btn d-btn-outline">View details</a><?php endif; ?>
          </div>
          <div class="dash-panel-body">
            <?php if (!$hhBracketTotal): ?>
              <div class="dash-empty"><span class="ic" aria-hidden="true"><i class="fas fa-people-roof"></i></span><strong>No households yet</strong>Member distribution brackets will appear here.</div>
            <?php else: ?>
              <div class="dash-chart sm"><canvas id="hhMemberDistChart" role="img" aria-label="Bar chart of household member distribution"></canvas></div>
              <ul class="dash-legend">
                <?php foreach ($hhBracketLabels as $i => $b): $n = (int)$hhBracketValues[$i]; ?>
                <li>
                  <span class="sw" style="background:<?= $chartColors[$i % count($chartColors)] ?>" aria-hidden="true"></span>
                  <?= htmlspecialchars($b) ?> members
                  <span class="val tabular"><?= number_format($n) ?></span>
                  <span class="pct tabular"><?= round($n / $hhBracketTotal * 100) ?>%</span>
                </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- ══ 7. Latest updates ═══════════════════════════════ -->
  <section class="dash-section mb-2" aria-labelledby="updatesTitle">
    <div class="dash-section-head">
      <div><h2 id="updatesTitle">Latest updates</h2><p>What changed recently.</p></div>
    </div>
    <div class="row g-4">
      <div class="<?= $showActivity ? 'col-lg-5' : 'col-12' ?>">
        <div class="dash-panel">
          <div class="dash-panel-head">
            <div><h3>Announcements</h3></div>
            <?php if (can('announcements.manage')): ?><a href="<?= BASE_URL ?>admin/announcements.php" class="d-btn d-btn-outline">See all</a><?php endif; ?>
          </div>
          <div class="dash-panel-body flush">
            <?php if (empty($recentAnnouncements)): ?>
              <div class="dash-empty"><span class="ic" aria-hidden="true"><i class="fas fa-bullhorn"></i></span><strong>No announcements yet</strong></div>
            <?php else: ?>
              <ul class="dash-list">
                <?php foreach ($recentAnnouncements as $a): ?>
                <li>
                  <span class="dot" aria-hidden="true"><i class="fas fa-bullhorn"></i></span>
                  <div class="main">
                    <div class="title"><?= htmlspecialchars(truncate($a['title'], 80)) ?></div>
                    <div class="meta"><?= formatDate($a['created_at']) ?></div>
                  </div>
                  <span class="dash-status <?= htmlspecialchars($a['status']) ?>"><?= ucfirst(htmlspecialchars($a['status'])) ?></span>
                </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <?php if ($showActivity): ?>
      <div class="col-lg-7">
        <div class="dash-panel">
          <div class="dash-panel-head">
            <div><h3>Recent activity</h3></div>
            <a href="<?= BASE_URL ?>admin/audit.php" class="d-btn d-btn-outline">Open audit log</a>
          </div>
          <div class="dash-panel-body flush">
            <?php if (empty($recentAudit)): ?>
              <div class="dash-empty"><span class="ic" aria-hidden="true"><i class="fas fa-clock-rotate-left"></i></span><strong>No activity recorded yet</strong></div>
            <?php else: ?>
              <ul class="dash-list" data-live-list="activity" data-top-id="<?= (int)($recentAudit[0]['id'] ?? 0) ?>" aria-live="polite">
                <?php foreach ($recentAudit as $log):
                  [$verb, $icon] = $verbs[strtoupper($log['action'])] ?? [ucfirst(strtolower($log['action'])), 'fa-circle-info']; ?>
                <li>
                  <span class="dot" aria-hidden="true"><i class="fas <?= $icon ?>"></i></span>
                  <div class="main">
                    <div class="title"><?= htmlspecialchars($log['user_name'] ?? 'System') ?> · <?= htmlspecialchars($verb) ?> in <?= htmlspecialchars($log['module']) ?></div>
                    <div class="meta"><?= htmlspecialchars(truncate($log['description'], 90)) ?></div>
                  </div>
                  <time class="meta text-nowrap" data-live-ago datetime="<?= date('c', strtotime($log['created_at'])) ?>" title="<?= formatDateTime($log['created_at']) ?>"><?= $ago($log['created_at']) ?></time>
                </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <?php endif; ?>
    </div>
  </section>

</div><!-- /.dash -->

<!-- Charts: larger, darker text than the app default for readability -->
<script>
(function () {
  if (!window.Chart) return;
  const P = window.CHART_PALETTE;   // theme-aware (see applyChartTheme in the layout)
  const font = { size: 13, family: "'Inter','Segoe UI',system-ui,sans-serif" };
  const axis = {
    y: { beginAtZero: true, ticks: { precision: 0, padding: 8, font } },
    x: { ticks: { padding: 6, font }, grid: { display: false } }
  };
  const tooltip = { titleFont: { size: 13, weight: '600' }, bodyFont: { size: 13 }, padding: 12 };

<?php if (!empty($monthlyValues)): ?>
  const mctx = document.getElementById('monthlyChart').getContext('2d');
  const fill = mctx.createLinearGradient(0, 0, 0, 280);
  fill.addColorStop(0, 'rgba(47,82,184,.22)');
  fill.addColorStop(1, 'rgba(47,82,184,0)');
  new Chart(mctx, {
    type: 'line',
    data: {
      labels: <?= json_encode($monthlyLabels) ?>,
      datasets: [{
        label: 'New residents',
        data: <?= json_encode(array_map('intval', $monthlyValues)) ?>,
        borderColor: P[0], backgroundColor: fill, fill: true, tension: 0.35, borderWidth: 3,
        pointRadius: 5, pointHoverRadius: 7,
        pointBackgroundColor: getComputedStyle(document.documentElement).getPropertyValue('--surface-solid').trim(), pointBorderColor: P[0], pointBorderWidth: 2,
      }]
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      interaction: { mode: 'index', intersect: false },
      plugins: { legend: { display: false }, tooltip },
      scales: axis
    }
  });
<?php endif; ?>

<?php if ($genderTotal): ?>
  new Chart(document.getElementById('genderChart'), {
    type: 'doughnut',
    data: {
      labels: <?= json_encode(array_map(fn($g) => ucfirst($g ?: 'Not specified'), $genderLabels)) ?>,
      datasets: [{
        data: <?= json_encode(array_map('intval', $genderValues)) ?>,
        backgroundColor: [P[0], P[4], P[1], P[2]],
        borderWidth: <?= count($genderValues) > 1 ? 3 : 0 ?>, hoverOffset: 4, borderRadius: 6, spacing: <?= count($genderValues) > 1 ? 3 : 0 ?>,
      }]
    },
    options: {
      responsive: true, maintainAspectRatio: false, cutout: '82%',   // thin metric ring
      plugins: { legend: { display: false }, tooltip }   // the HTML list below is the legend
    }
  });
<?php endif; ?>

<?php if (!empty($purokValues)): ?>
  new Chart(document.getElementById('purokChart'), {
    type: 'bar',
    data: {
      labels: <?= json_encode($purokLabels) ?>,
      datasets: [{
        label: 'Residents',
        data: <?= json_encode(array_map('intval', $purokValues)) ?>,
        backgroundColor: P[0], hoverBackgroundColor: P[0],
        borderRadius: 8, maxBarThickness: 48,
      }]
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      plugins: { legend: { display: false }, tooltip },
      scales: axis
    }
  });
<?php endif; ?>

<?php if ($houseTypeTotal): ?>
  new Chart(document.getElementById('houseTypeChart'), {
    type: 'doughnut',
    data: {
      labels: <?= json_encode($houseTypeLabels) ?>,
      datasets: [{
        data: <?= json_encode(array_map('intval', $houseTypeValues)) ?>,
        backgroundColor: [P[0], P[1], P[2], P[3], P[4] || '#6c757d'],
        borderWidth: <?= count($houseTypeValues) > 1 ? 3 : 0 ?>, hoverOffset: 4, borderRadius: 6, spacing: <?= count($houseTypeValues) > 1 ? 3 : 0 ?>,
      }]
    },
    options: {
      responsive: true, maintainAspectRatio: false, cutout: '78%',
      plugins: { legend: { display: false }, tooltip }
    }
  });
<?php endif; ?>

<?php if ($hhBracketTotal): ?>
  new Chart(document.getElementById('hhMemberDistChart'), {
    type: 'bar',
    data: {
      labels: <?= json_encode(array_values($hhBracketLabels)) ?>,
      datasets: [{
        label: 'Households',
        data: <?= json_encode(array_values($hhBracketValues)) ?>,
        // one colour per size group, matching the legend list under the chart
        backgroundColor: <?= json_encode(array_values($hhBracketLabels)) ?>.map((_, i) => P[i % P.length]),
        borderRadius: 8, maxBarThickness: 48,
      }]
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      plugins: {
        legend: { display: false },
        tooltip: { ...tooltip, callbacks: { title: items => items[0].label + ' members' } }
      },
      // Short labels under one axis title, kept horizontal so they don't tilt in a narrow card
      scales: {
        ...axis,
        x: { ...axis.x, ticks: { ...axis.x.ticks, maxRotation: 0, autoSkip: false },
             title: { display: true, text: 'Members per household', color: '#64748B', font, padding: { top: 6 } } }
      }
    }
  });
<?php endif; ?>
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
