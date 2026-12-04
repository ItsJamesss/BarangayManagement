<?php
/**
 * DocuNest - Database Configuration
 * Barangay Mahayahay E-Record Management System
 */

// Per-installation settings (DB_*, optional BASE_URL) live in config/local.php,
// which setup.php writes. Without it the XAMPP defaults below are used.
if (file_exists(__DIR__ . '/local.php')) {
    require __DIR__ . '/local.php';
}

defined('DB_HOST') || define('DB_HOST', 'localhost');
defined('DB_NAME') || define('DB_NAME', 'brngym_db');
defined('DB_USER') || define('DB_USER', 'root');
defined('DB_PASS') || define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');

/** Is the request served over HTTPS (directly or behind the host's proxy / CDN)? */
function requestIsHttps(): bool {
    return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443'
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on';
}

/**
 * URL path of the application folder, e.g. "/" when installed in public_html
 * or "/brngymanagementsys/" under XAMPP's htdocs. Worked out from the running
 * script, so the system can be uploaded to any folder without editing anything.
 */
function appBasePath(): string {
    $root   = str_replace('\\', '/', (string)realpath(__DIR__ . '/..'));
    $script = str_replace('\\', '/', (string)realpath($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $name   = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($root !== '' && $script !== '' && $name !== '' && stripos($script, $root . '/') === 0) {
        $rel = substr($script, strlen($root));                       // e.g. /admin/dashboard.php
        if (strlen($name) >= strlen($rel) && strcasecmp(substr($name, -strlen($rel)), $rel) === 0) {
            return rtrim(substr($name, 0, -strlen($rel)), '/') . '/';
        }
    }
    return '/';
}

// Follow the address the client used, so other PCs on the barangay LAN
// (e.g. http://192.168.1.10/brngymanagementsys/) and the hosted domain both get
// working links. Only plain host names and IPs are accepted to avoid Host-header injection.
if (!defined('BASE_URL')) {
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    if (!preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $host)) $host = 'localhost';
    define('BASE_URL', (requestIsHttps() ? 'https' : 'http') . '://' . $host . appBasePath());
}
define('UPLOAD_PATH', __DIR__ . '/../assets/uploads/');
define('UPLOAD_URL', BASE_URL . 'assets/uploads/');

// A fresh upload (no config/local.php) on a web host goes straight to the installer.
// XAMPP keeps working with the defaults above.
if (PHP_SAPI !== 'cli' && !file_exists(__DIR__ . '/local.php') && !defined('DOCUNEST_SETUP')) {
    $local = in_array($_SERVER['SERVER_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
          || stripos(PHP_OS, 'WIN') === 0;
    if (!$local) {
        header('Location: ' . BASE_URL . 'setup.php');
        exit;
    }
}

/**
 * Get or create a static PDO database connection
 * @return PDO
 */
function getDB(): PDO {
    static $pdo = null;

    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            // Use PHP's time zone (Asia/Manila) so NOW() and timestamps match date().
            // sql_mode matches the XAMPP server the system was built on; hosting
            // providers default to strict mode, which rejects some of its queries.
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci', time_zone = '" . date('P') . "',"
                                          . " sql_mode = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION'",
        ];
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            error_log('Database connection failed: ' . $e->getMessage());
            http_response_code(500);
            die('<div style="font-family:sans-serif;padding:40px;text-align:center;">
                <h2 style="color:#e53e3e;">Database Connection Error</h2>
                <p>Unable to connect to the database. Please check your configuration.</p>
                <p><a href="' . BASE_URL . 'setup.php">Run Setup</a></p>
            </div>');
        }
    }

    return $pdo;
}
