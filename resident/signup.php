<?php
/**
 * DocuNest - Resident Account Sign-up & Family-Based Registration System
 * 
 * Flow:
 * 1. Credential Verification: Matches identity against authoritative resident registry.
 * 2. Family Role Selection: Minimalist 3-role selector (Father, Mother, Child / Other Member).
 * 3. Household Association:
 *    - Father / Mother: Checks existing household. If none, collects household details,
 *      auto-generates HH-001/HH-002, designates head according to rules, and creates QR code.
 *    - Child / Other Member: Scans household QR code or enters invitation code manually,
 *      validates token, and joins verified family household.
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/resident-auth.php';
require_once __DIR__ . '/../includes/resident-verify.php';
require_once __DIR__ . '/../includes/household-qr.php';
require_once __DIR__ . '/../includes/resident-id.php';
require_once __DIR__ . '/../includes/notifications.php';

// Ensure all schema migrations and tables are initialized before transactions run
ensureSchema();
ensureResidentAccountSchema();

if (isResidentLoggedIn()) { redirect(BASE_URL . 'resident/dashboard.php'); }

$settings     = getSettings();
$barangayName = $settings['barangay_name'] ?? 'Barangay Mahayahay';
$systemName   = $settings['system_name']   ?? 'DocuNest';

// Load puroks for household form
$puroks = [];
try {
    $db = getDB();
    $puroks = $db->query("SELECT id, name FROM puroks ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// Handle AJAX token validation for the in-browser QR scanner & manual entry
if (($_GET['ajax'] ?? '') === 'validate_token' || ($_POST['ajax'] ?? '') === 'validate_token') {
    header('Content-Type: application/json');
    $rawToken = trim($_GET['token'] ?? $_POST['token'] ?? '');
    // If user scanned a full URL, extract the token parameter
    if (strpos($rawToken, 'token=') !== false) {
        $parsed = parse_url($rawToken, PHP_URL_QUERY);
        if ($parsed) {
            parse_str($parsed, $queryParams);
            $rawToken = $queryParams['token'] ?? $rawToken;
        }
    }
    $val = validateHouseholdInvitationToken($rawToken);
    if ($val['valid']) {
        echo json_encode([
            'success'   => true,
            'token'     => $rawToken,
            'household' => $val['household'],
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'error'   => $val['error'],
        ]);
    }
    exit;
}

// POST step must take priority over GET step.
// If the URL still carries ?step=verify but the submitted form says step=process_role,
// the GET value must NOT override the POST value, or the wrong handler fires.
$step = (isset($_POST['step']) && $_SERVER['REQUEST_METHOD'] === 'POST')
    ? $_POST['step']
    : ($_GET['step'] ?? 'verify');
$errors = [];
$noMatch = false;
$inviteToken = trim($_GET['invite'] ?? $_GET['token'] ?? $_POST['invite_token'] ?? $_SESSION['pending_signup']['invite_token'] ?? '');

// Retain form inputs
$f = $_SESSION['pending_signup_input'] ?? [];

// ---- STEP 1: Process Credential Verification --------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $step === 'verify') {
    $f = [
        'first_name'     => cleanNormalizeText($_POST['first_name'] ?? ''),
        'middle_name'    => cleanNormalizeText($_POST['middle_name'] ?? ''),
        'last_name'      => cleanNormalizeText($_POST['last_name'] ?? ''),
        'suffix'         => cleanNormalizeText($_POST['suffix'] ?? ''),
        'date_of_birth'  => trim($_POST['date_of_birth'] ?? ''),
        'gender'         => trim($_POST['gender'] ?? ''),
        'username'       => strtolower(trim($_POST['username'] ?? '')),
        'email'          => trim($_POST['email'] ?? ''),
        'contact_number' => trim($_POST['contact_number'] ?? ''),
        // New resident application (not yet in the barangay records)
        'applicant_type' => ($_POST['applicant_type'] ?? '') === 'new' && !isCloudNode() ? 'new' : 'existing',
        'civil_status'   => trim($_POST['civil_status'] ?? ''),
        'purok_id'       => (int)($_POST['purok_id'] ?? 0),
        'address'        => cleanNormalizeText($_POST['address'] ?? ''),
        'id_type'        => trim($_POST['id_type'] ?? ''),
        'id_number'      => mb_substr(cleanNormalizeText($_POST['id_number'] ?? ''), 0, 60),
    ];
    $isNewResident = $f['applicant_type'] === 'new';
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['password_confirm'] ?? '';
    $inviteToken = trim($_POST['invite_token'] ?? '');

    // 1. CSRF Token
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Security token mismatch. Please refresh the page and try again.';
    }

    // 2. Rate limit: max 1 attempt per 2 minutes
    if (isset($_SESSION['resident_signup_at']) && time() - $_SESSION['resident_signup_at'] < 120) {
        $errors[] = 'An account registration was just attempted from this browser. Please wait 2 minutes before submitting again.';
    }

    // 3. Validation
    if (empty($errors)) {
        if (mb_strlen($f['first_name']) < 2)   $errors[] = 'Please enter your first name.';
        if (mb_strlen($f['last_name']) < 2)    $errors[] = 'Please enter your last name.';
        
        if (empty($f['date_of_birth'])) {
            $errors[] = 'Date of birth is required.';
        } elseif (!isValidDate($f['date_of_birth'])) {
            $errors[] = 'Please enter a valid date of birth (YYYY-MM-DD).';
        } elseif (strtotime($f['date_of_birth']) > time()) {
            $errors[] = 'Date of birth cannot be in the future.';
        }

        if (empty($f['gender']) || !in_array($f['gender'], ['Male', 'Female', 'Other'], true)) {
            $errors[] = 'Please select your gender (Male, Female, or Other).';
        }

        if (!preg_match('/^[a-z0-9._]{4,30}$/', $f['username'])) {
            $errors[] = 'Username must be 4 to 30 characters: letters, numbers, dots or underscores only.';
        } elseif (residentLoginTaken('username', $f['username'])) {
            $errors[] = 'That username is already taken. Please choose another.';
        }

        if ($f['email'] !== '') {
            if (!filter_var($f['email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Please enter a valid email address.';
            } elseif (residentLoginTaken('email', $f['email'])) {
                $errors[] = 'That email address is already used by another account.';
            }
        }

        if ($f['contact_number'] !== '' && !preg_match('/^[0-9+\-\s()]{7,20}$/', $f['contact_number'])) {
            $errors[] = 'Please enter a valid contact number.';
        }

        if ($pwErr = residentPasswordError($password, $confirm)) {
            $errors[] = $pwErr;
        }

        if (empty($_POST['terms'])) {
            $errors[] = 'Please agree to the data privacy notice and terms.';
        }

        if ($isNewResident) {
            if (!in_array($f['civil_status'], ['Single', 'Married', 'Widowed', 'Separated', 'Divorced'], true)) $errors[] = 'Please select your civil status.';
            if ($f['purok_id'] <= 0 || !in_array($f['purok_id'], array_map('intval', array_column($puroks, 'id')), true)) $errors[] = 'Please select your purok.';
            if (mb_strlen($f['address']) < 3) $errors[] = 'Please enter your house number / street / sitio.';
            if (!in_array($f['id_type'], RESIDENT_ID_TYPES, true)) $errors[] = 'Please choose the type of valid ID you are uploading.';
            [$idExt, $idErr]      = residentIdCheck($_FILES['id_front'] ?? null, 'front', true);
            [$idBackExt, $idErr2] = residentIdCheck($_FILES['id_back'] ?? null, 'back', false);
            if ($idErr)  $errors[] = $idErr;
            if ($idErr2) $errors[] = $idErr2;
            if (empty($_POST['id_consent'])) $errors[] = 'Please confirm that the ID is yours and that the barangay may use it to verify your identity.';
        }
    }

    // 4a. New resident: create a pending resident record + pending account, reviewed together by staff
    if (empty($errors) && $isNewResident) {
        $existing = null;
        try { $existing = findExistingResident($f); } catch (Exception $e) {}
        if ($existing) {
            $errors[] = match ($existing['status']) {
                'pending'  => 'An application for this person is already waiting for barangay approval. You do not need to apply again.',
                'inactive' => 'This person already has an inactive record with the barangay. Please visit the barangay hall to have it reactivated.',
                default    => 'You are already in the barangay records. Choose "I\'m in the barangay records" above to create your account.',
            };
        }
    }
    if (empty($errors) && $isNewResident) {
        $idFile = $idFileBack = null;
        try {
            $db = getDB();
            $db->beginTransaction();
            $idFile     = residentIdStore($idExt, $_FILES['id_front']['tmp_name']);
            $idFileBack = $idBackExt ? residentIdStore($idBackExt, $_FILES['id_back']['tmp_name']) : null;

            $db->prepare(
                "INSERT INTO residents
                 (resident_no, first_name, middle_name, last_name, suffix, date_of_birth, gender, civil_status, nationality,
                  contact_number, email, address, purok_id, id_type, id_number, id_file, id_file_back, id_uploaded_at, status, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Filipino', ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 'pending', NOW())"
            )->execute([
                generateResidentNo(), $f['first_name'], $f['middle_name'] ?: null, $f['last_name'], $f['suffix'] ?: null,
                $f['date_of_birth'], standardizeGender($f['gender']), $f['civil_status'],
                $f['contact_number'] ?: null, $f['email'] ?: null, $f['address'], $f['purok_id'],
                $f['id_type'], $f['id_number'] ?: null, $idFile, $idFileBack,
            ]);
            $newResident = ['id' => (int)$db->lastInsertId()];

            $queued = queuePendingVerification($db, $f + ['password' => $password], $newResident, 'New resident application');
            if (!$queued['success']) throw new RuntimeException($queued['error'] ?? 'Could not submit the application.');

            $db->commit();
            notifyStaffNewVerification((int)$queued['verification_id']);
            notifySignupReceived($f, false);
            unset($_SESSION['pending_signup_input']);
            $_SESSION['resident_signup_at'] = time();
            setFlash('success', "Thank you! Your application as a new resident of {$barangayName} was submitted. Barangay staff will check your details and ID. You can sign in with your username once it is approved.");
            redirect(BASE_URL . 'login.php');
        } catch (Throwable $e) {
            if (isset($db) && $db->inTransaction()) $db->rollBack();
            residentIdDiscard($idFile, $idFileBack);
            error_log('New resident application error: ' . $e->getMessage());
            $errors[] = 'Your application could not be submitted. Please try again later.';
        }
    }

    // 4b. Match against authoritative resident registry
    if (empty($errors) && !$isNewResident) {
        try {
            $db = getDB();
            $matchResult = searchResidentMatch($db, $f);

            if ($matchResult['status'] === 'exact_match') {
                $resident = $matchResult['resident'];

                // Check Duplicate Account: does this resident already have a user account?
                $existingAcc = checkResidentAlreadyHasAccount($db, (int)$resident['id']);
                if ($existingAcc) {
                    $errors[] = 'This resident already has a registered account. Please log in or contact the barangay administrator.';
                } else {
                    // Check if resident is already linked to a household in barangay records
                    $existingHh = getResidentHousehold((int)$resident['id']);

                    // Save verified resident and registration details in session for the next step
                    $_SESSION['pending_signup'] = [
                        'resident'       => $resident,
                        'account_input'  => $f,
                        'password'       => $password,
                        'existing_hh'    => $existingHh,
                        'invite_token'   => $inviteToken,
                        'verified_at'    => time(),
                    ];
                    $_SESSION['pending_signup_input'] = $f;

                    // Advance to Step 2: Role Selection
                    $step = 'role';
                }

            } elseif ($matchResult['status'] === 'ambiguous') {
                // Ambiguous or multiple matches: route to administrator review queue
                $f['password'] = $password;
                $queueResult = queuePendingVerification($db, $f, $matchResult['resident'], $matchResult['reason']);

                if ($queueResult['success']) {
                    notifyStaffNewVerification((int)$queueResult['verification_id']);
                    notifySignupReceived($f, false);
                    $_SESSION['resident_signup_at'] = time();
                    setFlash('warning', "Your registration details have been submitted for barangay verification. Because staff review is required (" . htmlspecialchars($matchResult['reason']) . "), an administrator will examine your record before your account is activated. Please check back later or contact the barangay office.");
                    redirect(BASE_URL . 'login.php');
                } else {
                    $errors[] = $queueResult['error'] ?? 'Could not submit verification request. Please try again.';
                }

            } else {
                // No match: safely decline automatic account creation without leaking records
                $noMatch = true;
                $errors[] = 'We could not find a matching resident record. Please check your information or contact the barangay office for verification.';
            }

        } catch (Exception $e) {
            error_log('Registration matching error: ' . $e->getMessage());
            $errors[] = 'A server error occurred during verification. Please try again later.';
        }
    }
}

// ---- STEP 2: Process Family Role Selection ---------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $step === 'process_role') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Security token mismatch. Please try again.';
        $step = 'role';
    } elseif (empty($_SESSION['pending_signup'])) {
        $errors[] = 'Session expired. Please verify your credentials again.';
        $step = 'verify';
    } else {
        $selectedRole = sanitize($_POST['family_role'] ?? '');
        if (!in_array($selectedRole, ['Father', 'Mother', 'Child'], true)) {
            $errors[] = 'Please select a valid family role.';
            $step = 'role';
        } else {
            $_SESSION['pending_signup']['family_role'] = $selectedRole;
            $existingHh = $_SESSION['pending_signup']['existing_hh'] ?? null;

            if ($existingHh) {
                // Resident is already in a household -> Complete registration directly without creating duplicate
                $regResult = completeResidentRegistrationWithExistingHousehold(
                    $_SESSION['pending_signup']['resident'],
                    $_SESSION['pending_signup']['account_input'],
                    $_SESSION['pending_signup']['password'],
                    $existingHh,
                    $selectedRole
                );

                if ($regResult['success']) {
                    notifySignupReceived($_SESSION['pending_signup']['account_input'], true, ['Household' => $existingHh['household_no'] ?? '']);
                    unset($_SESSION['pending_signup'], $_SESSION['pending_signup_input']);
                    $_SESSION['resident_signup_at'] = time();
                    startResidentSession([
                        'id'        => $regResult['user_id'],
                        'username'  => $regResult['username'],
                        'full_name' => $regResult['full_name'],
                    ]);
                    setFlash('success', "Welcome, {$regResult['full_name']}! Your account has been verified and linked to your existing Household {$existingHh['household_no']}.");
                    redirect(BASE_URL . 'resident/dashboard.php');
                } else {
                    $errors[] = $regResult['error'] ?? 'Could not complete registration.';
                    $step = 'role';
                }

            } elseif ($selectedRole === 'Child') {
                // Child or other household member: advance to join household via QR or code
                $step = 'join_household';
            } else {
                // Father or Mother: advance to Household Information Form
                $step = 'household_info';
            }
        }
    }
}

// ---- STEP 3A: Process Father/Mother Household Creation ---------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $step === 'process_household') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Security token mismatch. Please try again.';
        $step = 'household_info';
    } elseif (empty($_SESSION['pending_signup'])) {
        $errors[] = 'Session expired. Please verify your credentials again.';
        $step = 'verify';
    } else {
        $hhData = [
            'address'    => sanitize($_POST['address'] ?? ''),
            'purok_id'   => (int)($_POST['purok_id'] ?? 0),
            'house_type' => sanitize($_POST['house_type'] ?? 'Concrete'),
            'notes'      => sanitize($_POST['notes'] ?? ''),
        ];
        $isDesignatedHead = isset($_POST['is_head']) && $_POST['is_head'] === '1';
        $familyRole       = $_SESSION['pending_signup']['family_role'] ?? 'Father';

        if (empty($hhData['address'])) {
            $errors[] = 'Household address is required.';
            $step = 'household_info';
        } elseif ($hhData['purok_id'] <= 0) {
            $errors[] = 'Please select a Purok for the household.';
            $step = 'household_info';
        } else {
            // Execute atomic registration + household creation transaction
            $regResult = completeFatherMotherRegistration(
                $_SESSION['pending_signup']['resident'],
                $_SESSION['pending_signup']['account_input'],
                $_SESSION['pending_signup']['password'],
                $familyRole,
                $isDesignatedHead,
                $hhData
            );

            if ($regResult['success']) {
                notifySignupReceived($_SESSION['pending_signup']['account_input'], true, ['Household' => $regResult['household_no'] ?? '']);
                unset($_SESSION['pending_signup'], $_SESSION['pending_signup_input']);
                $_SESSION['resident_signup_at'] = time();
                startResidentSession([
                    'id'        => $regResult['user_id'],
                    'username'  => $regResult['username'],
                    'full_name' => $regResult['full_name'],
                ]);
                setFlash('success', "Welcome, {$regResult['full_name']}! Your identity was verified, Household {$regResult['household_no']} was automatically created, and your household QR invitation code is ready.");
                redirect(BASE_URL . 'resident/dashboard.php');
            } else {
                $errors[] = $regResult['error'] ?? 'Could not create household. Please try again.';
                $step = 'household_info';
            }
        }
    }
}

// ---- STEP 3B: Process Child / Member QR Joining ----------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $step === 'process_join') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Security token mismatch. Please try again.';
        $step = 'join_household';
    } elseif (empty($_SESSION['pending_signup'])) {
        $errors[] = 'Session expired. Please verify your credentials again.';
        $step = 'verify';
    } else {
        $rawToken   = trim($_POST['join_token'] ?? '');
        $memberRole = sanitize($_POST['specific_role'] ?? 'Child');

        // Extract token if raw string is a full URL
        if (strpos($rawToken, 'token=') !== false) {
            $parsed = parse_url($rawToken, PHP_URL_QUERY);
            if ($parsed) {
                parse_str($parsed, $queryParams);
                $rawToken = $queryParams['token'] ?? $rawToken;
            }
        }

        $val = validateHouseholdInvitationToken($rawToken);
        if (!$val['valid']) {
            $errors[] = $val['error'];
            $step = 'join_household';
        } else {
            // Execute atomic registration + household joining transaction
            $regResult = completeChildMemberRegistration(
                $_SESSION['pending_signup']['resident'],
                $_SESSION['pending_signup']['account_input'],
                $_SESSION['pending_signup']['password'],
                $memberRole,
                (int)$val['household']['id'],
                $rawToken
            );

            if ($regResult['success']) {
                notifySignupReceived($_SESSION['pending_signup']['account_input'], true, ['Household' => $regResult['household_no'] ?? '']);
                unset($_SESSION['pending_signup'], $_SESSION['pending_signup_input']);
                $_SESSION['resident_signup_at'] = time();
                startResidentSession([
                    'id'        => $regResult['user_id'],
                    'username'  => $regResult['username'],
                    'full_name' => $regResult['full_name'],
                ]);
                setFlash('success', "Welcome, {$regResult['full_name']}! You have successfully verified your identity and joined Household {$regResult['household_no']}.");
                redirect(BASE_URL . 'resident/dashboard.php');
            } else {
                $errors[] = $regResult['error'] ?? 'Could not join household. Please try again.';
                $step = 'join_household';
            }
        }
    }
}

// ---- Registration Transaction Helper Functions ---------------------------------

/**
 * Completes registration for a resident who already belongs to an existing household.
 */
function completeResidentRegistrationWithExistingHousehold(array $residentRecord, array $accountInput, string $password, array $existingHh, string $familyRole): array {
    $db = getDB();
    $inParentTx = $db->inTransaction();
    if (!$inParentTx) {
        $db->beginTransaction();
    }
    try {
        $accountInput['password'] = $password;
        $acc = registerVerifiedResidentAccount($db, $accountInput, $residentRecord);
        if (!$acc['success']) {
            if (!$inParentTx && $db->inTransaction()) {
                $db->rollBack();
            }
            return $acc;
        }

        // Link in household_members if not already there
        $db->prepare("INSERT IGNORE INTO household_members (household_id, resident_id, relationship, created_at)
                      VALUES (?, ?, ?, NOW())")
           ->execute([(int)$existingHh['id'], (int)$residentRecord['id'], $familyRole]);

        if (!$inParentTx && $db->inTransaction()) {
            $db->commit();
        }
        return $acc;
    } catch (Throwable $e) {
        if (!$inParentTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Creates user account, links resident, creates household, designates head, and generates QR token.
 */
function completeFatherMotherRegistration(array $residentRecord, array $accountInput, string $password, string $familyRole, bool $isDesignatedHead, array $hhData): array {
    $db = getDB();
    $inParentTx = $db->inTransaction();
    if (!$inParentTx) {
        $db->beginTransaction();
    }
    try {
        $residentId = (int)$residentRecord['id'];
        
        // 1. Create user account and link to resident
        $accountInput['password'] = $password;
        $acc = registerVerifiedResidentAccount($db, $accountInput, $residentRecord);
        if (!$acc['success']) {
            if (!$inParentTx && $db->inTransaction()) {
                $db->rollBack();
            }
            return $acc;
        }
        $userId = (int)$acc['user_id'];

        // 2. Create household and generate QR token
        $hhResult = createHouseholdWithResident($db, $hhData, $residentId, $familyRole, $isDesignatedHead, $userId);
        if (!$hhResult['success']) {
            if (!$inParentTx && $db->inTransaction()) {
                $db->rollBack();
            }
            return $hhResult;
        }

        if (!$inParentTx && $db->inTransaction()) {
            $db->commit();
        }
        return array_merge($acc, [
            'household_id' => $hhResult['household_id'],
            'household_no' => $hhResult['household_no'],
            'qr_token'     => $hhResult['token'],
        ]);
    } catch (Throwable $e) {
        if (!$inParentTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Creates user account, links resident, and assigns to household via QR token.
 */
function completeChildMemberRegistration(array $residentRecord, array $accountInput, string $password, string $familyRole, int $householdId, string $rawToken): array {
    $db = getDB();
    $inParentTx = $db->inTransaction();
    if (!$inParentTx) {
        $db->beginTransaction();
    }
    try {
        $residentId = (int)$residentRecord['id'];

        // 1. Create user account and link to resident
        $accountInput['password'] = $password;
        $acc = registerVerifiedResidentAccount($db, $accountInput, $residentRecord);
        if (!$acc['success']) {
            if (!$inParentTx && $db->inTransaction()) {
                $db->rollBack();
            }
            return $acc;
        }
        $userId = (int)$acc['user_id'];

        // 2. Join household
        $joinResult = joinResidentToHousehold($db, $householdId, $residentId, $familyRole, $rawToken, $userId);
        if (!$joinResult['success']) {
            if (!$inParentTx && $db->inTransaction()) {
                $db->rollBack();
            }
            return $joinResult;
        }

        if (!$inParentTx && $db->inTransaction()) {
            $db->commit();
        }
        return array_merge($acc, [
            'household_id' => $householdId,
            'household_no' => $joinResult['household_no'],
        ]);
    } catch (Throwable $e) {
        if (!$inParentTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

$csrf = generateCsrfToken();
$v = fn($k) => htmlspecialchars((string)($f[$k] ?? ''));
$verifiedRes = $_SESSION['pending_signup']['resident'] ?? null;
$existingHh  = $_SESSION['pending_signup']['existing_hh'] ?? null;
?>
<!DOCTYPE html>
<html lang="en" data-theme="portal" data-bs-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Resident Account Registration - <?= htmlspecialchars($systemName) ?></title>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/fontawesome/css/all.min.css">
<link rel="stylesheet" href="<?= asset('assets/css/public.css') ?>">
<style>
/* Multi-step progress bar */
.wizard-progress {
  display: flex;
  justify-content: space-between;
  position: relative;
  margin-bottom: 28px;
}
/* Step 1: "I'm in the barangay records" / "I'm a new resident" */
.applicant-choice {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;
  margin: 0;
  padding: 0;
  border: 0;
}
.applicant-option { position: relative; cursor: pointer; margin: 0; }
.applicant-option input { position: absolute; opacity: 0; pointer-events: none; }
.applicant-option-body {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  height: 100%;
  padding: 14px 16px;
  background: #ffffff;
  border: 1.5px solid #E2E8F0;
  border-radius: 12px;
  transition: border-color .15s, box-shadow .15s, background .15s;
}
.applicant-option-body strong { display: block; color: #1E293B; font-size: 0.95rem; }
.applicant-option-body small { display: block; color: #64748B; font-size: 0.82rem; line-height: 1.45; margin-top: 2px; }
.applicant-option-icon {
  flex-shrink: 0;
  width: 36px; height: 36px;
  display: grid; place-items: center;
  border-radius: 50%;
  background: #F1F5F9; color: #64748B;
  transition: background .15s, color .15s;
}
.applicant-option:hover .applicant-option-body { border-color: #93C5FD; }
.applicant-option input:checked + .applicant-option-body {
  border-color: #2563EB;
  background: #EFF6FF;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, .12);
}
.applicant-option input:checked + .applicant-option-body .applicant-option-icon { background: #2563EB; color: #ffffff; }
.applicant-option input:focus-visible + .applicant-option-body { outline: 2px solid #2563EB; outline-offset: 2px; }
@media (max-width: 575.98px) { .applicant-choice { grid-template-columns: 1fr; } }

/* Parts of the form shown for only one kind of applicant */
#signupForm .only-new { display: none; }
#signupForm.is-new-resident .only-new { display: block; }
#signupForm.is-new-resident span.only-new, #signupForm.is-new-resident small.only-new { display: inline; }
#signupForm.is-new-resident small.only-new { display: block; }
#signupForm.is-new-resident .only-existing { display: none; }

/* Connector line at circle height, from the first circle's center to the last's
   (three equal-width steps, so the centers sit at 1/6 and 5/6 of the width) */
.wizard-progress::before {
  content: '';
  position: absolute;
  top: 19px;
  left: calc(100% / 6);
  right: calc(100% / 6);
  height: 3px;
  background: #e2e8f0;
  transform: translateY(-50%);
  z-index: 1;
}
.wizard-step {
  position: relative;
  z-index: 2;
  flex: 1 1 0;
  min-width: 0;
  padding: 0 6px;
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
}
.wizard-step-circle {
  width: 38px;
  height: 38px;
  border-radius: 50%;
  background: #f1f5f9;
  border: 2px solid #cbd5e1;
  color: #64748b;
  display: flex;
  align-items: center;
  justify-content: center;
  font-weight: 700;
  font-size: 0.95rem;
  transition: all .2s ease;
}
.wizard-step.is-active .wizard-step-circle {
  background: #2563eb;
  border-color: #2563eb;
  color: #ffffff;
  box-shadow: 0 0 0 4px rgba(37,99,235,0.2);
}
.wizard-step.is-done .wizard-step-circle {
  background: #16a34a;
  border-color: #16a34a;
  color: #ffffff;
}
.wizard-step-label {
  font-size: 0.78rem;
  font-weight: 600;
  color: #64748b;
  margin-top: 6px;
  text-align: center;
}
.wizard-step.is-active .wizard-step-label {
  color: #1e3a8a;
  font-weight: 700;
}

/* Minimalist Role Selection Cards */
.role-cards-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: 16px;
  margin-top: 20px;
}
.role-card-label {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
  background: #ffffff;
  border: 2px solid #e2e8f0;
  border-radius: 12px;
  padding: 24px 18px;
  cursor: pointer;
  transition: all .2s ease;
}
.role-card-label:hover {
  border-color: #93c5fd;
  transform: translateY(-2px);
  box-shadow: 0 6px 16px rgba(37,99,235,0.08);
}
.role-card-radio {
  position: absolute;
  top: 14px;
  right: 14px;
  width: 20px;
  height: 20px;
}
.role-card-radio:checked + .role-card-content {
  color: #1e3a8a;
}
.role-card-label:has(.role-card-radio:checked) {
  border-color: #2563eb;
  background: #f0f7ff;
  box-shadow: 0 0 0 3px rgba(37,99,235,0.2);
}
.role-icon-box {
  width: 60px;
  height: 60px;
  border-radius: 50%;
  background: #eef2ff;
  color: #3b82f6;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 1.6rem;
  margin-bottom: 14px;
  transition: all .2s ease;
}
.role-card-label:has(.role-card-radio:checked) .role-icon-box {
  background: #2563eb;
  color: #ffffff;
}
.role-title {
  font-size: 1.1rem;
  font-weight: 700;
  margin-bottom: 6px;
  color: #0f172a;
}
.role-desc {
  font-size: 0.84rem;
  color: #64748b;
  line-height: 1.4;
}

/* Scanner styles */
#reader {
  width: 100%;
  max-width: 440px;
  margin: 0 auto;
  border-radius: 12px;
  overflow: hidden;
  border: 2px dashed #cbd5e1;
}
.verified-banner {
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 10px;
  padding: 14px 18px;
  margin-bottom: 22px;
}
</style>
</head>
<body>
<?php require __DIR__ . '/../includes/portal-header.php'; ?>

<header class="page-banner" id="main" tabindex="-1">
  <div class="container">
    <div class="row justify-content-center">
      <div class="col-lg-8 text-center">
        <a href="<?= BASE_URL ?>" class="back justify-content-center mb-2"><i class="fas fa-arrow-left" style="font-size:.7rem;"></i><?= htmlspecialchars($barangayName) ?> Portal</a>
        <h1>Family-Based Resident Registration</h1>
        <p>Verify your official record, select your family role, and connect your household registry.</p>
      </div>
    </div>
  </div>
</header>

<div class="container pb-5 banner-overlap">
  <div class="row justify-content-center">
    <div class="col-lg-8">

      <!-- Wizard Progress Indicators -->
      <div class="wizard-progress">
        <div class="wizard-step <?= $step === 'verify' ? 'is-active' : 'is-done' ?>">
          <div class="wizard-step-circle">1</div>
          <div class="wizard-step-label">Credential Verification</div>
        </div>
        <div class="wizard-step <?= $step === 'role' ? 'is-active' : ($step !== 'verify' ? 'is-done' : '') ?>">
          <div class="wizard-step-circle">2</div>
          <div class="wizard-step-label">Family Role</div>
        </div>
        <div class="wizard-step <?= in_array($step, ['household_info', 'join_household'], true) ? 'is-active' : '' ?>">
          <div class="wizard-step-circle">3</div>
          <div class="wizard-step-label">Household Link</div>
        </div>
      </div>

      <?php if (!empty($errors)): ?>
        <div class="alert alert-danger shadow-sm mb-4">
          <div class="fw-bold mb-1"><i class="fas fa-circle-exclamation me-2"></i>Please review the following:</div>
          <ul class="mb-0 ps-3">
            <?php foreach ($errors as $err): ?><li><?= htmlspecialchars($err) ?></li><?php endforeach; ?>
          </ul>
          <?php if ($noMatch): ?>
            <div class="mt-3 p-3 bg-light rounded small text-dark border">
              <i class="fas fa-lightbulb me-1 text-warning"></i>
              <strong>Not yet registered as a resident in <?= htmlspecialchars($barangayName) ?>?</strong><br>
              If you recently moved here or have not registered with the barangay yet, choose
              <a href="<?= BASE_URL ?>register.php" class="fw-semibold text-primary" data-switch-to-new>"I'm a new resident"</a>
              below to apply, or visit the barangay hall during office hours.
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>


      <!-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• -->
      <!-- STAGE 1: CREDENTIAL VERIFICATION FORM                                 -->
      <!-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• -->
      <?php if ($step === 'verify'): ?>
        <?php $isNewMode = ($f['applicant_type'] ?? '') === 'new'; ?>
        <form method="POST" action="" novalidate id="signupForm" enctype="multipart/form-data" class="<?= $isNewMode ? 'is-new-resident' : '' ?>">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
          <input type="hidden" name="step" value="verify">
          <?php if ($inviteToken): ?><input type="hidden" name="invite_token" value="<?= htmlspecialchars($inviteToken) ?>"><?php endif; ?>

          <?php if (!isCloudNode()): ?>
          <!-- Who is signing up: someone already in the barangay records, or a new resident -->
          <fieldset class="applicant-choice mb-4">
            <legend class="visually-hidden">Are you already in the barangay records?</legend>
            <label class="applicant-option">
              <input type="radio" name="applicant_type" value="existing" <?= $isNewMode ? '' : 'checked' ?>>
              <span class="applicant-option-body">
                <span class="applicant-option-icon"><i class="fas fa-id-card" aria-hidden="true"></i></span>
                <span><strong>I'm in the barangay records</strong><small>Match my existing record and create my account now.</small></span>
              </span>
            </label>
            <label class="applicant-option">
              <input type="radio" name="applicant_type" value="new" <?= $isNewMode ? 'checked' : '' ?>>
              <span class="applicant-option-body">
                <span class="applicant-option-icon"><i class="fas fa-user-plus" aria-hidden="true"></i></span>
                <span><strong>I'm a new resident</strong><small>Not registered yet? Apply here; staff will approve your record and account.</small></span>
              </span>
            </label>
          </fieldset>
          <?php endif; ?>

          <div class="alert alert-info d-flex align-items-center gap-2 mb-4 shadow-sm">
            <i class="fas fa-shield-halved fa-lg text-primary"></i>
            <div class="only-existing">
              <strong>Authoritative Barangay Record Matching:</strong>
              Enter your exact details as recorded with the barangay. We will match your Full Name, Date of Birth, and Gender to verify your record.
            </div>
            <div class="only-new">
              <strong>New Resident Application:</strong>
              Fill in your details and upload a valid ID. Barangay staff will review your application, and you can sign in once it is approved.
            </div>
          </div>

          <!-- Identity Verification Section -->
          <div class="form-card mb-4 shadow-sm">
            <div class="section-title">
              <span class="step"><i class="fas fa-id-card"></i></span>
              <div>
                <span class="only-existing">Resident Identity Verification</span><span class="only-new">Personal Information</span>
                <small class="only-existing">Must match your official barangay resident record exactly.</small>
                <small class="only-new">Enter your name exactly as it appears on your valid ID.</small>
              </div>
            </div>
            <div class="section-body">
              <div class="row g-3">
                <div class="col-md-6">
                  <label class="form-label" for="first_name">First Name <span class="text-danger">*</span></label>
                  <input type="text" id="first_name" name="first_name" class="form-control" maxlength="80" 
                         value="<?= $v('first_name') ?>" placeholder="e.g. Juan" required autocomplete="given-name">
                </div>

                <div class="col-md-6">
                  <label class="form-label" for="middle_name">Middle Name <span class="text-muted small">(Leave blank if none)</span></label>
                  <input type="text" id="middle_name" name="middle_name" class="form-control" maxlength="80" 
                         value="<?= $v('middle_name') ?>" placeholder="e.g. Reyes" autocomplete="additional-name">
                </div>

                <div class="col-md-8">
                  <label class="form-label" for="last_name">Last Name <span class="text-danger">*</span></label>
                  <input type="text" id="last_name" name="last_name" class="form-control" maxlength="80" 
                         value="<?= $v('last_name') ?>" placeholder="e.g. Dela Cruz" required autocomplete="family-name">
                </div>

                <div class="col-md-4">
                  <label class="form-label" for="suffix">Suffix <span class="text-muted small">(Optional)</span></label>
                  <input type="text" id="suffix" name="suffix" class="form-control" maxlength="20" 
                         value="<?= $v('suffix') ?>" placeholder="e.g. Jr., Sr., III" autocomplete="honorific-suffix">
                </div>

                <div class="col-md-6">
                  <label class="form-label" for="date_of_birth">Date of Birth <span class="text-danger">*</span></label>
                  <input type="date" id="date_of_birth" name="date_of_birth" class="form-control" 
                         value="<?= $v('date_of_birth') ?>" max="<?= date('Y-m-d') ?>" required autocomplete="bday">
                  <div class="form-text">Must match the date on your birth certificate / barangay record.</div>
                </div>

                <div class="col-md-6">
                  <label class="form-label" for="gender">Gender <span class="text-danger">*</span></label>
                  <select id="gender" name="gender" class="form-select" required autocomplete="sex">
                    <option value="">Select Gender</option>
                    <option value="Male"   <?= ($f['gender'] ?? '') === 'Male'   ? 'selected' : '' ?>>Male</option>
                    <option value="Female" <?= ($f['gender'] ?? '') === 'Female' ? 'selected' : '' ?>>Female</option>
                    <option value="Other"  <?= ($f['gender'] ?? '') === 'Other'  ? 'selected' : '' ?>>Other</option>
                  </select>
                </div>
              </div>
            </div>
          </div>

          <!-- New resident only: address and proof of identity -->
          <div class="form-card mb-4 shadow-sm only-new">
            <div class="section-title">
              <span class="step"><i class="fas fa-house-user"></i></span>
              <div>
                Address &amp; Valid ID
                <small>Needed so the barangay can verify that you live in <?= htmlspecialchars($barangayName) ?>.</small>
              </div>
            </div>
            <div class="section-body">
              <div class="row g-3">
                <div class="col-md-6">
                  <label class="form-label" for="civil_status">Civil Status <span class="text-danger">*</span></label>
                  <select id="civil_status" name="civil_status" class="form-select" data-new-required>
                    <option value="">Select Civil Status</option>
                    <?php foreach (['Single', 'Married', 'Widowed', 'Separated', 'Divorced'] as $cs): ?>
                      <option value="<?= $cs ?>" <?= ($f['civil_status'] ?? '') === $cs ? 'selected' : '' ?>><?= $cs ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="col-md-6">
                  <label class="form-label" for="purok_id">Purok <span class="text-danger">*</span></label>
                  <select id="purok_id" name="purok_id" class="form-select" data-new-required>
                    <option value="">Select Purok</option>
                    <?php foreach ($puroks as $p): ?>
                      <option value="<?= (int)$p['id'] ?>" <?= (int)($f['purok_id'] ?? 0) === (int)$p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="col-12">
                  <label class="form-label" for="address">House No. / Street / Sitio <span class="text-danger">*</span></label>
                  <input type="text" id="address" name="address" class="form-control" maxlength="255"
                         value="<?= $v('address') ?>" placeholder="e.g. 123 Rizal St., Sitio New Paradise" autocomplete="street-address" data-new-required>
                </div>
                <div class="col-md-6">
                  <label class="form-label" for="id_type">Valid ID Type <span class="text-danger">*</span></label>
                  <select id="id_type" name="id_type" class="form-select" data-new-required>
                    <option value="">Select ID Type</option>
                    <?php foreach (RESIDENT_ID_TYPES as $it): ?>
                      <option value="<?= htmlspecialchars($it) ?>" <?= ($f['id_type'] ?? '') === $it ? 'selected' : '' ?>><?= htmlspecialchars($it) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="col-md-6">
                  <label class="form-label" for="id_number">ID Number <span class="text-muted small">(Optional)</span></label>
                  <input type="text" id="id_number" name="id_number" class="form-control" maxlength="60" value="<?= $v('id_number') ?>">
                </div>
                <div class="col-md-6">
                  <label class="form-label" for="id_front">Photo of ID: Front <span class="text-danger">*</span></label>
                  <input type="file" id="id_front" name="id_front" class="form-control" accept="image/jpeg,image/png,image/webp,application/pdf" data-new-required>
                </div>
                <div class="col-md-6">
                  <label class="form-label" for="id_back">Photo of ID: Back <span class="text-muted small">(Optional)</span></label>
                  <input type="file" id="id_back" name="id_back" class="form-control" accept="image/jpeg,image/png,image/webp,application/pdf">
                </div>
                <div class="col-12">
                  <div class="form-text mt-0">JPG, PNG, WebP or PDF, up to 5 MB each. Make sure your name and photo are clear.</div>
                  <div class="form-check mt-2">
                    <input class="form-check-input" type="checkbox" id="id_consent" name="id_consent" value="1" data-new-required <?= !empty($_POST['id_consent']) ? 'checked' : '' ?>>
                    <label class="form-check-label small" for="id_consent">This ID is mine, and the barangay may use it to verify my identity.</label>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- Account Login Credentials Section -->
          <div class="form-card mb-4 shadow-sm">
            <div class="section-title">
              <span class="step"><i class="fas fa-lock"></i></span>
              <div>
                Account Credentials
                <small>You will use these credentials to log in to your resident portal.</small>
              </div>
            </div>
            <div class="section-body">
              <div class="row g-3">
                <div class="col-md-6">
                  <label class="form-label" for="username">Username <span class="text-danger">*</span></label>
                  <input type="text" id="username" name="username" class="form-control" maxlength="30" 
                         value="<?= $v('username') ?>" required autocomplete="username" pattern="[A-Za-z0-9._]{4,30}">
                  <div class="form-text">4 to 30 characters: letters, numbers, dots, or underscores.</div>
                </div>

                <div class="col-md-6">
                  <label class="form-label" for="email">Email Address <span class="text-muted small">(Optional)</span></label>
                  <input type="email" id="email" name="email" class="form-control" maxlength="150" 
                         value="<?= $v('email') ?>" placeholder="e.g. resident@example.com" autocomplete="email">
                </div>

                <div class="col-md-12">
                  <label class="form-label" for="contact_number">Mobile / Contact Number <span class="text-muted small">(Optional)</span></label>
                  <input type="tel" id="contact_number" name="contact_number" class="form-control" maxlength="20" 
                         value="<?= $v('contact_number') ?>" placeholder="e.g. 09171234567" autocomplete="tel">
                </div>

                <div class="col-md-6">
                  <label class="form-label" for="password">Password <span class="text-danger">*</span></label>
                  <input type="password" id="password" name="password" class="form-control" minlength="8" 
                         required autocomplete="new-password">
                  <div class="form-text">At least 8 characters.</div>
                </div>

                <div class="col-md-6">
                  <label class="form-label" for="password_confirm">Confirm Password <span class="text-danger">*</span></label>
                  <input type="password" id="password_confirm" name="password_confirm" class="form-control" minlength="8" 
                         required autocomplete="new-password">
                  <div id="pwMatchFeedback" class="form-text"></div>
                </div>
              </div>
            </div>
          </div>

          <!-- Privacy Notice -->
          <div class="form-card mb-4 shadow-sm">
            <div class="section-body">
              <div class="form-check mb-0">
                <input class="form-check-input" type="checkbox" id="terms" name="terms" value="1" required <?= !empty($_POST['terms']) ? 'checked' : '' ?>>
                <label class="form-check-label small" for="terms">
                  I certify that the information entered is accurate and belongs to me. I consent to <?= htmlspecialchars($barangayName) ?> verifying my data against the official resident database in compliance with the <strong>Data Privacy Act of 2012 (RA 10173)</strong>.
                </label>
              </div>
            </div>
          </div>

          <!-- Actions -->
          <div class="form-actions d-flex flex-wrap align-items-center justify-content-between gap-3 pt-2">
            <span class="text-muted small">Already registered? <a href="<?= BASE_URL ?>login.php" class="fw-semibold">Sign in here</a></span>
            <div class="d-flex gap-2">
              <a href="<?= BASE_URL ?>" class="btn btn-outline-secondary">Cancel</a>
              <button type="submit" class="btn btn-primary px-4" id="submitBtn">
                <span class="only-existing"><i class="fas fa-arrow-right me-2"></i>Verify &amp; Continue</span>
                <span class="only-new"><i class="fas fa-paper-plane me-2"></i>Submit Application</span>
              </button>
            </div>
          </div>
        </form>
      <?php endif; ?>


      <!-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• -->
      <!-- STAGE 2: FAMILY ROLE SELECTION                                        -->
      <!-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• -->
      <?php if ($step === 'role' && $verifiedRes): ?>
        <div class="verified-banner d-flex align-items-center gap-3">
          <i class="fas fa-circle-check text-success fa-2x"></i>
          <div>
            <div class="fw-bold text-success">Identity Verified Successfully</div>
            <div class="text-dark small">
              Official Record: <strong><?= htmlspecialchars($verifiedRes['first_name'] . ' ' . $verifiedRes['last_name']) ?></strong> 
              (<code><?= htmlspecialchars($verifiedRes['resident_no']) ?></code>)
            </div>
          </div>
        </div>

        <?php if ($existingHh): ?>
          <div class="alert alert-info shadow-sm mb-4">
            <i class="fas fa-house-chimney me-2"></i>
            <strong>Existing Household Detected:</strong> You are already on record under 
            <strong>Household <?= htmlspecialchars($existingHh['household_no']) ?></strong> 
            (Head: <?= htmlspecialchars($existingHh['head_first'] . ' ' . $existingHh['head_last']) ?>).
            Your account will be connected to this household without creating a duplicate.
          </div>
        <?php endif; ?>

        <div class="form-card p-4 shadow-sm">
          <h4 class="fw-bold text-dark mb-1">Select Your Family Role</h4>
          <p class="text-muted small mb-3">Choose your role in your family. This determines whether your household is automatically created or if you join an existing household.</p>

          <form method="POST" action="<?= BASE_URL ?>resident/signup.php">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="step" value="process_role">

            <div class="role-cards-grid">
              <!-- Option 1: Father -->
              <label class="role-card-label" for="role_father">
                <input type="radio" class="role-card-radio form-check-input" id="role_father" name="family_role" value="Father" 
                       <?= ($verifiedRes['gender'] ?? '') === 'Male' ? 'checked' : '' ?> required>
                <div class="role-card-content">
                  <div class="role-icon-box mx-auto">
                    <i class="fas fa-user-tie"></i>
                  </div>
                  <div class="role-title">Father</div>
                  <div class="role-desc">Family parent. Automatically creates a new household registry and generates your household QR code.</div>
                </div>
              </label>

              <!-- Option 2: Mother -->
              <label class="role-card-label" for="role_mother">
                <input type="radio" class="role-card-radio form-check-input" id="role_mother" name="family_role" value="Mother" 
                       <?= ($verifiedRes['gender'] ?? '') === 'Female' ? 'checked' : '' ?> required>
                <div class="role-card-content">
                  <div class="role-icon-box mx-auto">
                    <i class="fas fa-person-dress"></i>
                  </div>
                  <div class="role-title">Mother</div>
                  <div class="role-desc">Family parent / caregiver. Can be designated household head when responsible for the household.</div>
                </div>
              </label>

              <!-- Option 3: Child / Other Household Member -->
              <label class="role-card-label" for="role_child">
                <input type="radio" class="role-card-radio form-check-input" id="role_child" name="family_role" value="Child" required>
                <div class="role-card-content">
                  <div class="role-icon-box mx-auto">
                    <i class="fas fa-children"></i>
                  </div>
                  <div class="role-title">Child / Other Member</div>
                  <div class="role-desc">Son, daughter, or extended family member. Easily join your family's household by scanning their QR code.</div>
                </div>
              </label>
            </div>

            <div class="d-flex justify-content-between align-items-center mt-4 pt-3 border-top">
              <a href="<?= BASE_URL ?>resident/signup.php?step=verify" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left me-1"></i>Back
              </a>
              <button type="submit" class="btn btn-primary px-4 fw-semibold">
                Continue <i class="fas fa-arrow-right ms-1"></i>
              </button>
            </div>
          </form>
        </div>
      <?php endif; ?>


      <!-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• -->
      <!-- STAGE 3A: FATHER / MOTHER HOUSEHOLD INFORMATION                       -->
      <!-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• -->
      <?php if ($step === 'household_info' && $verifiedRes): 
        $role = $_SESSION['pending_signup']['family_role'] ?? 'Father';
        $isFather = ($role === 'Father');
      ?>
        <div class="form-card mb-4 shadow-sm">
          <div class="section-title">
            <span class="step"><i class="fas fa-house-chimney"></i></span>
            <div>
              Household Setup (<?= htmlspecialchars($role) ?>)
              <small>DocuNest will automatically generate a unique household number and secure QR invitation code.</small>
            </div>
          </div>
          <div class="section-body">
            <form method="POST" action="<?= BASE_URL ?>resident/signup.php" id="householdForm">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
              <input type="hidden" name="step" value="process_household">

              <div class="row g-3">
                <div class="col-md-8">
                  <label class="form-label" for="hh_address">Household Address <span class="text-danger">*</span></label>
                  <input type="text" id="hh_address" name="address" class="form-control" 
                         value="<?= htmlspecialchars($verifiedRes['address'] ?: 'Barangay Mahayahay') ?>" required>
                  <div class="form-text">Physical address of your family dwelling.</div>
                </div>

                <div class="col-md-4">
                  <label class="form-label" for="hh_purok">Purok <span class="text-danger">*</span></label>
                  <select id="hh_purok" name="purok_id" class="form-select" required>
                    <option value="">Select Purok</option>
                    <?php foreach ($puroks as $p): ?>
                      <option value="<?= $p['id'] ?>" <?= ((int)$verifiedRes['purok_id'] === (int)$p['id']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($p['name']) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </div>

                <div class="col-md-6">
                  <label class="form-label" for="hh_type">House Construction Type</label>
                  <select id="hh_type" name="house_type" class="form-select">
                    <option value="Concrete">Concrete / Permanent Material</option>
                    <option value="Semi-Concrete">Semi-Concrete (Mixed)</option>
                    <option value="Wood">Wood / Timber</option>
                    <option value="Bamboo/Nipa">Bamboo / Nipa / Light Materials</option>
                    <option value="Makeshift">Makeshift / Salvaged Materials</option>
                  </select>
                </div>

                <div class="col-md-6">
                  <label class="form-label" for="hh_notes">Additional Notes <span class="text-muted small">(Optional)</span></label>
                  <input type="text" id="hh_notes" name="notes" class="form-control" placeholder="e.g. Near Chapel, Purok 2">
                </div>

                <div class="col-12 mt-4">
                  <div class="card p-3 bg-light border">
                    <div class="form-check">
                      <input class="form-check-input" type="checkbox" id="is_head" name="is_head" value="1" 
                             <?= $isFather ? 'checked' : '' ?>>
                      <label class="form-check-label fw-bold text-dark" for="is_head">
                        Designate as Household Head
                      </label>
                      <div class="form-text mt-1 text-muted">
                        <?php if ($isFather): ?>
                          By default, the father is designated as the household head. Uncheck this box only if another member is the designated head.
                        <?php else: ?>
                          Check this box if the mother is the designated household head (e.g. primary caregiver, father is deceased, separated/divorced, or working overseas). Only one designated head can exist per household.
                        <?php endif; ?>
                      </div>
                    </div>
                  </div>
                </div>
              </div>

              <div class="d-flex justify-content-between align-items-center mt-4 pt-3 border-top">
                <a href="<?= BASE_URL ?>resident/signup.php?step=role" class="btn btn-outline-secondary">
                  <i class="fas fa-arrow-left me-1"></i>Back
                </a>
                <button type="submit" class="btn btn-primary px-4 fw-semibold" id="createHhBtn">
                  <i class="fas fa-check-circle me-1"></i>Create Household & Generate QR
                </button>
              </div>
            </form>
          </div>
        </div>
      <?php endif; ?>


      <!-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• -->
      <!-- STAGE 3B: CHILD / MEMBER QR JOINING SCREEN                            -->
      <!-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• -->
      <?php if ($step === 'join_household' && $verifiedRes): ?>
        <div class="form-card mb-4 shadow-sm">
          <div class="section-title">
            <span class="step"><i class="fas fa-qrcode"></i></span>
            <div>
              Join Your Family Household
              <small>Scan your household head's QR code or enter their invitation code manually.</small>
            </div>
          </div>
          <div class="section-body">

            <!-- Tab / Option Switcher -->
            <ul class="nav nav-pills nav-fill mb-4 p-1 bg-light rounded" id="joinTabs" role="tablist">
              <li class="nav-item" role="presentation">
                <button class="nav-link active fw-semibold" id="camera-tab" data-bs-toggle="pill" data-bs-target="#cameraTabPane" type="button" role="tab">
                  <i class="fas fa-camera me-1"></i>Scan with Camera
                </button>
              </li>
              <li class="nav-item" role="presentation">
                <button class="nav-link fw-semibold" id="manual-tab" data-bs-toggle="pill" data-bs-target="#manualTabPane" type="button" role="tab">
                  <i class="fas fa-keyboard me-1"></i>Enter Code Manually
                </button>
              </li>
            </ul>

            <div class="tab-content">
              <!-- 1. Camera Scanner Tab -->
              <div class="tab-pane fade show active text-center" id="cameraTabPane" role="tabpanel">
                <div id="reader" class="mb-3"></div>
                <div class="d-flex justify-content-center gap-2 mb-3">
                  <button type="button" class="btn btn-outline-primary btn-sm" id="startCamBtn">
                    <i class="fas fa-camera me-1"></i>Start Camera
                  </button>
                  <button type="button" class="btn btn-outline-secondary btn-sm" id="stopCamBtn" style="display:none;">
                    <i class="fas fa-stop me-1"></i>Stop Camera
                  </button>
                </div>
                <div id="scannerFeedback" class="small text-muted mb-3">
                  Position the household QR code inside the camera viewfinder.
                </div>
              </div>

              <!-- 2. Manual Entry Tab -->
              <div class="tab-pane fade" id="manualTabPane" role="tabpanel">
                <div class="mb-3">
                  <label class="form-label fw-semibold">Household QR Invitation Code</label>
                  <div class="input-group">
                    <input type="text" id="manualTokenInput" class="form-control font-monospace" 
                           placeholder="Paste or enter 64-character token or join link" 
                           value="<?= htmlspecialchars($inviteToken) ?>">
                    <button class="btn btn-primary" type="button" id="verifyManualBtn">
                      <i class="fas fa-magnifying-glass me-1"></i>Verify Code
                    </button>
                  </div>
                  <div class="form-text">Ask your household head for the invitation link or token shown in their portal.</div>
                </div>
              </div>
            </div>

            <!-- Household Preview & Confirmation Box (Dynamically shown on valid token) -->
            <div id="hhConfirmationBox" style="display:none;" class="card border-primary mt-4 p-3 bg-light">
              <div class="d-flex align-items-center gap-2 mb-2 text-primary fw-bold">
                <i class="fas fa-circle-check text-success fa-lg"></i>
                <span>Household Verified</span>
              </div>
              <div class="row g-2 small mb-3">
                <div class="col-sm-6"><strong>Household Number:</strong> <span id="confHhNo" class="font-monospace text-primary fw-bold"></span></div>
                <div class="col-sm-6"><strong>Head of Family:</strong> <span id="confHead"></span></div>
                <div class="col-sm-6"><strong>Purok:</strong> <span id="confPurok"></span></div>
                <div class="col-sm-6"><strong>Address:</strong> <span id="confAddress"></span></div>
              </div>

              <form method="POST" action="<?= BASE_URL ?>resident/signup.php" id="joinForm">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                <input type="hidden" name="step" value="process_join">
                <input type="hidden" name="join_token" id="finalJoinToken" value="">

                <div class="mb-3">
                  <label class="form-label fw-bold" for="specific_role">Select your specific family relationship:</label>
                  <select name="specific_role" id="specific_role" class="form-select" required>
                    <option value="Son">Son</option>
                    <option value="Daughter">Daughter</option>
                    <option value="Child">Child</option>
                    <option value="Grandchild">Grandchild</option>
                    <option value="Brother">Brother</option>
                    <option value="Sister">Sister</option>
                    <option value="Other Relative">Other Relative</option>
                    <option value="Household Member">Other Household Member</option>
                  </select>
                </div>

                <div class="d-grid">
                  <button type="submit" class="btn btn-success fw-bold py-2" id="joinSubmitBtn">
                    <i class="fas fa-user-plus me-1"></i>Confirm & Complete Joining
                  </button>
                </div>
              </form>
            </div>

            <!-- Minor / Staff Assistance Note -->
            <div class="alert alert-secondary mt-4 mb-0 small">
              <i class="fas fa-circle-info me-1"></i>
              <strong>Registering for a minor or need assistance?</strong><br>
              If your family household does not have a smartphone or QR code available, or you need staff assistance linking family members, please visit the Barangay Mahayahay Hall with your resident ID.
            </div>

            <div class="d-flex justify-content-between align-items-center mt-4 pt-3 border-top">
              <a href="<?= BASE_URL ?>resident/signup.php?step=role" class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left me-1"></i>Back
              </a>
            </div>

          </div>
        </div>
      <?php endif; ?>

    </div>
  </div>
</div>

<?php require __DIR__ . '/../includes/portal-footer.php'; ?>

<!-- Include camera QR scanner library -->
<script src="<?= BASE_URL ?>assets/vendor/html5-qrcode/html5-qrcode.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  // 1. Password confirmation check on Step 1
  const pwd       = document.getElementById('password');
  const pwdConf   = document.getElementById('password_confirm');
  const pwFeedback= document.getElementById('pwMatchFeedback');
  const form      = document.getElementById('signupForm');
  const btn       = document.getElementById('submitBtn');

  if (pwd && pwdConf && pwFeedback) {
    function checkPasswordMatch() {
      if (!pwdConf.value) {
        pwFeedback.textContent = '';
        return;
      }
      if (pwd.value === pwdConf.value) {
        pwFeedback.textContent = '✓ Passwords match';
        pwFeedback.className = 'form-text text-success';
      } else {
        pwFeedback.textContent = '✗ Passwords do not match';
        pwFeedback.className = 'form-text text-danger';
      }
    }
    pwd.addEventListener('input', checkPasswordMatch);
    pwdConf.addEventListener('input', checkPasswordMatch);
  }

  // Existing record vs new resident application
  const isNew = () => !!(form && form.querySelector('input[name="applicant_type"][value="new"]:checked'));
  function applyApplicantType() {
    if (!form) return;
    form.classList.toggle('is-new-resident', isNew());
    form.querySelectorAll('[data-new-required]').forEach(el => { el.required = isNew(); });
  }
  if (form) {
    form.querySelectorAll('input[name="applicant_type"]').forEach(r => r.addEventListener('change', applyApplicantType));
    applyApplicantType();
  }
  document.querySelectorAll('[data-switch-to-new]').forEach(link => link.addEventListener('click', function (e) {
    const radio = form && form.querySelector('input[name="applicant_type"][value="new"]');
    if (!radio) return;
    e.preventDefault();
    radio.checked = true;
    applyApplicantType();
    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }));

  if (form && btn) {
    form.addEventListener('submit', function () {
      if (form.checkValidity()) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>'
          + (isNew() ? 'Submitting application...' : 'Verifying resident record...');
      }
    });
  }

  // Double-submission guard for Household Creation (Step 3A)
  const hhForm = document.getElementById('householdForm');
  const hhBtn  = document.getElementById('createHhBtn');
  if (hhForm && hhBtn) {
    hhForm.addEventListener('submit', function () {
      if (hhForm.checkValidity()) {
        hhBtn.disabled = true;
        hhBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Creating household & QR code...';
      }
    });
  }

  // Double-submission guard for Household Joining (Step 3B)
  const jForm = document.getElementById('joinForm');
  const jBtn  = document.getElementById('joinSubmitBtn');
  if (jForm && jBtn) {
    jForm.addEventListener('submit', function () {
      if (jForm.checkValidity()) {
        jBtn.disabled = true;
        jBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Joining household...';
      }
    });
  }

  // 2. Camera scanner and token validation on Step 3B
  const readerEl = document.getElementById('reader');
  if (readerEl && typeof Html5Qrcode !== 'undefined') {
    let html5QrCode = null;
    const startBtn = document.getElementById('startCamBtn');
    const stopBtn  = document.getElementById('stopCamBtn');
    const feedback = document.getElementById('scannerFeedback');

    function validateTokenAjax(token) {
      feedback.innerHTML = '<span class="spinner-border spinner-border-sm text-primary me-2"></span>Validating household token...';
      fetch('<?= BASE_URL ?>resident/signup.php?ajax=validate_token&token=' + encodeURIComponent(token))
        .then(r => r.json())
        .then(data => {
          if (data.success && data.household) {
            feedback.innerHTML = '<span class="text-success fw-bold"><i class="fas fa-check-circle me-1"></i>Household verified!</span>';
            document.getElementById('confHhNo').textContent = data.household.household_no;
            document.getElementById('confHead').textContent = data.household.head_full_name || 'Designated Head';
            document.getElementById('confPurok').textContent = data.household.purok_name || 'Mahayahay';
            document.getElementById('confAddress').textContent = data.household.address;
            document.getElementById('finalJoinToken').value = data.token;
            document.getElementById('hhConfirmationBox').style.display = 'block';
            if (html5QrCode) {
              html5QrCode.stop().then(() => {
                startBtn.style.display = 'inline-block';
                stopBtn.style.display = 'none';
              }).catch(()=>{});
            }
          } else {
            feedback.innerHTML = '<span class="text-danger fw-semibold"><i class="fas fa-circle-xmark me-1"></i>' + (data.error || 'Invalid household QR code.') + '</span>';
            document.getElementById('hhConfirmationBox').style.display = 'none';
          }
        })
        .catch(err => {
          feedback.innerHTML = '<span class="text-danger">Error connecting to server. Please try again.</span>';
        });
    }

    startBtn.addEventListener('click', function () {
      html5QrCode = new Html5Qrcode('reader');
      feedback.textContent = 'Camera active. Point towards your household QR code...';
      html5QrCode.start(
        { facingMode: 'environment' },
        { fps: 10, qrbox: { width: 250, height: 250 } },
        (decodedText) => {
          validateTokenAjax(decodedText);
        },
        () => {}
      ).then(() => {
        startBtn.style.display = 'none';
        stopBtn.style.display = 'inline-block';
      }).catch(err => {
        feedback.innerHTML = '<span class="text-danger"><i class="fas fa-triangle-exclamation me-1"></i>Camera not accessible: ' + err + '. Please use the manual code entry tab.</span>';
      });
    });

    stopBtn.addEventListener('click', function () {
      if (html5QrCode) {
        html5QrCode.stop().then(() => {
          startBtn.style.display = 'inline-block';
          stopBtn.style.display = 'none';
          feedback.textContent = 'Camera stopped.';
        }).catch(()=>{});
      }
    });

    const manualBtn = document.getElementById('verifyManualBtn');
    const manualInput = document.getElementById('manualTokenInput');
    if (manualBtn && manualInput) {
      manualBtn.addEventListener('click', function () {
        const val = manualInput.value.trim();
        if (val) {
          validateTokenAjax(val);
        } else {
          alert('Please enter an invitation code.');
        }
      });
      // If pre-filled inviteToken exists, validate it automatically
      if (manualInput.value.trim()) {
        validateTokenAjax(manualInput.value.trim());
      }
    }
  }
});
</script>
</body>
</html>
