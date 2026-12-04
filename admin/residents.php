<?php
/**
 * DocuNest - Resident Management
 */
$page_title = 'Residents';
require_once __DIR__ . '/includes/sidebar.php';

$db     = getDB();
$action = $_GET['action'] ?? 'list';
$id     = (int)($_GET['id'] ?? 0);
$csrf   = $_GET['csrf'] ?? '';

// ── RBAC: changing records needs residents.manage ─────────
if (in_array($action, ['approve', 'reject', 'delete', 'add', 'edit'], true) || $_SERVER['REQUEST_METHOD'] === 'POST') {
    requirePermission('residents.manage');
}

// ── Quick actions via GET ─────────────────────────────────
if ($action === 'approve' && $id && verifyCsrfToken($csrf)) {
    try {
        $stmt = $db->prepare("UPDATE residents SET status='active', approved_by=:uid, approved_at=NOW() WHERE id=:id AND status='pending'");
        $stmt->execute([':uid' => $currentUser['id'], ':id' => $id]);
        logAudit('APPROVE', 'Residents', 'Approved resident registration ID: ' . $id, $id);
        setFlash('success', 'Resident registration approved.');
    } catch (Exception $e) { setFlash('error', 'Failed to approve.'); }
    redirect(BASE_URL . 'admin/residents.php?action=pending');
}

if ($action === 'reject' && $id && verifyCsrfToken($csrf)) {
    try {
        $stmt = $db->prepare("UPDATE residents SET status='inactive', approved_by=:uid, approved_at=NOW() WHERE id=:id");
        $stmt->execute([':uid' => $currentUser['id'], ':id' => $id]);
        logAudit('REJECT', 'Residents', 'Rejected resident registration ID: ' . $id, $id);
        setFlash('warning', 'Resident registration rejected.');
    } catch (Exception $e) { setFlash('error', 'Failed to reject.'); }
    redirect(BASE_URL . 'admin/residents.php?action=pending');
}

if ($action === 'delete' && $id && verifyCsrfToken($csrf)) {
    try {
        $stmt = $db->prepare("UPDATE residents SET status='inactive' WHERE id=:id");
        $stmt->execute([':id' => $id]);
        logAudit('DELETE', 'Residents', 'Soft-deleted resident ID: ' . $id, $id);
        setFlash('success', 'Resident deactivated.');
    } catch (Exception $e) { setFlash('error', 'Failed to delete.'); }
    redirect(BASE_URL . 'admin/residents.php');
}

// ── POST: My Family consent (an adult lets their household head/parent act for them) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') === 'family_consent') {
    $rid = (int)($_POST['resident_id'] ?? 0);
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '') || $rid <= 0) {
        setFlash('error', 'Security token invalid.');
        redirect(BASE_URL . 'admin/residents.php');
    }
    $on = !empty($_POST['family_managed']);
    $db->prepare("UPDATE residents SET family_managed = ?, family_managed_at = ?, family_managed_by = ? WHERE id = ?")
       ->execute([$on ? 1 : 0, $on ? date('Y-m-d H:i:s') : null, $on ? (int)$currentUser['id'] : null, $rid]);
    logAudit('UPDATE', 'Residents', ($on ? 'Recorded consent: household head/parent may act for' : 'Withdrew My Family consent for') . " resident ID {$rid}", $rid);
    setFlash('success', $on ? 'Consent recorded. Their household head or parent can now help them from My Family.' : 'Consent withdrawn. Only they (or staff) can act for this adult now.');
    redirect(BASE_URL . 'admin/residents.php?action=view&id=' . $rid);
}

// ── POST: Add / Edit ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('error', 'Security token invalid.');
        redirect(BASE_URL . 'admin/residents.php');
    }

    $postAction = $_POST['form_action'] ?? 'add';
    $postId     = (int)($_POST['resident_id'] ?? 0);

    $fields = [
        'first_name'             => sanitize($_POST['first_name'] ?? ''),
        'middle_name'            => sanitize($_POST['middle_name'] ?? ''),
        'last_name'              => sanitize($_POST['last_name'] ?? ''),
        'suffix'                 => sanitize($_POST['suffix'] ?? ''),
        'date_of_birth'          => sanitize($_POST['date_of_birth'] ?? ''),
        'place_of_birth'         => sanitize($_POST['place_of_birth'] ?? ''),
        'gender'                 => sanitize($_POST['gender'] ?? ''),
        'civil_status'           => sanitize($_POST['civil_status'] ?? ''),
        'nationality'            => sanitize($_POST['nationality'] ?? 'Filipino'),
        'religion'               => sanitize($_POST['religion'] ?? ''),
        'contact_number'         => sanitize($_POST['contact_number'] ?? ''),
        'email'                  => sanitize($_POST['email'] ?? ''),
        'address'                => sanitize($_POST['address'] ?? ''),
        'purok_id'               => (int)($_POST['purok_id'] ?? 0),
        'employment_status'      => sanitize($_POST['employment_status'] ?? ''),
        'occupation'             => sanitize($_POST['occupation'] ?? ''),
        'monthly_income'         => (float)($_POST['monthly_income'] ?? 0),
        'educational_attainment' => sanitize($_POST['educational_attainment'] ?? ''),
        'voter_status'           => sanitize($_POST['voter_status'] ?? 'Not Registered'),
        'is_pwd'                 => isset($_POST['is_pwd']) ? 1 : 0,
        'is_senior'              => isset($_POST['is_senior']) ? 1 : 0,
        'is_4ps'                 => isset($_POST['is_4ps']) ? 1 : 0,
        'is_solo_parent'         => isset($_POST['is_solo_parent']) ? 1 : 0,
        'status'                 => sanitize($_POST['status'] ?? 'active'),
    ];

    // One record per person: block adding (or editing into) someone already on record
    if ($dup = findExistingResident($fields, $postAction === 'edit' ? $postId : 0)) {
        setFlash('error', "This person is already on record as {$dup['resident_no']} ({$dup['status']}). Open that record instead of creating another.");
        redirect(BASE_URL . 'admin/residents.php?action=' . ($postAction === 'edit' ? 'edit&id=' . $postId : 'add'));
    }

    // Profile photo upload
    $profilePhoto = null;
    if (!empty($_FILES['profile_photo']['name'])) {
        $profilePhoto = uploadFile($_FILES['profile_photo'], 'profiles');
        if (!$profilePhoto) {
            setFlash('error', 'Failed to upload photo. Check file type/size.');
            redirect(BASE_URL . 'admin/residents.php?action=' . ($postAction === 'edit' ? 'edit&id=' . $postId : 'add'));
        }
    }

    try {
        if ($postAction === 'add') {
            $residentNo = generateResidentNo();
            $stmt = $db->prepare(
                "INSERT INTO residents
                 (resident_no, first_name, middle_name, last_name, suffix, date_of_birth, place_of_birth,
                  gender, civil_status, nationality, religion, contact_number, email, address, purok_id,
                  employment_status, occupation, monthly_income, educational_attainment, voter_status,
                  is_pwd, is_senior, is_4ps, is_solo_parent, profile_photo, status, approved_by, approved_at, created_at)
                 VALUES
                 (:resident_no,:first_name,:middle_name,:last_name,:suffix,:dob,:pob,
                  :gender,:civil,:nat,:religion,:contact,:email,:address,:purok,
                  :emp,:occ,:income,:edu,:voter,:pwd,:senior,:_4ps,:solo,:photo,:status,:approver,NOW(),NOW())"
            );
            $stmt->execute([
                ':resident_no' => $residentNo,
                ':first_name'  => $fields['first_name'],
                ':middle_name' => $fields['middle_name'] ?: null,
                ':last_name'   => $fields['last_name'],
                ':suffix'      => $fields['suffix'] ?: null,
                ':dob'         => $fields['date_of_birth'] ?: null,
                ':pob'         => $fields['place_of_birth'] ?: null,
                ':gender'      => $fields['gender'],
                ':civil'       => $fields['civil_status'],
                ':nat'         => $fields['nationality'],
                ':religion'    => $fields['religion'] ?: null,
                ':contact'     => $fields['contact_number'] ?: null,
                ':email'       => $fields['email'] ?: null,
                ':address'     => $fields['address'],
                ':purok'       => $fields['purok_id'] ?: null,
                ':emp'         => $fields['employment_status'] ?: null,
                ':occ'         => $fields['occupation'] ?: null,
                ':income'      => $fields['monthly_income'],
                ':edu'         => $fields['educational_attainment'] ?: null,
                ':voter'       => $fields['voter_status'],
                ':pwd'         => $fields['is_pwd'],
                ':senior'      => $fields['is_senior'],
                ':_4ps'        => $fields['is_4ps'],
                ':solo'        => $fields['is_solo_parent'],
                ':photo'       => $profilePhoto,
                ':status'      => $fields['status'],
                ':approver'    => $currentUser['id'],
            ]);
            $newId = $db->lastInsertId();
            logAudit('CREATE', 'Residents', "Added resident: {$fields['first_name']} {$fields['last_name']}", $newId);
            setFlash('success', 'Resident added successfully.');
        } else {
            // Edit
            $photoSql = $profilePhoto ? ', profile_photo=:photo' : '';
            $stmt = $db->prepare(
                "UPDATE residents SET
                 first_name=:first_name, middle_name=:middle_name, last_name=:last_name, suffix=:suffix,
                 date_of_birth=:dob, place_of_birth=:pob, gender=:gender, civil_status=:civil,
                 nationality=:nat, religion=:religion, contact_number=:contact, email=:email,
                 address=:address, purok_id=:purok, employment_status=:emp, occupation=:occ,
                 monthly_income=:income, educational_attainment=:edu, voter_status=:voter,
                 is_pwd=:pwd, is_senior=:senior, is_4ps=:_4ps, is_solo_parent=:solo, status=:status{$photoSql}
                 WHERE id=:id"
            );
            $params = [
                ':first_name'  => $fields['first_name'],
                ':middle_name' => $fields['middle_name'] ?: null,
                ':last_name'   => $fields['last_name'],
                ':suffix'      => $fields['suffix'] ?: null,
                ':dob'         => $fields['date_of_birth'] ?: null,
                ':pob'         => $fields['place_of_birth'] ?: null,
                ':gender'      => $fields['gender'],
                ':civil'       => $fields['civil_status'],
                ':nat'         => $fields['nationality'],
                ':religion'    => $fields['religion'] ?: null,
                ':contact'     => $fields['contact_number'] ?: null,
                ':email'       => $fields['email'] ?: null,
                ':address'     => $fields['address'],
                ':purok'       => $fields['purok_id'] ?: null,
                ':emp'         => $fields['employment_status'] ?: null,
                ':occ'         => $fields['occupation'] ?: null,
                ':income'      => $fields['monthly_income'],
                ':edu'         => $fields['educational_attainment'] ?: null,
                ':voter'       => $fields['voter_status'],
                ':pwd'         => $fields['is_pwd'],
                ':senior'      => $fields['is_senior'],
                ':_4ps'        => $fields['is_4ps'],
                ':solo'        => $fields['is_solo_parent'],
                ':status'      => $fields['status'],
                ':id'          => $postId,
            ];
            if ($profilePhoto) $params[':photo'] = $profilePhoto;
            $stmt->execute($params);
            logAudit('UPDATE', 'Residents', "Updated resident ID: {$postId}", $postId);
            setFlash('success', 'Resident updated successfully.');
        }
    } catch (Exception $e) {
        setFlash('error', 'Operation failed: ' . $e->getMessage());
    }
    redirect(BASE_URL . 'admin/residents.php');
}

// ── Load data for forms/views ─────────────────────────────
$puroks = $db->query("SELECT id, name FROM puroks ORDER BY name")->fetchAll();

// View single resident
$resident = null;
if (in_array($action, ['edit','view']) && $id) {
    $stmt = $db->prepare("SELECT r.*, p.name as purok_name FROM residents r LEFT JOIN puroks p ON r.purok_id=p.id WHERE r.id=:id");
    $stmt->execute([':id' => $id]);
    $resident = $stmt->fetch();
    if (!$resident) { setFlash('error','Resident not found.'); redirect(BASE_URL . 'admin/residents.php'); }
}

// Filter params
$filterStatus     = sanitize($_GET['status'] ?? 'all');
$filterPurok      = (int)($_GET['purok'] ?? 0);
$filterRegistered = sanitize($_GET['registered'] ?? '');  // 'this-month' supported
$filterSearch     = trim($_GET['search'] ?? '');
$filterHh         = trim($_GET['hh'] ?? '');
$filterRole       = sanitize($_GET['role'] ?? 'all');

// Build list query
$where = '';
$params = [];
if ($action === 'pending') {
    $where = "WHERE r.status='pending'";
} elseif ($filterStatus !== 'all') {
    $where = "WHERE r.status=:status";
    $params[':status'] = $filterStatus;
}
if ($filterPurok > 0) {
    $where .= ($where ? ' AND' : 'WHERE') . " r.purok_id=:purok";
    $params[':purok'] = $filterPurok;
}
if ($filterRegistered === 'this-month' && $action !== 'pending') {
    $where .= ($where ? ' AND' : 'WHERE') . " r.created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')";
}
if ($filterSearch !== '') {
    // Native prepares: each named placeholder may appear only once, so number the repeats
    $where .= ($where ? ' AND' : 'WHERE') . " (r.first_name LIKE :q1 OR r.last_name LIKE :q2 OR r.resident_no LIKE :q3 OR CONCAT(r.first_name, ' ', r.last_name) LIKE :q4)";
    $params += array_fill_keys([':q1', ':q2', ':q3', ':q4'], '%' . $filterSearch . '%');
}
if ($filterHh !== '') {
    $where .= ($where ? ' AND' : 'WHERE') . " (h_mem.household_no LIKE :hh1 OR h_head.household_no LIKE :hh2)";
    $params += array_fill_keys([':hh1', ':hh2'], '%' . $filterHh . '%');
}
if ($filterRole !== 'all') {
    if ($filterRole === 'Head') {
        $where .= ($where ? ' AND' : 'WHERE') . " (h_head.id IS NOT NULL OR hm.relationship = 'Head')";
    } elseif ($filterRole === 'None') {
        $where .= ($where ? ' AND' : 'WHERE') . " (h_head.id IS NULL AND h_mem.id IS NULL)";
    } else {
        $where .= ($where ? ' AND' : 'WHERE') . " hm.relationship = :role";
        $params[':role'] = $filterRole;
    }
}

$residents = [];
$totalRows = 0;
[$pageNo, $offset] = pageParams();
if (in_array($action, ['list','pending'])) {
    $from = "FROM residents r
         LEFT JOIN puroks p ON r.purok_id=p.id
         LEFT JOIN household_members hm ON hm.resident_id=r.id
         LEFT JOIN households h_mem ON h_mem.id=hm.household_id AND h_mem.status='active'
         LEFT JOIN households h_head ON h_head.head_resident_id=r.id AND h_head.status='active'
         {$where}";
    $select = "SELECT r.id, r.resident_no, r.first_name, r.middle_name, r.last_name, r.suffix, r.gender,
                r.date_of_birth, r.status, r.created_at, r.profile_photo, r.id_file, r.id_type,
                p.name as purok_name,
                COALESCE(h_mem.household_no, h_head.household_no) as household_no,
                COALESCE(h_mem.id, h_head.id) as household_id,
                CASE
                  WHEN h_head.id IS NOT NULL THEN 'Head'
                  ELSE hm.relationship
                END as family_role
         {$from} ORDER BY r.created_at DESC, r.id DESC";

    // Full filtered list as CSV, streamed rather than built in the browser from one page
    if (($_GET['export'] ?? '') === 'csv' && can('residents.export')) {
        logAudit('EXPORT', 'Residents', 'Exported resident list to CSV');
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $stmt = $db->prepare($select);
        $stmt->execute($params);
        streamCsv('residents', ['Resident No.', 'Last Name', 'First Name', 'Middle Name', 'Suffix', 'Household No.', 'Family Role', 'Purok', 'Gender', 'Age', 'Status', 'Registered'],
            $stmt, fn($r) => [$r['resident_no'], $r['last_name'], $r['first_name'], $r['middle_name'], $r['suffix'], $r['household_no'], $r['family_role'],
                              $r['purok_name'], $r['gender'], getAge($r['date_of_birth']), $r['status'], formatDate($r['created_at'])]);
    }

    // Household joins only matter for counting when filtering on them
    $countFrom = ($filterHh !== '' || $filterRole !== 'all') ? $from : "FROM residents r {$where}";
    $stmt = $db->prepare("SELECT COUNT(*) {$countFrom}");
    $stmt->execute($params);
    $totalRows = (int)$stmt->fetchColumn();

    $stmt = $db->prepare($select . ' LIMIT ' . LIST_PER_PAGE . ' OFFSET ' . $offset);
    $stmt->execute($params);
    $residents = $stmt->fetchAll();
}

// View: household & benefits
$householdInfo = null;
$benefits = [];
if ($action === 'view' && $resident) {
    logAudit('VIEW', 'Residents', "Viewed record of {$resident['first_name']} {$resident['last_name']} ({$resident['resident_no']})", $id);
    $stmt = $db->prepare("SELECT h.*, p.name as purok_name,
                                 CASE WHEN h.head_resident_id=:rid1 THEN 'Head' ELSE hm.relationship END as member_role
                          FROM households h
                          LEFT JOIN puroks p ON h.purok_id=p.id
                          LEFT JOIN household_members hm ON hm.household_id=h.id AND hm.resident_id=:rid2
                          WHERE (h.head_resident_id=:rid3 OR hm.resident_id=:rid4) AND h.status='active' LIMIT 1");
    $stmt->execute(array_fill_keys([':rid1', ':rid2', ':rid3', ':rid4'], $id));
    $householdInfo = $stmt->fetch();

    $stmt = $db->prepare("SELECT rb.*, bp.name as program_name FROM resident_benefits rb JOIN benefit_programs bp ON rb.benefit_program_id=bp.id WHERE rb.resident_id=:rid ORDER BY rb.created_at DESC");
    $stmt->execute([':rid' => $id]);
    $benefits = $stmt->fetchAll();
}
?>

<!-- ── Page Header ── -->
<div class="page-head">
  <div>
    <h1 class="page-title">
      
      <?php if ($action === 'pending'): ?>Pending Approvals
      <?php elseif ($action === 'view'): ?>Resident Profile
      <?php elseif ($action === 'add'): ?>Add Resident
      <?php elseif ($action === 'edit'): ?>Edit Resident
      <?php else: ?>Residents
      <?php endif; ?>
    </h1>
    <nav aria-label="breadcrumb">
      <ol class="breadcrumb mb-0">
        <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
        <li class="breadcrumb-item <?= $action === 'list' ? 'active' : '' ?>">
          <?php if ($action !== 'list'): ?><a href="<?= BASE_URL ?>admin/residents.php">Residents</a><?php else: ?>Residents<?php endif; ?>
        </li>
        <?php if ($action !== 'list'): ?>
          <li class="breadcrumb-item active"><?= ucfirst($action) ?></li>
        <?php endif; ?>
      </ol>
    </nav>
  </div>
  <?php if ($action === 'list' || $action === 'pending'): ?>
  <div class="d-flex gap-2 flex-wrap">
    <?php if ($action === 'pending'): ?>
      <a href="<?= BASE_URL ?>admin/residents.php" class="btn btn-outline-secondary btn-sm">
        <i class="fas fa-list me-1"></i>All Residents
      </a>
    <?php else: ?>
      <a href="<?= BASE_URL ?>admin/residents.php?action=pending" class="btn btn-warning btn-sm">
        <i class="fas fa-clock me-1"></i>Pending
        <?php $pc = (int)$db->query("SELECT COUNT(*) FROM residents WHERE status='pending'")->fetchColumn();
        if ($pc > 0): ?><span class="badge bg-dark ms-1"><?= $pc ?></span><?php endif; ?>
      </a>
      <?php if (can('verifications.manage')): ?>
        <a href="<?= BASE_URL ?>admin/verifications.php" class="btn btn-outline-primary btn-sm">
          <i class="fas fa-user-check me-1"></i>Account Verifications
          <?php $vc = (int)$db->query("SELECT COUNT(*) FROM resident_account_verifications WHERE status='pending'")->fetchColumn();
          if ($vc > 0): ?><span class="badge bg-danger ms-1"><?= $vc ?></span><?php endif; ?>
        </a>
      <?php endif; ?>
    <?php endif; ?>
    <a href="<?= BASE_URL ?>admin/residents.php?action=add" class="btn btn-primary btn-sm">
      <i class="fas fa-plus me-1"></i>Add Resident
    </a>
    <?php if (can('residents.manage')): ?>
    <a href="<?= BASE_URL ?>admin/residents-import.php" class="btn btn-outline-primary btn-sm">
      <i class="fas fa-file-import me-1"></i>Import
    </a>
    <?php endif; ?>
    <?php if (can('residents.export')): ?>
    <a href="?<?= htmlspecialchars(http_build_query(['export' => 'csv', 'page' => null] + $_GET)) ?>" class="btn btn-outline-success btn-sm" data-no-spa download>
      <i class="fas fa-file-csv me-1"></i>Export
    </a>
    <?php endif; ?>
    <button onclick="printPage()" class="btn btn-outline-secondary btn-sm no-print">
      <i class="fas fa-print me-1"></i>Print
    </button>
  </div>
  <?php elseif ($action === 'view' && $resident): ?>
  <div class="d-flex gap-2">
    <a href="<?= BASE_URL ?>admin/residents.php?action=edit&id=<?= $resident['id'] ?>" class="btn btn-primary btn-sm">
      <i class="fas fa-edit me-1"></i>Edit
    </a>
    <a href="<?= BASE_URL ?>admin/residents.php" class="btn btn-outline-secondary btn-sm">
      <i class="fas fa-arrow-left me-1"></i>Back
    </a>
  </div>
  <?php elseif (in_array($action, ['add','edit'])): ?>
  <a href="<?= BASE_URL ?>admin/residents.php" class="btn btn-outline-secondary btn-sm">
    <i class="fas fa-arrow-left me-1"></i>Back to List
  </a>
  <?php endif; ?>
</div>

<?php if ($action === 'list' || $action === 'pending'): ?>
<!-- ── Filters ── -->
<?php if ($action === 'list'): ?>
<?php if ($filterRegistered === 'this-month'): ?>
<div class="alert alert-info d-flex align-items-center gap-2 mb-3 py-2">
  <i class="fas fa-calendar-day"></i>
  <span>Showing residents registered <strong>this month</strong> (<?= date('F Y') ?>).
    <a href="<?= BASE_URL ?>admin/residents.php" class="alert-link ms-2">View all residents</a>
  </span>
</div>
<?php endif; ?>
<div class="card mb-3">
  <div class="card-body py-2">
    <form method="GET" class="row g-2 align-items-end">
      <input type="hidden" name="action" value="list">
      <?php if ($filterRegistered): ?><input type="hidden" name="registered" value="<?= htmlspecialchars($filterRegistered) ?>"><?php endif; ?>
      <div class="col-auto">
        <input type="text" name="search" class="form-control form-control-sm" placeholder="Name or Resident No." value="<?= htmlspecialchars($filterSearch) ?>">
      </div>
      <div class="col-auto">
        <input type="text" name="hh" class="form-control form-control-sm" placeholder="HH No. (e.g. HH-001)" value="<?= htmlspecialchars($filterHh) ?>" style="width:140px;">
      </div>
      <div class="col-auto">
        <select name="role" class="form-select form-select-sm">
          <option value="all" <?= $filterRole==='all' ? 'selected' : '' ?>>All Roles</option>
          <option value="Head" <?= $filterRole==='Head' ? 'selected' : '' ?>>Head of Household</option>
          <option value="Father" <?= $filterRole==='Father' ? 'selected' : '' ?>>Father</option>
          <option value="Mother" <?= $filterRole==='Mother' ? 'selected' : '' ?>>Mother</option>
          <option value="Child" <?= $filterRole==='Child' ? 'selected' : '' ?>>Child</option>
          <option value="Son" <?= $filterRole==='Son' ? 'selected' : '' ?>>Son</option>
          <option value="Daughter" <?= $filterRole==='Daughter' ? 'selected' : '' ?>>Daughter</option>
          <option value="None" <?= $filterRole==='None' ? 'selected' : '' ?>>No Household</option>
        </select>
      </div>
      <div class="col-auto">
        <select name="purok" class="form-select form-select-sm">
          <option value="0">All Puroks</option>
          <?php foreach ($puroks as $p): ?>
            <option value="<?= $p['id'] ?>" <?= $filterPurok==$p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-auto">
        <select name="status" class="form-select form-select-sm">
          <option value="all" <?= $filterStatus==='all' ? 'selected' : '' ?>>All Status</option>
          <option value="active" <?= $filterStatus==='active' ? 'selected' : '' ?>>Active</option>
          <option value="pending" <?= $filterStatus==='pending' ? 'selected' : '' ?>>Pending</option>
          <option value="inactive" <?= $filterStatus==='inactive' ? 'selected' : '' ?>>Inactive</option>
        </select>
      </div>
      <div class="col-auto">
        <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter me-1"></i>Filter</button>
        <a href="<?= BASE_URL ?>admin/residents.php" class="btn btn-outline-secondary btn-sm ms-1">Reset</a>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<!-- ── Table ── -->
<div class="card">
  <div class="card-body p-0">
    <div class="table-responsive">
      <table id="residentsTable" class="table table-hover datatable mb-0 align-middle" data-server-paged>
        <thead class="table-light">
          <tr>
            <th>Resident No.</th>
            <th>Full Name</th>
            <th>Household No.</th>
            <th>Family Role</th>
            <th>Purok</th>
            <th>Gender</th>
            <th>Age</th>
            <th>Status</th>
            <th>Registered</th>
            <th class="no-print">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($residents as $i => $r): ?>
          <tr>
            <td><code><?= htmlspecialchars($r['resident_no']) ?></code></td>
            <td class="fw-semibold">
              <?php if (!empty($r['profile_photo'])): ?>
                <img src="<?= UPLOAD_URL ?>profiles/<?= htmlspecialchars($r['profile_photo']) ?>"
                     class="avatar avatar-sm me-2" alt="" loading="lazy" decoding="async">
              <?php endif; ?>
              <?= htmlspecialchars($r['first_name'] . ' ' . ($r['middle_name'] ? $r['middle_name'][0].'. ' : '') . $r['last_name'] . ($r['suffix'] ? ' '.$r['suffix'] : '')) ?>
              <?php if ($action === 'pending'): ?>
                <?php if (!empty($r['id_file'])): ?>
                  <span class="status-chip is-ok ms-1" title="<?= htmlspecialchars($r['id_type'] ?? '') ?>"><i class="fas fa-id-card" aria-hidden="true"></i>ID attached</span>
                <?php else: ?>
                  <span class="status-chip is-warn ms-1"><i class="fas fa-circle-exclamation" aria-hidden="true"></i>No ID</span>
                <?php endif; ?>
              <?php endif; ?>
            </td>
            <td>
              <?php if (!empty($r['household_no'])): ?>
                <a href="<?= BASE_URL ?>admin/households.php?action=view&id=<?= $r['household_id'] ?>" 
                   class="badge bg-primary-subtle text-primary border border-primary-subtle font-monospace text-decoration-none" title="View Household details">
                  <i class="fas fa-house-chimney me-1"></i><?= htmlspecialchars($r['household_no']) ?>
                </a>
              <?php else: ?>
                <span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle">Unassigned</span>
              <?php endif; ?>
            </td>
            <td>
              <?php if (!empty($r['family_role'])): ?>
                <span class="badge <?= $r['family_role'] === 'Head' ? 'bg-warning-subtle text-warning-emphasis border border-warning-subtle' : 'bg-light text-dark border' ?>">
                  <?= $r['family_role'] === 'Head' ? '<i class="fas fa-crown me-1"></i>' : '' ?><?= htmlspecialchars($r['family_role']) ?>
                </span>
              <?php else: ?>
                <span class="text-muted small"> - </span>
              <?php endif; ?>
            </td>
            <td class="text-nowrap"><?= htmlspecialchars($r['purok_name'] ?? 'N/A') ?></td>
            <td class="text-nowrap"><?= htmlspecialchars($r['gender']) ?></td>
            <td class="tabular"><?= getAge($r['date_of_birth']) ?></td>
            <td><span class="badge badge-status-<?= $r['status'] ?>"><?= ucfirst($r['status']) ?></span></td>
            <td class="text-nowrap"><?= formatDate($r['created_at']) ?></td>
            <td class="no-print"><div class="row-actions">
              <a href="<?= BASE_URL ?>admin/residents.php?action=view&id=<?= $r['id'] ?>" class="btn btn-info btn-icon" title="View"><i class="fas fa-eye"></i></a>
              <a href="<?= BASE_URL ?>admin/residents.php?action=edit&id=<?= $r['id'] ?>" class="btn btn-warning btn-icon" title="Edit"><i class="fas fa-edit"></i></a>
              <?php if ($action === 'pending'): ?>
                <a href="<?= BASE_URL ?>admin/residents.php?action=approve&id=<?= $r['id'] ?>&csrf=<?= generateCsrfToken() ?>"
                   class="btn btn-success btn-icon" data-confirm="Approve this registration?" title="Approve"><i class="fas fa-check"></i></a>
                <a href="<?= BASE_URL ?>admin/residents.php?action=reject&id=<?= $r['id'] ?>&csrf=<?= generateCsrfToken() ?>"
                   class="btn btn-danger btn-icon" data-confirm="Reject this registration?" title="Reject"><i class="fas fa-times"></i></a>
              <?php else: ?>
                <a href="<?= BASE_URL ?>admin/residents.php?action=delete&id=<?= $r['id'] ?>&csrf=<?= generateCsrfToken() ?>"
                   class="btn btn-danger btn-icon" data-confirm-delete="<?= htmlspecialchars($r['first_name'] . ' ' . $r['last_name']) ?>" title="Delete"><i class="fas fa-trash"></i></a>
              <?php endif; ?>
            </div></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?= listFooter($totalRows, $pageNo) ?>
  </div>
</div>

<?php elseif ($action === 'view' && $resident): ?>
<!-- ── View Profile ── -->
<div class="row g-4">
  <div class="col-lg-4">
    <div class="card text-center">
      <div class="card-body p-4">
        <?php if (!empty($resident['profile_photo']) && file_exists(UPLOAD_PATH . 'profiles/' . $resident['profile_photo'])): ?>
          <img src="<?= UPLOAD_URL ?>profiles/<?= htmlspecialchars($resident['profile_photo']) ?>"
               class="avatar-xl mb-3" alt="">
        <?php else: ?>
          <div class="avatar-xl avatar-text bg-primary-subtle text-primary mx-auto mb-3" style="width:96px;height:96px;font-size:2.5rem;">
            <?= strtoupper(mb_substr($resident['first_name'],0,1) . mb_substr($resident['last_name'],0,1)) ?>
          </div>
        <?php endif; ?>
        <h5 class="fw-bold mb-1"><?= htmlspecialchars($resident['first_name'] . ' ' . $resident['last_name']) ?></h5>
        <code class="small text-muted"><?= htmlspecialchars($resident['resident_no']) ?></code>
        <div class="mt-2">
          <span class="badge badge-status-<?= $resident['status'] ?> px-3"><?= ucfirst($resident['status']) ?></span>
        </div>
        <hr>
        <div class="text-start small">
          <?php if ($resident['is_pwd']): ?><div class="badge bg-info-subtle text-info mb-1 w-100"><i class="fas fa-wheelchair me-1"></i>PWD</div><?php endif; ?>
          <?php if ($resident['is_senior']): ?><div class="badge bg-warning-subtle text-warning mb-1 w-100"><i class="fas fa-user-clock me-1"></i>Senior Citizen</div><?php endif; ?>
          <?php if ($resident['is_4ps']): ?><div class="badge bg-success-subtle text-success mb-1 w-100"><i class="fas fa-hands-helping me-1"></i>4Ps Beneficiary</div><?php endif; ?>
          <?php if (!empty($resident['is_solo_parent'])): ?><div class="badge bg-primary-subtle text-primary mb-1 w-100"><i class="fas fa-person-breastfeeding me-1"></i>Solo Parent</div><?php endif; ?>
        </div>
        <?php if (can('passes.print') && $resident['status'] === 'active'): ?>
        <a href="<?= BASE_URL ?>admin/resident-pass.php?id=<?= $resident['id'] ?>" target="_blank" onclick="openPassPopup(this.href); return false;" class="btn btn-outline-secondary btn-sm w-100 mt-2"><i class="fas fa-qrcode me-1"></i>Print QR Citizen Pass</a>
        <?php endif; ?>

        <?php /* My Family: minors are managed automatically; adults need consent recorded here */
          $famAge = !empty($resident['date_of_birth']) ? (new DateTime($resident['date_of_birth']))->diff(new DateTime('today'))->y : null; ?>
        <?php if ($resident['status'] === 'active'): ?>
        <div class="mt-3 p-2 bg-light rounded text-start small border">
          <div class="fw-bold mb-1"><i class="fas fa-people-roof me-1"></i>My Family access</div>
          <?php if ($famAge !== null && $famAge < 18 && empty($resident['family_managed'])): ?>
            <div class="text-muted">Under 18: their household head or parent can request certificates and show their Citizen Pass from <em>My Family</em>.</div>
          <?php else: ?>
            <div class="text-muted mb-2">
              <?php if (!empty($resident['family_managed'])): ?>
                <span class="text-success fw-semibold"><i class="fas fa-circle-check me-1"></i>Consent on file</span><?= $resident['family_managed_at'] ? ' since ' . htmlspecialchars(formatDate($resident['family_managed_at'])) : '' ?>.
                Their household head or parent can act for them.
              <?php else: ?>
                Adult: only they can act for themselves. Record consent (e.g. a signed form from an elderly resident) to let their household head or parent help them.
              <?php endif; ?>
            </div>
            <?php if (can('residents.manage')): ?>
            <form method="POST">
              <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
              <input type="hidden" name="form_action" value="family_consent">
              <input type="hidden" name="resident_id" value="<?= (int)$resident['id'] ?>">
              <?php if (empty($resident['family_managed'])): ?>
                <input type="hidden" name="family_managed" value="1">
                <button class="btn btn-outline-primary btn-sm w-100" data-confirm="Record that <?= htmlspecialchars($resident['first_name']) ?> consents to their household head or parent acting for them? Keep the signed consent form on file.">Record consent</button>
              <?php else: ?>
                <button class="btn btn-outline-secondary btn-sm w-100" data-confirm="Withdraw consent? Their household head or parent will no longer be able to act for them.">Withdraw consent</button>
              <?php endif; ?>
            </form>
            <?php endif; ?>
          <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($resident['user_id'])): ?>
          <?php
            $linkedUserAcc = $db->query("SELECT id, username, email, status FROM users WHERE id = " . (int)$resident['user_id'])->fetch();
          ?>
          <div class="mt-3 p-2 bg-light rounded text-start small border">
            <div class="fw-bold text-success mb-1"><i class="fas fa-link me-1"></i>Linked User Account</div>
            <div>Username: <code><?= htmlspecialchars($linkedUserAcc['username'] ?? 'N/A') ?></code></div>
            <div>Status: <span class="badge bg-<?= ($linkedUserAcc['status'] ?? '') === 'active' ? 'success' : 'secondary' ?>"><?= ucfirst($linkedUserAcc['status'] ?? 'unknown') ?></span></div>
            <?php if (can('users.manage')): ?>
              <div class="mt-1"><a href="<?= BASE_URL ?>admin/users.php?action=view&id=<?= (int)$resident['user_id'] ?>" class="small">View user account &rarr;</a></div>
            <?php endif; ?>
          </div>
        <?php else: ?>
          <div class="mt-3 p-2 bg-light rounded text-start small border text-muted">
            <i class="fas fa-unlink me-1"></i>No online account linked yet
          </div>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($householdInfo): ?>
    <div class="card mt-3 shadow-sm border-0">
      <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
        <span class="fw-bold"><i class="fas fa-house-chimney me-2 text-primary"></i>Household</span>
        <a href="<?= BASE_URL ?>admin/households.php?action=view&id=<?= $householdInfo['id'] ?>" class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:0.75rem;">
          View Household &rarr;
        </a>
      </div>
      <div class="card-body small">
        <div class="font-monospace fs-6 fw-bold text-primary mb-1"><?= htmlspecialchars($householdInfo['household_no']) ?></div>
        <div>Role: <strong><?= htmlspecialchars($householdInfo['member_role'] ?: 'Member') ?></strong></div>
        <div>Address: <?= htmlspecialchars($householdInfo['address']) ?></div>
        <div class="text-muted">Purok: <?= htmlspecialchars($householdInfo['purok_name'] ?? 'Mahayahay') ?></div>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <div class="col-lg-8">
    <!-- Proof of Identity -->
    <?php $canSeeId = can('residents.manage'); $isPending = $resident['status'] === 'pending'; ?>
    <div class="card mb-3<?= $isPending ? ' id-review' : '' ?>" id="proof-of-identity">
      <div class="card-header d-flex align-items-center justify-content-between gap-2 flex-wrap">
        <span><i class="fas fa-id-card me-2 text-primary"></i>Proof of Identity</span>
        <?php if (!empty($resident['id_file'])): ?>
          <span class="status-chip is-ok"><i class="fas fa-check" aria-hidden="true"></i>Valid ID uploaded</span>
        <?php else: ?>
          <span class="status-chip is-warn"><i class="fas fa-circle-exclamation" aria-hidden="true"></i>No ID on file</span>
        <?php endif; ?>
      </div>
      <div class="card-body">
        <?php if (!empty($resident['id_file'])): ?>
          <div class="row g-3 small mb-3">
            <div class="col-sm-5"><div class="text-muted">Type of ID</div><div class="fw-semibold"><?= htmlspecialchars($resident['id_type'] ?? 'Not stated') ?></div></div>
            <div class="col-sm-4"><div class="text-muted">ID number</div><div class="fw-semibold"><?= htmlspecialchars($resident['id_number'] ?: 'Not given') ?></div></div>
            <div class="col-sm-3"><div class="text-muted">Uploaded</div><div class="fw-semibold"><?= $resident['id_uploaded_at'] ? formatDate($resident['id_uploaded_at']) : 'N/A' ?></div></div>
          </div>
          <?php if ($canSeeId): ?>
            <div class="id-files">
              <?php foreach (['front' => $resident['id_file'], 'back' => $resident['id_file_back']] as $side => $file): if (!$file) continue;
                $url = BASE_URL . 'admin/resident-id.php?id=' . (int)$resident['id'] . '&side=' . $side;
                $isPdf = str_ends_with($file, '.pdf'); ?>
              <figure class="id-file">
                <a href="<?= $url ?>" target="_blank" rel="noopener" title="Open the <?= $side ?> of the ID in a new tab">
                  <?php if ($isPdf): ?>
                    <span class="id-file-pdf"><i class="fas fa-file-pdf" aria-hidden="true"></i>PDF scan</span>
                  <?php else: ?>
                    <img src="<?= $url ?>" alt="<?= ucfirst($side) ?> of the uploaded ID" loading="lazy">
                  <?php endif; ?>
                </a>
                <figcaption><?= ucfirst($side) ?> &middot; <a href="<?= $url ?>" target="_blank" rel="noopener">Open full size</a></figcaption>
              </figure>
              <?php endforeach; ?>
            </div>
            <p class="text-muted small mt-2 mb-0"><i class="fas fa-shield-halved me-1" aria-hidden="true"></i>Personal data under RA 10173. Each time the ID is opened, it is recorded in the audit log.</p>
          <?php else: ?>
            <p class="text-muted small mb-0">The ID image is visible only to staff who approve registrations.</p>
          <?php endif; ?>
        <?php else: ?>
          <p class="text-muted small mb-0">No valid ID was uploaded with this record<?= $isPending ? '. Ask the applicant to bring one to the barangay hall before approving.' : ' (it may have been registered in person or before IDs were required).' ?></p>
        <?php endif; ?>

        <?php if ($isPending && $canSeeId): ?>
          <hr>
          <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="small text-muted me-auto">Check that the name, birth date and photo on the ID match this registration.</span>
            <a href="<?= BASE_URL ?>admin/residents.php?action=reject&id=<?= (int)$resident['id'] ?>&csrf=<?= generateCsrfToken() ?>"
               class="btn btn-outline-danger btn-sm" data-confirm="Reject the registration of <?= htmlspecialchars($resident['first_name'] . ' ' . $resident['last_name']) ?>?"><i class="fas fa-times" aria-hidden="true"></i>Reject</a>
            <a href="<?= BASE_URL ?>admin/residents.php?action=approve&id=<?= (int)$resident['id'] ?>&csrf=<?= generateCsrfToken() ?>"
               class="btn btn-success btn-sm" data-confirm="Approve the registration of <?= htmlspecialchars($resident['first_name'] . ' ' . $resident['last_name']) ?>? Make sure the ID matches."><i class="fas fa-check" aria-hidden="true"></i>Approve</a>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <!-- Personal Details -->
    <div class="card mb-3">
      <div class="card-header"><i class="fas fa-user me-2 text-primary"></i>Personal Information</div>
      <div class="card-body">
        <div class="row g-3 small">
          <?php $details = [
            'Date of Birth' => formatDate($resident['date_of_birth']) . ' (' . getAge($resident['date_of_birth']) . ' yrs)',
            'Place of Birth' => $resident['place_of_birth'],
            'Gender'        => $resident['gender'],
            'Civil Status'  => $resident['civil_status'],
            'Nationality'   => $resident['nationality'],
            'Religion'      => $resident['religion'],
          ]; foreach ($details as $label => $value): ?>
          <div class="col-sm-4">
            <div class="text-muted"><?= $label ?></div>
            <div class="fw-semibold"><?= htmlspecialchars($value ?? 'N/A') ?></div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <!-- Contact -->
    <div class="card mb-3">
      <div class="card-header"><i class="fas fa-address-book me-2 text-primary"></i>Contact & Address</div>
      <div class="card-body">
        <div class="row g-3 small">
          <?php $contact = [
            'Contact Number' => maskSensitive($resident['contact_number']),
            'Email'          => maskSensitive($resident['email']),
            'Address'        => $resident['address'],
            'Purok'          => $resident['purok_name'],
          ]; foreach ($contact as $label => $value): ?>
          <div class="col-sm-6">
            <div class="text-muted"><?= $label ?></div>
            <div class="fw-semibold"><?= htmlspecialchars($value ?? 'N/A') ?></div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <!-- Socioeconomic -->
    <div class="card mb-3">
      <div class="card-header"><i class="fas fa-briefcase me-2 text-primary"></i>Socioeconomic</div>
      <div class="card-body">
        <div class="row g-3 small">
          <?php $socio = [
            'Employment Status' => $resident['employment_status'],
            'Occupation'        => $resident['occupation'],
            'Monthly Income'    => can('residents.sensitive') ? formatCurrency($resident['monthly_income'] ?? 0) : 'Restricted',
            'Education'         => $resident['educational_attainment'],
            'Voter Status'      => $resident['voter_status'],
          ]; foreach ($socio as $label => $value): ?>
          <div class="col-sm-4">
            <div class="text-muted"><?= $label ?></div>
            <div class="fw-semibold"><?= htmlspecialchars($value ?? 'N/A') ?></div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <!-- Benefits -->
    <?php if (!empty($benefits)): ?>
    <div class="card">
      <div class="card-header"><i class="fas fa-hand-holding-heart me-2 text-primary"></i>Benefits</div>
      <div class="card-body p-0">
        <table class="table table-sm mb-0">
          <thead><tr><th>Program</th><th>Status</th><th>Amount</th><th>Dates</th></tr></thead>
          <tbody>
            <?php foreach ($benefits as $b): ?>
            <tr>
              <td><?= htmlspecialchars($b['program_name']) ?></td>
              <td><span class="badge bg-secondary"><?= ucfirst($b['status']) ?></span></td>
              <td><?= formatCurrency($b['amount_received'] ?? 0) ?></td>
              <td><small><?= formatDate($b['start_date']) ?> - <?= formatDate($b['end_date']) ?></small></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>

<?php elseif (in_array($action, ['add','edit'])): ?>
<!-- ── Add / Edit Form ── -->
<div class="card">
  <div class="card-header"><i class="fas fa-<?= $action === 'add' ? 'plus' : 'edit' ?> me-2 text-primary"></i><?= ucfirst($action) ?> Resident</div>
  <div class="card-body">
    <form method="POST" enctype="multipart/form-data" data-loading>
      <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
      <input type="hidden" name="form_action" value="<?= $action ?>">
      <?php if ($action === 'edit'): ?><input type="hidden" name="resident_id" value="<?= $id ?>"><?php endif; ?>

      <div class="row g-3">
        <!-- Photo -->
        <div class="col-12">
          <label class="form-label">Profile Photo</label>
          <div class="d-flex align-items-center gap-3">
            <img id="photoPreview"
                 src="<?= ($action === 'edit' && !empty($resident['profile_photo'])) ? UPLOAD_URL . 'profiles/' . htmlspecialchars($resident['profile_photo']) : BASE_URL . 'assets/img/avatar-placeholder.svg' ?>"
                 class="avatar-xl" alt="" onerror="this.style.display='none'">
            <input type="file" name="profile_photo" class="form-control" accept="image/*" data-preview="photoPreview" style="max-width:300px;">
          </div>
        </div>
        <!-- Name fields -->
        <div class="col-md-3"><label class="form-label">First Name *</label>
          <input type="text" name="first_name" class="form-control" value="<?= htmlspecialchars($resident['first_name'] ?? '') ?>" required></div>
        <div class="col-md-3"><label class="form-label">Middle Name</label>
          <input type="text" name="middle_name" class="form-control" value="<?= htmlspecialchars($resident['middle_name'] ?? '') ?>"></div>
        <div class="col-md-3"><label class="form-label">Last Name *</label>
          <input type="text" name="last_name" class="form-control" value="<?= htmlspecialchars($resident['last_name'] ?? '') ?>" required></div>
        <div class="col-md-3"><label class="form-label">Suffix</label>
          <select name="suffix" class="form-select">
            <option value="">None</option>
            <?php foreach (['Jr.','Sr.','II','III','IV','V'] as $s): ?>
              <option value="<?= $s ?>" <?= ($resident['suffix'] ?? '') === $s ? 'selected' : '' ?>><?= $s ?></option>
            <?php endforeach; ?>
          </select></div>
        <!-- Birth & demographics -->
        <div class="col-md-3"><label class="form-label">Date of Birth</label>
          <input type="date" name="date_of_birth" class="form-control" value="<?= htmlspecialchars($resident['date_of_birth'] ?? '') ?>" max="<?= date('Y-m-d') ?>"></div>
        <div class="col-md-3"><label class="form-label">Place of Birth</label>
          <input type="text" name="place_of_birth" class="form-control" value="<?= htmlspecialchars($resident['place_of_birth'] ?? '') ?>"></div>
        <div class="col-md-3"><label class="form-label">Gender *</label>
          <select name="gender" class="form-select" required>
            <?php foreach (['Male','Female','Other'] as $g): ?>
              <option value="<?= $g ?>" <?= ($resident['gender'] ?? '') === $g ? 'selected' : '' ?>><?= $g ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="col-md-3"><label class="form-label">Civil Status *</label>
          <select name="civil_status" class="form-select" required>
            <?php foreach (['Single','Married','Widowed','Separated','Divorced'] as $cs): ?>
              <option value="<?= $cs ?>" <?= ($resident['civil_status'] ?? '') === $cs ? 'selected' : '' ?>><?= $cs ?></option>
            <?php endforeach; ?>
          </select></div>
        <!-- Contact -->
        <div class="col-md-3"><label class="form-label">Nationality</label>
          <input type="text" name="nationality" class="form-control" value="<?= htmlspecialchars($resident['nationality'] ?? 'Filipino') ?>"></div>
        <div class="col-md-3"><label class="form-label">Religion</label>
          <input type="text" name="religion" class="form-control" value="<?= htmlspecialchars($resident['religion'] ?? '') ?>"></div>
        <div class="col-md-3"><label class="form-label">Contact Number</label>
          <input type="tel" name="contact_number" class="form-control" value="<?= htmlspecialchars($resident['contact_number'] ?? '') ?>"></div>
        <div class="col-md-3"><label class="form-label">Email</label>
          <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($resident['email'] ?? '') ?>"></div>
        <!-- Address -->
        <div class="col-md-8"><label class="form-label">Address *</label>
          <input type="text" name="address" class="form-control" value="<?= htmlspecialchars($resident['address'] ?? '') ?>" required></div>
        <div class="col-md-4"><label class="form-label">Purok</label>
          <select name="purok_id" class="form-select">
            <option value="">Select Purok</option>
            <?php foreach ($puroks as $p): ?>
              <option value="<?= $p['id'] ?>" <?= ($resident['purok_id'] ?? 0) == $p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?></option>
            <?php endforeach; ?>
          </select></div>
        <!-- Socioeconomic -->
        <div class="col-md-3"><label class="form-label">Employment Status</label>
          <select name="employment_status" class="form-select">
            <option value="">Select</option>
            <?php foreach (['Employed','Self-employed','Unemployed','Student','Retired'] as $es): ?>
              <option value="<?= $es ?>" <?= ($resident['employment_status'] ?? '') === $es ? 'selected' : '' ?>><?= $es ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="col-md-3"><label class="form-label">Occupation</label>
          <input type="text" name="occupation" class="form-control" value="<?= htmlspecialchars($resident['occupation'] ?? '') ?>"></div>
        <div class="col-md-3"><label class="form-label">Monthly Income (PHP)</label>
          <input type="number" name="monthly_income" class="form-control" value="<?= htmlspecialchars($resident['monthly_income'] ?? '0') ?>" min="0" step="0.01"></div>
        <div class="col-md-3"><label class="form-label">Educational Attainment</label>
          <select name="educational_attainment" class="form-select">
            <option value="">Select</option>
            <?php foreach (['No Formal Education','Elementary Level','Elementary Graduate','High School Level','High School Graduate','Vocational','College Level','College Graduate','Post Graduate'] as $ea): ?>
              <option value="<?= $ea ?>" <?= ($resident['educational_attainment'] ?? '') === $ea ? 'selected' : '' ?>><?= $ea ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="col-md-3"><label class="form-label">Voter Status</label>
          <select name="voter_status" class="form-select">
            <option value="Not Registered" <?= ($resident['voter_status'] ?? '') === 'Not Registered' ? 'selected' : '' ?>>Not Registered</option>
            <option value="Registered" <?= ($resident['voter_status'] ?? '') === 'Registered' ? 'selected' : '' ?>>Registered</option>
          </select></div>
        <div class="col-md-3"><label class="form-label">Status</label>
          <select name="status" class="form-select">
            <option value="active" <?= ($resident['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>Active</option>
            <option value="pending" <?= ($resident['status'] ?? '') === 'pending' ? 'selected' : '' ?>>Pending</option>
            <option value="inactive" <?= ($resident['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>Inactive</option>
          </select></div>
        <!-- Checkboxes -->
        <div class="col-12">
          <div class="row g-3">
            <div class="col-auto">
              <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" name="is_pwd" id="is_pwd" <?= !empty($resident['is_pwd']) ? 'checked' : '' ?>>
                <label class="form-check-label" for="is_pwd">PWD</label>
              </div>
            </div>
            <div class="col-auto">
              <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" name="is_senior" id="is_senior" <?= !empty($resident['is_senior']) ? 'checked' : '' ?>>
                <label class="form-check-label" for="is_senior">Senior Citizen</label>
              </div>
            </div>
            <div class="col-auto">
              <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" name="is_4ps" id="is_4ps" <?= !empty($resident['is_4ps']) ? 'checked' : '' ?>>
                <label class="form-check-label" for="is_4ps">4Ps Beneficiary</label>
              </div>
            </div>
            <div class="col-auto">
              <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" name="is_solo_parent" id="is_solo_parent" <?= !empty($resident['is_solo_parent']) ? 'checked' : '' ?>>
                <label class="form-check-label" for="is_solo_parent">Solo Parent</label>
              </div>
            </div>
          </div>
        </div>
        <div class="col-12 pt-2">
          <button type="submit" class="btn btn-primary">
            <i class="fas fa-save me-2"></i><?= $action === 'add' ? 'Add Resident' : 'Save Changes' ?>
          </button>
          <a href="<?= BASE_URL ?>admin/residents.php" class="btn btn-outline-secondary ms-2">Cancel</a>
        </div>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<script>
function openPassPopup(url) {
  const w = 780, h = 620;
  const left = (screen.width - w) / 2;
  const top = (screen.height - h) / 2;
  window.open(url, 'PrintPassPopup', 'width=' + w + ',height=' + h + ',top=' + top + ',left=' + left + ',scrollbars=yes,resizable=yes');
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
