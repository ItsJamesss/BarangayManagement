<?php
/**
 * DocuNest - Reports & Analytics
 */
$page_title = 'Reports';
require_once __DIR__ . '/includes/sidebar.php';

$db         = getDB();
$reportType = sanitize($_GET['report'] ?? 'demographic');
$dateFrom   = sanitize($_GET['date_from'] ?? date('Y-01-01'));
$dateTo     = sanitize($_GET['date_to']   ?? date('Y-m-d'));
$purokFilter = (int)($_GET['purok'] ?? 0);
$programFilter = (int)($_GET['program'] ?? 0);

$puroks   = $db->query("SELECT id, name FROM puroks ORDER BY name")->fetchAll();
$programs = $db->query("SELECT id, name FROM benefit_programs ORDER BY name")->fetchAll();

// ── Report Data ───────────────────────────────────────────
// Only the open report is computed. The resident statistics scan the whole
// population, so each is shared for a minute instead of rerun on every visit.

// 1. Demographic Report
if ($reportType === 'demographic') {
    extract(cacheRemember('report_demographic', 60, function () use ($db) {
        // One pass over the residents for every headline count
        $c = $db->query(
            "SELECT
               SUM(TIMESTAMPDIFF(YEAR,date_of_birth,CURDATE()) < 18) as under18,
               SUM(TIMESTAMPDIFF(YEAR,date_of_birth,CURDATE()) BETWEEN 18 AND 29) as age18_29,
               SUM(TIMESTAMPDIFF(YEAR,date_of_birth,CURDATE()) BETWEEN 30 AND 59) as age30_59,
               SUM(TIMESTAMPDIFF(YEAR,date_of_birth,CURDATE()) >= 60) as senior,
               SUM(is_pwd=1) pwd, SUM(is_senior=1) senior_flag, SUM(is_4ps=1) fourps, SUM(voter_status='Registered') voters
             FROM residents WHERE status='active'"
        )->fetch();
        return [
            'ageGroups'   => array_map('intval', array_intersect_key($c, array_flip(['under18', 'age18_29', 'age30_59', 'senior']))),
            'pwdCount'    => (int)$c['pwd'],
            'seniorCount' => (int)$c['senior_flag'],
            '_4psCount'   => (int)$c['fourps'],
            'voterCount'  => (int)$c['voters'],
            'genderDist'  => $db->query("SELECT gender, COUNT(*) as cnt FROM residents WHERE status='active' GROUP BY gender")->fetchAll(),
            'civilDist'   => $db->query("SELECT civil_status, COUNT(*) as cnt FROM residents WHERE status='active' GROUP BY civil_status")->fetchAll(),
            'eduDist'     => $db->query("SELECT educational_attainment, COUNT(*) as cnt FROM residents WHERE status='active' AND educational_attainment IS NOT NULL GROUP BY educational_attainment ORDER BY cnt DESC")->fetchAll(),
            'empDist'     => $db->query("SELECT employment_status, COUNT(*) as cnt FROM residents WHERE status='active' GROUP BY employment_status")->fetchAll(),
        ];
    }));
}

// 2. Household Income Report
if ($reportType === 'income') {
    extract(cacheRemember('report_income', 60, fn() => [
        'incomeBrackets' => $db->query(
            "SELECT
               SUM(CASE WHEN r.monthly_income = 0 THEN 1 ELSE 0 END) as no_income,
               SUM(CASE WHEN r.monthly_income BETWEEN 1 AND 5000 THEN 1 ELSE 0 END) as low,
               SUM(CASE WHEN r.monthly_income BETWEEN 5001 AND 15000 THEN 1 ELSE 0 END) as mid_low,
               SUM(CASE WHEN r.monthly_income BETWEEN 15001 AND 50000 THEN 1 ELSE 0 END) as middle,
               SUM(CASE WHEN r.monthly_income > 50000 THEN 1 ELSE 0 END) as high,
               AVG(r.monthly_income) as avg_income
             FROM residents r WHERE r.status='active'"
        )->fetch(),
        'incomeByPurok' => $db->query(
            "SELECT p.name as purok, AVG(r.monthly_income) as avg_income, COUNT(r.id) as cnt
             FROM puroks p LEFT JOIN residents r ON r.purok_id=p.id AND r.status='active'
             GROUP BY p.id ORDER BY p.name"
        )->fetchAll(),
    ]));
}

// 3. Geographic Report
if ($reportType === 'geographic') {
    $popByPurok = cacheRemember('report_geographic', 60, fn() => $db->query(
        "SELECT p.name, COUNT(r.id) as population,
         SUM(CASE WHEN r.gender='Male' THEN 1 ELSE 0 END) as males,
         SUM(CASE WHEN r.gender='Female' THEN 1 ELSE 0 END) as females,
         (SELECT COUNT(*) FROM households h WHERE h.purok_id=p.id AND h.status='active') as households
         FROM puroks p LEFT JOIN residents r ON r.purok_id=p.id AND r.status='active'
         GROUP BY p.id ORDER BY population DESC"
    )->fetchAll());
    $totalPop = array_sum(array_column($popByPurok, 'population'));
}

// 4. Benefits Utilization
if ($reportType === 'benefits') {
$benefitSummary = $db->query(
    "SELECT bp.name, bp.type, bp.amount,
     COUNT(rb.id) as total_assignments,
     SUM(CASE WHEN rb.status='receiving' THEN 1 ELSE 0 END) as active,
     SUM(rb.amount_received) as total_disbursed
     FROM benefit_programs bp
     LEFT JOIN resident_benefits rb ON rb.benefit_program_id=bp.id
     GROUP BY bp.id ORDER BY total_assignments DESC"
)->fetchAll();

$statusBreakdown = $db->query(
    "SELECT status, COUNT(*) as cnt FROM resident_benefits GROUP BY status"
)->fetchAll();
}

// 5. Audit Report (with date filter)
if ($reportType === 'audit') {
$auditParams = [':from' => $dateFrom . ' 00:00:00', ':to' => $dateTo . ' 23:59:59'];
$auditReport = $db->prepare(
    "SELECT al.*, u.role as user_role FROM audit_logs al LEFT JOIN users u ON al.user_id=u.id
     WHERE al.created_at BETWEEN :from AND :to ORDER BY al.created_at DESC LIMIT 200"
);
$auditReport->execute($auditParams);
$auditLogs = $auditReport->fetchAll();

$auditByModule = $db->prepare(
    "SELECT module, COUNT(*) as cnt FROM audit_logs WHERE created_at BETWEEN :from AND :to GROUP BY module ORDER BY cnt DESC"
);
$auditByModule->execute($auditParams);
$auditModules = $auditByModule->fetchAll();
}
?>

<div class="page-head">
  <div>
    <h1 class="page-title">Reports & Analytics</h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0">
      <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
      <li class="breadcrumb-item active">Reports</li>
    </ol></nav>
  </div>
  <div class="d-flex gap-2">
    <button onclick="printPage()" class="btn btn-outline-secondary btn-sm no-print"><i class="fas fa-print me-1"></i>Print</button>
    <button onclick="exportTableCSV('reportTable','report_<?= $reportType ?>_<?= date('Ymd') ?>')" class="btn btn-outline-success btn-sm no-print"><i class="fas fa-file-csv me-1"></i>Export CSV</button>
  </div>
</div>

<!-- Report Type Tabs -->
<div class="card mb-4 no-print">
  <div class="card-body py-2">
    <div class="d-flex flex-wrap gap-2">
      <?php $reportTypes = [
        'demographic' => ['icon'=>'fa-users','label'=>'Demographic'],
        'income'      => ['icon'=>'fa-coins','label'=>'Household Income'],
        'geographic'  => ['icon'=>'fa-map','label'=>'Geographic'],
        'benefits'    => ['icon'=>'fa-hand-holding-heart','label'=>'Benefits Utilization'],
        'audit'       => ['icon'=>'fa-history','label'=>'System Audit'],
      ];
      foreach ($reportTypes as $key => $rt): ?>
      <a href="?report=<?= $key ?>&date_from=<?= $dateFrom ?>&date_to=<?= $dateTo ?>"
         class="btn btn-<?= $reportType === $key ? 'primary' : 'outline-primary' ?> btn-sm">
        <i class="fas <?= $rt['icon'] ?> me-1"></i><?= $rt['label'] ?>
      </a>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<!-- Date range filters for applicable reports -->
<?php if (in_array($reportType, ['audit'])): ?>
<div class="card mb-3 no-print">
  <div class="card-body py-2">
    <form method="GET" class="row g-2 align-items-end">
      <input type="hidden" name="report" value="<?= $reportType ?>">
      <div class="col-auto"><label class="form-label small mb-1">From</label>
        <input type="date" name="date_from" class="form-control form-control-sm" value="<?= $dateFrom ?>"></div>
      <div class="col-auto"><label class="form-label small mb-1">To</label>
        <input type="date" name="date_to" class="form-control form-control-sm" value="<?= $dateTo ?>"></div>
      <div class="col-auto"><button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter me-1"></i>Apply</button></div>
    </form>
  </div>
</div>
<?php endif; ?>

<!-- ══ REPORT CONTENT ══════════════════════════════════════ -->

<?php if ($reportType === 'demographic'): ?>
<h5 class="section-title">Demographic Report</h5>
<div class="row g-3 mb-4">
  <div class="col-md-3"><div class="kpi"><span class="kpi-label">Under 18</span><div class="kpi-value"><?= $ageGroups['under18'] ?></div></div></div>
  <div class="col-md-3"><div class="kpi"><span class="kpi-label">18-29 years</span><div class="kpi-value"><?= $ageGroups['age18_29'] ?></div></div></div>
  <div class="col-md-3"><div class="kpi"><span class="kpi-label">30-59 years</span><div class="kpi-value"><?= $ageGroups['age30_59'] ?></div></div></div>
  <div class="col-md-3"><div class="kpi"><span class="kpi-label">Senior (60+)</span><div class="kpi-value"><?= $ageGroups['senior'] ?></div></div></div>
  <div class="col-md-3"><div class="kpi"><span class="kpi-label">PWD</span><div class="kpi-value"><?= $pwdCount ?></div></div></div>
  <div class="col-md-3"><div class="kpi"><span class="kpi-label">Registered Voters</span><div class="kpi-value"><?= $voterCount ?></div></div></div>
  <div class="col-md-3"><div class="kpi"><span class="kpi-label">4Ps Beneficiaries</span><div class="kpi-value"><?= $_4psCount ?></div></div></div>
</div>
<div class="row g-4 mb-4">
  <div class="col-md-4"><div class="card"><div class="card-header fw-semibold">Gender Distribution</div>
    <div class="card-body"><canvas id="chartGender" style="max-height:200px;"></canvas></div></div></div>
  <div class="col-md-4"><div class="card"><div class="card-header fw-semibold">Civil Status</div>
    <div class="card-body"><canvas id="chartCivil" style="max-height:200px;"></canvas></div></div></div>
  <div class="col-md-4"><div class="card"><div class="card-header fw-semibold">Employment Status</div>
    <div class="card-body"><canvas id="chartEmp" style="max-height:200px;"></canvas></div></div></div>
</div>
<div class="card"><div class="card-header fw-semibold">Educational Attainment</div>
<div class="card-body p-0">
<table id="reportTable" class="table table-hover mb-0">
  <thead><tr><th>Level</th><th>Count</th><th>Percentage</th></tr></thead>
  <tbody>
    <?php $totalEdu = array_sum(array_column($eduDist,'cnt')); ?>
    <?php foreach ($eduDist as $e): ?>
    <tr><td><?= htmlspecialchars($e['educational_attainment'] ?? 'N/A') ?></td><td><?= $e['cnt'] ?></td>
    <td><?= $totalEdu > 0 ? round($e['cnt']/$totalEdu*100,1) : 0 ?>%</td></tr>
    <?php endforeach; ?>
  </tbody>
</table></div></div>
<script>
<?php if (!empty($genderDist)): ?>
new Chart(document.getElementById('chartGender'),{type:'doughnut',data:{labels:<?= json_encode(array_column($genderDist,'gender')) ?>,datasets:[{data:<?= json_encode(array_map('intval',array_column($genderDist,'cnt'))) ?>,backgroundColor:[CHART_PALETTE[0],CHART_PALETTE[4],CHART_PALETTE[1]]}]},options:{responsive:true,plugins:{legend:{position:'bottom'}}}});
<?php endif; ?>
<?php if (!empty($civilDist)): ?>
new Chart(document.getElementById('chartCivil'),{type:'pie',data:{labels:<?= json_encode(array_column($civilDist,'civil_status')) ?>,datasets:[{data:<?= json_encode(array_map('intval',array_column($civilDist,'cnt'))) ?>,backgroundColor:CHART_PALETTE}]},options:{responsive:true,plugins:{legend:{position:'bottom'}}}});
<?php endif; ?>
<?php if (!empty($empDist)): ?>
new Chart(document.getElementById('chartEmp'),{type:'bar',data:{labels:<?= json_encode(array_column($empDist,'employment_status')) ?>,datasets:[{data:<?= json_encode(array_map('intval',array_column($empDist,'cnt'))) ?>,backgroundColor:CHART_PALETTE[0],borderRadius:4,maxBarThickness:36}]},options:{responsive:true,plugins:{legend:{display:false}},scales:{y:{beginAtZero:true}}}});
<?php endif; ?>
</script>

<?php elseif ($reportType === 'income'): ?>
<h5 class="section-title">Household Income Report</h5>
<div class="row g-3 mb-4">
  <div class="col-md-2"><div class="kpi"><span class="kpi-label">No Income</span><div class="kpi-value"><?= $incomeBrackets['no_income'] ?></div></div></div>
  <div class="col-md-2"><div class="kpi"><span class="kpi-label">Low (&le;5K)</span><div class="kpi-value"><?= $incomeBrackets['low'] ?></div></div></div>
  <div class="col-md-2"><div class="kpi"><span class="kpi-label">Mid-Low (5K-15K)</span><div class="kpi-value"><?= $incomeBrackets['mid_low'] ?></div></div></div>
  <div class="col-md-2"><div class="kpi"><span class="kpi-label">Middle (15K-50K)</span><div class="kpi-value"><?= $incomeBrackets['middle'] ?></div></div></div>
  <div class="col-md-2"><div class="kpi"><span class="kpi-label">High (&gt;50K)</span><div class="kpi-value"><?= $incomeBrackets['high'] ?></div></div></div>
  <div class="col-md-2"><div class="kpi"><span class="kpi-label">Avg Income</span><div class="kpi-value"><?= formatCurrency($incomeBrackets['avg_income'] ?? 0) ?></div></div></div>
</div>
<div class="card"><div class="card-header fw-semibold">Average Income by Purok</div>
<div class="card-body p-0">
<table id="reportTable" class="table table-hover mb-0">
  <thead><tr><th>Purok</th><th>Avg Monthly Income</th><th>Residents</th></tr></thead>
  <tbody>
    <?php foreach ($incomeByPurok as $row): ?>
    <tr><td><?= htmlspecialchars($row['purok']) ?></td><td><?= formatCurrency($row['avg_income'] ?? 0) ?></td><td><?= $row['cnt'] ?></td></tr>
    <?php endforeach; ?>
  </tbody>
</table></div></div>

<?php elseif ($reportType === 'geographic'): ?>
<h5 class="section-title">Geographic / Population Report</h5>
<div class="card mb-4"><div class="card-body"><canvas id="purokPopChart" style="max-height:220px;"></canvas></div></div>
<div class="card"><div class="card-header d-flex justify-content-between"><span class="fw-semibold">Population by Purok</span><span class="badge bg-primary">Total: <?= $totalPop ?></span></div>
<div class="card-body p-0">
<table id="reportTable" class="table table-hover mb-0">
  <thead><tr><th>Purok</th><th>Total Population</th><th>Male</th><th>Female</th><th>Households</th><th>% of Total</th></tr></thead>
  <tbody>
    <?php foreach ($popByPurok as $row): ?>
    <tr>
      <td class="fw-semibold"><?= htmlspecialchars($row['name']) ?></td>
      <td><?= $row['population'] ?></td>
      <td><?= $row['males'] ?></td>
      <td><?= $row['females'] ?></td>
      <td><?= $row['households'] ?></td>
      <td><?= $totalPop > 0 ? round($row['population']/$totalPop*100,1) : 0 ?>%</td>
    </tr>
    <?php endforeach; ?>
  </tbody>
</table></div></div>
<script>
new Chart(document.getElementById('purokPopChart'),{type:'bar',data:{labels:<?= json_encode(array_column($popByPurok,'name')) ?>,datasets:[{label:'Males',data:<?= json_encode(array_map('intval',array_column($popByPurok,'males'))) ?>,backgroundColor:CHART_PALETTE[0],borderRadius:4,maxBarThickness:28},{label:'Females',data:<?= json_encode(array_map('intval',array_column($popByPurok,'females'))) ?>,backgroundColor:CHART_PALETTE[4],borderRadius:4,maxBarThickness:28}]},options:{responsive:true,scales:{x:{stacked:false},y:{beginAtZero:true}}}});
</script>

<?php elseif ($reportType === 'benefits'): ?>
<h5 class="section-title">Benefits Utilization Report</h5>
<?php
$totalAss = array_sum(array_column($benefitSummary,'total_assignments'));
$totalDisb = array_sum(array_column($benefitSummary,'total_disbursed'));
?>
<div class="row g-3 mb-4">
  <div class="col-md-4"><div class="kpi"><span class="kpi-label">Total Assignments</span><div class="kpi-value"><?= $totalAss ?></div></div></div>
  <div class="col-md-4"><div class="kpi"><span class="kpi-label">Total Disbursed</span><div class="kpi-value"><?= formatCurrency($totalDisb) ?></div></div></div>
  <div class="col-md-4"><div class="kpi"><span class="kpi-label">Active Programs</span><div class="kpi-value"><?= count($benefitSummary) ?></div></div></div>
</div>
<div class="card"><div class="card-header fw-semibold">Programs Summary</div>
<div class="card-body p-0">
<table id="reportTable" class="table table-hover mb-0">
  <thead><tr><th>Program</th><th>Type</th><th>Program Amount</th><th>Assignments</th><th>Active</th><th>Total Disbursed</th></tr></thead>
  <tbody>
    <?php foreach ($benefitSummary as $b): ?>
    <tr>
      <td class="fw-semibold"><?= htmlspecialchars($b['name']) ?></td>
      <td><span class="badge bg-info"><?= $b['type'] ?></span></td>
      <td><?= formatCurrency((float)$b['amount']) ?></td>
      <td><?= $b['total_assignments'] ?></td>
      <td><?= $b['active'] ?></td>
      <td><?= formatCurrency((float)$b['total_disbursed']) ?></td>
    </tr>
    <?php endforeach; ?>
  </tbody>
</table></div></div>

<?php elseif ($reportType === 'audit'): ?>
<h5 class="section-title">System Audit Report (<?= $dateFrom ?> to <?= $dateTo ?>)</h5>
<div class="row g-3 mb-4">
  <?php foreach ($auditModules as $am): ?>
  <div class="col-md-2"><div class="kpi"><span class="kpi-label"><?= htmlspecialchars($am['module']) ?></span><div class="kpi-value"><?= $am['cnt'] ?></div></div></div>
  <?php endforeach; ?>
</div>
<div class="card"><div class="card-header fw-semibold">Audit Entries</div>
<div class="card-body p-0">
<table id="reportTable" class="table table-hover datatable mb-0">
  <thead><tr><th>Date/Time</th><th>User</th><th>Action</th><th>Module</th><th>Description</th><th>IP</th></tr></thead>
  <tbody>
    <?php foreach ($auditLogs as $log): ?>
    <tr>
      <td><small><?= formatDateTime($log['created_at']) ?></small></td>
      <td><?= htmlspecialchars($log['user_name'] ?? 'System') ?></td>
      <td><span class="badge bg-primary"><?= htmlspecialchars($log['action']) ?></span></td>
      <td><?= htmlspecialchars($log['module']) ?></td>
      <td><small><?= htmlspecialchars(truncate($log['description'],70)) ?></small></td>
      <td><small class="text-muted"><?= htmlspecialchars($log['ip_address']) ?></small></td>
    </tr>
    <?php endforeach; ?>
  </tbody>
</table></div></div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
