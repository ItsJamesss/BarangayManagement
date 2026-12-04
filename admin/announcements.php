<?php
/**
 * DocuNest - Announcements Management
 */
$page_title = 'Announcements';
require_once __DIR__ . '/includes/sidebar.php';

$db     = getDB();
$action = $_GET['action'] ?? 'list';
$id     = (int)($_GET['id'] ?? 0);
$csrf   = $_GET['csrf'] ?? '';

require_once __DIR__ . '/../includes/notifications.php';

// Email a newly published announcement to residents (once) and add the outcome to the flash message
function emailAnnouncementAndReport(int $annId): void {
    $result = notifyAnnouncement($annId, $mailError);
    if ($result === null) return;
    $msg = $_SESSION['flash']['message'] ?? '';
    if ($result['sent'] === $result['total']) {
        setFlash('success', trim("{$msg} Emailed to {$result['total']} resident" . ($result['total'] === 1 ? '' : 's') . '.'));
    } else {
        setFlash('warning', trim("{$msg} Email sent to {$result['sent']} of {$result['total']} residents: {$mailError}"));
    }
}

// Quick status actions
if ($action === 'publish' && $id && verifyCsrfToken($csrf)) {
    $db->prepare("UPDATE announcements SET status='published', published_at=NOW() WHERE id=:id")->execute([':id'=>$id]);
    logAudit('UPDATE','Announcements','Published announcement ID: '.$id, $id);
    setFlash('success','Announcement published.');
    emailAnnouncementAndReport($id);
    redirect(BASE_URL . 'admin/announcements.php');
}
if ($action === 'archive' && $id && verifyCsrfToken($csrf)) {
    $db->prepare("UPDATE announcements SET status='archived' WHERE id=:id")->execute([':id'=>$id]);
    logAudit('UPDATE','Announcements','Archived announcement ID: '.$id, $id);
    setFlash('success','Announcement archived.');
    redirect(BASE_URL . 'admin/announcements.php');
}
if ($action === 'delete' && $id && verifyCsrfToken($csrf)) {
    $db->prepare("DELETE FROM announcements WHERE id=:id")->execute([':id'=>$id]);
    logAudit('DELETE','Announcements','Deleted announcement ID: '.$id, $id);
    setFlash('success','Announcement deleted.');
    redirect(BASE_URL . 'admin/announcements.php');
}

// POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('error','Security token invalid.');
        redirect(BASE_URL . 'admin/announcements.php');
    }
    $postAction = $_POST['form_action'] ?? 'add';
    $postId     = (int)($_POST['ann_id'] ?? 0);

    $fields = [
        'title'       => sanitize($_POST['title'] ?? ''),
        'content'     => sanitize($_POST['content'] ?? ''),
        'category'    => sanitize($_POST['category'] ?? 'General'),
        'is_pinned'   => isset($_POST['is_pinned']) ? 1 : 0,
        'status'      => sanitize($_POST['status'] ?? 'draft'),
        'published_at'=> sanitize($_POST['published_at'] ?? ''),
    ];

    if (empty($fields['title'])) { setFlash('error','Title is required.'); redirect(BASE_URL . 'admin/announcements.php?action='.$postAction.'&id='.$postId); }

    $image = null;
    if (!empty($_FILES['image']['name'])) {
        $image = uploadFile($_FILES['image'], 'announcements');
        if (!$image) { setFlash('error','Image upload failed.'); redirect(BASE_URL . 'admin/announcements.php'); }
    }

    $publishedAt = null;
    if ($fields['status'] === 'published') {
        $publishedAt = !empty($fields['published_at']) ? $fields['published_at'] : date('Y-m-d H:i:s');
    }

    try {
        if ($postAction === 'add') {
            $stmt = $db->prepare("INSERT INTO announcements (title, content, category, image, is_pinned, status, published_at, created_by, created_at) VALUES (:t,:c,:cat,:img,:pin,:s,:pub,:by,NOW())");
            $stmt->execute([':t'=>$fields['title'],':c'=>$fields['content'],':cat'=>$fields['category'],':img'=>$image,':pin'=>$fields['is_pinned'],':s'=>$fields['status'],':pub'=>$publishedAt,':by'=>$currentUser['id']]);
            $newId = (int)$db->lastInsertId();
            logAudit('CREATE','Announcements','Added: '.$fields['title'], $newId);
            setFlash('success','Announcement created.');
            setAnnouncementAudience($newId, $_POST['email_audience'] ?? 'all');
            emailAnnouncementAndReport($newId);
        } else {
            $imgSql = $image ? ', image=:img' : '';
            $stmt = $db->prepare("UPDATE announcements SET title=:t, content=:c, category=:cat, is_pinned=:pin, status=:s, published_at=:pub{$imgSql} WHERE id=:id");
            $params = [':t'=>$fields['title'],':c'=>$fields['content'],':cat'=>$fields['category'],':pin'=>$fields['is_pinned'],':s'=>$fields['status'],':pub'=>$publishedAt,':id'=>$postId];
            if ($image) $params[':img'] = $image;
            $stmt->execute($params);
            logAudit('UPDATE','Announcements','Updated: '.$fields['title'], $postId);
            setFlash('success','Announcement updated.');
            if (isset($_POST['email_audience'])) setAnnouncementAudience($postId, $_POST['email_audience']);
            emailAnnouncementAndReport($postId);
        }
    } catch (Exception $e) { setFlash('error','Failed: '.$e->getMessage()); }
    redirect(BASE_URL . 'admin/announcements.php');
}

// Load single for edit/view
$announcement = null;
if (in_array($action, ['edit','view']) && $id) {
    $stmt = $db->prepare("SELECT a.*, u.name as author FROM announcements a LEFT JOIN users u ON a.created_by=u.id WHERE a.id=:id");
    $stmt->execute([':id'=>$id]);
    $announcement = $stmt->fetch();
    if (!$announcement) { setFlash('error','Not found.'); redirect(BASE_URL . 'admin/announcements.php'); }
}
$audiences   = announcementAudiences();
$emailStatus = $announcement ? announcementEmailStatus((int)$announcement['id']) : null;

// List
$filterStatus  = sanitize($_GET['status'] ?? '');
$announcements = [];
if ($action === 'list') {
    if ($filterStatus && in_array($filterStatus, ['draft','published','archived'], true)) {
        $stmt = $db->prepare("SELECT a.*, u.name as author FROM announcements a LEFT JOIN users u ON a.created_by=u.id WHERE a.status=:st ORDER BY a.created_at DESC");
        $stmt->execute([':st' => $filterStatus]);
        $announcements = $stmt->fetchAll();
    } else {
        $filterStatus  = '';
        $announcements = $db->query("SELECT a.*, u.name as author FROM announcements a LEFT JOIN users u ON a.created_by=u.id ORDER BY a.created_at DESC")->fetchAll();
    }
}

$categories = ['General','Health','Education','Social Services','Infrastructure','Events','Emergency','Notice'];
?>

<div class="page-head">
  <div>
    <h1 class="page-title">
      <?= $action === 'add' ? 'New Announcement' : ($action === 'edit' ? 'Edit Announcement' : ($action === 'view' ? 'View Announcement' : 'Announcements')) ?>
    </h1>
    <nav aria-label="breadcrumb"><ol class="breadcrumb mb-0">
      <li class="breadcrumb-item"><a href="<?= BASE_URL ?>admin/dashboard.php">Dashboard</a></li>
      <li class="breadcrumb-item <?= $action === 'list' ? 'active' : '' ?>">
        <?php if ($action !== 'list'): ?><a href="<?= BASE_URL ?>admin/announcements.php">Announcements</a><?php else: ?>Announcements<?php endif; ?>
      </li>
      <?php if ($action !== 'list'): ?><li class="breadcrumb-item active"><?= ucfirst($action) ?></li><?php endif; ?>
    </ol></nav>
  </div>
  <?php if ($action === 'list'): ?>
  <a href="<?= BASE_URL ?>admin/announcements.php?action=add" class="btn btn-primary btn-sm"><i class="fas fa-plus me-1"></i>New Announcement</a>
  <?php else: ?>
  <a href="<?= BASE_URL ?>admin/announcements.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-arrow-left me-1"></i>Back</a>
  <?php endif; ?>
</div>

<?php if ($action === 'list'): ?>
<?php if ($filterStatus): ?>
<div class="alert alert-info d-flex align-items-center gap-2 mb-3 py-2">
  <i class="fas fa-filter"></i>
  <span>Showing <strong><?= ucfirst(htmlspecialchars($filterStatus)) ?></strong> announcements only.
    <a href="<?= BASE_URL ?>admin/announcements.php" class="alert-link ms-2">View all</a>
  </span>
</div>
<?php endif; ?>
<div class="card">
  <div class="card-body p-0">
    <table class="table table-hover datatable mb-0">
      <thead><tr><th>#</th><th>Title</th><th>Category</th><th>Status</th><th>Pinned</th><th>Published</th><th>Author</th><th class="no-print">Actions</th></tr></thead>
      <tbody>
        <?php foreach ($announcements as $i => $a): ?>
        <tr>
          <td><?= $i+1 ?></td>
          <td class="fw-semibold"><?= htmlspecialchars(truncate($a['title'],50)) ?></td>
          <td><span class="badge bg-info-subtle text-info"><?= htmlspecialchars($a['category']) ?></span></td>
          <td><span class="badge badge-status-<?= $a['status'] ?>"><?= ucfirst($a['status']) ?></span></td>
          <td><?= $a['is_pinned'] ? '<i class="fas fa-thumbtack text-warning"></i>' : '' ?></td>
          <td><small><?= $a['published_at'] ? formatDateTime($a['published_at']) : 'Not published' ?></small></td>
          <td><?= htmlspecialchars($a['author'] ?? 'N/A') ?></td>
          <td class="no-print">
            <a href="<?= BASE_URL ?>admin/announcements.php?action=view&id=<?= $a['id'] ?>" class="btn btn-info btn-icon me-1" title="View"><i class="fas fa-eye"></i></a>
            <a href="<?= BASE_URL ?>admin/announcements.php?action=edit&id=<?= $a['id'] ?>" class="btn btn-warning btn-icon me-1" title="Edit"><i class="fas fa-edit"></i></a>
            <?php if ($a['status'] !== 'published'): ?>
              <a href="<?= BASE_URL ?>admin/announcements.php?action=publish&id=<?= $a['id'] ?>&csrf=<?= generateCsrfToken() ?>"
                 class="btn btn-success btn-icon me-1" data-confirm="Publish this announcement?" title="Publish"><i class="fas fa-paper-plane"></i></a>
            <?php endif; ?>
            <?php if ($a['status'] === 'published'): ?>
              <a href="<?= BASE_URL ?>admin/announcements.php?action=archive&id=<?= $a['id'] ?>&csrf=<?= generateCsrfToken() ?>"
                 class="btn btn-secondary btn-icon me-1" data-confirm="Archive this announcement?" title="Archive"><i class="fas fa-archive"></i></a>
            <?php endif; ?>
            <a href="<?= BASE_URL ?>admin/announcements.php?action=delete&id=<?= $a['id'] ?>&csrf=<?= generateCsrfToken() ?>"
               class="btn btn-danger btn-icon" data-confirm-delete="<?= htmlspecialchars($a['title']) ?>" title="Delete"><i class="fas fa-trash"></i></a>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php elseif ($action === 'view' && $announcement): ?>
<div class="card" style="max-width:760px;">
  <div class="card-header d-flex justify-content-between align-items-center">
    <span><i class="fas fa-eye me-2"></i>Preview</span>
    <div>
      <a href="<?= BASE_URL ?>admin/announcements.php?action=edit&id=<?= $id ?>" class="btn btn-warning btn-sm me-2"><i class="fas fa-edit me-1"></i>Edit</a>
      <span class="badge badge-status-<?= $announcement['status'] ?> fs-6"><?= ucfirst($announcement['status']) ?></span>
    </div>
  </div>
  <div class="card-body">
    <?php if (!empty($announcement['image'])): ?>
      <img src="<?= UPLOAD_URL ?>announcements/<?= htmlspecialchars($announcement['image']) ?>" class="img-fluid rounded mb-3" alt="">
    <?php endif; ?>
    <div class="d-flex gap-2 mb-3 flex-wrap">
      <span class="badge bg-info-subtle text-info"><?= htmlspecialchars($announcement['category']) ?></span>
      <?php if ($announcement['is_pinned']): ?><span class="badge bg-warning-subtle text-warning"><i class="fas fa-thumbtack me-1"></i>Pinned</span><?php endif; ?>
      <span class="text-muted small"><i class="fas fa-calendar me-1"></i><?= formatDate($announcement['published_at'] ?: $announcement['created_at']) ?></span>
      <span class="text-muted small"><i class="fas fa-user me-1"></i><?= htmlspecialchars($announcement['author'] ?? 'N/A') ?></span>
    </div>
    <h4 class="fw-bold"><?= htmlspecialchars($announcement['title']) ?></h4>
    <div class="mt-3" style="line-height:1.8;"><?= nl2br(htmlspecialchars($announcement['content'])) ?></div>
  </div>
</div>

<?php elseif (in_array($action, ['add','edit'])): ?>
<div class="card" style="max-width:760px;">
  <div class="card-header"><i class="fas fa-<?= $action==='add'?'plus':'edit' ?> me-2 text-primary"></i><?= ucfirst($action) ?> Announcement</div>
  <div class="card-body">
    <form method="POST" enctype="multipart/form-data" data-loading>
      <input type="hidden" name="csrf_token"   value="<?= generateCsrfToken() ?>">
      <input type="hidden" name="form_action"  value="<?= $action ?>">
      <?php if ($action === 'edit'): ?><input type="hidden" name="ann_id" value="<?= $id ?>"><?php endif; ?>
      <div class="mb-3"><label class="form-label">Title *</label>
        <input type="text" name="title" class="form-control" value="<?= htmlspecialchars($announcement['title'] ?? '') ?>" required></div>
      <div class="mb-3"><label class="form-label">Content *</label>
        <textarea name="content" class="form-control" rows="8" maxlength="5000" required><?= htmlspecialchars($announcement['content'] ?? '') ?></textarea></div>
      <div class="row g-3 mb-3">
        <div class="col-md-4"><label class="form-label">Category</label>
          <select name="category" class="form-select">
            <?php foreach ($categories as $cat): ?>
              <option value="<?= $cat ?>" <?= ($announcement['category'] ?? 'General') === $cat ? 'selected' : '' ?>><?= $cat ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="col-md-4"><label class="form-label">Status</label>
          <select name="status" class="form-select">
            <option value="draft" <?= ($announcement['status'] ?? 'draft') === 'draft' ? 'selected' : '' ?>>Draft</option>
            <option value="published" <?= ($announcement['status'] ?? '') === 'published' ? 'selected' : '' ?>>Published</option>
            <option value="archived" <?= ($announcement['status'] ?? '') === 'archived' ? 'selected' : '' ?>>Archived</option>
          </select></div>
        <div class="col-md-4"><label class="form-label">Publish Date/Time</label>
          <input type="datetime-local" name="published_at" class="form-control" value="<?= !empty($announcement['published_at']) ? date('Y-m-d\TH:i', strtotime($announcement['published_at'])) : '' ?>"></div>
      </div>
      <div class="row g-3 mb-3">
        <div class="col-md-8"><label class="form-label">Image</label>
          <?php if (!empty($announcement['image'])): ?>
            <div class="mb-2"><img src="<?= UPLOAD_URL ?>announcements/<?= htmlspecialchars($announcement['image']) ?>" style="max-height:80px;border-radius:6px;" alt=""></div>
          <?php endif; ?>
          <input type="file" name="image" class="form-control" accept="image/*" data-preview="annImgPreview">
          <img id="annImgPreview" src="" alt="" style="max-height:80px;border-radius:6px;display:none;margin-top:8px;"></div>
        <div class="col-md-8"><label class="form-label"><i class="fas fa-envelope me-1"></i>Email to residents</label>
          <?php if (!empty($emailStatus['sent_at'])): ?>
            <div class="form-control-plaintext small text-muted">Already emailed to <?= (int)$emailStatus['recipients'] ?> (<?= htmlspecialchars($audiences[$emailStatus['audience']] ?? $emailStatus['audience']) ?>) on <?= formatDateTime($emailStatus['sent_at']) ?>. It will not be sent again.</div>
          <?php else: $chosen = $emailStatus['audience'] ?? 'all'; ?>
            <select name="email_audience" class="form-select">
              <?php foreach ($audiences as $val => $label): $n = $val === 'none' ? null : count(announcementRecipients($val)); ?>
                <option value="<?= htmlspecialchars($val) ?>" <?= $chosen === $val ? 'selected' : '' ?>><?= htmlspecialchars($label) ?><?= $n !== null ? " ({$n} with email)" : '' ?></option>
              <?php endforeach; ?>
            </select>
            <div class="form-text">Sent once, when the announcement is first published.</div>
          <?php endif; ?></div>
        <div class="col-md-4 d-flex align-items-end">
          <div class="form-check form-switch mb-3">
            <input class="form-check-input" type="checkbox" name="is_pinned" id="is_pinned" <?= !empty($announcement['is_pinned']) ? 'checked' : '' ?>>
            <label class="form-check-label" for="is_pinned"><i class="fas fa-thumbtack me-1 text-warning"></i>Pin to top</label>
          </div>
        </div>
      </div>
      <button type="submit" class="btn btn-primary"><i class="fas fa-save me-2"></i>Save</button>
      <a href="<?= BASE_URL ?>admin/announcements.php" class="btn btn-outline-secondary ms-2">Cancel</a>
    </form>
  </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
