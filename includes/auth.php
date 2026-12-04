<?php
require_once __DIR__ . '/rbac.php';
/**
 * DocuNest - Authentication Functions
 * Barangay Mahayahay E-Record Management System
 */

if (!defined('BASE_URL')) {
    require_once __DIR__ . '/../config/app.php';
}
require_once __DIR__ . '/functions.php';

/**
 * Check if user is logged in
 */
function isLoggedIn(): bool {
    // A staff sign-in always sets the role; a bare user_id (left by older resident sign-up code) is not staff
    return !empty($_SESSION['user_id']) && !empty($_SESSION['user_role']);
}

/**
 * Require login - redirect to login page if not authenticated
 */
function requireLogin(): void {
    if (!isLoggedIn()) {
        setFlash('warning', 'Please log in to access that page.');
        redirect(BASE_URL . 'login.php');
    }
}

/**
 * Require admin role
 */
function requireAdmin(): void {
    requireLogin();
    if (!isAdmin()) {
        setFlash('error', 'Access denied. Administrator privileges required.');
        redirect(BASE_URL . 'admin/dashboard.php');
    }
}

/**
 * Get current logged-in user as array
 */
function getCurrentUser(): ?array {
    if (!isLoggedIn()) return null;
    return [
        'id'            => $_SESSION['user_id'],
        'name'          => $_SESSION['user_name'] ?? '',
        'email'         => $_SESSION['user_email'] ?? '',
        'username'      => $_SESSION['user_username'] ?? '',
        'role'          => $_SESSION['user_role'] ?? 'staff',
        'profile_photo' => $_SESSION['user_photo'] ?? null,
    ];
}

/**
 * Check for session timeout (20 minutes of inactivity)
 * Redirect to login if timed out, update last activity otherwise
 */
function checkSessionTimeout(): void {
    if (!isLoggedIn()) return;

    $timeout = SESSION_TIMEOUT; // 1200 seconds = 20 minutes

    if (isset($_SESSION['last_activity'])) {
        $elapsed = time() - $_SESSION['last_activity'];
        if ($elapsed > $timeout) {
            session_unset();
            session_destroy();
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            setFlash('warning', 'Your session has expired due to inactivity. Please log in again.');
            redirect(BASE_URL . 'login.php');
        }
    }

    $_SESSION['last_activity'] = time();
}

/**
 * Log in a user by username/email and password
 */
function loginUser(string $usernameOrEmail, string $password): bool {
    try {
        $db = getDB();
        $stmt = $db->prepare(
            "SELECT id, name, email, username, password, role, status, profile_photo
             FROM users
             WHERE (username = :u OR email = :e) AND status = 'active'
             LIMIT 1"
        );
        $stmt->execute([':u' => $usernameOrEmail, ':e' => $usernameOrEmail]);
        $user = $stmt->fetch();

        if (!$user) return false;
        // Residents log in through resident portal, not admin panel
        if (($user['role'] ?? '') === 'resident') return false;
        if (!password_verify($password, $user['password'])) return false;

        // Set session variables
        $_SESSION['user_id']       = $user['id'];
        $_SESSION['user_name']     = $user['name'];
        $_SESSION['user_email']    = $user['email'];
        $_SESSION['user_username'] = $user['username'];
        $_SESSION['user_role']     = $user['role'];
        $_SESSION['user_photo']    = $user['profile_photo'];
        $_SESSION['last_activity'] = time();
        securityStartSession('staff', (int)$user['id'], $user['username'], $user['name'], $user['role']);

        // Update last login timestamp
        $upd = $db->prepare("UPDATE users SET last_login = NOW() WHERE id = :id");
        $upd->execute([':id' => $user['id']]);

        // Log the login action
        require_once __DIR__ . '/audit.php';
        logAudit('LOGIN', 'Auth', 'User logged in: ' . $user['username'], $user['id']);

        return true;
    } catch (Exception $e) {
        error_log('Login error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Log out the current user
 */
function logoutUser(): void {
    if (isLoggedIn()) {
        require_once __DIR__ . '/audit.php';
        logAudit('LOGOUT', 'Auth', 'User logged out: ' . ($_SESSION['user_username'] ?? 'unknown'));
    }
    securityEndSession();
    session_unset();
    session_destroy();
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    setFlash('success', 'You have been logged out successfully.');
    redirect(BASE_URL . 'login.php');
}

/**
 * Check if current user is an admin
 */
function isAdmin(): bool {
    return in_array($_SESSION['user_role'] ?? '', ['admin', 'superadmin'], true);
}
