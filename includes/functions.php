<?php
/**
 * DocuNest - Helper Functions
 * Barangay Mahayahay E-Record Management System
 */

if (!defined('BASE_URL')) {
    require_once __DIR__ . '/../config/app.php';
}

/**
 * Redirect to a URL
 */
function redirect(string $url): void {
    if (!str_starts_with($url, 'http')) {
        $url = BASE_URL . ltrim($url, '/');
    }
    // Discard any buffered output so the Location header can be sent cleanly.
    while (ob_get_level()) {
        ob_end_clean();
    }
    header('Location: ' . $url);
    exit();
}

/**
 * Sanitize input to prevent XSS
 */
function sanitize(mixed $input): string {
    return htmlspecialchars(trim((string)$input), ENT_QUOTES, 'UTF-8');
}

/**
 * Format a date string
 */
function formatDate(?string $date, string $format = 'M d, Y'): string {
    if (empty($date) || $date === '0000-00-00') return 'N/A';
    try {
        $dt = new DateTime($date);
        return $dt->format($format);
    } catch (Exception $e) {
        return 'N/A';
    }
}

/**
 * Format a datetime string
 */
function formatDateTime(?string $datetime): string {
    return formatDate($datetime, 'M d, Y h:i A');
}

/**
 * Serialize "next number" generation across simultaneous requests, so two staff
 * (or two online sign-ups) saving at the same moment never get the same number.
 * The MySQL named lock is held until sequenceUnlock() or the end of the request
 * (when the connection closes), i.e. until the new row has been saved.
 */
function sequenceLock(string $name): void {
    $held = &sequenceLocksHeld();
    if (isset($held[$name])) return;
    $st = getDB()->prepare("SELECT GET_LOCK(?, 15)");
    $st->execute(['docunest_seq_' . $name]);
    if (!(int)$st->fetchColumn()) throw new RuntimeException('The system is busy. Please try again in a moment.');
    $held[$name] = true;
}

function sequenceUnlock(string $name): void {
    $held = &sequenceLocksHeld();
    if (!isset($held[$name])) return;
    getDB()->prepare("SELECT RELEASE_LOCK(?)")->execute(['docunest_seq_' . $name]);
    unset($held[$name]);
}

function &sequenceLocksHeld(): array {
    static $held = [];
    return $held;
}

/**
 * Generate unique Resident Number: RES-YYYY-XXXXX
 */
function generateResidentNo(): string {
    $db     = getDB();
    sequenceLock('resident_no');
    $prefix = 'RES-' . date('Y') . '-';
    // Next number after the highest one in use (counting rows would repeat a number after a delete).
    // Numbers reserved by resident accounts that have no resident record yet are counted too.
    $sources = ['residents'];
    try {
        $db->query("SELECT resident_no FROM resident_accounts LIMIT 0");
        $sources[] = 'resident_accounts';
    } catch (PDOException $e) {}
    $next = 1;
    foreach ($sources as $t) {
        $st = $db->prepare("SELECT MAX(CAST(SUBSTRING(resident_no, :pos) AS UNSIGNED)) FROM `$t` WHERE resident_no LIKE :p");
        $st->execute([':pos' => strlen($prefix) + 1, ':p' => $prefix . '%']);
        $next = max($next, (int)$st->fetchColumn() + 1);
    }
    // Final guard: skip any number that is somehow already taken. A locking read sees the
    // latest saved rows even when the caller's transaction started on an older snapshot.
    do {
        $no = $prefix . str_pad((string)$next++, 5, '0', STR_PAD_LEFT);
        $taken = false;
        foreach ($sources as $t) {
            $st = $db->prepare("SELECT 1 FROM `$t` WHERE resident_no = ? LIMIT 1 LOCK IN SHARE MODE");
            $st->execute([$no]);
            $taken = $taken || (bool)$st->fetchColumn();
        }
    } while ($taken);
    return $no;
}

/** Lower-case a name or ID number and drop spaces, dots and hyphens so "Dela Cruz" = "delacruz". */
function residentMatchKey(?string $s): string {
    return str_replace([' ', '.', '-'], '', mb_strtolower(trim((string)$s)));
}

/**
 * Find a resident who is already on record (any status, including pending and inactive).
 * A person matches on first name + last name + suffix + date of birth, or on the same
 * valid ID (type + number). On the cloud copy, registrations still waiting in the inbox
 * for the hall to pull are checked too. Returns ['resident_no', 'status'] or null.
 */
function findExistingResident(array $p, int $excludeId = 0): ?array {
    $db  = getDB();
    $key = fn(string $col) => "LOWER(REPLACE(REPLACE(REPLACE(TRIM(COALESCE($col,'')),' ',''),'.',''),'-',''))";
    $first = residentMatchKey($p['first_name'] ?? '');
    $last  = residentMatchKey($p['last_name'] ?? '');
    $sfx   = residentMatchKey($p['suffix'] ?? '');
    $dob   = (string)($p['date_of_birth'] ?? '');
    $idNo  = residentMatchKey($p['id_number'] ?? '');
    $idType = (string)($p['id_type'] ?? '');

    $where  = [];
    $params = [':exclude' => $excludeId];
    if ($first !== '' && $last !== '' && $dob !== '') {
        $where[] = "({$key('first_name')} = :first AND {$key('last_name')} = :last AND {$key('suffix')} = :sfx AND date_of_birth = :dob)";
        $params += [':first' => $first, ':last' => $last, ':sfx' => $sfx, ':dob' => $dob];
    }
    if ($idNo !== '' && $idType !== '') {
        $where[] = "(id_type = :idtype AND {$key('id_number')} = :idno)";
        $params += [':idtype' => $idType, ':idno' => $idNo];
    }
    if (!$where) return null;

    $st = $db->prepare("SELECT resident_no, status FROM residents WHERE id <> :exclude AND (" . implode(' OR ', $where) . ")
                        ORDER BY FIELD(status, 'active', 'pending', 'inactive') LIMIT 1");
    $st->execute($params);
    if ($row = $st->fetch()) return $row;

    if (isCloudNode()) {
        // Recently pulled ones too: the hall's new row only reaches this copy on its next push
        $st = $db->query("SELECT payload FROM cloud_inbox WHERE kind = 'registration'
                          AND (pulled_at IS NULL OR pulled_at > NOW() - INTERVAL 1 DAY)");
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $q = json_decode($json, true) ?: [];
            $sameName = $first !== '' && $dob !== '' && residentMatchKey($q['first_name'] ?? '') === $first
                && residentMatchKey($q['last_name'] ?? '') === $last && residentMatchKey($q['suffix'] ?? '') === $sfx
                && ($q['date_of_birth'] ?? '') === $dob;
            $sameId = $idNo !== '' && ($q['id_type'] ?? '') === $idType && residentMatchKey($q['id_number'] ?? '') === $idNo;
            if ($sameName || $sameId) return ['resident_no' => null, 'status' => 'pending'];
        }
    }
    return null;
}

/**
 * Generate unique Household Number: HH-001, HH-002, HH-003, etc.
 */
function generateHouseholdNo(): string {
    $db = getDB();
    sequenceLock('household_no');
    $stmt = $db->query("SELECT household_no FROM households WHERE household_no REGEXP '^HH-[0-9]+$' ORDER BY CAST(SUBSTRING(household_no, 4) AS UNSIGNED) DESC LIMIT 1");
    $lastNo = $stmt->fetchColumn();
    
    $next = 1;
    if ($lastNo && preg_match('/^HH-(\d+)$/', $lastNo, $matches)) {
        $next = ((int)$matches[1]) + 1;
    } else {
        $count = (int)$db->query("SELECT COUNT(*) FROM households")->fetchColumn();
        $next = $count + 1;
    }
    
    $checkStmt = $db->prepare("SELECT id FROM households WHERE household_no = ? LOCK IN SHARE MODE");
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

/**
 * Get all settings as key=>value array
 */
function getSettings(): array {
    static $settings = null;
    if ($settings === null) {
        try {
            $db = getDB();
            $stmt = $db->query("SELECT setting_key, setting_value FROM settings");
            $settings = [];
            while ($row = $stmt->fetch()) {
                $settings[$row['setting_key']] = $row['setting_value'];
            }
        } catch (Exception $e) {
            $settings = [];
        }
    }
    return $settings;
}

/**
 * Get a single setting value
 */
function getSetting(string $key, string $default = ''): string {
    $settings = getSettings();
    return $settings[$key] ?? $default;
}

/**
 * Is this installation the read-only cloud mirror (vs. the barangay hall server)?
 */
function isCloudNode(): bool {
    return getSetting('node_role', 'hall') === 'cloud';
}

/**
 * Short-lived file cache for values every visitor sees (e.g. public portal totals),
 * so a busy page runs its queries once per $ttl seconds instead of once per visitor.
 */
function cacheRemember(string $key, int $ttl, callable $compute): mixed {
    $dir  = __DIR__ . '/../storage/cache/';
    $file = $dir . preg_replace('/[^a-z0-9_-]/i', '_', $key) . '.json';
    if (is_file($file) && time() - (int)@filemtime($file) < $ttl) {
        $hit = json_decode((string)@file_get_contents($file), true);
        if (is_array($hit) && array_key_exists('v', $hit)) return $hit['v'];
    }
    $value = $compute();
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $tmp = $file . '.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, json_encode(['v' => $value])) !== false && !@rename($tmp, $file)) @unlink($tmp);
    return $value;
}

/** Public portal hero totals (aggregate counts only), shared by every visitor for 20 seconds. */
function portalStats(): array {
    return cacheRemember('portal_stats', 20, function () {
        $db = getDB();
        return [
            'residents'       => (int)$db->query("SELECT COUNT(*) FROM residents WHERE status='active'")->fetchColumn(),
            'households'      => (int)$db->query("SELECT COUNT(*) FROM households WHERE status='active'")->fetchColumn(),
            'pendingRequests' => (int)$db->query("SELECT COUNT(*) FROM certificate_requests WHERE status='pending'")->fetchColumn(),
        ];
    });
}

/**
 * Format currency to Philippine Peso
 */
function formatCurrency(float $amount): string {
    return '₱' . number_format($amount, 2);
}

/**
 * Calculate age from birthdate
 */
function getAge(?string $birthdate): int {
    if (empty($birthdate) || $birthdate === '0000-00-00') return 0;
    try {
        $birth = new DateTime($birthdate);
        $today = new DateTime();
        return $birth->diff($today)->y;
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * Truncate text with ellipsis
 */
function truncate(string $text, int $length = 100): string {
    $text = strip_tags($text);
    if (mb_strlen($text) <= $length) return $text;
    return mb_substr($text, 0, $length) . '...';
}

/**
 * Handle file upload
 * @return string|false Filename on success, false on failure
 */
function uploadFile(array $file, string $folder = 'general'): string|false {
    $allowed = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'docx'];
    $maxSize = 5 * 1024 * 1024; // 5MB

    if ($file['error'] !== UPLOAD_ERR_OK) return false;
    if ($file['size'] > $maxSize) return false;

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed)) return false;

    $uploadDir = UPLOAD_PATH . $folder . '/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    $filename = uniqid('', true) . '_' . time() . '.' . $ext;
    $destination = $uploadDir . $filename;

    if (move_uploaded_file($file['tmp_name'], $destination)) {
        return $filename;
    }

    return false;
}

/**
 * Validate a date string
 */
function isValidDate(string $date): bool {
    if (empty($date)) return false;
    $d = DateTime::createFromFormat('Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}

/**
 * Return 'active' CSS class if current matches page
 */
function activeMenu(string $current, string $page): string {
    return $current === $page ? 'active' : '';
}

/** Rows per page on the server-paginated admin lists. */
const LIST_PER_PAGE = 50;

/** [page number, row offset] for a server-paginated list (?page=N). */
function pageParams(int $perPage = LIST_PER_PAGE): array {
    $page = max(1, (int)($_GET['page'] ?? 1));
    return [$page, ($page - 1) * $perPage];
}

/**
 * "Showing 51-100 of 4,812" plus page links that keep the current filters.
 * Lists are paged on the server so a large barangay never sends every row to the browser.
 */
function listFooter(int $total, int $page, int $perPage = LIST_PER_PAGE): string {
    $q = $_GET;
    unset($q['page']);
    $from = $total ? ($page - 1) * $perPage + 1 : 0;
    $to   = min($total, $page * $perPage);
    return '<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 px-3 py-2 border-top no-print">'
         . '<small class="text-muted">' . ($total ? 'Showing ' . number_format($from) . '–' . number_format($to) . ' of ' . number_format($total) : 'No entries found') . '</small>'
         . pagination($total, $perPage, $page, '?' . htmlspecialchars(http_build_query($q)))
         . '</div>';
}

/**
 * Send a query's rows as a CSV download, one row at a time, so exporting tens of
 * thousands of records never holds them all in memory. Ends the request.
 */
function streamCsv(string $filename, array $headers, PDOStatement $stmt, callable $row): void {
    while (ob_get_level()) ob_end_clean();
    @set_time_limit(0);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename) . '_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");                    // BOM so Excel reads UTF-8 names correctly
    fputcsv($out, $headers);
    while ($r = $stmt->fetch()) fputcsv($out, $row($r));
    fclose($out);
    exit;
}

/**
 * Generate pagination HTML
 */
function pagination(int $total, int $perPage, int $currentPage, string $url): string {
    if ($total <= $perPage) return '';

    $totalPages = ceil($total / $perPage);
    $html = '<nav aria-label="Page navigation"><ul class="pagination pagination-sm justify-content-center flex-wrap">';

    // Previous
    $prevDisabled = $currentPage <= 1 ? 'disabled' : '';
    $prevPage = max(1, $currentPage - 1);
    $html .= '<li class="page-item ' . $prevDisabled . '">';
    $html .= '<a class="page-link" href="' . $url . '&page=' . $prevPage . '">&laquo;</a></li>';

    // Pages
    $start = max(1, $currentPage - 2);
    $end = min($totalPages, $currentPage + 2);

    if ($start > 1) {
        $html .= '<li class="page-item"><a class="page-link" href="' . $url . '&page=1">1</a></li>';
        if ($start > 2) $html .= '<li class="page-item disabled"><span class="page-link">...</span></li>';
    }

    for ($i = $start; $i <= $end; $i++) {
        $active = $i === $currentPage ? 'active' : '';
        $html .= '<li class="page-item ' . $active . '">';
        $html .= '<a class="page-link" href="' . $url . '&page=' . $i . '">' . $i . '</a></li>';
    }

    if ($end < $totalPages) {
        if ($end < $totalPages - 1) $html .= '<li class="page-item disabled"><span class="page-link">...</span></li>';
        $html .= '<li class="page-item"><a class="page-link" href="' . $url . '&page=' . $totalPages . '">' . $totalPages . '</a></li>';
    }

    // Next
    $nextDisabled = $currentPage >= $totalPages ? 'disabled' : '';
    $nextPage = min($totalPages, $currentPage + 1);
    $html .= '<li class="page-item ' . $nextDisabled . '">';
    $html .= '<a class="page-link" href="' . $url . '&page=' . $nextPage . '">&raquo;</a></li>';

    $html .= '</ul></nav>';
    return $html;
}

/**
 * Generate CSRF token
 */
function generateCsrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Verify CSRF token
 */
function verifyCsrfToken(string $token): bool {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Set flash message
 */
function setFlash(string $type, string $message): void {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

/**
 * Get and clear flash message
 */
function getFlash(): ?array {
    if (isset($_SESSION['flash'])) {
        $flash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $flash;
    }
    return null;
}
