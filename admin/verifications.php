
<?php
/**
 * DocuNest - Resident Account Verifications (Admin / Staff Review)
 * 
 * Allows barangay administrators to review ambiguous or incomplete registration requests,
 * compare the submitted information against the existing resident database record,
 * and manually approve or reject the account connection.
 */
$page_title = 'Account Verifications';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/resident-verify.php';
require_once __DIR__ . '/../includes/notifications.php';

requirePermission('verifications.manage');

$db     = getDB();
$action = $_GET['action'] ?? 'list';
$id     = (int)($_GET['id'] ?? 0);
$filter = $_GET['filter'] ?? 'pending';

// Handle POST: Approve / Reject
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('error', 'Security token invalid. Please try again.');
        redirect(BASE_URL . 'admin/verifications.php');
    }

    $verId   = (int)($_POST['verification_id'] ?? 0);
    $doAct   = $_POST['do_action'] ?? '';
    $notes   = trim($_POST['admin_notes'] ?? '');
    $adminId = (int)$currentUser['id'];

    if ($verId <= 0) {
        setFlash('error', 'Invalid verification request ID.');
        redirect(BASE_URL . 'admin/verifications.php');
    }

    if ($doAct === 'approve') {
        $manualResidentId = !empty($_POST['manual_resident_id']) ? (int)$_POST['manual_resident_id'] : null;
        $result = approveResidentVerification($db, $verId, $adminId, $notes ?: 'Approved by ' . $currentUser['name'], $manualResidentId);
        if ($result['success']) {
            setFlash('success', 'Resident account verification approved! The user account is now active and connected to resident record ' . htmlspecialchars($result['resident']['resident_no']) . '.');
            if (notifyAccountVerification($verId, true, $mailError) === false) {
                setFlash('warning', $_SESSION['flash']['message'] . ' However, the approval email could not be sent: ' . $mailError);
            }
        } else {
            setFlash('error', 'Failed to approve: ' . htmlspecialchars($result['error'] ?? 'Unknown error'));
        }
        redirect(BASE_URL . 'admin/verifications.php?action=view&id=' . $verId);
    } elseif ($doAct === 'reject') {
        if ($notes === '') {
            setFlash('error', 'Please provide a reason or admin notes for rejecting this verification request.');
            redirect(BASE_URL . 'admin/verifications.php?action=view&id=' . $verId);
        }
        $result = rejectResidentVerification($db, $verId, $adminId, $notes);
        if ($result['success']) {
            setFlash('warning', 'Resident account verification request rejected.');
            if (notifyAccountVerification($verId, false, $mailError) === false) {
                setFlash('warning', $_SESSION['flash']['message'] . ' The rejection email could not be sent: ' . $mailError);
            }
        } else {
            setFlash('error', 'Failed to reject: ' . htmlspecialchars($result['error'] ?? 'Unknown error'));
        }
        redirect(BASE_URL . 'admin/verifications.php?action=view&id=' . $verId);
    }
}

// ── View Single Verification Detail ──
$verRecord      = null;
$matchedResident= null;
$linkedUser     = null;

if ($action === 'view' && $id > 0) {
    $st = $db->prepare("SELECT v.*, u.name AS reviewer_name 
                         FROM resident_account_verifications v
                         LEFT JOIN users u ON u.id = v.reviewed_by
                         WHERE v.id = ? LIMIT 1");
    $st->execute([$id]);
    $verRecord = $st->fetch(PDO::FETCH_ASSOC);

    if (!$verRecord) {
        setFlash('error', 'Verification request not found.');
        redirect(BASE_URL . 'admin/verifications.php');
    }

    if (!empty($verRecord['matched_resident_id'])) {
        $rSt = $db->prepare("SELECT r.*, p.name AS purok_name, u.username AS user_uname, u.status AS user_status
                             FROM residents r
                             LEFT JOIN puroks p ON p.id = r.purok_id
                             LEFT JOIN users u ON u.id = r.user_id
                             WHERE r.id = ? LIMIT 1");
        $rSt->execute([$verRecord['matched_resident_id']]);
        $matchedResident = $rSt->fetch(PDO::FETCH_ASSOC);
    }

    if (!empty($verRecord['user_id'])) {
        $uSt = $db->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
        $uSt->execute([$verRecord['user_id']]);
        $linkedUser = $uSt->fetch(PDO::FETCH_ASSOC);
    }

    $unlinkedResidents = [];
    if ($verRecord['status'] === 'pending') {
        $unlinkedResidents = $db->query(
            "SELECT id, resident_no, first_name, middle_name, last_name, suffix, date_of_birth 
             FROM residents 
             WHERE status = 'active' AND (user_id IS NULL OR user_id = 0)
             ORDER BY last_name, first_name"
        )->fetchAll(PDO::FETCH_ASSOC);
    }
}

// ── List Verifications ──
$whereClause = "1=1";
$params      = [];

if ($filter === 'pending') {
    $whereClause .= " AND v.status = 'pending'";
} elseif ($filter === 'approved') {
    $whereClause .= " AND v.status = 'approved'";
} elseif ($filter === 'rejected') {
    $whereClause .= " AND v.status = 'rejected'";
}

$listSql = "SELECT v.*, r.resident_no, r.first_name AS r_first, r.last_name AS r_last, p.name AS purok_name,
                   u.name AS reviewer_name
            FROM resident_account_verifications v
            LEFT JOIN residents r ON r.id = v.matched_resident_id
            LEFT JOIN puroks p ON p.id = r.purok_id
            LEFT JOIN users u ON u.id = v.reviewed_by
            WHERE {$whereClause}
            ORDER BY FIELD(v.status, 'pending', 'approved', 'rejected'), v.created_at DESC";

$verifications = $db->prepare($listSql);
$verifications->execute($params);
$verList = $verifications->fetchAll(PDO::FETCH_ASSOC);

// Counters
$cntPending  = (int)$db->query("SELECT COUNT(*) FROM resident_account_verifications WHERE status = 'pending'")->fetchColumn();
$cntApproved = (int)$db->query("SELECT COUNT(*) FROM resident_account_verifications WHERE status = 'approved'")->fetchColumn();
$cntRejected = (int)$db->query("SELECT COUNT(*) FROM resident_account_verifications WHERE status = 'rejected'")->fetchColumn();
$cntAll      = (int)$db->query("SELECT COUNT(*) FROM resident_account_verifications")->fetchColumn();
?>

<div class="content-header">
  <div>
    <h1 class="page-title">
      <i class="fas fa-user-check me-2 text-primary"></i>Resident Account Verifications
    </h1>
    <nav aria-label="breadcrumb">
      <ol class="breadcrumb mb-0">
        <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
        <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/residents.php">Residents</a></li>
        <li class="breadcrumb-item <?= $action === 'list' ? 'active' : '' ?>">
          <?php if ($action !== 'list'): ?><a href="<?= BASE_URL ?>admin/verifications.php">Verifications</a><?php else: ?>Verifications<?php endif; ?>
        </li>
        <?php if ($action === 'view'): ?><li class="breadcrumb-item active">Review #<?= $id ?></li><?php endif; ?>
      </ol>
    </nav>
  </div>
  <div>
    <?php if ($action === 'view'): ?>
      <a href="<?= BASE_URL ?>admin/verifications.php?filter=<?= htmlspecialchars($filter) ?>" class="btn btn-outline-secondary btn-sm">
        <i class="fas fa-arrow-left me-1"></i>Back to List
      </a>
    <?php else: ?>
      <a href="<?= BASE_URL ?>admin/residents.php?action=pending" class="btn btn-outline-secondary btn-sm me-1">
        <i class="fas fa-clock me-1"></i>Pending Residents
      </a>
    <?php endif; ?>
  </div>
</div>

<?php if ($action === 'list'): ?>

  <!-- Filters Nav -->
  <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
    <div class="btn-group btn-group-sm">
      <a href="<?= BASE_URL ?>admin/verifications.php?filter=pending" class="btn <?= $filter === 'pending' ? 'btn-warning active' : 'btn-outline-secondary' ?>">
        <i class="fas fa-clock me-1"></i>Pending Review (<?= $cntPending ?>)
      </a>
      <a href="<?= BASE_URL ?>admin/verifications.php?filter=approved" class="btn <?= $filter === 'approved' ? 'btn-success active' : 'btn-outline-secondary' ?>">
        <i class="fas fa-check-circle me-1"></i>Approved (<?= $cntApproved ?>)
      </a>
      <a href="<?= BASE_URL ?>admin/verifications.php?filter=rejected" class="btn <?= $filter === 'rejected' ? 'btn-danger active' : 'btn-outline-secondary' ?>">
        <i class="fas fa-times-circle me-1"></i>Rejected (<?= $cntRejected ?>)
      </a>
      <a href="<?= BASE_URL ?>admin/verifications.php?filter=all" class="btn <?= $filter === 'all' ? 'btn-primary active' : 'btn-outline-secondary' ?>">
        <i class="fas fa-list me-1"></i>All Requests (<?= $cntAll ?>)
      </a>
    </div>
  </div>

  <div class="card shadow-sm">
    <div class="card-body p-0">
      <?php if (empty($verList)): ?>
        <div class="text-center py-5 text-muted">
          <i class="fas fa-clipboard-check fa-3x mb-3 d-block opacity-50"></i>
          <h6 class="fw-semibold text-secondary">No Account Verification Requests</h6>
          <p class="small text-muted mb-0">There are no verification requests matching the selected filter.</p>
        </div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-hover align-middle mb-0 datatable">
            <thead>
              <tr>
                <th>#</th>
                <th>Applicant Information</th>
                <th>Date of Birth & Gender</th>
                <th>Matched Database Record</th>
                <th>Pending Reason</th>
                <th>Status</th>
                <th>Submitted</th>
                <th class="no-print text-end">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($verList as $idx => $v): ?>
                <?php 
                  $subName = cleanNormalizeText($v['first_name'] . ' ' . ($v['middle_name'] ? $v['middle_name'] . ' ' : '') . $v['last_name'] . ($v['suffix'] ? ' ' . $v['suffix'] : ''));
                  $statusBadge = match($v['status']) {
                    'pending'  => 'badge bg-warning text-dark',
                    'approved' => 'badge bg-success',
                    'rejected' => 'badge bg-danger',
                    default    => 'badge bg-secondary',
                  };
                ?>
                <tr>
                  <td><?= $idx + 1 ?></td>
                  <td>
                    <span class="fw-semibold text-body"><?= htmlspecialchars($subName) ?></span><br>
                    <small class="text-muted"><code><?= htmlspecialchars($v['username']) ?></code> · <?= htmlspecialchars($v['email'] ?: 'No email') ?></small>
                  </td>
                  <td>
                    <span class="tabular"><?= $v['date_of_birth'] ? formatDate($v['date_of_birth']) : '<span class="text-muted">N/A</span>' ?></span><br>
                    <small class="text-muted"><?= htmlspecialchars($v['gender']) ?></small>
                  </td>
                  <td>
                    <?php if (!empty($v['resident_no'])): ?>
                      <code><?= htmlspecialchars($v['resident_no']) ?></code><br>
                      <small class="text-muted"><?= htmlspecialchars($v['r_first'] . ' ' . $v['r_last']) ?> (<?= htmlspecialchars($v['purok_name'] ?? 'No Purok') ?>)</small>
                    <?php else: ?>
                      <span class="text-muted small">None linked</span>
                    <?php endif; ?>
                  </td>
                  <td style="max-width: 250px;">
                    <div class="small text-truncate" title="<?= htmlspecialchars($v['verification_reason']) ?>">
                      <i class="fas fa-triangle-exclamation text-warning me-1"></i>
                      <?= htmlspecialchars($v['verification_reason']) ?>
                    </div>
                  </td>
                  <td><span class="<?= $statusBadge ?>"><?= ucfirst($v['status']) ?></span></td>
                  <td><small class="text-muted"><?= formatDateTime($v['created_at']) ?></small></td>
                  <td class="text-end no-print">
                    <a href="<?= BASE_URL ?>admin/verifications.php?action=view&id=<?= $v['id'] ?>" class="btn btn-sm btn-outline-primary">
                      <i class="fas fa-magnifying-glass me-1"></i>Review
                    </a>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </div>

<?php elseif ($action === 'view' && $verRecord): ?>

  <?php
    $subFullName = cleanNormalizeText($verRecord['first_name'] . ' ' . ($verRecord['middle_name'] ? $verRecord['middle_name'] . ' ' : '') . $verRecord['last_name'] . ($verRecord['suffix'] ? ' ' . $verRecord['suffix'] : ''));
    $dbFullName  = $matchedResident ? cleanNormalizeText($matchedResident['first_name'] . ' ' . ($matchedResident['middle_name'] ? $matchedResident['middle_name'] . ' ' : '') . $matchedResident['last_name'] . ($matchedResident['suffix'] ? ' ' . $matchedResident['suffix'] : '')) : 'None';
  ?>

  <!-- Reason Alert Banner -->
  <div class="alert alert-warning d-flex align-items-start gap-3 shadow-sm mb-4">
    <i class="fas fa-triangle-exclamation fa-2x text-warning mt-1"></i>
    <div class="flex-grow-1">
      <h5 class="alert-heading mb-1 fw-bold">Reason for Pending Verification</h5>
      <p class="mb-0 fs-6"><?= htmlspecialchars($verRecord['verification_reason']) ?></p>
      <?php if (!empty($verRecord['admin_notes'])): ?>
        <hr class="my-2">
        <small class="d-block text-dark"><strong>Admin Notes:</strong> <?= htmlspecialchars($verRecord['admin_notes']) ?></small>
      <?php endif; ?>
    </div>
    <span class="badge bg-<?= $verRecord['status'] === 'approved' ? 'success' : ($verRecord['status'] === 'rejected' ? 'danger' : 'warning text-dark') ?> fs-6 px-3 py-2">
      <?= ucfirst($verRecord['status']) ?>
    </span>
  </div>

  <!-- Side-by-Side Comparison -->
  <div class="row g-4 mb-4">

    <!-- Column 1: Submitted Registration Details -->
    <div class="col-lg-6">
      <div class="card h-100 shadow-sm border-primary">
        <div class="card-header bg-primary text-white d-flex align-items-center justify-content-between py-3">
          <span class="fw-bold"><i class="fas fa-user-pen me-2"></i>Submitted Registration Information</span>
          <span class="badge bg-light text-primary">Applicant Input</span>
        </div>
        <div class="card-body">
          <table class="table table-sm table-borderless mb-0">
            <tbody>
              <tr>
                <td class="text-muted text-nowrap" style="width: 140px;">Full Name:</td>
                <td class="fw-bold fs-6 text-primary"><?= htmlspecialchars($subFullName) ?></td>
              </tr>
              <tr>
                <td class="text-muted">First Name:</td>
                <td><?= htmlspecialchars($verRecord['first_name']) ?></td>
              </tr>
              <tr>
                <td class="text-muted">Middle Name:</td>
                <td><?= htmlspecialchars($verRecord['middle_name'] ?: '(None)') ?></td>
              </tr>
              <tr>
                <td class="text-muted">Last Name:</td>
                <td><?= htmlspecialchars($verRecord['last_name']) ?></td>
              </tr>
              <tr>
                <td class="text-muted">Suffix:</td>
                <td><?= htmlspecialchars($verRecord['suffix'] ?: '(None)') ?></td>
              </tr>
              <tr>
                <td class="text-muted">Date of Birth:</td>
                <td>
                  <strong><?= $verRecord['date_of_birth'] ? formatDate($verRecord['date_of_birth']) : '<span class="text-danger">Not specified</span>' ?></strong>
                  <?php if ($verRecord['date_of_birth']): ?>
                    <span class="text-muted">(Age: <?= getAge($verRecord['date_of_birth']) ?>)</span>
                  <?php endif; ?>
                </td>
              </tr>
              <tr>
                <td class="text-muted">Gender:</td>
                <td><span class="badge bg-secondary"><?= htmlspecialchars($verRecord['gender']) ?></span></td>
              </tr>
              <tr>
                <td class="text-muted">Username:</td>
                <td><code><?= htmlspecialchars($verRecord['username']) ?></code></td>
              </tr>
              <tr>
                <td class="text-muted">Email Address:</td>
                <td><?= htmlspecialchars($verRecord['email'] ?: 'None') ?></td>
              </tr>
              <tr>
                <td class="text-muted">Submission Date:</td>
                <td><?= formatDateTime($verRecord['created_at']) ?></td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- Column 2: Existing Resident Database Record -->
    <div class="col-lg-6">
      <div class="card h-100 shadow-sm border-info">
        <div class="card-header bg-info text-white d-flex align-items-center justify-content-between py-3">
          <span class="fw-bold"><i class="fas fa-database me-2"></i>Existing Database Resident Record</span>
          <span class="badge bg-light text-info">Barangay Registry</span>
        </div>
        <div class="card-body">
          <?php if ($matchedResident): ?>
            <table class="table table-sm table-borderless mb-0">
              <tbody>
                <tr>
                  <td class="text-muted text-nowrap" style="width: 140px;">Resident No:</td>
                  <td><code class="fs-6"><?= htmlspecialchars($matchedResident['resident_no']) ?></code></td>
                </tr>
                <tr>
                  <td class="text-muted">Recorded Name:</td>
                  <td class="fw-bold fs-6 text-info"><?= htmlspecialchars($dbFullName) ?></td>
                </tr>
                <tr>
                  <td class="text-muted">First Name:</td>
                  <td><?= htmlspecialchars($matchedResident['first_name']) ?></td>
                </tr>
                <tr>
                  <td class="text-muted">Middle Name:</td>
                  <td><?= htmlspecialchars($matchedResident['middle_name'] ?: '(None)') ?></td>
                </tr>
                <tr>
                  <td class="text-muted">Last Name:</td>
                  <td><?= htmlspecialchars($matchedResident['last_name']) ?></td>
                </tr>
                <tr>
                  <td class="text-muted">Suffix:</td>
                  <td><?= htmlspecialchars($matchedResident['suffix'] ?: '(None)') ?></td>
                </tr>
                <tr>
                  <td class="text-muted">Date of Birth:</td>
                  <td>
                    <?php if (!empty($matchedResident['date_of_birth']) && $matchedResident['date_of_birth'] !== '0000-00-00'): ?>
                      <strong><?= formatDate($matchedResident['date_of_birth']) ?></strong>
                      <span class="text-muted">(Age: <?= getAge($matchedResident['date_of_birth']) ?>)</span>
                    <?php else: ?>
                      <span class="badge bg-danger">Missing / Blank in Database</span>
                    <?php endif; ?>
                  </td>
                </tr>
                <tr>
                  <td class="text-muted">Gender:</td>
                  <td><span class="badge bg-secondary"><?= htmlspecialchars($matchedResident['gender']) ?></span></td>
                </tr>
                <tr>
                  <td class="text-muted">Purok / Address:</td>
                  <td><?= htmlspecialchars($matchedResident['purok_name'] ?? 'N/A') ?> · <?= htmlspecialchars($matchedResident['address'] ?? '') ?></td>
                </tr>
                <tr>
                  <td class="text-muted">Current Status:</td>
                  <td>
                    <span class="badge badge-status-<?= $matchedResident['status'] ?>"><?= ucfirst($matchedResident['status']) ?></span>
                    <?php if (!empty($matchedResident['user_id'])): ?>
                      <span class="badge bg-warning text-dark ms-1">Account already linked (ID #<?= $matchedResident['user_id'] ?>)</span>
                    <?php else: ?>
                      <span class="badge bg-success ms-1">No account linked yet</span>
                    <?php endif; ?>
                  </td>
                </tr>
              </tbody>
            </table>
            <div class="mt-3 pt-2 border-top d-flex flex-wrap gap-2 align-items-center">
              <a href="<?= BASE_URL ?>admin/residents.php?action=view&id=<?= $matchedResident['id'] ?>" target="_blank" class="btn btn-outline-info btn-sm">
                <i class="fas fa-external-link-alt me-1"></i>Open Full Resident Profile
              </a>
              <?php if (!empty($matchedResident['id_file']) && can('residents.manage')): /* new resident applications include a valid ID */ ?>
                <span class="small text-muted ms-1"><i class="fas fa-id-card me-1"></i><?= htmlspecialchars($matchedResident['id_type'] ?? 'Valid ID') ?>:</span>
                <a href="<?= BASE_URL ?>admin/resident-id.php?id=<?= (int)$matchedResident['id'] ?>&side=front" target="_blank" class="btn btn-outline-secondary btn-sm">View ID front</a>
                <?php if (!empty($matchedResident['id_file_back'])): ?>
                  <a href="<?= BASE_URL ?>admin/resident-id.php?id=<?= (int)$matchedResident['id'] ?>&side=back" target="_blank" class="btn btn-outline-secondary btn-sm">View ID back</a>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          <?php else: ?>
            <div class="text-center py-4 text-muted">
              <i class="fas fa-user-xmark fa-2x mb-2 d-block opacity-50"></i>
              No matching resident record was identified for automatic link.
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

  </div>

  <!-- Action Controls Card -->
  <?php if ($verRecord['status'] === 'pending'): ?>
    <div class="card shadow-sm border-0 bg-light">
      <div class="card-body p-4 d-flex flex-wrap align-items-center justify-content-between gap-3">
        <div>
          <h5 class="fw-bold mb-1">Administrator Decision</h5>
          <p class="text-muted small mb-0">
            Approving this request will activate the user account and connect it directly to the resident record (<code>residents.user_id = users.id</code>).
          </p>
        </div>
        <div class="d-flex gap-2">
          <!-- Reject Trigger Button -->
          <button type="button" class="btn btn-danger px-4" data-bs-toggle="modal" data-bs-target="#rejectModal">
            <i class="fas fa-times me-2"></i>Reject Account
          </button>

          <!-- Approve Trigger Button -->
          <button type="button" class="btn btn-success px-4" data-bs-toggle="modal" data-bs-target="#approveModal">
            <i class="fas fa-check me-2"></i>Approve & Connect Account
          </button>
        </div>
      </div>
    </div>

    <!-- Approve Modal -->
    <div class="modal fade" id="approveModal" tabindex="-1" aria-labelledby="approveModalLabel" aria-hidden="true">
      <div class="modal-dialog">
        <form method="POST" action="" class="modal-content">
          <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
          <input type="hidden" name="verification_id" value="<?= $verRecord['id'] ?>">
          <input type="hidden" name="do_action" value="approve">

          <div class="modal-header bg-success text-white">
            <h5 class="modal-title" id="approveModalLabel"><i class="fas fa-check-circle me-2"></i>Confirm Account Approval</h5>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <?php if ($matchedResident): ?>
              <p>
                Are you sure you want to approve this account and connect it to resident record:
                <strong><?= htmlspecialchars($dbFullName) ?></strong> (<code><?= htmlspecialchars($matchedResident['resident_no'] ?? '') ?></code>)?
              </p>
              <input type="hidden" name="manual_resident_id" value="<?= (int)$matchedResident['id'] ?>">
            <?php else: ?>
              <div class="alert alert-warning small">
                <i class="fas fa-exclamation-triangle me-1"></i>
                No matching resident was automatically identified. Please select the resident record to link this account to:
              </div>
              <div class="mb-3">
                <label class="form-label fw-bold" for="manualResidentSelect">Connect to Resident <span class="text-danger">*</span></label>
                <select class="form-select" id="manualResidentSelect" name="manual_resident_id" required>
                  <option value="">-- Choose Resident Record --</option>
                  <?php foreach ($unlinkedResidents as $res): ?>
                    <?php 
                      $rName = $res['last_name'] . ', ' . $res['first_name'] . ($res['middle_name'] ? ' ' . $res['middle_name'] : '');
                    ?>
                    <option value="<?= $res['id'] ?>"><?= htmlspecialchars($res['resident_no']) ?> — <?= htmlspecialchars($rName) ?> (DOB: <?= htmlspecialchars($res['date_of_birth']) ?>)</option>
                  <?php endforeach; ?>
                </select>
              </div>
            <?php endif; ?>
            <div class="mb-3">
              <label class="form-label" for="approveNotes">Administrator Notes (Optional)</label>
              <textarea class="form-control" id="approveNotes" name="admin_notes" rows="2" placeholder="e.g. Identity verified via phone or birth record check."></textarea>
            </div>
            <div class="alert alert-info small mb-0">
              <i class="fas fa-info-circle me-1"></i>
              The resident will immediately be able to sign in using their chosen username and password.
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-success"><i class="fas fa-check me-1"></i>Yes, Approve & Connect</button>
          </div>
        </form>
      </div>
    </div>

    <!-- Reject Modal -->
    <div class="modal fade" id="rejectModal" tabindex="-1" aria-labelledby="rejectModalLabel" aria-hidden="true">
      <div class="modal-dialog">
        <form method="POST" action="" class="modal-content">
          <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
          <input type="hidden" name="verification_id" value="<?= $verRecord['id'] ?>">
          <input type="hidden" name="do_action" value="reject">

          <div class="modal-header bg-danger text-white">
            <h5 class="modal-title" id="rejectModalLabel"><i class="fas fa-times-circle me-2"></i>Reject Account Verification</h5>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <p>The pending user account will be deactivated and will NOT be connected to any resident record.</p>
            <div class="mb-3">
              <label class="form-label" for="rejectNotes">Reason for Rejection <span class="text-danger">*</span></label>
              <textarea class="form-control" id="rejectNotes" name="admin_notes" rows="3" required placeholder="e.g. Record details did not match official civil registry documents."></textarea>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-danger"><i class="fas fa-ban me-1"></i>Reject Verification</button>
          </div>
        </form>
      </div>
    </div>

  <?php else: ?>
    <!-- Review Status Summary -->
    <div class="card shadow-sm border-0 bg-light">
      <div class="card-body p-4 d-flex align-items-center justify-content-between flex-wrap gap-2">
        <div>
          <span class="text-muted small">Processed By:</span>
          <strong><?= htmlspecialchars($verRecord['reviewer_name'] ?? 'System Administrator') ?></strong> on <?= formatDateTime($verRecord['reviewed_at']) ?>
        </div>
        <div>
          <span class="badge bg-<?= $verRecord['status'] === 'approved' ? 'success' : 'danger' ?> px-3 py-2 fs-6">
            <?= ucfirst($verRecord['status']) ?>
          </span>
        </div>
      </div>
    </div>
  <?php endif; ?>

<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
  // Modal trigger fallbacks for compatibility with all script loading environments
  var approveTriggers = document.querySelectorAll('[data-bs-target="#approveModal"]');
  approveTriggers.forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      var modalEl = document.getElementById('approveModal');
      if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
        var m = bootstrap.Modal.getOrCreateInstance(modalEl);
        m.show();
      }
    });
  });

  var rejectTriggers = document.querySelectorAll('[data-bs-target="#rejectModal"]');
  rejectTriggers.forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      var modalEl = document.getElementById('rejectModal');
      if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
        var m = bootstrap.Modal.getOrCreateInstance(modalEl);
        m.show();
      }
    });
  });
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

