<?php
/**
 * DocuNest - Benefits Management
 */
$page_title = 'Benefits';
require_once __DIR__ . '/includes/sidebar.php';

$db      = getDB();
$section = $_GET['section'] ?? 'programs';
$action  = $_GET['action']  ?? 'list';
$id      = (int)($_GET['id'] ?? 0);
$csrf    = $_GET['csrf'] ?? '';

// ── Program DELETE ────────────────────────────────────────
if ($action === 'delete_program' && $id && verifyCsrfToken($csrf)) {
    $db->prepare("UPDATE benefit_programs SET status='inactive' WHERE id=:id")->execute([':id'=>$id]);
    logAudit('DELETE','Benefits','Deactivated program ID: '.$id, $id);
    setFlash('success','Program deactivated.');
    redirect(BASE_URL . 'admin/benefits.php?section=programs');
}

// ── Assignment DELETE ─────────────────────────────────────
if ($action === 'delete_assign' && $id && verifyCsrfToken($csrf)) {
    $db->prepare("DELETE FROM resident_benefits WHERE id=:id")->execute([':id'=>$id]);
    logAudit('DELETE','Benefits','Deleted assignment ID: '.$id, $id);
    setFlash('success','Assignment removed.');
    redirect(BASE_URL . 'admin/benefits.php?section=assignments');
}

// ── POST handler ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('error','Security token invalid.');
        redirect(BASE_URL . 'admin/benefits.php');
    }

    $postAction  = $_POST['form_action'] ?? '';
    $postSection = $_POST['form_section'] ?? 'programs';

    if ($postSection === 'programs') {
        $postId  = (int)($_POST['program_id'] ?? 0);
        $fields  = [
            'name'        => sanitize($_POST['name'] ?? ''),
            'description' => sanitize($_POST['description'] ?? ''),
            'type'        => sanitize($_POST['type'] ?? 'Cash'),
            'amount'      => (float)($_POST['amount'] ?? 0),
            'eligibility' => sanitize($_POST['eligibility'] ?? ''),
            'status'      => sanitize($_POST['status'] ?? 'active'),
        ];
        if (empty($fields['name'])) { setFlash('error','Program name required.'); redirect(BASE_URL.'admin/benefits.php?section=programs'); }
        try {
            if ($postAction === 'add_program') {
                $stmt = $db->prepare("INSERT INTO benefit_programs (name, description, type, amount, eligibility, status, created_by, created_at) VALUES (:n,:d,:t,:a,:e,:s,:by,NOW())");
                $stmt->execute([':n'=>$fields['name'],':d'=>$fields['description']?:null,':t'=>$fields['type'],':a'=>$fields['amount'],':e'=>$fields['eligibility']?:null,':s'=>$fields['status'],':by'=>$currentUser['id']]);
                logAudit('CREATE','Benefits','Added program: '.$fields['name'], $db->lastInsertId());
                setFlash('success','Program added.');
            } else {
                $stmt = $db->prepare("UPDATE benefit_programs SET name=:n, description=:d, type=:t, amount=:a, eligibility=:e, status=:s WHERE id=:id");
                $stmt->execute([':n'=>$fields['name'],':d'=>$fields['description']?:null,':t'=>$fields['type'],':a'=>$fields['amount'],':e'=>$fields['eligibility']?:null,':s'=>$fields['status'],':id'=>$postId]);
                logAudit('UPDATE','Benefits','Updated program ID: '.$postId, $postId);
                setFlash('success','Program updated.');
            }
        } catch (Exception $e) { setFlash('error','Failed: '.$e->getMessage()); }
        redirect(BASE_URL . 'admin/benefits.php?section=programs');
    }

    if ($postSection === 'assignments') {
        $postId   = (int)($_POST['assign_id'] ?? 0);
        $fields   = [
            'resident_id'        => (int)($_POST['resident_id'] ?? 0),
            'benefit_program_id' => (int)($_POST['benefit_program_id'] ?? 0),
            'status'             => sanitize($_POST['status'] ?? 'applied'),
            'amount_received'    => (float)($_POST['amount_received'] ?? 0),
            'start_date'         => sanitize($_POST['start_date'] ?? ''),
            'end_date'           => sanitize($_POST['end_date'] ?? ''),
            'notes'              => sanitize($_POST['notes'] ?? ''),
        ];
        try {
            if ($postAction === 'add_assignment') {
                $stmt = $db->prepare("INSERT INTO resident_benefits (resident_id, benefit_program_id, status, amount_received, start_date, end_date, notes, processed_by, created_at) VALUES (:r,:b,:s,:a,:sd,:ed,:n,:by,NOW())");
                $stmt->execute([':r'=>$fields['resident_id'],':b'=>$fields['benefit_program_id'],':s'=>$fields['status'],':a'=>$fields['amount_received'],':sd'=>$fields['start_date']?:null,':ed'=>$fields['end_date']?:null,':n'=>$fields['notes']?:null,':by'=>$currentUser['id']]);
                logAudit('CREATE','Benefits','Added benefit assignment', $db->lastInsertId());
                setFlash('success','Assignment added.');
            } else {
                $stmt = $db->prepare("UPDATE resident_benefits SET status=:s, amount_received=:a, start_date=:sd, end_date=:ed, notes=:n, processed_by=:by WHERE id=:id");
                $stmt->execute([':s'=>$fields['status'],':a'=>$fields['amount_received'],':sd'=>$fields['start_date']?:null,':ed'=>$fields['end_date']?:null,':n'=>$fields['notes']?:null,':by'=>$currentUser['id'],':id'=>$postId]);
                logAudit('UPDATE','Benefits','Updated assignment ID: '.$postId, $postId);
                setFlash('success','Assignment updated.');
            }
        } catch (Exception $e) { setFlash('error','Failed: '.$e->getMessage()); }
        redirect(BASE_URL . 'admin/benefits.php?section=assignments');
    }
}

// ── Load data ─────────────────────────────────────────────
$programs  = $db->query("SELECT bp.*, u.name as creator, (SELECT COUNT(*) FROM resident_benefits rb WHERE rb.benefit_program_id=bp.id) as assign_count FROM benefit_programs bp LEFT JOIN users u ON bp.created_by=u.id ORDER BY bp.name")->fetchAll();
$activePrograms = array_filter($programs, fn($p) => $p['status'] === 'active');

// Resident picker searches as you type (shared with the household forms) instead of listing everyone
$residentLookupUrl = BASE_URL . 'admin/households.php?action=lookup&type=resident';

$filterProgram = (int)($_GET['program'] ?? 0);
$filterStatus  = sanitize($_GET['status'] ?? '');
$assignWhere   = '';
$assignParams  = [];
if ($filterProgram) { $assignWhere .= ' AND rb.benefit_program_id=:prog'; $assignParams[':prog'] = $filterProgram; }
if ($filterStatus)  { $assignWhere .= ' AND rb.status=:st';               $assignParams[':st']   = $filterStatus; }

// Stats over every matching assignment; the table below shows one page of them
$stats = $db->prepare(
    "SELECT COUNT(*) total, COALESCE(SUM(rb.amount_received),0) disbursed, COALESCE(SUM(rb.status='receiving'),0) receiving
     FROM resident_benefits rb JOIN residents r ON rb.resident_id=r.id JOIN benefit_programs bp ON rb.benefit_program_id=bp.id
     WHERE 1=1 {$assignWhere}"
);
$stats->execute($assignParams);
$stats = $stats->fetch();
$totalDisbursed   = (float)$stats['disbursed'];
$activeRecipients = (int)$stats['receiving'];
$totalAssignments = (int)$stats['total'];

[$pageNo, $offset] = pageParams();
$assignments = $db->prepare(
    "SELECT rb.*, CONCAT(r.first_name,' ',r.last_name) as resident_name, r.resident_no,
     bp.name as program_name, u.name as processor_name
     FROM resident_benefits rb
     JOIN residents r ON rb.resident_id=r.id
     JOIN benefit_programs bp ON rb.benefit_program_id=bp.id
     LEFT JOIN users u ON rb.processed_by=u.id
     WHERE 1=1 {$assignWhere}
     ORDER BY rb.created_at DESC, rb.id DESC LIMIT " . LIST_PER_PAGE . " OFFSET " . $offset
);
$assignments->execute($assignParams);
$assignments = $assignments->fetchAll();

// Edit forms pre-fill
$editProgram  = null;
$editAssign   = null;
if ($action === 'edit_program' && $id) {
    $stmt = $db->prepare("SELECT * FROM benefit_programs WHERE id=:id"); $stmt->execute([':id'=>$id]); $editProgram = $stmt->fetch();
}
if ($action === 'edit_assign' && $id) {
    $stmt = $db->prepare("SELECT * FROM resident_benefits WHERE id=:id"); $stmt->execute([':id'=>$id]); $editAssign = $stmt->fetch();
}
?>

<div class="page-head">
  <div>
    <h1 class="page-title">Benefits Management</h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0">
      <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
      <li class="breadcrumb-item active">Benefits</li>
    </ol></nav>
  </div>
</div>

<!-- Section Tabs -->
<ul class="nav nav-tabs mb-4" aria-label="Benefits sections">
  <li class="nav-item">
    <a data-spa class="nav-link <?= $section === 'programs' ? 'active' : '' ?>"<?= $section === 'programs' ? ' aria-current="page"' : '' ?> href="<?= BASE_URL ?>admin/benefits.php?section=programs">
      <i class="fas fa-list" aria-hidden="true"></i>Programs (<?= count($programs) ?>)
    </a>
  </li>
  <li class="nav-item">
    <a data-spa class="nav-link <?= $section === 'assignments' ? 'active' : '' ?>"<?= $section === 'assignments' ? ' aria-current="page"' : '' ?> href="<?= BASE_URL ?>admin/benefits.php?section=assignments">
      <i class="fas fa-users" aria-hidden="true"></i>Assignments (<?= $totalAssignments ?>)
    </a>
  </li>
</ul>

<?php if ($section === 'programs'): ?>
<!-- ── Programs Section ── -->
<div class="row g-4">
  <div class="col-xl-4">
    <div class="card program-form-card">
      <div class="card-header">
        <div>
          <?= $editProgram ? 'Edit Program' : 'Add Program' ?>
          <span class="card-subtitle"><?= $editProgram ? 'Update the details of this program' : 'Create a new benefit program' ?></span>
        </div>
      </div>
      <div class="card-body">
        <form method="POST" data-loading>
          <input type="hidden" name="csrf_token"   value="<?= generateCsrfToken() ?>">
          <input type="hidden" name="form_section" value="programs">
          <input type="hidden" name="form_action"  value="<?= $editProgram ? 'edit_program' : 'add_program' ?>">
          <?php if ($editProgram): ?><input type="hidden" name="program_id" value="<?= $editProgram['id'] ?>"><?php endif; ?>
          <div class="row g-3">
            <div class="col-12 col-md-6 col-xl-12">
              <label class="form-label">Program Name <span class="text-danger">*</span></label>
              <input type="text" name="name" class="form-control" placeholder="e.g. Senior Citizen Pension" value="<?= htmlspecialchars($editProgram['name'] ?? '') ?>" required>
            </div>
            <div class="col-6 col-md-3 col-xl-6">
              <label class="form-label">Type</label>
              <select name="type" class="form-select">
                <?php foreach (['Cash','Package','Service','Other'] as $t): ?>
                  <option value="<?= $t ?>" <?= ($editProgram['type'] ?? 'Cash') === $t ? 'selected' : '' ?>><?= $t ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-6 col-md-3 col-xl-6">
              <label class="form-label">Status</label>
              <select name="status" class="form-select">
                <option value="active" <?= ($editProgram['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>Active</option>
                <option value="inactive" <?= ($editProgram['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>Inactive</option>
              </select>
            </div>
            <div class="col-12 col-md-6 col-xl-12">
              <label class="form-label">Amount</label>
              <div class="input-group">
                <span class="input-group-text">&#8369;</span>
                <input type="number" name="amount" class="form-control" value="<?= htmlspecialchars($editProgram['amount'] ?? '0') ?>" min="0" step="0.01">
              </div>
            </div>
            <div class="col-12 col-md-6 col-xl-12">
              <label class="form-label">Description</label>
              <textarea name="description" class="form-control" rows="2" placeholder="Short summary of the program"><?= htmlspecialchars($editProgram['description'] ?? '') ?></textarea>
            </div>
            <div class="col-12">
              <label class="form-label">Eligibility Criteria</label>
              <textarea name="eligibility" class="form-control" rows="2" placeholder="Who qualifies for this program"><?= htmlspecialchars($editProgram['eligibility'] ?? '') ?></textarea>
            </div>
          </div>
          <div class="d-flex gap-2 justify-content-end mt-3 pt-3 border-top">
            <?php if ($editProgram): ?><a href="<?= BASE_URL ?>admin/benefits.php?section=programs" class="btn btn-outline-secondary">Cancel</a><?php endif; ?>
            <button type="submit" class="btn btn-primary"><?= $editProgram ? 'Save changes' : 'Add program' ?></button>
          </div>
        </form>
      </div>
    </div>
  </div>
  <div class="col-xl-8">
    <div class="card">
      <div class="card-header">
        <div>
          Benefit Programs
          <span class="card-subtitle"><?= count($programs) ?> program<?= count($programs) !== 1 ? 's' : '' ?> on record</span>
        </div>
      </div>
      <div class="card-body p-0">
        <table class="table table-hover datatable mb-0">
          <thead><tr><th>Name</th><th>Type</th><th>Amount</th><th>Recipients</th><th>Status</th><th class="no-print text-end">Actions</th></tr></thead>
          <tbody>
            <?php foreach ($programs as $p): ?>
            <tr>
              <td class="fw-semibold"><?= htmlspecialchars($p['name']) ?></td>
              <td><span class="badge bg-info"><?= $p['type'] ?></span></td>
              <td><?= formatCurrency($p['amount']) ?></td>
              <td><?= $p['assign_count'] ?></td>
              <td><span class="badge badge-status-<?= $p['status'] ?>"><?= ucfirst($p['status']) ?></span></td>
              <td class="no-print text-end">
                <a href="<?= BASE_URL ?>admin/benefits.php?section=programs&action=edit_program&id=<?= $p['id'] ?>" class="btn btn-warning btn-icon me-1" title="Edit"><i class="fas fa-edit"></i></a>
                <a href="<?= BASE_URL ?>admin/benefits.php?section=programs&action=delete_program&id=<?= $p['id'] ?>&csrf=<?= generateCsrfToken() ?>"
                   class="btn btn-danger btn-icon" data-confirm-delete="<?= htmlspecialchars($p['name']) ?>"><i class="fas fa-trash"></i></a>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<?php else: ?>
<!-- ── Assignments Section ── -->
<!-- Summary Stats -->
<div class="row g-3 mb-4">
  <div class="col-md-3"><div class="kpi"><span class="kpi-label">Total Assignments</span><div class="kpi-value"><?= $totalAssignments ?></div></div></div>
  <div class="col-md-3"><div class="kpi"><span class="kpi-label">Active Recipients</span><div class="kpi-value"><?= $activeRecipients ?></div></div></div>
  <div class="col-md-3"><div class="kpi"><span class="kpi-label">Total Disbursed</span><div class="kpi-value"><?= formatCurrency($totalDisbursed) ?></div></div></div>
  <div class="col-md-3"><div class="kpi"><span class="kpi-label">Active Programs</span><div class="kpi-value"><?= count($activePrograms) ?></div></div></div>
</div>

<div class="row g-4">
  <div class="col-lg-4">
    <div class="card">
      <div class="card-header"><i class="fas fa-<?= $editAssign ? 'edit' : 'plus' ?> me-2 text-primary"></i><?= $editAssign ? 'Edit' : 'Add' ?> Assignment</div>
      <div class="card-body">
        <form method="POST" data-loading>
          <input type="hidden" name="csrf_token"   value="<?= generateCsrfToken() ?>">
          <input type="hidden" name="form_section" value="assignments">
          <input type="hidden" name="form_action"  value="<?= $editAssign ? 'edit_assignment' : 'add_assignment' ?>">
          <?php if ($editAssign): ?><input type="hidden" name="assign_id" value="<?= $editAssign['id'] ?>"><?php endif; ?>
          <?php if (!$editAssign): ?>
          <div class="mb-3"><label class="form-label">Resident *</label>
            <select name="resident_id" class="form-select" required data-lookup="<?= htmlspecialchars($residentLookupUrl) ?>">
              <option value="">Select Resident</option>
            </select></div>
          <div class="mb-3"><label class="form-label">Program *</label>
            <select name="benefit_program_id" class="form-select" required>
              <option value="">Select Program</option>
              <?php foreach ($activePrograms as $p): ?>
                <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['name']) ?></option>
              <?php endforeach; ?>
            </select></div>
          <?php endif; ?>
          <div class="mb-3"><label class="form-label">Status</label>
            <select name="status" class="form-select">
              <?php foreach (['applied','approved','receiving','completed','terminated'] as $st): ?>
                <option value="<?= $st ?>" <?= ($editAssign['status'] ?? 'applied') === $st ? 'selected' : '' ?>><?= ucfirst($st) ?></option>
              <?php endforeach; ?>
            </select></div>
          <div class="mb-3"><label class="form-label">Amount Received (PHP)</label>
            <input type="number" name="amount_received" class="form-control" value="<?= htmlspecialchars($editAssign['amount_received'] ?? '0') ?>" min="0" step="0.01"></div>
          <div class="row g-2 mb-3">
            <div class="col-6"><label class="form-label">Start Date</label>
              <input type="date" name="start_date" class="form-control" value="<?= htmlspecialchars($editAssign['start_date'] ?? '') ?>"></div>
            <div class="col-6"><label class="form-label">End Date</label>
              <input type="date" name="end_date" class="form-control" value="<?= htmlspecialchars($editAssign['end_date'] ?? '') ?>"></div>
          </div>
          <div class="mb-3"><label class="form-label">Notes</label>
            <textarea name="notes" class="form-control" rows="2"><?= htmlspecialchars($editAssign['notes'] ?? '') ?></textarea></div>
          <button type="submit" class="btn btn-primary"><i class="fas fa-save me-2"></i>Save</button>
          <?php if ($editAssign): ?><a href="<?= BASE_URL ?>admin/benefits.php?section=assignments" class="btn btn-outline-secondary ms-2">Cancel</a><?php endif; ?>
        </form>
      </div>
    </div>
  </div>
  <div class="col-lg-8">
    <!-- Filters -->
    <div class="card mb-3">
      <div class="card-body py-2">
        <form method="GET" class="row g-2 align-items-end">
          <input type="hidden" name="section" value="assignments">
          <div class="col-auto">
            <select name="program" class="form-select form-select-sm">
              <option value="">All Programs</option>
              <?php foreach ($programs as $p): ?><option value="<?= $p['id'] ?>" <?= $filterProgram==$p['id']?'selected':'' ?>><?= htmlspecialchars($p['name']) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="col-auto">
            <select name="status" class="form-select form-select-sm">
              <option value="">All Status</option>
              <?php foreach (['applied','approved','receiving','completed','terminated'] as $st): ?>
                <option value="<?= $st ?>" <?= $filterStatus===$st?'selected':'' ?>><?= ucfirst($st) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-auto">
            <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter me-1"></i>Filter</button>
            <a href="<?= BASE_URL ?>admin/benefits.php?section=assignments" class="btn btn-outline-secondary btn-sm ms-1">Reset</a>
          </div>
        </form>
      </div>
    </div>
    <div class="card">
      <div class="card-body p-0">
        <table class="table table-hover datatable mb-0" data-server-paged>
          <thead><tr><th>Resident</th><th>Program</th><th>Status</th><th>Amount</th><th>Start Date</th><th class="no-print">Actions</th></tr></thead>
          <tbody>
            <?php foreach ($assignments as $a): ?>
            <tr>
              <td><?= htmlspecialchars($a['resident_name']) ?><br><small class="text-muted"><?= htmlspecialchars($a['resident_no']) ?></small></td>
              <td><?= htmlspecialchars($a['program_name']) ?></td>
              <td><span class="badge bg-secondary"><?= ucfirst($a['status']) ?></span></td>
              <td><?= formatCurrency($a['amount_received']) ?></td>
              <td><small><?= formatDate($a['start_date']) ?></small></td>
              <td class="no-print">
                <a href="<?= BASE_URL ?>admin/benefits.php?section=assignments&action=edit_assign&id=<?= $a['id'] ?>" class="btn btn-warning btn-icon me-1"><i class="fas fa-edit"></i></a>
                <a href="<?= BASE_URL ?>admin/benefits.php?section=assignments&action=delete_assign&id=<?= $a['id'] ?>&csrf=<?= generateCsrfToken() ?>"
                   class="btn btn-danger btn-icon" data-confirm-delete="this assignment"><i class="fas fa-trash"></i></a>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?= listFooter($totalAssignments, $pageNo) ?>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
