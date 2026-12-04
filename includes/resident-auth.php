<?php
/**
 * DocuNest - Resident Accounts
 * Residents sign up with their own username and password and get a personal
 * dashboard. Resident accounts live in their own table and use their own session
 * keys, so a signed-in resident is never treated as staff by isLoggedIn() /
 * requireLogin() and cannot open any admin page.
 */

if (!defined('BASE_URL')) {
    require_once __DIR__ . '/../config/app.php';
}
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/resident-verify.php';

/**
 * Create the resident account tables if they do not exist yet.
 * They are kept on this copy only (not in syncedTables()).
 */
function ensureResidentAccountSchema(): void {
    static $done = false;
    if ($done) return;
    $db = getDB();
    // Cheap probe first: DDL and information_schema lookups on every page are slow under
    // load, and DDL implicitly commits any open transaction.
    try {
        $db->query("SELECT resident_no FROM resident_accounts LIMIT 0");
        $db->query("SELECT 1 FROM resident_account_requests LIMIT 0");
        $done = true;
        return;
    } catch (PDOException $e) {}
    $db->exec("CREATE TABLE IF NOT EXISTS `resident_accounts` (
        `id`             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `username`       VARCHAR(80)  NOT NULL UNIQUE,
        `password`       VARCHAR(255) NOT NULL,
        `full_name`      VARCHAR(150) NOT NULL,
        `email`          VARCHAR(150) DEFAULT NULL UNIQUE,
        `contact_number` VARCHAR(20)  DEFAULT NULL,
        `resident_id`    INT UNSIGNED DEFAULT NULL UNIQUE,
        `resident_no`    VARCHAR(20)  DEFAULT NULL UNIQUE,
        `status`         VARCHAR(20)  NOT NULL DEFAULT 'active',
        `last_login`     DATETIME     DEFAULT NULL,
        `created_at`     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
        `updated_at`     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Accounts created before resident numbers were assigned automatically
    $hasCol = $db->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                          AND TABLE_NAME = 'resident_accounts' AND COLUMN_NAME = 'resident_no'")->fetchColumn();
    if (!$hasCol) {
        $db->exec("ALTER TABLE resident_accounts ADD `resident_no` VARCHAR(20) DEFAULT NULL UNIQUE AFTER `resident_id`");
        $db->exec("UPDATE resident_accounts a JOIN residents r ON r.id = a.resident_id SET a.resident_no = r.resident_no");
    }
    // Certificate requests submitted while signed in, so they show on the dashboard
    $db->exec("CREATE TABLE IF NOT EXISTS `resident_account_requests` (
        `id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `account_id`   INT UNSIGNED NOT NULL,
        `reference_no` VARCHAR(20)  NOT NULL UNIQUE,
        `created_at`   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
        INDEX (`account_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

function isResidentLoggedIn(): bool {
    return !empty($_SESSION['resident_account_id']);
}

/** Redirect to the sign-in page unless a resident is signed in; also enforces the inactivity timeout. */
function requireResident(): void {
    if (!isResidentLoggedIn()) {
        setFlash('warning', 'Please sign in to your resident account.');
        redirect(BASE_URL . 'login.php');
    }
    if (isset($_SESSION['resident_last_activity']) && time() - $_SESSION['resident_last_activity'] > SESSION_TIMEOUT) {
        clearResidentSession();
        setFlash('warning', 'Your session has expired due to inactivity. Please sign in again.');
        redirect(BASE_URL . 'login.php');
    }
    $_SESSION['resident_last_activity'] = time();
}

/** The signed-in resident's account row (fresh from the database), or null. */
function currentResidentAccount(): ?array {
    if (!isResidentLoggedIn()) return null;
    ensureResidentAccountSchema();
    $st = getDB()->prepare("SELECT * FROM resident_accounts WHERE id = ? AND status = 'active'");
    $st->execute([$_SESSION['resident_account_id']]);
    $row = $st->fetch();
    if (!$row) {
        // Account was suspended or removed while signed in
        clearResidentSession();
        return null;
    }
    return $row;
}

/** Is this username or email already used by a staff user or another resident account? */
function residentLoginTaken(string $field, string $value): bool {
    ensureResidentAccountSchema();
    $db  = getDB();
    $col = $field === 'email' ? 'email' : 'username';
    foreach (['users', 'resident_accounts'] as $t) {
        $st = $db->prepare("SELECT 1 FROM `$t` WHERE `$col` = ? LIMIT 1");
        $st->execute([$value]);
        if ($st->fetchColumn()) return true;
    }
    // Also check pending account verifications
    try {
        $stV = $db->prepare("SELECT 1 FROM `resident_account_verifications` WHERE `$col` = ? AND status = 'pending' LIMIT 1");
        $stV->execute([$value]);
        if ($stV->fetchColumn()) return true;
    } catch (Exception $e) {}
    return false;
}

/** Sign a resident in by username or email. Returns true on success. */
function loginResident(string $usernameOrEmail, string $password): bool {
    try {
        ensureResidentAccountSchema();
        $db = getDB();
        
        // 1. Check resident_accounts table
        $st = $db->prepare("SELECT id, username, full_name, password, status, resident_id FROM resident_accounts
                            WHERE (username = :u OR email = :e) LIMIT 1");
        $st->execute([':u' => $usernameOrEmail, ':e' => $usernameOrEmail]);
        $acc = $st->fetch();
        if ($acc) {
            if (!password_verify($password, $acc['password'])) return false;
            if ($acc['status'] === 'pending') {
                setFlash('warning', 'Your resident account is pending verification by the barangay office.');
                return false;
            }
            if ($acc['status'] !== 'active') {
                setFlash('error', 'Your resident account is inactive or suspended. Please contact the barangay hall.');
                return false;
            }
            startResidentSession($acc);
            $db->prepare("UPDATE resident_accounts SET last_login = NOW() WHERE id = ?")->execute([$acc['id']]);
            return true;
        }

        // 2. Check users table for role='resident'
        $stU = $db->prepare("SELECT id, username, name AS full_name, password, status FROM users
                             WHERE (username = :u OR email = :e) AND role = 'resident' LIMIT 1");
        $stU->execute([':u' => $usernameOrEmail, ':e' => $usernameOrEmail]);
        $user = $stU->fetch();
        if ($user) {
            if (!password_verify($password, $user['password'])) return false;
            if ($user['status'] === 'pending') {
                setFlash('warning', 'Your resident account is currently pending administrator verification. Please check back later.');
                return false;
            }
            if ($user['status'] !== 'active') {
                setFlash('error', 'Your resident account is inactive or suspended. Please contact the barangay hall.');
                return false;
            }
            startResidentSession($user);
            $db->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);
            return true;
        }

        return false;
    } catch (Exception $e) {
        error_log('Resident login error: ' . $e->getMessage());
        return false;
    }
}

function startResidentSession(array $acc): void {
    if (!headers_sent()) {
        @session_regenerate_id(true);
    }
    $_SESSION['resident_account_id']    = (int)$acc['id'];
    $_SESSION['resident_name']          = $acc['full_name'];
    $_SESSION['resident_username']      = $acc['username'];
    $_SESSION['resident_last_activity'] = time();
    securityStartSession('resident', (int)$acc['id'], (string)$acc['username'], $acc['full_name'] ?? null, 'resident');
}

function clearResidentSession(): void {
    securityEndSession();
    unset($_SESSION['resident_account_id'], $_SESSION['resident_name'],
          $_SESSION['resident_username'], $_SESSION['resident_last_activity']);
}

/** Password rules shared by sign-up and change password. Returns an error message or null. */
function residentPasswordError(string $password, string $confirm): ?string {
    if (strlen($password) < 8)                                   return 'Password must be at least 8 characters.';
    if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) return 'Password must contain both letters and numbers.';
    if ($password !== $confirm)                                  return 'Passwords do not match.';
    return null;
}

/**
 * Link an account to an existing resident record, proven by resident number + date of birth.
 * Returns an error message, or null on success.
 */
function linkResidentRecord(int $accountId, string $residentNo, string $dob): ?string {
    // Throttle guessing: at most 5 attempts per 15 minutes per session
    $now = time();
    $_SESSION['resident_link_tries'] = array_filter($_SESSION['resident_link_tries'] ?? [], fn($t) => $now - $t < 900);
    if (count($_SESSION['resident_link_tries']) >= 5) {
        return 'Too many attempts. Please wait 15 minutes and try again, or visit the barangay hall.';
    }
    $_SESSION['resident_link_tries'][] = $now;

    $db = getDB();
    $st = $db->prepare("SELECT id, resident_no FROM residents WHERE resident_no = ? AND date_of_birth = ? LIMIT 1");
    $st->execute([strtoupper(trim($residentNo)), $dob]);
    $rec = $st->fetch();
    $rid = $rec['id'] ?? null;
    if (!$rid) return 'No resident record matches that resident number and date of birth.';

    $st = $db->prepare("SELECT 1 FROM resident_accounts WHERE resident_id = ? AND id <> ?");
    $st->execute([$rid, $accountId]);
    if ($st->fetchColumn()) {
        return 'That resident record is already linked to another account. If this is your record, please visit the barangay hall.';
    }

    // The account takes the record's number; the number it had reserved is released
    $db->prepare("UPDATE resident_accounts SET resident_id = ?, resident_no = ? WHERE id = ?")
       ->execute([$rid, $rec['resident_no'], $accountId]);
    unset($_SESSION['resident_link_tries']);
    return null;
}

/**
 * Give an account its own resident number if it has none yet. The number is reserved
 * on the account and becomes the resident record's number when the person registers.
 * The UNIQUE key on resident_no means two accounts can never end up with the same
 * number; if another sign-up takes it at the same moment, the next free one is used.
 */
function assignResidentNo(int $accountId): string {
    ensureResidentAccountSchema();
    $db = getDB();
    for ($try = 0; ; $try++) {
        $st = $db->prepare("SELECT resident_no FROM resident_accounts WHERE id = ?");
        $st->execute([$accountId]);
        if ($no = $st->fetchColumn()) return $no;
        $no = generateResidentNo();
        try {
            $db->prepare("UPDATE resident_accounts SET resident_no = ? WHERE id = ? AND resident_no IS NULL")
               ->execute([$no, $accountId]);
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000' || $try >= 5) throw $e;   // duplicate: try the next number
        }
    }
}

/** Remember a certificate request made by the signed-in resident. */
function residentRecordRequest(string $referenceNo): void {
    if (!isResidentLoggedIn()) return;
    try {
        ensureResidentAccountSchema();
        getDB()->prepare("INSERT IGNORE INTO resident_account_requests (account_id, reference_no) VALUES (?, ?)")
               ->execute([$_SESSION['resident_account_id'], $referenceNo]);
    } catch (Exception $e) {
        error_log('Resident request link error: ' . $e->getMessage());
    }
}
