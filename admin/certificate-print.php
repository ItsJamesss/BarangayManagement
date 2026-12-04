<?php
/**
 * DocuNest - Printable Certificate
 * Renders a paid certificate request on a Letter-size page that follows the
 * barangay's official formats. Printing is only allowed after payment.
 *   ?id=123            certificate
 *   ?id=123&page=form  (First Time Jobseeker) application form
 *   ?id=123&page=oath  (First Time Jobseeker) oath of undertaking
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/certificates.php';
require_once __DIR__ . '/../includes/qr.php';

requireLogin();
checkSessionTimeout();
ensureCertificateSchema();

$id   = (int)($_GET['id'] ?? 0);
$page = in_array($_GET['page'] ?? '', ['form', 'oath'], true) ? $_GET['page'] : 'cert';
$req  = getCertificateRequest($id);

if (!$req) {
    setFlash('error', 'Request not found.');
    redirect(BASE_URL . 'admin/certificates.php');
}
if (!in_array($req['status'], ['paid', 'released'], true)) {
    setFlash('error', 'This certificate can only be printed after the request is approved and paid.');
    redirect(BASE_URL . 'admin/certificates.php?action=view&id=' . $id);
}
if ($page !== 'cert' && $req['cert_type'] !== 'ftj') $page = 'cert';

// Fix the issue date on first print so reprints show the same date
$db = getDB();
if (empty($req['issue_date'])) {
    $req['issue_date'] = date('Y-m-d');
    $db->prepare("UPDATE certificate_requests SET issue_date=? WHERE id=?")->execute([$req['issue_date'], $id]);
}
$db->prepare("UPDATE certificate_requests SET printed_at=NOW() WHERE id=?")->execute([$id]);
logAudit('PRINT', 'Certificates', "Printed {$req['reference_no']}" . ['cert' => '', 'form' => ' (application form)', 'oath' => ' (oath of undertaking)'][$page], $id);

/* ── Values used by the templates ───────────────────────── */
$e   = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$t   = certificateType($req['cert_type']);
$d   = $req['details'];
[$brgy, $muni, $prov] = certPlace();
$place    = "{$brgy}, {$muni}, {$prov}";                 // Mahayahay, Lingig, Surigao Del Sur
$addr     = certAddress($req);                           // Purok 5 New Paradise
$captain  = certCaptain();
$officer  = upper(getSetting('officer_of_day_name', 'ROEL M. CAMINO'));
$officerT = getSetting('officer_of_day_title', 'Barangay Kagawad/Officer of the Day');
$witness  = upper(getSetting('ftj_witness_name', 'MARVIN A. MAGALONA'));
$witnessT = getSetting('ftj_witness_title', 'Barangay Kagawad');

$issue    = new DateTime($req['issue_date']);
$day      = (int)$issue->format('j');
$sfx      = ordinalSuffix($day);
$monthYr  = upper($issue->format('F Y'));                // SEPTEMBER 2026
$age      = certAge($req['date_of_birth'], $req['issue_date']);
$sexLower = strtolower((string)$req['sex']);
$ageWords = ($age === null || $age >= 18) ? 'of legal age' : "{$age} years of age";

// Header text and logos
$hdrLines = [
    'REPUBLIC OF THE PHILIPPINES',
    'PROVINCE OF ' . upper(html_entity_decode(getSetting('province', 'Surigao del Sur'))),
    upper(html_entity_decode(getSetting('municipality', 'Municipality of Lingig'))),
];
$hdrBrgy = upper(html_entity_decode(getSetting('barangay_name', 'Barangay Mahayahay')));
$logoUrl = function (string $key): ?string {
    $f = getSetting($key);
    return ($f !== '' && file_exists(UPLOAD_PATH . 'logos/' . $f)) ? UPLOAD_URL . 'logos/' . rawurlencode($f) : null;
};
$logoMuni = $logoUrl('municipality_logo');
$logoBrgy = $logoUrl('barangay_logo');
$logoNat  = $logoUrl('national_logo');

/** Letterhead. $style: 'left' (text left-aligned), 'center', or 'three' (with national logo). */
function letterhead(string $style): void {
    global $hdrLines, $hdrBrgy, $logoMuni, $logoBrgy, $logoNat, $e;
    if ($style === 'three' && !$logoNat) $style = 'three-no-nat';
    $cls = ['center' => 'lh lh-center', 'three' => 'lh lh-three', 'three-no-nat' => 'lh lh-three no-nat'][$style] ?? 'lh';
    echo '<div class="' . $cls . '">';
    if ($style === 'three') {
        echo '<div class="lh-logo lh-nat">' . ($logoNat ? '<img src="' . $e($logoNat) . '" alt="">' : '') . '</div>';
    }
    echo '<div class="lh-logo">' . ($logoMuni ? '<img src="' . $e($logoMuni) . '" alt="">' : '') . '</div>';
    echo '<div class="lh-text">';
    foreach ($hdrLines as $l) echo '<div>' . $e($l) . '</div>';
    echo '<div class="b">' . $e($hdrBrgy) . '</div></div>';
    echo '<div class="lh-logo">' . ($logoBrgy ? '<img src="' . $e($logoBrgy) . '" alt="">' : '') . '</div>';
    echo '</div>';
}

/** "25<sup>th</sup>" with configurable case */
$ord = fn(bool $caps = false) => $day . '<sup>' . ($caps ? strtoupper($sfx) : $sfx) . '</sup>';

// Signed QR seal (anti-forgery): anyone can scan it to verify the certificate
$qrUrl = qrVerifyUrl(certificateToken($req));
$qrFp  = qrKeyFingerprint();
function qrSeal(): void {
    global $page, $qrUrl, $qrFp, $req, $e;
    if ($page !== 'cert') return;
    echo '<div class="qr-seal"><div class="qr-code" data-text="' . $e($qrUrl) . '"></div>'
       . '<div class="qr-cap"><b>Scan to verify</b><br>Ref. ' . $e($req['reference_no']) . '<br>Key ' . $e($qrFp) . '</div></div>';
}

$docTitle = ['form' => 'FTJ Application Form', 'oath' => 'FTJ Oath of Undertaking'][$page] ?? ($t['name'] ?? 'Certificate');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($docTitle) ?> — <?= $e($req['reference_no']) ?></title>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/fontawesome/css/all.min.css">
<style>
  @page { size: letter; margin: 0; }
  * { box-sizing: border-box; }
  html, body { margin: 0; padding: 0; }
  body {
    background: #F3F6FB;
    font-family: Arial, Helvetica, sans-serif;
    color: #000;
    -webkit-print-color-adjust: exact; print-color-adjust: exact;
  }

  /* ── Screen toolbar ── */
  .toolbar {
    position: sticky; top: 0; z-index: 10;
    display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
    padding: 10px 20px;
    background: #1E3A8A; color: #E6ECFA;
    font: 14px/1.4 'Segoe UI', system-ui, sans-serif;
  }
  .toolbar .grow { flex: 1; }
  .toolbar .ref { font-family: Consolas, monospace; color: #FDBA74; }
  .toolbar a, .toolbar button {
    display: inline-flex; align-items: center; gap: 6px;
    font: 500 13px 'Segoe UI', system-ui, sans-serif;
    border-radius: 6px; padding: 7px 14px; cursor: pointer; text-decoration: none;
    border: 1px solid rgba(255,255,255,.28); background: transparent; color: #E6ECFA;
  }
  .toolbar a:hover { background: rgba(255,255,255,.08); }
  .toolbar a.on { background: rgba(255,255,255,.12); border-color: rgba(255,255,255,.35); color: #fff; }
  .toolbar .btn-print { background: #F97316; border-color: #F97316; color: #1E293B; font-weight: 600; }
  .toolbar .btn-print:hover { background: #FB923C; }
  .hint { font-size: 12px; color: #BFCBEA; }

  /* ── Letter page ── */
  .sheet {
    width: 8.5in; height: 11in;
    margin: 24px auto;
    padding: 1in 1in 0.8in;
    background: #fff;
    box-shadow: 0 4px 24px rgba(0,0,0,.15);
    position: relative;
    overflow: hidden;
    font-size: 12pt;
  }
  .verdana { font-family: Verdana, Geneva, sans-serif; }
  .arial   { font-family: Arial, Helvetica, sans-serif; }

  /* Letterhead */
  .lh { display: flex; align-items: center; justify-content: center; gap: 0.18in; position: relative; z-index: 1; }
  .lh-logo { width: 1.15in; height: 1.15in; flex-shrink: 0; display: flex; align-items: center; justify-content: center; }
  .lh-logo img { max-width: 100%; max-height: 100%; object-fit: contain; }
  .lh-text { font-family: Arial, Helvetica, sans-serif; font-size: 12.5pt; line-height: 1.2; text-align: left; margin: 0 0.12in; white-space: nowrap; }
  .lh-text .b { font-weight: bold; }
  .lh-center .lh-text { text-align: center; }
  .lh-three { justify-content: space-between; gap: 0.1in; }
  .lh-three .lh-logo { width: 1.05in; height: 1.05in; }
  .lh-three .lh-text { margin: 0; font-size: 12pt; }
  .lh-three.no-nat { justify-content: center; gap: 0.18in; }

  .office { font-family: Verdana, Geneva, sans-serif; font-weight: bold; font-size: 12.5pt; text-align: center; letter-spacing: .01em; }
  .title  { text-align: center; font-weight: bold; }

  p { margin: 0 0 12pt; text-align: justify; }
  .ind { text-indent: 0.6in; }
  sup { font-size: 65%; line-height: 0; vertical-align: super; }
  .u { text-decoration: underline; }

  .sig { text-align: right; line-height: 1.25; }
  .sig .n { font-weight: bold; }

  .fields { padding-left: 0.6in; }
  .fields div { margin-bottom: 6pt; }

  /* Watermark */
  .watermark {
    position: absolute; left: 50%; top: 5.9in; transform: translate(-50%, -50%);
    width: 5.4in; height: 5.4in; opacity: .13; z-index: 0; pointer-events: none;
  }
  .watermark img { width: 100%; height: 100%; object-fit: contain; }
  .body { position: relative; z-index: 1; }

  /* FTJ application form */
  .ln { display: inline-block; border-bottom: 1px solid #000; min-height: 1.15em; padding: 0 4px; vertical-align: bottom; font-weight: bold; }
  .form-row { display: flex; align-items: flex-end; gap: 8px; margin-bottom: 10pt; font-size: 13pt; }
  .form-row .ln { flex: 1; }
  .box { display: inline-flex; align-items: center; justify-content: center; width: 0.55in; height: 0.4in; border: 2px solid #3b4a6b; background: #eef0f3; font-size: 20pt; font-weight: bold; vertical-align: middle; }

  /* QR seal: bottom-left, away from the signatures */
  .qr-seal { position: absolute; left: 0.75in; bottom: 0.45in; display: flex; align-items: flex-end; gap: 8px; z-index: 2; }
  .qr-code { width: 0.95in; height: 0.95in; }
  .qr-code img, .qr-code canvas { width: 100% !important; height: 100% !important; image-rendering: pixelated; }
  .qr-cap { font: 7pt/1.3 Arial, sans-serif; color: #333; }

  @media print {
    body { background: #fff; }
    .toolbar { display: none !important; }
    .sheet { margin: 0; box-shadow: none; }
  }
</style>
</head>
<body>

<div class="toolbar">
  <a href="<?= BASE_URL ?>admin/certificates.php?action=view&id=<?= $req['id'] ?>"><i class="fas fa-arrow-left"></i>Back</a>
  <strong><?= $e($t['name'] ?? '') ?></strong>
  <span class="ref"><?= $e($req['reference_no']) ?></span>
  <?php if ($req['cert_type'] === 'ftj'): ?>
    <a href="?id=<?= $req['id'] ?>" class="<?= $page === 'cert' ? 'on' : '' ?>">Certification</a>
    <a href="?id=<?= $req['id'] ?>&page=form" class="<?= $page === 'form' ? 'on' : '' ?>">Application form</a>
    <a href="?id=<?= $req['id'] ?>&page=oath" class="<?= $page === 'oath' ? 'on' : '' ?>">Oath of undertaking</a>
  <?php endif; ?>
  <span class="grow"></span>
  <span class="hint">Paper: Letter &middot; Margins: None &middot; turn off headers/footers</span>
  <button class="btn-print" onclick="window.print()"><i class="fas fa-print"></i>Print</button>
</div>

<?php /* ════════════════════════════════════════════════════ */ ?>
<?php if ($page === 'form'): /* ── FTJ Personal Information Sheet ── */ ?>
<div class="sheet arial">
  <?php qrSeal(); ?>
  <?php letterhead('three'); ?>
  <div style="text-align:center;font-weight:bold;font-size:13.5pt;line-height:1.8;margin-top:4pt;">
    First Time Jobseekers<br>Personal Information Sheet Form
  </div>
  <div style="text-align:center;margin:18pt 0 26pt;">
    <div style="font-weight:bold;font-size:13.5pt;">APPLICATION FOR BARANGAY CERTIFICATION</div>
    <div style="font-size:12pt;margin-top:6pt;">(RA 11261, JMC No. 001, Series of 2019 &amp; DILG MC No. 2020)</div>
  </div>
  <div style="padding:0 0.3in;">
    <div class="form-row">Name: <span class="ln"><?= $e(certNameFirst($req)) ?></span></div>
    <div class="form-row">Birthdate: <span class="ln"><?= $req['date_of_birth'] ? $e(upper(formatDate($req['date_of_birth'], 'F j, Y'))) : '' ?></span>
      &nbsp; Age: <span class="ln" style="flex:0 0 1.4in;"><?= $age !== null ? $e($age) : '' ?></span></div>
    <div class="form-row">Complete Address: <span class="ln"><?= $e(upper($addr)) ?>,</span></div>
    <div class="form-row" style="padding-left:1.83in;"><span class="ln"><?= $e(upper($place)) ?></span></div>
    <div class="form-row" style="margin-bottom:26pt;">Year/Months of the residency in the given address: <span class="ln"><?= (int)($d['residency_length'] ?? 0) ?> <?= $e(upper($d['residency_unit'] ?? 'years')) ?></span></div>
    <div class="form-row">Contact Number: <span class="ln" style="flex:0 0 3in;"><?= $e($req['contact_number']) ?></span></div>
    <div class="form-row">Sex/ Gender: <span class="ln"><?= $e(upper($req['sex'])) ?></span> Civil Status: <span class="ln" style="flex:0 0 1.35in;"><?= $e(upper($req['civil_status'])) ?></span></div>
    <div class="form-row">Education Attainment: <span class="ln"><?= $e(upper($d['education'] ?? '')) ?></span></div>
    <div class="form-row">Course: <span class="ln"><?= $e(upper($d['course'] ?? '')) ?></span></div>
  </div>
  <p style="margin-top:20pt;line-height:1.65;font-size:13pt;">Question: Are you a beneficiary of a JobStart Program under R.A. No. 10869, otherwise known as &ldquo;An Act Institutionalizing the Nationwide Implementation of the JobStart Philippines Program and Providing Fund Therefor&rdquo;?</p>
  <div style="padding-left:0.6in;font-size:13pt;">(Please check appropriate box)</div>
  <div style="display:flex;gap:0.7in;justify-content:flex-end;margin:6pt 1.1in 0 0;font-size:13pt;align-items:center;">
    <span><span class="box"><?= ($d['jobstart'] ?? 'no') === 'yes' ? '&#10003;' : '' ?></span> &nbsp;YES</span>
    <span><span class="box"><?= ($d['jobstart'] ?? 'no') === 'no' ? '&#10003;' : '' ?></span> &nbsp;NO</span>
  </div>
  <div style="display:flex;justify-content:flex-end;margin:0.85in 0.55in 0 0;font-size:13pt;text-align:center;">
    <div style="border-top:1px solid #000;width:2.3in;padding-top:6pt;">Signature of Applicant</div>
  </div>
</div>

<?php elseif ($page === 'oath'): /* ── FTJ Oath of Undertaking ── */
  $len  = (int)($d['residency_length'] ?? 0);
  $unit = ($d['residency_unit'] ?? 'years') === 'months' ? 'months' : 'years';
?>
<div class="sheet arial" style="padding-top:1.05in;">
  <div class="title u" style="font-size:13.5pt;margin-bottom:0.22in;">OATH OF UNDERTAKING</div>
  <div style="font-size:13pt;line-height:1.55;">
    <p style="margin-bottom:4pt;">I, <b class="u"><?= $e(certNameFirst($req)) ?></b>, <b class="u"><?= $age !== null ? $e($age) : '____' ?></b> years of age, resident of <?= $e($addr) ?> <?= $e($place) ?>, for <b class="u"><?= $len ?></b> (<?= $unit ?>), availing the benefits of <b>Republic Act 11261</b>,otherwise known as the <b>First Time Jobseekers Act of 2019,</b> do hereby declare, agree and undertake to abide and be bound by the following;</p>
    <ol style="margin:0 0 4pt;padding-left:0.6in;font-size:12pt;line-height:1.45;text-align:justify;">
      <li>That this is the first time that I will actively look for a job, and therefore requesting that a Barangay Certification be issued in my favor to avail the benefits of the law;</li>
      <li>That I am aware that the benefit and privilege/s under the said law shall be valid only for one (1) year from the date that the Barangay Certification is issued;</li>
      <li>That I can avail the benefits of the law only once;</li>
      <li>That I understand that my personal information shall be included in the Roster/List of First Time Jobseekers and will not be used for any unlawful purpose;</li>
      <li>That I will inform and/or report to the Barangay personally, through text or other means, or through my family/relatives once I get employed; and</li>
      <li>That I am not a beneficiary of the JobStart Program under R.A. 10869 and other laws that give similar exemptions for the documents or transactions exempted under R.A. No. 11261</li>
      <li>That is issued the requested Certification, I will not use the same in any fraud, neither falsify nor help and/or assist in the fabrication of the said certification.</li>
      <li>That this undertaking is made solely for the purpose of obtaining a Barangay Certification consistent with the objective of R.A. No. 11261 and not for any other purpose.</li>
      <li>That I consent to the use of my personal information pursuant to the Data Privacy Act and other applicable laws, rules, and regulations.</li>
    </ol>
    <p style="padding-left:0.3in;">Signed this <b><?= $ord(true) ?></b> day of <b><?= $e(upper($issue->format('F, Y'))) ?></b> at the Office of the Punong Barangay of <?= $e($place) ?>.</p>
  </div>
  <div style="text-align:center;font-size:13pt;margin-top:0.3in;">
    <div style="display:inline-block;border-top:1px solid #000;width:3in;padding-top:6pt;">First Time Jobseeker</div>
  </div>
  <div style="margin:0.25in 0 0 2.75in;font-size:13pt;">Witness by:</div>
  <div style="text-align:center;font-size:13pt;line-height:1.7;margin-top:2pt;">
    <div class="n" style="font-weight:bold;"><?= $e($witness) ?></div><div><?= $e($witnessT) ?></div>
  </div>
</div>

<?php elseif ($req['cert_type'] === 'cohabitation'): /* ── Certificate of Co-Habitation ── */
  $partner = certNameFirst(['first_name' => $d['partner_first'] ?? '', 'middle_name' => $d['partner_middle'] ?? '', 'last_name' => $d['partner_last'] ?? '']);
?>
<div class="sheet verdana">
  <?php qrSeal(); ?>
  <?php letterhead('left'); ?>
  <div class="office" style="margin-top:0.6in;">OFFICE OF THE PUNONG BARANGAY</div>
  <div class="title" style="font-size:17pt;margin:0.5in 0 0.65in;">CERTIFICATE OF CO-HABITATION</div>
  <div style="line-height:1.2;">
    <p style="margin-bottom:18pt;">TO WHOM IT MAY CONCERN:</p>
    <p class="ind" style="margin-bottom:18pt;"><b>THIS IS TO CERTIFY THAT <?= $e(certNameFirst($req)) ?></b> and <b><?= $e($partner) ?></b> live in, both residents of <?= $e($addr) ?>, <?= $e($place) ?>.</p>
    <p class="ind" style="margin-bottom:18pt;"><b>CERTIFIES FURTHER</b>, that the said person was live-in partner since <?= (int)($d['since_year'] ?? 0) ?>, up to the present year.</p>
    <p class="ind" style="margin-bottom:18pt;"><b>THIS CERTIFICATION</b> is being issued upon the request of the above party for any legal purposes may serve him/her best.</p>
    <p class="ind">Given this <b><?= $ord() ?></b> day of <b><?= $e($monthYr) ?></b>, at the Office of the Punong Barangay, <?= $e($place) ?>.</p>
  </div>
  <div class="sig" style="margin-top:0.85in;"><div class="n"><?= $e($captain) ?></div><div>Punong Barangay</div></div>
  <div class="sig" style="margin-top:1.05in;"><div class="n"><?= $e($officer) ?></div><div><?= $e($officerT) ?></div></div>
</div>

<?php elseif ($req['cert_type'] === 'residency'): /* ── Barangay Certification of Residency ── */
  $nameL = certNameLast($req);
?>
<div class="sheet verdana" style="padding-top:0.8in;">
  <?php qrSeal(); ?>
  <?php letterhead('left'); ?>
  <div class="office" style="margin-top:0.2in;">OFFICE OF THE PUNONG BARANGAY</div>
  <div class="title" style="font-size:13pt;font-style:italic;margin:0.1in 0 0.3in;">BARANGAY CERTIFICATION OF RESIDENCY</div>
  <div style="line-height:1.38;">
    <p style="margin-bottom:6pt;">TO WHOM IT MAY CONCERN:</p>
    <p class="ind" style="margin-bottom:8pt;"><b>THIS IS TO CERTIFY</b> that <b><?= $e($nameL) ?></b> of <?= $age !== null ? $e($age) : '___' ?> years of age, Filipino and bona fide resident of <?= $e($addr) ?>, <?= $e("{$brgy},{$muni} {$prov}") ?> <span class="arial" style="font-size:11.5pt;">has a good moral character and unquestionable reputation in the community and no administrative case according to our barangay records. He/She is also known to be a law-abiding citizen and not a member of any subversive organization.</span></p>
    <div class="fields">
      <div>Full Name: <b><?= $e($nameL) ?></b></div>
      <div>Date of Birth: <b><?= $req['date_of_birth'] ? $e(upper(formatDate($req['date_of_birth'], 'F j, Y'))) : '' ?></b></div>
      <div>Sex: <b><?= $e(upper($req['sex'])) ?></b></div>
      <div>Place of Birth: <b><?= $e(upper($d['place_of_birth'] ?? '')) ?></b></div>
      <div>Father Name: <b><?= $e(upper($d['father_name'] ?? '')) ?></b></div>
      <div>Mother Name: <b><?= $e(upper($d['mother_name'] ?? '')) ?></b></div>
    </div>
    <?php if (!empty($d['is_indigent'])): ?>
    <p class="ind" style="margin-bottom:8pt;"><b>THIS CERTIFIES FURTHER</b> that the above person is belongs to the <b>INDIGENT FAMILIES</b> in this barangay.</p>
    <?php endif; ?>
    <p class="ind" style="line-height:1.6;margin-bottom:8pt;"><b>THIS CERTIFICATION</b> is issued to assist <b><?= $e($nameL) ?></b> in obtaining <?= $e($req['purpose']) ?>. It is valid for the verification purposes upon the request of the above name for whatever legal purpose it may serve.</p>
    <p class="ind" style="line-height:1.6;">Issued this <b><?= $ord(true) ?></b> day of <b><?= $e($monthYr) ?></b>, at <?= $e(html_entity_decode(getSetting('barangay_name', 'Barangay Mahayahay'))) ?>, <?= $e("{$muni}, {$prov}") ?>, Philippines.</p>
  </div>
  <div class="sig" style="margin-top:0.12in;"><div class="n"><?= $e($captain) ?></div><div>Punong Barangay</div></div>
  <div class="sig" style="margin-top:0.45in;font-size:13pt;"><div class="n"><?= $e($officer) ?></div><div><?= $e($officerT) ?></div></div>
</div>

<?php elseif ($req['cert_type'] === 'indigency'): /* ── Certificate of Indigency ── */ ?>
<div class="sheet arial">
  <?php qrSeal(); ?>
  <?php letterhead('center'); ?>
  <div class="office" style="margin-top:0.55in;">OFFICE OF THE PUNONG BARANGAY</div>
  <div class="title" style="font-size:16.5pt;font-style:italic;margin:0.5in 0 0.65in;">CERTIFICATE OF INDIGENCY</div>
  <div style="line-height:1.2;">
    <p style="margin-bottom:22pt;">TO WHOM IT MAY CONCERN<b>:</b></p>
    <p class="ind" style="margin-bottom:22pt;"><b>THIS IS TO CERTIFY</b> that <b><?= $e(certNameLast($req, false)) ?></b> <?= $e($ageWords) ?>, <?= $e($sexLower ?: 'male/ female') ?>, Filipino, is a bonafide resident of <?= $e($addr) ?>, <?= $e($place) ?>, Philippines.</p>
    <p class="ind" style="margin-bottom:22pt;"><b>THIS CERTIFIES FURTHER</b> that above person is belongs to the indigent families in this barangay.</p>
    <p class="ind" style="margin-bottom:22pt;"><b>THIS CERTIFICATION</b> is being issued upon the request of the above person to avail <?= $e($req['purpose']) ?> or for whatever legal purpose may serve him / her best.</p>
    <p class="ind"><b>Issued</b> this <b><?= $ord(true) ?> DAY</b> of <b><?= $e($monthYr) ?></b>, at the office of the Punong Barangay, <?= $e($place) ?>. Philippines.</p>
  </div>
  <div class="sig" style="margin-top:0.9in;"><div class="n u"><?= $e($captain) ?></div><div>Punong Barangay</div></div>
  <div class="sig verdana" style="margin-top:0.95in;font-size:13pt;"><div class="n"><?= $e($officer) ?></div><div><?= $e($officerT) ?></div></div>
</div>

<?php elseif ($req['cert_type'] === 'ftj'): /* ── First Time Jobseeker Certification ── */
  $len = (int)($d['residency_length'] ?? 0);
?>
<div class="sheet arial">
  <?php qrSeal(); ?>
  <?php letterhead('three'); ?>
  <div class="title" style="font-size:16.5pt;margin-top:0.4in;">BARANGAY CERTIFICATION</div>
  <div style="text-align:center;font-size:12.5pt;margin:8pt 0 0.5in;">(First Time Jobseekers Assistance Act-RA11261)</div>
  <div style="line-height:1.2;font-size:12.5pt;">
    <p style="margin-bottom:10pt;">This is to certify that Mr/Ms <b class="u"><?= $e(certNameFirst($req)) ?></b>, a resident of <?= $e($addr) ?>, <?= $e($place) ?> for <b class="u"><?= $len ?></b> <?= $e($d['residency_unit'] ?? 'years') ?>, is a qualified availed of <b>RA 11261 or the First Time Jobseeker Act of 2019</b>.</p>
    <p style="margin-bottom:10pt;">I further certify that the holder/bearer was informed of his/her rights, including the duties and responsibilities accorded by RA 11261 through the Oath of Undertaking he/she has signed and executed in the presence of our Barangay Official.</p>
    <p style="margin-bottom:10pt;">Signed this <b><?= $ord() ?></b> day of <b><?= $e(upper($issue->format('F, Y'))) ?></b> at the Office of the Punong Barangay of <?= $e(html_entity_decode(getSetting('barangay_name', 'Barangay Mahayahay'))) ?>, <?= $e("{$muni}, {$prov}") ?>.</p>
    <p>This certification is valid only for one (1) year from the issuance.</p>
  </div>
  <div class="sig" style="margin-top:0.8in;font-size:12.5pt;">
    <div class="n"><?= $e($captain) ?></div><div>Punong Barangay</div>
    <div style="display:inline-block;border-bottom:1px solid #000;width:1.65in;height:18pt;"></div>
    <div style="margin-top:8pt;">Date</div>
  </div>
  <div style="margin:1.05in 0 0 4.5in;font-size:12.5pt;">Witness by:</div>
  <div class="sig" style="margin-top:0.35in;font-size:12.5pt;line-height:1.6;">
    <div class="n"><?= $e($witness) ?></div><div><?= $e($witnessT) ?></div>
    <div style="display:inline-block;border-bottom:1px solid #000;width:1.65in;height:14pt;"></div>
  </div>
</div>

<?php else: /* ── clearance: Barangay Residency (good moral / no derogatory record) ── */ ?>
<div class="sheet arial">
  <?php qrSeal(); ?>
  <?php if ($logoBrgy): ?><div class="watermark"><img src="<?= $e($logoBrgy) ?>" alt=""></div><?php endif; ?>
  <?php letterhead('three'); ?>
  <div class="office" style="margin-top:0.2in;">OFFICE OF THE PUNONG BARANGAY</div>
  <div class="title" style="font-size:18.5pt;font-style:italic;margin:0.5in 0 0.65in;">BARANGAY RESIDENCY</div>
  <div class="body" style="line-height:1.25;padding-left:0.2in;">
    <p style="margin-bottom:8pt;padding-left:0.2in;">TO WHOM IT MAY CONCERN:</p>
    <p class="ind" style="text-indent:0.35in;margin-bottom:10pt;"><b>THIS IS TO CERTIFY THAT <?= $e(certNameFirst($req)) ?></b> <?= $e($ageWords) ?>, <?= $e($sexLower ?: 'male/female') ?>, <?= $e(strtolower((string)$req['civil_status']) ?: 'single/married') ?>, Filipino, is a bona fide resident of <?= $e($addr) ?>, <?= $e("{$brgy}, {$muni} {$prov}") ?>.</p>
    <p class="ind" style="text-indent:0.35in;margin-bottom:10pt;line-height:1.4;"><b>CERTIFIES FURTHER</b> that base on the record file in this office the above-mentioned persons have <b>No Derogatory Record File</b> in this office until this date, and with <b>Good Moral Character</b>.</p>
    <p class="ind" style="text-indent:0.35in;margin-bottom:10pt;"><b>THIS CERTIFICATION</b> is issued upon the request of the above person for any legal purposes the same it may serve him/her best.</p>
    <p class="ind" style="text-indent:0.35in;line-height:1.4;">ISSUED THIS <b><?= $ord(true) ?></b> day of <b><?= $e($monthYr) ?>,</b> at the Office of the Punong Barangay, <?= $e("{$brgy}, {$muni}, " . html_entity_decode(getSetting('province', 'Surigao del Sur'))) ?>, Philippines.</p>
  </div>
  <div class="sig body" style="margin-top:1.95in;"><div class="n u"><?= $e($captain) ?></div><div>Punong Barangay</div></div>
</div>
<?php endif; ?>

<script src="<?= BASE_URL ?>assets/vendor/qrcode/qrcode.min.js"></script>
<script>
document.querySelectorAll('.qr-code').forEach(el => {
  new QRCode(el, { text: el.dataset.text, width: 256, height: 256, correctLevel: QRCode.CorrectLevel.M });
});
</script>
</body>
</html>
