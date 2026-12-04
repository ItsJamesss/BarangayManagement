<?php
/**
 * DocuNest - Installer
 * Opens automatically on a fresh upload (no config/local.php). Saves the database
 * login to config/local.php, creates the tables (or imports the bundled data in
 * database/initial-data.sql) and the first Super Administrator and System Administrator,
 * then locks itself.
 * To run it again, delete config/local.php.
 */

define('DOCUNEST_SETUP', true);
date_default_timezone_set('Asia/Manila');

$root      = __DIR__;
$localFile = $root . '/config/local.php';
$dataFile  = $root . '/database/initial-data.sql';
$hasData   = is_file($dataFile);
$errors    = [];
$success   = [];
$done      = false;
$e         = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

/** PDO with the same session settings the app uses. */
function setupConnect(string $host, string $user, string $pass, ?string $db): PDO {
    $dsn = 'mysql:host=' . $host . ($db !== null ? ';dbname=' . $db : '') . ';charset=utf8mb4';
    return new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci', time_zone = '" . date('P') . "',"
                                      . " sql_mode = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION'",
    ]);
}

/** Split an SQL script into statements, respecting quotes and comments (data may contain ';'). */
function setupSplitSql(string $sql): array {
    $out = []; $buf = ''; $len = strlen($sql); $q = null;
    for ($i = 0; $i < $len; $i++) {
        $c = $sql[$i];
        if ($q !== null) {
            $buf .= $c;
            if ($c === '\\' && $q !== '`' && $i + 1 < $len) { $buf .= $sql[++$i]; continue; }
            if ($c === $q) $q = null;
            continue;
        }
        if ($c === "'" || $c === '"' || $c === '`') { $q = $c; $buf .= $c; continue; }
        if (($c === '-' && substr($sql, $i, 3) === '-- ') || $c === '#') {          // line comment
            $nl = strpos($sql, "\n", $i); $i = $nl === false ? $len : $nl; $buf .= "\n"; continue;
        }
        if ($c === '/' && ($sql[$i + 1] ?? '') === '*') {                           // block comment
            $end = strpos($sql, '*/', $i + 2); $i = $end === false ? $len : $end + 1; continue;
        }
        if ($c === ';') { if (trim($buf) !== '') $out[] = trim($buf); $buf = ''; continue; }
        $buf .= $c;
    }
    if (trim($buf) !== '') $out[] = trim($buf);
    return $out;
}

/** Run an SQL file into the selected database. CREATE DATABASE / USE lines are skipped (the host names the database). */
function setupRunSqlFile(PDO $pdo, string $file): int {
    $n = 0;
    foreach (setupSplitSql(file_get_contents($file)) as $stmt) {
        if (preg_match('/^(CREATE\s+DATABASE|USE\s)/i', $stmt)) continue;
        try {
            $pdo->exec($stmt);
            $n++;
        } catch (PDOException $ex) {
            // Already exists / duplicate rows: fine when re-running
            if (!in_array($ex->getCode(), ['23000', '42S01'], true)) throw $ex;
        }
    }
    return $n;
}

/* ── Already installed? Then stay locked. ── */
$installed = false;
if (is_file($localFile)) {
    $installed = true;
} elseif (stripos(PHP_OS, 'WIN') === 0) {
    // XAMPP with the built-in defaults and an existing database counts as installed too
    try {
        $installed = (int)setupConnect('localhost', 'root', '', 'brngym_db')->query("SELECT COUNT(*) FROM users")->fetchColumn() > 0;
    } catch (Throwable $ex) {}
}

/* ── Server requirements ── */
$checks = [
    'PHP 8.0 or newer'           => version_compare(PHP_VERSION, '8.0.0', '>='),
    'PDO MySQL extension'        => extension_loaded('pdo_mysql'),
    'OpenSSL extension'          => extension_loaded('openssl'),
    'Mbstring extension'         => extension_loaded('mbstring'),
    'Zip extension (backups)'    => class_exists('ZipArchive'),
    'Fileinfo extension'         => class_exists('finfo'),
    'config/ is writable'        => is_writable($root . '/config'),
    'storage/ is writable'       => is_writable($root . '/storage'),
    'assets/uploads/ is writable'=> is_writable($root . '/assets/uploads'),
];
$checksOk = !in_array(false, $checks, true);

if (!$installed && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $dbHost = trim($_POST['db_host'] ?? 'localhost') ?: 'localhost';
    $dbName = trim($_POST['db_name'] ?? '');
    $dbUser = trim($_POST['db_user'] ?? '');
    $dbPass = (string)($_POST['db_pass'] ?? '');
    $mode   = ($hasData && ($_POST['mode'] ?? 'import') === 'import') ? 'import' : 'fresh';

    // The two accounts a fresh install starts with: Super Administrator and System Administrator
    $accounts = [];
    foreach (['super' => ['superadmin', 'Super Administrator'], 'sys' => ['admin', 'System Administrator']] as $p => [$role, $label]) {
        $accounts[$p] = [
            'role'     => $role,
            'label'    => $label,
            'name'     => trim($_POST[$p . '_name'] ?? ''),
            'email'    => trim($_POST[$p . '_email'] ?? ''),
            'username' => trim($_POST[$p . '_username'] ?? ''),
            'password' => (string)($_POST[$p . '_password'] ?? ''),
        ];
    }

    try {
        if (!$checksOk) throw new Exception('Fix the server requirements listed below first.');
        if ($dbName === '' || $dbUser === '') throw new Exception('Enter the database name and username.');
        if (!preg_match('/^[A-Za-z0-9_\-$]+$/', $dbName)) throw new Exception('The database name may only contain letters, numbers, _ and -.');
        if ($mode === 'fresh') {
            foreach ($accounts as $a) {
                if ($a['name'] === '' || $a['username'] === '' || !filter_var($a['email'], FILTER_VALIDATE_EMAIL)) throw new Exception("Enter the {$a['label']}'s name, a valid email and a username.");
                if (strlen($a['password']) < 8) throw new Exception("The {$a['label']} password must be at least 8 characters.");
            }
            if (strcasecmp($accounts['super']['username'], $accounts['sys']['username']) === 0) throw new Exception('The Super Administrator and System Administrator need different usernames.');
            if (strcasecmp($accounts['super']['email'], $accounts['sys']['email']) === 0) throw new Exception('The Super Administrator and System Administrator need different emails.');
        }

        // 1. Connect. Web hosts create the database in their control panel; XAMPP may need it created.
        try {
            $pdo = setupConnect($dbHost, $dbUser, $dbPass, $dbName);
        } catch (PDOException $ex) {
            if (strpos($ex->getMessage(), '1049') === false) throw $ex;           // 1049 = unknown database
            $pdo = setupConnect($dbHost, $dbUser, $dbPass, null);
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("USE `{$dbName}`");
        }
        $success[] = "Connected to database `{$dbName}`.";

        // 2. Tables and data (skipped when this database already holds a DocuNest installation)
        $existing = 0;
        try { $existing = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn(); } catch (PDOException $ex) {}
        if ($existing > 0) {
            $success[] = "This database already contains DocuNest data ({$existing} user accounts). It was kept as is.";
        } elseif ($mode === 'import') {
            @set_time_limit(300);
            $n = setupRunSqlFile($pdo, $dataFile);
            $success[] = "Imported the bundled records ({$n} statements). Sign in with your existing accounts.";
        } else {
            setupRunSqlFile($pdo, $root . '/database/setup.sql');
            $st  = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
            $ins = $pdo->prepare("INSERT INTO users (name, email, username, password, role, status, created_at) VALUES (?, ?, ?, ?, ?, 'active', NOW())");
            foreach ($accounts as $a) {
                $st->execute([$a['username'], $a['email']]);
                if (!$st->fetch()) $ins->execute([$a['name'], $a['email'], $a['username'], password_hash($a['password'], PASSWORD_BCRYPT), $a['role']]);
            }
            $success[] = "Created the tables, the Super Administrator account '{$accounts['super']['username']}' and the System Administrator account '{$accounts['sys']['username']}'.";
        }

        // 3. Save the connection settings
        $php = "<?php\n// DocuNest - this installation's settings (written by setup.php on " . date('Y-m-d H:i') . ").\n"
             . "// Delete this file to run setup.php again.\n"
             . "define('DB_HOST', " . var_export($dbHost, true) . ");\n"
             . "define('DB_NAME', " . var_export($dbName, true) . ");\n"
             . "define('DB_USER', " . var_export($dbUser, true) . ");\n"
             . "define('DB_PASS', " . var_export($dbPass, true) . ");\n";
        if (file_put_contents($localFile, $php, LOCK_EX) === false) throw new Exception('Could not write config/local.php. Make the config folder writable.');
        @chmod($localFile, 0640);
        $success[] = 'Saved the database settings to config/local.php.';

        // 4. Bring the schema up to date with the app's own migrations
        require_once $root . '/config/database.php';
        require_once $root . '/includes/schema.php';
        ensureSchema();
        installSyncTriggers(getDB());
        $success[] = 'Database structure is up to date.';

        // 5. Writable folders the app uses
        foreach (['storage/cache', 'storage/ids', 'storage/keys', 'storage/backups', 'assets/uploads/profiles',
                  'assets/uploads/announcements', 'assets/uploads/logos', 'assets/uploads/general'] as $d) {
            if (!is_dir($root . '/' . $d)) @mkdir($root . '/' . $d, 0755, true);
        }

        // The bundled records now live in the database; don't leave a copy on the web server
        if ($mode === 'import' && $hasData) @unlink($dataFile);

        $done = true;
    } catch (Throwable $ex) {
        $msg = $ex->getMessage();
        if (str_contains($msg, '1045') || str_contains($msg, 'Access denied')) $msg = 'The database username or password is wrong, or that user has no access to this database. (' . $msg . ')';
        elseif (str_contains($msg, '2002')) $msg = 'Could not reach the database server. On Hostinger the host is usually "localhost". (' . $msg . ')';
        $errors[] = $msg;
    }
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="portal" data-bs-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>System Setup — DocuNest</title>
<link rel="stylesheet" href="assets/vendor/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="assets/vendor/fontawesome/css/all.min.css">
<link rel="stylesheet" href="assets/css/public.css?v=<?= @filemtime(__DIR__ . '/assets/css/public.css') ?>">
</head>
<body class="center-body">

<div class="auth-card wide">
  <div class="setup-head">
    <div class="brand-mark" style="width:42px;height:42px;"><i class="fas fa-database"></i></div>
    <div>
      <h1>DocuNest Setup</h1>
      <p>Barangay Mahayahay E-Record Management System</p>
    </div>
  </div>

  <div class="setup-body">

    <?php if ($errors): ?>
      <div class="alert alert-danger">
        <?php foreach ($errors as $err): ?>
          <div class="d-flex gap-2 align-items-start"><i class="fas fa-circle-exclamation" style="margin-top:3px;"></i><span><?= $e($err) ?></span></div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if ($success): ?>
      <div class="alert alert-success">
        <div class="fw-600 mb-1">Setup progress</div>
        <ul class="mb-0 ps-3">
          <?php foreach ($success as $msg): ?><li><?= $e($msg) ?></li><?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <?php if ($done): ?>
      <div class="text-center py-3">
        <div class="auth-icon" style="background:var(--success-bg);color:var(--success-fg);box-shadow:inset 0 0 0 1px var(--success-border);"><i class="fas fa-check"></i></div>
        <h2 class="h5 fw-600">Setup complete</h2>
        <p class="text-muted mb-3">DocuNest is installed. This setup page is now locked.</p>
        <a href="login.php" class="btn btn-primary btn-lg">Go to sign in</a>
      </div>
    <?php elseif ($installed): ?>
      <div class="text-center py-3">
        <div class="auth-icon"><i class="fas fa-lock"></i></div>
        <h2 class="h5 fw-600">Already installed</h2>
        <p class="text-muted mb-3">DocuNest is already set up on this server. To run setup again, delete <code>config/local.php</code> first.</p>
        <a href="login.php" class="btn btn-primary">Go to sign in</a>
      </div>
    <?php else: ?>

      <?php if (!$checksOk): ?>
        <div class="alert alert-warning">
          <div class="fw-600 mb-1">Server requirements</div>
          <ul class="mb-0 ps-3 small">
            <?php foreach ($checks as $label => $ok): ?>
              <li class="<?= $ok ? 'text-success' : 'text-danger fw-600' ?>"><?= $ok ? '&#10003;' : '&#10007;' ?> <?= $e($label) ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <p class="text-muted mb-4" style="font-size:.9rem;">Enter the MySQL database you created in your hosting panel (on Hostinger: <b>Databases &rsaquo; Management</b>). The names there look like <code>u123456789_docunest</code>.</p>

      <form method="POST" autocomplete="off">
        <div class="setup-section">
          <h6><span class="step-badge">1</span>Database connection</h6>
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label">Host</label>
              <input type="text" name="db_host" class="form-control" value="<?= $e($_POST['db_host'] ?? 'localhost') ?>" required>
            </div>
            <div class="col-md-6">
              <label class="form-label">Database name</label>
              <input type="text" name="db_name" class="form-control" value="<?= $e($_POST['db_name'] ?? '') ?>" placeholder="u123456789_docunest" required>
            </div>
            <div class="col-md-6">
              <label class="form-label">Database username</label>
              <input type="text" name="db_user" class="form-control" value="<?= $e($_POST['db_user'] ?? '') ?>" placeholder="u123456789_admin" required>
            </div>
            <div class="col-md-6">
              <label class="form-label">Database password</label>
              <input type="password" name="db_pass" class="form-control">
            </div>
          </div>
        </div>

        <div class="setup-section">
          <h6><span class="step-badge">2</span>Records</h6>
          <?php $mode = $_POST['mode'] ?? ($hasData ? 'import' : 'fresh'); ?>
          <?php if ($hasData): ?>
          <div class="form-check mb-2">
            <input class="form-check-input" type="radio" name="mode" id="m-import" value="import" <?= $mode === 'import' ? 'checked' : '' ?>>
            <label class="form-check-label" for="m-import"><b>Bring over the existing records</b> (residents, requests, settings and user accounts from the barangay computer). Sign in with the same usernames and passwords as before.</label>
          </div>
          <?php endif; ?>
          <div class="form-check">
            <input class="form-check-input" type="radio" name="mode" id="m-fresh" value="fresh" <?= $mode === 'fresh' ? 'checked' : '' ?>>
            <label class="form-check-label" for="m-fresh"><b>Start empty</b> and create the Super Administrator and System Administrator accounts:</label>
          </div>
          <div id="adminFields">
            <?php foreach ([
                'super' => ['Super Administrator',  'Full access, including maintenance mode, backups, security and managing other Super Administrators.', 'superadmin'],
                'sys'   => ['System Administrator', 'Manages user accounts, settings, sync and backups.', 'admin'],
            ] as $p => [$label, $desc, $defUser]): ?>
            <div class="mt-3">
              <div class="fw-600"><?= $e($label) ?></div>
              <div class="form-text mt-0"><?= $e($desc) ?></div>
            </div>
            <div class="row g-3 mt-0">
              <div class="col-md-6">
                <label class="form-label">Full name</label>
                <input type="text" name="<?= $p ?>_name" class="form-control" value="<?= $e($_POST[$p . '_name'] ?? $label) ?>">
              </div>
              <div class="col-md-6">
                <label class="form-label">Email</label>
                <input type="email" name="<?= $p ?>_email" class="form-control" value="<?= $e($_POST[$p . '_email'] ?? '') ?>">
              </div>
              <div class="col-md-6">
                <label class="form-label">Username</label>
                <input type="text" name="<?= $p ?>_username" class="form-control" value="<?= $e($_POST[$p . '_username'] ?? $defUser) ?>">
              </div>
              <div class="col-md-6">
                <label class="form-label">Password</label>
                <input type="password" name="<?= $p ?>_password" class="form-control" minlength="8" autocomplete="new-password">
                <div class="form-text">At least 8 characters</div>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="d-grid">
          <button type="submit" class="btn btn-primary btn-lg" <?= $checksOk ? '' : 'disabled' ?>>Install</button>
        </div>
      </form>
      <script>
        (function () {
          const box = document.getElementById('adminFields');
          const sync = () => { const f = document.getElementById('m-fresh').checked; box.style.display = f ? '' : 'none'; };
          document.querySelectorAll('input[name="mode"]').forEach(r => r.addEventListener('change', sync));
          sync();
        })();
      </script>
    <?php endif; ?>

  </div>
  <div class="setup-foot">
    DocuNest v1.0 &middot; Barangay Mahayahay &middot; For official use only
  </div>
</div>

</body>
</html>
