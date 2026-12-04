<?php
/**
 * DocuNest - Household Management
 * Comprehensive Household & QR Invitation Management
 */
$page_title = 'Households';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/household-qr.php';

$db     = getDB();
$action = $_GET['action'] ?? 'list';
$id     = (int)($_GET['id'] ?? 0);
$csrf   = $_GET['csrf'] ?? '';

// ── Picker search: resident / household dropdowns load matches as you type ──
if ($action === 'lookup') {
    $q = '%' . trim($_GET['q'] ?? '') . '%';
    if (($_GET['type'] ?? '') === 'household') {
        $st = $db->prepare("SELECT id, household_no AS label FROM households WHERE status='active' AND household_no LIKE ? AND id <> ? ORDER BY household_no LIMIT 20");
        $st->execute([$q, $id]);
    } else {
        $st = $db->prepare("SELECT id, CONCAT('[', resident_no, '] ', first_name, ' ', last_name) AS label FROM residents
                            WHERE status='active' AND (CONCAT(first_name, ' ', last_name) LIKE ? OR last_name LIKE ? OR resident_no LIKE ?)
                            ORDER BY last_name, first_name LIMIT 20");
        $st->execute([$q, $q, $q]);
    }
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    echo json_encode($st->fetchAll());
    exit;
}

// ── Quick delete ──────────────────────────────────────────
if ($action === 'delete' && $id && verifyCsrfToken($csrf)) {
    try {
        $db->prepare("UPDATE households SET status='inactive' WHERE id=:id")->execute([':id' => $id]);
        logAudit('DELETE', 'Households', 'Soft-deleted household ID: ' . $id, $id);
        setFlash('success', 'Household deactivated.');
    } catch (Exception $e) { setFlash('error', 'Failed to delete.'); }
    redirect(BASE_URL . 'admin/households.php');
}

// ── QR Actions: Regenerate / Revoke ───────────────────────
if ($action === 'regenerate_qr' && $id && verifyCsrfToken($csrf)) {
    generateHouseholdInvitationToken($id, (int)$currentUser['id']);
    logAudit('UPDATE', 'Households', 'Regenerated QR invitation for household ID: ' . $id, $id);
    setFlash('success', 'Household QR invitation regenerated successfully.');
    redirect(BASE_URL . 'admin/households.php?action=view&id=' . $id);
}

if ($action === 'revoke_qr' && $id && verifyCsrfToken($csrf)) {
    revokeHouseholdInvitation($id, (int)$currentUser['id']);
    logAudit('UPDATE', 'Households', 'Revoked QR invitation for household ID: ' . $id, $id);
    setFlash('warning', 'Household QR invitation revoked.');
    redirect(BASE_URL . 'admin/households.php?action=view&id=' . $id);
}

// ── Remove member ─────────────────────────────────────────
if ($action === 'remove_member' && $id && verifyCsrfToken($csrf)) {
    $memberId = (int)($_GET['member'] ?? 0);
    $hhId     = (int)($_GET['hh'] ?? 0);
    if ($memberId && $hhId) {
        $db->prepare("DELETE FROM household_members WHERE household_id=:hh AND resident_id=:m")->execute([':hh'=>$hhId,':m'=>$memberId]);
        // Recalculate total income
        $db->prepare("UPDATE households h SET total_income = (SELECT COALESCE(SUM(r.monthly_income),0) FROM household_members hm JOIN residents r ON hm.resident_id=r.id WHERE hm.household_id=h.id) WHERE h.id=:id")
           ->execute([':id'=>$hhId]);
        logAudit('UPDATE','Households','Removed member ID '.$memberId.' from household '.$hhId, $hhId);
        setFlash('success','Member removed from household.');
    }
    redirect(BASE_URL . 'admin/households.php?action=view&id=' . $hhId);
}

// ── POST handler ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('error', 'Security token invalid.');
        redirect(BASE_URL . 'admin/households.php');
    }

    $postAction = $_POST['form_action'] ?? 'add';
    $postId     = (int)($_POST['household_id'] ?? 0);

    // 1. Add member to household
    if ($postAction === 'add_member') {
        $hhId       = (int)($_POST['household_id'] ?? 0);
        $resId      = (int)($_POST['resident_id'] ?? 0);
        $rel        = sanitize($_POST['relationship'] ?? 'Member');

        // Check if resident already belongs to another household
        $existing = getResidentHousehold($resId);
        if ($existing && (int)$existing['id'] !== $hhId) {
            setFlash('error', "This resident already belongs to Household {$existing['household_no']}. Use the transfer feature to move them.");
            redirect(BASE_URL . 'admin/households.php?action=view&id=' . $hhId);
        }

        try {
            $db->prepare("INSERT INTO household_members (household_id, resident_id, relationship, created_at) VALUES (:hh, :res, :rel, NOW())
                          ON DUPLICATE KEY UPDATE relationship = VALUES(relationship)")
               ->execute([':hh'=>$hhId,':res'=>$resId,':rel'=>$rel]);
            // Recalculate total income
            $db->prepare("UPDATE households h SET total_income = (SELECT COALESCE(SUM(r.monthly_income),0) FROM household_members hm JOIN residents r ON hm.resident_id=r.id WHERE hm.household_id=h.id) WHERE h.id=:id")
               ->execute([':id'=>$hhId]);
            logAudit('UPDATE','Households','Added member resident ID '.$resId.' to household '.$hhId, $hhId);
            setFlash('success','Member added to household.');
        } catch (Exception $e) { setFlash('error','Failed: '.$e->getMessage()); }
        redirect(BASE_URL . 'admin/households.php?action=view&id=' . $hhId);
    }

    // 2. Transfer Household Head designation
    if ($postAction === 'transfer_head') {
        $hhId     = (int)($_POST['household_id'] ?? 0);
        $newHead  = (int)($_POST['new_head_resident_id'] ?? 0);
        $res = transferHouseholdHead($db, $hhId, $newHead, (int)$currentUser['id']);
        if ($res['success']) {
            setFlash('success', 'Household head designation updated successfully.');
        } else {
            setFlash('error', $res['error'] ?? 'Failed to update household head.');
        }
        redirect(BASE_URL . 'admin/households.php?action=view&id=' . $hhId);
    }

    // 3. Transfer resident to another household
    if ($postAction === 'transfer_member') {
        $sourceHhId = (int)($_POST['source_household_id'] ?? 0);
        $targetHhId = (int)($_POST['target_household_id'] ?? 0);
        $residentId = (int)($_POST['resident_id'] ?? 0);
        $newRole    = sanitize($_POST['new_role'] ?? 'Member');

        if ($targetHhId <= 0 || $targetHhId === $sourceHhId) {
            setFlash('error', 'Please choose a different target household.');
            redirect(BASE_URL . 'admin/households.php?action=view&id=' . $sourceHhId);
        }

        $db->beginTransaction();
        try {
            // Delete from source
            $db->prepare("DELETE FROM household_members WHERE household_id = ? AND resident_id = ?")
               ->execute([$sourceHhId, $residentId]);
            // Insert into target
            $db->prepare("INSERT INTO household_members (household_id, resident_id, relationship, created_at)
                          VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE relationship = VALUES(relationship)")
               ->execute([$targetHhId, $residentId, $newRole]);

            // Update head if resident was head of source
            $db->prepare("UPDATE households SET head_resident_id = NULL WHERE id = ? AND head_resident_id = ?")
               ->execute([$sourceHhId, $residentId]);

            // Recalculate incomes
            $db->prepare("UPDATE households h SET total_income = (SELECT COALESCE(SUM(r.monthly_income),0) FROM household_members hm JOIN residents r ON hm.resident_id=r.id WHERE hm.household_id=h.id) WHERE h.id IN (?, ?)")
               ->execute([$sourceHhId, $targetHhId]);

            logAudit('UPDATE', 'Households', "Transferred resident ID {$residentId} from Household ID {$sourceHhId} to {$targetHhId}", $targetHhId, (int)$currentUser['id']);
            $db->commit();
            setFlash('success', 'Resident transferred successfully to new household.');
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('error', 'Transfer failed: ' . $e->getMessage());
        }
        redirect(BASE_URL . 'admin/households.php?action=view&id=' . $sourceHhId);
    }

    // 4. Add / Edit household record
    $fields = [
        'address'          => sanitize($_POST['address'] ?? ''),
        'purok_id'         => (int)($_POST['purok_id'] ?? 0),
        'head_resident_id' => (int)($_POST['head_resident_id'] ?? 0),
        'house_type'       => sanitize($_POST['house_type'] ?? 'Concrete'),
        'notes'            => sanitize($_POST['notes'] ?? ''),
        'status'           => sanitize($_POST['status'] ?? 'active'),
    ];

    try {
        if ($postAction === 'add') {
            $hhNo = generateHouseholdNo();
            $stmt = $db->prepare(
                "INSERT INTO households (household_no, address, purok_id, head_resident_id, house_type, notes, status, created_by, created_at)
                 VALUES (:no, :addr, :purok, :head, :type, :notes, :status, :by, NOW())"
            );
            $stmt->execute([
                ':no'     => $hhNo,
                ':addr'   => $fields['address'],
                ':purok'  => $fields['purok_id'] ?: null,
                ':head'   => $fields['head_resident_id'] ?: null,
                ':type'   => $fields['house_type'] ?: 'Concrete',
                ':notes'  => $fields['notes'] ?: null,
                ':status' => $fields['status'],
                ':by'     => $currentUser['id'],
            ]);
            $newId = (int)$db->lastInsertId();

            // Link head resident in household_members
            if ($fields['head_resident_id']) {
                $db->prepare("INSERT IGNORE INTO household_members (household_id, resident_id, relationship, created_at) VALUES (?, ?, 'Head', NOW())")
                   ->execute([$newId, $fields['head_resident_id']]);
            }

            // Generate initial QR invitation code
            generateHouseholdInvitationToken($newId, (int)$currentUser['id']);

            logAudit('CREATE','Households','Added household: '.$hhNo, $newId);
            setFlash('success','Household added successfully with QR invitation code.');
            redirect(BASE_URL . 'admin/households.php?action=view&id=' . $newId);
        } else {
            $stmt = $db->prepare(
                "UPDATE households SET address=:addr, purok_id=:purok, head_resident_id=:head,
                 house_type=:type, notes=:notes, status=:status WHERE id=:id"
            );
            $stmt->execute([
                ':addr'   => $fields['address'],
                ':purok'  => $fields['purok_id'] ?: null,
                ':head'   => $fields['head_resident_id'] ?: null,
                ':type'   => $fields['house_type'] ?: 'Concrete',
                ':notes'  => $fields['notes'] ?: null,
                ':status' => $fields['status'],
                ':id'     => $postId,
            ]);
            logAudit('UPDATE','Households','Updated household ID: '.$postId, $postId);
            setFlash('success','Household updated.');
            redirect(BASE_URL . 'admin/households.php?action=view&id=' . $postId);
        }
    } catch (Exception $e) { 
        setFlash('error','Failed: '.$e->getMessage()); 
        redirect(BASE_URL . 'admin/households.php');
    }
}

// ── Load data for forms/views ─────────────────────────────
$puroks    = $db->query("SELECT id, name FROM puroks ORDER BY name")->fetchAll();
// Resident and household pickers search ?action=lookup as you type instead of listing every record
$lookupUrl = BASE_URL . 'admin/households.php?action=lookup&id=' . $id . '&type=';

$household = null;
$activeQr  = null;
$members   = [];
$dynamicCount = 0;

if (in_array($action, ['edit','view','members']) && $id) {
    $stmt = $db->prepare("SELECT h.*, p.name as purok_name, CONCAT(r.first_name,' ',r.last_name) as head_name 
                          FROM households h 
                          LEFT JOIN puroks p ON h.purok_id=p.id 
                          LEFT JOIN residents r ON h.head_resident_id=r.id 
                          WHERE h.id=:id");
    $stmt->execute([':id'=>$id]);
    $household = $stmt->fetch();
    if (!$household) { 
        setFlash('error','Household not found.'); 
        redirect(BASE_URL . 'admin/households.php'); 
    }
    
    $activeQr     = getHouseholdActiveInvitation($id);
    $members      = getHouseholdMembersDetailed($id);
    $dynamicCount = getHouseholdDynamicMemberCount($id);
}

// ── List view (paged on the server; search covers every household) ──
$households = [];
$totalRows = 0;
[$pageNo, $offset] = pageParams();
$filterSearch = trim($_GET['search'] ?? '');
$filterPurok  = (int)($_GET['purok'] ?? 0);
if ($action === 'list') {
    $where = []; $args = [];
    if ($filterSearch !== '') {
        $where[] = "(h.household_no LIKE ? OR h.address LIKE ? OR CONCAT(r.first_name,' ',r.last_name) LIKE ?)";
        array_push($args, ...array_fill(0, 3, '%' . $filterSearch . '%'));
    }
    if ($filterPurok > 0) { $where[] = 'h.purok_id = ?'; $args[] = $filterPurok; }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $stmt = $db->prepare("SELECT COUNT(*) FROM households h LEFT JOIN residents r ON h.head_resident_id=r.id {$whereSql}");
    $stmt->execute($args);
    $totalRows = (int)$stmt->fetchColumn();

    $listSql =
        "SELECT h.*, p.name as purok_name,
         CONCAT(r.first_name,' ',r.last_name) as head_name,
         ((SELECT COUNT(DISTINCT hm.resident_id) FROM household_members hm WHERE hm.household_id = h.id)
          + CASE 
              WHEN h.head_resident_id IS NOT NULL 
                   AND NOT EXISTS (SELECT 1 FROM household_members hm2 WHERE hm2.household_id = h.id AND hm2.resident_id = h.head_resident_id)
              THEN 1 
              ELSE 0 
            END) as member_count,
         CASE 
           WHEN h.qr_token_hash IS NULL THEN 'none'
           WHEN h.qr_token_status = 'revoked' THEN 'revoked'
           WHEN h.qr_token_expires < NOW() THEN 'expired'
           ELSE 'active'
         END as qr_status
         FROM households h
         LEFT JOIN puroks p ON h.purok_id=p.id
         LEFT JOIN residents r ON h.head_resident_id=r.id
         {$whereSql}
         ORDER BY h.created_at DESC, h.id DESC";

    if (($_GET['export'] ?? '') === 'csv') {
        logAudit('EXPORT', 'Households', 'Exported household list to CSV');
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $stmt = $db->prepare($listSql);
        $stmt->execute($args);
        streamCsv('households', ['Household No.', 'Head of Household', 'Purok', 'Address', 'House Type', 'Members', 'QR Status', 'Status'],
            $stmt, fn($h) => [$h['household_no'], $h['head_name'], $h['purok_name'], $h['address'], $h['house_type'] ?: 'Standard',
                              $h['member_count'], $h['qr_status'], $h['status']]);
    }

    $stmt = $db->prepare($listSql . ' LIMIT ' . LIST_PER_PAGE . ' OFFSET ' . $offset);
    $stmt->execute($args);
    $households = $stmt->fetchAll();
}
?>

<div class="page-head">
  <div>
    <h1 class="page-title">
      <?php if ($action === 'view'): ?>Household Details: <?= htmlspecialchars($household['household_no'] ?? '') ?>
      <?php elseif ($action === 'add'): ?>Add Household
      <?php elseif ($action === 'edit'): ?>Edit Household: <?= htmlspecialchars($household['household_no'] ?? '') ?>
      <?php else: ?>Households<?php endif; ?>
    </h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0">
      <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
      <li class="breadcrumb-item <?= $action === 'list' ? 'active' : '' ?>">
        <?php if ($action !== 'list'): ?><a href="<?= BASE_URL ?>admin/households.php">Households</a><?php else: ?>Households<?php endif; ?>
      </li>
      <?php if ($action !== 'list'): ?><li class="breadcrumb-item active"><?= ucfirst($action) ?></li><?php endif; ?>
    </ol></nav>
  </div>
  <?php if ($action === 'list'): ?>
  <div class="d-flex gap-2">
    <a href="<?= BASE_URL ?>admin/households.php?action=add" class="btn btn-primary btn-sm"><i class="fas fa-plus me-1"></i>Add Household</a>
    <a href="?<?= htmlspecialchars(http_build_query(['export' => 'csv', 'page' => null] + $_GET)) ?>" class="btn btn-outline-success btn-sm" download><i class="fas fa-file-csv me-1"></i>Export</a>
  </div>
  <?php else: ?>
  <a href="<?= BASE_URL ?>admin/households.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-arrow-left me-1"></i>Back to List</a>
  <?php endif; ?>
</div>

<?php if ($action === 'list'): ?>
<!-- ── List View ── -->
<div class="card mb-3">
  <div class="card-body py-2">
    <form method="GET" class="row g-2 align-items-end">
      <div class="col-auto">
        <input type="text" name="search" class="form-control form-control-sm" placeholder="HH No., head or address" value="<?= htmlspecialchars($filterSearch) ?>">
      </div>
      <div class="col-auto">
        <select name="purok" class="form-select form-select-sm">
          <option value="">All Puroks</option>
          <?php foreach ($puroks as $p): ?>
            <option value="<?= $p['id'] ?>" <?= $filterPurok == $p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-auto">
        <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter me-1"></i>Filter</button>
        <a href="<?= BASE_URL ?>admin/households.php" class="btn btn-outline-secondary btn-sm ms-1">Reset</a>
      </div>
    </form>
  </div>
</div>
<div class="card shadow-sm border-0">
  <div class="card-body p-0">
    <div class="table-responsive">
      <table id="hhTable" class="table table-hover datatable mb-0 align-middle" data-server-paged>
        <thead class="table-light">
          <tr>
            <th>#</th>
            <th>Household No.</th>
            <th>Head of Household</th>
            <th>Purok</th>
            <th>Address</th>
            <th>House Type</th>
            <th>Members</th>
            <th>QR Status</th>
            <th>Status</th>
            <th class="no-print text-end">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($households as $i => $h): ?>
          <tr>
            <td><?= $offset + $i + 1 ?></td>
            <td>
              <a href="<?= BASE_URL ?>admin/households.php?action=view&id=<?= $h['id'] ?>" class="fw-bold font-monospace text-primary text-decoration-none">
                <?= htmlspecialchars($h['household_no']) ?>
              </a>
            </td>
            <td>
              <?php if ($h['head_name']): ?>
                <span class="fw-semibold text-dark"><?= htmlspecialchars($h['head_name']) ?></span>
              <?php else: ?>
                <span class="text-muted fst-italic">No designated head</span>
              <?php endif; ?>
            </td>
            <td><?= htmlspecialchars($h['purok_name'] ?? 'N/A') ?></td>
            <td class="text-truncate" style="max-width:180px;" title="<?= htmlspecialchars($h['address']) ?>"><?= htmlspecialchars($h['address']) ?></td>
            <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($h['house_type'] ?: 'Standard') ?></span></td>
            <td>
              <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2 py-1">
                <i class="fas fa-users me-1"></i><?= $h['member_count'] ?>
              </span>
            </td>
            <td>
              <?php if ($h['qr_status'] === 'active'): ?>
                <span class="badge bg-success-subtle text-success border border-success-subtle"><i class="fas fa-qrcode me-1"></i>Active</span>
              <?php elseif ($h['qr_status'] === 'expired'): ?>
                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="fas fa-clock me-1"></i>Expired</span>
              <?php elseif ($h['qr_status'] === 'revoked'): ?>
                <span class="badge bg-danger-subtle text-danger border border-danger-subtle"><i class="fas fa-ban me-1"></i>Revoked</span>
              <?php else: ?>
                <span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle">None</span>
              <?php endif; ?>
            </td>
            <td><span class="badge badge-status-<?= $h['status'] ?>"><?= ucfirst($h['status']) ?></span></td>
            <td class="no-print text-end">
              <a href="<?= BASE_URL ?>admin/households.php?action=view&id=<?= $h['id'] ?>" class="btn btn-info btn-icon me-1" title="View details"><i class="fas fa-eye"></i></a>
              <a href="<?= BASE_URL ?>admin/households.php?action=edit&id=<?= $h['id'] ?>" class="btn btn-warning btn-icon me-1" title="Edit"><i class="fas fa-edit"></i></a>
              <a href="<?= BASE_URL ?>admin/households.php?action=delete&id=<?= $h['id'] ?>&csrf=<?= generateCsrfToken() ?>"
                 class="btn btn-danger btn-icon" data-confirm-delete="Household <?= htmlspecialchars($h['household_no']) ?>" title="Deactivate"><i class="fas fa-trash"></i></a>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?= listFooter($totalRows, $pageNo) ?>
  </div>
</div>

<?php elseif ($action === 'view' && $household): ?>
<!-- ── Detailed View with Members & QR Management ── -->
<div class="row g-4">
  <!-- Left Column: Household Details & QR Invitation -->
  <div class="col-xl-4">
    <!-- Basic Info Card -->
    <div class="card shadow-sm border-0 mb-4">
      <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <span class="fw-bold"><i class="fas fa-house-chimney me-2 text-primary"></i>Household Profile</span>
        <span class="badge badge-status-<?= $household['status'] ?>"><?= ucfirst($household['status']) ?></span>
      </div>
      <div class="card-body small">
        <div class="mb-3">
          <label class="text-muted d-block small">Household Number</label>
          <span class="font-monospace fs-5 fw-bold text-primary"><?= htmlspecialchars($household['household_no']) ?></span>
        </div>
        <div class="mb-2"><strong>Head of Household:</strong> <?= htmlspecialchars($household['head_name'] ?? 'Not designated') ?></div>
        <div class="mb-2"><strong>Purok:</strong> <?= htmlspecialchars($household['purok_name'] ?? 'N/A') ?></div>
        <div class="mb-2"><strong>Dwelling Address:</strong> <?= htmlspecialchars($household['address']) ?></div>
        <div class="mb-2"><strong>House Type:</strong> <?= htmlspecialchars($household['house_type'] ?? 'Concrete') ?></div>
        <div class="mb-2"><strong>Total Income:</strong> <?= formatCurrency($household['total_income'] ?? 0) ?></div>
        <div class="mb-2"><strong>Dynamic Member Count:</strong> <span class="badge bg-primary"><?= $dynamicCount ?> linked members</span></div>
        <div class="mb-2"><strong>Registered On:</strong> <?= formatDate($household['created_at']) ?></div>
        <?php if ($household['notes']): ?>
          <div class="mt-3 p-2 bg-light rounded text-muted"><strong>Notes:</strong> <?= htmlspecialchars($household['notes']) ?></div>
        <?php endif; ?>
        <div class="mt-3 pt-3 border-top d-flex gap-2">
          <a href="<?= BASE_URL ?>admin/households.php?action=edit&id=<?= $id ?>" class="btn btn-outline-primary btn-sm flex-fill">
            <i class="fas fa-edit me-1"></i>Edit Info
          </a>
          <button type="button" class="btn btn-outline-secondary btn-sm flex-fill" data-bs-toggle="modal" data-bs-target="#transferHeadModal">
            <i class="fas fa-crown me-1"></i>Change Head
          </button>
        </div>
      </div>
    </div>

    <!-- QR Invitation Management Card -->
    <div class="card shadow-sm border-0 mb-4">
      <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <span class="fw-bold"><i class="fas fa-qrcode me-2 text-success"></i>Household QR Invitation</span>
        <?php if ($activeQr): ?>
          <span class="badge bg-success-subtle text-success border border-success-subtle">Active</span>
        <?php else: ?>
          <span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle">None / Expired</span>
        <?php endif; ?>
      </div>
      <div class="card-body text-center p-3">
        <?php if ($activeQr): ?>
          <div id="adminQrContainer" class="d-inline-block p-2 bg-white rounded border shadow-sm my-2"></div>
          <div class="text-muted small mb-2">Expires: <strong><?= formatDate($activeQr['expires_at']) ?></strong></div>
          <div class="input-group input-group-sm mb-3">
            <input type="text" class="form-control font-monospace" id="adminQrUrlInput" value="<?= htmlspecialchars($activeQr['join_url']) ?>" readonly>
            <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(document.getElementById('adminQrUrlInput').value); alert('Copied!');">
              <i class="fas fa-copy"></i>
            </button>
          </div>
          <div class="d-flex flex-wrap gap-2 justify-content-center">
            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="downloadAdminQrPng()">
              <i class="fas fa-download me-1"></i>Download PNG
            </button>
            <button type="button" class="btn btn-outline-dark btn-sm" onclick="printAdminHhSheet()">
              <i class="fas fa-print me-1"></i>Print Sheet
            </button>
            <a href="<?= BASE_URL ?>admin/households.php?action=regenerate_qr&id=<?= $id ?>&csrf=<?= generateCsrfToken() ?>" 
               class="btn btn-outline-warning btn-sm" onclick="return confirm('Regenerate QR token? Previous QR codes will expire.');">
              <i class="fas fa-rotate me-1"></i>Regenerate
            </a>
            <a href="<?= BASE_URL ?>admin/households.php?action=revoke_qr&id=<?= $id ?>&csrf=<?= generateCsrfToken() ?>" 
               class="btn btn-outline-danger btn-sm" onclick="return confirm('Revoke this QR invitation?');">
              <i class="fas fa-ban me-1"></i>Revoke
            </a>
          </div>
        <?php else: ?>
          <p class="text-muted small my-3">No active QR invitation code exists for this household.</p>
          <a href="<?= BASE_URL ?>admin/households.php?action=regenerate_qr&id=<?= $id ?>&csrf=<?= generateCsrfToken() ?>" class="btn btn-primary btn-sm">
            <i class="fas fa-qrcode me-1"></i>Generate QR Invitation
          </a>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Right Column: Family Members Management -->
  <div class="col-xl-8">
    <div class="card shadow-sm border-0 mb-4">
      <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <span class="fw-bold"><i class="fas fa-users me-2 text-primary"></i>Linked Family Members (<?= $dynamicCount ?>)</span>
        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addMemberModal">
          <i class="fas fa-user-plus me-1"></i>Link Resident
        </button>
      </div>
      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table table-hover align-middle mb-0" style="font-size:0.92rem;">
            <thead class="table-light">
              <tr>
                <th class="ps-3">Resident</th>
                <th class="d-none d-sm-table-cell">Relationship</th>
                <th class="d-none d-lg-table-cell">Income</th>
                <th class="d-none d-lg-table-cell">Portal Status</th>
                <th class="text-end pe-3">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($members as $m): ?>
              <tr>
                <td class="ps-3">
                  <a href="<?= BASE_URL ?>admin/residents.php?action=view&id=<?= $m['id'] ?>" class="fw-bold text-dark text-decoration-none">
                    <?= htmlspecialchars($m['full_name']) ?>
                  </a>
                  <div class="font-monospace text-muted small"><?= htmlspecialchars($m['resident_no']) ?></div>
                  <div class="text-muted small"><?= htmlspecialchars($m['gender']) ?><?= $m['age'] !== null ? ' &middot; ' . $m['age'] . ' yrs' : '' ?></div>
                  <?php /* narrow screens: the hidden columns are shown here instead of scrolling sideways */ ?>
                  <div class="text-muted small d-sm-none"><?= $m['is_head'] ? 'Head of Family' : htmlspecialchars($m['member_role'] ?: 'Member') ?></div>
                  <div class="text-muted small d-lg-none"><?= formatCurrency($m['monthly_income'] ?? 0) ?> &middot; <?= !empty($m['linked_username']) ? 'Portal: ' . htmlspecialchars($m['linked_username']) : 'Record only' ?></div>
                </td>
                <td class="d-none d-sm-table-cell">
                  <?php if ($m['is_head']): ?>
                    <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">
                      <i class="fas fa-crown me-1"></i>Head of Family
                    </span>
                  <?php else: ?>
                    <span class="fw-semibold text-secondary"><?= htmlspecialchars($m['member_role'] ?: 'Member') ?></span>
                  <?php endif; ?>
                </td>
                <td class="text-nowrap d-none d-lg-table-cell"><?= formatCurrency($m['monthly_income'] ?? 0) ?></td>
                <td class="d-none d-lg-table-cell">
                  <?php if (!empty($m['linked_username'])): ?>
                    <span class="badge bg-success-subtle text-success border border-success-subtle"><i class="fas fa-user-check me-1"></i>Active</span>
                    <div class="text-muted small font-monospace mt-1"><?= htmlspecialchars($m['linked_username']) ?></div>
                  <?php else: ?>
                    <span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle">Record only</span>
                  <?php endif; ?>
                </td>
                <td class="text-end pe-3 text-nowrap">
                  <button type="button" class="btn btn-outline-secondary btn-icon me-1" title="Transfer to another household"
                          onclick="openTransferModal(<?= $m['id'] ?>, '<?= htmlspecialchars(addslashes($m['full_name'])) ?>', '<?= htmlspecialchars(addslashes($m['member_role'] ?: 'Member')) ?>')">
                    <i class="fas fa-right-left"></i>
                  </button>
                  <a href="<?= BASE_URL ?>admin/households.php?action=remove_member&id=<?= $household['id'] ?>&hh=<?= $household['id'] ?>&member=<?= $m['id'] ?>&csrf=<?= generateCsrfToken() ?>"
                     class="btn btn-danger btn-icon" data-confirm="Remove this resident from Household <?= htmlspecialchars($household['household_no']) ?>?" title="Remove Member"><i class="fas fa-times"></i></a>
                </td>
              </tr>
              <?php endforeach; ?>
              <?php if (empty($members)): ?>
              <tr><td colspan="5" class="text-center text-muted py-4">No members linked to this household yet.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Modal 1: Link Resident to Household -->
<div class="modal fade" id="addMemberModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
        <input type="hidden" name="form_action" value="add_member">
        <input type="hidden" name="household_id" value="<?= $id ?>">
        <div class="modal-header">
          <h5 class="modal-title fw-bold"><i class="fas fa-user-plus me-2 text-primary"></i>Link Resident to <?= htmlspecialchars($household['household_no']) ?></h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="mb-3">
            <label class="form-label fw-bold">Select Active Resident *</label>
            <select name="resident_id" class="form-select" required data-lookup="<?= htmlspecialchars($lookupUrl) ?>resident">
              <option value="">Select Resident</option>
            </select>
            <div class="form-text">Residents already linked to another household will need a transfer.</div>
          </div>
          <div class="mb-3">
            <label class="form-label fw-bold">Relationship to Household</label>
            <select name="relationship" class="form-select">
              <?php foreach (['Father','Mother','Child','Son','Daughter','Spouse','Grandparent','Grandchild','Brother','Sister','Relative','Other Member'] as $rel): ?>
                <option value="<?= $rel ?>"><?= $rel ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary"><i class="fas fa-plus me-1"></i>Link to Household</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Modal 2: Transfer Household Head -->
<div class="modal fade" id="transferHeadModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
        <input type="hidden" name="form_action" value="transfer_head">
        <input type="hidden" name="household_id" value="<?= $id ?>">
        <div class="modal-header">
          <h5 class="modal-title fw-bold"><i class="fas fa-crown me-2 text-warning"></i>Change Designated Household Head</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <p class="small text-muted mb-3">Select which active household member will become the official head of this household.</p>
          <div class="mb-3">
            <label class="form-label fw-bold">New Head of Household *</label>
            <select name="new_head_resident_id" class="form-select" required>
              <option value="">Select Member</option>
              <?php foreach ($members as $m): ?>
                <option value="<?= $m['id'] ?>" <?= $m['is_head'] ? 'selected' : '' ?>>
                  <?= htmlspecialchars($m['full_name']) ?> (<?= htmlspecialchars($m['member_role'] ?: 'Member') ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary"><i class="fas fa-check me-1"></i>Save Designation</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Modal 3: Transfer Member to Another Household -->
<div class="modal fade" id="transferMemberModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
        <input type="hidden" name="form_action" value="transfer_member">
        <input type="hidden" name="source_household_id" value="<?= $id ?>">
        <input type="hidden" name="resident_id" id="transferResidentId" value="">
        <div class="modal-header">
          <h5 class="modal-title fw-bold"><i class="fas fa-right-left me-2 text-primary"></i>Transfer Member to Another Household</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="mb-3">
            <label class="form-label fw-bold">Resident to Transfer</label>
            <input type="text" class="form-control bg-light" id="transferResidentName" readonly>
          </div>
          <div class="mb-3">
            <label class="form-label fw-bold">Target Household *</label>
            <select name="target_household_id" class="form-select" required data-lookup="<?= htmlspecialchars($lookupUrl) ?>household">
              <option value="">Select Target Household</option>
            </select>
          </div>
          <div class="mb-3">
            <label class="form-label fw-bold">New Role in Target Household</label>
            <select name="new_role" class="form-select" id="transferNewRole">
              <?php foreach (['Father','Mother','Child','Son','Daughter','Spouse','Grandchild','Brother','Sister','Relative','Other Member'] as $rel): ?>
                <option value="<?= $rel ?>"><?= $rel ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary"><i class="fas fa-arrow-right me-1"></i>Confirm Transfer</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Hidden Sheet for Admin Printing -->
<?php if ($activeQr): ?>
<div id="adminPrintSheet" style="display:none;">
  <div style="font-family:'Segoe UI',sans-serif;padding:30px;text-align:center;max-width:600px;margin:0 auto;border:2px solid #0f172a;border-radius:12px;">
    <div style="font-size:14px;color:#64748b;text-transform:uppercase;letter-spacing:1px;font-weight:600;">Republic of the Philippines &middot; Province of Surigao del Sur</div>
    <div style="font-size:22px;font-weight:800;color:#0f172a;margin-top:4px;">BARANGAY MAHAYAHAY</div>
    <div style="font-size:13px;color:#475569;margin-bottom:18px;">Official DocuNest E-Record Registry</div>
    <hr style="border:0;border-top:2px solid #cbd5e1;margin:16px 0;">
    <div style="font-size:12px;color:#64748b;text-transform:uppercase;font-weight:700;">Official Household Invitation</div>
    <div style="font-size:28px;font-weight:900;font-family:monospace;color:#2563eb;margin:8px 0;"><?= htmlspecialchars($household['household_no']) ?></div>
    <div style="font-size:15px;color:#1e293b;margin-bottom:12px;">Head of Family: <strong><?= htmlspecialchars($household['head_name'] ?? 'Designated Head') ?></strong></div>
    <div style="font-size:14px;color:#64748b;margin-bottom:20px;"><?= htmlspecialchars($household['address']) ?>, <?= htmlspecialchars($household['purok_name'] ?? 'Mahayahay') ?></div>
    
    <div id="adminPrintQrTarget" style="display:inline-block;padding:12px;background:#fff;border:1px solid #e2e8f0;border-radius:8px;"></div>
    
    <div style="margin-top:20px;font-size:13px;color:#334155;line-height:1.5;">
      <strong>Instructions for Family Members:</strong><br>
      1. Scan this QR code or visit <code><?= htmlspecialchars(BASE_URL) ?></code><br>
      2. Verify your resident details against barangay records to link to this household.<br>
      3. Your resident status will be authenticated by the barangay registry.
    </div>
    <div style="margin-top:20px;font-size:11px;color:#94a3b8;">
      Generated on <?= date('F j, Y') ?> &middot; Valid until <?= formatDate($activeQr['expires_at']) ?> &middot; DocuNest System
    </div>
  </div>
</div>
<?php endif; ?>

<!-- Include QR Library -->
<script src="<?= BASE_URL ?>assets/vendor/qrcode/qrcode.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  <?php if ($activeQr): ?>
    const joinUrl = <?= json_encode($activeQr['join_url']) ?>;
    const qrContainer = document.getElementById('adminQrContainer');
    if (qrContainer && typeof QRCode !== 'undefined') {
      new QRCode(qrContainer, { text: joinUrl, width: 140, height: 140, correctLevel: QRCode.CorrectLevel.M });
    }

    const printTarget = document.getElementById('adminPrintQrTarget');
    if (printTarget && typeof QRCode !== 'undefined') {
      new QRCode(printTarget, { text: joinUrl, width: 200, height: 200, correctLevel: QRCode.CorrectLevel.M });
    }
  <?php endif; ?>
});

function openTransferModal(resId, resName, currentRole) {
  document.getElementById('transferResidentId').value = resId;
  document.getElementById('transferResidentName').value = resName;
  document.getElementById('transferNewRole').value = currentRole;
  const modal = new bootstrap.Modal(document.getElementById('transferMemberModal'));
  modal.show();
}

function downloadAdminQrPng() {
  const container = document.getElementById('adminQrContainer');
  if (!container) return;
  const canvas = container.querySelector('canvas');
  const img = container.querySelector('img');
  let dataUrl = canvas ? canvas.toDataURL('image/png') : (img ? img.src : '');
  if (dataUrl) {
    const a = document.createElement('a');
    a.href = dataUrl;
    a.download = 'Household-<?= $household['household_no'] ?>.png';
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
  }
}

function printAdminHhSheet() {
  const content = document.getElementById('adminPrintSheet').innerHTML;
  const win = window.open('', '_blank');
  win.document.write('<html><head><title>Household QR Sheet</title></head><body style="margin:20px;">' + content + '</body></html>');
  win.document.close();
  setTimeout(() => { win.print(); }, 400);
}
</script>

<?php elseif (in_array($action, ['add','edit'])): ?>
<!-- ── Add / Edit Household Form ── -->
<div class="row justify-content-center">
  <div class="col-lg-8">
    <div class="card shadow-sm border-0">
      <div class="card-header bg-white py-3">
        <h5 class="card-title mb-0 fw-bold">
          <i class="fas fa-house-chimney me-2 text-primary"></i>
          <?= $action === 'add' ? 'Create New Household' : 'Edit Household: ' . htmlspecialchars($household['household_no']) ?>
        </h5>
      </div>
      <div class="card-body p-4">
        <form method="POST">
          <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
          <input type="hidden" name="form_action" value="<?= $action ?>">
          <input type="hidden" name="household_id" value="<?= $id ?>">

          <div class="row g-3">
            <div class="col-md-8">
              <label class="form-label fw-bold">Dwelling Address *</label>
              <input type="text" name="address" class="form-control" required
                     value="<?= htmlspecialchars($household['address'] ?? '') ?>" placeholder="e.g. Purok 2, Mahayahay">
            </div>

            <div class="col-md-4">
              <label class="form-label fw-bold">Purok *</label>
              <select name="purok_id" class="form-select" required>
                <option value="">Select Purok</option>
                <?php foreach ($puroks as $p): ?>
                  <option value="<?= $p['id'] ?>" <?= ((int)($household['purok_id'] ?? 0) === (int)$p['id']) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($p['name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-md-6">
              <label class="form-label fw-bold">Head of Household</label>
              <select name="head_resident_id" class="form-select" data-lookup="<?= htmlspecialchars($lookupUrl) ?>resident">
                <option value="">No designated head</option>
                <?php if (!empty($household['head_resident_id'])): ?>
                  <option value="<?= (int)$household['head_resident_id'] ?>" selected><?= htmlspecialchars($household['head_name'] ?? '') ?></option>
                <?php endif; ?>
              </select>
            </div>

            <div class="col-md-6">
              <label class="form-label fw-bold">House Construction Type</label>
              <select name="house_type" class="form-select">
                <?php foreach (['Concrete','Semi-Concrete','Wood','Bamboo/Nipa','Makeshift'] as $ht): ?>
                  <option value="<?= $ht ?>" <?= (($household['house_type'] ?? 'Concrete') === $ht) ? 'selected' : '' ?>><?= $ht ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-md-6">
              <label class="form-label fw-bold">Household Status</label>
              <select name="status" class="form-select">
                <option value="active" <?= (($household['status'] ?? 'active') === 'active') ? 'selected' : '' ?>>Active</option>
                <option value="inactive" <?= (($household['status'] ?? 'active') === 'inactive') ? 'selected' : '' ?>>Inactive</option>
              </select>
            </div>

            <div class="col-md-12">
              <label class="form-label fw-bold">Notes</label>
              <textarea name="notes" class="form-control" rows="2" placeholder="Optional remarks..."><?= htmlspecialchars($household['notes'] ?? '') ?></textarea>
            </div>
          </div>

          <div class="d-flex justify-content-between align-items-center mt-4 pt-3 border-top">
            <a href="<?= BASE_URL ?>admin/households.php" class="btn btn-outline-secondary">Cancel</a>
            <button type="submit" class="btn btn-primary px-4 fw-semibold">
              <i class="fas fa-save me-1"></i><?= $action === 'add' ? 'Create Household & QR' : 'Save Changes' ?>
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
