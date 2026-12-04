<?php
/**
 * DocuNest - Password reset by email, for staff and resident accounts
 *
 * Staff (and resident logins created through verification) live in `users`;
 * residents who signed up directly live in `resident_accounts`. A reset row
 * records which table the address was found in, like login.php checks staff
 * first and then residents.
 */
require_once __DIR__ . '/schema.php';

const RESET_MINUTES = 60;

function ensurePasswordResetSchema(): void {
    $db = getDB();
    $db->exec("CREATE TABLE IF NOT EXISTS `password_resets` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, `email` VARCHAR(150) NOT NULL, `token` VARCHAR(100) NOT NULL,
        `expires_at` DATETIME NOT NULL, `used` TINYINT(1) NOT NULL DEFAULT 0, `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_email` (`email`), INDEX `idx_token` (`token`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!columnExists($db, 'password_resets', 'account_type')) {
        $db->exec("ALTER TABLE `password_resets` ADD `account_type` VARCHAR(20) NOT NULL DEFAULT 'user' AFTER `email`");
    }
}

/**
 * The active account for an email address, as
 * ['type' => 'user'|'resident', 'id', 'name', 'email', 'is_resident'], or null.
 */
function findResetAccount(string $email, ?string $type = null): ?array {
    $db = getDB();
    if ($type === null || $type === 'user') {
        $st = $db->prepare("SELECT id, name, email, role FROM users WHERE email = ? AND status = 'active' LIMIT 1");
        $st->execute([$email]);
        if ($u = $st->fetch()) {
            return ['type' => 'user', 'id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email'], 'is_resident' => $u['role'] === 'resident'];
        }
    }
    if ($type === null || $type === 'resident') {
        try {
            $st = $db->prepare("SELECT id, full_name, email FROM resident_accounts WHERE email = ? AND status = 'active' LIMIT 1");
            $st->execute([$email]);
            if ($r = $st->fetch()) {
                return ['type' => 'resident', 'id' => (int)$r['id'], 'name' => $r['full_name'], 'email' => $r['email'], 'is_resident' => true];
            }
        } catch (PDOException $e) {}   // resident accounts not set up on this installation
    }
    return null;
}

/** Password rules for the account: the resident rules for residents, the stricter staff rules otherwise. */
function resetPasswordError(array $account, string $pass, string $confirm): ?string {
    if ($account['is_resident']) {
        require_once __DIR__ . '/resident-auth.php';
        return residentPasswordError($pass, $confirm);
    }
    if (strlen($pass) < 8) return 'Password must be at least 8 characters.';
    if (!preg_match('/[A-Z]/', $pass) || !preg_match('/[a-z]/', $pass) || !preg_match('/[0-9]/', $pass)) {
        return 'Password must contain an uppercase letter, a lowercase letter and a number.';
    }
    if ($pass !== $confirm) return 'Passwords do not match.';
    return null;
}

function resetPasswordRulesText(array $account): string {
    return $account['is_resident']
        ? 'Use at least 8 characters with both letters and numbers.'
        : 'Use at least 8 characters with an uppercase letter, a lowercase letter and a number.';
}

/** Save the new password on the right table. */
function applyPasswordReset(array $account, string $pass): void {
    $table = $account['type'] === 'resident' ? 'resident_accounts' : 'users';
    getDB()->prepare("UPDATE {$table} SET password = ? WHERE id = ?")->execute([password_hash($pass, PASSWORD_BCRYPT), $account['id']]);
}
