<?php
/**
 * DocuNest - GIS / Purok Heatmapping
 * Layers: population density, vulnerable residents, blotter hotspots, aid coverage.
 * Personal details on the map are limited by role (Data Privacy Act).
 */
$page_title = 'GIS Map';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/gis.php';
require_once __DIR__ . '/../includes/aid.php';

$db = getDB();

/* ── AJAX: save purok position / default view ──────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    if (!can('gis.edit') || !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        while (ob_get_level()) ob_end_clean();
        http_response_code(403); echo json_encode(['ok' => false, 'error' => 'Not allowed']); exit;
    }
    $lat = (float)($_POST['lat'] ?? 0); $lng = (float)($_POST['lng'] ?? 0);
    if (abs($lat) > 90 || abs($lng) > 180) { while (ob_get_level()) ob_end_clean(); echo json_encode(['ok' => false]); exit; }
    if (($_POST['do'] ?? '') === 'purok') {
        $pid = (int)$_POST['id'];
        $db->prepare("UPDATE puroks SET lat=?, lng=? WHERE id=?")->execute([$lat, $lng, $pid]);
        logAudit('UPDATE', 'GIS', "Set map location of purok #{$pid}", $pid);
    } elseif (($_POST['do'] ?? '') === 'center') {
        $st = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $st->execute(['map_center_lat', (string)$lat]); $st->execute(['map_center_lng', (string)$lng]);
        $st->execute(['map_zoom', (string)(int)($_POST['zoom'] ?? 15)]);
        logAudit('UPDATE', 'GIS', 'Saved default map view');
    }
    while (ob_get_level()) ob_end_clean();
    echo json_encode(['ok' => true]); exit;
}

/* ── Aggregates per purok ──────────────────────────────── */
$puroks = $db->query("SELECT id, name, description, lat, lng FROM puroks ORDER BY id")->fetchAll();
$stats = [];
foreach ($puroks as $p) $stats[$p['id']] = ['population' => 0, 'households' => 0, 'senior' => 0, 'pwd' => 0, '4ps' => 0, 'solo_parent' => 0, 'senior_alone' => 0, 'blotter' => 0];

// Grouped joins rather than two subqueries per resident; rows are read one at a time below
$residents = $db->query("SELECT r.id, r.first_name, r.last_name, r.purok_id, r.date_of_birth, r.is_senior, r.is_pwd, r.is_4ps, r.is_solo_parent,
                                hm.hh, hd.hh_head
                         FROM residents r
                         LEFT JOIN (SELECT resident_id, MIN(household_id) hh FROM household_members GROUP BY resident_id) hm ON hm.resident_id = r.id
                         LEFT JOIN (SELECT head_resident_id, MIN(id) hh_head FROM households WHERE status='active' AND head_resident_id IS NOT NULL GROUP BY head_resident_id) hd ON hd.head_resident_id = r.id
                         WHERE r.status='active'");
$hhSize = [];
foreach ($db->query("SELECT h.id, COUNT(DISTINCT hm.resident_id) + (h.head_resident_id IS NOT NULL AND h.head_resident_id NOT IN (SELECT resident_id FROM household_members WHERE household_id=h.id)) n
                     FROM households h LEFT JOIN household_members hm ON hm.household_id=h.id WHERE h.status='active' GROUP BY h.id") as $h) {
    $hhSize[$h['id']] = (int)$h['n'];
}
foreach ($db->query("SELECT purok_id, COUNT(*) c FROM households WHERE status='active' GROUP BY purok_id") as $h) {
    if (isset($stats[$h['purok_id']])) $stats[$h['purok_id']]['households'] = (int)$h['c'];
}

$vulnerable = [];          // individual points [purok id, high priority, categories, name (gis.sensitive only)]
$showNames = can('gis.sensitive');
while ($r = $residents->fetch()) {
    $pid = (int)$r['purok_id'];
    if (!isset($stats[$pid])) continue;
    $stats[$pid]['population']++;
    $senior = !empty($r['is_senior']) || getAge($r['date_of_birth']) >= 60;
    $hh = $r['hh'] ?: $r['hh_head'];
    $alone = $senior && (!$hh || ($hhSize[$hh] ?? 1) <= 1);
    $cats = [];
    if ($senior) { $stats[$pid]['senior']++; $cats[] = 'Senior'; }
    if ($alone)  { $stats[$pid]['senior_alone']++; $cats[] = 'Living alone'; }
    if ($r['is_pwd']) { $stats[$pid]['pwd']++; $cats[] = 'PWD'; }
    if ($r['is_4ps']) $stats[$pid]['4ps']++;
    if ($r['is_solo_parent']) { $stats[$pid]['solo_parent']++; $cats[] = 'Solo parent'; }
    if ($senior || $r['is_pwd'] || $r['is_solo_parent']) {
        // Compact rows: a large barangay has thousands of these points
        $vulnerable[] = [$pid, ($alone || $r['is_pwd']) ? 1 : 0, implode(', ', $cats), $showNames ? $r['first_name'] . ' ' . $r['last_name'] : null];
    }
}

// Blotter: counts for everyone with gis.view; exact points (no names) for the heat layer
$blotterPts = [];
foreach ($db->query("SELECT purok_id, incident_type, lat, lng, DATE(incident_date) d FROM blotter_records WHERE incident_date >= DATE_SUB(NOW(), INTERVAL 1 YEAR)") as $b) {
    if (isset($stats[$b['purok_id']])) $stats[$b['purok_id']]['blotter']++;
    $blotterPts[] = ['purok_id' => (int)$b['purok_id'], 'lat' => $b['lat'] ? (float)$b['lat'] : null, 'lng' => $b['lng'] ? (float)$b['lng'] : null,
                     'type' => can('blotter.view') ? $b['incident_type'] : null, 'date' => can('blotter.view') ? $b['d'] : null];
}

$events = $db->query("SELECT * FROM aid_events ORDER BY event_date DESC, id DESC LIMIT 20")->fetchAll();
$coverage = [];
foreach ($events as $ev) $coverage[$ev['id']] = ['name' => $ev['name'], 'rows' => aidCoverage($ev)];

$data = [];
foreach ($puroks as $p) $data[] = $p + $stats[$p['id']];
$totPop = array_sum(array_column($data, 'population'));
logAudit('VIEW', 'GIS', 'Opened GIS map' . (can('gis.sensitive') ? ' (with vulnerable resident names)' : ''));
?>

<div class="page-head">
  <div>
    <h1 class="page-title">GIS &amp; Purok Heatmap</h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0"><li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li><li class="breadcrumb-item active">GIS Map</li></ol></nav>
  </div>
  <?php if (can('gis.edit')): ?>
  <div class="d-flex gap-2">
    <button class="btn btn-outline-secondary btn-sm" id="editBtn"><i class="fas fa-location-crosshairs"></i>Edit purok locations</button>
    <button class="btn btn-outline-secondary btn-sm" id="centerBtn"><i class="fas fa-crosshairs"></i>Save view as default</button>
  </div>
  <?php endif; ?>
</div>

<?php $unplacedList = array_values(array_filter($puroks, fn($p) => $p['lat'] === null || $p['lng'] === null)); $unplaced = count($unplacedList); ?>
<?php if ($unplaced): ?>
<div class="alert alert-warning gis-unplaced" role="status">
  <i class="fas fa-triangle-exclamation gis-unplaced-icon" aria-hidden="true"></i>
  <div class="gis-unplaced-body">
    <p class="mb-2"><strong><?= $unplaced ?> of <?= count($puroks) ?> puroks</strong> have no map location yet. They are drawn with dashed outlines in a placeholder ring around the barangay center, so their positions on this map are not real until you place them.</p>
    <div class="gis-unplaced-label" id="unplacedLabel">Not yet placed<?= can('puroks.manage') ? ' (click one to set its location)' : '' ?>:</div>
    <ul class="gis-purok-chips" aria-labelledby="unplacedLabel">
      <?php foreach ($unplacedList as $up): ?>
      <li><?php if (can('puroks.manage')): ?><a class="gis-purok-chip" href="<?= BASE_URL ?>admin/puroks.php?action=edit&amp;id=<?= (int)$up['id'] ?>" title="Set the map location of <?= htmlspecialchars($up['name']) ?>"><i class="fas fa-location-dot" aria-hidden="true"></i><?= htmlspecialchars($up['name']) ?></a><?php else: ?><span class="gis-purok-chip"><i class="fas fa-location-dot" aria-hidden="true"></i><?= htmlspecialchars($up['name']) ?></span><?php endif; ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php if (can('gis.edit')): ?><button type="button" class="btn btn-sm btn-primary gis-unplaced-action" id="placeNowBtn"><i class="fas fa-location-crosshairs" aria-hidden="true"></i>Place puroks now</button><?php endif; ?>
</div>
<?php endif; ?>

<div class="alert alert-info d-none" id="editHint"><i class="fas fa-hand-pointer me-1"></i>Switch to <strong>Satellite</strong> (top right of the map), then drag each purok marker onto the center of its houses. Changes save automatically. Click "Done editing" when finished.</div>

<div class="row g-3">
  <div class="col-xl-8 col-xxl-9">
    <div class="card">
      <div class="card-body p-0 position-relative">
        <div class="gis-toolbar">
          <div class="gis-layers" role="group" aria-label="Map layer" id="layerBtns">
            <button type="button" class="gis-layer active" data-layer="density" aria-pressed="true"><i class="fas fa-users" aria-hidden="true"></i>Population</button>
            <button type="button" class="gis-layer" data-layer="vulnerable" aria-pressed="false"><i class="fas fa-heart-pulse" aria-hidden="true"></i>Vulnerable</button>
            <button type="button" class="gis-layer" data-layer="blotter" aria-pressed="false"><i class="fas fa-scale-balanced" aria-hidden="true"></i>Blotter hotspots</button>
            <button type="button" class="gis-layer" data-layer="aid" aria-pressed="false"><i class="fas fa-box-open" aria-hidden="true"></i>Aid coverage</button>
          </div>
          <select id="aidEvent" class="form-select form-select-sm d-none" style="max-width:260px;">
            <?php foreach ($events as $ev): ?><option value="<?= $ev['id'] ?>"><?= htmlspecialchars($ev['name']) ?></option><?php endforeach; ?>
            <?php if (!$events): ?><option value="">No aid events yet</option><?php endif; ?>
          </select>
        </div>
        <div id="gisMap" class="gis-map" style="height:620px;"></div>
        <div class="gis-legend" id="legend"></div>
      </div>
    </div>
  </div>
  <div class="col-xl-4 col-xxl-3">
    <div class="card" id="gisSideTabs">
      <div class="card-header">
        <ul class="nav nav-tabs w-100" role="tablist" aria-label="Side panel">
          <li class="nav-item flex-fill" role="presentation">
            <button type="button" class="nav-link w-100 active" id="tab-emergency" role="tab"
                    data-tab="emergency" aria-controls="panel-emergency" aria-selected="true"><i class="fas fa-life-ring" aria-hidden="true"></i>Emergency planning</button>
          </li>
          <li class="nav-item flex-fill" role="presentation">
            <button type="button" class="nav-link w-100" id="tab-purok" role="tab"
                    data-tab="purok" aria-controls="panel-purok" aria-selected="false" tabindex="-1"><i class="fas fa-map-location-dot" aria-hidden="true"></i>By purok</button>
          </li>
        </ul>
      </div>

      <!-- Tab: Emergency planning -->
      <div class="card-body" id="panel-emergency" role="tabpanel" aria-labelledby="tab-emergency">
        <p class="form-text mt-0 mb-3">Active residents, last 12 months of incidents</p>
        <dl class="detail-grid" style="grid-template-columns:1fr 1fr;gap:12px;">
          <div><dt>Population</dt><dd class="fw-600"><?= number_format($totPop) ?></dd></div>
          <div><dt>Households</dt><dd class="fw-600"><?= number_format(array_sum(array_column($data, 'households'))) ?></dd></div>
          <div><dt>Seniors</dt><dd class="fw-600"><?= array_sum(array_column($data, 'senior')) ?></dd></div>
          <div><dt>Seniors living alone</dt><dd class="fw-600 text-danger"><?= array_sum(array_column($data, 'senior_alone')) ?></dd></div>
          <div><dt>PWD</dt><dd class="fw-600"><?= array_sum(array_column($data, 'pwd')) ?></dd></div>
          <div><dt>Solo parents</dt><dd class="fw-600"><?= array_sum(array_column($data, 'solo_parent')) ?></dd></div>
          <div class="span-2"><dt>Blotter incidents (12 mo.)</dt><dd class="fw-600"><?= array_sum(array_column($data, 'blotter')) ?></dd></div>
        </dl>
        <?php if (!can('gis.sensitive')): ?><div class="form-text mt-3"><i class="fas fa-lock"></i> Names are hidden for your role (RA 10173). Only counts are shown.</div><?php endif; ?>
      </div>

      <!-- Tab: By purok (hidden until selected) -->
      <div class="card-body p-0" id="panel-purok" role="tabpanel" aria-labelledby="tab-purok" hidden>
        <table class="table mb-0 gis-purok-table">
          <thead><tr><th>Purok</th><th class="text-end num" title="Population">Pop.</th><th class="text-end num" title="Seniors living alone + PWD">Vuln.</th><th class="text-end num" title="Blotter incidents (12 mo.)">Blotter</th></tr></thead>
          <tbody>
            <?php foreach ($data as $d): ?>
            <tr class="purok-row" data-id="<?= $d['id'] ?>" style="cursor:pointer;">
              <td class="fw-600"><?= htmlspecialchars($d['name']) ?><?= !$d['lat'] ? ' <i class="fas fa-circle-exclamation text-warning" title="Location not set yet  -  set it in Puroks → Edit"></i>' : '' ?></td>
              <td class="text-end tabular"><?= $d['population'] ?></td>
              <td class="text-end tabular"><?= $d['senior_alone'] + $d['pwd'] ?></td>
              <td class="text-end tabular"><?= $d['blotter'] ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<!-- Side panel tabs: show only the active tab's panel -->
<script>
(function () {
  const root = document.getElementById('gisSideTabs');
  if (!root) return;
  const tabs = Array.from(root.querySelectorAll('[role="tab"]'));
  const KEY  = 'gis.sideTab';

  function activate(name, focus) {
    tabs.forEach(tab => {
      const on = tab.dataset.tab === name;
      tab.classList.toggle('active', on);
      tab.setAttribute('aria-selected', on);
      tab.tabIndex = on ? 0 : -1;
      document.getElementById(tab.getAttribute('aria-controls')).hidden = !on;
      if (on && focus) tab.focus();
    });
    try { sessionStorage.setItem(KEY, name); } catch (e) {}
  }

  tabs.forEach((tab, i) => {
    tab.addEventListener('click', () => activate(tab.dataset.tab));
    // Arrow keys move between tabs (standard tablist keyboard behaviour)
    tab.addEventListener('keydown', e => {
      if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
      e.preventDefault();
      const next = tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
      activate(next.dataset.tab, true);
    });
  });

  // Reopen the tab last used in this browser session
  let saved = null;
  try { saved = sessionStorage.getItem(KEY); } catch (e) {}
  if (saved && tabs.some(t => t.dataset.tab === saved)) activate(saved);
})();
</script>

<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/leaflet/leaflet.css">
<script src="<?= BASE_URL ?>assets/vendor/leaflet/leaflet.js"></script>
<script src="<?= BASE_URL ?>assets/vendor/leaflet/leaflet-heat.js"></script>
<script src="<?= asset('assets/js/gis.js') ?>"></script>
<script>
(function () {
  const G = DocuNestGIS, esc = G.esc;
  const center = <?= json_encode(gisCenter()) ?>;
  const puroks = G.placePuroks(<?= json_encode($data) ?>, center);
  const byId = Object.fromEntries(puroks.map(p => [p.id, p]));
  const vulnerable = <?= json_encode($vulnerable) ?>;
  const blotter = <?= json_encode($blotterPts) ?>;
  const coverage = <?= json_encode($coverage) ?>;
  const CSRF = <?= json_encode(generateCsrfToken()) ?>;
  const map = G.baseMap('gisMap', center);
  const layers = {}; let active = 'density';

  // Deterministic jitter so individual points stay near their purok without revealing homes
  const jitter = (p, i, spread) => { const a = (i * 137.508) * Math.PI / 180, r = spread * Math.sqrt((i % 23 + 1) / 23); return [p.lat + r * Math.sin(a), p.lng + r * Math.cos(a) * 1.15]; };

  function build() {
    // Population density: graduated circles
    const maxPop = Math.max(1, ...puroks.map(p => p.population));
    layers.density = L.featureGroup(puroks.map(p => L.circle([p.lat, p.lng], {
      radius: 70 + 260 * Math.sqrt(p.population / maxPop), color: '#1E3A8A', weight: 1.5,
      fillColor: G.densityColor(p.population / maxPop), fillOpacity: p.approx ? .3 : .6,
      dashArray: p.approx ? '6 5' : null
    }).bindPopup(`<b>${esc(p.name)}</b>${p.description ? '<br><span class="text-muted">' + esc(p.description) + '</span>' : ''}<hr class="my-1">Population <b>${p.population}</b><br>Households <b>${p.households}</b><br>Seniors ${p.senior} · PWD ${p.pwd} · 4Ps ${p['4ps']}${p.approx ? '<br><i class="text-warning">Approximate location  -  set it in Puroks → Edit</i>' : ''}`)));

    // Vulnerable residents (individual points, jittered around purok). Drawn on a canvas,
    // which stays smooth with thousands of points where SVG markers would not.
    const counters = {}, canvas = L.canvas({ padding: 0.5 });
    layers.vulnerable = L.featureGroup(vulnerable.map(([purokId, high, cats, name]) => {
      const p = byId[purokId]; if (!p) return null;
      counters[p.id] = (counters[p.id] || 0) + 1;
      return L.circleMarker(jitter(p, counters[p.id], 0.0016), {
        renderer: canvas, radius: high ? 7 : 5, color: '#fff', weight: 1.5,
        fillColor: high ? '#b42318' : '#f79009', fillOpacity: .95
      }).bindPopup(() => `${name ? '<b>' + esc(name) + '</b><br>' : ''}${esc(cats)}<br><span class="text-muted">${esc(p.name)}</span>`);
    }).filter(Boolean));

    // Blotter hotspots: heat layer (exact coordinates when recorded, else purok)
    const bc = {};
    const heat = blotter.map(b => { const p = byId[b.purok_id]; if (b.lat) return [b.lat, b.lng, 1]; if (!p) return null; bc[p.id] = (bc[p.id] || 0) + 1; const j = jitter(p, bc[p.id], 0.0012); return [j[0], j[1], 1]; }).filter(Boolean);
    const maxB = Math.max(1, ...puroks.map(p => p.blotter));
    layers.blotter = L.featureGroup([
      L.heatLayer(heat, { radius: 38, blur: 28, maxZoom: 17, gradient: { .3: '#fde68a', .6: '#f97316', 1: '#b91c1c' } }),
      ...puroks.filter(p => p.blotter).map(p => L.circleMarker([p.lat, p.lng], { radius: 6 + 10 * p.blotter / maxB, color: '#7f1d1d', weight: 1, fillColor: '#dc2626', fillOpacity: .15 })
        .bindPopup(`<b>${esc(p.name)}</b><br>${p.blotter} incident${p.blotter === 1 ? '' : 's'} in the last 12 months`))
    ]);
  }

  function aidLayer(eventId) {
    const cov = coverage[eventId]; if (!cov) return L.featureGroup();
    const max = Math.max(1, ...cov.rows.map(r => r.eligible));
    return L.featureGroup(cov.rows.map(r => { const p = byId[r.id]; return p && L.circle([p.lat, p.lng], {
      radius: 70 + 240 * Math.sqrt(r.eligible / max), color: G.pctColor(r.pct), weight: 2, fillColor: G.pctColor(r.pct), fillOpacity: .5
    }).bindPopup(`<b>${esc(p.name)}</b><br>${r.served} of ${r.eligible} served (${r.pct}%)`); }).filter(Boolean));
  }

  const legends = {
    density: '<b>Population density</b><div class="lg-scale"><span style="background:#DBE4F7"></span><span style="background:#A9BCE8"></span><span style="background:#6F8ED6"></span><span style="background:#2F52B8"></span><span style="background:#1E3A8A"></span></div><div class="lg-ends"><span>Low</span><span>High</span></div>',
    vulnerable: '<b>Vulnerable residents</b><div><span class="lg-dot" style="background:#b42318"></span>Senior living alone / PWD</div><div><span class="lg-dot" style="background:#f79009"></span>Senior / solo parent</div><div class="lg-note">Points are placed near the purok, not at homes.</div>',
    blotter: '<b>Blotter hotspots</b><div class="lg-scale"><span style="background:#fde68a"></span><span style="background:#f97316"></span><span style="background:#b91c1c"></span></div><div class="lg-ends"><span>Few</span><span>Many</span></div>',
    aid: '<b>Aid coverage</b><div class="lg-scale"><span style="background:hsl(0,72%,42%)"></span><span style="background:hsl(60,72%,42%)"></span><span style="background:hsl(120,72%,42%)"></span></div><div class="lg-ends"><span>Not reached</span><span>Served</span></div>',
  };

  let labels = puroks.map(p => G.label(map, p, p.approx ? p.name + ' · not placed' : p.name));
  function show(name) {
    active = name;
    Object.values(layers).forEach(l => map.removeLayer(l));
    if (name === 'aid') layers.aid = aidLayer(document.getElementById('aidEvent').value);
    layers[name].addTo(map);
    document.getElementById('legend').innerHTML = legends[name];
    document.getElementById('aidEvent').classList.toggle('d-none', name !== 'aid');
    document.querySelectorAll('#layerBtns button').forEach(b => { const on = b.dataset.layer === name; b.classList.toggle('active', on); b.setAttribute('aria-pressed', on); });
  }
  build();
  const bounds = L.latLngBounds(puroks.map(p => [p.lat, p.lng]));
  if (puroks.some(p => !p.approx)) map.fitBounds(bounds.pad(0.2));
  show('density');
  document.querySelectorAll('#layerBtns button').forEach(b => b.addEventListener('click', () => show(b.dataset.layer)));
  document.getElementById('aidEvent').addEventListener('change', () => show('aid'));
  document.querySelectorAll('.purok-row').forEach(tr => tr.addEventListener('click', () => { const p = byId[tr.dataset.id]; map.setView([p.lat, p.lng], 17); }));

  // ── Edit mode: drag purok markers ─────────────────────
  const editBtn = document.getElementById('editBtn');
  let editing = false, handles = [];
  const post = (data) => fetch(location.pathname, { method: 'POST', body: new URLSearchParams(Object.assign({ csrf_token: CSRF }, data)) }).then(r => r.json());
  if (editBtn) editBtn.addEventListener('click', () => {
    editing = !editing;
    editBtn.innerHTML = editing ? '<i class="fas fa-check"></i>Done editing' : '<i class="fas fa-location-crosshairs"></i>Edit purok locations';
    document.getElementById('editHint').classList.toggle('d-none', !editing);
    if (!editing) { location.reload(); return; }
    handles = puroks.map(p => {
      const m = L.marker([p.lat, p.lng], { draggable: true, title: p.name }).addTo(map).bindTooltip(p.name, { permanent: true, direction: 'top', offset: [0, -30] });
      m.on('dragend', async () => { const ll = m.getLatLng(); const r = await post({ do: 'purok', id: p.id, lat: ll.lat.toFixed(7), lng: ll.lng.toFixed(7) }); m.setTooltipContent(p.name + (r.ok ? ' ✓' : ' (not saved)')); });
      return m;
    });
  });
  const placeNow = document.getElementById('placeNowBtn');
  if (placeNow && editBtn) placeNow.addEventListener('click', () => {
    if (!editing) editBtn.click();
    document.getElementById('gisMap').scrollIntoView({ behavior: 'smooth', block: 'center' });
  });
  const centerBtn = document.getElementById('centerBtn');
  if (centerBtn) centerBtn.addEventListener('click', async () => {
    const c = map.getCenter();
    const r = await post({ do: 'center', lat: c.lat.toFixed(7), lng: c.lng.toFixed(7), zoom: map.getZoom() });
    centerBtn.innerHTML = r.ok ? '<i class="fas fa-check"></i>Default view saved' : 'Could not save';
  });
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
