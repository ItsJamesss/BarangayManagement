<?php
/**
 * DocuNest - Purok Management
 */
$page_title = 'Puroks';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/gis.php';

$db     = getDB();
$action = $_GET['action'] ?? 'list';
$id     = (int)($_GET['id'] ?? 0);
$csrf   = $_GET['csrf'] ?? '';

// ── DELETE ────────────────────────────────────────────────
if ($action === 'delete' && $id && verifyCsrfToken($csrf)) {
    try {
        // Check if purok has residents or households
        $resCount = $db->prepare("SELECT COUNT(*) FROM residents WHERE purok_id=:id AND status != 'inactive'");
        $resCount->execute([':id' => $id]);
        $hhCount  = $db->prepare("SELECT COUNT(*) FROM households WHERE purok_id=:id AND status='active'");
        $hhCount->execute([':id' => $id]);

        if ($resCount->fetchColumn() > 0 || $hhCount->fetchColumn() > 0) {
            setFlash('error', 'Cannot delete this Purok because it has active residents or households. Reassign them first.');
        } else {
            $db->prepare("DELETE FROM puroks WHERE id=:id")->execute([':id' => $id]);
            logAudit('DELETE', 'Puroks', 'Deleted purok ID: ' . $id, $id);
            setFlash('success', 'Purok deleted successfully.');
        }
    } catch (Exception $e) { setFlash('error', 'Delete failed: ' . $e->getMessage()); }
    redirect(BASE_URL . 'admin/puroks.php');
}

// ── POST ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('error', 'Security token invalid.');
        redirect(BASE_URL . 'admin/puroks.php');
    }

    $postAction  = $_POST['form_action'] ?? 'add';
    $postId      = (int)($_POST['purok_id'] ?? 0);
    $name        = sanitize($_POST['name'] ?? '');
    $description = sanitize($_POST['description'] ?? '');
    $backUrl     = BASE_URL . 'admin/puroks.php?action=' . ($postAction === 'edit' ? 'edit&id='.$postId : 'add');

    if (empty($name)) {
        setFlash('error', 'Purok name is required.');
        redirect($backUrl);
    }

    // Map location: "lat, lng" as copied from Google Maps (blank = not set)
    $lat = $lng = null;
    $coords = trim($_POST['coords'] ?? '');
    if ($coords !== '') {
        if (!preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*[,\s]\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', $coords, $m)
            || abs((float)$m[1]) > 90 || abs((float)$m[2]) > 180) {
            setFlash('error', 'Map location must be latitude, longitude — for example 8.0406, 126.4120.');
            redirect($backUrl);
        }
        $lat = round((float)$m[1], 7);
        $lng = round((float)$m[2], 7);
    }

    try {
        if ($postAction === 'add') {
            $stmt = $db->prepare("INSERT INTO puroks (name, description, lat, lng, created_by, created_at) VALUES (:name, :desc, :lat, :lng, :by, NOW())");
            $stmt->execute([':name'=>$name, ':desc'=>$description ?: null, ':lat'=>$lat, ':lng'=>$lng, ':by'=>$currentUser['id']]);
            logAudit('CREATE', 'Puroks', 'Added purok: ' . $name, $db->lastInsertId());
            setFlash('success', 'Purok added successfully.');
        } else {
            $stmt = $db->prepare("UPDATE puroks SET name=:name, description=:desc, lat=:lat, lng=:lng WHERE id=:id");
            $stmt->execute([':name'=>$name, ':desc'=>$description ?: null, ':lat'=>$lat, ':lng'=>$lng, ':id'=>$postId]);
            logAudit('UPDATE', 'Puroks', 'Updated purok ID: '.$postId, $postId);
            setFlash('success', 'Purok updated successfully.');
        }
    } catch (Exception $e) { setFlash('error', 'Operation failed: '.$e->getMessage()); }
    redirect(BASE_URL . 'admin/puroks.php');
}

// Load purok for edit
$purok = null;
if ($action === 'edit' && $id) {
    $stmt = $db->prepare("SELECT * FROM puroks WHERE id=:id");
    $stmt->execute([':id'=>$id]);
    $purok = $stmt->fetch();
    if (!$purok) { setFlash('error','Purok not found.'); redirect(BASE_URL . 'admin/puroks.php'); }
}

// Other puroks already placed, shown on the form map for reference
$placedPuroks = [];
if (in_array($action, ['add', 'edit'])) {
    $st = $db->prepare("SELECT name, lat, lng FROM puroks WHERE lat IS NOT NULL AND lng IS NOT NULL AND id <> :id");
    $st->execute([':id' => $id]);
    foreach ($st as $r) $placedPuroks[] = ['name' => $r['name'], 'lat' => (float)$r['lat'], 'lng' => (float)$r['lng']];
}

// Load list with counts
$puroks = [];
if ($action === 'list') {
    $puroks = $db->query(
        "SELECT p.*,
         (SELECT COUNT(*) FROM residents r WHERE r.purok_id=p.id AND r.status='active') as resident_count,
         (SELECT COUNT(*) FROM households h WHERE h.purok_id=p.id AND h.status='active') as household_count,
         u.name as creator_name
         FROM puroks p
         LEFT JOIN users u ON p.created_by=u.id
         ORDER BY p.name"
    )->fetchAll();
}
?>

<div class="page-head">
  <div>
    <h1 class="page-title">
      <?= $action === 'add' ? 'Add Purok' : ($action === 'edit' ? 'Edit Purok' : 'Puroks') ?>
    </h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0">
      <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
      <li class="breadcrumb-item <?= $action === 'list' ? 'active' : '' ?>">
        <?php if ($action !== 'list'): ?><a href="<?= BASE_URL ?>admin/puroks.php">Puroks</a><?php else: ?>Puroks<?php endif; ?>
      </li>
      <?php if ($action !== 'list'): ?><li class="breadcrumb-item active"><?= ucfirst($action) ?></li><?php endif; ?>
    </ol></nav>
  </div>
  <?php if ($action === 'list'): ?>
    <a href="<?= BASE_URL ?>admin/puroks.php?action=add" class="btn btn-primary btn-sm"><i class="fas fa-plus me-1"></i>Add Purok</a>
  <?php else: ?>
    <a href="<?= BASE_URL ?>admin/puroks.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-arrow-left me-1"></i>Back</a>
  <?php endif; ?>
</div>

<?php if ($action === 'list'): ?>
<div class="card">
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-hover datatable mb-0">
        <thead><tr><th>#</th><th>Name</th><th>Description</th><th class="text-end">Residents</th><th class="text-end">Households</th><th>Map</th><th>Created By</th><th>Date</th><th class="no-print text-end">Actions</th></tr></thead>
        <tbody>
          <?php foreach ($puroks as $i => $p): ?>
          <tr>
            <td><?= $i+1 ?></td>
            <td class="fw-semibold text-nowrap"><?= htmlspecialchars($p['name']) ?></td>
            <td class="text-secondary"><?= htmlspecialchars($p['description'] ?? 'N/A') ?></td>
            <td class="text-end"><span class="count<?= $p['resident_count'] ? '' : ' is-zero' ?>"><?= number_format($p['resident_count']) ?></span></td>
            <td class="text-end"><span class="count<?= $p['household_count'] ? '' : ' is-zero' ?>"><?= number_format($p['household_count']) ?></span></td>
            <td class="text-nowrap"><?= $p['lat'] !== null
                  ? '<span class="status-chip is-ok" title="' . htmlspecialchars($p['lat'] . ', ' . $p['lng']) . '"><i class="fas fa-location-dot" aria-hidden="true"></i>Set</span>'
                  : '<span class="status-chip is-warn"><i class="fas fa-circle-exclamation" aria-hidden="true"></i>Not set</span>' ?></td>
            <td class="text-muted text-nowrap"><?= htmlspecialchars($p['creator_name'] ?? 'System') ?></td>
            <td class="text-muted text-nowrap" data-order="<?= htmlspecialchars($p['created_at']) ?>"><?= formatDate($p['created_at']) ?></td>
            <td class="no-print text-end">
              <div class="row-actions">
                <a href="<?= BASE_URL ?>admin/puroks.php?action=edit&id=<?= $p['id'] ?>" class="btn btn-warning btn-icon" title="Edit <?= htmlspecialchars($p['name']) ?>" aria-label="Edit <?= htmlspecialchars($p['name']) ?>"><i class="fas fa-pen" aria-hidden="true"></i></a>
                <a href="<?= BASE_URL ?>admin/puroks.php?action=delete&id=<?= $p['id'] ?>&csrf=<?= generateCsrfToken() ?>"
                   class="btn btn-danger btn-icon" data-confirm-delete="<?= htmlspecialchars($p['name']) ?>" title="Delete <?= htmlspecialchars($p['name']) ?>" aria-label="Delete <?= htmlspecialchars($p['name']) ?>"><i class="fas fa-trash" aria-hidden="true"></i></a>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($puroks)): ?>
          <tr><td colspan="9" class="text-center text-muted py-4">No puroks found</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php elseif (in_array($action, ['add','edit'])): ?>
<div class="card">
  <div class="card-header"><i class="fas fa-<?= $action==='add'?'plus':'edit' ?> me-2 text-primary"></i><?= ucfirst($action) ?> Purok</div>
  <div class="card-body">
    <form method="POST" data-loading>
      <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
      <input type="hidden" name="form_action" value="<?= $action ?>">
      <?php if ($action === 'edit'): ?><input type="hidden" name="purok_id" value="<?= $id ?>"><?php endif; ?>
      <div class="mb-3">
        <label class="form-label">Purok Name *</label>
        <input type="text" name="name" class="form-control" value="<?= htmlspecialchars($purok['name'] ?? '') ?>" required placeholder="e.g. Purok 1">
      </div>
      <div class="mb-4">
        <label class="form-label">Description</label>
        <textarea name="description" class="form-control" rows="3" placeholder="Optional description"><?= htmlspecialchars($purok['description'] ?? '') ?></textarea>
      </div>
      <div class="mb-4">
        <label class="form-label" for="purokCoords">Map location</label>
        <div class="input-group">
          <span class="input-group-text"><i class="fas fa-location-dot"></i></span>
          <input type="text" name="coords" id="purokCoords" class="form-control" inputmode="decimal" autocomplete="off"
                 placeholder="e.g. 8.0406, 126.4120"
                 value="<?= isset($purok['lat']) && $purok['lat'] !== null ? htmlspecialchars((float)$purok['lat'] . ', ' . (float)$purok['lng']) : '' ?>">
          <button type="button" class="btn btn-outline-secondary" id="clearCoords">Clear</button>
        </div>
        <div class="form-text">
          Click the map to drop the pin at the purok's center, then drag it to fine-tune.
          Or in Google Maps, right-click the spot, click the coordinates to copy them, and paste them here.
          Leave blank if unknown.
        </div>
        <div id="purokMap" class="gis-map mt-2" style="height:360px;border-radius:8px;border:1px solid var(--border);"></div>
      </div>
      <button type="submit" class="btn btn-primary"><i class="fas fa-save me-2"></i>Save</button>
      <a href="<?= BASE_URL ?>admin/puroks.php" class="btn btn-outline-secondary ms-2">Cancel</a>
    </form>
  </div>
</div>

<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/leaflet/leaflet.css">
<script src="<?= BASE_URL ?>assets/vendor/leaflet/leaflet.js"></script>
<script src="<?= asset('assets/js/gis.js') ?>"></script>
<script>
(function () {
  const input = document.getElementById('purokCoords');
  if (!input || !window.DocuNestGIS) return;
  const G = DocuNestGIS;
  const map = G.baseMap('purokMap', <?= json_encode(gisCenter()) ?>);

  // Puroks already placed, for reference
  <?= json_encode($placedPuroks) ?>.forEach(p => {
    L.circleMarker([p.lat, p.lng], { radius: 5, color: '#64748b', weight: 1, fillOpacity: .5 }).addTo(map);
    G.label(map, p, p.name);
  });

  let pin = null;
  const parse = v => {
    const m = String(v).match(/^\s*(-?\d{1,2}(?:\.\d+)?)\s*[,\s]\s*(-?\d{1,3}(?:\.\d+)?)\s*$/);
    return m ? L.latLng(parseFloat(m[1]), parseFloat(m[2])) : null;
  };
  const write = ll => { input.value = ll.lat.toFixed(7) + ', ' + ll.lng.toFixed(7); input.classList.remove('is-invalid'); };
  function place(ll, pan) {
    if (!pin) {
      pin = L.marker(ll, { draggable: true, title: 'Purok center' }).addTo(map);
      pin.on('dragend', () => write(pin.getLatLng()));
    } else pin.setLatLng(ll);
    if (pan) map.setView(ll, Math.max(map.getZoom(), 17));
  }
  function clearPin() { if (pin) { map.removeLayer(pin); pin = null; } }

  const start = parse(input.value);
  if (start) place(start, true);

  map.on('click', e => { place(e.latlng, false); write(e.latlng); });
  input.addEventListener('change', () => {
    const v = input.value.trim();
    if (!v) { clearPin(); input.classList.remove('is-invalid'); return; }
    const ll = parse(v);
    input.classList.toggle('is-invalid', !ll);
    if (ll) place(ll, true);
  });
  document.getElementById('clearCoords').addEventListener('click', () => {
    input.value = ''; input.classList.remove('is-invalid'); clearPin();
  });
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
