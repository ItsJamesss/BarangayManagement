<?php
/**
 * DocuNest - Public QR Verification
 *   verify.php?t=<token>            human-readable result (signature + live record status)
 *   verify.php?t=<token>&format=json  JSON (used by the in-page scanner)
 *   verify.php?download=offline     self-contained offline verifier (.html)
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/certificates.php';
require_once __DIR__ . '/includes/qr.php';

$settings     = getSettings();
$barangayName = html_entity_decode($settings['barangay_name'] ?? 'Barangay Mahayahay');
$systemName   = $settings['system_name'] ?? 'DocuNest';
$pub          = qrPublicXY();

/** Signature check + live status lookup. */
function evaluateToken(string $token): array {
    $payload = qrVerify($token);
    if (!$payload) {
        return ['state' => 'invalid', 'title' => 'Not authentic',
                'message' => 'The QR signature is invalid. This document may be forged or altered.', 'fields' => []];
    }
    $db = getDB();
    if (($payload['t'] ?? '') === 'C') {
        ensureCertificateSchema();
        $st = $db->prepare("SELECT c.*, p.name AS purok_name FROM certificate_requests c LEFT JOIN puroks p ON p.id=c.purok_id WHERE c.reference_no = ?");
        $st->execute([$payload['r'] ?? '']);
        $row = $st->fetch();
        $type = certificateType($payload['k'] ?? '');
        $fields = [
            'Document'     => $type['name'] ?? 'Barangay certificate',
            'Issued to'    => $payload['n'] ?? '',
            'Date issued'  => !empty($payload['d']) ? formatDate($payload['d'], 'F j, Y') : '—',
            'Reference no.'=> $payload['r'] ?? '',
            'Issued by'    => $payload['b'] ?? '',
        ];
        if (!$row) {
            return ['state' => 'revoked', 'title' => 'Signature valid, record not found',
                    'message' => 'The signature is genuine, but this certificate is no longer in the barangay records. It may have been cancelled. Please confirm with the barangay hall.', 'fields' => $fields, 'payload' => $payload];
        }
        if (!in_array($row['status'], ['paid', 'released'], true)) {
            return ['state' => 'revoked', 'title' => 'Certificate not valid',
                    'message' => 'This certificate is marked as ' . strtoupper($row['status']) . ' in the barangay records.', 'fields' => $fields, 'payload' => $payload];
        }
        if (certNameFirst($row) !== ($payload['n'] ?? '') || (string)$row['issue_date'] !== (string)($payload['d'] ?? '')) {
            return ['state' => 'warning', 'title' => 'Authentic, but details changed',
                    'message' => 'This certificate is genuine, but the record was updated after it was printed. Ask the holder for the latest copy.', 'fields' => $fields, 'payload' => $payload];
        }
        return ['state' => 'valid', 'title' => 'Authentic certificate',
                'message' => 'This certificate was issued by the barangay and matches the official record.', 'fields' => $fields, 'payload' => $payload];
    }

    if (($payload['t'] ?? '') === 'P') {
        $st = $db->prepare("SELECT status FROM residents WHERE resident_no = ?");
        $st->execute([$payload['r'] ?? '']);
        $status = $st->fetchColumn();
        $fields = [
            'Document'    => 'QR Citizen Pass',
            'Resident'    => $payload['n'] ?? '',
            'Resident no.'=> $payload['r'] ?? '',
            'Purok'       => $payload['p'] ?? '',
            'Household no.' => ($payload['h'] ?? '') ?: '—',
            'Pass issued' => !empty($payload['d']) ? formatDate($payload['d'], 'F j, Y') : '—',
        ];
        if ($status === 'active') {
            return ['state' => 'valid', 'title' => 'Valid citizen pass', 'message' => 'This person is an active registered resident.', 'fields' => $fields, 'payload' => $payload];
        }
        return ['state' => 'revoked', 'title' => 'Pass no longer valid',
                'message' => $status ? 'This resident record is ' . strtoupper($status) . '.' : 'This resident is not in the barangay records.', 'fields' => $fields, 'payload' => $payload];
    }
    return ['state' => 'invalid', 'title' => 'Unknown QR type', 'message' => 'This QR code was not issued by DocuNest.', 'fields' => []];
}

/* ── Offline verifier download ─────────────────────────── */
if (($_GET['download'] ?? '') === 'offline') {
    $v = __DIR__ . '/assets/';
    header('Content-Type: text/html; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/\W+/', '-', strtolower($barangayName)) . '-offline-verifier.html"');
    $inline = fn($f) => str_replace('</script', '<\/script', file_get_contents($v . $f));
    ?><!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($barangayName) ?> — Offline Verifier</title>
<style>
body{font-family:Inter,system-ui,Segoe UI,Arial,sans-serif;margin:0;background:#F3F6FB;color:#334155}
.wrap{max-width:560px;margin:0 auto;padding:20px}
h1{font-size:1.25rem;margin:0 0 4px;color:#1E293B}.muted{color:#56657A;font-size:.9rem}
.card{background:#fff;border:1px solid #E3E8F2;border-radius:16px;padding:18px;margin-top:14px}
#reader{width:100%}textarea{width:100%;min-height:70px;font:12px monospace;border:1px solid #7C8799;border-radius:10px;padding:10px;box-sizing:border-box}
button{background:#1E3A8A;color:#fff;border:0;border-radius:10px;min-height:44px;padding:10px 18px;font-size:.95rem;font-weight:600;cursor:pointer;margin-top:8px}
.res{border-radius:10px;padding:14px;margin-top:12px}.ok{background:#DCFCE7;border:1px solid #86EFAC}.no{background:#fef2f2;border:1px solid #fca5a5}
dl{display:grid;grid-template-columns:auto 1fr;gap:4px 12px;margin:10px 0 0;font-size:.9rem}dt{color:#56657A}dd{margin:0;font-weight:600}
</style></head><body><div class="wrap">
<h1><?= htmlspecialchars($barangayName) ?> — Offline QR Verifier</h1>
<div class="muted">Works without internet. Checks the digital signature on DocuNest certificates and citizen passes. Key fingerprint: <b><?= htmlspecialchars(qrKeyFingerprint()) ?></b></div>
<div class="card"><div id="reader"></div><button id="camBtn" type="button">Scan with camera</button>
<p class="muted">Or paste the text from any QR scanner app:</p><textarea id="paste" placeholder="https://…/verify.php?t=DN1…"></textarea><button id="chk" type="button">Verify</button><div id="result"></div></div>
<p class="muted">Offline checks confirm the document is genuine and unaltered. To confirm it has not been cancelled since, open the verification link when you are online.</p>
</div>
<script><?= $inline('vendor/elliptic/elliptic.min.js') ?></script>
<script><?= $inline('js/verifier.js') ?></script>
<script><?= $inline('vendor/html5-qrcode/html5-qrcode.min.js') ?></script>
<script>
const PUB=<?= json_encode($pub) ?>, TYPES=<?= json_encode(array_map(fn($t) => $t['name'], certificateTypes())) ?>;
function show(text){const out=document.getElementById('result');const tok=DocuNestVerifier.extractToken(text);
 if(!tok){out.innerHTML='<div class="res no"><b>Not a DocuNest QR code.</b></div>';return;}
 const r=DocuNestVerifier.verify(tok,PUB),p=r.payload||{};const rows=p.t==='C'?[['Document',TYPES[p.k]||'Certificate'],['Issued to',p.n],['Date issued',p.d],['Reference no.',p.r],['Issued by',p.b]]:[['Document','QR Citizen Pass'],['Resident',p.n],['Resident no.',p.r],['Purok',p.p],['Household no.',p.h||'—']];
 const esc=s=>String(s??'').replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
 out.innerHTML=r.ok?'<div class="res ok"><b>&#10003; Authentic — signature verified</b><dl>'+rows.map(x=>'<dt>'+x[0]+'</dt><dd>'+esc(x[1])+'</dd>').join('')+'</dl></div>':'<div class="res no"><b>&#10007; Not authentic.</b> '+esc(r.reason)+'</div>';}
document.getElementById('chk').onclick=()=>show(document.getElementById('paste').value);
document.getElementById('camBtn').onclick=function(){this.style.display='none';const s=new Html5Qrcode('reader');s.start({facingMode:'environment'},{fps:10,qrbox:230},t=>{show(t);},()=>{}).catch(e=>{document.getElementById('result').innerHTML='<div class="res no">Camera not available: '+e+'. Paste the scanned text instead.</div>';});};
</script></body></html><?php
    exit;
}

/* ── Token check ───────────────────────────────────────── */
$token  = trim($_GET['t'] ?? '');
$result = $token !== '' ? evaluateToken($token) : null;

if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json');
    header('Access-Control-Allow-Origin: *');
    echo json_encode($result ? ['state' => $result['state'], 'title' => $result['title'], 'message' => $result['message'], 'fields' => $result['fields']] : ['state' => 'invalid']);
    exit;
}

$icons = ['valid' => 'fa-circle-check', 'warning' => 'fa-triangle-exclamation', 'revoked' => 'fa-ban', 'invalid' => 'fa-circle-xmark'];
?>
<!DOCTYPE html>
<html lang="en" data-theme="portal" data-bs-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Verify Document — <?= htmlspecialchars($systemName) ?></title>
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/fontawesome/css/all.min.css">
<link rel="stylesheet" href="<?= asset('assets/css/public.css') ?>">
</head>
<body>
<?php require __DIR__ . '/includes/portal-header.php'; ?>
<header class="page-banner" id="main" tabindex="-1">
  <div class="container">
    <div class="row justify-content-center"><div class="col-lg-7">
      <a href="<?= $phHomeUrl ?>" class="back"><i class="fas fa-arrow-left" style="font-size:.7rem;"></i><?= htmlspecialchars($phHomeLabel) ?></a>
      <h1>Document Verification</h1>
      <p>Check that a barangay certificate or QR Citizen Pass is genuine.</p>
    </div></div>
  </div>
</header>

<div class="container pb-5 banner-overlap">
  <div class="row justify-content-center"><div class="col-lg-7">

    <?php if ($result): ?>
    <div class="verify-result state-<?= $result['state'] ?>">
      <div class="vr-head">
        <i class="fas <?= $icons[$result['state']] ?>"></i>
        <div><h2><?= htmlspecialchars($result['title']) ?></h2><p><?= htmlspecialchars($result['message']) ?></p></div>
      </div>
      <?php if ($result['fields']): ?>
      <dl class="vr-fields">
        <?php foreach ($result['fields'] as $k => $val): ?><dt><?= htmlspecialchars($k) ?></dt><dd><?= htmlspecialchars((string)$val) ?></dd><?php endforeach; ?>
      </dl>
      <?php endif; ?>
      <div class="vr-foot"><i class="fas fa-shield-halved"></i> Digitally signed (ECDSA P-256) &middot; Key <?= htmlspecialchars(qrKeyFingerprint()) ?> &middot; Checked <?= date('M j, Y g:i A') ?></div>
    </div>
    <?php endif; ?>

    <div class="form-card">
      <div class="section-title"><div>Scan a QR code<small>Point your camera at the QR code on the certificate or citizen pass</small></div></div>
      <div class="section-body">
        <div id="reader" class="mb-3"></div>
        <div class="d-flex gap-2 flex-wrap">
          <button type="button" class="btn btn-primary" id="camBtn"><i class="fas fa-camera"></i>Start camera</button>
          <a href="?download=offline" class="btn btn-outline-secondary"><i class="fas fa-download"></i>Download offline verifier</a>
        </div>
        <div id="scanResult" class="mt-3"></div>
        <p class="text-muted small mt-3 mb-0">The signature is checked on your device, so it works even without internet. When online, the live record status (e.g. cancelled) is also checked.</p>
      </div>
    </div>

  </div></div>
</div>

<script src="<?= BASE_URL ?>assets/vendor/elliptic/elliptic.min.js"></script>
<script src="<?= asset('assets/js/verifier.js') ?>"></script>
<script src="<?= BASE_URL ?>assets/vendor/html5-qrcode/html5-qrcode.min.js"></script>
<script>
(function () {
  const PUB = <?= json_encode($pub) ?>;
  const out = document.getElementById('scanResult');
  const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
  let scanner = null, last = '';

  async function handle(text) {
    const tok = DocuNestVerifier.extractToken(text);
    if (!tok || tok === last) return;
    last = tok;
    const local = DocuNestVerifier.verify(tok, PUB);
    if (!local.ok) {
      out.innerHTML = '<div class="alert alert-danger mb-0"><strong>Not authentic.</strong> ' + esc(local.reason) + '</div>';
      return;
    }
    out.innerHTML = '<div class="alert alert-success mb-0"><strong><i class="fas fa-circle-check"></i> Signature verified on this device.</strong> Checking live record…</div>';
    try {
      const r = await fetch('?format=json&t=' + encodeURIComponent(tok), { cache: 'no-store' });
      const j = await r.json();
      const cls = { valid: 'success', warning: 'warning', revoked: 'danger', invalid: 'danger' }[j.state] || 'secondary';
      out.innerHTML = '<div class="alert alert-' + cls + ' mb-0"><strong>' + esc(j.title) + '</strong><div class="small">' + esc(j.message) + '</div>'
        + '<dl class="vr-fields mt-2 mb-0">' + Object.entries(j.fields || {}).map(([k, v]) => '<dt>' + esc(k) + '</dt><dd>' + esc(v) + '</dd>').join('') + '</dl></div>';
    } catch (e) {
      const p = local.payload;
      out.innerHTML = '<div class="alert alert-success mb-0"><strong><i class="fas fa-circle-check"></i> Authentic (offline check)</strong>'
        + '<div class="small">Issued to <b>' + esc(p.n) + '</b> &middot; ' + esc(p.r) + '. Could not reach the server to confirm it has not been cancelled.</div></div>';
    }
  }

  document.getElementById('camBtn').addEventListener('click', function () {
    this.disabled = true;
    scanner = new Html5Qrcode('reader');
    scanner.start({ facingMode: 'environment' }, { fps: 10, qrbox: 240 }, handle, () => {})
      .catch(err => { out.innerHTML = '<div class="alert alert-warning mb-0">Camera unavailable (' + esc(err) + '). Camera access needs HTTPS or localhost; you can also use the offline verifier.</div>'; this.disabled = false; });
  });
})();
</script>
<?php require __DIR__ . '/includes/portal-footer.php'; ?>
</body>
</html>
