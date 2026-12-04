<?php
/**
 * DocuNest - User Profile
 */
$page_title = 'My Profile';
require_once __DIR__ . '/includes/sidebar.php';

$db  = getDB();
$uid = $currentUser['id'];

// POST handler
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('error','Security token invalid.');
        redirect(BASE_URL . 'admin/profile.php');
    }
    $postSection = $_POST['form_section'] ?? 'info';

    if ($postSection === 'info') {
        $name  = sanitize($_POST['name'] ?? '');
        $email = sanitize($_POST['email'] ?? '');
        if (empty($name) || empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            setFlash('error','Valid name and email required.');
            redirect(BASE_URL . 'admin/profile.php');
        }
        // Check email unique
        $stmt = $db->prepare("SELECT id FROM users WHERE email=:e AND id != :id");
        $stmt->execute([':e'=>$email,':id'=>$uid]);
        if ($stmt->fetch()) { setFlash('error','Email already in use.'); redirect(BASE_URL . 'admin/profile.php'); }

        $photo = null;
        if (!empty($_FILES['profile_photo']['name'])) {
            $photo = uploadFile($_FILES['profile_photo'], 'profiles');
            if (!$photo) { setFlash('error','Photo upload failed.'); redirect(BASE_URL . 'admin/profile.php'); }
        }

        $photoSql = $photo ? ', profile_photo=:photo' : '';
        $params   = [':n'=>$name,':e'=>$email,':id'=>$uid];
        if ($photo) $params[':photo'] = $photo;
        $db->prepare("UPDATE users SET name=:n, email=:e{$photoSql} WHERE id=:id")->execute($params);

        // Update session
        $_SESSION['user_name']  = $name;
        $_SESSION['user_email'] = $email;
        if ($photo) $_SESSION['user_photo'] = $photo;

        logAudit('UPDATE','Profile','Updated own profile', $uid);
        setFlash('success','Profile updated successfully.');
    }

    elseif ($postSection === 'password') {
        $old   = $_POST['old_password']      ?? '';
        $new   = $_POST['new_password']      ?? '';
        $conf  = $_POST['confirm_password']  ?? '';

        $stmt = $db->prepare("SELECT password FROM users WHERE id=:id");
        $stmt->execute([':id'=>$uid]);
        $row  = $stmt->fetch();

        if (!password_verify($old, $row['password'])) {
            setFlash('error','Current password is incorrect.');
        } elseif (strlen($new) < 8) {
            setFlash('error','New password must be at least 8 characters.');
        } elseif ($new !== $conf) {
            setFlash('error','New passwords do not match.');
        } else {
            $db->prepare("UPDATE users SET password=:p WHERE id=:id")->execute([':p'=>password_hash($new, PASSWORD_BCRYPT),':id'=>$uid]);
            logAudit('UPDATE','Profile','Changed own password', $uid);
            setFlash('success','Password changed successfully.');
        }
    }
    redirect(BASE_URL . 'admin/profile.php');
}

// Load full user data
$stmt = $db->prepare("SELECT * FROM users WHERE id=:id");
$stmt->execute([':id'=>$uid]);
$user = $stmt->fetch();

// Recent audit
$stmt = $db->prepare("SELECT * FROM audit_logs WHERE user_id=:id ORDER BY created_at DESC LIMIT 10");
$stmt->execute([':id'=>$uid]);
$myActivity = $stmt->fetchAll();

// Build initials
$initials = strtoupper(substr($user['name'],0,2));
?>

<div class="page-head">
  <div>
    <h1 class="page-title">My Profile</h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0">
      <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
      <li class="breadcrumb-item active">Profile</li>
    </ol></nav>
  </div>
</div>

<div class="row g-4">
  <!-- Profile card -->
  <div class="col-lg-4">
    <div class="card">
      <div class="profile-cover"></div>
      <div class="profile-photo-wrapper">
        <?php if (!empty($user['profile_photo']) && file_exists(UPLOAD_PATH . 'profiles/' . $user['profile_photo'])): ?>
          <img src="<?= UPLOAD_URL ?>profiles/<?= htmlspecialchars($user['profile_photo']) ?>" class="profile-photo" alt="">
        <?php else: ?>
          <div class="profile-photo d-flex align-items-center justify-content-center bg-primary text-white fw-bold" style="font-size:2rem;">
            <?= htmlspecialchars($initials) ?>
          </div>
        <?php endif; ?>
      </div>
      <div class="card-body pt-2 pb-4 px-4">
        <h5 class="fw-bold mb-1 mt-2"><?= htmlspecialchars($user['name']) ?></h5>
        <div class="mb-2"><span class="badge badge-role-<?= $user['role'] ?>"><?= htmlspecialchars(roleLabel($user["role"])) ?></span></div>
        <div class="text-muted small mb-1"><i class="fas fa-envelope me-2"></i><?= htmlspecialchars($user['email']) ?></div>
        <div class="text-muted small mb-1"><i class="fas fa-user me-2"></i><?= htmlspecialchars($user['username']) ?></div>
        <div class="text-muted small mb-1"><i class="fas fa-clock me-2"></i>Last login: <?= $user['last_login'] ? formatDateTime($user['last_login']) : 'N/A' ?></div>
        <div class="text-muted small"><i class="fas fa-calendar me-2"></i>Member since: <?= formatDate($user['created_at']) ?></div>
      </div>
    </div>
  </div>

  <!-- Forms -->
  <div class="col-lg-8">
    <!-- Edit profile -->
    <div class="card mb-4">
      <div class="card-header"><i class="fas fa-edit me-2 text-primary"></i>Edit Profile</div>
      <div class="card-body">
        <form method="POST" enctype="multipart/form-data" data-loading>
          <input type="hidden" name="csrf_token"   value="<?= generateCsrfToken() ?>">
          <input type="hidden" name="form_section" value="info">
          <div class="row g-3">
            <div class="col-12">
              <label class="form-label">Profile Photo</label>
              <div class="d-flex align-items-center gap-3">
                <img id="profilePreview"
                     src="<?= !empty($user['profile_photo']) ? UPLOAD_URL.'profiles/'.htmlspecialchars($user['profile_photo']) : '' ?>"
                     style="width:60px;height:60px;border-radius:50%;object-fit:cover;border:2px solid var(--border);<?= empty($user['profile_photo']) ? 'display:none;' : '' ?>"
                     alt="">
                <input type="file" name="profile_photo" class="form-control" accept="image/*" style="max-width:300px;" data-preview="profilePreview">
              </div>
            </div>
            <div class="col-md-6"><label class="form-label">Full Name *</label>
              <input type="text" name="name" class="form-control" value="<?= htmlspecialchars($user['name']) ?>" required></div>
            <div class="col-md-6"><label class="form-label">Email Address *</label>
              <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($user['email']) ?>" required></div>
            <div class="col-md-6"><label class="form-label">Username</label>
              <input type="text" class="form-control" value="<?= htmlspecialchars($user['username']) ?>" disabled>
              <div class="form-text">Username cannot be changed here. Contact an admin.</div></div>
            <div class="col-md-6"><label class="form-label">Role</label>
              <input type="text" class="form-control" value="<?= htmlspecialchars(roleLabel($user["role"])) ?>" disabled></div>
            <div class="col-12"><button type="submit" class="btn btn-primary"><i class="fas fa-save me-2"></i>Save Changes</button></div>
          </div>
        </form>
      </div>
    </div>

    <!-- Change password -->
    <div class="card mb-4">
      <div class="card-header"><i class="fas fa-lock me-2 text-primary"></i>Change Password</div>
      <div class="card-body">
        <form method="POST" data-loading>
          <input type="hidden" name="csrf_token"   value="<?= generateCsrfToken() ?>">
          <input type="hidden" name="form_section" value="password">
          <div class="row g-3">
            <div class="col-md-4"><label class="form-label">Current Password *</label>
              <input type="password" name="old_password" class="form-control" required></div>
            <div class="col-md-4"><label class="form-label">New Password *</label>
              <input type="password" name="new_password" class="form-control" required minlength="8" data-strength="pwStrProfile">
              <div class="progress mt-1" style="height:4px;"><div id="pwStrProfile" class="progress-bar" style="width:0;"></div></div></div>
            <div class="col-md-4"><label class="form-label">Confirm New *</label>
              <input type="password" name="confirm_password" class="form-control" required minlength="8"></div>
            <div class="col-12"><button type="submit" class="btn btn-warning"><i class="fas fa-key me-2"></i>Change Password</button></div>
          </div>
        </form>
      </div>
    </div>

    <!-- Recent activity -->
    <div class="card">
      <div class="card-header"><i class="fas fa-history me-2 text-primary"></i>My Recent Activity</div>
      <div class="card-body p-0">
        <table class="table table-sm mb-0">
          <thead><tr><th>Action</th><th>Module</th><th>Description</th><th>Time</th></tr></thead>
          <tbody>
            <?php foreach ($myActivity as $log): ?>
            <tr>
              <td><span class="badge bg-primary"><?= htmlspecialchars($log['action']) ?></span></td>
              <td><?= htmlspecialchars($log['module']) ?></td>
              <td><small><?= htmlspecialchars(truncate($log['description'],60)) ?></small></td>
              <td><small><?= formatDateTime($log['created_at']) ?></small></td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($myActivity)): ?><tr><td colspan="4" class="text-center text-muted py-3">No activity yet</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
