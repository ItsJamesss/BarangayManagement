<?php
/**
 * DocuNest - Resident's own QR Citizen Pass, printable at ID-card size.
 * Opened from "Print pass" on the resident dashboard.
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/resident-auth.php';
require_once __DIR__ . '/../includes/citizen-pass.php';

requireResident();
$account = currentResidentAccount();
if (!$account) {
    setFlash('warning', 'Your account is not active. Please contact the barangay hall.');
    redirect(BASE_URL . 'login.php');
}

// Same rules as the staff print page: active residents only
$st = getDB()->prepare(
    "SELECT r.*, p.name AS purok_name, h.household_no
     FROM residents r
     LEFT JOIN puroks p ON p.id = r.purok_id
     LEFT JOIN households h ON h.status = 'active'
          AND (h.head_resident_id = r.id OR h.id IN (SELECT household_id FROM household_members WHERE resident_id = r.id))
     WHERE r.id = ? AND r.status = 'active'
     ORDER BY h.id LIMIT 1"
);
// ?for=<resident id>: a family member this account manages (see includes/family.php)
$targetId = (int)$account['resident_id'];
if (isset($_GET['for'])) {
    require_once __DIR__ . '/../includes/family.php';
    require_once __DIR__ . '/../includes/audit.php';
    $member = familyManagedMember((int)$account['resident_id'], (int)$_GET['for']);
    if (!$member) {
        setFlash('error', 'You can only print passes for family members you manage.');
        redirect(BASE_URL . 'resident/family.php');
    }
    $targetId = (int)$member['id'];
    $_GET['print_mode'] = $_GET['print_mode'] ?? 'direct';
    logAudit('PRINT', 'Family', "Printed Citizen Pass of family member {$member['resident_no']}", $targetId);
}
$st->execute([$targetId]);
$resident = $st->fetch();
if (!$resident) {
    setFlash('warning', 'Your Citizen Pass is available once your resident record is approved.');
    redirect(BASE_URL . 'resident/dashboard.php');
}

// Normal direct browser navigation redirects to the resident dashboard modal
if (!isset($_GET['print_mode'])) {
    redirect(BASE_URL . 'resident/dashboard.php?open_pass=1#pass');
}

try {
    $passHtml = citizenPassHtml($resident);
} catch (Throwable $e) {
    error_log('Citizen pass error: ' . $e->getMessage());
    setFlash('warning', 'Your Citizen Pass cannot be printed right now. Please try again later or ask at the barangay hall.');
    redirect(BASE_URL . 'resident/dashboard.php');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>My Citizen Pass</title>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/fontawesome/css/all.min.css">
<link rel="stylesheet" href="<?= asset('assets/css/citizen-pass.css') ?>">
<style>
  @page { size: letter; margin: 0.5in; }
  * { box-sizing: border-box; }
  body { margin: 0; padding: 0.5in; background: #fff; font-family: Arial, Helvetica, sans-serif; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .toolbar, .hint { display: none !important; }
  .holder { width: 3.375in; max-width: none; margin: 0; }
  .cp-card { box-shadow: none; }
  @media print {
    body { padding: 0; }
    .toolbar, .hint { display: none !important; }
    .holder { width: 3.375in; max-width: none; margin: 0; }
    .cp-card { box-shadow: none; }
  }
</style>
</head>
<body>
<div class="holder"><?= $passHtml ?></div>
<p class="hint">Prints at ID-card size (3.375 &times; 2.125 in). Cut along the card edge.</p>

<script src="<?= BASE_URL ?>assets/vendor/qrcode/qrcode.min.js"></script>
<?= citizenPassScript() ?>
<?php if (isset($_GET['for'])): /* opened in its own tab from My Family */ ?>
<script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script>
<?php endif; ?>
</body>
</html>
