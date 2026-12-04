<?php
/**
 * DocuNest - Barangay Blotter (Confidential)
 * Data Privacy Act (RA 10173): only the Punong Barangay and Lupon Tagapamayapa
 * can read case contents. The Secretary can file new entries but only sees the
 * case number and status. Every view is written to the audit trail.
 */
$page_title = 'Blotter';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/gis.php';

if (!can('blotter.view') && !can('blotter.create')) requirePermission('blotter.view');

$db     = getDB();
$action = $_GET['action'] ?? 'list';
$id     = (int)($_GET['id'] ?? 0);
$types  = ['Physical injury', 'Theft', 'Threats / harassment', 'Trespassing', 'Noise / public disturbance', 'Domestic dispute',
           'Property / boundary dispute', 'Debt / collection', 'VAWC (RA 9262)', 'Other'];
$statuses = [
    'filed'        => ['Filed',              'badge-status-pending'],
    'mediation'    => ['Under mediation',    'badge-status-published'],
    'conciliation' => ['For conciliation (Lupon)', 'badge-status-published'],
    'settled'      => ['Amicably settled',   'badge-status-active'],
    'referred'     => ['Referred (PNP / court)', 'badge-status-draft'],
    'dismissed'    => ['Dismissed',          'badge-status-archived'],
];
$puroks = $db->query("SELECT id, name, lat, lng FROM puroks ORDER BY id")->fetchAll();

/* ── POST ──────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) { setFlash('error', 'Security token invalid.'); redirect(BASE_URL . 'admin/blotter.php'); }
    $do = $_POST['do'] ?? '';

    if ($do === 'create') {
        requirePermission('blotter.create');
        $p = array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST);
        $dt = ($p['incident_date'] ?? '') . ' ' . (($p['incident_time'] ?? '') ?: '00:00');
        if (($p['complainant'] ?? '') === '' || ($p['narrative'] ?? '') === '' || !in_array($p['incident_type'] ?? '', $types, true) || !strtotime($dt)) {
            setFlash('error', 'Complainant, incident type, date and narrative are required.');
            redirect(BASE_URL . 'admin/blotter.php?action=add');
        }
        $year = date('Y');
        sequenceLock('blotter_case');               // two staff filing at once never get the same case no.
        $seq  = (int)$db->query("SELECT COUNT(*) FROM blotter_records WHERE case_no LIKE 'BLT-{$year}-%'")->fetchColumn() + 1;
        do {
            $caseNo = sprintf('BLT-%s-%04d', $year, $seq++);
            $exists = $db->prepare("SELECT 1 FROM blotter_records WHERE case_no=?"); $exists->execute([$caseNo]);
        } while ($exists->fetchColumn());
        $lat = is_numeric($p['lat'] ?? '') ? (float)$p['lat'] : null;
        $lng = is_numeric($p['lng'] ?? '') ? (float)$p['lng'] : null;
        $db->prepare("INSERT INTO blotter_records (case_no, incident_type, incident_date, purok_id, location, lat, lng, complainant, complainant_contact, respondent, narrative, created_by)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
           ->execute([$caseNo, $p['incident_type'], date('Y-m-d H:i:s', strtotime($dt)), (int)($p['purok_id'] ?? 0) ?: null,
                      mb_substr($p['location'] ?? '', 0, 255) ?: null, $lat, $lng, mb_substr($p['complainant'], 0, 150),
                      mb_substr($p['complainant_contact'] ?? '', 0, 50) ?: null, mb_substr($p['respondent'] ?? '', 0, 150) ?: null,
                      $p['narrative'], $currentUser['id']]);
        $newId = (int)$db->lastInsertId();
        logAudit('CREATE', 'Blotter', "Filed blotter case {$caseNo}", $newId);
        setFlash('success', "Blotter entry {$caseNo} recorded." . (can('blotter.view') ? '' : ' It is now visible only to the Punong Barangay and Lupon.'));
        redirect(BASE_URL . 'admin/blotter.php' . (can('blotter.view') ? '?action=view&id=' . $newId : ''));
    }

    if ($do === 'update') {
        requirePermission('blotter.manage');
        $bid = (int)$_POST['id'];
        $st = $_POST['status'] ?? 'filed';
        if (!isset($statuses[$st])) $st = 'filed';
        $hearing = trim($_POST['hearing_date'] ?? '');
        $db->prepare("UPDATE blotter_records SET status=?, action_taken=?, hearing_date=?, updated_by=? WHERE id=?")
           ->execute([$st, trim($_POST['action_taken'] ?? '') ?: null, $hearing !== '' && strtotime($hearing) ? date('Y-m-d H:i:s', strtotime($hearing)) : null, $currentUser['id'], $bid]);
        logAudit('UPDATE', 'Blotter', "Updated blotter case #{$bid} to '{$statuses[$st][0]}'", $bid);
        setFlash('success', 'Case updated.');
        redirect(BASE_URL . 'admin/blotter.php?action=view&id=' . $bid);
    }
}

$csrf = generateCsrfToken();
$confidential = '<div class="confidential-bar"><i class="fas fa-user-lock"></i><div><strong>Confidential.</strong> Blotter and dispute records are restricted to the Punong Barangay and the Lupon Tagapamayapa under the Data Privacy Act of 2012 (RA 10173) and the Katarungang Pambarangay law. Every access is logged.</div></div>';
?>

<?php if ($action === 'add'):
  requirePermission('blotter.create'); ?>
<div class="page-head">
  <div>
    <h1 class="page-title">New Blotter Entry</h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0"><li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/blotter.php">Blotter</a></li><li class="breadcrumb-item active">New entry</li></ol></nav>
  </div>
</div>
<?= $confidential ?>
<form method="POST" class="card" style="max-width:980px;">
  <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="do" value="create">
  <input type="hidden" name="lat" id="lat"><input type="hidden" name="lng" id="lng">
  <div class="card-body">
    <div class="form-section-title">Incident</div>
    <div class="row g-3 mb-3">
      <div class="col-md-5"><label class="form-label">Type <span class="text-danger">*</span></label><select name="incident_type" class="form-select" required><option value="">Select</option><?php foreach ($types as $t): ?><option><?= $t ?></option><?php endforeach; ?></select></div>
      <div class="col-md-4"><label class="form-label">Date <span class="text-danger">*</span></label><input type="date" name="incident_date" class="form-control" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required></div>
      <div class="col-md-3"><label class="form-label">Time</label><input type="time" name="incident_time" class="form-control"></div>
      <div class="col-md-4"><label class="form-label">Purok</label><select name="purok_id" class="form-select" id="purokSel"><option value=""> - </option><?php foreach ($puroks as $p): ?><option value="<?= $p['id'] ?>" data-lat="<?= $p['lat'] ?>" data-lng="<?= $p['lng'] ?>"><?= htmlspecialchars($p['name']) ?></option><?php endforeach; ?></select></div>
      <div class="col-md-8"><label class="form-label">Exact location / landmark</label><input name="location" class="form-control" placeholder="e.g. near the chapel, Purok 3 basketball court"></div>
      <div class="col-12">
        <label class="form-label">Pin on map <span class="text-muted fw-normal">(optional, used for hotspot mapping)</span></label>
        <div id="pinMap" class="gis-map" style="height:240px;border-radius:8px;border:1px solid var(--border);"></div>
      </div>
    </div>
    <div class="form-section-title">Parties</div>
    <div class="row g-3 mb-3">
      <div class="col-md-5"><label class="form-label">Complainant <span class="text-danger">*</span></label><input name="complainant" class="form-control" required></div>
      <div class="col-md-3"><label class="form-label">Complainant contact</label><input name="complainant_contact" class="form-control"></div>
      <div class="col-md-4"><label class="form-label">Respondent</label><input name="respondent" class="form-control"></div>
    </div>
    <div class="form-section-title">Narrative</div>
    <textarea name="narrative" class="form-control" rows="6" required placeholder="What happened, in the complainant's own words"></textarea>
  </div>
  <div class="card-footer bg-white d-flex justify-content-end gap-2">
    <a href="<?= BASE_URL ?>admin/blotter.php" class="btn btn-outline-secondary">Cancel</a>
    <button class="btn btn-primary">Record entry</button>
  </div>
</form>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/leaflet/leaflet.css">
<script src="<?= BASE_URL ?>assets/vendor/leaflet/leaflet.js"></script>
<script src="<?= asset('assets/js/gis.js') ?>"></script>
<script>
(function () {
  const map = DocuNestGIS.baseMap('pinMap', <?= json_encode(gisCenter()) ?>);
  let pin = null;
  function setPin(ll) {
    if (!pin) pin = L.marker(ll, { draggable: true }).addTo(map).on('dragend', () => setPin(pin.getLatLng()));
    pin.setLatLng(ll);
    document.getElementById('lat').value = ll.lat.toFixed(7); document.getElementById('lng').value = ll.lng.toFixed(7);
  }
  map.on('click', e => setPin(e.latlng));
  document.getElementById('purokSel').addEventListener('change', e => {
    const o = e.target.selectedOptions[0];
    if (o && o.dataset.lat) map.setView([o.dataset.lat, o.dataset.lng], 17);
  });
})();
</script>

<?php elseif ($action === 'view'):
  requirePermission('blotter.view');
  $st = $db->prepare("SELECT b.*, p.name purok, u.name filed_by, u2.name updated_by_name FROM blotter_records b LEFT JOIN puroks p ON p.id=b.purok_id
                      LEFT JOIN users u ON u.id=b.created_by LEFT JOIN users u2 ON u2.id=b.updated_by WHERE b.id=?");
  $st->execute([$id]);
  $b = $st->fetch();
  if (!$b) { setFlash('error', 'Case not found.'); redirect(BASE_URL . 'admin/blotter.php'); }
  logAudit('VIEW', 'Blotter', "Viewed confidential blotter case {$b['case_no']}", $id);
  $s = $statuses[$b['status']] ?? [$b['status'], 'badge-status-draft'];
?>
<div class="page-head">
  <div>
    <h1 class="page-title d-flex align-items-center gap-2"><?= htmlspecialchars($b['case_no']) ?> <span class="badge <?= $s[1] ?>" style="font-size:.75rem;"><?= $s[0] ?></span></h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0"><li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/blotter.php">Blotter</a></li><li class="breadcrumb-item active"><?= htmlspecialchars($b['case_no']) ?></li></ol></nav>
  </div>
  <button onclick="printPage()" class="btn btn-outline-secondary btn-sm no-print"><i class="fas fa-print"></i>Print</button>
</div>
<?= $confidential ?>
<div class="row g-3">
  <div class="col-xl-8">
    <div class="card mb-3">
      <div class="card-header"><div><?= htmlspecialchars($b['incident_type']) ?><span class="card-subtitle"><?= formatDateTime($b['incident_date']) ?> &middot; <?= htmlspecialchars(trim(($b['purok'] ?? '') . ($b['location'] ? ', ' . $b['location'] : ''), ', ')) ?: 'Location not recorded' ?></span></div></div>
      <div class="card-body">
        <dl class="detail-grid mb-4">
          <div><dt>Complainant</dt><dd class="fw-600"><?= htmlspecialchars($b['complainant']) ?></dd></div>
          <div><dt>Contact</dt><dd><?= htmlspecialchars($b['complainant_contact'] ?: ' - ') ?></dd></div>
          <div><dt>Respondent</dt><dd class="fw-600"><?= htmlspecialchars($b['respondent'] ?: ' - ') ?></dd></div>
          <div><dt>Filed by</dt><dd><?= htmlspecialchars($b['filed_by'] ?? ' - ') ?>, <?= formatDateTime($b['created_at']) ?></dd></div>
        </dl>
        <div class="form-section-title">Narrative</div>
        <div style="white-space:pre-wrap;line-height:1.7;"><?= htmlspecialchars($b['narrative']) ?></div>
        <?php if ($b['action_taken']): ?>
        <div class="form-section-title mt-4">Action taken</div>
        <div style="white-space:pre-wrap;line-height:1.7;"><?= htmlspecialchars($b['action_taken']) ?></div>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <div class="col-xl-4">
    <?php if (can('blotter.manage')): ?>
    <form method="POST" class="card mb-3 no-print">
      <div class="card-header">Update case</div>
      <div class="card-body">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="do" value="update"><input type="hidden" name="id" value="<?= $b['id'] ?>">
        <label class="form-label">Status</label>
        <select name="status" class="form-select mb-3"><?php foreach ($statuses as $k => $v): ?><option value="<?= $k ?>" <?= $b['status'] === $k ? 'selected' : '' ?>><?= $v[0] ?></option><?php endforeach; ?></select>
        <label class="form-label">Hearing / mediation schedule</label>
        <input type="datetime-local" name="hearing_date" class="form-control mb-3" value="<?= $b['hearing_date'] ? date('Y-m-d\TH:i', strtotime($b['hearing_date'])) : '' ?>">
        <label class="form-label">Action taken / settlement</label>
        <textarea name="action_taken" class="form-control mb-3" rows="4"><?= htmlspecialchars($b['action_taken'] ?? '') ?></textarea>
        <button class="btn btn-primary w-100">Save</button>
        <?php if ($b['updated_by_name']): ?><div class="form-text text-center mt-2">Last updated by <?= htmlspecialchars($b['updated_by_name']) ?>, <?= formatDateTime($b['updated_at']) ?></div><?php endif; ?>
      </div>
    </form>
    <?php endif; ?>
    <?php if ($b['lat']): ?>
    <div class="card"><div class="card-body p-0"><div id="caseMap" class="gis-map" style="height:220px;"></div></div></div>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/leaflet/leaflet.css">
    <script src="<?= BASE_URL ?>assets/vendor/leaflet/leaflet.js"></script>
    <script src="<?= asset('assets/js/gis.js') ?>"></script>
    <script>const m = DocuNestGIS.baseMap('caseMap', { lat: <?= (float)$b['lat'] ?>, lng: <?= (float)$b['lng'] ?>, zoom: 17 }); L.marker([<?= (float)$b['lat'] ?>, <?= (float)$b['lng'] ?>]).addTo(m);</script>
    <?php endif; ?>
  </div>
</div>

<?php else: /* list */
  $full = can('blotter.view');
  $f = $_GET['status'] ?? '';
  $sql = "SELECT b.*, p.name purok FROM blotter_records b LEFT JOIN puroks p ON p.id=b.purok_id";
  $args = [];
  $where = [];
  if (!$full) { $where[] = 'b.created_by = ?'; $args[] = $currentUser['id']; }
  if (isset($statuses[$f])) { $where[] = 'b.status = ?'; $args[] = $f; }
  $fq = trim($_GET['q'] ?? '');
  if ($fq !== '') {
    // Only staff who may read cases can search by party names
    $where[] = $full ? '(b.case_no LIKE ? OR b.complainant LIKE ? OR b.respondent LIKE ?)' : 'b.case_no LIKE ?';
    array_push($args, ...array_fill(0, $full ? 3 : 1, '%' . $fq . '%'));
  }
  $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
  [$pageNo, $offset] = pageParams();
  $stmt = $db->prepare('SELECT COUNT(*) FROM blotter_records b' . $whereSql);
  $stmt->execute($args);
  $totalRows = (int)$stmt->fetchColumn();
  $stmt = $db->prepare($sql . $whereSql . ' ORDER BY b.incident_date DESC, b.id DESC LIMIT ' . LIST_PER_PAGE . ' OFFSET ' . $offset);
  $stmt->execute($args);
  $rows = $stmt->fetchAll();
  if ($full) logAudit('VIEW', 'Blotter', 'Opened blotter case list (' . $totalRows . ' cases)');
  $counts = array_column($db->query("SELECT status, COUNT(*) c FROM blotter_records GROUP BY status")->fetchAll(), 'c', 'status');
?>
<div class="page-head">
  <div>
    <h1 class="page-title">Barangay Blotter</h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0"><li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li><li class="breadcrumb-item active">Blotter</li></ol></nav>
  </div>
  <?php if (can('blotter.create')): ?><a href="?action=add" class="btn btn-primary btn-sm"><i class="fas fa-plus"></i>New entry</a><?php endif; ?>
</div>
<?= $confidential ?>

<?php if ($full): ?>
<div class="row g-3 mb-3">
  <?php foreach (['filed' => 'tone-amber', 'mediation' => 'tone-blue', 'conciliation' => 'tone-violet', 'settled' => 'tone-green'] as $k => $tone): ?>
  <div class="col-6 col-xl-3"><a href="?status=<?= $k ?>" class="kpi kpi-compact text-decoration-none"><span class="kpi-icon <?= $tone ?>"><i class="fas fa-folder"></i></span><div><span class="kpi-label"><?= $statuses[$k][0] ?></span><div class="kpi-value"><?= (int)($counts[$k] ?? 0) ?></div></div></a></div>
  <?php endforeach; ?>
</div>
<?php else: ?>
<div class="alert alert-info"><i class="fas fa-circle-info me-1"></i>Your role can file blotter entries but cannot read them. Below are the case numbers you filed and their current status.</div>
<?php endif; ?>

<div class="card">
  <div class="card-body p-0">
    <form method="GET" class="d-flex gap-2 p-2 border-bottom no-print">
      <?php if ($f): ?><input type="hidden" name="status" value="<?= htmlspecialchars($f) ?>"><?php endif; ?>
      <input type="search" name="q" class="form-control form-control-sm" style="max-width:260px;" placeholder="<?= $full ? 'Case no. or name' : 'Case no.' ?>" value="<?= htmlspecialchars($fq) ?>">
      <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-search"></i>Search</button>
    </form>
    <?php if (!$rows): ?>
      <div class="empty-state"><div class="empty-icon"><i class="fas fa-scale-balanced"></i></div><div class="empty-title">No blotter entries<?= $f || $fq !== '' ? ' match this filter' : '' ?></div></div>
    <?php else: ?>
    <table class="table table-hover datatable mb-0" data-server-paged>
      <thead><tr><th>Case no.</th><th>Incident date</th><th>Type</th><?php if ($full): ?><th>Complainant</th><th>Respondent</th><?php endif; ?><th>Purok</th><th>Status</th><?php if ($full): ?><th class="text-end">Actions</th><?php endif; ?></tr></thead>
      <tbody>
        <?php foreach ($rows as $r): $s = $statuses[$r['status']] ?? [$r['status'], 'badge-status-draft']; ?>
        <tr>
          <td><code><?= htmlspecialchars($r['case_no']) ?></code></td>
          <td data-order="<?= $r['incident_date'] ?>"><?= formatDate($r['incident_date']) ?></td>
          <td><?= $full ? htmlspecialchars($r['incident_type']) : '<span class="text-muted">Restricted</span>' ?></td>
          <?php if ($full): ?><td class="fw-600"><?= htmlspecialchars($r['complainant']) ?></td><td><?= htmlspecialchars($r['respondent'] ?? ' - ') ?></td><?php endif; ?>
          <td><?= htmlspecialchars($r['purok'] ?? ' - ') ?></td>
          <td><span class="badge <?= $s[1] ?>"><?= $s[0] ?></span></td>
          <?php if ($full): ?><td class="text-end"><a href="?action=view&id=<?= $r['id'] ?>" class="btn btn-sm btn-outline-secondary">Open</a></td><?php endif; ?>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?= listFooter($totalRows, $pageNo) ?>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
