<?php
/**
 * DocuNest - System Settings (Admin Only)
 */
$page_title = 'Settings';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/certificates.php';

requireAdmin();

$db      = getDB();
$section = sanitize($_GET['section'] ?? 'barangay');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('error','Security token invalid.');
        redirect(BASE_URL . 'admin/settings.php?section=' . $section);
    }

    $postSection = $_POST['form_section'] ?? 'barangay';

    if ($postSection === 'barangay') {
        $keys = ['barangay_name','municipality','province','contact_number','email','captain_name'];
        try {
            foreach ($keys as $key) {
                $val = sanitize($_POST[$key] ?? '');
                $stmt = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (:k,:v) ON DUPLICATE KEY UPDATE setting_value=:v2");
                $stmt->execute([':k'=>$key,':v'=>$val,':v2'=>$val]);
            }
            logAudit('UPDATE','Settings','Updated barangay information');
            setFlash('success','Barangay information updated.');
        } catch (Exception $e) { setFlash('error','Update failed: '.$e->getMessage()); }
    }

    elseif ($postSection === 'system') {
        $keys = ['system_name','session_timeout'];
        try {
            foreach ($keys as $key) {
                $val = sanitize($_POST[$key] ?? '');
                $stmt = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (:k,:v) ON DUPLICATE KEY UPDATE setting_value=:v2");
                $stmt->execute([':k'=>$key,':v'=>$val,':v2'=>$val]);
            }
            logAudit('UPDATE','Settings','Updated system preferences');
            setFlash('success','System preferences updated.');
        } catch (Exception $e) { setFlash('error','Update failed: '.$e->getMessage()); }
    }

    elseif ($postSection === 'certificates') {
        try {
            $vals = [];
            foreach (array_keys(certificateTypes()) as $k) {
                $vals['fee_' . $k] = (string)max(0, round((float)($_POST['fee_' . $k] ?? 0), 2));
            }
            foreach (['officer_of_day_name','officer_of_day_title','ftj_witness_name','ftj_witness_title'] as $k) {
                $vals[$k] = mb_substr(trim($_POST[$k] ?? ''), 0, 150);
            }
            // Maya online payments (demonstration only, no keys needed)
            $vals['maya_enabled'] = !empty($_POST['maya_enabled']) ? '1' : '0';
            // PayMongo online payments (demonstration only, no keys needed)
            $vals['paymongo_enabled'] = !empty($_POST['paymongo_enabled']) ? '1' : '0';
            $stmt = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (:k,:v) ON DUPLICATE KEY UPDATE setting_value=:v2");
            foreach ($vals as $k => $v) $stmt->execute([':k'=>$k, ':v'=>$v, ':v2'=>$v]);
            logAudit('UPDATE','Settings','Updated certificate settings');
            setFlash('success','Certificate settings updated.');
        } catch (Exception $e) { setFlash('error','Update failed: '.$e->getMessage()); }
    }

    elseif ($postSection === 'logo') {
        $logoType = sanitize($_POST['logo_type'] ?? 'barangay_logo');
        // Only allow these two keys
        $logoFields = ['barangay_logo' => 'logo', 'municipality_logo' => 'logo2', 'national_logo' => 'logo3'];
        if (!isset($logoFields[$logoType])) {
            $logoType = 'barangay_logo';
        }
        $fileField = $logoFields[$logoType];
        if (!empty($_FILES[$fileField]['name'])) {
            $filename = uploadFile($_FILES[$fileField], 'logos');
            if ($filename) {
                $stmt = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (:k,:v) ON DUPLICATE KEY UPDATE setting_value=:v2");
                $stmt->execute([':k'=>$logoType,':v'=>$filename,':v2'=>$filename]);
                $label = ['barangay_logo' => 'barangay', 'municipality_logo' => 'municipality', 'national_logo' => 'Bagong Pilipinas'][$logoType];
                logAudit('UPDATE','Settings','Updated ' . $label . ' logo');
                setFlash('success', ucfirst($label) . ' logo updated successfully.');
            } else {
                setFlash('error','Logo upload failed. Use JPG/PNG under 5MB.');
            }
        } else {
            setFlash('warning','No file selected.');
        }
    }

    elseif ($postSection === 'password') {
        $oldPass  = $_POST['old_password'] ?? '';
        $newPass  = $_POST['new_password'] ?? '';
        $confPass = $_POST['confirm_password'] ?? '';

        $stmt = $db->prepare("SELECT password FROM users WHERE id=:id");
        $stmt->execute([':id'=>$currentUser['id']]);
        $userRow = $stmt->fetch();

        if (!password_verify($oldPass, $userRow['password'])) {
            setFlash('error','Current password is incorrect.');
        } elseif (strlen($newPass) < 8) {
            setFlash('error','New password must be at least 8 characters.');
        } elseif ($newPass !== $confPass) {
            setFlash('error','New passwords do not match.');
        } else {
            $hashed = password_hash($newPass, PASSWORD_BCRYPT);
            $db->prepare("UPDATE users SET password=:p WHERE id=:id")->execute([':p'=>$hashed,':id'=>$currentUser['id']]);
            logAudit('UPDATE','Settings','Changed admin password');
            setFlash('success','Password changed successfully.');
        }
    }

    redirect(BASE_URL . 'admin/settings.php?section=' . $postSection);
}

$s         = getSettings(); // re-fetch after update
$logoPath  = !empty($s['barangay_logo'])      ? UPLOAD_URL . 'logos/' . $s['barangay_logo']      : null;
$logo2Path = !empty($s['municipality_logo'])  ? UPLOAD_URL . 'logos/' . $s['municipality_logo']  : null;
$logo3Path = !empty($s['national_logo'])      ? UPLOAD_URL . 'logos/' . $s['national_logo']      : null;
?>

<div class="page-head">
  <div>
    <h1 class="page-title">System Settings</h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0">
      <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
      <li class="breadcrumb-item active">Settings</li>
    </ol></nav>
  </div>
</div>

<div class="row g-4">
  <!-- Sidebar nav -->
  <div class="col-lg-3">
    <div class="card">
      <div class="card-body p-2">
        <nav class="nav flex-column settings-nav">
          <?php $navItems = [
            'barangay' => ['icon'=>'fa-building-columns','label'=>'Barangay Information'],
            'system'   => ['icon'=>'fa-sliders','label'=>'System Preferences'],
            'logo'     => ['icon'=>'fa-image','label'=>'Logos & Seals'],
            'certificates' => ['icon'=>'fa-file-signature','label'=>'Certificates'],
            'password' => ['icon'=>'fa-lock','label'=>'Change Password'],
          ];
          foreach ($navItems as $key => $nav): ?>
          <a href="?section=<?= $key ?>"
             class="nav-link d-flex align-items-center gap-2 rounded mb-1 <?= $section === $key ? 'active bg-primary text-white' : 'text-dark' ?>">
            <i class="fas <?= $nav['icon'] ?>" style="width:18px;"></i><?= $nav['label'] ?>
          </a>
          <?php endforeach; ?>
        </nav>
      </div>
    </div>
  </div>

  <!-- Content -->
  <div class="col-lg-9">

    <?php if ($section === 'barangay'): ?>
    <div class="card">
      <div class="card-header"><i class="fas fa-building-columns me-2 text-primary"></i>Barangay Information</div>
      <div class="card-body">
        <form method="POST" data-loading>
          <input type="hidden" name="csrf_token"    value="<?= generateCsrfToken() ?>">
          <input type="hidden" name="form_section"  value="barangay">
          <div class="row g-3">
            <div class="col-md-6"><label class="form-label">Barangay Name *</label>
              <input type="text" name="barangay_name" class="form-control" value="<?= htmlspecialchars($s['barangay_name'] ?? '') ?>" required></div>
            <div class="col-md-6"><label class="form-label">Municipality</label>
              <input type="text" name="municipality" class="form-control" value="<?= htmlspecialchars($s['municipality'] ?? '') ?>"></div>
            <div class="col-md-6"><label class="form-label">Province</label>
              <input type="text" name="province" class="form-control" value="<?= htmlspecialchars($s['province'] ?? '') ?>"></div>
            <div class="col-md-6"><label class="form-label">Contact Number</label>
              <input type="text" name="contact_number" class="form-control" value="<?= htmlspecialchars($s['contact_number'] ?? '') ?>"></div>
            <div class="col-md-6"><label class="form-label">Email Address</label>
              <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($s['email'] ?? '') ?>"></div>
            <div class="col-md-6"><label class="form-label">Barangay Captain Name</label>
              <input type="text" name="captain_name" class="form-control" value="<?= htmlspecialchars($s['captain_name'] ?? '') ?>"></div>
            <div class="col-12"><button type="submit" class="btn btn-primary"><i class="fas fa-save me-2"></i>Save Changes</button></div>
          </div>
        </form>
      </div>
    </div>

    <?php elseif ($section === 'system'): ?>
    <div class="card">
      <div class="card-header"><i class="fas fa-sliders me-2 text-primary"></i>System Preferences</div>
      <div class="card-body">
        <form method="POST" data-loading>
          <input type="hidden" name="csrf_token"   value="<?= generateCsrfToken() ?>">
          <input type="hidden" name="form_section" value="system">
          <div class="row g-3">
            <div class="col-md-6"><label class="form-label">System Name</label>
              <input type="text" name="system_name" class="form-control" value="<?= htmlspecialchars($s['system_name'] ?? 'DocuNest') ?>"></div>
            <div class="col-md-6"><label class="form-label">Session Timeout (minutes)</label>
              <input type="number" name="session_timeout" class="form-control" value="<?= htmlspecialchars($s['session_timeout'] ?? '20') ?>" min="5" max="120">
              <div class="form-text">How long before idle users are logged out (5–120 min).</div></div>
            <div class="col-12"><button type="submit" class="btn btn-primary"><i class="fas fa-save me-2"></i>Save Changes</button></div>
          </div>
        </form>
      </div>
    </div>

    <?php elseif ($section === 'logo'): ?>
    <div class="row g-4">

      <!-- Barangay Logo -->
      <div class="col-md-6">
        <div class="card h-100">
          <div class="card-header"><i class="fas fa-shield-halved me-2 text-primary"></i>Barangay Seal / Logo</div>
          <div class="card-body">
            <div class="text-center mb-3">
              <?php if ($logoPath): ?>
                <img src="<?= htmlspecialchars($logoPath) ?>" alt="Barangay Logo"
                     style="width:100px;height:100px;object-fit:contain;border:2px solid var(--border);border-radius:50%;padding:6px;">
                <p class="text-muted small mt-2 mb-0">Current Barangay Seal</p>
              <?php else: ?>
                <div style="width:100px;height:100px;border-radius:50%;background:var(--primary-light);display:flex;align-items:center;justify-content:center;margin:0 auto;font-size:2.5rem;color:var(--primary);">
                  <i class="fas fa-building-columns"></i>
                </div>
                <p class="text-muted small mt-2 mb-0">No logo uploaded yet</p>
              <?php endif; ?>
            </div>
            <form method="POST" enctype="multipart/form-data" data-loading>
              <input type="hidden" name="csrf_token"   value="<?= generateCsrfToken() ?>">
              <input type="hidden" name="form_section" value="logo">
              <input type="hidden" name="logo_type"    value="barangay_logo">
              <div class="mb-3">
                <label class="form-label">Upload Barangay Seal</label>
                <input type="file" name="logo" class="form-control" accept="image/png,image/jpeg,image/gif" required data-preview="logoPreview1">
                <div class="form-text">PNG/JPG/GIF, max 5MB. Round seal recommended.</div>
                <img id="logoPreview1" src="" alt="" style="width:80px;height:80px;object-fit:contain;border-radius:50%;margin-top:10px;display:none;border:2px solid var(--border);">
              </div>
              <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-upload me-2"></i>Upload Barangay Logo</button>
            </form>
          </div>
        </div>
      </div>

      <!-- Municipality Logo -->
      <div class="col-md-6">
        <div class="card h-100">
          <div class="card-header"><i class="fas fa-landmark me-2 text-primary"></i>Municipality Seal / Logo</div>
          <div class="card-body">
            <div class="text-center mb-3">
              <?php if ($logo2Path): ?>
                <img src="<?= htmlspecialchars($logo2Path) ?>" alt="Municipality Logo"
                     style="width:100px;height:100px;object-fit:contain;border:2px solid var(--border);border-radius:50%;padding:6px;">
                <p class="text-muted small mt-2 mb-0">Current Municipality Seal</p>
              <?php else: ?>
                <div style="width:100px;height:100px;border-radius:50%;background:var(--success-bg);display:flex;align-items:center;justify-content:center;margin:0 auto;font-size:2.5rem;color:var(--success-fg);">
                  <i class="fas fa-landmark"></i>
                </div>
                <p class="text-muted small mt-2 mb-0">No logo uploaded yet</p>
              <?php endif; ?>
            </div>
            <form method="POST" enctype="multipart/form-data" data-loading>
              <input type="hidden" name="csrf_token"   value="<?= generateCsrfToken() ?>">
              <input type="hidden" name="form_section" value="logo">
              <input type="hidden" name="logo_type"    value="municipality_logo">
              <div class="mb-3">
                <label class="form-label">Upload Municipality Seal</label>
                <input type="file" name="logo2" class="form-control" accept="image/png,image/jpeg,image/gif" required data-preview="logoPreview2">
                <div class="form-text">PNG/JPG/GIF, max 5MB. Round seal recommended.</div>
                <img id="logoPreview2" src="" alt="" style="width:80px;height:80px;object-fit:contain;border-radius:50%;margin-top:10px;display:none;border:2px solid var(--border);">
              </div>
              <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-upload me-2"></i>Upload Municipality Logo</button>
            </form>
          </div>
        </div>
      </div>

      <!-- Bagong Pilipinas logo (optional, used on certificates) -->
      <div class="col-md-6">
        <div class="card h-100">
          <div class="card-header"><div>Bagong Pilipinas Logo<span class="card-subtitle">Optional. Printed on the Barangay Residency and First Time Jobseeker certificates.</span></div></div>
          <div class="card-body">
            <div class="text-center mb-3">
              <?php if ($logo3Path): ?>
                <img src="<?= htmlspecialchars($logo3Path) ?>" alt="Bagong Pilipinas Logo" style="width:100px;height:100px;object-fit:contain;">
                <p class="text-muted small mt-2 mb-0">Current logo</p>
              <?php else: ?>
                <div style="width:100px;height:100px;border-radius:12px;background:var(--neutral-bg);display:flex;align-items:center;justify-content:center;margin:0 auto;font-size:2rem;color:var(--text-faint);"><i class="fas fa-image"></i></div>
                <p class="text-muted small mt-2 mb-0">Not uploaded. Certificates print without it.</p>
              <?php endif; ?>
            </div>
            <form method="POST" enctype="multipart/form-data" data-loading>
              <input type="hidden" name="csrf_token"   value="<?= generateCsrfToken() ?>">
              <input type="hidden" name="form_section" value="logo">
              <input type="hidden" name="logo_type"    value="national_logo">
              <div class="mb-3">
                <label class="form-label">Upload logo</label>
                <input type="file" name="logo3" class="form-control" accept="image/png,image/jpeg,image/gif" required data-preview="logoPreview3">
                <div class="form-text">PNG with transparent background recommended.</div>
                <img id="logoPreview3" src="" alt="" style="width:80px;height:80px;object-fit:contain;margin-top:10px;display:none;">
              </div>
              <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-upload me-2"></i>Upload Logo</button>
            </form>
          </div>
        </div>
      </div>

      <!-- Preview how logos appear -->
      <?php if ($logoPath || $logo2Path): ?>
      <div class="col-12">
        <div class="card">
          <div class="card-header"><i class="fas fa-eye me-2 text-primary"></i>Preview</div>
          <div class="card-body">
            <p class="text-muted small mb-3">How the logos appear in the system header:</p>
            <div class="d-flex align-items-center gap-3 p-3 rounded" style="background:var(--navy-950);width:fit-content;">
              <?php if ($logoPath): ?>
                <img src="<?= htmlspecialchars($logoPath) ?>" width="40" height="40" alt="Barangay Logo"
                     style="border-radius:50%;object-fit:cover;border:2px solid rgba(255,255,255,.3);">
              <?php endif; ?>
              <?php if ($logo2Path): ?>
                <img src="<?= htmlspecialchars($logo2Path) ?>" width="40" height="40" alt="Municipality Logo"
                     style="border-radius:50%;object-fit:cover;border:2px solid rgba(255,255,255,.3);">
              <?php endif; ?>
              <div>
                <div style="color:#fff;font-weight:700;font-size:.95rem;"><?= htmlspecialchars($s['system_name'] ?? 'DocuNest') ?></div>
                <div style="color:rgba(255,255,255,.5);font-size:.7rem;"><?= htmlspecialchars($s['barangay_name'] ?? 'Barangay Mahayahay') ?></div>
              </div>
            </div>
          </div>
        </div>
      </div>
      <?php endif; ?>

    </div>

    <?php elseif ($section === 'certificates'): ?>
    <form method="POST" data-loading>
      <input type="hidden" name="csrf_token"   value="<?= generateCsrfToken() ?>">
      <input type="hidden" name="form_section" value="certificates">
      <div class="card mb-3">
        <div class="card-header"><div>Certificate Fees<span class="card-subtitle">Default fee for new requests. Staff can adjust it per request when approving. Use 0 for free certificates.</span></div></div>
        <div class="card-body p-0">
          <table class="table mb-0">
            <thead><tr><th>Certificate</th><th style="width:200px;">Fee</th></tr></thead>
            <tbody>
              <?php foreach (certificateTypes() as $k => $ct): ?>
              <tr>
                <td><div class="fw-600"><?= htmlspecialchars($ct['name']) ?></div><div class="text-muted" style="font-size:.78rem;"><?= htmlspecialchars($ct['desc']) ?></div></td>
                <td>
                  <div class="input-group input-group-sm">
                    <span class="input-group-text">&#8369;</span>
                    <input type="number" name="fee_<?= $k ?>" class="form-control" min="0" step="0.01" value="<?= number_format(certificateFee($k), 2, '.', '') ?>">
                  </div>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      <div class="card mb-3">
        <div class="card-header"><div>Signatories<span class="card-subtitle">Printed on certificates. The Punong Barangay's name comes from Barangay Information.</span></div></div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-md-6"><label class="form-label">Officer of the Day</label>
              <input type="text" name="officer_of_day_name" class="form-control" value="<?= htmlspecialchars($s['officer_of_day_name'] ?? 'ROEL M. CAMINO') ?>"></div>
            <div class="col-md-6"><label class="form-label">Officer of the Day title</label>
              <input type="text" name="officer_of_day_title" class="form-control" value="<?= htmlspecialchars($s['officer_of_day_title'] ?? 'Barangay Kagawad/Officer of the Day') ?>"></div>
            <div class="col-md-6"><label class="form-label">First Time Jobseeker witness</label>
              <input type="text" name="ftj_witness_name" class="form-control" value="<?= htmlspecialchars($s['ftj_witness_name'] ?? 'MARVIN A. MAGALONA') ?>"></div>
            <div class="col-md-6"><label class="form-label">Witness title</label>
              <input type="text" name="ftj_witness_title" class="form-control" value="<?= htmlspecialchars($s['ftj_witness_title'] ?? 'Barangay Kagawad') ?>"></div>
          </div>
        </div>
      </div>
      <div class="card mb-3">
        <div class="card-header"><div>Online payment (Maya)<span class="card-subtitle">Demonstration only: residents go through a simulated Maya checkout. No real transaction or money is involved.</span></div></div>
        <div class="card-body">
          <div class="form-check form-switch mb-3">
            <input class="form-check-input" type="checkbox" role="switch" id="maya_enabled" name="maya_enabled" value="1" <?= ($s['maya_enabled'] ?? '') === '1' ? 'checked' : '' ?>>
            <label class="form-check-label fw-600" for="maya_enabled">Accept online payments</label>
          </div>
          <div class="form-text">When on, approved requests with a fee show a <b>Pay online with Maya</b> button that opens a demo checkout. Paying there marks the request paid with a <span class="mono">MAYA-DEMO-…</span> receipt.</div>
        </div>
      </div>
      <div class="card mb-3">
        <div class="card-header"><div>Online payment (PayMongo)<span class="card-subtitle">Demonstration only: residents go through a simulated PayMongo checkout. No real transaction or money is involved.</span></div></div>
        <div class="card-body">
          <div class="form-check form-switch mb-3">
            <input class="form-check-input" type="checkbox" role="switch" id="paymongo_enabled" name="paymongo_enabled" value="1" <?= ($s['paymongo_enabled'] ?? '1') === '1' ? 'checked' : '' ?>>
            <label class="form-check-label fw-600" for="paymongo_enabled">Accept PayMongo payments</label>
          </div>
          <div class="form-text">When on, approved requests with a fee show a <b>Pay with PayMongo</b> button that opens a demo checkout (GCash, Maya, GrabPay, cards, QR Ph, online banking). Paying there marks the request paid with a <span class="mono">PAYMONGO-DEMO-…</span> receipt.</div>
        </div>
      </div>
      <div class="d-flex justify-content-end"><button type="submit" class="btn btn-primary">Save certificate settings</button></div>
    </form>

    <?php elseif ($section === 'password'): ?>
    <div class="card" style="max-width:500px;">
      <div class="card-header"><i class="fas fa-lock me-2 text-primary"></i>Change Password</div>
      <div class="card-body">
        <form method="POST" data-loading>
          <input type="hidden" name="csrf_token"   value="<?= generateCsrfToken() ?>">
          <input type="hidden" name="form_section" value="password">
          <div class="mb-3"><label class="form-label">Current Password *</label>
            <div class="input-group">
              <input type="password" id="oldPwd" name="old_password" class="form-control" required>
              <button type="button" class="btn btn-outline-secondary" data-toggle-password="oldPwd"><i class="fas fa-eye"></i></button>
            </div></div>
          <div class="mb-3"><label class="form-label">New Password *</label>
            <div class="input-group">
              <input type="password" id="newPwd" name="new_password" class="form-control" required minlength="8" data-strength="pwStr">
              <button type="button" class="btn btn-outline-secondary" data-toggle-password="newPwd"><i class="fas fa-eye"></i></button>
            </div>
            <div class="progress mt-1" style="height:4px;"><div id="pwStr" class="progress-bar" style="width:0;"></div></div>
            <div class="form-text">Min 8 chars, uppercase, lowercase, number.</div></div>
          <div class="mb-4"><label class="form-label">Confirm New Password *</label>
            <input type="password" name="confirm_password" class="form-control" required minlength="8"></div>
          <button type="submit" class="btn btn-primary"><i class="fas fa-key me-2"></i>Change Password</button>
        </form>
      </div>
    </div>
    <?php endif; ?>

  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
