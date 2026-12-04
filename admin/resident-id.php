<?php
/**
 * DocuNest - Show a resident's uploaded valid ID (staff only)
 *   resident-id.php?id=<resident id>&side=front|back
 * ID files are personal data kept outside the web root (storage/ids/). Only staff who can
 * approve registrations (residents.manage) may open them, and every view is audit-logged.
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/resident-id.php';

requireLogin();
checkSessionTimeout();
requirePermission('residents.manage');

$id   = (int)($_GET['id'] ?? 0);
$side = ($_GET['side'] ?? 'front') === 'back' ? 'back' : 'front';

$st = getDB()->prepare("SELECT id, first_name, last_name, id_file, id_file_back FROM residents WHERE id = ?");
$st->execute([$id]);
$r = $st->fetch();
$path = $r ? residentIdPath($side === 'back' ? $r['id_file_back'] : $r['id_file']) : null;
if (!$path) {
    http_response_code(404);
    exit('ID file not found. It may not have been uploaded, or it is kept on the barangay hall server.');
}

logAudit('VIEW', 'Residents', "Viewed the {$side} of the valid ID of resident #{$r['id']} ({$r['first_name']} {$r['last_name']})", (int)$r['id']);

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
while (ob_get_level()) ob_end_clean();
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="valid-id-' . $r['id'] . '-' . $side . '.' . pathinfo($path, PATHINFO_EXTENSION) . '"');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
readfile($path);
