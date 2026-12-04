<?php
/**
 * DocuNest - Audit Log Viewer
 */
$page_title = 'Audit Log';
require_once __DIR__ . '/includes/sidebar.php';

$db = getDB();

// Filters
$filterUser   = sanitize($_GET['user'] ?? '');
$filterModule = sanitize($_GET['module'] ?? '');
$filterAction = sanitize($_GET['action'] ?? '');
$dateFrom     = sanitize($_GET['date_from'] ?? date('Y-m-01'));
$dateTo       = sanitize($_GET['date_to']   ?? date('Y-m-d'));

$where  = "WHERE al.created_at BETWEEN :from AND :to";
$params = [':from' => $dateFrom . ' 00:00:00', ':to' => $dateTo . ' 23:59:59'];

if (!empty($filterUser))   { $where .= " AND al.user_name LIKE :user";   $params[':user']   = '%'.$filterUser.'%'; }
if (!empty($filterModule)) { $where .= " AND al.module = :module";        $params[':module'] = $filterModule; }
if (!empty($filterAction)) { $where .= " AND al.action = :action";        $params[':action'] = $filterAction; }

$listSql = "SELECT al.*, u.role as user_role FROM audit_logs al
     LEFT JOIN users u ON al.user_id=u.id
     $where ORDER BY al.created_at DESC, al.id DESC";

// Every matching entry as CSV, streamed (the log grows by thousands of rows a month)
if (($_GET['export'] ?? '') === 'csv') {
    logAudit('EXPORT', 'Audit', "Exported audit log {$dateFrom} to {$dateTo}");
    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $stmt = $db->prepare($listSql);
    $stmt->execute($params);
    streamCsv('audit_log', ['#', 'Date/Time', 'User', 'Role', 'Action', 'Module', 'Description', 'Record ID', 'IP Address'], $stmt,
        fn($l) => [$l['id'], $l['created_at'], $l['user_name'] ?? 'System', $l['user_role'] ? roleLabel($l['user_role']) : '',
                   $l['action'], $l['module'], $l['description'], $l['record_id'], $l['ip_address']]);
}

[$pageNo, $offset] = pageParams();
$stmt = $db->prepare("SELECT COUNT(*) FROM audit_logs al $where");
$stmt->execute($params);
$totalRows = (int)$stmt->fetchColumn();
$stmt = $db->prepare($listSql . ' LIMIT ' . LIST_PER_PAGE . ' OFFSET ' . $offset);
$stmt->execute($params);
$logs = $stmt->fetchAll();

// Distinct modules and actions for filter dropdowns
$modules = $db->query("SELECT DISTINCT module FROM audit_logs ORDER BY module")->fetchAll(PDO::FETCH_COLUMN);
$actions = $db->query("SELECT DISTINCT action FROM audit_logs ORDER BY action")->fetchAll(PDO::FETCH_COLUMN);
?>

<div class="page-head">
  <div>
    <h1 class="page-title">Audit Log</h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0">
      <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
      <li class="breadcrumb-item active">Audit Log</li>
    </ol></nav>
  </div>
  <div class="d-flex gap-2">
    <a href="?<?= htmlspecialchars(http_build_query(['export' => 'csv', 'page' => null] + $_GET)) ?>" class="btn btn-outline-success btn-sm no-print" download>
      <i class="fas fa-file-csv me-1"></i>Export CSV
    </a>
    <button onclick="printPage()" class="btn btn-outline-secondary btn-sm no-print">
      <i class="fas fa-print me-1"></i>Print
    </button>
  </div>
</div>

<!-- Filters -->
<div class="card mb-3 no-print">
  <div class="card-body py-2">
    <form method="GET" class="row g-2 align-items-end flex-wrap">
      <div class="col-auto">
        <label class="form-label small mb-1">From</label>
        <input type="date" name="date_from" class="form-control form-control-sm" value="<?= $dateFrom ?>">
      </div>
      <div class="col-auto">
        <label class="form-label small mb-1">To</label>
        <input type="date" name="date_to" class="form-control form-control-sm" value="<?= $dateTo ?>">
      </div>
      <div class="col-auto">
        <label class="form-label small mb-1">User</label>
        <input type="text" name="user" class="form-control form-control-sm" value="<?= htmlspecialchars($filterUser) ?>" placeholder="Search user...">
      </div>
      <div class="col-auto">
        <label class="form-label small mb-1">Module</label>
        <select name="module" class="form-select form-select-sm">
          <option value="">All Modules</option>
          <?php foreach ($modules as $m): ?>
            <option value="<?= htmlspecialchars($m) ?>" <?= $filterModule === $m ? 'selected' : '' ?>><?= htmlspecialchars($m) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-auto">
        <label class="form-label small mb-1">Action</label>
        <select name="action" class="form-select form-select-sm">
          <option value="">All Actions</option>
          <?php foreach ($actions as $a): ?>
            <option value="<?= htmlspecialchars($a) ?>" <?= $filterAction === $a ? 'selected' : '' ?>><?= htmlspecialchars($a) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-auto">
        <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter me-1"></i>Filter</button>
        <a href="<?= BASE_URL ?>admin/audit.php" class="btn btn-outline-secondary btn-sm ms-1">Reset</a>
      </div>
    </form>
  </div>
</div>

<!-- Summary badges -->
<div class="d-flex gap-2 mb-3 flex-wrap">
  <span class="badge bg-primary-subtle text-primary px-3 py-2">
    <i class="fas fa-list me-1"></i><?= count($logs) ?> entries shown
  </span>
  <span class="badge bg-info-subtle text-info px-3 py-2">
    <i class="fas fa-calendar me-1"></i><?= $dateFrom ?> to <?= $dateTo ?>
  </span>
</div>

<!-- Table -->
<div class="card">
  <div class="card-body p-0">
    <?php if (empty($logs)): ?>
      <div class="p-4 text-center text-muted">
        <i class="fas fa-clipboard-list fa-2x mb-2 d-block opacity-50"></i>
        No audit entries found for the selected filters.
      </div>
    <?php else: ?>
      <div class="table-responsive">
        <table id="auditTable" class="table table-hover datatable mb-0" data-server-paged>
          <thead>
            <tr>
              <th>#</th>
              <th>Date/Time</th>
              <th>User</th>
              <th>Action</th>
              <th>Module</th>
              <th>Description</th>
              <th>Record ID</th>
              <th>IP Address</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($logs as $i => $log): ?>
            <tr>
              <td><?= $log['id'] ?></td>
              <td><small><?= formatDateTime($log['created_at']) ?></small></td>
              <td>
                <span class="fw-semibold"><?= htmlspecialchars($log['user_name'] ?? 'System') ?></span>
                <?php if (!empty($log['user_role'])): ?>
                  <br><span class="badge badge-role-<?= $log['user_role'] ?>" style="font-size:.65rem;"><?= htmlspecialchars(roleLabel($log['user_role'])) ?></span>
                <?php endif; ?>
              </td>
              <td>
                <?php
                $actionColors = [
                  'CREATE' => 'success', 'INSERT' => 'success',
                  'UPDATE' => 'warning', 'EDIT'   => 'warning',
                  'DELETE' => 'danger',  'LOGIN'  => 'primary',
                  'LOGOUT' => 'secondary','APPROVE'=> 'info',
                  'REJECT' => 'danger',
                ];
                $color = $actionColors[$log['action']] ?? 'secondary';
                ?>
                <span class="badge bg-<?= $color ?>"><?= htmlspecialchars($log['action']) ?></span>
              </td>
              <td><?= htmlspecialchars($log['module']) ?></td>
              <td><small><?= htmlspecialchars(truncate($log['description'], 80)) ?></small></td>
              <td><?= $log['record_id'] ? '#'.$log['record_id'] : '' ?></td>
              <td><small class="text-muted font-monospace"><?= htmlspecialchars($log['ip_address']) ?></small></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?= listFooter($totalRows, $pageNo) ?>
    <?php endif; ?>
  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
