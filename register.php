<?php
/**
 * DocuNest - Public Resident Registration
 * Barangay Mahayahay E-Record Management System
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/resident-id.php';
require_once __DIR__ . '/includes/resident-auth.php';

$settings     = getSettings();
$barangayName = $settings['barangay_name'] ?? 'Barangay Mahayahay';
$systemName   = $settings['system_name']   ?? 'DocuNest';

$errors   = [];
$success  = false;
$formData = [];

// Load puroks
$puroks = [];
try {
    $db = getDB();
    $stmt = $db->query("SELECT id, name FROM puroks ORDER BY name");
    $puroks = $stmt->fetchAll();
} catch (Exception $e) {}

// Generate CSRF token
$csrfToken = generateCsrfToken();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // CSRF check
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Security token mismatch. Please try again.';
    }

    // Rate limiting: max 1 submission per IP per 5 minutes
    $clientIp = $_SERVER['HTTP_CLIENT_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
    $rateLimitKey = 'rate_' . md5($clientIp);
    if (isset($_SESSION[$rateLimitKey]) && (time() - $_SESSION[$rateLimitKey]) < 300) {
        $errors[] = 'You have already submitted a registration recently. Please wait 5 minutes before trying again.';
    }

    if (empty($errors)) {
        // Collect and sanitize fields
        $formData = [
            'first_name'            => sanitize($_POST['first_name'] ?? ''),
            'middle_name'           => sanitize($_POST['middle_name'] ?? ''),
            'last_name'             => sanitize($_POST['last_name'] ?? ''),
            'suffix'                => sanitize($_POST['suffix'] ?? ''),
            'date_of_birth'         => sanitize($_POST['date_of_birth'] ?? ''),
            'place_of_birth'        => sanitize($_POST['place_of_birth'] ?? ''),
            'gender'                => sanitize($_POST['gender'] ?? ''),
            'civil_status'          => sanitize($_POST['civil_status'] ?? ''),
            'nationality'           => sanitize($_POST['nationality'] ?? 'Filipino'),
            'religion'              => sanitize($_POST['religion'] ?? ''),
            'contact_number'        => sanitize($_POST['contact_number'] ?? ''),
            'email'                 => sanitize($_POST['email'] ?? ''),
            'address'               => sanitize($_POST['address'] ?? ''),
            'purok_id'              => (int)($_POST['purok_id'] ?? 0),
            'employment_status'     => sanitize($_POST['employment_status'] ?? ''),
            'occupation'            => sanitize($_POST['occupation'] ?? ''),
            'monthly_income'        => (float)($_POST['monthly_income'] ?? 0),
            'educational_attainment'=> sanitize($_POST['educational_attainment'] ?? ''),
            'voter_status'          => sanitize($_POST['voter_status'] ?? 'Not Registered'),
            'is_pwd'                => isset($_POST['is_pwd']) ? 1 : 0,
            'is_senior'             => isset($_POST['is_senior']) ? 1 : 0,
            'is_4ps'                => isset($_POST['is_4ps']) ? 1 : 0,
            'id_type'               => sanitize($_POST['id_type'] ?? ''),
            'id_number'             => mb_substr(sanitize($_POST['id_number'] ?? ''), 0, 60),
        ];

        // Validation
        if (empty($formData['first_name']))    $errors[] = 'First name is required.';
        if (empty($formData['last_name']))     $errors[] = 'Last name is required.';
        if (empty($formData['date_of_birth'])) $errors[] = 'Date of birth is required.';
        elseif (!isValidDate($formData['date_of_birth'])) $errors[] = 'Invalid date of birth.';
        if (empty($formData['gender']))        $errors[] = 'Gender is required.';
        if (empty($formData['civil_status']))  $errors[] = 'Civil status is required.';
        if (!empty($formData['email']) && !filter_var($formData['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please enter a valid email address.';
        }
        if (empty($formData['address']))       $errors[] = 'Address is required.';
        if ($formData['purok_id'] <= 0)        $errors[] = 'Please select your Purok.';

        // Proof of identity: a valid ID is required
        if (!in_array($formData['id_type'], RESIDENT_ID_TYPES, true)) $errors[] = 'Please choose the type of valid ID you are uploading.';
        [$idExt, $idErr]     = residentIdCheck($_FILES['id_front'] ?? null, 'front', true);
        [$idBackExt, $idErr2] = residentIdCheck($_FILES['id_back'] ?? null, 'back', false);
        if ($idErr)  $errors[] = $idErr;
        if ($idErr2) $errors[] = $idErr2;
        if (empty($_POST['id_consent'])) $errors[] = 'Please confirm that the ID is yours and that the barangay may use it to verify your identity.';
        if (empty($_POST['terms']))      $errors[] = 'Please certify that your information is true and agree to the data privacy notice.';
    }

    // One registration per person: stop if this resident is already on record
    if (empty($errors)) {
        try {
            $existing = findExistingResident($formData);
        } catch (Exception $e) {
            $existing = null;
        }
        if ($existing) {
            // Resident number is not shown: this is a public page
            $errors[] = match ($existing['status']) {
                'pending'  => 'A registration for this person has already been submitted and is waiting for approval. You do not need to register again.',
                'inactive' => 'This person already has a record with the barangay, but it is inactive. Please visit the barangay hall to have it reactivated instead of registering again.',
                default    => 'This person is already in our official resident database. If you want to access your portal, please <a href="' . BASE_URL . 'resident/signup.php" class="alert-link text-decoration-underline">create your verified resident account here</a>.',
            };
        }
    }

    if (empty($errors)) {
        try {
            $db = getDB();

            // Resident number: a signed-in resident keeps the number reserved on their account
            $acc = currentResidentAccount();
            $residentNo = ($acc && !$acc['resident_id'] && !isCloudNode()) ? assignResidentNo((int)$acc['id']) : generateResidentNo();

            // Cloud copy: queue the registration for the barangay hall (it assigns the resident number)
            if (isCloudNode()) {
                require_once __DIR__ . '/includes/certificates.php';
                $payload = $formData + ['status' => 'pending', 'nationality' => $formData['nationality'] ?: 'Filipino', 'created_at' => date('Y-m-d H:i:s'),
                                        'id_file_data' => residentIdPack($_FILES['id_front'], $idExt),
                                        'id_file_back_data' => $idBackExt ? residentIdPack($_FILES['id_back'], $idBackExt) : null];
                $db->prepare("INSERT INTO cloud_inbox (reference_no, kind, payload) VALUES (?, 'registration', ?)")
                   ->execute(['RG-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3))), json_encode($payload, JSON_UNESCAPED_UNICODE)]);
            } else {

            $idFile     = residentIdStore($idExt, $_FILES['id_front']['tmp_name']);
            $idFileBack = $idBackExt ? residentIdStore($idBackExt, $_FILES['id_back']['tmp_name']) : null;
            try {
            $stmt = $db->prepare(
                "INSERT INTO residents
                 (resident_no, first_name, middle_name, last_name, suffix, date_of_birth, place_of_birth,
                  gender, civil_status, nationality, religion, contact_number, email, address, purok_id,
                  employment_status, occupation, monthly_income, educational_attainment, voter_status,
                  is_pwd, is_senior, is_4ps, id_type, id_number, id_file, id_file_back, id_uploaded_at, status, created_at)
                 VALUES
                 (:resident_no, :first_name, :middle_name, :last_name, :suffix, :date_of_birth, :place_of_birth,
                  :gender, :civil_status, :nationality, :religion, :contact_number, :email, :address, :purok_id,
                  :employment_status, :occupation, :monthly_income, :educational_attainment, :voter_status,
                  :is_pwd, :is_senior, :is_4ps, :id_type, :id_number, :id_file, :id_file_back, NOW(), 'pending', NOW())"
            );

            $stmt->execute([
                ':resident_no'           => $residentNo,
                ':first_name'            => $formData['first_name'],
                ':middle_name'           => $formData['middle_name'] ?: null,
                ':last_name'             => $formData['last_name'],
                ':suffix'                => $formData['suffix'] ?: null,
                ':date_of_birth'         => $formData['date_of_birth'],
                ':place_of_birth'        => $formData['place_of_birth'] ?: null,
                ':gender'                => $formData['gender'],
                ':civil_status'          => $formData['civil_status'],
                ':nationality'           => $formData['nationality'] ?: 'Filipino',
                ':religion'              => $formData['religion'] ?: null,
                ':contact_number'        => $formData['contact_number'] ?: null,
                ':email'                 => $formData['email'] ?: null,
                ':address'               => $formData['address'],
                ':purok_id'              => $formData['purok_id'] ?: null,
                ':employment_status'     => $formData['employment_status'] ?: null,
                ':occupation'            => $formData['occupation'] ?: null,
                ':monthly_income'        => $formData['monthly_income'],
                ':educational_attainment'=> $formData['educational_attainment'] ?: null,
                ':voter_status'          => $formData['voter_status'],
                ':is_pwd'                => $formData['is_pwd'],
                ':is_senior'             => $formData['is_senior'],
                ':is_4ps'                => $formData['is_4ps'],
                ':id_type'               => $formData['id_type'],
                ':id_number'             => $formData['id_number'] ?: null,
                ':id_file'               => $idFile,
                ':id_file_back'          => $idFileBack,
            ]);
            // Signed-in resident without a linked record: this registration becomes theirs
            if ($acc && !$acc['resident_id']) {
                $db->prepare("UPDATE resident_accounts SET resident_id = ? WHERE id = ? AND resident_id IS NULL")
                   ->execute([(int)$db->lastInsertId(), $acc['id']]);
            }
            } catch (Throwable $e) {
                residentIdDiscard($idFile, $idFileBack);   // don't leave orphaned ID files behind
                throw $e;
            }

            } // end hall insert

            // Set rate limit
            $_SESSION[$rateLimitKey] = time();

            $success   = true;
            $formData  = [];
            $csrfToken = generateCsrfToken();

        } catch (Exception $e) {
            $errors[] = 'Registration failed. Please try again. (Error: ' . htmlspecialchars($e->getMessage()) . ')';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="portal" data-bs-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Resident Registration  -  <?= htmlspecialchars($systemName) ?></title>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/fontawesome/css/all.min.css">
<link rel="stylesheet" href="<?= asset('assets/css/public.css') ?>">
</head>
<body>
<?php require __DIR__ . '/includes/portal-header.php'; ?>

<!-- Header -->
<header class="page-banner" id="main" tabindex="-1">
  <div class="container">
    <div class="row justify-content-center">
      <div class="col-lg-9">
        <a href="<?= $phHomeUrl ?>" class="back"><i class="fas fa-arrow-left" style="font-size:.7rem;"></i><?= htmlspecialchars($phHomeLabel) ?></a>
        <h1>Resident Registration</h1>
        <p>Register as a resident of <?= htmlspecialchars($barangayName) ?>. Fields marked <span style="color:#FDBA74;">*</span> are required.</p>
      </div>
    </div>
  </div>
</header>

<div class="container pb-5 banner-overlap">
  <div class="row justify-content-center">
    <div class="col-lg-9">

      <?php if ($success): ?>
        <div class="success-panel">
          <div class="success-icon"><i class="fas fa-check"></i></div>
          <h2 class="h4 fw-600 mb-2">Registration submitted</h2>
          <p class="text-muted mx-auto mb-4" style="max-width:520px;">Your registration has been submitted successfully and is pending approval by the barangay staff. You will be notified once your record has been processed.</p>
          <div class="alert alert-info d-inline-flex align-items-center gap-2 text-start mb-4">
            <i class="fas fa-circle-info"></i>
            <span>Staff will check the ID you uploaded. Please bring the same ID when you visit the barangay hall.</span>
          </div>
          <div>
            <a href="<?= $phHomeUrl ?>" class="btn btn-primary"><?= isResidentLoggedIn() ? 'Go to my dashboard' : 'Back to portal' ?></a>
          </div>
        </div>
      <?php else: ?>

        <div class="alert alert-primary d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4 shadow-sm">
          <div class="d-flex align-items-center gap-2">
            <i class="fas fa-id-card fa-lg text-primary"></i>
            <div>
              <strong>Already an official resident of <?= htmlspecialchars($barangayName) ?>?</strong><br>
              <span class="small">You do not need to register again. You can create your verified online account right away.</span>
            </div>
          </div>
          <a href="<?= BASE_URL ?>resident/signup.php" class="btn btn-primary btn-sm text-nowrap">
            <i class="fas fa-user-check me-1"></i>Create Verified Account
          </a>
        </div>

        <?php if (!empty($errors)): ?>
          <div class="alert alert-danger">
            <div class="fw-600 mb-1"><i class="fas fa-circle-exclamation me-2"></i>Please correct the following:</div>
            <ul class="mb-0 ps-3">
              <?php foreach ($errors as $err): ?>
                <li><?= htmlspecialchars($err) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endif; ?>

        <form method="POST" action="" enctype="multipart/form-data" novalidate>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

          <!-- Personal Information -->
          <div class="form-card">
            <div class="section-title"><span class="step">1</span><div>Personal Information<small>Name, birth details and civil status</small></div></div>
            <div class="section-body">
              <div class="row g-3">
                <div class="col-md-4">
                  <label class="form-label">First Name <span class="required-mark">*</span></label>
                  <input type="text" name="first_name" class="form-control" value="<?= htmlspecialchars($formData['first_name'] ?? '') ?>" required>
                </div>
                <div class="col-md-4">
                  <label class="form-label">Middle Name</label>
                  <input type="text" name="middle_name" class="form-control" value="<?= htmlspecialchars($formData['middle_name'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                  <label class="form-label">Last Name <span class="required-mark">*</span></label>
                  <input type="text" name="last_name" class="form-control" value="<?= htmlspecialchars($formData['last_name'] ?? '') ?>" required>
                </div>
                <div class="col-md-2">
                  <label class="form-label">Suffix</label>
                  <select name="suffix" class="form-select">
                    <option value="">None</option>
                    <?php foreach (['Jr.','Sr.','II','III','IV','V'] as $s): ?>
                      <option value="<?= $s ?>" <?= ($formData['suffix'] ?? '') === $s ? 'selected' : '' ?>><?= $s ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="col-md-4">
                  <label class="form-label">Date of Birth <span class="required-mark">*</span></label>
                  <input type="date" name="date_of_birth" class="form-control" value="<?= htmlspecialchars($formData['date_of_birth'] ?? '') ?>" max="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="col-md-6">
                  <label class="form-label">Place of Birth</label>
                  <input type="text" name="place_of_birth" class="form-control" value="<?= htmlspecialchars($formData['place_of_birth'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                  <label class="form-label">Gender <span class="required-mark">*</span></label>
                  <select name="gender" class="form-select" required>
                    <option value="">Select gender</option>
                    <?php foreach (['Male','Female','Other'] as $g): ?>
                      <option value="<?= $g ?>" <?= ($formData['gender'] ?? '') === $g ? 'selected' : '' ?>><?= $g ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="col-md-4">
                  <label class="form-label">Civil Status <span class="required-mark">*</span></label>
                  <select name="civil_status" class="form-select" required>
                    <option value="">Select</option>
                    <?php foreach (['Single','Married','Widowed','Separated','Divorced'] as $cs): ?>
                      <option value="<?= $cs ?>" <?= ($formData['civil_status'] ?? '') === $cs ? 'selected' : '' ?>><?= $cs ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="col-md-4">
                  <label class="form-label">Nationality</label>
                  <input type="text" name="nationality" class="form-control" value="<?= htmlspecialchars($formData['nationality'] ?? 'Filipino') ?>">
                </div>
                <div class="col-md-4">
                  <label class="form-label">Religion</label>
                  <input type="text" name="religion" class="form-control" value="<?= htmlspecialchars($formData['religion'] ?? '') ?>">
                </div>
              </div>
            </div>
          </div>

          <!-- Contact Information -->
          <div class="form-card">
            <div class="section-title"><span class="step">2</span><div>Contact &amp; Address Information<small>How and where we can reach you</small></div></div>
            <div class="section-body">
              <div class="row g-3">
                <div class="col-md-6">
                  <label class="form-label">Contact Number</label>
                  <input type="tel" name="contact_number" class="form-control" value="<?= htmlspecialchars($formData['contact_number'] ?? '') ?>" placeholder="09XX-XXX-XXXX">
                </div>
                <div class="col-md-6">
                  <label class="form-label">Email Address</label>
                  <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($formData['email'] ?? '') ?>">
                </div>
                <div class="col-12">
                  <label class="form-label">Complete Address <span class="required-mark">*</span></label>
                  <input type="text" name="address" class="form-control" value="<?= htmlspecialchars($formData['address'] ?? '') ?>" placeholder="House No., Street, Sitio" required>
                </div>
                <div class="col-md-6">
                  <label class="form-label">Purok <span class="required-mark">*</span></label>
                  <select name="purok_id" class="form-select" required>
                    <option value="">Select Purok</option>
                    <?php foreach ($puroks as $p): ?>
                      <option value="<?= $p['id'] ?>" <?= ($formData['purok_id'] ?? 0) == $p['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($p['name']) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>
            </div>
          </div>

          <!-- Socioeconomic Information -->
          <div class="form-card">
            <div class="section-title"><span class="step">3</span><div>Socioeconomic Information<small>Used for program eligibility and statistics</small></div></div>
            <div class="section-body">
              <div class="row g-3">
                <div class="col-md-4">
                  <label class="form-label">Employment Status</label>
                  <select name="employment_status" class="form-select">
                    <option value="">Select</option>
                    <?php foreach (['Employed','Self-employed','Unemployed','Student','Retired'] as $es): ?>
                      <option value="<?= $es ?>" <?= ($formData['employment_status'] ?? '') === $es ? 'selected' : '' ?>><?= $es ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="col-md-4">
                  <label class="form-label">Occupation</label>
                  <input type="text" name="occupation" class="form-control" value="<?= htmlspecialchars($formData['occupation'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                  <label class="form-label">Monthly Income (PHP)</label>
                  <input type="number" name="monthly_income" class="form-control" value="<?= htmlspecialchars($formData['monthly_income'] ?? '0') ?>" min="0" step="0.01">
                </div>
                <div class="col-md-6">
                  <label class="form-label">Educational Attainment</label>
                  <select name="educational_attainment" class="form-select">
                    <option value="">Select</option>
                    <?php foreach (['No Formal Education','Elementary Level','Elementary Graduate','High School Level','High School Graduate','Vocational','College Level','College Graduate','Post Graduate'] as $ea): ?>
                      <option value="<?= $ea ?>" <?= ($formData['educational_attainment'] ?? '') === $ea ? 'selected' : '' ?>><?= $ea ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="col-md-6">
                  <label class="form-label">Voter Status</label>
                  <select name="voter_status" class="form-select">
                    <option value="Not Registered" <?= ($formData['voter_status'] ?? 'Not Registered') === 'Not Registered' ? 'selected' : '' ?>>Not Registered</option>
                    <option value="Registered" <?= ($formData['voter_status'] ?? '') === 'Registered' ? 'selected' : '' ?>>Registered Voter</option>
                  </select>
                </div>
              </div>
            </div>
          </div>

          <!-- Special Categories -->
          <div class="form-card">
            <div class="section-title"><span class="step">4</span><div>Special Categories<small>Select any that apply</small></div></div>
            <div class="section-body">
              <div class="row g-3">
                <div class="col-md-4">
                  <div class="switch-tile"><div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="is_pwd" name="is_pwd" <?= !empty($formData['is_pwd']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="is_pwd">Person with Disability (PWD)</label>
                  </div></div>
                </div>
                <div class="col-md-4">
                  <div class="switch-tile"><div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="is_senior" name="is_senior" <?= !empty($formData['is_senior']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="is_senior">Senior Citizen (60+)</label>
                  </div></div>
                </div>
                <div class="col-md-4">
                  <div class="switch-tile"><div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="is_4ps" name="is_4ps" <?= !empty($formData['is_4ps']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="is_4ps">4Ps Beneficiary</label>
                  </div></div>
                </div>
              </div>
            </div>
          </div>

          <!-- Proof of Identity -->
          <div class="form-card" id="proof-of-identity">
            <div class="section-title"><span class="step">5</span><div>Proof of Identity<small>A photo or scan of one valid ID, to confirm who you are</small></div></div>
            <div class="section-body">
              <?php if (!empty($errors)): ?>
              <div class="alert alert-warning py-2 small mb-3"><i class="fas fa-rotate me-1" aria-hidden="true"></i>For your security, uploaded files are not kept when the form has errors. Please choose your ID photo again.</div>
              <?php endif; ?>
              <div class="row g-3">
                <div class="col-md-7">
                  <label class="form-label" for="id_type">Type of valid ID <span class="required-mark">*</span></label>
                  <select name="id_type" id="id_type" class="form-select" required>
                    <option value="">Select the ID you will upload</option>
                    <?php foreach (RESIDENT_ID_TYPES as $t): ?>
                      <option value="<?= htmlspecialchars($t) ?>" <?= ($formData['id_type'] ?? '') === $t ? 'selected' : '' ?>><?= htmlspecialchars($t) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="col-md-5">
                  <label class="form-label" for="id_number">ID number</label>
                  <input type="text" name="id_number" id="id_number" class="form-control" maxlength="60" autocomplete="off"
                         value="<?= htmlspecialchars($formData['id_number'] ?? '') ?>" placeholder="As printed on the ID">
                </div>
                <div class="col-md-6">
                  <label class="form-label" for="id_front">Front of the ID <span class="required-mark">*</span></label>
                  <input type="file" name="id_front" id="id_front" class="form-control" accept="image/jpeg,image/png,image/webp,application/pdf" required aria-describedby="idHelp">
                  <div class="id-preview" data-for="id_front" hidden></div>
                </div>
                <div class="col-md-6">
                  <label class="form-label" for="id_back">Back of the ID <span class="text-muted fw-normal">(if it has your address or signature)</span></label>
                  <input type="file" name="id_back" id="id_back" class="form-control" accept="image/jpeg,image/png,image/webp,application/pdf" aria-describedby="idHelp">
                  <div class="id-preview" data-for="id_back" hidden></div>
                </div>
              </div>
              <div class="form-text mt-2" id="idHelp">
                JPG, PNG or WebP photo, or a PDF scan, up to 5 MB each. Make sure your name, photo and the ID number are clear and not cut off.
                On a phone, you can take the photo directly.
              </div>
              <div class="form-check mt-3 mb-0">
                <input class="form-check-input" type="checkbox" id="id_consent" name="id_consent" value="1" required <?= !empty($_POST['id_consent']) ? 'checked' : '' ?>>
                <label class="form-check-label small" for="id_consent">
                  This ID is mine. I allow <?= htmlspecialchars($barangayName) ?> to use it only to verify my identity for this registration. It is kept privately and seen only by authorized barangay staff.
                </label>
              </div>
            </div>
          </div>

          <!-- reCAPTCHA Placeholder -->
          <!--
            TODO: Add Google reCAPTCHA v3
            1. Get API keys from https://www.google.com/recaptcha/admin
            2. Include: <script src="https://www.google.com/recaptcha/api.js?render=YOUR_SITE_KEY"></script>
            3. Add to form: <div class="g-recaptcha" data-sitekey="YOUR_SITE_KEY"></div>
            4. Verify on server: POST https://www.google.com/recaptcha/api/siteverify
          -->

          <!-- Terms -->
          <div class="form-card"><div class="section-body">
          <div class="form-check mb-0">
            <input class="form-check-input" type="checkbox" id="terms" name="terms" value="1" required <?= !empty($_POST['terms']) ? 'checked' : '' ?>>
            <label class="form-check-label small" for="terms">
              I certify that the information provided above is true and correct to the best of my knowledge, and I consent to <?= htmlspecialchars($barangayName) ?> collecting and processing my personal data for barangay records and services under the Data Privacy Act of 2012 (RA 10173). I understand that providing false information is punishable by law.
            </label>
          </div>
          </div></div>

          <div class="form-actions">
            <span class="text-muted me-auto" style="font-size:.82rem;"><i class="fas fa-lock me-1"></i>Your information is handled by barangay staff only.</span>
            <a href="<?= $phHomeUrl ?>" class="btn btn-outline-secondary">Cancel</a>
            <button type="submit" class="btn btn-primary">Submit registration</button>
          </div>
        </form>
      <?php endif; ?>

    </div>
  </div>
</div>

<?php require __DIR__ . '/includes/portal-footer.php'; ?>
<script>
// Show a small preview of the chosen ID so applicants can check it is clear before submitting
document.querySelectorAll('#id_front, #id_back').forEach(function (input) {
  input.addEventListener('change', function () {
    const box = document.querySelector('.id-preview[data-for="' + input.id + '"]');
    box.innerHTML = ''; box.hidden = true;
    const f = input.files && input.files[0];
    if (!f) return;
    if (f.size > 5 * 1024 * 1024) { box.hidden = false; box.innerHTML = '<span class="text-danger small"><i class="fas fa-circle-exclamation"></i> This file is larger than 5 MB.</span>'; return; }
    box.hidden = false;
    if (f.type.indexOf('image/') === 0) {
      const img = new Image(); img.alt = 'Preview of the selected ID'; img.src = URL.createObjectURL(f);
      img.onload = function () { URL.revokeObjectURL(img.src); };
      box.appendChild(img);
    }
    const cap = document.createElement('span'); cap.className = 'small text-muted';
    cap.textContent = f.name + ' (' + Math.max(1, Math.round(f.size / 1024)) + ' KB)';
    box.appendChild(cap);
  });
});
</script>
</body>
</html>
