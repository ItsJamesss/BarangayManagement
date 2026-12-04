<?php
/**
 * DocuNest - User Management (Admin Only)
 */
$page_title = 'Users';
require_once __DIR__ . '/includes/sidebar.php';

requireAdmin();

$db     = getDB();
$action = $_GET['action'] ?? 'list';
$id     = (int)($_GET['id'] ?? 0);
$csrf   = $_GET['csrf'] ?? '';

// Super Administrator accounts can only be managed by a Super Administrator
$isSuper = currentRole() === 'superadmin';
function userRoleById(PDO $db, int $id): ?string {
    $st = $db->prepare("SELECT role FROM users WHERE id = ?");
    $st->execute([$id]);
    return $st->fetchColumn() ?: null;
}
function guardSuperadminTarget(PDO $db, int $id, bool $isSuper): void {
    if (!$isSuper && userRoleById($db, $id) === 'superadmin') {
        setFlash('error', 'Only a Super Administrator can change a Super Administrator account.');
        redirect(BASE_URL . 'admin/users.php');
    }
}
function activeSuperadminsExcept(PDO $db, int $id): int {
    $st = $db->prepare("SELECT COUNT(*) FROM users WHERE role = 'superadmin' AND status = 'active' AND id != ?");
    $st->execute([$id]);
    return (int)$st->fetchColumn();
}
if ($id && in_array($action, ['edit', 'toggle_status', 'delete'], true)) {
    guardSuperadminTarget($db, $id, $isSuper);
}

// Password validation helper
function validatePassword(string $pass): ?string {
    if (strlen($pass) < 8)                  return 'Password must be at least 8 characters.';
    if (!preg_match('/[A-Z]/', $pass))      return 'Password must contain at least one uppercase letter.';
    if (!preg_match('/[a-z]/', $pass))      return 'Password must contain at least one lowercase letter.';
    if (!preg_match('/[0-9]/', $pass))      return 'Password must contain at least one number.';
    return null;
}

// Toggle status
if ($action === 'toggle_status' && $id && verifyCsrfToken($csrf)) {
    if ($id == $currentUser['id']) {
        setFlash('error', 'You cannot change your own status.');
    } else {
        $stmt = $db->prepare("SELECT status FROM users WHERE id=:id"); $stmt->execute([':id'=>$id]);
        $u = $stmt->fetch();
        $newStatus = ($u['status'] === 'active') ? 'suspended' : 'active';
        $db->prepare("UPDATE users SET status=:s WHERE id=:id")->execute([':s'=>$newStatus,':id'=>$id]);
        logAudit('UPDATE','Users','Toggled user status to '.$newStatus.' for ID: '.$id, $id);
        setFlash('success','User status updated.');
    }
    redirect(BASE_URL . 'admin/users.php');
}

// Delete
if ($action === 'delete' && $id && verifyCsrfToken($csrf)) {
    if ($id == $currentUser['id']) { setFlash('error','Cannot delete your own account.'); }
    else {
        $db->prepare("UPDATE users SET status='inactive' WHERE id=:id")->execute([':id'=>$id]);
        logAudit('DELETE','Users','Deactivated user ID: '.$id, $id);
        setFlash('success','User deactivated.');
    }
    redirect(BASE_URL . 'admin/users.php');
}

// POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('error','Security token invalid.');
        redirect(BASE_URL . 'admin/users.php');
    }
    $postAction = $_POST['form_action'] ?? 'add';
    $postId     = (int)($_POST['user_id'] ?? 0);

    $fields = [
        'name'     => sanitize($_POST['name'] ?? ''),
        'email'    => sanitize($_POST['email'] ?? ''),
        'username' => sanitize($_POST['username'] ?? ''),
        'role'     => sanitize($_POST['role'] ?? 'staff'),
        'status'   => sanitize($_POST['status'] ?? 'active'),
    ];
    $password  = $_POST['password'] ?? '';
    $confirm   = $_POST['confirm_password'] ?? '';

    if ($postAction === 'edit') guardSuperadminTarget($db, $postId, $isSuper);

    $errors = [];
    if (!isset(rbacRoles()[$fields['role']])) $errors[] = 'Please choose a valid role.';
    if ($fields['role'] === 'superadmin' && !$isSuper) $errors[] = 'Only a Super Administrator can create or assign the Super Administrator role.';
    if ($postAction === 'edit' && userRoleById($db, $postId) === 'superadmin'
        && ($fields['role'] !== 'superadmin' || $fields['status'] !== 'active')
        && activeSuperadminsExcept($db, $postId) === 0) {
        $errors[] = 'This is the only active Super Administrator. Create another one before changing this account\'s role or status.';
    }
    if (empty($fields['name']))    $errors[] = 'Name is required.';
    if (empty($fields['email']))   $errors[] = 'Email is required.';
    if (!filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Invalid email.';
    if (empty($fields['username'])) $errors[] = 'Username is required.';

    if ($postAction === 'add' || !empty($password)) {
        if ($postAction === 'add' && empty($password)) $errors[] = 'Password is required.';
        if (!empty($password)) {
            $pwErr = validatePassword($password);
            if ($pwErr) $errors[] = $pwErr;
            if ($password !== $confirm) $errors[] = 'Passwords do not match.';
        }
    }

    // Check uniqueness
    if (empty($errors)) {
        $stmt = $db->prepare("SELECT id FROM users WHERE (email=:e OR username=:u) AND id != :id");
        $stmt->execute([':e'=>$fields['email'],':u'=>$fields['username'],':id'=>$postId]);
        if ($stmt->fetch()) $errors[] = 'Email or username already in use.';
    }

    if (!empty($errors)) {
        setFlash('error', implode('<br>', $errors));
        redirect(BASE_URL . 'admin/users.php?action=' . ($postAction === 'edit' ? 'edit&id='.$postId : 'add'));
    }

    // Photo upload
    $photo = null;
    if (!empty($_FILES['profile_photo']['name'])) {
        $photo = uploadFile($_FILES['profile_photo'], 'profiles');
    }

    try {
        if ($postAction === 'add') {
            $hashed = password_hash($password, PASSWORD_BCRYPT);
            $stmt = $db->prepare("INSERT INTO users (name, email, username, password, role, status, profile_photo, created_at) VALUES (:n,:e,:u,:p,:r,:s,:photo,NOW())");
            $stmt->execute([':n'=>$fields['name'],':e'=>$fields['email'],':u'=>$fields['username'],':p'=>$hashed,':r'=>$fields['role'],':s'=>$fields['status'],':photo'=>$photo]);
            logAudit('CREATE','Users','Added user: '.$fields['username'], $db->lastInsertId());
            setFlash('success','User created successfully.');
        } else {
            $passSql  = '';
            $params   = [':n'=>$fields['name'],':e'=>$fields['email'],':u'=>$fields['username'],':r'=>$fields['role'],':s'=>$fields['status'],':id'=>$postId];
            if (!empty($password)) { $passSql = ', password=:p'; $params[':p'] = password_hash($password, PASSWORD_BCRYPT); }
            if ($photo)            { $passSql .= ', profile_photo=:photo'; $params[':photo'] = $photo; }
            $db->prepare("UPDATE users SET name=:n, email=:e, username=:u, role=:r, status=:s{$passSql} WHERE id=:id")->execute($params);
            logAudit('UPDATE','Users','Updated user ID: '.$postId, $postId);
            setFlash('success','User updated.');
        }
    } catch (Exception $e) { setFlash('error','Failed: '.$e->getMessage()); }
    redirect(BASE_URL . 'admin/users.php');
}

// Load single user for edit/view
$user = null;
if (in_array($action, ['edit','view']) && $id) {
    $stmt = $db->prepare("SELECT * FROM users WHERE id=:id");
    $stmt->execute([':id'=>$id]);
    $user = $stmt->fetch();
    if (!$user) { setFlash('error','User not found.'); redirect(BASE_URL . 'admin/users.php'); }
}

// List
$users = [];
if ($action === 'list') {
    $users = $db->query("SELECT * FROM users ORDER BY name")->fetchAll();
}

// View: recent audit
$userAudit = [];
if ($action === 'view' && $user) {
    $stmt = $db->prepare("SELECT * FROM audit_logs WHERE user_id=:id ORDER BY created_at DESC LIMIT 10");
    $stmt->execute([':id'=>$id]);
    $userAudit = $stmt->fetchAll();
}
?>

<div class="page-head">
  <div>
    <h1 class="page-title">
      <?= $action === 'add' ? 'Add User' : ($action === 'edit' ? 'Edit User' : ($action === 'view' ? 'User Profile' : 'System Users')) ?>
    </h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0">
      <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
      <li class="breadcrumb-item <?= $action === 'list' ? 'active' : '' ?>">
        <?php if ($action !== 'list'): ?><a href="<?= BASE_URL ?>admin/users.php">Users</a><?php else: ?>Users<?php endif; ?>
      </li>
      <?php if ($action !== 'list'): ?><li class="breadcrumb-item active"><?= ucfirst($action) ?></li><?php endif; ?>
    </ol></nav>
  </div>
  <?php if ($action === 'list'): ?>
  <a href="<?= BASE_URL ?>admin/users.php?action=add" class="btn btn-primary btn-sm"><i class="fas fa-plus me-1"></i>Add User</a>
  <?php else: ?>
  <a href="<?= BASE_URL ?>admin/users.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-arrow-left me-1"></i>Back</a>
  <?php endif; ?>
</div>

<?php if ($action === 'list'): ?>
<div class="card mb-3">
  <div class="card-body p-0">
    <table class="table table-hover datatable mb-0">
      <thead><tr><th>#</th><th>Name</th><th>Username</th><th>Email</th><th>Role</th><th>Status</th><th>Last Login</th><th class="no-print">Actions</th></tr></thead>
      <tbody>
        <?php foreach ($users as $i => $u): ?>
        <tr>
          <td><?= $i+1 ?></td>
          <td>
            <?php if (!empty($u['profile_photo'])): ?>
              <img src="<?= UPLOAD_URL ?>profiles/<?= htmlspecialchars($u['profile_photo']) ?>" class="avatar avatar-sm me-2" alt="" loading="lazy" decoding="async">
            <?php endif; ?>
            <span class="fw-semibold"><?= htmlspecialchars($u['name']) ?></span>
            <?php if ($u['id'] == $currentUser['id']): ?><span class="badge bg-primary-subtle text-primary ms-1">You</span><?php endif; ?>
          </td>
          <td><code><?= htmlspecialchars($u['username']) ?></code></td>
          <td><?= htmlspecialchars($u['email']) ?></td>
          <td><span class="badge badge-role-<?= htmlspecialchars($u['role']) ?>"><?= htmlspecialchars(roleLabel($u['role'])) ?></span></td>
          <td><span class="badge badge-status-<?= $u['status'] ?>"><?= ucfirst($u['status']) ?></span></td>
          <td><small><?= $u['last_login'] ? formatDateTime($u['last_login']) : 'Never' ?></small></td>
          <td class="no-print">
            <a href="<?= BASE_URL ?>admin/users.php?action=view&id=<?= $u['id'] ?>" class="btn btn-info btn-icon me-1" title="View"><i class="fas fa-eye"></i></a>
            <?php if ($isSuper || $u['role'] !== 'superadmin'): ?>
            <a href="<?= BASE_URL ?>admin/users.php?action=edit&id=<?= $u['id'] ?>" class="btn btn-warning btn-icon me-1" title="Edit"><i class="fas fa-edit"></i></a>
            <?php endif; ?>
            <?php if ($u['id'] != $currentUser['id'] && ($isSuper || $u['role'] !== 'superadmin')): ?>
              <a href="<?= BASE_URL ?>admin/users.php?action=toggle_status&id=<?= $u['id'] ?>&csrf=<?= generateCsrfToken() ?>"
                 class="btn btn-<?= $u['status']==='active' ? 'secondary' : 'success' ?> btn-icon me-1"
                 data-confirm="<?= $u['status']==='active' ? 'Suspend' : 'Activate' ?> this user?"
                 title="<?= $u['status']==='active' ? 'Suspend' : 'Activate' ?>">
                <i class="fas fa-<?= $u['status']==='active' ? 'ban' : 'check' ?>"></i>
              </a>
              <a href="<?= BASE_URL ?>admin/users.php?action=delete&id=<?= $u['id'] ?>&csrf=<?= generateCsrfToken() ?>"
                 class="btn btn-danger btn-icon" data-confirm-delete="<?= htmlspecialchars($u['name']) ?>"><i class="fas fa-trash"></i></a>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php elseif ($action === 'view' && $user): ?>
<div class="row g-4">
  <div class="col-lg-4">
    <div class="card text-center">
      <div class="card-body p-4">
        <?php if (!empty($user['profile_photo'])): ?>
          <img src="<?= UPLOAD_URL ?>profiles/<?= htmlspecialchars($user['profile_photo']) ?>" class="avatar-xl mb-3" alt="">
        <?php else: ?>
          <div class="avatar-xl avatar-text bg-primary-subtle text-primary mx-auto mb-3" style="width:96px;height:96px;font-size:2.5rem;">
            <?= strtoupper(substr($user['name'],0,2)) ?>
          </div>
        <?php endif; ?>
        <h5 class="fw-bold mb-1"><?= htmlspecialchars($user['name']) ?></h5>
        <div><span class="badge badge-role-<?= htmlspecialchars($user['role']) ?>"><?= htmlspecialchars(roleLabel($user['role'])) ?></span></div>
        <div class="mt-2"><span class="badge badge-status-<?= $user['status'] ?>"><?= ucfirst($user['status']) ?></span></div>
        <hr class="my-3">
        <div class="text-start small">
          <div class="mb-1"><i class="fas fa-envelope me-2 text-muted"></i><?= htmlspecialchars($user['email']) ?></div>
          <div class="mb-1"><i class="fas fa-user me-2 text-muted"></i><?= htmlspecialchars($user['username']) ?></div>
          <div class="mb-1"><i class="fas fa-clock me-2 text-muted"></i>Last: <?= $user['last_login'] ? formatDateTime($user['last_login']) : 'Never' ?></div>
          <div><i class="fas fa-calendar me-2 text-muted"></i>Joined: <?= formatDate($user['created_at']) ?></div>
        </div>
      </div>
    </div>
  </div>
  <div class="col-lg-8">
    <div class="card">
      <div class="card-header"><i class="fas fa-history me-2 text-primary"></i>Recent Activity</div>
      <div class="card-body p-0">
        <table class="table table-sm mb-0">
          <thead><tr><th>Action</th><th>Module</th><th>Description</th><th>Date</th></tr></thead>
          <tbody>
            <?php foreach ($userAudit as $log): ?>
            <tr>
              <td><span class="badge bg-primary"><?= htmlspecialchars($log['action']) ?></span></td>
              <td><?= htmlspecialchars($log['module']) ?></td>
              <td><small><?= htmlspecialchars(truncate($log['description'],60)) ?></small></td>
              <td><small><?= formatDateTime($log['created_at']) ?></small></td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($userAudit)): ?><tr><td colspan="4" class="text-center text-muted py-3">No activity recorded</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<?php elseif (in_array($action, ['add','edit'])): ?>
<div class="card" style="max-width:640px;">
  <div class="card-header"><i class="fas fa-<?= $action==='add'?'plus':'edit' ?> me-2 text-primary"></i><?= ucfirst($action) ?> User</div>
  <div class="card-body">
    <form method="POST" enctype="multipart/form-data" data-loading>
      <input type="hidden" name="csrf_token"  value="<?= generateCsrfToken() ?>">
      <input type="hidden" name="form_action" value="<?= $action ?>">
      <?php if ($action === 'edit'): ?><input type="hidden" name="user_id" value="<?= $id ?>"><?php endif; ?>
      <div class="row g-3">
        <!-- Photo -->
        <div class="col-12">
          <?php if (!empty($user['profile_photo'])): ?>
            <img src="<?= UPLOAD_URL ?>profiles/<?= htmlspecialchars($user['profile_photo']) ?>" class="avatar-lg mb-2" alt="">
          <?php endif; ?>
          <label class="form-label d-block">Profile Photo</label>
          <input type="file" name="profile_photo" class="form-control" accept="image/*" style="max-width:300px;" data-preview="userPhotoPreview">
          <img id="userPhotoPreview" src="" style="max-height:60px;border-radius:50%;margin-top:8px;display:none;" alt="">
        </div>
        <div class="col-md-6"><label class="form-label">Full Name *</label>
          <input type="text" name="name" class="form-control" value="<?= htmlspecialchars($user['name'] ?? '') ?>" required></div>
        <div class="col-md-6"><label class="form-label">Email *</label>
          <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($user['email'] ?? '') ?>" required></div>
        <div class="col-md-6"><label class="form-label">Username *</label>
          <input type="text" name="username" class="form-control" value="<?= htmlspecialchars($user['username'] ?? '') ?>" required></div>
        <div class="col-md-3"><label class="form-label">Role</label>
          <select name="role" class="form-select" id="roleSelect">
            <?php foreach (rbacRoles() as $rk => $rv): if ($rk === 'superadmin' && !$isSuper) continue; ?>
              <option value="<?= $rk ?>" data-desc="<?= htmlspecialchars($rv['desc']) ?>" <?= ($user['role'] ?? 'staff') === $rk ? 'selected' : '' ?>><?= htmlspecialchars($rv['label']) ?></option>
            <?php endforeach; ?>
          </select>
          <div class="form-text" id="roleDesc"></div></div>
        <div class="col-md-3"><label class="form-label">Status</label>
          <select name="status" class="form-select">
            <option value="active" <?= ($user['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>Active</option>
            <option value="suspended" <?= ($user['status'] ?? '') === 'suspended' ? 'selected' : '' ?>>Suspended</option>
            <option value="inactive" <?= ($user['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>Inactive</option>
          </select></div>
        <div class="col-12"><hr class="my-1"><p class="text-muted small mb-2"><?= $action === 'edit' ? 'Leave password blank to keep current.' : 'Password requirements: 8+ chars, uppercase, lowercase, number.' ?></p></div>
        <div class="col-md-6"><label class="form-label">Password <?= $action === 'add' ? '*' : '' ?></label>
          <div class="input-group">
            <input type="password" id="newPassword" name="password" class="form-control" <?= $action==='add'?'required':'' ?> data-strength="pwStrength" minlength="8">
            <button type="button" class="btn btn-outline-secondary" data-toggle-password="newPassword"><i class="fas fa-eye"></i></button>
          </div>
          <div class="progress mt-1" style="height:4px;"><div id="pwStrength" class="progress-bar" style="width:0;transition:width .3s;"></div></div>
        </div>
        <div class="col-md-6"><label class="form-label">Confirm Password</label>
          <input type="password" name="confirm_password" class="form-control"></div>
        <div class="col-12">
          <button type="submit" class="btn btn-primary"><i class="fas fa-save me-2"></i>Save</button>
          <a href="<?= BASE_URL ?>admin/users.php" class="btn btn-outline-secondary ms-2">Cancel</a>
        </div>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>


<?php if ($action === 'list'):
  // Grouped so the matrix reads by area instead of one long list
  $permGroups = [
    'Residents' => [
      'residents.view' => 'View resident records', 'residents.manage' => 'Add / edit / approve residents',
      'residents.sensitive' => 'See unmasked contact, birth date, income', 'residents.export' => 'Export resident data',
    ],
    'Documents' => [
      'certificates.process' => 'Process & print certificates', 'passes.print' => 'Print resident QR passes',
    ],
    'Aid distribution' => [
      'aid.distribute' => 'Release aid at distribution', 'aid.manage' => 'Create aid events', 'aid.override' => 'Override duplicate-claim block',
    ],
    'Blotter' => [
      'blotter.create' => 'File blotter entries', 'blotter.view' => 'Read confidential blotter records', 'blotter.manage' => 'Update blotter cases',
    ],
    'GIS map' => [
      'gis.view' => 'View GIS map', 'gis.sensitive' => 'See names of vulnerable residents on map',
    ],
    'Reports & audit' => [
      'reports.view' => 'Reports & analytics', 'audit.view' => 'View audit trail',
    ],
    'Administration' => [
      'users.manage' => 'Manage user accounts', 'settings.manage' => 'System settings', 'sync.manage' => 'Sync & backup',
    ],
  ];
  $roles = rbacRoles();
?>
<div class="card">
  <div class="card-header"><div>Role Permissions<span class="card-subtitle">Least-privilege access under the Data Privacy Act of 2012 (RA 10173). Every access to records is written to the audit trail.</span></div></div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table mb-0 perm-matrix">
        <colgroup>
          <col class="perm-col-label">
          <?php foreach ($roles as $rv): ?><col><?php endforeach; ?>
        </colgroup>
        <thead><tr><th>Permission</th><?php foreach ($roles as $rv): ?><th class="text-center"><?= htmlspecialchars($rv['label']) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
          <?php foreach ($permGroups as $group => $perms): ?>
          <tr class="perm-group"><td colspan="<?= count($roles) + 1 ?>"><?= htmlspecialchars($group) ?></td></tr>
          <?php foreach ($perms as $perm => $label): ?>
          <tr>
            <td><?= htmlspecialchars($label) ?></td>
            <?php foreach (array_keys($roles) as $rk): ?>
              <td class="text-center"><?= can($perm, $rk)
                ? '<span class="perm-yes" title="Allowed"><i class="fas fa-check"></i><span class="visually-hidden">Allowed</span></span>'
                : '<span class="perm-no" title="Not allowed">&mdash;<span class="visually-hidden">Not allowed</span></span>' ?></td>
            <?php endforeach; ?>
          </tr>
          <?php endforeach; endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php endif; ?>

<script>
(function () {
  const sel = document.getElementById('roleSelect'), out = document.getElementById('roleDesc');
  if (!sel) return;
  const show = () => { out.textContent = sel.selectedOptions[0].dataset.desc || ''; };
  sel.addEventListener('change', show); show();
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
