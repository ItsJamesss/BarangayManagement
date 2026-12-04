<?php
/**
 * DocuNest - Public Certificate Request
 * Residents request a barangay certificate online and receive a reference number.
 * Staff can also use this form for walk-in requests (?walkin=1 while signed in).
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/certificates.php';
require_once __DIR__ . '/includes/resident-auth.php';
require_once __DIR__ . '/includes/paymongo.php';

$settings     = getSettings();
$barangayName = $settings['barangay_name'] ?? 'Barangay Mahayahay';
$systemName   = $settings['system_name']   ?? 'DocuNest';
$types        = certificateTypes();
$isWalkin     = isLoggedIn() && isset($_GET['walkin']) && !isCloudNode();

$puroks = [];
try {
    ensureCertificateSchema();
    $puroks = getDB()->query("SELECT id, name FROM puroks ORDER BY id")->fetchAll();
} catch (Exception $e) {}

$errors   = [];
$f        = [];      // submitted values (for re-filling the form)
$selected = $_GET['type'] ?? '';

// Requesting for a family member (My Family): only members this account manages
$forMember = null;
$forId = (int)($_POST['for_resident'] ?? $_GET['for'] ?? 0);
if ($forId && !$isWalkin && ($acc = currentResidentAccount())) {
    require_once __DIR__ . '/includes/family.php';
    $forMember = familyManagedMember((int)$acc['resident_id'], $forId);
    if (!$forMember) {
        setFlash('error', 'You can only request certificates for family members you manage.');
        redirect(BASE_URL . 'resident/family.php');
    }
}
// Identity fields come from the family member's official record, never from the form
$memberIdentity = fn(array $m) => array_filter([
    'first_name'    => $m['first_name'],          'middle_name'  => $m['middle_name'] ?? '',
    'last_name'     => $m['last_name'],           'suffix'       => $m['suffix'] ?? '',
    'sex'           => in_array($m['gender'], ['Male', 'Female'], true) ? $m['gender'] : '',
    'date_of_birth' => $m['date_of_birth'] ?? '', 'civil_status' => $m['civil_status'] ?? '',
    'purok_id'      => $m['purok_id'] ?? '',
], fn($v) => (string)$v !== '');   // a blank on record stays editable

// Signed-in resident: start the form from their linked resident record
if ($forMember && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $f = $memberIdentity($forMember) + [
        'contact_number' => $forMember['contact_number'] ?: ($acc['contact_number'] ?? ''),
        'email'          => $acc['email'] ?? '',
    ];
} elseif ($_SERVER['REQUEST_METHOD'] !== 'POST' && !$isWalkin && ($acc = currentResidentAccount())) {
    $f = ['contact_number' => $acc['contact_number'] ?? '', 'email' => $acc['email'] ?? ''];
    if ($acc['resident_id']) {
        $st = getDB()->prepare("SELECT * FROM residents WHERE id = ?");
        $st->execute([$acc['resident_id']]);
        if ($r = $st->fetch()) {
            $f = [
                'first_name'     => $r['first_name'],     'middle_name'   => $r['middle_name'] ?? '',
                'last_name'      => $r['last_name'],      'suffix'        => $r['suffix'] ?? '',
                'sex'            => in_array($r['gender'], ['Male', 'Female'], true) ? $r['gender'] : '',
                'date_of_birth'  => $r['date_of_birth'] ?? '', 'civil_status' => $r['civil_status'] ?? '',
                'purok_id'       => $r['purok_id'] ?? '',
                'contact_number' => $r['contact_number'] ?: ($acc['contact_number'] ?? ''),
                'email'          => $r['email'] ?: ($acc['email'] ?? ''),
            ];
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $f = array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST);
    if ($forMember) $f = $memberIdentity($forMember) + $f;
    $selected = $f['cert_type'] ?? '';
    $type = certificateType($selected);

    if (!verifyCsrfToken($f['csrf_token'] ?? '')) {
        $errors[] = 'Security token mismatch. Please reload the page and try again.';
    }
    if (!$isWalkin && isset($_SESSION['cert_req_at']) && time() - $_SESSION['cert_req_at'] < 60) {
        $errors[] = 'You just submitted a request. Please wait a minute before sending another.';
    }
    if (!$type) {
        $errors[] = 'Please choose the certificate you need.';
    }

    if (empty($errors)) {
        // Common fields
        if (($f['first_name'] ?? '') === '') $errors[] = 'First name is required.';
        if (($f['last_name'] ?? '') === '')  $errors[] = 'Last name is required.';
        if ($selected !== 'cohabitation' && !in_array($f['sex'] ?? '', ['Male','Female'], true)) $errors[] = 'Please select sex.';
        if ((int)($f['purok_id'] ?? 0) <= 0) $errors[] = 'Please select your purok.';
        if (strlen(normalizePhone($f['contact_number'] ?? '')) < 7) $errors[] = 'A valid contact number is required.';
        if (($f['email'] ?? '') !== '' && !filter_var($f['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Please enter a valid email address.';
        if ($type['dob']) {
            if (($f['date_of_birth'] ?? '') === '' || !isValidDate($f['date_of_birth'])) $errors[] = 'A valid date of birth is required.';
            elseif ($f['date_of_birth'] > date('Y-m-d')) $errors[] = 'Date of birth cannot be in the future.';
        }
        if ($type['civil'] && ($f['civil_status'] ?? '') === '') $errors[] = 'Please select civil status.';
        if ($type['purpose'] && ($f['purpose'] ?? '') === '') $errors[] = 'Please state the purpose of the certificate.';

        // Type-specific details
        $details = [];
        switch ($selected) {
            case 'residency':
                if (($f['place_of_birth'] ?? '') === '') $errors[] = 'Place of birth is required.';
                if (($f['mother_name'] ?? '') === '')    $errors[] = "Mother's name is required.";
                $details = [
                    'place_of_birth' => $f['place_of_birth'] ?? '',
                    'father_name'    => $f['father_name'] ?? '',
                    'mother_name'    => $f['mother_name'] ?? '',
                    'is_indigent'    => !empty($f['is_indigent']),
                ];
                break;
            case 'cohabitation':
                $year = (int)($f['since_year'] ?? 0);
                if (($f['partner_first'] ?? '') === '' || ($f['partner_last'] ?? '') === '') $errors[] = "Partner's first and last name are required.";
                if ($year < 1950 || $year > (int)date('Y')) $errors[] = 'Please enter the year you started living together.';
                $details = [
                    'partner_first'  => $f['partner_first'] ?? '',
                    'partner_middle' => $f['partner_middle'] ?? '',
                    'partner_last'   => $f['partner_last'] ?? '',
                    'since_year'     => $year,
                ];
                break;
            case 'ftj':
                $len = (int)($f['residency_length'] ?? 0);
                if (($f['education'] ?? '') === '') $errors[] = 'Educational attainment is required.';
                if ($len <= 0) $errors[] = 'Please enter how long you have lived at your address.';
                if (!in_array($f['jobstart'] ?? '', ['yes','no'], true)) $errors[] = 'Please answer the JobStart question.';
                $details = [
                    'education'        => $f['education'] ?? '',
                    'course'           => $f['course'] ?? '',
                    'residency_length' => $len,
                    'residency_unit'   => ($f['residency_unit'] ?? 'years') === 'months' ? 'months' : 'years',
                    'jobstart'         => $f['jobstart'] ?? 'no',
                ];
                break;
        }
    }

    if (empty($errors)) {
        try {
            $db  = getDB();
            $ref = generateCertificateRef();
            // On the cloud copy, requests wait in the inbox until the barangay hall pulls them
            $target = isCloudNode() ? 'tmp_cloud_request' : 'certificate_requests';
            if (isCloudNode()) {
                $db->exec("CREATE TEMPORARY TABLE IF NOT EXISTS tmp_cloud_request LIKE certificate_requests");
            }
            $stmt = $db->prepare(
                "INSERT INTO {$target}
                 (reference_no, cert_type, first_name, middle_name, last_name, suffix, sex, date_of_birth, civil_status,
                  purok_id, sitio, contact_number, email, purpose, details, fee, status)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, 'pending')"
            );
            $stmt->execute([
                $ref, $selected,
                mb_substr($f['first_name'], 0, 80), mb_substr($f['middle_name'] ?? '', 0, 80) ?: null,
                mb_substr($f['last_name'], 0, 80),  ($f['suffix'] ?? '') ?: null,
                ($f['sex'] ?? '') ?: null,
                $type['dob'] && !empty($f['date_of_birth']) ? $f['date_of_birth'] : null,
                $type['civil'] ? ($f['civil_status'] ?? null) : null,
                (int)$f['purok_id'], mb_substr($f['sitio'] ?? '', 0, 120) ?: null,
                mb_substr($f['contact_number'], 0, 20), ($f['email'] ?? '') ?: null,
                $type['purpose'] ? mb_substr($f['purpose'], 0, 255) : null,
                json_encode($details, JSON_UNESCAPED_UNICODE),
                certificateFee($selected),
            ]);
            $newId = (int)$db->lastInsertId();

            if (isCloudNode()) {
                $row = $db->query("SELECT * FROM tmp_cloud_request WHERE id = {$newId}")->fetch();
                unset($row['id']);
                $row['created_at'] = date('Y-m-d H:i:s');
                $db->prepare("INSERT INTO cloud_inbox (reference_no, kind, payload) VALUES (?, 'certificate', ?)")
                   ->execute([$ref, json_encode($row, JSON_UNESCAPED_UNICODE)]);
                $isWalkin = false;
            }

            // Confirmation email when an address is on file. A failure is logged and the request still stands.
            require_once __DIR__ . '/includes/notifications.php';
            notifyCertificateRequest(isCloudNode() ? $row : $newId, 'submitted');
            if (!$isWalkin) notifyStaffNewCertificate(isCloudNode() ? $row : $newId);   // staff entered walk-ins themselves

            if ($isWalkin) {
                require_once __DIR__ . '/includes/audit.php';
                logAudit('CREATE', 'Certificates', "Walk-in request {$ref} ({$type['name']})", $newId);
                setFlash('success', "Walk-in request {$ref} created.");
                redirect(BASE_URL . 'admin/certificates.php?action=view&id=' . $newId);
            }

            // Show it on the resident's dashboard when they are signed in, and go back there
            residentRecordRequest($ref);
            if ($forMember) {
                require_once __DIR__ . '/includes/audit.php';
                logAudit('CREATE', 'Family', "Requested {$type['name']} ({$ref}) for family member {$forMember['resident_no']}", $newId);
                $fee = certificateFee($selected);
                setFlash('success', "Request for {$forMember['first_name']}'s {$type['name']} was submitted. Reference number: {$ref}."
                    . ($fee > 0 ? ' Fee: ' . formatCurrency($fee) . ', payable once approved.' : '') . ' Track it under My Requests.');
                redirect(BASE_URL . 'resident/family.php');
            }
            if (isResidentLoggedIn()) {
                $fee = certificateFee($selected);
                setFlash('success', "Your request for {$type['name']} was submitted. Reference number: {$ref}."
                    . ($fee > 0 ? ' Fee: ' . formatCurrency($fee) . (onlinePaymentEnabled() ? ', payable online or at the barangay hall once approved.' : ', payable at the barangay hall once approved.') : ''));
                redirect(BASE_URL . 'resident/dashboard.php');
            }

            // Signed-in staff who used the public form go back to the admin dashboard
            if (isLoggedIn() && !isCloudNode()) {
                setFlash('success', "Request for {$type['name']} was submitted. Reference number: {$ref}.");
                redirect(BASE_URL . 'admin/dashboard.php');
            }

            // Back to the portal home, which shows the reference number in a confirmation dialog
            $_SESSION['cert_req_at'] = time();
            $_SESSION['cert_submitted'] = [
                'ref'  => $ref,
                'name' => $type['name'],
                'fee'  => certificateFee($selected),
            ];
            redirect(BASE_URL . '?requested=1');
        } catch (Exception $e) {
            $errors[] = 'Your request could not be saved. Please try again later.';
        }
    }
}

$csrf = generateCsrfToken();
$v = fn($k, $d = '') => htmlspecialchars((string)($f[$k] ?? $d));
$isResident = isResidentLoggedIn();
$initialStep = 1;
if (!empty($errors)) {
    $initialStep = 2;
    $step3Keywords = ['purpose', 'Place of birth', "Mother's name", "Partner's first", 'started living together', 'Educational attainment', 'lived at your address', 'JobStart'];
    foreach ($errors as $err) {
        if (str_contains($err, 'choose the certificate')) {
            $initialStep = 1;
            break;
        }
        foreach ($step3Keywords as $kw) {
            if (stripos($err, $kw) !== false) {
                $initialStep = 3;
                break 2;
            }
        }
    }
} elseif (!empty($selected)) {
    $initialStep = 2;
}
?>
<style>
  /* Ensure page fits viewport cleanly without scrolling */
  .app-footer { display: none !important; }
  .page-content { padding: 12px 20px !important; }

  /* Wizard Container & Cards */
  .form-card {
    background: #fff;
    border: 1px solid #E2E8F0;
    border-radius: 12px;
    margin-bottom: 10px;
    box-shadow: 0 1px 3px rgba(0,0,0,.03);
  }
  .form-card .section-title {
    padding: 8px 14px;
    border-bottom: 1px solid #F1F5F9;
    font-weight: 600;
    font-size: 0.88rem;
    display: flex;
    align-items: center;
    gap: 10px;
  }
  .form-card .section-title .step {
    width: 24px;
    height: 24px;
    border-radius: 50%;
    background: #EFF6FF;
    color: #1D4ED8;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: .78rem;
    font-weight: 700;
  }
  .form-card .section-title small {
    display: block;
    font-size: .72rem;
    font-weight: 400;
    color: #64748B;
  }
  .form-card .section-body { padding: 12px 14px; }
  
  .type-option {
    display: flex; align-items: center; gap: 10px;
    padding: 8px 12px; border: 1px solid #E2E8F0;
    border-radius: 10px; cursor: pointer; background: #fff;
    transition: all .15s ease;
    height: 100%;
  }
  .type-option:hover { border-color: #CBD5E1; background: #F8FAFC; }
  .type-option:has(input:checked) {
    border-color: #1D4ED8; background: #EFF6FF;
    box-shadow: 0 0 0 2px rgba(29, 78, 216, .15);
  }
  .type-option .type-icon {
    width: 32px; height: 32px; border-radius: 8px;
    background: #F1F5F9; color: #1D4ED8;
    display: inline-flex; align-items: center; justify-content: center;
    font-size: 0.9rem; flex-shrink: 0;
  }
  .type-option:has(input:checked) .type-icon {
    background: #1D4ED8; color: #fff;
  }
  .type-option .type-name { font-size: 0.85rem; font-weight: 600; display: block; }
  .type-option .type-desc { font-size: 0.72rem; line-height: 1.25; color: #64748B; display: block; margin-top: 1px; }
  .type-option .type-fee { font-size: 0.8rem; font-weight: 700; padding: 2px 8px; border-radius: 6px; background: #F1F5F9; color: #0F172A; }
  .type-option:has(input:checked) .type-fee { background: #DBEAFE; color: #1D4ED8; }

  .form-actions {
    background: #fff; border: 1px solid #E2E8F0;
    border-radius: 12px; padding: 10px 14px;
    display: flex; align-items: center; justify-content: flex-end; gap: 8px;
    box-shadow: 0 1px 3px rgba(0,0,0,.03);
  }
  .form-actions .btn {
    padding: 6px 14px; font-size: 0.85rem; font-weight: 600;
  }

  /* Compact form fields for step 2 & 3 */
  #certForm .form-control, #certForm .form-select {
    padding: 6px 10px; font-size: 0.85rem; height: 36px;
    border-radius: 8px;
  }
  #certForm .form-label {
    font-size: 0.78rem; font-weight: 600; margin-bottom: 2px; color: #334155;
  }
  #certForm .form-text { font-size: 0.7rem; margin-top: 1px; }

  /* Stepper Navigation */
  .wizard-stepper-wrap {
    margin-bottom: 12px;
  }
  .wizard-stepper {
    display: flex;
    align-items: center;
    justify-content: space-between;
    position: relative;
    padding: 0 12px;
    max-width: 500px;
    margin: 0 auto;
  }
  .wizard-stepper-track {
    position: absolute;
    top: 14px;
    left: 45px;
    right: 45px;
    height: 2px;
    background: #E2E8F0;
    z-index: 1;
  }
  .wizard-stepper-progress {
    position: absolute;
    top: 14px;
    left: 45px;
    height: 2px;
    background: #1D4ED8;
    z-index: 2;
    transition: width 0.3s ease;
    width: 0%;
  }
  .wizard-step-node {
    position: relative;
    z-index: 3;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4px;
    background: none;
    border: none;
    padding: 0;
    cursor: pointer;
  }
  .wizard-step-node:disabled {
    cursor: not-allowed;
    opacity: 0.6;
  }
  .wizard-step-pill {
    width: 28px;
    height: 28px;
    border-radius: 50%;
    background: #FFFFFF;
    border: 2px solid #CBD5E1;
    color: #64748B;
    font-weight: 700;
    font-size: 0.8rem;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: all 0.2s ease;
  }
  .wizard-step-node.active .wizard-step-pill {
    background: #1D4ED8;
    border-color: #1D4ED8;
    color: #FFFFFF;
    box-shadow: 0 0 0 3px rgba(29, 78, 216, 0.18);
  }
  .wizard-step-node.completed .wizard-step-pill {
    background: #10B981;
    border-color: #10B981;
    color: #FFFFFF;
  }
  .wizard-step-text {
    font-size: 0.75rem;
    font-weight: 600;
    color: #64748B;
    transition: color 0.2s ease;
    text-align: center;
    white-space: nowrap;
  }
  .wizard-step-node.active .wizard-step-text {
    color: #1D4ED8;
    font-weight: 700;
  }
  .wizard-step-node.completed .wizard-step-text {
    color: #10B981;
  }
  .wizard-page {
    display: none;
    animation: fadeInWizard .2s ease-in-out;
  }
  .wizard-page.active {
    display: block;
  }
  @keyframes fadeInWizard {
    from { opacity: 0; transform: translateY(4px); }
    to { opacity: 1; transform: translateY(0); }
  }
  @media (max-width: 576px) {
    .wizard-stepper-track, .wizard-stepper-progress { left: 25px; right: 25px; }
    .wizard-step-text { font-size: 0.68rem; }
    .wizard-step-pill { width: 24px; height: 24px; font-size: 0.72rem; }
  }
</style>

<?php if ($isResident): ?>
  <?php 
    $page_title = 'Request Certificate';
    require_once __DIR__ . '/resident/includes/sidebar.php'; 
  ?>
  <link rel="stylesheet" href="<?= asset('assets/css/public.css') ?>">

  <div class="dash">
    <div class="dash-section-head mb-2 pb-0">
      <div>
        <h4 class="mb-0 fw-bold">Request a Certificate</h4>
        <p class="text-muted small mb-0">Submit your request online, then <?= onlinePaymentEnabled() ? 'pay online once approved and claim' : 'pay and claim' ?> at the barangay hall. <a href="<?= BASE_URL ?>resident/requests.php" class="text-primary fw-semibold">View your requests</a>.</p>
      </div>
      <a href="<?= BASE_URL ?>resident/dashboard.php" class="d-btn d-btn-outline py-1 px-3" style="min-height:34px;font-size:0.82rem;">
        <i class="fas fa-arrow-left me-1"></i> Dashboard
      </a>
    </div>

    <div class="row">
      <div class="col-xl-9 col-lg-10">

        <?php if ($forMember): ?>
          <div class="alert alert-primary d-flex gap-2 align-items-start mb-3">
            <i class="fas fa-people-roof mt-1"></i>
            <div class="flex-grow-1">
              <strong>Requesting for <?= htmlspecialchars(trim($forMember['first_name'] . ' ' . $forMember['last_name'])) ?></strong>
              <span class="text-muted">(<?= htmlspecialchars($forMember['role']) ?><?= $forMember['age'] !== null ? ', ' . (int)$forMember['age'] . ' yrs' : '' ?>)</span><br>
              <small>Their name, birth date and purok come from their barangay record. The request will appear under your My Requests.</small>
            </div>
            <a href="<?= BASE_URL ?>resident/request-certificate.php" class="small fw-semibold text-nowrap">Request for myself</a>
          </div>
        <?php endif; ?>

        <?php if (!empty($errors)): ?>
          <div class="alert alert-danger mb-3">
            <div class="fw-600 mb-1"><i class="fas fa-circle-exclamation me-2"></i>Please correct the following:</div>
            <ul class="mb-0 ps-3"><?php foreach ($errors as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?></ul>
          </div>
        <?php endif; ?>
<?php else: ?>
  <!DOCTYPE html>
  <html lang="en" data-theme="portal" data-bs-theme="light">
  <head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Request a Certificate  -  <?= htmlspecialchars($systemName) ?></title>
  <link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/bootstrap/bootstrap.min.css">
  <link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/fontawesome/css/all.min.css">
  <link rel="stylesheet" href="<?= asset('assets/css/public.css') ?>">
  </head>
  <body>
  <?php require __DIR__ . '/includes/portal-header.php'; ?>

  <header class="page-banner" id="main" tabindex="-1">
    <div class="container">
      <div class="row justify-content-center">
        <div class="col-lg-9">
          <?php if ($isWalkin): ?>
            <a href="<?= BASE_URL ?>admin/certificates.php" class="back"><i class="fas fa-arrow-left" style="font-size:.7rem;"></i>Back to Certificate Requests</a>
            <h1>New Walk-in Request</h1>
            <p>Encode a certificate request for a resident at the counter.</p>
          <?php else: ?>
            <a href="<?= $phHomeUrl ?>" class="back"><i class="fas fa-arrow-left" style="font-size:.7rem;"></i><?= htmlspecialchars($phHomeLabel) ?></a>
            <h1>Request a Certificate</h1>
            <p>Submit your request online, then <?= onlinePaymentEnabled() ? 'pay online once approved and claim it' : 'pay and claim it' ?> at the barangay hall. Already requested? <a href="<?= BASE_URL ?>track-request.php" style="color:var(--accent-bright);text-decoration:underline;">Track your request</a>.</p>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </header>

  <div class="container pb-5 banner-overlap">
    <div class="row justify-content-center">
      <div class="col-lg-9">

        <?php if (!empty($errors)): ?>
          <div class="alert alert-danger mb-3">
            <div class="fw-600 mb-1"><i class="fas fa-circle-exclamation me-2"></i>Please correct the following:</div>
            <ul class="mb-0 ps-3"><?php foreach ($errors as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?></ul>
          </div>
        <?php endif; ?>
<?php endif; ?>

      <div id="wizardContainer">
        <!-- ══════════ STEPPER PROGRESS ══════════ -->
        <div class="wizard-stepper-wrap">
          <div class="wizard-stepper">
            <div class="wizard-stepper-track"></div>
            <div class="wizard-stepper-progress" id="wizardProgress"></div>
            
            <button type="button" class="wizard-step-node" id="stepNode1" data-step="1" title="Step 1: Choose Certificate">
              <div class="wizard-step-pill">1</div>
              <div class="wizard-step-text">1. Certificate</div>
            </button>

            <button type="button" class="wizard-step-node" id="stepNode2" data-step="2" title="Step 2: Applicant Information">
              <div class="wizard-step-pill">2</div>
              <div class="wizard-step-text">2. Applicant Info</div>
            </button>

            <button type="button" class="wizard-step-node" id="stepNode3" data-step="3" title="Step 3: Details & Submit">
              <div class="wizard-step-pill">3</div>
              <div class="wizard-step-text">3. Details & Submit</div>
            </button>
          </div>
        </div>

        <form method="POST" action="" novalidate id="certForm">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
          <?php if ($forMember): ?>
            <input type="hidden" name="for_resident" value="<?= (int)$forMember['id'] ?>">
            <style>.family-locked { background-color: #F1F5F9 !important; pointer-events: none; }</style>
            <script>
              // Identity fields are taken from the family member's record on the server; show them as locked
              document.addEventListener('DOMContentLoaded', () => ['f_first_name','f_middle_name','f_last_name','f_suffix','f_sex','f_date_of_birth','f_civil_status','f_purok_id']
                .forEach(id => { const el = document.getElementById(id); if (!el || el.value === '') return; el.readOnly = true; el.tabIndex = -1; el.classList.add('family-locked'); }));
            </script>
          <?php endif; ?>

          <!-- ════════════════ PAGE 1: CHOOSE CERTIFICATE ════════════════ -->
          <div class="wizard-page" id="wizardPage1">
            <div class="form-card mb-3">
              <div class="section-title">
                <span class="step"><i class="fas fa-file-lines"></i></span>
                <div>
                  Select Certificate
                  <small>Choose the certificate document you need</small>
                </div>
              </div>
              <div class="section-body">
                <div class="row g-2">
                  <?php foreach ($types as $key => $t): $fee = certificateFee($key); ?>
                  <div class="col-md-6">
                    <label class="type-option">
                      <input type="radio" name="cert_type" value="<?= $key ?>" <?= $selected === $key ? 'checked' : '' ?> required>
                      <span class="type-icon"><i class="fas <?= $t['icon'] ?>"></i></span>
                      <span class="type-text">
                        <span class="type-name"><?= htmlspecialchars($t['short']) ?></span>
                        <span class="type-desc"><?= htmlspecialchars($t['desc']) ?></span>
                      </span>
                      <span class="type-fee"><?= $fee > 0 ? formatCurrency($fee) : 'Free' ?></span>
                    </label>
                  </div>
                  <?php endforeach; ?>
                </div>
              </div>
            </div>

            <div class="form-actions">
              <a href="<?= $isResident ? BASE_URL . 'resident/dashboard.php' : ($isWalkin ? BASE_URL . 'admin/certificates.php' : $phHomeUrl) ?>" class="btn btn-outline-secondary">
                <i class="fas fa-times me-1"></i> Cancel
              </a>
              <button type="button" class="btn btn-primary" id="btnToStep2">
                Next: Applicant Info <i class="fas fa-arrow-right ms-1"></i>
              </button>
            </div>
          </div>

          <!-- ════════════════ PAGE 2: APPLICANT INFORMATION ════════════════ -->
          <div class="wizard-page" id="wizardPage2">
            <div class="form-card mb-3">
              <div class="section-title">
                <span class="step"><i class="fas fa-user"></i></span>
                <div>
                  Applicant Information
                  <small>Enter details exactly as they should appear on the certificate</small>
                </div>
              </div>
              <div class="section-body">
                <div class="row g-3">
                  <div class="col-md-4">
                    <label class="form-label">First Name <span class="required-mark">*</span></label>
                    <input type="text" name="first_name" id="f_first_name" class="form-control" value="<?= $v('first_name') ?>" maxlength="80" required>
                  </div>
                  <div class="col-md-3">
                    <label class="form-label">Middle Name</label>
                    <input type="text" name="middle_name" id="f_middle_name" class="form-control" value="<?= $v('middle_name') ?>" maxlength="80">
                  </div>
                  <div class="col-md-3">
                    <label class="form-label">Last Name <span class="required-mark">*</span></label>
                    <input type="text" name="last_name" id="f_last_name" class="form-control" value="<?= $v('last_name') ?>" maxlength="80" required>
                  </div>
                  <div class="col-md-2">
                    <label class="form-label">Suffix</label>
                    <select name="suffix" id="f_suffix" class="form-select">
                      <option value="">None</option>
                      <?php foreach (['Jr.','Sr.','II','III','IV'] as $s): ?>
                        <option <?= ($f['suffix'] ?? '') === $s ? 'selected' : '' ?>><?= $s ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>

                  <div class="col-md-4" data-show="clearance residency indigency ftj">
                    <label class="form-label">Sex <span class="required-mark">*</span></label>
                    <select name="sex" id="f_sex" class="form-select">
                      <option value="">Select Sex</option>
                      <?php foreach (['Male','Female'] as $s): ?>
                        <option <?= ($f['sex'] ?? '') === $s ? 'selected' : '' ?>><?= $s ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="col-md-4" data-show="clearance residency indigency ftj">
                    <label class="form-label">Date of Birth <span class="required-mark">*</span></label>
                    <input type="date" name="date_of_birth" id="f_date_of_birth" class="form-control" value="<?= $v('date_of_birth') ?>" max="<?= date('Y-m-d') ?>">
                  </div>
                  <div class="col-md-4" data-show="clearance ftj">
                    <label class="form-label">Civil Status <span class="required-mark">*</span></label>
                    <select name="civil_status" id="f_civil_status" class="form-select">
                      <option value="">Select Civil Status</option>
                      <?php foreach (['Single','Married','Widowed','Separated'] as $s): ?>
                        <option <?= ($f['civil_status'] ?? '') === $s ? 'selected' : '' ?>><?= $s ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>

                  <div class="col-md-4">
                    <label class="form-label">Purok <span class="required-mark">*</span></label>
                    <select name="purok_id" id="f_purok_id" class="form-select" required>
                      <option value="">Select purok</option>
                      <?php foreach ($puroks as $p): ?>
                        <option value="<?= $p['id'] ?>" <?= (int)($f['purok_id'] ?? 0) === (int)$p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="col-md-8">
                    <label class="form-label">Sitio / Street Name</label>
                    <input type="text" name="sitio" id="f_sitio" class="form-control" value="<?= $v('sitio') ?>" maxlength="120" placeholder="e.g. New Paradise">
                    <div class="form-text">Printed after the purok, e.g. "Purok 5 New Paradise".</div>
                  </div>
                  <div class="col-md-6">
                    <label class="form-label">Contact Number <span class="required-mark">*</span></label>
                    <input type="tel" name="contact_number" id="f_contact_number" class="form-control" value="<?= $v('contact_number') ?>" maxlength="20" placeholder="09XX XXX XXXX" required>
                    <div class="form-text">Used with your reference number to track the request.</div>
                  </div>
                  <div class="col-md-6">
                    <label class="form-label">Email Address</label>
                    <input type="email" name="email" id="f_email" class="form-control" value="<?= $v('email') ?>" maxlength="150" placeholder="Optional for status updates">
                  </div>
                </div>
              </div>
            </div>

            <div class="form-actions">
              <button type="button" class="btn btn-outline-secondary me-auto" id="btnBackTo1">
                <i class="fas fa-arrow-left me-1"></i> Back to Certificate
              </button>
              <button type="button" class="btn btn-primary" id="btnToStep3">
                Next: Certificate Details <i class="fas fa-arrow-right ms-1"></i>
              </button>
            </div>
          </div>

          <!-- ════════════════ PAGE 3: DETAILS & SUBMIT ════════════════ -->
          <div class="wizard-page" id="wizardPage3">
            <!-- Selected Certificate Summary Card -->
            <div class="card mb-3 border-0 bg-white shadow-sm" style="border-radius:14px; border:1px solid #E2E8F0 !important;">
              <div class="card-body py-3 px-3 d-flex align-items-center justify-content-between flex-wrap gap-2">
                <div class="d-flex align-items-center gap-3">
                  <div style="width:42px;height:42px;border-radius:10px;background:#EFF6FF;color:#1D4ED8;display:flex;align-items:center;justify-content:center;font-size:1.2rem;">
                    <i class="fas fa-file-contract" id="summaryIcon"></i>
                  </div>
                  <div>
                    <span class="text-muted small" style="font-size:0.75rem;">Selected Document</span>
                    <h6 class="mb-0 fw-bold text-dark" id="summaryCertName">Barangay Clearance</h6>
                  </div>
                </div>
                <div class="text-sm-end">
                  <span class="text-muted small" style="font-size:0.75rem;">Processing Fee</span>
                  <div class="fw-bold fs-6" id="summaryCertFee" style="color:#10B981;">₱50.00</div>
                </div>
              </div>
            </div>

            <!-- Specific Details Card -->
            <div class="form-card mb-3" data-show="residency indigency cohabitation ftj" id="step3SpecificCard">
              <div class="section-title">
                <span class="step"><i class="fas fa-clipboard-list"></i></span>
                <div>
                  Certificate Details
                  <small>Information specific to this certificate</small>
                </div>
              </div>
              <div class="section-body">
                <div class="row g-3">

                  <!-- Certification of Residency -->
                  <div class="col-md-6" data-show="residency">
                    <label class="form-label">Place of Birth <span class="required-mark">*</span></label>
                    <input type="text" name="place_of_birth" class="form-control" value="<?= $v('place_of_birth') ?>" placeholder="e.g. Bislig City, Surigao del Sur">
                  </div>
                  <div class="col-md-6" data-show="residency"></div>
                  <div class="col-md-6" data-show="residency">
                    <label class="form-label">Father's Name</label>
                    <input type="text" name="father_name" class="form-control" value="<?= $v('father_name') ?>" placeholder="Last, First Middle">
                  </div>
                  <div class="col-md-6" data-show="residency">
                    <label class="form-label">Mother's Name <span class="required-mark">*</span></label>
                    <input type="text" name="mother_name" class="form-control" value="<?= $v('mother_name') ?>" placeholder="Last, First Middle (maiden name)">
                  </div>
                  <div class="col-12" data-show="residency">
                    <div class="switch-tile">
                      <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="is_indigent" id="is_indigent" <?= !empty($f['is_indigent']) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="is_indigent">Our family belongs to the indigent families in this barangay</label>
                      </div>
                    </div>
                  </div>

                  <!-- Purpose (residency, indigency) -->
                  <?php foreach (['residency','indigency'] as $pk): $pt = $types[$pk]; ?>
                  <div class="col-12" data-show="<?= $pk ?>">
                    <label class="form-label"><?= htmlspecialchars($pt['purpose_label']) ?> <span class="required-mark">*</span></label>
                    <input type="text" name="purpose" class="form-control" value="<?= $v('purpose') ?>" maxlength="255" placeholder="<?= htmlspecialchars($pt['purpose_hint']) ?>" data-purpose-for="<?= $pk ?>">
                  </div>
                  <?php endforeach; ?>

                  <!-- Co-habitation -->
                  <div class="col-md-4" data-show="cohabitation">
                    <label class="form-label">Partner's First Name <span class="required-mark">*</span></label>
                    <input type="text" name="partner_first" class="form-control" value="<?= $v('partner_first') ?>" maxlength="80">
                  </div>
                  <div class="col-md-4" data-show="cohabitation">
                    <label class="form-label">Partner's Middle Name</label>
                    <input type="text" name="partner_middle" class="form-control" value="<?= $v('partner_middle') ?>" maxlength="80">
                  </div>
                  <div class="col-md-4" data-show="cohabitation">
                    <label class="form-label">Partner's Last Name <span class="required-mark">*</span></label>
                    <input type="text" name="partner_last" class="form-control" value="<?= $v('partner_last') ?>" maxlength="80">
                  </div>
                  <div class="col-md-4" data-show="cohabitation">
                    <label class="form-label">Living together since (year) <span class="required-mark">*</span></label>
                    <input type="number" name="since_year" class="form-control" value="<?= $v('since_year') ?>" min="1950" max="<?= date('Y') ?>" placeholder="<?= date('Y') - 3 ?>">
                  </div>

                  <!-- First Time Jobseeker -->
                  <div class="col-md-6" data-show="ftj">
                    <label class="form-label">Educational Attainment <span class="required-mark">*</span></label>
                    <select name="education" class="form-select">
                      <option value="">Select</option>
                      <?php foreach (['Elementary Graduate','High School Graduate','Senior High School Graduate','Vocational Graduate','College Level','College Graduate','Post Graduate'] as $ea): ?>
                        <option <?= ($f['education'] ?? '') === $ea ? 'selected' : '' ?>><?= $ea ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="col-md-6" data-show="ftj">
                    <label class="form-label">Course</label>
                    <input type="text" name="course" class="form-control" value="<?= $v('course') ?>" maxlength="120" placeholder="e.g. BS Information Technology">
                  </div>
                  <div class="col-md-6" data-show="ftj">
                    <label class="form-label">Length of residency at this address <span class="required-mark">*</span></label>
                    <div class="input-group">
                      <input type="number" name="residency_length" class="form-control" value="<?= $v('residency_length') ?>" min="1" max="120">
                      <select name="residency_unit" class="form-select" style="max-width:130px;">
                        <option value="years"  <?= ($f['residency_unit'] ?? '') !== 'months' ? 'selected' : '' ?>>years</option>
                        <option value="months" <?= ($f['residency_unit'] ?? '') === 'months' ? 'selected' : '' ?>>months</option>
                      </select>
                    </div>
                  </div>
                  <div class="col-md-6" data-show="ftj">
                    <label class="form-label">Are you a beneficiary of the JobStart Program (RA 10869)? <span class="required-mark">*</span></label>
                    <div class="d-flex gap-3 pt-1">
                      <div class="form-check"><input class="form-check-input" type="radio" name="jobstart" id="js_yes" value="yes" <?= ($f['jobstart'] ?? '') === 'yes' ? 'checked' : '' ?>><label class="form-check-label" for="js_yes">Yes</label></div>
                      <div class="form-check"><input class="form-check-input" type="radio" name="jobstart" id="js_no"  value="no"  <?= ($f['jobstart'] ?? '') === 'no'  ? 'checked' : '' ?>><label class="form-check-label" for="js_no">No</label></div>
                    </div>
                  </div>
                </div>
              </div>
            </div>

            <!-- Notice for clearance (no extra details required) -->
            <div class="card mb-3 border-0 bg-white shadow-sm" id="step3ClearanceNotice" style="display:none; border-radius:14px; border:1px solid #E2E8F0 !important;">
              <div class="card-body py-4 text-center">
                <div class="text-success mb-2"><i class="fas fa-check-circle fa-2x"></i></div>
                <h6 class="fw-bold mb-1">Ready for Submission</h6>
                <p class="text-muted small mb-0">No additional details are needed for this certificate. Please review and certify below.</p>
              </div>
            </div>

            <!-- Certification Checkbox Card -->
            <div class="form-card mb-3">
              <div class="section-body">
                <div class="form-check mb-0">
                  <input class="form-check-input" type="checkbox" id="certify" required>
                  <label class="form-check-label small" for="certify">
                    I certify that the information provided is true and correct, and I consent to <?= htmlspecialchars($barangayName) ?> collecting and processing my personal data to issue this certificate in accordance with RA 10173 (Data Privacy Act of 2012). I understand the certificate will be released upon verification and payment of any applicable fee.
                  </label>
                  <div class="invalid-feedback" id="certifyMsg">Please tick this box to confirm before submitting.</div>
                </div>
              </div>
            </div>

            <div class="form-actions">
              <button type="button" class="btn btn-outline-secondary me-auto" id="btnBackTo2">
                <i class="fas fa-arrow-left me-1"></i> Back to Applicant Info
              </button>
              <button type="submit" class="btn btn-primary" id="btnSubmitForm">
                <i class="fas fa-paper-plane me-1"></i> Submit Request
              </button>
            </div>
          </div>
        </form>
      </div><!-- /#wizardContainer -->

<script>
(function () {
  const form = document.getElementById('certForm');
  if (!form) return;

  const fees = <?= json_encode(array_map(fn($k) => certificateFee($k), array_combine(array_keys($types), array_keys($types)))) ?>;
  const typeMeta = <?= json_encode($types) ?>;
  let currentStep = <?= (int)$initialStep ?>;
  const totalSteps = 3;

  function updateSummary() {
    const checked = form.querySelector('input[name="cert_type"]:checked');
    if (!checked) return;
    const type = checked.value;
    const meta = typeMeta[type] || {};
    const fee = fees[type] || 0;

    const summaryName = document.getElementById('summaryCertName');
    const summaryFee = document.getElementById('summaryCertFee');
    const summaryIcon = document.getElementById('summaryIcon');
    const clearanceNotice = document.getElementById('step3ClearanceNotice');
    const specificCard = document.getElementById('step3SpecificCard');

    if (summaryName) summaryName.textContent = meta.name || meta.short || type;
    if (summaryFee) summaryFee.textContent = fee > 0 ? '₱' + Number(fee).toFixed(2) : 'Free';
    if (summaryIcon && meta.icon) {
      summaryIcon.className = 'fas ' + meta.icon;
    }

    if (type === 'clearance') {
      if (clearanceNotice) clearanceNotice.style.display = 'block';
      if (specificCard) specificCard.style.display = 'none';
    } else {
      if (clearanceNotice) clearanceNotice.style.display = 'none';
      if (specificCard) specificCard.style.display = 'block';
    }
  }

  function applyFields() {
    const checked = form.querySelector('input[name="cert_type"]:checked');
    const type = checked ? checked.value : '';
    form.querySelectorAll('[data-show]').forEach(el => {
      const on = el.dataset.show.split(' ').includes(type);
      el.hidden = !on;
      el.querySelectorAll('input, select, textarea').forEach(i => { i.disabled = !on; });
    });
    updateSummary();
  }

  function goToStep(step) {
    if (step < 1 || step > totalSteps) return;
    currentStep = step;

    // Show only active wizard page
    for (let s = 1; s <= totalSteps; s++) {
      const page = document.getElementById('wizardPage' + s);
      if (page) {
        page.classList.toggle('active', s === step);
      }
    }

    // Update stepper progress bar & nodes
    const progressEl = document.getElementById('wizardProgress');
    if (progressEl) {
      const pct = ((step - 1) / (totalSteps - 1)) * 100;
      progressEl.style.width = pct + '%';
    }

    for (let s = 1; s <= totalSteps; s++) {
      const node = document.getElementById('stepNode' + s);
      if (!node) continue;
      node.classList.remove('active', 'completed');
      const pill = node.querySelector('.wizard-step-pill');
      if (s < step) {
        node.classList.add('completed');
        if (pill) pill.innerHTML = '<i class="fas fa-check"></i>';
      } else if (s === step) {
        node.classList.add('active');
        if (pill) pill.textContent = s;
      } else {
        if (pill) pill.textContent = s;
      }
    }

    // Smooth scroll to top of wizard on change if page has scrolled down
    const container = document.getElementById('wizardContainer');
    if (container) {
      const rect = container.getBoundingClientRect();
      if (rect.top < 0) {
        window.scrollTo({ top: window.scrollY + rect.top - 20, behavior: 'smooth' });
      }
    }
  }

  function validateStep1() {
    const checked = form.querySelector('input[name="cert_type"]:checked');
    if (!checked) {
      alert('Please select a certificate to proceed.');
      return false;
    }
    return true;
  }

  function validateStep2() {
    const checked = form.querySelector('input[name="cert_type"]:checked');
    const type = checked ? checked.value : '';
    let valid = true;
    let firstInvalid = null;

    function check(el, cond) {
      if (!el || el.disabled) return;
      if (cond) {
        el.classList.add('is-invalid');
        if (!firstInvalid) firstInvalid = el;
        valid = false;
      } else {
        el.classList.remove('is-invalid');
      }
    }

    check(form.querySelector('[name="first_name"]'), !form.querySelector('[name="first_name"]')?.value.trim());
    check(form.querySelector('[name="last_name"]'), !form.querySelector('[name="last_name"]')?.value.trim());

    if (type !== 'cohabitation') {
      check(form.querySelector('[name="sex"]'), !form.querySelector('[name="sex"]')?.value);
    }

    const dobEl = form.querySelector('[name="date_of_birth"]');
    if (dobEl && !dobEl.disabled && (type === 'clearance' || type === 'residency' || type === 'indigency' || type === 'ftj')) {
      check(dobEl, !dobEl.value);
    }

    const civEl = form.querySelector('[name="civil_status"]');
    if (civEl && !civEl.disabled && (type === 'clearance' || type === 'ftj')) {
      check(civEl, !civEl.value);
    }

    const purokEl = form.querySelector('[name="purok_id"]');
    check(purokEl, !purokEl?.value || parseInt(purokEl.value) <= 0);

    const contactEl = form.querySelector('[name="contact_number"]');
    check(contactEl, !contactEl?.value || contactEl.value.replace(/\D/g, '').length < 7);

    const emailEl = form.querySelector('[name="email"]');
    if (emailEl && emailEl.value.trim()) {
      const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
      check(emailEl, !emailRegex.test(emailEl.value.trim()));
    }

    if (!valid && firstInvalid) {
      firstInvalid.focus();
    }
    return valid;
  }

  function validateStep3() {
    const checked = form.querySelector('input[name="cert_type"]:checked');
    const type = checked ? checked.value : '';
    let valid = true;
    let firstInvalid = null;

    function check(el, cond) {
      if (!el || el.disabled) return;
      if (cond) {
        el.classList.add('is-invalid');
        if (!firstInvalid) firstInvalid = el;
        valid = false;
      } else {
        el.classList.remove('is-invalid');
      }
    }

    if (type === 'residency') {
      check(form.querySelector('[name="place_of_birth"]'), !form.querySelector('[name="place_of_birth"]')?.value.trim());
      check(form.querySelector('[name="mother_name"]'), !form.querySelector('[name="mother_name"]')?.value.trim());
      const p = form.querySelector('input[name="purpose"][data-purpose-for="residency"]');
      check(p, !p?.value.trim());
    } else if (type === 'indigency') {
      const p = form.querySelector('input[name="purpose"][data-purpose-for="indigency"]');
      check(p, !p?.value.trim());
    } else if (type === 'cohabitation') {
      check(form.querySelector('[name="partner_first"]'), !form.querySelector('[name="partner_first"]')?.value.trim());
      check(form.querySelector('[name="partner_last"]'), !form.querySelector('[name="partner_last"]')?.value.trim());
      const yr = form.querySelector('[name="since_year"]');
      const yrVal = parseInt(yr?.value || 0);
      check(yr, yrVal < 1950 || yrVal > new Date().getFullYear());
    } else if (type === 'ftj') {
      check(form.querySelector('[name="education"]'), !form.querySelector('[name="education"]')?.value);
      const len = form.querySelector('[name="residency_length"]');
      check(len, !len?.value || parseInt(len.value) <= 0);
      const js = form.querySelector('input[name="jobstart"]:checked');
      if (!js) {
        valid = false;
        document.getElementById('js_yes')?.focus();
      }
    }

    const certify = document.getElementById('certify');
    if (!certify.checked) {
      certify.classList.add('is-invalid');
      valid = false;
      if (!firstInvalid) firstInvalid = certify;
    } else {
      certify.classList.remove('is-invalid');
    }

    if (!valid && firstInvalid) {
      firstInvalid.focus();
    }
    return valid;
  }

  // Clear invalid indicators on input change
  form.addEventListener('input', function (e) {
    if (e.target.classList.contains('is-invalid')) {
      e.target.classList.remove('is-invalid');
    }
  });

  // Step 1 buttons & radio clicks
  form.querySelectorAll('input[name="cert_type"]').forEach(r => {
    r.addEventListener('change', () => {
      applyFields();
    });
  });

  document.getElementById('btnToStep2')?.addEventListener('click', () => {
    if (validateStep1()) {
      applyFields();
      goToStep(2);
    }
  });

  // Step 2 buttons
  document.getElementById('btnBackTo1')?.addEventListener('click', () => {
    goToStep(1);
  });

  document.getElementById('btnToStep3')?.addEventListener('click', () => {
    if (validateStep2()) {
      applyFields();
      goToStep(3);
    }
  });

  // Step 3 buttons
  document.getElementById('btnBackTo2')?.addEventListener('click', () => {
    goToStep(2);
  });

  // Stepper node clicks
  document.getElementById('stepNode1')?.addEventListener('click', () => goToStep(1));
  document.getElementById('stepNode2')?.addEventListener('click', () => {
    if (validateStep1()) goToStep(2);
  });
  document.getElementById('stepNode3')?.addEventListener('click', () => {
    if (validateStep1() && validateStep2()) goToStep(3);
  });

  // Form submit
  form.addEventListener('submit', function (e) {
    if (currentStep !== 3) {
      e.preventDefault();
      if (validateStep1() && validateStep2()) {
        goToStep(3);
      }
      return;
    }
    if (!validateStep3()) {
      e.preventDefault();
      return;
    }
    const btn = document.getElementById('btnSubmitForm');
    if (btn) {
      btn.disabled = true;
      btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Submitting…';
    }
  });

  // Initial setup
  applyFields();
  goToStep(currentStep);
})();
</script>

<?php if ($isResident): ?>
      </div><!-- /.col-xl-9 -->
    </div><!-- /.row -->
  </div><!-- /.dash -->
  <?php require_once __DIR__ . '/resident/includes/footer.php'; ?>
<?php else: ?>
      </div><!-- /.col-lg-9 -->
    </div><!-- /.row -->
  </div><!-- /.container -->
  <?php require __DIR__ . '/includes/portal-footer.php'; ?>
  </body>
  </html>
<?php endif; ?>
