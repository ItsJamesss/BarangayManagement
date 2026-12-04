<?php
/**
 * DocuNest - Login security monitor
 * Records sign-in attempts, locks out repeated wrong passwords, and tracks
 * signed-in sessions so a Super Administrator can sign anyone out remotely.
 * Every function fails open (never blocks sign-in) if its tables are missing.
 */

const LOCK_MAX_FAILS    = 5;    // wrong passwords for one username...
const LOCK_MAX_IP_FAILS = 20;   // ...or from one IP address...
const LOCK_WINDOW_MIN   = 15;   // ...within this many minutes locks it for the same time

function securityIp(): string {
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45);
}

function securityUserAgent(): string {
    return mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
}

/** "Chrome on Windows" from a user-agent string. */
function securityDevice(?string $ua): string {
    $ua = (string)$ua;
    if ($ua === '') return 'Unknown device';
    $browser = 'Browser';
    foreach (['Edg/' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox/' => 'Firefox',
              'Chrome/' => 'Chrome', 'Safari/' => 'Safari', 'curl/' => 'curl'] as $needle => $name) {
        if (str_contains($ua, $needle)) { $browser = $name; break; }
    }
    $os = 'Unknown OS';
    foreach (['Android' => 'Android', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Windows' => 'Windows',
              'Mac OS X' => 'macOS', 'Linux' => 'Linux'] as $needle => $name) {
        if (str_contains($ua, $needle)) { $os = $name; break; }
    }
    return $browser === 'curl' ? 'curl (script)' : "{$browser} on {$os}";
}

/**
 * Is this username (or the caller's IP) locked out?
 * Returns the minutes left, or 0 when sign-in is allowed.
 */
function securityLockMinutes(string $username): int {
    try {
        $db = getDB();
        $checks = [
            ["username = ?", strtolower(trim($username)), LOCK_MAX_FAILS],
            ["ip = ?",       securityIp(),                LOCK_MAX_IP_FAILS],
        ];
        $left = 0;
        foreach ($checks as [$where, $value, $max]) {
            // The oldest of the last $max failures decides when the lock ends
            $st = $db->prepare("SELECT created_at FROM login_attempts
                                WHERE {$where} AND success = 0 AND cleared = 0
                                  AND created_at > NOW() - INTERVAL " . LOCK_WINDOW_MIN . " MINUTE
                                ORDER BY created_at DESC LIMIT " . (int)$max);
            $st->execute([$value]);
            $rows = $st->fetchAll(PDO::FETCH_COLUMN);
            if (count($rows) >= $max) {
                $ends = strtotime(end($rows)) + LOCK_WINDOW_MIN * 60;
                $left = max($left, (int)ceil(($ends - time()) / 60));
            }
        }
        return max(0, $left);
    } catch (Throwable $e) {
        return 0;
    }
}

/** Log a sign-in attempt. A success clears earlier failures for that username. */
function securityRecordAttempt(string $username, bool $success, ?string $kind = null): void {
    try {
        $db = getDB();
        $u  = strtolower(trim(mb_substr($username, 0, 150)));
        if ($success) {
            $db->prepare("UPDATE login_attempts SET cleared = 1 WHERE username = ? AND success = 0 AND cleared = 0")->execute([$u]);
        }
        $db->prepare("INSERT INTO login_attempts (username, ip, user_agent, success, kind) VALUES (?, ?, ?, ?, ?)")
           ->execute([$u, securityIp(), securityUserAgent(), $success ? 1 : 0, $kind]);
    } catch (Throwable $e) {
        error_log('Login attempt log error: ' . $e->getMessage());
    }
}

/** Start tracking a signed-in session. $kind is 'staff' or 'resident'. */
function securityStartSession(string $kind, int $accountId, string $username, ?string $name, ?string $role): void {
    if (!headers_sent()) @session_regenerate_id(true);   // new session ID on every sign-in
    try {
        $token = bin2hex(random_bytes(32));
        getDB()->prepare("INSERT INTO user_sessions (token, kind, account_id, username, display_name, role, ip, user_agent, created_at, last_seen)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())")
               ->execute([$token, $kind, $accountId, mb_substr($username, 0, 150), mb_substr((string)$name, 0, 150), $role,
                          securityIp(), securityUserAgent()]);
        $_SESSION['sec_token'] = $token;
        $_SESSION['sec_seen']  = time();
    } catch (Throwable $e) {
        error_log('Session tracking error: ' . $e->getMessage());
    }
}

/** Mark the current session as signed out. */
function securityEndSession(): void {
    if (empty($_SESSION['sec_token'])) return;
    try {
        getDB()->prepare("UPDATE user_sessions SET ended_at = NOW() WHERE token = ? AND ended_at IS NULL")
               ->execute([$_SESSION['sec_token']]);
    } catch (Throwable $e) {}
    unset($_SESSION['sec_token'], $_SESSION['sec_seen']);
}

/**
 * On every page load: sign the visitor out if a Super Administrator revoked
 * their session, otherwise refresh "last active" (at most once a minute).
 */
function securityCheckSession(): void {
    if (PHP_SAPI === 'cli' || empty($_SESSION['sec_token'])) return;
    try {
        $db = getDB();
        $st = $db->prepare("SELECT revoked_at, ended_at FROM user_sessions WHERE token = ?");
        $st->execute([$_SESSION['sec_token']]);
        $row = $st->fetch();
        if ($row && $row['revoked_at']) {
            session_unset();
            if (!headers_sent()) @session_regenerate_id(true);
            $_SESSION['flash'] = ['type' => 'warning', 'message' => 'You were signed out by the system administrator. Please sign in again.'];
            if (basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'login.php') {
                header('Location: ' . BASE_URL . 'login.php');
                exit;
            }
            return;
        }
        if (time() - (int)($_SESSION['sec_seen'] ?? 0) >= 60) {
            $db->prepare("UPDATE user_sessions SET last_seen = NOW() WHERE token = ?")->execute([$_SESSION['sec_token']]);
            $_SESSION['sec_seen'] = time();
        }
    } catch (Throwable $e) {}
}

/** Sign out one session (by id). Returns true if it was open. */
function securityRevokeSession(int $id, ?int $byUserId): bool {
    $st = getDB()->prepare("UPDATE user_sessions SET revoked_at = NOW(), revoked_by = ?
                            WHERE id = ? AND revoked_at IS NULL AND ended_at IS NULL");
    $st->execute([$byUserId, $id]);
    return $st->rowCount() > 0;
}

/** Remove a lockout for a username (keeps the attempts in the history). */
function securityUnlock(string $username): void {
    getDB()->prepare("UPDATE login_attempts SET cleared = 1 WHERE username = ? AND success = 0 AND cleared = 0")
           ->execute([strtolower(trim($username))]);
}

/** Sessions active within the session timeout. */
function securityActiveSessions(): array {
    try {
        return getDB()->query("SELECT * FROM user_sessions
                               WHERE ended_at IS NULL AND revoked_at IS NULL
                                 AND last_seen > NOW() - INTERVAL " . (int)SESSION_TIMEOUT . " SECOND
                               ORDER BY last_seen DESC")->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/** Usernames that are locked right now: [username => [fails, minutes_left, last_ip]]. */
function securityLockedUsernames(): array {
    try {
        $rows = getDB()->query("SELECT username, COUNT(*) AS fails, MAX(created_at) AS last_at,
                                       SUBSTRING_INDEX(GROUP_CONCAT(ip ORDER BY created_at DESC), ',', 1) AS last_ip
                                FROM login_attempts
                                WHERE success = 0 AND cleared = 0 AND created_at > NOW() - INTERVAL " . LOCK_WINDOW_MIN . " MINUTE
                                GROUP BY username HAVING fails >= " . LOCK_MAX_FAILS)->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($rows as $r) {
        $mins = securityLockMinutesFor($r['username']);
        if ($mins > 0) $out[$r['username']] = ['fails' => (int)$r['fails'], 'minutes' => $mins, 'ip' => $r['last_ip']];
    }
    return $out;
}

/** Minutes left on a username lock, ignoring the caller's own IP. */
function securityLockMinutesFor(string $username): int {
    $st = getDB()->prepare("SELECT created_at FROM login_attempts
                            WHERE username = ? AND success = 0 AND cleared = 0
                              AND created_at > NOW() - INTERVAL " . LOCK_WINDOW_MIN . " MINUTE
                            ORDER BY created_at DESC LIMIT " . LOCK_MAX_FAILS);
    $st->execute([strtolower($username)]);
    $rows = $st->fetchAll(PDO::FETCH_COLUMN);
    if (count($rows) < LOCK_MAX_FAILS) return 0;
    return max(0, (int)ceil((strtotime(end($rows)) + LOCK_WINDOW_MIN * 60 - time()) / 60));
}
