<?php
/**
 * DocuNest - Certificate Requests (staff)
 * Review requests, set fees, record payments, print and release certificates.
 */
$page_title = 'Certificate Requests';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/certificates.php';
require_once __DIR__ . '/../includes/paymongo.php';
require_once __DIR__ . '/../includes/notifications.php';

ensureCertificateSchema();
$db       = getDB();
$types    = certificateTypes();
$statuses = certificateStatuses();
$action   = $_GET['action'] ?? 'list';
$id       = (int)($_GET['id'] ?? 0);

/* ── POST actions ───────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id  = (int)($_POST['id'] ?? 0);
    $act = $_POST['do'] ?? '';
    $back = BASE_URL . 'admin/certificates.php?action=view&id=' . $id;

    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('error', 'Security token invalid. Please try again.');
        redirect($back);
    }
    $req = getCertificateRequest($id);
    if (!$req) {
        setFlash('error', 'Request not found.');
        redirect(BASE_URL . 'admin/certificates.php');
    }
    $ref = $req['reference_no'];
    $uid = $currentUser['id'];
    $notify = null;   // email event for the requester once the action succeeds

    try {
        switch ($act) {
            case 'approve':
                if ($req['status'] !== 'pending') throw new RuntimeException('Only pending requests can be approved.');
                $fee = max(0, round((float)($_POST['fee'] ?? 0), 2));
                if ($fee <= 0) {
                    // Free certificate: skip the payment step
                    $db->prepare("UPDATE certificate_requests SET status='paid', fee=0, amount_paid=0, approved_at=NOW(), paid_at=NOW(), processed_by=? WHERE id=?")
                       ->execute([$uid, $id]);
                    logAudit('APPROVE', 'Certificates', "Approved {$ref} (no fee)", $id);
                    setFlash('success', 'Request approved. No fee required, so it is ready to print.');
                    $notify = 'ready';
                } else {
                    $db->prepare("UPDATE certificate_requests SET status='approved', fee=?, approved_at=NOW(), processed_by=? WHERE id=?")
                       ->execute([$fee, $uid, $id]);
                    logAudit('APPROVE', 'Certificates', "Approved {$ref}, fee " . formatCurrency($fee), $id);
                    setFlash('success', 'Request approved. Waiting for payment of ' . formatCurrency($fee) . '.');
                    $notify = 'approved';
                }
                break;

            case 'reject':
                if (!in_array($req['status'], ['pending', 'approved'], true)) throw new RuntimeException('This request can no longer be rejected.');
                $reason = trim($_POST['remarks'] ?? '');
                if ($reason === '') throw new RuntimeException('Please give a reason for rejecting.');
                $db->prepare("UPDATE certificate_requests SET status='rejected', remarks=?, processed_by=? WHERE id=?")
                   ->execute([mb_substr($reason, 0, 500), $uid, $id]);
                logAudit('REJECT', 'Certificates', "Rejected {$ref}: {$reason}", $id);
                setFlash('success', 'Request rejected.');
                $notify = 'rejected';
                break;

            case 'pay':
                if ($req['status'] !== 'approved') throw new RuntimeException('Payment can only be recorded for approved requests.');
                $or  = trim($_POST['or_number'] ?? '');
                $amt = round((float)($_POST['amount_paid'] ?? 0), 2);
                if ($or === '') throw new RuntimeException('Official Receipt (OR) number is required.');
                if ($amt < (float)$req['fee']) throw new RuntimeException('Amount paid is less than the fee of ' . formatCurrency((float)$req['fee']) . '.');
                $db->prepare("UPDATE certificate_requests SET status='paid', or_number=?, amount_paid=?, paid_at=NOW(), issue_date=COALESCE(issue_date, CURDATE()), processed_by=? WHERE id=?")
                   ->execute([mb_substr($or, 0, 50), $amt, $uid, $id]);
                logAudit('PAYMENT', 'Certificates', "Payment for {$ref}: OR {$or}, " . formatCurrency($amt), $id);
                setFlash('success', 'Payment recorded. The certificate can now be printed.');
                $notify = 'ready';
                break;

            case 'maya_check':
                if ($req['status'] !== 'approved') throw new RuntimeException('Only requests awaiting payment can be checked.');
                if (mayaConfirmPayment($ref)) {
                    setFlash('success', 'Maya payment confirmed. The certificate can now be printed.');
                } else {
                    setFlash('warning', 'No successful Maya payment was found for this request yet.');
                }
                break;

            case 'release':
                if ($req['status'] !== 'paid') throw new RuntimeException('Only paid requests can be released.');
                $db->prepare("UPDATE certificate_requests SET status='released', released_at=NOW(), processed_by=? WHERE id=?")
                   ->execute([$uid, $id]);
                logAudit('RELEASE', 'Certificates', "Released {$ref}", $id);
                setFlash('success', 'Certificate marked as released.');
                $notify = 'released';
                break;

            case 'update':
                if (in_array($req['status'], ['released', 'rejected'], true)) throw new RuntimeException('Released or rejected requests can no longer be edited.');
                $t = certificateType($req['cert_type']);
                $p = array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST);
                if (($p['first_name'] ?? '') === '' || ($p['last_name'] ?? '') === '') throw new RuntimeException('First and last name are required.');
                if (!empty($p['date_of_birth']) && !isValidDate($p['date_of_birth'])) throw new RuntimeException('Invalid date of birth.');
                if (!empty($p['issue_date']) && !isValidDate($p['issue_date'])) throw new RuntimeException('Invalid issue date.');

                $details = $req['details'];
                foreach (['place_of_birth','father_name','mother_name','partner_first','partner_middle','partner_last','education','course','residency_unit','jobstart'] as $k) {
                    if (array_key_exists($k, $p)) $details[$k] = mb_substr((string)$p[$k], 0, 150);
                }
                foreach (['since_year','residency_length'] as $k) {
                    if (array_key_exists($k, $p)) $details[$k] = (int)$p[$k];
                }
                if ($req['cert_type'] === 'residency') $details['is_indigent'] = !empty($p['is_indigent']);

                $db->prepare(
                    "UPDATE certificate_requests SET first_name=?, middle_name=?, last_name=?, suffix=?, sex=?, date_of_birth=?,
                     civil_status=?, purok_id=?, sitio=?, contact_number=?, purpose=?, details=?, issue_date=? WHERE id=?"
                )->execute([
                    mb_substr($p['first_name'], 0, 80), ($p['middle_name'] ?? '') ?: null, mb_substr($p['last_name'], 0, 80),
                    ($p['suffix'] ?? '') ?: null, ($p['sex'] ?? '') ?: null, ($p['date_of_birth'] ?? '') ?: null,
                    ($p['civil_status'] ?? '') ?: null, (int)($p['purok_id'] ?? 0) ?: null, ($p['sitio'] ?? '') ?: null,
                    mb_substr($p['contact_number'] ?? $req['contact_number'], 0, 20),
                    $t['purpose'] ? (($p['purpose'] ?? '') ?: null) : null,
                    json_encode($details, JSON_UNESCAPED_UNICODE),
                    ($p['issue_date'] ?? '') ?: null,
                    $id,
                ]);
                logAudit('UPDATE', 'Certificates', "Updated details of {$ref}", $id);
                setFlash('success', 'Certificate details saved.');
                break;

            case 'delete':
                if (!isAdmin()) throw new RuntimeException('Only administrators can delete requests.');
                $db->prepare("DELETE FROM certificate_requests WHERE id=?")->execute([$id]);
                logAudit('DELETE', 'Certificates', "Deleted request {$ref}", $id);
                setFlash('success', "Request {$ref} deleted.");
                redirect(BASE_URL . 'admin/certificates.php');

            default:
                throw new RuntimeException('Unknown action.');
        }

        if ($notify && notifyCertificateRequest($id, $notify, $mailError) === false) {
            setFlash('warning', ($_SESSION['flash']['message'] ?? 'Done.') . ' However, the email to the requester could not be sent: ' . $mailError);
        }
    } catch (RuntimeException $e) {
        setFlash('error', $e->getMessage());
    } catch (Exception $e) {
        setFlash('error', 'Action failed: ' . $e->getMessage());
    }
    redirect($back);
}

/* ── Data for views ─────────────────────────────────────── */
$counts = array_fill_keys(array_keys($statuses), 0);
foreach ($db->query("SELECT status, COUNT(*) c FROM certificate_requests GROUP BY status") as $r) {
    $counts[$r['status']] = (int)$r['c'];
}

$req = null;
if ($action === 'view') {
    $req = getCertificateRequest($id);
    if (!$req) {
        setFlash('error', 'Request not found.');
        redirect(BASE_URL . 'admin/certificates.php');
    }
} else {
    $tab  = $_GET['status'] ?? 'pending';
    $ftyp = $_GET['type'] ?? '';
    $fq   = trim($_GET['q'] ?? '');
    [$pageNo, $offset] = pageParams();
    $where = []; $args = [];
    if ($tab !== 'all' && isset($statuses[$tab])) { $where[] = 'c.status = ?'; $args[] = $tab; }
    if (isset($types[$ftyp])) { $where[] = 'c.cert_type = ?'; $args[] = $ftyp; }
    if ($fq !== '') {
        $where[] = "(c.reference_no LIKE ? OR CONCAT(c.first_name, ' ', c.last_name) LIKE ? OR c.last_name LIKE ?)";
        array_push($args, ...array_fill(0, 3, '%' . $fq . '%'));
    }
    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $stmt = $db->prepare("SELECT COUNT(*) FROM certificate_requests c" . $whereSql);
    $stmt->execute($args);
    $totalRows = (int)$stmt->fetchColumn();
    $sql = "SELECT c.*, p.name AS purok_name FROM certificate_requests c LEFT JOIN puroks p ON p.id=c.purok_id"
         . $whereSql . " ORDER BY c.created_at DESC, c.id DESC LIMIT " . LIST_PER_PAGE . " OFFSET " . $offset;
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    $rows = $stmt->fetchAll();
}
$csrf = generateCsrfToken();
?>

<?php if ($action !== 'view'): ?>
<!-- ═════════════════ LIST ═════════════════ -->
<div class="page-head">
  <div>
    <h1 class="page-title">Certificate Requests</h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0">
      <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
      <li class="breadcrumb-item active">Certificates</li>
    </ol></nav>
  </div>
  <div class="d-flex gap-2">
    <a href="<?= BASE_URL ?>request-certificate.php" target="_blank" class="btn btn-outline-secondary btn-sm"><i class="fas fa-arrow-up-right-from-square"></i>Public form</a>
    <a href="<?= BASE_URL ?>request-certificate.php?walkin=1" class="btn btn-primary btn-sm"><i class="fas fa-plus"></i>New walk-in request</a>
  </div>
</div>

<!-- Summary -->
<div class="row g-3 mb-3">
  <?php foreach ([
      'pending'  => ['To review',        'fa-inbox',          'tone-amber'],
      'approved' => ['Awaiting payment', 'fa-receipt',        'tone-blue'],
      'paid'     => ['Ready to print',   'fa-print',          'tone-green'],
      'released' => ['Released',         'fa-circle-check',   'tone-slate'],
    ] as $k => [$lbl, $ic, $tone]): ?>
  <div class="col-6 col-xl-3">
    <a href="?status=<?= $k ?>" class="kpi kpi-compact text-decoration-none <?= $k === 'pending' && $counts[$k] > 0 ? 'is-attention' : '' ?>">
      <span class="kpi-icon <?= $tone ?>"><i class="fas <?= $ic ?>"></i></span>
      <div><span class="kpi-label"><?= $lbl ?></span><div class="kpi-value"><?= number_format($counts[$k]) ?></div></div>
    </a>
  </div>
  <?php endforeach; ?>
</div>

<div class="card">
  <div class="card-header flex-wrap gap-2 justify-content-between">
    <ul class="nav nav-tabs" aria-label="Request status">
      <?php foreach (['pending','approved','paid','released','rejected','all'] as $k):
        $lbl = $k === 'all' ? 'All' : $statuses[$k][0];
        $n   = $k === 'all' ? array_sum($counts) : $counts[$k]; ?>
      <li class="nav-item">
        <a data-spa class="nav-link <?= $tab === $k ? 'active' : '' ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?> href="?status=<?= $k ?><?= $ftyp ? '&type=' . urlencode($ftyp) : '' ?>">
          <?= $lbl ?> <span class="text-muted fw-normal ms-1"><?= $n ?></span>
        </a>
      </li>
      <?php endforeach; ?>
    </ul>
    <form method="GET" class="py-2 d-flex gap-2">
      <input type="hidden" name="status" value="<?= htmlspecialchars($tab) ?>">
      <input type="search" name="q" class="form-control form-control-sm" placeholder="Reference or name" value="<?= htmlspecialchars($fq) ?>" style="min-width:180px;">
      <select name="type" class="form-select form-select-sm" onchange="this.form.submit()" style="min-width:210px;">
        <option value="">All certificate types</option>
        <?php foreach ($types as $k => $t): ?>
          <option value="<?= $k ?>" <?= $ftyp === $k ? 'selected' : '' ?>><?= htmlspecialchars($t['short']) ?></option>
        <?php endforeach; ?>
      </select>
    </form>
  </div>
  <div class="card-body p-0">
    <?php if (empty($rows)): ?>
      <div class="empty-state">
        <div class="empty-icon"><i class="fas fa-file-circle-check"></i></div>
        <div class="empty-title">No requests here</div>
        <?= $tab === 'pending' ? 'New requests from residents will appear in this tab.' : 'Nothing matches this filter.' ?>
      </div>
    <?php else: ?>
    <table class="table table-hover datatable mb-0" data-server-paged>
      <thead><tr><th>Reference</th><th>Requester</th><th>Certificate</th><th>Submitted</th><th>Fee</th><th>Status</th><th class="text-end no-print">Actions</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $r): $st = $statuses[$r['status']] ?? [$r['status'], 'badge-status-draft']; ?>
        <tr>
          <td><code><?= htmlspecialchars($r['reference_no']) ?></code></td>
          <td>
            <div class="fw-600"><?= htmlspecialchars(trim($r['first_name'] . ' ' . $r['last_name'])) ?></div>
            <div class="text-muted" style="font-size:.76rem;"><?= htmlspecialchars(trim(($r['purok_name'] ?? '') . ' ' . ($r['sitio'] ?? ''))) ?></div>
          </td>
          <td><?= htmlspecialchars($types[$r['cert_type']]['short'] ?? $r['cert_type']) ?></td>
          <td class="text-muted" data-order="<?= $r['created_at'] ?>"><?= formatDate($r['created_at']) ?></td>
          <td class="tabular"><?= (float)$r['fee'] > 0 ? formatCurrency((float)$r['fee']) : '<span class="text-muted">Free</span>' ?></td>
          <td><span class="badge <?= $st[1] ?>"><?= $st[0] ?></span></td>
          <td class="text-end no-print">
            <?php if (in_array($r['status'], ['paid','released'], true)): ?>
              <a href="<?= BASE_URL ?>admin/certificate-print.php?id=<?= $r['id'] ?>" target="_blank" class="btn btn-primary btn-icon me-1" title="Print certificate"><i class="fas fa-print"></i></a>
            <?php endif; ?>
            <a href="?action=view&id=<?= $r['id'] ?>" class="btn btn-sm btn-outline-secondary"><?= $r['status'] === 'pending' ? 'Review' : 'Open' ?></a>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?= listFooter($totalRows, $pageNo) ?>
    <?php endif; ?>
  </div>
</div>

<?php else:
/* ═════════════════ VIEW ═════════════════ */
$t       = $types[$req['cert_type']] ?? ['name' => $req['cert_type'], 'short' => $req['cert_type'], 'purpose' => false, 'dob' => true, 'civil' => false];
$st      = $statuses[$req['status']] ?? [$req['status'], 'badge-status-draft', ''];
$d       = $req['details'];
$canEdit = !in_array($req['status'], ['released', 'rejected'], true);
$canPrint= in_array($req['status'], ['paid', 'released'], true);
$age     = certAge($req['date_of_birth']);
$puroks  = $db->query("SELECT id, name FROM puroks ORDER BY id")->fetchAll();

// Possible matching resident records (same first + last name)
$mstmt = $db->prepare("SELECT r.id, r.resident_no, r.first_name, r.middle_name, r.last_name, r.status, p.name AS purok
                       FROM residents r LEFT JOIN puroks p ON p.id=r.purok_id
                       WHERE r.last_name = ? AND r.first_name = ? LIMIT 5");
$mstmt->execute([$req['last_name'], $req['first_name']]);
$matches = $mstmt->fetchAll();
?>
<div class="page-head">
  <div>
    <h1 class="page-title d-flex align-items-center gap-2 flex-wrap">
      <?= htmlspecialchars($t['name']) ?>
      <span class="badge <?= $st[1] ?>" style="font-size:.75rem;"><?= $st[0] ?></span>
    </h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0">
      <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
      <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/certificates.php">Certificates</a></li>
      <li class="breadcrumb-item active"><?= htmlspecialchars($req['reference_no']) ?></li>
    </ol></nav>
  </div>
  <div class="d-flex gap-2">
    <a href="<?= BASE_URL ?>admin/certificates.php?status=<?= urlencode($req['status']) ?>" class="btn btn-outline-secondary btn-sm"><i class="fas fa-arrow-left"></i>Back</a>
    <?php if ($canPrint): ?>
      <a href="<?= BASE_URL ?>admin/certificate-print.php?id=<?= $req['id'] ?>" target="_blank" class="btn btn-primary btn-sm"><i class="fas fa-print"></i>Print certificate</a>
    <?php endif; ?>
  </div>
</div>

<div class="row g-3">
  <!-- Left: details -->
  <div class="col-xl-8">
    <div class="card mb-3">
      <div class="card-header justify-content-between">
        <div>Request Details<span class="card-subtitle">Submitted <?= formatDateTime($req['created_at']) ?></span></div>
        <?php if ($canEdit): ?>
          <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#editDetails"><i class="fas fa-pen"></i>Edit details</button>
        <?php endif; ?>
      </div>
      <div class="card-body">
        <dl class="detail-grid">
          <div><dt>Reference No.</dt><dd><code><?= htmlspecialchars($req['reference_no']) ?></code></dd></div>
          <div><dt>Certificate</dt><dd><?= htmlspecialchars($t['name']) ?></dd></div>
          <div><dt>Name on certificate</dt><dd class="fw-600"><?= htmlspecialchars(certNameFirst($req)) ?></dd></div>
          <?php if ($req['sex']): ?><div><dt>Sex</dt><dd><?= htmlspecialchars($req['sex']) ?></dd></div><?php endif; ?>
          <?php if ($req['date_of_birth']): ?><div><dt>Date of birth</dt><dd><?= formatDate($req['date_of_birth'], 'F j, Y') ?> <span class="text-muted">(<?= $age ?> yrs)</span></dd></div><?php endif; ?>
          <?php if ($req['civil_status']): ?><div><dt>Civil status</dt><dd><?= htmlspecialchars($req['civil_status']) ?></dd></div><?php endif; ?>
          <div><dt>Address</dt><dd><?= htmlspecialchars(certAddress($req) ?: 'N/A') ?></dd></div>
          <div><dt>Contact</dt><dd><?= htmlspecialchars($req['contact_number']) ?><?= $req['email'] ? '<br><span class="text-muted">' . htmlspecialchars($req['email']) . '</span>' : '' ?></dd></div>
          <?php if ($req['purpose']): ?><div class="span-2"><dt>Purpose</dt><dd><?= htmlspecialchars($req['purpose']) ?></dd></div><?php endif; ?>

          <?php if ($req['cert_type'] === 'residency'): ?>
            <div><dt>Place of birth</dt><dd><?= htmlspecialchars($d['place_of_birth'] ?? '') ?></dd></div>
            <div><dt>Indigent family</dt><dd><?= !empty($d['is_indigent']) ? 'Yes' : 'No' ?></dd></div>
            <div><dt>Father's name</dt><dd><?= htmlspecialchars(($d['father_name'] ?? '') ?: ' - ') ?></dd></div>
            <div><dt>Mother's name</dt><dd><?= htmlspecialchars($d['mother_name'] ?? '') ?></dd></div>
          <?php elseif ($req['cert_type'] === 'cohabitation'): ?>
            <div><dt>Partner</dt><dd class="fw-600"><?= htmlspecialchars(certNameFirst(['first_name' => $d['partner_first'] ?? '', 'middle_name' => $d['partner_middle'] ?? '', 'last_name' => $d['partner_last'] ?? ''])) ?></dd></div>
            <div><dt>Living together since</dt><dd><?= (int)($d['since_year'] ?? 0) ?></dd></div>
          <?php elseif ($req['cert_type'] === 'ftj'): ?>
            <div><dt>Education</dt><dd><?= htmlspecialchars($d['education'] ?? '') ?></dd></div>
            <div><dt>Course</dt><dd><?= htmlspecialchars(($d['course'] ?? '') ?: ' - ') ?></dd></div>
            <div><dt>Residency</dt><dd><?= (int)($d['residency_length'] ?? 0) ?> <?= htmlspecialchars($d['residency_unit'] ?? 'years') ?></dd></div>
            <div><dt>JobStart beneficiary</dt><dd><?= ($d['jobstart'] ?? 'no') === 'yes' ? 'Yes' : 'No' ?></dd></div>
          <?php endif; ?>
          <div><dt>Issue date</dt><dd><?= $req['issue_date'] ? formatDate($req['issue_date'], 'F j, Y') : '<span class="text-muted">Date of printing</span>' ?></dd></div>
        </dl>
      </div>

      <?php if ($canEdit): ?>
      <!-- Edit form -->
      <div class="collapse border-top" id="editDetails">
        <div class="card-body" style="background:var(--bg-light);">
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="id" value="<?= $req['id'] ?>">
            <input type="hidden" name="do" value="update">
            <div class="row g-3">
              <div class="col-md-4"><label class="form-label">First name</label><input name="first_name" class="form-control" value="<?= htmlspecialchars($req['first_name']) ?>" required></div>
              <div class="col-md-3"><label class="form-label">Middle name</label><input name="middle_name" class="form-control" value="<?= htmlspecialchars($req['middle_name'] ?? '') ?>"></div>
              <div class="col-md-3"><label class="form-label">Last name</label><input name="last_name" class="form-control" value="<?= htmlspecialchars($req['last_name']) ?>" required></div>
              <div class="col-md-2"><label class="form-label">Suffix</label><input name="suffix" class="form-control" value="<?= htmlspecialchars($req['suffix'] ?? '') ?>"></div>
              <div class="col-md-3"><label class="form-label">Sex</label>
                <select name="sex" class="form-select"><option value=""> - </option><?php foreach (['Male','Female'] as $s): ?><option <?= $req['sex'] === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
              <div class="col-md-3"><label class="form-label">Date of birth</label><input type="date" name="date_of_birth" class="form-control" value="<?= htmlspecialchars($req['date_of_birth'] ?? '') ?>"></div>
              <div class="col-md-3"><label class="form-label">Civil status</label>
                <select name="civil_status" class="form-select"><option value=""> - </option><?php foreach (['Single','Married','Widowed','Separated'] as $s): ?><option <?= $req['civil_status'] === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
              <div class="col-md-3"><label class="form-label">Contact number</label><input name="contact_number" class="form-control" value="<?= htmlspecialchars($req['contact_number']) ?>"></div>
              <div class="col-md-3"><label class="form-label">Purok</label>
                <select name="purok_id" class="form-select"><?php foreach ($puroks as $p): ?><option value="<?= $p['id'] ?>" <?= (int)$req['purok_id'] === (int)$p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?></option><?php endforeach; ?></select></div>
              <div class="col-md-5"><label class="form-label">Sitio / street</label><input name="sitio" class="form-control" value="<?= htmlspecialchars($req['sitio'] ?? '') ?>"></div>
              <div class="col-md-4"><label class="form-label">Issue date</label><input type="date" name="issue_date" class="form-control" value="<?= htmlspecialchars($req['issue_date'] ?? '') ?>"><div class="form-text">Leave blank to use the printing date.</div></div>
              <?php if ($t['purpose']): ?>
              <div class="col-12"><label class="form-label">Purpose</label><input name="purpose" class="form-control" value="<?= htmlspecialchars($req['purpose'] ?? '') ?>"></div>
              <?php endif; ?>

              <?php if ($req['cert_type'] === 'residency'): ?>
                <div class="col-md-6"><label class="form-label">Place of birth</label><input name="place_of_birth" class="form-control" value="<?= htmlspecialchars($d['place_of_birth'] ?? '') ?>"></div>
                <div class="col-md-6 d-flex align-items-end"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="is_indigent" id="ed_ind" <?= !empty($d['is_indigent']) ? 'checked' : '' ?>><label class="form-check-label" for="ed_ind">Belongs to indigent families</label></div></div>
                <div class="col-md-6"><label class="form-label">Father's name</label><input name="father_name" class="form-control" value="<?= htmlspecialchars($d['father_name'] ?? '') ?>"></div>
                <div class="col-md-6"><label class="form-label">Mother's name</label><input name="mother_name" class="form-control" value="<?= htmlspecialchars($d['mother_name'] ?? '') ?>"></div>
              <?php elseif ($req['cert_type'] === 'cohabitation'): ?>
                <div class="col-md-4"><label class="form-label">Partner first name</label><input name="partner_first" class="form-control" value="<?= htmlspecialchars($d['partner_first'] ?? '') ?>"></div>
                <div class="col-md-3"><label class="form-label">Partner middle name</label><input name="partner_middle" class="form-control" value="<?= htmlspecialchars($d['partner_middle'] ?? '') ?>"></div>
                <div class="col-md-3"><label class="form-label">Partner last name</label><input name="partner_last" class="form-control" value="<?= htmlspecialchars($d['partner_last'] ?? '') ?>"></div>
                <div class="col-md-2"><label class="form-label">Since</label><input type="number" name="since_year" class="form-control" value="<?= (int)($d['since_year'] ?? 0) ?>"></div>
              <?php elseif ($req['cert_type'] === 'ftj'): ?>
                <div class="col-md-4"><label class="form-label">Education</label><input name="education" class="form-control" value="<?= htmlspecialchars($d['education'] ?? '') ?>"></div>
                <div class="col-md-4"><label class="form-label">Course</label><input name="course" class="form-control" value="<?= htmlspecialchars($d['course'] ?? '') ?>"></div>
                <div class="col-md-2"><label class="form-label">Residency</label><input type="number" name="residency_length" class="form-control" value="<?= (int)($d['residency_length'] ?? 0) ?>"></div>
                <div class="col-md-2"><label class="form-label">Unit</label><select name="residency_unit" class="form-select"><?php foreach (['years','months'] as $u): ?><option <?= ($d['residency_unit'] ?? 'years') === $u ? 'selected' : '' ?>><?= $u ?></option><?php endforeach; ?></select></div>
                <div class="col-md-4"><label class="form-label">JobStart beneficiary</label><select name="jobstart" class="form-select"><option value="no" <?= ($d['jobstart'] ?? 'no') === 'no' ? 'selected' : '' ?>>No</option><option value="yes" <?= ($d['jobstart'] ?? '') === 'yes' ? 'selected' : '' ?>>Yes</option></select></div>
              <?php endif; ?>
            </div>
            <div class="d-flex justify-content-end gap-2 mt-3">
              <button type="button" class="btn btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#editDetails">Cancel</button>
              <button type="submit" class="btn btn-primary">Save details</button>
            </div>
          </form>
        </div>
      </div>
      <?php endif; ?>
    </div>

    <!-- Matching resident records -->
    <div class="card">
      <div class="card-header">Resident Record Check<span class="card-subtitle ms-2 mt-0">Registered residents with the same name</span></div>
      <div class="card-body p-0">
        <?php if (empty($matches)): ?>
          <div class="d-flex align-items-center gap-2 px-4 py-3 text-muted" style="font-size:.85rem;">
            <i class="fas fa-circle-info"></i> No registered resident named "<?= htmlspecialchars($req['first_name'] . ' ' . $req['last_name']) ?>". Verify the requester's identity at the counter.
          </div>
        <?php else: ?>
          <table class="table mb-0">
            <thead><tr><th>Resident No.</th><th>Name</th><th>Purok</th><th>Status</th><th></th></tr></thead>
            <tbody>
              <?php foreach ($matches as $m): ?>
              <tr>
                <td><code><?= htmlspecialchars($m['resident_no']) ?></code></td>
                <td class="fw-600"><?= htmlspecialchars(trim($m['first_name'] . ' ' . $m['middle_name'] . ' ' . $m['last_name'])) ?></td>
                <td class="text-muted"><?= htmlspecialchars($m['purok'] ?? 'N/A') ?></td>
                <td><span class="badge badge-status-<?= htmlspecialchars($m['status']) ?>"><?= ucfirst($m['status']) ?></span></td>
                <td class="text-end"><a href="<?= BASE_URL ?>admin/residents.php?action=view&id=<?= $m['id'] ?>" class="btn btn-sm btn-outline-secondary">View</a></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Right: status + actions -->
  <div class="col-xl-4">
    <div class="card mb-3">
      <div class="card-header">Processing</div>
      <div class="card-body">
        <p class="text-muted mb-3" style="font-size:.85rem;"><?= htmlspecialchars($st[2]) ?></p>

        <?php if ($req['status'] === 'pending'): ?>
          <form method="POST" class="mb-3">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="id" value="<?= $req['id'] ?>">
            <input type="hidden" name="do" value="approve">
            <label class="form-label">Certificate fee</label>
            <div class="input-group mb-2">
              <span class="input-group-text">&#8369;</span>
              <input type="number" name="fee" class="form-control" step="0.01" min="0" value="<?= number_format((float)$req['fee'], 2, '.', '') ?>">
            </div>
            <div class="form-text mb-3">Set to 0 for free certificates. They skip the payment step.</div>
            <button type="submit" class="btn btn-primary w-100" data-confirm="Approve this request?">Approve request</button>
          </form>
        <?php endif; ?>

        <?php if ($req['status'] === 'approved'): ?>
          <div class="pay-due mb-3">
            <span>Amount due</span>
            <strong><?= formatCurrency((float)$req['fee']) ?></strong>
          </div>
          <form method="POST" class="mb-3">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="id" value="<?= $req['id'] ?>">
            <input type="hidden" name="do" value="pay">
            <div class="mb-2">
              <label class="form-label">OR number <span class="text-danger">*</span></label>
              <input type="text" name="or_number" class="form-control" required maxlength="50" placeholder="Official Receipt No.">
            </div>
            <div class="mb-3">
              <label class="form-label">Amount received</label>
              <div class="input-group">
                <span class="input-group-text">&#8369;</span>
                <input type="number" name="amount_paid" class="form-control" step="0.01" min="0" value="<?= number_format((float)$req['fee'], 2, '.', '') ?>" required>
              </div>
            </div>
            <button type="submit" class="btn btn-success w-100">Record payment</button>
          </form>
          <?php if (mayaEnabled()): ?>
          <form method="POST" class="mb-3">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="id" value="<?= $req['id'] ?>">
            <input type="hidden" name="do" value="maya_check">
            <button type="submit" class="btn btn-outline-secondary w-100"><i class="fas fa-wallet"></i>Check Maya payment</button>
            <div class="form-text">The resident can also pay this online. Use this if they say they paid with Maya.</div>
          </form>
          <?php endif; ?>
        <?php endif; ?>

        <?php if ($req['status'] === 'paid'): ?>
          <a href="<?= BASE_URL ?>admin/certificate-print.php?id=<?= $req['id'] ?>" target="_blank" class="btn btn-primary w-100 mb-2"><i class="fas fa-print"></i>Print certificate</a>
          <?php if ($req['cert_type'] === 'ftj'): ?>
            <a href="<?= BASE_URL ?>admin/certificate-print.php?id=<?= $req['id'] ?>&page=form" target="_blank" class="btn btn-outline-secondary w-100 mb-2"><i class="fas fa-file-lines"></i>Print application form</a>
            <a href="<?= BASE_URL ?>admin/certificate-print.php?id=<?= $req['id'] ?>&page=oath" target="_blank" class="btn btn-outline-secondary w-100 mb-2"><i class="fas fa-file-signature"></i>Print oath of undertaking</a>
          <?php endif; ?>
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="id" value="<?= $req['id'] ?>">
            <input type="hidden" name="do" value="release">
            <button type="submit" class="btn btn-outline-secondary w-100" data-confirm="Mark this certificate as released to the requester?">Mark as released</button>
          </form>
          <?php if ($req['printed_at']): ?><div class="form-text text-center mt-2">Last printed <?= formatDateTime($req['printed_at']) ?></div><?php endif; ?>
        <?php endif; ?>

        <?php if ($req['status'] === 'released'): ?>
          <a href="<?= BASE_URL ?>admin/certificate-print.php?id=<?= $req['id'] ?>" target="_blank" class="btn btn-outline-secondary w-100"><i class="fas fa-print"></i>Reprint certificate</a>
        <?php endif; ?>

        <?php if (in_array($req['status'], ['pending', 'approved'], true)): ?>
          <hr>
          <button class="btn btn-outline-danger w-100" type="button" data-bs-toggle="collapse" data-bs-target="#rejectBox">Reject request</button>
          <div class="collapse mt-2" id="rejectBox">
            <form method="POST">
              <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
              <input type="hidden" name="id" value="<?= $req['id'] ?>">
              <input type="hidden" name="do" value="reject">
              <textarea name="remarks" class="form-control mb-2" rows="3" required placeholder="Reason (shown to the requester when tracking)"></textarea>
              <button type="submit" class="btn btn-danger w-100">Confirm rejection</button>
            </form>
          </div>
        <?php endif; ?>

        <?php if ($req['status'] === 'rejected' && $req['remarks']): ?>
          <div class="alert alert-danger mb-0"><strong>Reason:</strong> <?= htmlspecialchars($req['remarks']) ?></div>
        <?php endif; ?>
      </div>
    </div>

    <!-- Timeline -->
    <div class="card">
      <div class="card-header">History</div>
      <div class="card-body">
        <ul class="mini-timeline">
          <li class="done"><span>Submitted</span><small><?= formatDateTime($req['created_at']) ?></small></li>
          <?php if ($req['approved_at']): ?><li class="done"><span>Approved<?= (float)$req['fee'] > 0 ? ' &middot; fee ' . formatCurrency((float)$req['fee']) : ' &middot; no fee' ?></span><small><?= formatDateTime($req['approved_at']) ?></small></li><?php endif; ?>
          <?php if ($req['paid_at'] && (float)$req['fee'] > 0): ?><li class="done"><span>Paid <?= formatCurrency((float)$req['amount_paid']) ?> &middot; <?= onlinePaymentLabel($req['payment_method'] ?? null) !== '' ? 'online via ' . onlinePaymentLabel($req['payment_method']) . ' &middot; ' . htmlspecialchars($req['or_number']) : 'OR ' . htmlspecialchars($req['or_number']) ?></span><small><?= formatDateTime($req['paid_at']) ?></small></li><?php endif; ?>
          <?php if ($req['printed_at']): ?><li class="done"><span>Printed</span><small><?= formatDateTime($req['printed_at']) ?></small></li><?php endif; ?>
          <?php if ($req['released_at']): ?><li class="done"><span>Released</span><small><?= formatDateTime($req['released_at']) ?></small></li><?php endif; ?>
          <?php if ($req['status'] === 'rejected'): ?><li class="rejected"><span>Rejected</span><small><?= formatDateTime($req['updated_at']) ?></small></li><?php endif; ?>
        </ul>
        <?php if ($req['processed_by_name']): ?><div class="form-text mt-2">Last processed by <?= htmlspecialchars($req['processed_by_name']) ?></div><?php endif; ?>
      </div>
    </div>

    <?php if (isAdmin()): ?>
    <form method="POST" class="mt-3 text-center">
      <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
      <input type="hidden" name="id" value="<?= $req['id'] ?>">
      <input type="hidden" name="do" value="delete">
      <button type="submit" class="btn btn-link text-danger btn-sm" data-confirm="Permanently delete request <?= htmlspecialchars($req['reference_no']) ?>?">Delete request</button>
    </form>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
