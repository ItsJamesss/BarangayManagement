<?php
/**
 * DocuNest - QR Citizen Pass (printable, ID-card size)
 *   ?id=12        one resident
 *   ?purok=3      all active residents of a purok (8 cards per Letter page)
 * The QR carries a signed token used for check-ins at assemblies, aid
 * distribution and health visits, and verifiable at verify.php.
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/citizen-pass.php';

requireLogin();
checkSessionTimeout();
requirePermission('passes.print');

$db  = getDB();
$sql = "SELECT r.*, p.name AS purok_name, h.household_no
        FROM residents r
        LEFT JOIN puroks p ON p.id = r.purok_id
        LEFT JOIN household_members hm ON hm.resident_id = r.id
        LEFT JOIN households h ON h.id = hm.household_id AND h.status = 'active'
        WHERE r.status = 'active' ";
if (!empty($_GET['id'])) {
    $st = $db->prepare($sql . "AND r.id = ? GROUP BY r.id");
    $st->execute([(int)$_GET['id']]);
} elseif (!empty($_GET['purok'])) {
    $st = $db->prepare($sql . "AND r.purok_id = ? GROUP BY r.id ORDER BY r.last_name, r.first_name");
    $st->execute([(int)$_GET['purok']]);
} else {
    $st = null;
}
$rows   = $st ? $st->fetchAll() : [];
$puroks = $db->query("SELECT id, name FROM puroks ORDER BY id")->fetchAll();

if ($rows) {
    logAudit('PRINT', 'QR Passes', 'Generated QR citizen pass for ' . (count($rows) === 1
        ? "{$rows[0]['first_name']} {$rows[0]['last_name']} ({$rows[0]['resident_no']})"
        : count($rows) . ' residents of purok #' . (int)$_GET['purok']));
}

$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>QR Citizen Pass</title>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/fontawesome/css/all.min.css">
<link rel="stylesheet" href="<?= asset('assets/css/citizen-pass.css') ?>">
<style>
  @page { size: letter; margin: 0.5in; }
  * { box-sizing: border-box; }
  body { margin: 0; background: #F3F6FB; font-family: Arial, Helvetica, sans-serif; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .toolbar { position: sticky; top: 0; z-index: 5; display: flex; gap: 10px; align-items: center; flex-wrap: wrap; padding: 10px 20px; background: #1E3A8A; color: #E6ECFA; font: 14px 'Segoe UI', system-ui, sans-serif; }
  .toolbar a, .toolbar button, .toolbar select { font: 500 13px 'Segoe UI', system-ui, sans-serif; border-radius: 6px; padding: 7px 12px; border: 1px solid rgba(255,255,255,.28); background: transparent; color: #E6ECFA; text-decoration: none; cursor: pointer; }
  .toolbar select option { color: #000; }
  .toolbar .primary { background: #F97316; border-color: #F97316; color: #1E293B; font-weight: 600; }
  .toolbar .grow { flex: 1; }
  .sheet { width: 7.5in; margin: 24px auto; display: grid; grid-template-columns: repeat(2, 3.375in); gap: 0.25in 0.5in; justify-content: center; }
  .empty { width: 7.5in; margin: 60px auto; text-align: center; color: #475569; font: 15px 'Segoe UI', sans-serif; }

  @media print {
    body { background: #fff; }
    .toolbar { display: none; }
    .sheet { margin: 0 auto; }
    .cp-card { box-shadow: none; }
  }
</style>
</head>
<body>
<div class="toolbar">
  <a href="<?= BASE_URL ?>admin/residents.php"><i class="fas fa-arrow-left"></i> Residents</a>
  <strong>QR Citizen Pass</strong>
  <form method="GET" style="display:flex;gap:6px;">
    <select name="purok" onchange="this.form.submit()">
      <option value="">Print a whole purok…</option>
      <?php foreach ($puroks as $p): ?><option value="<?= $p['id'] ?>" <?= (int)($_GET['purok'] ?? 0) === (int)$p['id'] ? 'selected' : '' ?>><?= $e($p['name']) ?></option><?php endforeach; ?>
    </select>
  </form>
  <span class="grow"></span>
  <span style="font-size:12px;color:#BFCBEA;"><?= count($rows) ?> pass<?= count($rows) === 1 ? '' : 'es' ?> &middot; cut along the card edges</span>
  <button class="primary" onclick="window.print()" <?= $rows ? '' : 'disabled' ?>><i class="fas fa-print"></i> Print</button>
</div>

<?php if (!$rows): ?>
  <div class="empty">Choose a purok above, or open a resident's profile and click "Print QR Citizen Pass".<br>Only active residents get a pass.</div>
<?php else: ?>
<div class="sheet">
  <?php foreach ($rows as $r) echo citizenPassHtml($r); ?>
</div>
<?php endif; ?>

<script src="<?= BASE_URL ?>assets/vendor/qrcode/qrcode.min.js"></script>
<?= citizenPassScript() ?>
</body>
</html>
