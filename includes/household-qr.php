<?php
/**
 * DocuNest - Household Management & QR Invitation Engine
 * 
 * Handles household creation, family roles, household-head designations,
 * cryptographic QR invitation token generation & validation, dynamic member counts,
 * and household transfers.
 */

if (!defined('BASE_URL')) {
    require_once __DIR__ . '/../config/app.php';
}
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/schema.php';

if (!function_exists('generateHouseholdNo')) {
    /**
     * Generate unique Household Number: HH-001, HH-002, HH-003, etc.
     */
    function generateHouseholdNo(): string {
        $db = getDB();
        $stmt = $db->query("SELECT household_no FROM households WHERE household_no REGEXP '^HH-[0-9]+$' ORDER BY CAST(SUBSTRING(household_no, 4) AS UNSIGNED) DESC LIMIT 1");
        $lastNo = $stmt->fetchColumn();
        
        $next = 1;
        if ($lastNo && preg_match('/^HH-(\d+)$/', $lastNo, $matches)) {
            $next = ((int)$matches[1]) + 1;
        } else {
            // Fallback: check count of any households
            $count = (int)$db->query("SELECT COUNT(*) FROM households")->fetchColumn();
            $next = $count + 1;
        }
        
        // Ensure uniqueness
        $checkStmt = $db->prepare("SELECT id FROM households WHERE household_no = ?");
        do {
            $candidate = 'HH-' . str_pad((string)$next, 3, '0', STR_PAD_LEFT);
            $checkStmt->execute([$candidate]);
            $exists = $checkStmt->fetchColumn();
            if ($exists) {
                $next++;
            }
        } while ($exists);
        
        return $candidate;
    }
}

/**
 * Generate a cryptographically secure household QR invitation token.
 * 
 * Generates an unpredictable 64-char token, stores its SHA-256 hash in the database,
 * and associates it with the household. Supports expiration and revocation.
 */
function generateHouseholdInvitationToken(int $householdId, ?int $createdBy = null, int $validDays = 30): array {
    ensureSchema();
    $db = getDB();
    
    // Generate 32 bytes (64 hex characters) of cryptographically secure random string
    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);
    $expiresAt = date('Y-m-d H:i:s', strtotime("+{$validDays} days"));
    
    // Revoke any previous active tokens for this household
    $revStmt = $db->prepare("UPDATE household_invitations SET status = 'revoked' WHERE household_id = ? AND status = 'active'");
    $revStmt->execute([$householdId]);
    
    // Insert into household_invitations
    $insStmt = $db->prepare("INSERT INTO household_invitations (household_id, token, token_hash, status, expires_at, created_by, created_at)
                             VALUES (?, ?, ?, 'active', ?, ?, NOW())");
    $insStmt->execute([$householdId, $rawToken, $tokenHash, $expiresAt, $createdBy]);
    
    // Update households table
    $upHh = $db->prepare("UPDATE households 
                          SET qr_token_hash = ?, qr_token_expires = ?, qr_token_status = 'active', qr_token_created_at = NOW() 
                          WHERE id = ?");
    $upHh->execute([$tokenHash, $expiresAt, $householdId]);
    
    $joinUrl = BASE_URL . 'resident/join-household.php?token=' . $rawToken;
    
    return [
        'token'      => $rawToken,
        'hash'       => $tokenHash,
        'expires_at' => $expiresAt,
        'join_url'   => $joinUrl,
    ];
}

/**
 * Get active household QR invitation token details.
 */
function getHouseholdActiveInvitation(int $householdId): ?array {
    ensureSchema();
    $db = getDB();
    $st = $db->prepare("SELECT * FROM household_invitations WHERE household_id = ? AND status = 'active' AND expires_at > NOW() ORDER BY id DESC LIMIT 1");
    $st->execute([$householdId]);
    $inv = $st->fetch(PDO::FETCH_ASSOC);
    if ($inv) {
        $token = $inv['token'] ?: $inv['token_hash'];
        return [
            'id'         => (int)$inv['id'],
            'token'      => $token,
            'token_hash' => $inv['token_hash'],
            'expires_at' => $inv['expires_at'],
            'status'     => $inv['status'],
            'join_url'   => BASE_URL . 'resident/join-household.php?token=' . $token,
        ];
    }
    return null;
}


/**
 * Revoke an active household QR invitation token.
 */
function revokeHouseholdInvitation(int $householdId, ?int $userId = null): bool {
    ensureSchema();
    $db = getDB();
    $inParentTx = $db->inTransaction();
    if (!$inParentTx) {
        $db->beginTransaction();
    }
    try {
        $db->prepare("UPDATE household_invitations SET status = 'revoked' WHERE household_id = ? AND status = 'active'")
           ->execute([$householdId]);
        $db->prepare("UPDATE households SET qr_token_status = 'revoked' WHERE id = ?")
           ->execute([$householdId]);
        
        logAudit('UPDATE', 'Households', "Revoked QR invitation for household ID: {$householdId}", $householdId, $userId);
        if (!$inParentTx && $db->inTransaction()) {
            $db->commit();
        }
        return true;
    } catch (Exception $e) {
        if (!$inParentTx && $db->inTransaction()) $db->rollBack();
        error_log('Error revoking household QR invitation: ' . $e->getMessage());
        return false;
    }
}

/**
 * Validate an invitation token string.
 * Returns ['valid' => true, 'household' => [...], 'invitation' => [...]] or ['valid' => false, 'error' => '...']
 */
function validateHouseholdInvitationToken(string $rawToken): array {
    ensureSchema();
    $rawToken = trim($rawToken);
    if (empty($rawToken) || strlen($rawToken) < 16) {
        return ['valid' => false, 'error' => 'Please provide a valid invitation code or scan a valid QR code.'];
    }
    
    $tokenHash = hash('sha256', $rawToken);
    $db = getDB();
    
    $sql = "SELECT hi.*, h.household_no, h.address, h.purok_id, h.house_type, h.status AS hh_status,
                   h.head_resident_id, p.name AS purok_name,
                   r.first_name AS head_first, r.middle_name AS head_middle, r.last_name AS head_last, r.suffix AS head_suffix
            FROM household_invitations hi
            JOIN households h ON h.id = hi.household_id
            LEFT JOIN puroks p ON p.id = h.purok_id
            LEFT JOIN residents r ON r.id = h.head_resident_id
            WHERE hi.token_hash = ?";
    $stmt = $db->prepare($sql);
    $stmt->execute([$tokenHash]);
    $inv = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$inv) {
        return ['valid' => false, 'error' => 'The scanned or entered QR invitation was not found. Please check with your household head.'];
    }
    
    if ($inv['status'] === 'revoked') {
        return ['valid' => false, 'error' => 'This household QR invitation has been revoked by the household head.'];
    }
    
    if (strtotime($inv['expires_at']) < time() || $inv['status'] === 'expired') {
        if ($inv['status'] !== 'expired') {
            $db->prepare("UPDATE household_invitations SET status = 'expired' WHERE id = ?")->execute([$inv['id']]);
            $db->prepare("UPDATE households SET qr_token_status = 'expired' WHERE id = ?")->execute([$inv['household_id']]);
        }
        return ['valid' => false, 'error' => 'This household QR invitation has expired. Please ask your household head to generate a new QR code.'];
    }
    
    if ($inv['hh_status'] !== 'active') {
        return ['valid' => false, 'error' => 'The associated household is currently marked inactive in barangay records.'];
    }
    
    $headFullName = 'No designated head';
    if ($inv['head_first']) {
        $headFullName = trim($inv['head_first'] . ' ' . ($inv['head_middle'] ? $inv['head_middle'] . ' ' : '') . $inv['head_last'] . ($inv['head_suffix'] ? ' ' . $inv['head_suffix'] : ''));
    }
    
    $inv['head_full_name'] = $headFullName;
    
    return [
        'valid'       => true,
        'invitation'  => $inv,
        'household'   => [
            'id'             => (int)$inv['household_id'],
            'household_no'   => $inv['household_no'],
            'address'        => $inv['address'],
            'purok_id'       => $inv['purok_id'],
            'purok_name'     => $inv['purok_name'] ?? 'Mahayahay',
            'house_type'     => $inv['house_type'],
            'head_id'        => $inv['head_resident_id'],
            'head_full_name' => $headFullName,
        ]
    ];
}

/**
 * Check whether a resident already belongs to an active household.
 * Returns household array + resident role if assigned, null if not.
 */
function getResidentHousehold(int $residentId): ?array {
    $db = getDB();
    
    // Check household_members first
    $stmt = $db->prepare(
        "SELECT h.*, hm.relationship AS member_role, p.name AS purok_name,
                r.first_name AS head_first, r.last_name AS head_last
         FROM household_members hm
         JOIN households h ON h.id = hm.household_id
         LEFT JOIN puroks p ON p.id = h.purok_id
         LEFT JOIN residents r ON r.id = h.head_resident_id
         WHERE hm.resident_id = ? AND h.status = 'active'
         LIMIT 1"
    );
    $stmt->execute([$residentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $row['is_head'] = ((int)$row['head_resident_id'] === $residentId);
        return $row;
    }
    
    // Check if resident is recorded as head_resident_id directly
    $stmt2 = $db->prepare(
        "SELECT h.*, 'Head' AS member_role, p.name AS purok_name,
                r.first_name AS head_first, r.last_name AS head_last
         FROM households h
         LEFT JOIN puroks p ON p.id = h.purok_id
         LEFT JOIN residents r ON r.id = h.head_resident_id
         WHERE h.head_resident_id = ? AND h.status = 'active'
         LIMIT 1"
    );
    $stmt2->execute([$residentId]);
    $row2 = $stmt2->fetch(PDO::FETCH_ASSOC);
    if ($row2) {
        $row2['is_head'] = true;
        return $row2;
    }
    
    return null;
}

/**
 * Calculate the accurate dynamic household member count from the database.
 * Does not rely on static desynchronized counters.
 */
function getHouseholdDynamicMemberCount(int $householdId): int {
    $db = getDB();
    $sql = "SELECT COUNT(DISTINCT resident_id) FROM (
                SELECT resident_id FROM household_members WHERE household_id = ?
                UNION
                SELECT head_resident_id AS resident_id FROM households WHERE id = ? AND head_resident_id IS NOT NULL
            ) t";
    $stmt = $db->prepare($sql);
    $stmt->execute([$householdId, $householdId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Get detailed member list for a household, including relationship, head designation, and demographic info.
 */
function getHouseholdMembersDetailed(int $householdId): array {
    $db = getDB();
    
    // Get household
    $stHh = $db->prepare("SELECT * FROM households WHERE id = ?");
    $stHh->execute([$householdId]);
    $hh = $stHh->fetch(PDO::FETCH_ASSOC);
    if (!$hh) return [];
    
    $headId = (int)($hh['head_resident_id'] ?? 0);
    
    // Fetch all members linked via household_members
    $sql = "SELECT r.*, hm.relationship AS member_role, u.username AS linked_username, u.status AS user_status
            FROM household_members hm
            JOIN residents r ON r.id = hm.resident_id
            LEFT JOIN users u ON u.id = r.user_id
            WHERE hm.household_id = ?
            ORDER BY (r.id = ?) DESC, r.last_name ASC";
    $st = $db->prepare($sql);
    $st->execute([$householdId, $headId]);
    $members = $st->fetchAll(PDO::FETCH_ASSOC);
    
    // Check if head is not in household_members table for legacy reasons
    $foundHead = false;
    foreach ($members as &$m) {
        $m['is_head'] = ((int)$m['id'] === $headId);
        if ($m['is_head']) {
            $foundHead = true;
        }
        $m['full_name'] = trim($m['first_name'] . ' ' . ($m['middle_name'] ? $m['middle_name'] . ' ' : '') . $m['last_name'] . ($m['suffix'] ? ' ' . $m['suffix'] : ''));
        $m['age'] = !empty($m['date_of_birth']) ? getAge($m['date_of_birth']) : null;
    }
    unset($m);
    
    if (!$foundHead && $headId > 0) {
        $stHead = $db->prepare("SELECT r.*, 'Head' AS member_role, u.username AS linked_username, u.status AS user_status
                                FROM residents r
                                LEFT JOIN users u ON u.id = r.user_id
                                WHERE r.id = ?");
        $stHead->execute([$headId]);
        $hRes = $stHead->fetch(PDO::FETCH_ASSOC);
        if ($hRes) {
            $hRes['is_head'] = true;
            $hRes['full_name'] = trim($hRes['first_name'] . ' ' . ($hRes['middle_name'] ? $hRes['middle_name'] . ' ' : '') . $hRes['last_name'] . ($hRes['suffix'] ? ' ' . $hRes['suffix'] : ''));
            $hRes['age'] = !empty($hRes['date_of_birth']) ? getAge($hRes['date_of_birth']) : null;
            array_unshift($members, $hRes);
        }
    }
    
    return $members;
}

/**
 * Create a new household with designated head and family role in a single transaction.
 */
function createHouseholdWithResident(PDO $db, array $hhData, int $residentId, string $familyRole, bool $isDesignatedHead, int $userId): array {
    ensureSchema();
    
    // 1. Double check resident does not already belong to an active household
    $existing = getResidentHousehold($residentId);
    if ($existing) {
        return [
            'success'   => false,
            'error'     => "This resident already belongs to Household {$existing['household_no']}. Duplicate household creation prevented.",
            'household' => $existing,
        ];
    }
    
    $inParentTx = $db->inTransaction();
    if (!$inParentTx) {
        $db->beginTransaction();
    }
    
    try {
        $householdNo = generateHouseholdNo();
        $address     = sanitize($hhData['address'] ?? '');
        $purokId     = (int)($hhData['purok_id'] ?? 0);
        $houseType   = sanitize($hhData['house_type'] ?? 'Concrete');
        $notes       = sanitize($hhData['notes'] ?? 'Created during resident family-based registration');
        
        // 2. Insert into households table
        $insHh = $db->prepare(
            "INSERT INTO households (household_no, address, purok_id, head_resident_id, house_type, notes, status, created_by, created_at)
             VALUES (:no, :addr, :purok, :head, :htype, :notes, 'active', :by, NOW())"
        );
        $insHh->execute([
            ':no'    => $householdNo,
            ':addr'  => $address,
            ':purok' => $purokId > 0 ? $purokId : null,
            ':head'  => $isDesignatedHead ? $residentId : null,
            ':htype' => $houseType ?: 'Concrete',
            ':notes' => $notes,
            ':by'    => $userId,
        ]);
        $householdId = (int)$db->lastInsertId();
        
        // 3. Link resident in household_members table
        $insMem = $db->prepare(
            "INSERT INTO household_members (household_id, resident_id, relationship, created_at)
             VALUES (:hh, :res, :rel, NOW())
             ON DUPLICATE KEY UPDATE relationship = VALUES(relationship)"
        );
        $insMem->execute([
            ':hh'  => $householdId,
            ':res' => $residentId,
            ':rel' => $familyRole,
        ]);
        
        // 4. Update household total income
        $db->prepare("UPDATE households h 
                      SET total_income = (SELECT COALESCE(SUM(r.monthly_income),0) FROM household_members hm JOIN residents r ON hm.resident_id=r.id WHERE hm.household_id=h.id) 
                      WHERE h.id = :id")
           ->execute([':id' => $householdId]);
        
        // 5. Generate secure QR invitation token for this household
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = date('Y-m-d H:i:s', strtotime("+30 days"));
        
        $insInv = $db->prepare(
            "INSERT INTO household_invitations (household_id, token, token_hash, status, expires_at, created_by, created_at)
             VALUES (?, ?, ?, 'active', ?, ?, NOW())"
        );
        $insInv->execute([$householdId, $rawToken, $tokenHash, $expiresAt, $userId]);
        
        $upHhQr = $db->prepare("UPDATE households 
                                SET qr_token_hash = ?, qr_token_expires = ?, qr_token_status = 'active', qr_token_created_at = NOW() 
                                WHERE id = ?");
        $upHhQr->execute([$tokenHash, $expiresAt, $householdId]);
        
        logAudit('CREATE', 'Households', "Automatically created household {$householdNo} for resident ID: {$residentId} with role: {$familyRole}", $householdId, $userId);
        
        if (!$inParentTx && $db->inTransaction()) {
            $db->commit();
        }
        
        return [
            'success'      => true,
            'household_id' => $householdId,
            'household_no' => $householdNo,
            'token'        => $rawToken,
            'join_url'     => BASE_URL . 'resident/join-household.php?token=' . $rawToken,
        ];
        
    } catch (Throwable $e) {
        if (!$inParentTx && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Failed creating household with resident: ' . $e->getMessage());
        return [
            'success' => false,
            'error'   => 'Household creation failed: ' . $e->getMessage(),
        ];
    }
}

/**
 * Join an eligible child or other household member to a household via QR invitation token.
 * Enforces transaction safety and prevents duplicate household assignments.
 */
function joinResidentToHousehold(PDO $db, int $householdId, int $residentId, string $familyRole, string $rawToken, ?int $userId = null): array {
    ensureSchema();
    
    // 1. Validate token
    $val = validateHouseholdInvitationToken($rawToken);
    if (!$val['valid'] || (int)$val['household']['id'] !== $householdId) {
        return ['success' => false, 'error' => $val['error'] ?? 'Invalid or mismatched household invitation.'];
    }
    
    // 2. Check if resident already belongs to any active household
    $existing = getResidentHousehold($residentId);
    if ($existing) {
        if ((int)$existing['id'] === $householdId) {
            return [
                'success'      => true,
                'already_member' => true,
                'household_id' => $householdId,
                'household_no' => $existing['household_no'],
                'message'      => "You are already a member of Household {$existing['household_no']}."
            ];
        } else {
            return [
                'success' => false,
                'error'   => "This resident is already assigned to Household {$existing['household_no']}. Residents cannot join a second household without an authorized barangay transfer."
            ];
        }
    }
    
    $inParentTx = $db->inTransaction();
    if (!$inParentTx) {
        $db->beginTransaction();
    }
    
    try {
        // 3. Link resident to household in household_members
        $stmt = $db->prepare(
            "INSERT INTO household_members (household_id, resident_id, relationship, created_at)
             VALUES (:hh, :res, :rel, NOW())
             ON DUPLICATE KEY UPDATE relationship = VALUES(relationship)"
        );
        $stmt->execute([
            ':hh'  => $householdId,
            ':res' => $residentId,
            ':rel' => $familyRole,
        ]);
        
        // 4. Update household total income
        $db->prepare("UPDATE households h 
                      SET total_income = (SELECT COALESCE(SUM(r.monthly_income),0) FROM household_members hm JOIN residents r ON hm.resident_id=r.id WHERE hm.household_id=h.id) 
                      WHERE h.id = :id")
           ->execute([':id' => $householdId]);
        
        // 5. Get household number for logging & response
        $hhNo = (string)$db->query("SELECT household_no FROM households WHERE id = {$householdId}")->fetchColumn();
        
        logAudit('UPDATE', 'Households', "Resident ID {$residentId} joined Household {$hhNo} as '{$familyRole}' via QR invitation", $householdId, $userId);
        
        if (!$inParentTx && $db->inTransaction()) {
            $db->commit();
        }
        
        $newCount = getHouseholdDynamicMemberCount($householdId);
        
        return [
            'success'      => true,
            'household_id' => $householdId,
            'household_no' => $hhNo,
            'member_count' => $newCount,
        ];
        
    } catch (Throwable $e) {
        if (!$inParentTx && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Failed joining household: ' . $e->getMessage());
        return [
            'success' => false,
            'error'   => 'Could not join household: ' . $e->getMessage(),
        ];
    }
}

/**
 * Transfer or correct designated household head (Authorized staff action).
 */
function transferHouseholdHead(PDO $db, int $householdId, int $newHeadResidentId, ?int $adminUserId = null): array {
    ensureSchema();
    $inParentTx = $db->inTransaction();
    if (!$inParentTx) $db->beginTransaction();
    
    try {
        // Verify resident belongs to this household
        $check = $db->prepare("SELECT hm.id, r.first_name, r.last_name FROM household_members hm JOIN residents r ON hm.resident_id=r.id WHERE hm.household_id = ? AND hm.resident_id = ?");
        $check->execute([$householdId, $newHeadResidentId]);
        $res = $check->fetch(PDO::FETCH_ASSOC);
        if (!$res) {
            if (!$inParentTx) $db->rollBack();
            return ['success' => false, 'error' => 'Selected resident must be an active member of this household.'];
        }
        
        // Update household head
        $up = $db->prepare("UPDATE households SET head_resident_id = ? WHERE id = ?");
        $up->execute([$newHeadResidentId, $householdId]);
        
        logAudit('UPDATE', 'Households', "Transferred household head of household ID {$householdId} to resident ID {$newHeadResidentId} ({$res['first_name']} {$res['last_name']})", $householdId, $adminUserId);
        
        if (!$inParentTx) $db->commit();
        return ['success' => true];
    } catch (Throwable $e) {
        if (!$inParentTx && $db->inTransaction()) $db->rollBack();
        return ['success' => false, 'error' => $e->getMessage()];
    }
}
