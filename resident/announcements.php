<?php
/**
 * DocuNest - Resident Portal: Announcements
 */
$page_title = 'Announcements';
require_once __DIR__ . '/includes/sidebar.php';

$announcements = [];
try {
    $announcements = $db->query("SELECT id, title, content, category, is_pinned, published_at FROM announcements 
                                 WHERE status = 'published'
                                 ORDER BY is_pinned DESC, published_at DESC LIMIT 50")->fetchAll();
} catch (Exception $e) {}

$h = fn($s) => htmlspecialchars((string)$s);
?>
<div class="dash">

  <!-- Header -->
  <div class="dash-section-head mb-4">
    <div>
      <h2>Announcements &amp; Advisories</h2>
      <p>Official community notices, schedules, and public advisories from Barangay Mahayahay.</p>
    </div>
  </div>

  <div class="row">
    <div class="col-xl-9 col-lg-10">
      <?php if (!$announcements): ?>
        <div class="dash-panel">
          <div class="dash-panel-body py-5 text-center text-muted">
            <i class="fas fa-bullhorn fa-3x mb-3 text-secondary opacity-50"></i>
            <h5 class="fw-semibold text-dark">No Announcements Right Now</h5>
            <p class="small mb-0">Check back regularly for community news, assembly dates, and weather advisories.</p>
          </div>
        </div>
      <?php else: ?>
        <div class="d-flex flex-column gap-3">
          <?php foreach ($announcements as $a): ?>
            <div class="card border-0 shadow-sm" style="border-radius:14px; border:1px solid #E2E8F0 !important;">
              <div class="card-body p-4">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                  <div class="d-flex align-items-center gap-2">
                    <?php if (!empty($a['is_pinned'])): ?>
                      <span class="badge bg-danger-subtle text-danger border border-danger-subtle px-2 py-1">
                        <i class="fas fa-thumbtack me-1"></i> Pinned
                      </span>
                    <?php endif; ?>
                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2 py-1 text-capitalize">
                      <?= $h($a['category'] ?? 'General') ?>
                    </span>
                  </div>
                  <span class="text-muted small">
                    <i class="far fa-clock me-1"></i> <?= formatDate($a['published_at']) ?>
                  </span>
                </div>
                <h5 class="fw-bold text-dark mb-2"><?= $h($a['title']) ?></h5>
                <div class="text-secondary" style="font-size:0.93rem; line-height: 1.6; white-space: pre-line;">
                  <?= $h($a['content']) ?>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

</div><!-- /.dash -->

<?php require_once __DIR__ . '/includes/footer.php'; ?>

