<?php
/**
 * DocuNest - Application Configuration
 * Barangay Mahayahay E-Record Management System
 */

define('APP_NAME', 'DocuNest');
define('APP_VERSION', '1.0');
define('SESSION_TIMEOUT', 1200); // 20 minutes in seconds

// Philippine Standard Time for dates on records and certificates
date_default_timezone_set('Asia/Manila');

// Ensure standard UTF-8 text encoding across PHP and multibyte string handling
ini_set('default_charset', 'UTF-8');
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}

// No page takes array query parameters; a tampered URL like ?status[]=x would
// otherwise crash string functions with a TypeError
foreach ($_GET as $k => $v) {
    if (is_array($v)) $_GET[$k] = '';
}

// Load database configuration (also works out BASE_URL and sends fresh uploads to setup.php)
require_once __DIR__ . '/database.php';

/**
 * URL of a local CSS/JS file, versioned by when it last changed, so browsers can
 * keep it cached (see .htaccess) and still pick up every edit straight away.
 */
function asset(string $path): string {
    $mtime = @filemtime(__DIR__ . '/../' . $path);
    return BASE_URL . $path . ($mtime ? '?v=' . $mtime : '');
}

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        // HTTPS-only cookie when the site is served over HTTPS (e.g. on the web host)
        'secure'   => PHP_SAPI !== 'cli' && requestIsHttps(),
        'httponly' => true,
        // Lax (not Strict) so the session survives the redirect back from Maya checkout
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Signed-in session tracking: honours remote sign-outs by a Super Administrator
require_once __DIR__ . '/../includes/security.php';
securityCheckSession();

// Maintenance mode: only Super Administrators get past this while it is on
require_once __DIR__ . '/../includes/maintenance.php';
enforceMaintenanceMode();
