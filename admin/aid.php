<?php
/**
 * DocuNest - Aid & Social Service Distribution
 *   list | add | view (coverage report + log) | station (scan & release)
 */
$page_title = 'Aid Distribution';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/aid.php';
require_once __DIR__ . '/../includes/gis.php';

$db     = getDB();
$action = $_GET['action'] ?? 'list';
if (!in_array($action, ['list', 'add', 'view', 'station'], true)) $action = 'list';
$id     = (int)($_GET['id'] ?? 0);
$puroks = $db->query("SELECT id, name, lat, lng FROM puroks ORDER BY id")->fetchAll();

/* ── POST: create / close / reopen ─────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requirePermission('aid.manage');
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('error', 'Security token invalid.');
        redirect(BASE_URL . 'admin/aid.php');
    }
    $do = $_POST['do'] ?? '';
    if ($do === 'create') {
        $name = trim($_POST['name'] ?? '');
        $mode = $_POST['mode'] ?? 'household';
        $target = $_POST['target'] ?? 'all';
        $date = $_POST['event_date'] ?? date('Y-m-d');
        $pk = array_map('intval', $_POST['puroks'] ?? []);
        if ($name === '' || !isset(aidModes()[$mode]) || !isset(aidTargets()[$target]) || !isValidDate($date)) {
            setFlash('error', 'Please complete the event name, type, target group and date.');
            redirect(BASE_URL . 'admin/aid.php?action=add');
        }
        $db->prepare("INSERT INTO aid_events (name, category, mode, target, purok_ids, item_desc, event_date, notes, created_by) VALUES (?,?,?,?,?,?,?,?,?)")
           ->execute([mb_substr($name, 0, 150), array_key_exists($_POST['category'] ?? '', aidCategories()) ? $_POST['category'] : 'other',
                      $mode, $target, $pk ? implode(',', $pk) : null, mb_substr(trim($_POST['item_desc'] ?? ''), 0, 255) ?: null,
                      $date, trim($_POST['notes'] ?? '') ?: null, $currentUser['id']]);
        $newId = (int)$db->lastInsertId();
        logAudit('CREATE', 'Aid Distribution', "Created distribution event: {$name}", $newId);
        setFlash('success', 'Event created. Open the station to start releasing aid.');
        redirect(BASE_URL . 'admin/aid.php?action=station&id=' . $newId);
    }
    if (in_array($do, ['close', 'reopen'], true)) {
        $eid  = (int)$_POST['id'];
        $back = ($_POST['back'] ?? '') === 'list' ? BASE_URL . 'admin/aid.php' : BASE_URL . 'admin/aid.php?action=view&id=' . $eid;
        $ev   = getAidEvent($eid);
        if (!$ev) {
            setFlash('error', 'Distribution event not found.');
            redirect(BASE_URL . 'admin/aid.php');
        }
        $db->prepare("UPDATE aid_events SET status=? WHERE id=?")->execute([$do === 'close' ? 'closed' : 'open', $eid]);
        logAudit(strtoupper($do), 'Aid Distribution', ucfirst($do) . "d distribution event #{$eid}: {$ev['name']}", $eid);
        setFlash('success', $do === 'close'
            ? "\"{$ev['name']}\" is closed. Stations can no longer release aid for it; the report stays available."
            : "\"{$ev['name']}\" is open again. Stations can release aid.");
        redirect($back);
    }
}

$event = in_array($action, ['view', 'station'], true) ? getAidEvent($id) : null;
if (in_array($action, ['view', 'station'], true) && !$event) {
    setFlash('error', 'Distribution event not found.');
    redirect(BASE_URL . 'admin/aid.php');
}
if ($action === 'add') requirePermission('aid.manage');
$csrf = generateCsrfToken();
$chip = fn($e) => '<span class="badge bg-secondary">' . htmlspecialchars(aidModes()[$e['mode']] ?? $e['mode']) . '</span> <span class="badge bg-primary">' . htmlspecialchars(aidTargets()[$e['target']] ?? $e['target']) . '</span>';
?>

<?php if ($action === 'list'):
  $events = $db->query("SELECT e.*, (SELECT COUNT(*) FROM aid_claims c WHERE c.event_id=e.id) served,
                               (SELECT COUNT(*) FROM aid_duplicate_attempts d WHERE d.event_id=e.id) dups
                        FROM aid_events e ORDER BY e.status='open' DESC, e.event_date DESC, e.id DESC")->fetchAll();
?>
<div class="page-head">
  <div>
    <h1 class="page-title">Aid &amp; Social Service Distribution</h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0"><li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li><li class="breadcrumb-item active">Aid Distribution</li></ol></nav>
  </div>
  <div class="d-flex gap-2">
    <?php if (can('passes.print')): ?><a href="<?= BASE_URL ?>admin/resident-pass.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-qrcode"></i>Print QR passes</a><?php endif; ?>
    <?php if (can('aid.manage')): ?><a href="?action=add" class="btn btn-primary btn-sm"><i class="fas fa-plus"></i>New distribution</a><?php endif; ?>
  </div>
</div>

<?php if (!$events): ?>
  <div class="card"><div class="empty-state">
    <div class="empty-icon"><i class="fas fa-box-open"></i></div>
    <div class="empty-title">No distribution events yet</div>
    Create one for relief goods, cash aid, senior/PWD assistance or an assembly check-in.
  </div></div>
<?php else: ?>
<div class="row g-3">
  <?php foreach ($events as $e): $cov = aidCoverage($e); $el = array_sum(array_column($cov, 'eligible')); $pct = $el ? min(100, round($e['served'] / $el * 100)) : 0; ?>
  <div class="col-md-6 col-xl-4">
    <div class="card h-100<?= $e['status'] === 'open' ? '' : ' aid-closed' ?>">
      <div class="card-body d-flex flex-column">
        <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
          <div class="fw-600" style="font-size:.95rem;"><?= htmlspecialchars($e['name']) ?></div>
          <span class="badge <?= $e['status'] === 'open' ? 'badge-status-active' : 'badge-status-archived' ?>"><?php if ($e['status'] !== 'open'): ?><i class="fas fa-lock me-1" aria-hidden="true"></i><?php endif; ?><?= ucfirst($e['status']) ?></span>
        </div>
        <div class="text-muted mb-2" style="font-size:.8rem;"><?= formatDate($e['event_date'], 'F j, Y') ?> &middot; <?= htmlspecialchars(aidCategories()[$e['category']] ?? $e['category']) ?></div>
        <div class="mb-3"><?= $chip($e) ?></div>
        <div class="d-flex justify-content-between" style="font-size:.8rem;"><span><strong><?= number_format($e['served']) ?></strong> of <?= number_format($el) ?> <?= $e['mode'] === 'household' ? 'households' : 'residents' ?></span><span class="text-muted"><?= $pct ?>%</span></div>
        <div class="progress my-2" style="height:6px;"><div class="progress-bar" style="width:<?= $pct ?>%"></div></div>
        <?php if ($e['dups']): ?><div class="text-danger" style="font-size:.78rem;"><i class="fas fa-shield-halved"></i> <?= (int)$e['dups'] ?> duplicate claim<?= $e['dups'] == 1 ? '' : 's' ?> blocked</div><?php endif; ?>
        <?php if ($e['status'] === 'open' && $el && $e['served'] >= $el): ?>
          <div class="aid-ready" role="status"><i class="fas fa-circle-check" aria-hidden="true"></i>Everyone eligible has been served. Ready to close.</div>
        <?php endif; ?>
        <div class="d-flex flex-wrap gap-2 mt-auto pt-3">
          <?php if ($e['status'] === 'open'): ?><a href="?action=station&id=<?= $e['id'] ?>" class="btn btn-primary btn-sm flex-fill"><i class="fas fa-qrcode"></i>Open station</a><?php endif; ?>
          <a href="?action=view&id=<?= $e['id'] ?>" class="btn btn-outline-secondary btn-sm flex-fill">Report</a>
          <?php if (can('aid.manage')):
            $unit = $e['mode'] === 'household' ? 'households' : 'residents';
            $msg  = $e['status'] === 'open'
              ? "Close \"{$e['name']}\"? {$e['served']} of {$el} {$unit} were served. Stations will stop releasing aid for this event. You can reopen it later."
              : "Reopen \"{$e['name']}\"? Stations will be able to release aid for this event again.";
          ?>
          <form method="POST" class="d-flex flex-fill">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
            <input type="hidden" name="back" value="list">
            <?php if ($e['status'] === 'open'): ?>
              <input type="hidden" name="do" value="close">
              <button type="submit" class="btn btn-outline-danger btn-sm flex-fill" data-confirm="<?= htmlspecialchars($msg) ?>"><i class="fas fa-lock" aria-hidden="true"></i>Close distribution</button>
            <?php else: ?>
              <input type="hidden" name="do" value="reopen">
              <button type="submit" class="btn btn-outline-secondary btn-sm flex-fill" data-confirm="<?= htmlspecialchars($msg) ?>"><i class="fas fa-lock-open" aria-hidden="true"></i>Reopen</button>
            <?php endif; ?>
          </form>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php elseif ($action === 'add'): ?>
<div class="page-head">
  <div>
    <h1 class="page-title">New Distribution Event</h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0"><li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/aid.php">Aid Distribution</a></li><li class="breadcrumb-item active">New</li></ol></nav>
  </div>
</div>
<form method="POST" class="card">
  <div class="card-body">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="do" value="create">
    <div class="form-grid">
      <div><label class="form-label">Event name <span class="text-danger">*</span></label><input name="name" class="form-control" required placeholder="e.g. Typhoon Kristine Relief Packs — Batch 1"></div>
      <div><label class="form-label">Date</label><input type="date" name="event_date" class="form-control" value="<?= date('Y-m-d') ?>"></div>
      <div><label class="form-label">Category</label><select name="category" class="form-select"><?php foreach (aidCategories() as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></div>
      <div><label class="form-label" for="claimRule">Claim rule
          <i class="fas fa-circle-info text-muted ms-1" tabindex="0" data-bs-toggle="tooltip"
             title="&quot;One per household&quot; blocks every member once any member has claimed."></i></label>
        <select name="mode" id="claimRule" class="form-select" aria-describedby="claimRuleHelp"><?php foreach (aidModes() as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select>
        <span id="claimRuleHelp" class="visually-hidden">"One per household" blocks every member once any member has claimed.</span></div>
      <div><label class="form-label">Target group</label><select name="target" class="form-select"><?php foreach (aidTargets() as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></div>
      <div><label class="form-label">Items / amount per claim</label><input name="item_desc" class="form-control" placeholder="e.g. 5 kg rice, 6 canned goods, 1 hygiene kit"></div>
      <div class="full">
        <label class="form-label">Covered puroks</label>
        <div class="d-flex flex-wrap gap-2">
          <?php foreach ($puroks as $p): ?>
          <label class="purok-chip"><input type="checkbox" name="puroks[]" value="<?= $p['id'] ?>"> <?= htmlspecialchars($p['name']) ?></label>
          <?php endforeach; ?>
        </div>
        <div class="form-text">Leave all unchecked to cover the whole barangay.</div>
      </div>
      <div class="full"><label class="form-label">Notes</label><textarea name="notes" class="form-control" rows="2" style="min-height:0;"></textarea></div>
    </div>
  </div>
  <div class="card-footer d-flex justify-content-end gap-2 bg-white">
    <a href="<?= BASE_URL ?>admin/aid.php" class="btn btn-outline-secondary">Cancel</a>
    <button class="btn btn-primary">Create &amp; open station</button>
  </div>
</form>

<?php elseif ($action === 'station'): ?>
<div class="page-head">
  <div>
    <h1 class="page-title"><?= htmlspecialchars($event['name']) ?></h1>
    <div class="d-flex gap-2 align-items-center mt-1"><?= $chip($event) ?><?php if ($event['item_desc']): ?><span class="text-muted" style="font-size:.8rem;"><?= htmlspecialchars($event['item_desc']) ?></span><?php endif; ?></div>
  </div>
  <div class="d-flex gap-2">
    <a href="?action=view&id=<?= $event['id'] ?>" class="btn btn-outline-secondary btn-sm"><i class="fas fa-chart-column"></i>Coverage report</a>
  </div>
</div>

<?php if ($event['status'] !== 'open'): ?><div class="alert alert-warning">This event is closed. Reopen it from the report page to continue releasing.</div><?php endif; ?>

<div class="row g-3 mb-3">
  <div class="col-4"><div class="kpi kpi-compact"><span class="kpi-icon tone-green"><i class="fas fa-box"></i></span><div><span class="kpi-label">Released</span><div class="kpi-value" id="cServed">0</div></div></div></div>
  <div class="col-4"><div class="kpi kpi-compact"><span class="kpi-icon tone-red"><i class="fas fa-shield-halved"></i></span><div><span class="kpi-label">Duplicates blocked</span><div class="kpi-value" id="cDup">0</div></div></div></div>
  <div class="col-4"><div class="kpi kpi-compact"><span class="kpi-icon tone-slate"><i class="fas fa-desktop"></i></span><div><span class="kpi-label">This station</span><div class="kpi-value" style="font-size:.95rem;"><?= htmlspecialchars($currentUser['name']) ?></div></div></div></div>
</div>

<div class="row g-3">
  <div class="col-xl-5">
    <div class="card h-100">
      <div class="card-header">Identify resident</div>
      <div class="card-body">
        <div id="reader" class="mb-2"></div>
        <button class="btn btn-primary w-100 mb-3" id="camBtn"><i class="fas fa-camera"></i>Scan QR Citizen Pass</button>
        <div class="input-group">
          <span class="input-group-text"><i class="fas fa-magnifying-glass"></i></span>
          <input type="search" id="q" class="form-control" placeholder="Name, resident no. or household no." autocomplete="off">
        </div>
        <div id="results" class="list-group list-group-flush mt-2"></div>
        <div id="camMsg" class="form-text"></div>
      </div>
    </div>
  </div>
  <div class="col-xl-7">
    <div class="card h-100">
      <div class="card-body" id="panel">
        <div class="empty-state"><div class="empty-icon"><i class="fas fa-id-card"></i></div><div class="empty-title">Waiting for a resident</div>Scan a QR Citizen Pass or search by name. Duplicates are checked instantly across all stations.</div>
      </div>
    </div>
  </div>
</div>

<div class="card mt-3">
  <div class="card-header justify-content-between">Live release feed <span class="text-muted fw-normal" style="font-size:.78rem;">All stations &middot; updates every 4 seconds</span></div>
  <div class="card-body p-0"><table class="table mb-0"><thead><tr><th>Time</th><th>Resident</th><th>Purok</th><th>Household</th><th>Released by</th><th>Via</th></tr></thead><tbody id="feed"><tr><td colspan="6" class="text-muted text-center py-3">No releases yet</td></tr></tbody></table></div>
</div>

<script src="<?= BASE_URL ?>assets/vendor/html5-qrcode/html5-qrcode.min.js"></script>
<script>
(function () {
  const EVENT = <?= (int)$event['id'] ?>, API = BASE_URL + 'admin/aid-api.php', CSRF = <?= json_encode($csrf) ?>;
  const $ = s => document.querySelector(s);
  const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
  let current = null, method = 'search', busy = false;

  function beep(ok) {
    try { const a = new AudioContext(), o = a.createOscillator(); o.frequency.value = ok ? 880 : 220; o.connect(a.destination); o.start(); o.stop(a.currentTime + (ok ? .12 : .45)); } catch (e) {}
  }

  async function check(residentId, via) {
    method = via;
    const r = await fetch(`${API}?do=check&event=${EVENT}&resident=${residentId}`).then(r => r.json());
    current = r;
    render(r);
    beep(r.state === 'ok');
  }

  function render(r) {
    const res = r.resident;
    const banner = {
      ok:         ['ok',   'fa-circle-check', 'Eligible — release aid'],
      duplicate:  ['dup',  'fa-triangle-exclamation', 'Duplicate claim blocked'],
      ineligible: ['warn', 'fa-circle-minus', 'Not eligible'],
      closed:     ['warn', 'fa-lock', 'Event closed'],
    }[r.state] || ['warn', 'fa-circle-question', r.state];
    let html = `<div class="aid-banner aid-${banner[0]}"><i class="fas ${banner[1]}"></i><div><div class="t">${banner[2]}</div>${r.reason ? `<div class="s">${esc(r.reason)}</div>` : ''}</div></div>`;
    if (res) {
      html += `<div class="d-flex justify-content-between align-items-start mt-3"><div>
          <div class="fw-600" style="font-size:1.1rem;">${esc(res.name)}</div>
          <div class="text-muted" style="font-size:.82rem;">${esc(res.no)} &middot; ${res.age} yrs &middot; ${esc(res.purok || '')}</div>
          <div class="mt-1">${res.tags.map(t => `<span class="badge bg-info me-1">${esc(t)}</span>`).join('')}</div></div>
          ${r.household ? `<div class="text-end" style="font-size:.8rem;"><div class="text-muted">Household</div><div class="fw-600">${esc(r.household.no)}</div></div>` : `<span class="badge bg-warning">No household record</span>`}
        </div>`;
      if (r.members && r.members.length > 1) {
        html += `<div class="mt-3" style="font-size:.8rem;"><div class="text-muted mb-1">Household members (${r.members.length})</div>${r.members.map(m => `<span class="member-chip ${m.id === res.id ? 'me' : ''}">${esc(m.name)}${m.tags.length ? ' · ' + esc(m.tags.join(', ')) : ''}</span>`).join('')}</div>`;
      }
      if (r.claim) html += `<div class="alert alert-danger mt-3 mb-0" style="font-size:.84rem;"><strong>Already claimed:</strong> ${esc(r.claim.at)} by ${esc(r.claim.claimant)}, released by ${esc(r.claim.by || '—')}</div>`;
      if (r.state === 'ok') html += `<button class="btn btn-success btn-lg w-100 mt-3" id="releaseBtn"><i class="fas fa-hand-holding-heart"></i> Release aid</button>`;
      if (r.state === 'duplicate' && r.can_override) html += `<details class="mt-3"><summary class="text-muted" style="font-size:.82rem;cursor:pointer;">Authorised override…</summary>
          <input id="ovr" class="form-control mt-2" placeholder="Reason (e.g. household split, verified by Kagawad)"><button class="btn btn-outline-danger w-100 mt-2" id="overrideBtn">Release anyway (logged)</button></details>`;
    }
    $('#panel').innerHTML = html;
    const rb = $('#releaseBtn'); if (rb) rb.onclick = () => release('');
    const ob = $('#overrideBtn'); if (ob) ob.onclick = () => { const v = $('#ovr').value.trim(); if (!v) { $('#ovr').classList.add('is-invalid'); return; } release(v); };
  }

  async function release(override) {
    if (busy || !current || !current.resident) return;
    busy = true;
    const body = new URLSearchParams({ do: 'release', event: EVENT, resident: current.resident.id, method, override_reason: override, csrf_token: CSRF });
    const r = await fetch(API, { method: 'POST', body }).then(r => r.json()).catch(() => ({ ok: false, message: 'Network error' }));
    busy = false;
    if (r.ok) {
      beep(true);
      $('#panel').innerHTML = `<div class="aid-banner aid-ok"><i class="fas fa-box"></i><div><div class="t">Released to ${esc(current.resident.name)}</div><div class="s">${override ? 'Override recorded in the audit log.' : 'Recorded. Ready for the next resident.'}</div></div></div>`;
      current = null; $('#q').value = ''; $('#results').innerHTML = ''; $('#q').focus();
      poll();
    } else {
      beep(false);
      await check(current.resident.id, method);
    }
  }

  // Search
  let t;
  $('#q').addEventListener('input', e => {
    clearTimeout(t);
    t = setTimeout(async () => {
      const q = e.target.value.trim();
      if (q.length < 2) { $('#results').innerHTML = ''; return; }
      const r = await fetch(`${API}?do=lookup&q=${encodeURIComponent(q)}`).then(r => r.json());
      $('#results').innerHTML = (r.results || []).map(x => `<button type="button" class="list-group-item list-group-item-action" data-id="${x.id}"><span class="fw-600">${esc(x.name)}</span> <span class="text-muted" style="font-size:.78rem;">${esc(x.no)} · ${esc(x.purok || '')}</span></button>`).join('') || '<div class="text-muted small p-2">No match</div>';
    }, 220);
  });
  $('#q').addEventListener('keydown', e => { if (e.key === 'Enter') { const b = $('#results button'); if (b) b.click(); } });
  $('#results').addEventListener('click', e => { const b = e.target.closest('button[data-id]'); if (b) check(b.dataset.id, 'search'); });

  // QR scanning
  let lastTok = '', lastAt = 0, scanner = null;
  const camBtn = $('#camBtn'), camLabel = camBtn.innerHTML;
  // Scan box = 75% of the camera view's short side, so a pass held close still fits
  const qrbox = (w, h) => { const s = Math.max(160, Math.floor(Math.min(w, h) * 0.75)); return { width: s, height: s }; };
  camBtn.addEventListener('click', async function () {
    if (scanner) {                                   // camera on → turn it off
      this.disabled = true;
      try { await scanner.stop(); scanner.clear(); } catch (e) {}
      scanner = null; this.disabled = false; this.innerHTML = camLabel; $('#camMsg').textContent = '';
      return;
    }
    this.disabled = true;
    $('#camMsg').textContent = 'Starting camera…';
    scanner = new Html5Qrcode('reader');
    scanner.start({ facingMode: 'environment' }, { fps: 10, qrbox }, async text => {
      const m = String(text).match(/[?&]t=([A-Za-z0-9._-]+)/); const tok = m ? m[1] : text.trim();
      if (tok === lastTok && Date.now() - lastAt < 4000) return;
      lastTok = tok; lastAt = Date.now();
      const r = await fetch(`${API}?do=lookup&token=${encodeURIComponent(tok)}`).then(r => r.json());
      if (r.error) { beep(false); $('#panel').innerHTML = `<div class="aid-banner aid-dup"><i class="fas fa-ban"></i><div><div class="t">${r.forged ? 'Forged or invalid pass' : 'Pass not accepted'}</div><div class="s">${esc(r.error)}</div></div></div>`; return; }
      check(r.results[0].id, 'qr');
    }, () => {}).then(() => {
      this.disabled = false;
      this.innerHTML = '<i class="fas fa-stop"></i>Stop camera';
      $('#camMsg').textContent = 'Hold the QR pass inside the box.';
    }).catch(err => {
      scanner = null; this.disabled = false;
      const insecure = !window.isSecureContext;
      $('#camMsg').textContent = insecure
        ? 'Camera is blocked on this address. Open the station at http://localhost/… on this computer, or use https:// — or use search instead.'
        : 'Camera unavailable (' + err + '). Allow camera access in the browser, or use search instead.';
    });
  });

  // Live feed from all stations
  async function poll() {
    const r = await fetch(`${API}?do=recent&event=${EVENT}`).then(r => r.json()).catch(() => null);
    if (!r || !r.recent) return;
    $('#cServed').textContent = r.served; $('#cDup').textContent = r.duplicates;
    $('#feed').innerHTML = r.recent.length ? r.recent.map(x => `<tr><td class="tabular text-muted">${x.time}</td><td class="fw-600">${esc(x.name)}${x.override ? ' <span class="badge bg-danger">override</span>' : ''}</td><td>${esc(x.purok || '')}</td><td>${esc(x.hh || '—')}</td><td class="text-muted">${esc(x.staff || '')}</td><td><span class="badge bg-secondary">${x.method === 'qr' ? 'QR' : 'Search'}</span></td></tr>`).join('') : '<tr><td colspan="6" class="text-muted text-center py-3">No releases yet</td></tr>';
  }
  poll(); setInterval(poll, 4000);
  $('#q').focus();
})();
</script>

<?php else: /* view: coverage report */
  $cov = aidCoverage($event);
  $el = array_sum(array_column($cov, 'eligible'));
  $sv = (int)$db->query("SELECT COUNT(*) FROM aid_claims WHERE event_id={$event['id']}")->fetchColumn();
  $ov = (int)$db->query("SELECT COUNT(*) FROM aid_claims WHERE event_id={$event['id']} AND override_reason IS NOT NULL")->fetchColumn();
  $dp = (int)$db->query("SELECT COUNT(*) FROM aid_duplicate_attempts WHERE event_id={$event['id']}")->fetchColumn();
  $log = $db->query("SELECT c.*, r.resident_no, r.first_name, r.last_name, p.name purok, h.household_no, u.name staff
                     FROM aid_claims c LEFT JOIN residents r ON r.id=c.resident_id LEFT JOIN puroks p ON p.id=c.purok_id
                     LEFT JOIN households h ON h.id=c.household_id LEFT JOIN users u ON u.id=c.released_by
                     WHERE c.event_id={$event['id']} ORDER BY c.id DESC")->fetchAll();
  $unit = $event['mode'] === 'household' ? 'households' : 'residents';
?>
<div class="page-head">
  <div>
    <h1 class="page-title"><?= htmlspecialchars($event['name']) ?></h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0"><li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/aid.php">Aid Distribution</a></li><li class="breadcrumb-item active">Coverage report</li></ol></nav>
  </div>
  <div class="d-flex gap-2 flex-wrap">
    <?php if ($event['status'] === 'open'): ?><a href="?action=station&id=<?= $event['id'] ?>" class="btn btn-primary btn-sm"><i class="fas fa-qrcode"></i>Open station</a><?php endif; ?>
    <button onclick="exportTableCSV('aidLog','aid_<?= $event['id'] ?>_log')" class="btn btn-outline-success btn-sm"><i class="fas fa-file-csv"></i>Export log</button>
    <?php if (can('aid.manage')): ?>
    <form method="POST" class="d-inline"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= $event['id'] ?>">
      <input type="hidden" name="do" value="<?= $event['status'] === 'open' ? 'close' : 'reopen' ?>">
      <button class="btn btn-outline-secondary btn-sm" data-confirm="<?= $event['status'] === 'open' ? 'Close this event? Stations will stop releasing.' : 'Reopen this event?' ?>"><?= $event['status'] === 'open' ? 'Close event' : 'Reopen event' ?></button></form>
    <?php endif; ?>
  </div>
</div>

<div class="row g-3 mb-3">
  <div class="col-6 col-xl-3"><div class="kpi"><span class="kpi-label">Served</span><div class="kpi-value"><?= number_format($sv) ?></div><div class="kpi-meta">of <?= number_format($el) ?> eligible <?= $unit ?></div></div></div>
  <div class="col-6 col-xl-3"><div class="kpi"><span class="kpi-label">Coverage</span><div class="kpi-value"><?= $el ? min(100, round(($sv - $ov) / $el * 100)) : 0 ?>%</div><div class="kpi-meta"><?= max(0, $el - ($sv - $ov)) ?> <?= $unit ?> not yet served</div></div></div>
  <div class="col-6 col-xl-3"><div class="kpi <?= $dp ? 'is-attention' : '' ?>"><span class="kpi-label">Duplicate claims blocked</span><div class="kpi-value"><?= number_format($dp) ?></div><div class="kpi-meta">Repeat attempts stopped</div></div></div>
  <div class="col-6 col-xl-3"><div class="kpi"><span class="kpi-label">Authorised overrides</span><div class="kpi-value"><?= number_format($ov) ?></div><div class="kpi-meta">Each logged with a reason</div></div></div>
</div>

<div class="row g-3 mb-3">
  <div class="col-xl-7">
    <div class="card h-100">
      <div class="card-header"><div>Coverage map<span class="card-subtitle">Red = not yet reached, green = fully served. Circle size = eligible <?= $unit ?>.</span></div></div>
      <div class="card-body p-0"><div id="covMap" class="gis-map" style="height:380px;"></div></div>
    </div>
  </div>
  <div class="col-xl-5">
    <div class="card h-100">
      <div class="card-header">Coverage by purok</div>
      <div class="card-body p-0">
        <table class="table mb-0">
          <thead><tr><th>Purok</th><th class="text-end">Served</th><th style="width:40%;">Progress</th></tr></thead>
          <tbody>
            <?php foreach ($cov as $c): ?>
            <tr>
              <td class="fw-600"><?= htmlspecialchars($c['name']) ?></td>
              <td class="text-end tabular"><?= $c['served'] ?> / <?= $c['eligible'] ?></td>
              <td><div class="progress" style="height:8px;"><div class="progress-bar <?= $c['pct'] >= 100 ? 'bg-success' : ($c['pct'] == 0 ? 'bg-danger' : '') ?>" style="width:<?= max(2, $c['pct']) ?>%"></div></div></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-header">Distribution log<span class="card-subtitle ms-2 mt-0"><?= htmlspecialchars($event['item_desc'] ?: '') ?></span></div>
  <div class="card-body p-0">
    <table class="table table-hover datatable mb-0" id="aidLog">
      <thead><tr><th>Time</th><th>Resident</th><th>Resident no.</th><th>Purok</th><th>Household</th><th>Via</th><th>Released by</th><th>Note</th></tr></thead>
      <tbody>
        <?php foreach ($log as $l): ?>
        <tr>
          <td data-order="<?= $l['created_at'] ?>" class="text-muted"><?= formatDateTime($l['created_at']) ?></td>
          <td class="fw-600"><?= htmlspecialchars($l['first_name'] . ' ' . $l['last_name']) ?></td>
          <td><code><?= htmlspecialchars($l['resident_no']) ?></code></td>
          <td><?= htmlspecialchars($l['purok'] ?? '') ?></td>
          <td><?= htmlspecialchars($l['household_no'] ?? '—') ?></td>
          <td><span class="badge bg-secondary"><?= $l['method'] === 'qr' ? 'QR' : 'Search' ?></span></td>
          <td class="text-muted"><?= htmlspecialchars($l['staff'] ?? '') ?></td>
          <td><?= $l['override_reason'] ? '<span class="badge bg-danger">Override</span> ' . htmlspecialchars($l['override_reason']) : '' ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/leaflet/leaflet.css">
<script src="<?= BASE_URL ?>assets/vendor/leaflet/leaflet.js"></script>
<script src="<?= asset('assets/js/gis.js') ?>"></script>
<script>
DocuNestGIS.coverageMap('covMap', <?= json_encode($cov) ?>, <?= json_encode(gisCenter()) ?>);
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
