<?php
/**
 * DocuNest - Certificate Requests
 * Shared definitions and helpers for the certificate request feature
 * (public request form, tracking, admin processing and printing).
 */

require_once __DIR__ . '/functions.php';

/**
 * Certificate types offered to residents.
 *  - fee:       default fee in PHP (overridable in Settings > Certificates)
 *  - dob:       date of birth required
 *  - civil:     civil status required
 *  - purpose:   ask for a purpose; purpose_label / purpose_hint describe it
 */
function certificateTypes(): array {
    return [
        'clearance' => [
            'name'        => 'Barangay Residency',
            'short'       => 'Residency / Good Moral',
            'desc'        => 'Certifies residency, good moral character and no derogatory record.',
            'icon'        => 'fa-id-card',
            'fee'         => 50,
            'dob'         => true,
            'civil'       => true,
            'purpose'     => false,
        ],
        'residency' => [
            'name'        => 'Barangay Certification of Residency',
            'short'       => 'Certification of Residency',
            'desc'        => 'Detailed residency certification with birth and parent details, e.g. for late birth registration.',
            'icon'        => 'fa-file-signature',
            'fee'         => 50,
            'dob'         => true,
            'civil'       => false,
            'purpose'     => true,
            'purpose_label' => 'This certification is to assist in obtaining',
            'purpose_hint'  => 'e.g. Birth Registration',
        ],
        'indigency' => [
            'name'        => 'Certificate of Indigency',
            'short'       => 'Indigency',
            'desc'        => 'Certifies that the resident belongs to an indigent family, for assistance programs.',
            'icon'        => 'fa-hand-holding-heart',
            'fee'         => 0,
            'dob'         => true,
            'civil'       => false,
            'purpose'     => true,
            'purpose_label' => 'Purpose (to avail)',
            'purpose_hint'  => 'e.g. Medical / Financial Assistance at CONGRESSIONAL OFFICE',
        ],
        'cohabitation' => [
            'name'        => 'Certificate of Co-Habitation',
            'short'       => 'Co-Habitation',
            'desc'        => 'Certifies that two residents have been living together as partners.',
            'icon'        => 'fa-people-roof',
            'fee'         => 50,
            'dob'         => false,
            'civil'       => false,
            'purpose'     => false,
        ],
        'ftj' => [
            'name'        => 'First Time Jobseeker Certification',
            'short'       => 'First Time Jobseeker (RA 11261)',
            'desc'        => 'Barangay certification for first time jobseekers under RA 11261. Free of charge.',
            'icon'        => 'fa-briefcase',
            'fee'         => 0,
            'dob'         => true,
            'civil'       => true,
            'purpose'     => false,
        ],
    ];
}

function certificateType(string $key): ?array {
    return certificateTypes()[$key] ?? null;
}

/** Fee for a type: Settings override, else default. */
function certificateFee(string $key): float {
    $t = certificateType($key);
    $v = getSetting('fee_' . $key, '');
    return $v !== '' ? (float)$v : (float)($t['fee'] ?? 0);
}

/** Request statuses: key => [label, badge class, description] */
function certificateStatuses(): array {
    return [
        'pending'  => ['Pending review',   'badge-status-pending',   'Waiting for barangay staff to review your request.'],
        'approved' => ['Awaiting payment', 'badge-status-published', 'Approved. Please pay the fee at the barangay hall to receive your certificate.'],
        'paid'     => ['Ready for release','badge-status-active',    'Paid. Your certificate is being prepared or ready to claim at the barangay hall.'],
        'released' => ['Released',         'badge-status-archived',  'Your certificate has been released.'],
        'rejected' => ['Rejected',         'badge-status-rejected',  'Your request was not approved.'],
    ];
}

/**
 * Create the certificate_requests table if it does not exist yet,
 * so existing installations work without re-running setup.
 */
function ensureCertificateSchema(): void {
    static $done = false;
    if ($done) return;
    // Cheap probe first: DDL on every request takes metadata locks under load and
    // implicitly commits any open transaction.
    try {
        getDB()->query("SELECT 1 FROM `certificate_requests` LIMIT 0");
        $done = true;
        return;
    } catch (PDOException $e) {}
    getDB()->exec("CREATE TABLE IF NOT EXISTS `certificate_requests` (
        `id`             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `reference_no`   VARCHAR(20)  NOT NULL UNIQUE,
        `cert_type`      VARCHAR(30)  NOT NULL,
        `first_name`     VARCHAR(80)  NOT NULL,
        `middle_name`    VARCHAR(80)  DEFAULT NULL,
        `last_name`      VARCHAR(80)  NOT NULL,
        `suffix`         VARCHAR(20)  DEFAULT NULL,
        `sex`            VARCHAR(10)  DEFAULT NULL,
        `date_of_birth`  DATE         DEFAULT NULL,
        `civil_status`   VARCHAR(20)  DEFAULT NULL,
        `purok_id`       INT UNSIGNED DEFAULT NULL,
        `sitio`          VARCHAR(120) DEFAULT NULL,
        `contact_number` VARCHAR(20)  NOT NULL,
        `email`          VARCHAR(150) DEFAULT NULL,
        `purpose`        VARCHAR(255) DEFAULT NULL,
        `details`        TEXT         DEFAULT NULL,
        `status`         VARCHAR(20)  NOT NULL DEFAULT 'pending',
        `fee`            DECIMAL(10,2) NOT NULL DEFAULT 0,
        `amount_paid`    DECIMAL(10,2) DEFAULT NULL,
        `or_number`      VARCHAR(50)  DEFAULT NULL,
        `issue_date`     DATE         DEFAULT NULL,
        `remarks`        TEXT         DEFAULT NULL,
        `processed_by`   INT UNSIGNED DEFAULT NULL,
        `approved_at`    DATETIME     DEFAULT NULL,
        `paid_at`        DATETIME     DEFAULT NULL,
        `printed_at`     DATETIME     DEFAULT NULL,
        `released_at`    DATETIME     DEFAULT NULL,
        `created_at`     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
        `updated_at`     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX `idx_status` (`status`),
        INDEX `idx_type`   (`cert_type`),
        INDEX `idx_created`(`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** Reference number like CR-2026-7F3A9C (unguessable, used for tracking). */
function generateCertificateRef(): string {
    $db = getDB();
    do {
        $ref  = 'CR-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $stmt = $db->prepare("SELECT 1 FROM certificate_requests WHERE reference_no = ?");
        $stmt->execute([$ref]);
    } while ($stmt->fetchColumn());
    return $ref;
}

/** Digits only, for comparing phone numbers. */
function normalizePhone(?string $p): string {
    return preg_replace('/\D+/', '', (string)$p);
}

/* ── Formatting helpers used by the printed certificates ── */

function upper(?string $s): string {
    return mb_strtoupper(trim((string)$s), 'UTF-8');
}

/** "JULIEGEN S. BUSTALIÑO" (First M. Last Suffix) */
function certNameFirst(array $r): string {
    $mi = trim((string)($r['middle_name'] ?? ''));
    $parts = [trim($r['first_name'] ?? '')];
    if ($mi !== '') $parts[] = mb_substr($mi, 0, 1) . '.';
    $parts[] = trim($r['last_name'] ?? '');
    if (!empty($r['suffix'])) $parts[] = trim($r['suffix']);
    return upper(implode(' ', array_filter($parts)));
}

/** "PUNDATO, GAFUR ZALDIVAR" (Last, First Middle) */
function certNameLast(array $r, bool $fullMiddle = true): string {
    $mid = trim((string)($r['middle_name'] ?? ''));
    if ($mid !== '' && !$fullMiddle) $mid = mb_substr($mid, 0, 1) . '.';
    $first = trim(($r['first_name'] ?? '') . ' ' . (($r['suffix'] ?? '') ?: ''));
    return upper(trim(($r['last_name'] ?? '') . ', ' . $first . ($mid !== '' ? ' ' . $mid : '')));
}

/** Ordinal suffix for a day number: 1 -> st, 2 -> nd, 25 -> th */
function ordinalSuffix(int $n): string {
    if (in_array($n % 100, [11, 12, 13])) return 'th';
    return ['th','st','nd','rd','th','th','th','th','th','th'][$n % 10];
}

/** Place names derived from settings: ["Mahayahay", "Lingig", "Surigao Del Sur"] */
function certPlace(): array {
    $brgy  = preg_replace('/^barangay\s+/i', '', getSetting('barangay_name', 'Barangay Mahayahay'));
    $muni  = preg_replace('/^(municipality|city|town)\s+of\s+/i', '', getSetting('municipality', 'Municipality of Lingig'));
    $prov  = ucwords(strtolower(getSetting('province', 'Surigao del Sur')));
    return [html_entity_decode($brgy), html_entity_decode($muni), html_entity_decode($prov)];
}

/** Punong Barangay name without the "Hon." prefix, uppercased. */
function certCaptain(): string {
    $name = html_entity_decode(getSetting('captain_name', ''));
    return upper(preg_replace('/^hon\.?\s*/i', '', $name));
}

/** Full address line for the request: "Purok 5 New Paradise" */
function certAddress(array $r): string {
    return trim(($r['purok_name'] ?? '') . ' ' . ($r['sitio'] ?? ''));
}

/** Age in years at the issue date. */
function certAge(?string $dob, ?string $at = null): ?int {
    if (empty($dob)) return null;
    try {
        return (new DateTime($dob))->diff(new DateTime($at ?: 'today'))->y;
    } catch (Exception $e) {
        return null;
    }
}

/** Fetch one request with its purok name, or null. */
function getCertificateRequest(int $id): ?array {
    $stmt = getDB()->prepare(
        "SELECT c.*, p.name AS purok_name, u.name AS processed_by_name
         FROM certificate_requests c
         LEFT JOIN puroks p ON p.id = c.purok_id
         LEFT JOIN users  u ON u.id = c.processed_by
         WHERE c.id = ?"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) return null;
    $row['details'] = json_decode($row['details'] ?? '', true) ?: [];
    return $row;
}
