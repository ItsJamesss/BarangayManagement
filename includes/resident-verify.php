<?php
/**
 * DocuNest - Automatic Resident Verification & Account Registration Engine
 * 
 * Compares submitted registration details (Full Name, Date of Birth, Gender)
 * with existing resident records in the database.
 * 
 * Connects newly created user accounts (residents.user_id -> users.id)
 * automatically when an exact match is found, with duplicate-account prevention,
 * transaction safety, and an admin verification queue for ambiguous/incomplete records.
 */

if (!defined('BASE_URL')) {
    require_once __DIR__ . '/../config/app.php';
}
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/resident-auth.php';

/**
 * Clean a string by lowercasing, trimming, and stripping punctuation, spaces, and hyphens.
 * e.g., " De la Cruz Jr. " -> "delacruzjr"
 */
function cleanMatchKey(?string $str): string {
    if ($str === null) return '';
    $s = mb_strtolower(trim($str), 'UTF-8');
    // Remove dots, hyphens, commas, apostrophes, and all spaces
    return str_replace(['.', '-', ',', "'", '"', ' '], '', $s);
}

/**
 * Normalize whitespace in a string (collapse multiple spaces to single space and trim).
 */
function cleanNormalizeText(?string $str): string {
    if ($str === null) return '';
    return trim(preg_replace('/\s+/u', ' ', $str));
}

/**
 * Standardize gender string for robust comparison.
 * Maps 'm', 'male' -> 'Male'; 'f', 'female' -> 'Female'; etc.
 */
function standardizeGender(?string $gender): string {
    $g = strtolower(trim((string)$gender));
    if ($g === 'male' || $g === 'm') return 'Male';
    if ($g === 'female' || $g === 'f') return 'Female';
    if ($g === 'other' || $g === 'o') return 'Other';
    return ucfirst($g);
}

/**
 * Compare submitted name fields against database record name fields.
 *
 * Checks:
 * - First name (required match)
 * - Last name (required match)
 * - Middle name (when available: exact, initial vs full, or missing)
 * - Suffix (when available: exact, or missing/extra)
 *
 * Returns:
 * [
 *   'matched'    => bool,
 *   'ambiguous'  => bool,
 *   'reason'     => ?string
 * ]
 */
function compareResidentNames(array $submitted, array $record): array {
    $subFirst = cleanMatchKey($submitted['first_name'] ?? '');
    $recFirst = cleanMatchKey($record['first_name'] ?? '');

    $subLast  = cleanMatchKey($submitted['last_name'] ?? '');
    $recLast  = cleanMatchKey($record['last_name'] ?? '');

    // First and last names MUST match
    if ($subFirst === '' || $recFirst === '' || $subFirst !== $recFirst) {
        return ['matched' => false, 'ambiguous' => false, 'reason' => 'First name does not match.'];
    }
    if ($subLast === '' || $recLast === '' || $subLast !== $recLast) {
        return ['matched' => false, 'ambiguous' => false, 'reason' => 'Last name does not match.'];
    }

    $subMid = cleanMatchKey($submitted['middle_name'] ?? '');
    $recMid = cleanMatchKey($record['middle_name'] ?? '');

    $subSfx = cleanMatchKey($submitted['suffix'] ?? '');
    $recSfx = cleanMatchKey($record['suffix'] ?? '');

    $isAmbiguous = false;
    $ambiguousReasons = [];

    // Compare Middle Name
    if ($subMid === '' && $recMid === '') {
        // Both empty: match
    } elseif ($subMid !== '' && $recMid !== '') {
        if ($subMid === $recMid) {
            // Exact match
        } elseif (
            (mb_strlen($subMid) === 1 && str_starts_with($recMid, $subMid)) ||
            (mb_strlen($recMid) === 1 && str_starts_with($subMid, $recMid))
        ) {
            // Middle initial matches first letter of middle name
            $isAmbiguous = true;
            $ambiguousReasons[] = 'Middle initial requires staff confirmation against record (' . ($record['middle_name'] ?: 'N/A') . ').';
        } else {
            // Completely different middle names: NO MATCH
            return ['matched' => false, 'ambiguous' => false, 'reason' => 'Middle name does not match.'];
        }
    } else {
        // One provided middle name, the other has it blank
        $isAmbiguous = true;
        if ($subMid !== '') {
            $ambiguousReasons[] = 'Middle name provided in registration (' . htmlspecialchars($submitted['middle_name']) . ') but is blank in resident record.';
        } else {
            $ambiguousReasons[] = 'Middle name is recorded in resident database (' . htmlspecialchars($record['middle_name']) . ') but was omitted in registration.';
        }
    }

    // Compare Suffix
    if ($subSfx === '' && $recSfx === '') {
        // Both empty: match
    } elseif ($subSfx !== '' && $recSfx !== '') {
        if ($subSfx === $recSfx) {
            // Exact match
        } else {
            return ['matched' => false, 'ambiguous' => false, 'reason' => 'Suffix does not match (e.g. Jr. vs Sr.).'];
        }
    } else {
        // One provided suffix, the other did not
        $isAmbiguous = true;
        $presentSfx = $subSfx !== '' ? $submitted['suffix'] : $record['suffix'];
        $ambiguousReasons[] = "Suffix ({$presentSfx}) requires verification.";
    }

    return [
        'matched'   => true,
        'ambiguous' => $isAmbiguous,
        'reason'    => $isAmbiguous ? implode(' ', $ambiguousReasons) : null,
    ];
}

/**
 * Search the residents table for matching record(s) based on:
 * Full Name + Date of Birth + Gender.
 *
 * Returns an array:
 * [
 *   'status'   => 'exact_match' | 'ambiguous' | 'no_match',
 *   'resident' => array | null,
 *   'reason'   => string | null,
 *   'details'  => array
 * ]
 */
function searchResidentMatch(PDO $db, array $input): array {
    $subFirst  = cleanNormalizeText($input['first_name'] ?? '');
    $subMiddle = cleanNormalizeText($input['middle_name'] ?? '');
    $subLast   = cleanNormalizeText($input['last_name'] ?? '');
    $subSuffix = cleanNormalizeText($input['suffix'] ?? '');
    $subDob    = trim((string)($input['date_of_birth'] ?? ''));
    $subGender = standardizeGender($input['gender'] ?? '');

    $cleanLast  = cleanMatchKey($subLast);
    $cleanFirst = cleanMatchKey($subFirst);

    if ($cleanFirst === '' || $cleanLast === '') {
        return [
            'status'   => 'no_match',
            'resident' => null,
            'reason'   => 'First name and last name are required for verification.',
            'details'  => []
        ];
    }

    // Query candidate residents using parameterized SQL.
    // Matches by cleaned last name OR date of birth + first name.
    $sql = "SELECT r.*, u.username AS linked_username, u.status AS user_status
            FROM residents r
            LEFT JOIN users u ON u.id = r.user_id
            WHERE LOWER(REPLACE(REPLACE(REPLACE(TRIM(r.last_name), ' ', ''), '.', ''), '-', '')) = :last
               OR (r.date_of_birth = :dob AND LOWER(REPLACE(REPLACE(REPLACE(TRIM(r.first_name), ' ', ''), '.', ''), '-', '')) = :first)";
    
    $stmt = $db->prepare($sql);
    $stmt->execute([
        ':last'  => $cleanLast,
        ':dob'   => $subDob ?: '1900-01-01',
        ':first' => $cleanFirst,
    ]);
    $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($candidates)) {
        return [
            'status'   => 'no_match',
            'resident' => null,
            'reason'   => 'We could not find a matching resident record. Please check your information or contact the barangay office for verification.',
            'details'  => []
        ];
    }

    $exactMatches     = [];
    $ambiguousMatches = [];

    foreach ($candidates as $cand) {
        $nameComp = compareResidentNames(
            [
                'first_name'  => $subFirst,
                'middle_name' => $subMiddle,
                'last_name'   => $subLast,
                'suffix'      => $subSuffix,
            ],
            $cand
        );

        if (!$nameComp['matched']) {
            // Name did not match
            continue;
        }

        // Check Gender
        $candGender = standardizeGender($cand['gender'] ?? '');
        if ($candGender !== $subGender) {
            // As required: different gender must NOT match
            continue;
        }

        // Check Date of Birth
        $candDob = trim((string)($cand['date_of_birth'] ?? ''));
        $hasCandDob = !empty($candDob) && $candDob !== '0000-00-00';

        if (!$hasCandDob) {
            // Missing DOB in existing database record -> Ambiguous / Incomplete
            $ambiguousMatches[] = [
                'resident' => $cand,
                'reason'   => 'Name and gender match, but the resident record in the database is missing a date of birth.',
            ];
            continue;
        }

        if ($candDob !== $subDob) {
            // Different birth date must NOT match
            continue;
        }

        // If we reach here: Name matched (or name was ambiguous), Gender matched, and DOB matched!
        if ($nameComp['ambiguous']) {
            $ambiguousMatches[] = [
                'resident' => $cand,
                'reason'   => $nameComp['reason'],
            ];
        } else {
            $exactMatches[] = $cand;
        }
    }

    // Evaluate exact matches
    if (count($exactMatches) === 1) {
        return [
            'status'   => 'exact_match',
            'resident' => $exactMatches[0],
            'reason'   => null,
            'details'  => ['match_type' => 'Full Name + Date of Birth + Gender verified successfully.']
        ];
    }

    if (count($exactMatches) > 1) {
        // Multiple identical residents exist in the database! Must be manually reviewed by admin.
        return [
            'status'   => 'ambiguous',
            'resident' => $exactMatches[0],
            'reason'   => 'Multiple resident records in the database match these exact details. Requires manual administrator review.',
            'details'  => ['candidates_count' => count($exactMatches)]
        ];
    }

    // No exact match, check if there are ambiguous / incomplete matches
    if (!empty($ambiguousMatches)) {
        return [
            'status'   => 'ambiguous',
            'resident' => $ambiguousMatches[0]['resident'],
            'reason'   => $ambiguousMatches[0]['reason'],
            'details'  => ['ambiguity' => $ambiguousMatches[0]['reason']]
        ];
    }

    // No matching candidates
    return [
        'status'   => 'no_match',
        'resident' => null,
        'reason'   => 'We could not find a matching resident record. Please check your information or contact the barangay office for verification.',
        'details'  => []
    ];
}

/**
 * Check whether a resident already has a registered user account.
 * Checks both `residents.user_id` and `resident_accounts.resident_id`.
 */
function checkResidentAlreadyHasAccount(PDO $db, int $residentId): ?array {
    // 1. Check residents.user_id
    $st1 = $db->prepare("SELECT r.id, r.user_id, r.resident_no, u.username, u.email, u.status AS user_status
                         FROM residents r
                         LEFT JOIN users u ON u.id = r.user_id
                         WHERE r.id = ? LIMIT 1");
    $st1->execute([$residentId]);
    $row1 = $st1->fetch(PDO::FETCH_ASSOC);

    if ($row1 && !empty($row1['user_id'])) {
        return [
            'has_account' => true,
            'user_id'     => (int)$row1['user_id'],
            'username'    => $row1['username'],
            'email'       => $row1['email'],
            'resident_no' => $row1['resident_no'],
        ];
    }

    // 2. Check resident_accounts table
    $st2 = $db->prepare("SELECT id, username, email, resident_no, status
                         FROM resident_accounts
                         WHERE resident_id = ? LIMIT 1");
    $st2->execute([$residentId]);
    $row2 = $st2->fetch(PDO::FETCH_ASSOC);

    if ($row2) {
        return [
            'has_account' => true,
            'user_id'     => (int)$row2['id'],
            'username'    => $row2['username'],
            'email'       => $row2['email'],
            'resident_no' => $row2['resident_no'],
        ];
    }

    return null;
}

/**
 * Execute automatic resident registration and verification:
 * Creates user in users table, updates residents.user_id = users.id,
 * updates resident_accounts, and commits transaction safely.
 */
function registerVerifiedResidentAccount(PDO $db, array $input, array $residentRecord): array {
    ensureResidentAccountSchema();
    $inParentTx = $db->inTransaction();
    if (!$inParentTx) {
        $db->beginTransaction();
    }

    try {
        $residentId = (int)$residentRecord['id'];

        // Double check duplicate account with lock
        $checkStmt = $db->prepare("SELECT user_id, resident_no, contact_number, email FROM residents WHERE id = ? FOR UPDATE");
        $checkStmt->execute([$residentId]);
        $currentRes = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if ($currentRes && !empty($currentRes['user_id'])) {
            if (!$inParentTx && $db->inTransaction()) {
                $db->rollBack();
            }
            return [
                'success' => false,
                'error'   => 'This resident already has a registered account. Please log in or contact the barangay administrator.'
            ];
        }

        $fullName = cleanNormalizeText(
            $residentRecord['first_name'] . ' ' .
            ($residentRecord['middle_name'] ? $residentRecord['middle_name'] . ' ' : '') .
            $residentRecord['last_name'] .
            ($residentRecord['suffix'] ? ' ' . $residentRecord['suffix'] : '')
        );

        $username      = strtolower(trim($input['username']));
        $email         = trim($input['email'] ?? '') ?: ($residentRecord['email'] ?: null);
        $contactNumber = trim($input['contact_number'] ?? '') ?: ($residentRecord['contact_number'] ?: null);
        $passwordHash  = password_hash($input['password'], PASSWORD_DEFAULT);

        // 1. Insert into users table
        $stmtUser = $db->prepare(
            "INSERT INTO users (name, email, username, password, role, status, created_at)
             VALUES (:name, :email, :username, :password, 'resident', 'active', NOW())"
        );
        $stmtUser->execute([
            ':name'     => mb_substr($fullName, 0, 150),
            ':email'    => $email ?: ($username . '@resident.local'),
            ':username' => $username,
            ':password' => $passwordHash,
        ]);
        $newUserId = (int)$db->lastInsertId();

        // 2. Connect resident to user: residents.user_id = users.id
        $stmtRes = $db->prepare(
            "UPDATE residents 
             SET user_id = :uid,
                 status  = 'active',
                 email   = COALESCE(NULLIF(email, ''), :email),
                 contact_number = COALESCE(NULLIF(contact_number, ''), :contact)
             WHERE id = :rid"
        );
        $stmtRes->execute([
            ':uid'     => $newUserId,
            ':email'   => $email,
            ':contact' => $contactNumber,
            ':rid'     => $residentId,
        ]);

        // 3. Insert or update resident_accounts table to keep portal dashboard synchronized
        $stmtAcc = $db->prepare(
            "INSERT INTO resident_accounts (id, username, password, full_name, email, contact_number, resident_id, resident_no, status, created_at)
             VALUES (:id, :username, :password, :full_name, :email, :contact_number, :resident_id, :resident_no, 'active', NOW())
             ON DUPLICATE KEY UPDATE 
                resident_id    = VALUES(resident_id),
                resident_no    = VALUES(resident_no),
                status         = 'active',
                password       = VALUES(password),
                full_name      = VALUES(full_name),
                email          = VALUES(email)"
        );
        $stmtAcc->execute([
            ':id'             => $newUserId,
            ':username'       => $username,
            ':password'       => $passwordHash,
            ':full_name'      => mb_substr($fullName, 0, 150),
            ':email'          => $email,
            ':contact_number' => $contactNumber,
            ':resident_id'    => $residentId,
            ':resident_no'    => $residentRecord['resident_no'],
        ]);

        // Audit Log
        logAudit('REGISTER', 'Residents', "Resident account automatically verified and linked: {$username} (Resident No: {$residentRecord['resident_no']})", $newUserId);

        if (!$inParentTx && $db->inTransaction()) {
            $db->commit();
        }

        return [
            'success'     => true,
            'user_id'     => $newUserId,
            'resident_id' => $residentId,
            'resident_no' => $residentRecord['resident_no'],
            'full_name'   => $fullName,
            'username'    => $username,
        ];

    } catch (Throwable $e) {
        if (!$inParentTx && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Automatic resident registration error: ' . $e->getMessage());
        return [
            'success' => false,
            'error'   => 'Registration failed: ' . $e->getMessage()
        ];
    }
}

/**
 * Queue an ambiguous or incomplete registration for administrator review.
 * Creates a pending user record and a row in resident_account_verifications.
 */
function queuePendingVerification(PDO $db, array $input, ?array $matchedResident, string $reason): array {
    $inParentTx = $db->inTransaction();
    if (!$inParentTx) {
        $db->beginTransaction();
    }

    try {
        $username     = strtolower(trim($input['username']));
        $email        = trim($input['email'] ?? '') ?: null;
        $passwordHash = password_hash($input['password'], PASSWORD_DEFAULT);

        $fullName = cleanNormalizeText(
            ($input['first_name'] ?? '') . ' ' .
            (!empty($input['middle_name']) ? $input['middle_name'] . ' ' : '') .
            ($input['last_name'] ?? '') .
            (!empty($input['suffix']) ? ' ' . $input['suffix'] : '')
        );

        // 1. Create a pending user in users table
        $stmtUser = $db->prepare(
            "INSERT INTO users (name, email, username, password, role, status, created_at)
             VALUES (:name, :email, :username, :password, 'resident', 'pending', NOW())"
        );
        $stmtUser->execute([
            ':name'     => mb_substr($fullName, 0, 150),
            ':email'    => $email ?: ($username . '@resident.local'),
            ':username' => $username,
            ':password' => $passwordHash,
        ]);
        $newUserId = (int)$db->lastInsertId();

        // 2. Insert into resident_account_verifications
        $stmtV = $db->prepare(
            "INSERT INTO resident_account_verifications 
             (user_id, matched_resident_id, first_name, middle_name, last_name, suffix, 
              date_of_birth, gender, username, email, password_hash, status, verification_reason, created_at)
             VALUES
             (:user_id, :matched_id, :first_name, :middle_name, :last_name, :suffix,
              :dob, :gender, :username, :email, :password_hash, 'pending', :reason, NOW())"
        );
        $stmtV->execute([
            ':user_id'       => $newUserId,
            ':matched_id'    => $matchedResident['id'] ?? null,
            ':first_name'    => cleanNormalizeText($input['first_name'] ?? ''),
            ':middle_name'   => cleanNormalizeText($input['middle_name'] ?? '') ?: null,
            ':last_name'     => cleanNormalizeText($input['last_name'] ?? ''),
            ':suffix'        => cleanNormalizeText($input['suffix'] ?? '') ?: null,
            ':dob'           => trim((string)($input['date_of_birth'] ?? '')) ?: null,
            ':gender'        => standardizeGender($input['gender'] ?? ''),
            ':username'      => $username,
            ':email'         => $email,
            ':password_hash' => $passwordHash,
            ':reason'        => $reason,
        ]);
        $verificationId = (int)$db->lastInsertId();

        logAudit('REGISTER_PENDING', 'Verifications', "Account registration queued for admin verification: {$username} (Reason: {$reason})", $newUserId);

        if (!$inParentTx && $db->inTransaction()) {
            $db->commit();
        }

        return [
            'success'         => true,
            'verification_id' => $verificationId,
            'user_id'         => $newUserId,
            'reason'          => $reason,
        ];

    } catch (Throwable $e) {
        if (!$inParentTx && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Queue pending verification error: ' . $e->getMessage());
        return [
            'success' => false,
            'error'   => 'Could not submit verification request: ' . $e->getMessage()
        ];
    }
}

/**
 * Approve a pending resident verification (Administrator action).
 * Connects the user account to the matching resident and activates the user.
 */
function approveResidentVerification(PDO $db, int $verificationId, int $adminUserId, ?string $adminNotes = null, ?int $manualResidentId = null): array {
    ensureResidentAccountSchema();
    $inParentTx = $db->inTransaction();
    if (!$inParentTx) {
        $db->beginTransaction();
    }

    try {
        $st = $db->prepare("SELECT * FROM resident_account_verifications WHERE id = ? FOR UPDATE");
        $st->execute([$verificationId]);
        $ver = $st->fetch(PDO::FETCH_ASSOC);

        if (!$ver) {
            if (!$inParentTx && $db->inTransaction()) $db->rollBack();
            return ['success' => false, 'error' => 'Verification record not found.'];
        }
        if ($ver['status'] !== 'pending') {
            if (!$inParentTx && $db->inTransaction()) $db->rollBack();
            return ['success' => false, 'error' => 'This verification request has already been ' . $ver['status'] . '.'];
        }

        $userId     = (int)$ver['user_id'];
        $residentId = (int)($ver['matched_resident_id'] ?? 0);
        if ($residentId <= 0 && $manualResidentId && $manualResidentId > 0) {
            $residentId = $manualResidentId;
        }

        if ($residentId <= 0) {
            if (!$inParentTx && $db->inTransaction()) $db->rollBack();
            return ['success' => false, 'error' => 'No resident record is associated with this verification request. Please select a resident.'];
        }

        // Verify resident record
        $rSt = $db->prepare("SELECT * FROM residents WHERE id = ? FOR UPDATE");
        $rSt->execute([$residentId]);
        $resident = $rSt->fetch(PDO::FETCH_ASSOC);

        if (!$resident) {
            if (!$inParentTx && $db->inTransaction()) $db->rollBack();
            return ['success' => false, 'error' => 'Matching resident record not found.'];
        }
        if (!empty($resident['user_id']) && (int)$resident['user_id'] !== $userId) {
            if (!$inParentTx && $db->inTransaction()) $db->rollBack();
            return ['success' => false, 'error' => 'This resident record is already connected to another user account.'];
        }

        $fullName = cleanNormalizeText(
            $resident['first_name'] . ' ' .
            ($resident['middle_name'] ? $resident['middle_name'] . ' ' : '') .
            $resident['last_name'] .
            ($resident['suffix'] ? ' ' . $resident['suffix'] : '')
        );

        // 1. Activate user in users table
        $db->prepare("UPDATE users SET status = 'active' WHERE id = ?")->execute([$userId]);

        // 2. Connect resident: residents.user_id = users.id
        $db->prepare("UPDATE residents SET user_id = ?, status = 'active' WHERE id = ?")->execute([$userId, $residentId]);

        // 3. Create or update resident_accounts
        $accSt = $db->prepare("SELECT id FROM resident_accounts WHERE id = ? OR username = ? OR (resident_id IS NOT NULL AND resident_id = ?) LIMIT 1");
        $accSt->execute([$userId, $ver['username'], $residentId]);
        $existingAccId = $accSt->fetchColumn();

        $emailVal   = !empty($ver['email']) ? trim($ver['email']) : null;
        $contactVal = !empty($resident['contact_number']) ? trim($resident['contact_number']) : null;

        if ($existingAccId) {
            $db->prepare(
                "UPDATE resident_accounts
                 SET username = :username,
                     password = :password,
                     full_name = :full_name,
                     email = :email,
                     contact_number = :contact,
                     resident_id = :resident_id,
                     resident_no = :resident_no,
                     status = 'active',
                     updated_at = NOW()
                 WHERE id = :acc_id"
            )->execute([
                ':username'    => $ver['username'],
                ':password'    => $ver['password_hash'],
                ':full_name'   => mb_substr($fullName, 0, 150),
                ':email'       => $emailVal,
                ':contact'     => $contactVal,
                ':resident_id' => $residentId,
                ':resident_no' => $resident['resident_no'],
                ':acc_id'      => $existingAccId,
            ]);
        } else {
            $db->prepare(
                "INSERT INTO resident_accounts (id, username, password, full_name, email, contact_number, resident_id, resident_no, status, created_at)
                 VALUES (:id, :username, :password, :full_name, :email, :contact, :resident_id, :resident_no, 'active', NOW())"
            )->execute([
                ':id'          => $userId,
                ':username'    => $ver['username'],
                ':password'    => $ver['password_hash'],
                ':full_name'   => mb_substr($fullName, 0, 150),
                ':email'       => $emailVal,
                ':contact'     => $contactVal,
                ':resident_id' => $residentId,
                ':resident_no' => $resident['resident_no'],
            ]);
        }

        // 4. Update verification record
        $db->prepare(
            "UPDATE resident_account_verifications
             SET status = 'approved',
                 matched_resident_id = ?,
                 reviewed_by = ?,
                 reviewed_at = NOW(),
                 admin_notes = ?
             WHERE id = ?"
        )->execute([$residentId, $adminUserId, $adminNotes, $verificationId]);

        // Log audit
        logAudit('APPROVE', 'Verifications', "Approved resident account verification ID {$verificationId} for resident {$resident['resident_no']}", $adminUserId);

        if (!$inParentTx && $db->inTransaction()) {
            $db->commit();
        }
        return ['success' => true, 'resident' => $resident];

    } catch (Throwable $e) {
        if (!$inParentTx && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Approve resident verification error: ' . $e->getMessage());
        return ['success' => false, 'error' => 'Failed to approve verification: ' . $e->getMessage()];
    }
}

/**
 * Reject a pending resident verification (Administrator action).
 * Sets verification to rejected and deactivates the user account.
 */
function rejectResidentVerification(PDO $db, int $verificationId, int $adminUserId, ?string $adminNotes = null): array {
    $inParentTx = $db->inTransaction();
    if (!$inParentTx) {
        $db->beginTransaction();
    }

    try {
        $st = $db->prepare("SELECT * FROM resident_account_verifications WHERE id = ? FOR UPDATE");
        $st->execute([$verificationId]);
        $ver = $st->fetch(PDO::FETCH_ASSOC);

        if (!$ver) {
            if (!$inParentTx && $db->inTransaction()) $db->rollBack();
            return ['success' => false, 'error' => 'Verification record not found.'];
        }
        if ($ver['status'] !== 'pending') {
            if (!$inParentTx && $db->inTransaction()) $db->rollBack();
            return ['success' => false, 'error' => 'This verification request has already been ' . $ver['status'] . '.'];
        }

        $userId = (int)$ver['user_id'];

        // 1. Deactivate pending user
        if ($userId > 0) {
            $db->prepare("UPDATE users SET status = 'inactive' WHERE id = ?")->execute([$userId]);
        }

        // 2. Mark verification record as rejected
        $db->prepare(
            "UPDATE resident_account_verifications
             SET status = 'rejected',
                 reviewed_by = ?,
                 reviewed_at = NOW(),
                 admin_notes = ?
             WHERE id = ?"
        )->execute([$adminUserId, $adminNotes, $verificationId]);

        // Log audit
        logAudit('REJECT', 'Verifications', "Rejected resident account verification ID {$verificationId}", $adminUserId);

        if (!$inParentTx && $db->inTransaction()) {
            $db->commit();
        }
        return ['success' => true];

    } catch (Throwable $e) {
        if (!$inParentTx && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Reject resident verification error: ' . $e->getMessage());
        return ['success' => false, 'error' => 'Failed to reject verification: ' . $e->getMessage()];
    }
}
