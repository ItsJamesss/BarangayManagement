<?php
/**
 * DocuNest - QR Citizen Pass card
 * One card template shared by the printable staff sheet (admin/resident-pass.php)
 * and the resident's own dashboard. Styles: assets/css/citizen-pass.css.
 * Pages showing cards must also load assets/vendor/qrcode/qrcode.min.js and call
 * citizenPassScript() once, after the cards.
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/qr.php';

/**
 * HTML for one pass. $r is a residents row plus purok_name and household_no.
 * Throws if the QR token cannot be signed (e.g. on the cloud copy, which has no signing key).
 */
function citizenPassHtml(array $r): string {
    static $hdr = null;
    if ($hdr === null) {
        $logo = getSetting('barangay_logo');
        $hdr = [
            'brgy' => html_entity_decode(getSetting('barangay_name', 'Barangay Mahayahay')),
            'muni' => html_entity_decode(getSetting('municipality', 'Municipality of Lingig')),
            'prov' => html_entity_decode(getSetting('province', 'Surigao del Sur')),
            'logo' => ($logo && file_exists(UPLOAD_PATH . 'logos/' . $logo)) ? UPLOAD_URL . 'logos/' . rawurlencode($logo) : null,
        ];
    }
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $url      = qrVerifyUrl(residentPassToken($r));
    $initials = mb_strtoupper(mb_substr($r['first_name'], 0, 1) . mb_substr($r['last_name'], 0, 1));
    $photo    = (!empty($r['profile_photo']) && file_exists(UPLOAD_PATH . 'profiles/' . $r['profile_photo']))
              ? UPLOAD_URL . 'profiles/' . rawurlencode($r['profile_photo']) : null;
    $name     = mb_strtoupper(trim($r['first_name'] . ' ' . ($r['middle_name'] ? mb_substr($r['middle_name'], 0, 1) . '. ' : '')
              . $r['last_name'] . ' ' . ($r['suffix'] ?? '')));

    ob_start(); ?>
<div class="cp-wrap">
  <div class="cp-card" role="img" aria-label="Citizen pass of <?= $e($name) ?>, <?= $e($r['resident_no']) ?>">
    <div class="cp-top">
      <?php if ($hdr['logo']): ?><img src="<?= $e($hdr['logo']) ?>" alt=""><?php endif; ?>
      <div><div class="cp-t1"><?= $e(mb_strtoupper("{$hdr['muni']}, {$hdr['prov']}")) ?></div><div class="cp-t2"><?= $e(mb_strtoupper($hdr['brgy'])) ?></div></div>
      <span class="cp-tag">CITIZEN PASS</span>
    </div>
    <div class="cp-body">
      <div class="cp-info">
        <?php if ($photo): ?><img class="cp-photo" src="<?= $e($photo) ?>" alt=""><?php else: ?><div class="cp-photo"><?= $e($initials) ?></div><?php endif; ?>
        <div class="cp-name"><?= $e($name) ?></div>
        <div class="cp-meta">
          <b><?= $e($r['resident_no']) ?></b><br>
          <?= $e($r['purok_name'] ?? '') ?><?= !empty($r['household_no']) ? ' &middot; HH ' . $e($r['household_no']) : '' ?><br>
          <?php if ($r['date_of_birth']): ?>Born <?= $e(formatDate($r['date_of_birth'], 'M j, Y')) ?><?php endif; ?>
        </div>
      </div>
      <div class="cp-qr" data-text="<?= $e($url) ?>"></div>
    </div>
    <div class="cp-foot"><span>Present at assemblies, aid distribution &amp; health center</span><span>Issued <?= date('M Y') ?></span></div>
  </div>
</div>
<?php
    return ob_get_clean();
}

/** Draws the QR codes of every pass on the page (needs qrcode.min.js loaded first). */
function citizenPassScript(): string {
    return "<script>document.querySelectorAll('.cp-qr').forEach(el => new QRCode(el, { text: el.dataset.text, width: 256, height: 256, correctLevel: QRCode.CorrectLevel.M }));</script>";
}
