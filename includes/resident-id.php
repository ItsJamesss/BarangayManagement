<?php
/**
 * DocuNest - Proof of identity for resident registration
 *
 * Applicants upload a photo or scan of a valid ID. Files are personal data (RA 10173), so they
 * are kept in storage/ids/ (blocked from the web by storage/.htaccess), never in assets/uploads,
 * get random names, and are shown only to signed-in staff through admin/resident-id.php,
 * which checks permission and records every view in the audit log.
 */
require_once __DIR__ . '/functions.php';

const RESIDENT_ID_MAX_BYTES = 5 * 1024 * 1024;   // 5 MB per file
const RESIDENT_ID_TYPES = [                      // accepted valid IDs (Philippines)
    'PhilSys National ID (PhilID / ePhilID)',
    'Passport',
    "Driver's License",
    'UMID',
    'SSS ID',
    'GSIS eCard',
    'PRC ID',
    'Postal ID',
    "Voter's ID / Voter's Certification",
    'PhilHealth ID',
    'TIN ID',
    'Senior Citizen ID',
    'PWD ID',
    'Solo Parent ID',
    '4Ps / DSWD ID',
    'School ID (students)',
    'PSA Birth Certificate (for minors)',
    'Other government-issued ID',
];
const RESIDENT_ID_MIME = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

function residentIdDir(): string {
    $d = __DIR__ . '/../storage/ids/';
    if (!is_dir($d)) mkdir($d, 0700, true);
    return $d;
}

/** Absolute path of a stored ID file, or null if the name is not one we generated. */
function residentIdPath(?string $name): ?string {
    if (!$name || !preg_match('/^id-[a-f0-9]{32}\.(jpg|png|webp|pdf)$/', $name)) return null;
    $p = residentIdDir() . $name;
    return is_file($p) ? $p : null;
}

/**
 * Check one uploaded file from $_FILES. Returns [ext, error]: ext on success, else an error message.
 * The type is read from the file's content, not its name, and images must really decode as images.
 */
function residentIdCheck(?array $f, string $label, bool $required): array {
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [null, $required ? "Please upload a photo or scan of the {$label} of your valid ID." : null];
    }
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || $f['size'] > RESIDENT_ID_MAX_BYTES) {
        return [null, "The {$label} of your ID is larger than 5 MB. Please take a smaller photo or scan."];
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        return [null, "The {$label} of your ID could not be uploaded. Please try again."];
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!isset(RESIDENT_ID_MIME[$mime])) {
        return [null, "The {$label} of your ID must be a JPG, PNG or WebP photo, or a PDF scan."];
    }
    if ($mime !== 'application/pdf' && @getimagesize($f['tmp_name']) === false) {
        return [null, "The {$label} of your ID is not a readable image. Please take the photo again."];
    }
    return [RESIDENT_ID_MIME[$mime], null];
}

/** Move a checked upload (or write decoded bytes) into private storage; returns the new file name. */
function residentIdStore(string $ext, ?string $tmpPath = null, ?string $bytes = null): string {
    $name = 'id-' . bin2hex(random_bytes(16)) . '.' . $ext;
    $dest = residentIdDir() . $name;
    $ok = $tmpPath !== null ? move_uploaded_file($tmpPath, $dest) : (file_put_contents($dest, $bytes) !== false);
    if (!$ok) throw new RuntimeException('Could not save the ID file.');
    @chmod($dest, 0600);
    return $name;
}

/** Delete stored ID files (used when a registration fails part-way). */
function residentIdDiscard(?string ...$names): void {
    foreach ($names as $n) { $p = residentIdPath($n); if ($p) @unlink($p); }
}

/**
 * Pack an upload into the cloud inbox payload (the cloud copy has no access to the hall's
 * storage, so the file travels inside the queued registration and is written out on pull).
 */
function residentIdPack(array $f, string $ext): array {
    return ['ext' => $ext, 'b64' => base64_encode(file_get_contents($f['tmp_name']))];
}

/** Unpack a file carried in a cloud payload, re-checking its real type before storing it. */
function residentIdUnpack(?array $packed): ?string {
    if (!$packed || empty($packed['b64'])) return null;
    $bytes = base64_decode($packed['b64'], true);
    if ($bytes === false || strlen($bytes) > RESIDENT_ID_MAX_BYTES) return null;
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    if (!isset(RESIDENT_ID_MIME[$mime])) return null;
    if ($mime !== 'application/pdf' && @getimagesizefromstring($bytes) === false) return null;
    return residentIdStore(RESIDENT_ID_MIME[$mime], null, $bytes);
}
