<?php
/**
 * DocuNest - Resident Portal: Household
 */
$page_title = 'Household';
require_once __DIR__ . '/includes/sidebar.php';
require_once __DIR__ . '/../includes/aid.php';

$household = null;
$members = [];
$rid = (int)($resident['id'] ?? 0);

if ($rid) {
    $ctx = aidResolveResident($rid);
    $household = $ctx['household'] ?? null;
    if ($household) {
        $st = $db->prepare("SELECT resident_id, relationship FROM household_members WHERE household_id = ?");
        $st->execute([$household['id']]);
        $rel = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($ctx['members'] as $m) {
            $members[] = [
                'name'        => trim($m['first_name'] . ' ' . $m['last_name']),
                'role'        => (int)$m['id'] === (int)$household['head_resident_id'] ? 'Head of Household' : ($rel[$m['id']] ?? 'Member'),
                'me'          => (int)$m['id'] === $rid,
                'head'        => (int)$m['id'] === (int)$household['head_resident_id'],
                'resident_no' => $m['resident_no'] ?? '',
                'gender'      => $m['gender'] ?? 'N/A',
                'dob'         => $m['date_of_birth'] ?? '',
                'age'         => !empty($m['date_of_birth']) ? getAge($m['date_of_birth']) : null,
            ];
        }
        usort($members, fn($a, $b) => $b['head'] <=> $a['head']);
    }
}

$h = fn($s) => htmlspecialchars((string)$s);
?>
<div class="dash">

  <!-- Header -->
  <div class="dash-section-head mb-4">
    <div>
      <h2>My Household</h2>
      <p>Official household members and registry on record with Barangay Mahayahay.</p>
    </div>
  </div>

  <?php if ($household): ?>
    <!-- Household Info Banner -->
    <div class="row g-3 mb-4">
      <div class="col-sm-6 col-lg-3">
        <div class="dash-stat">
          <div class="dash-stat-head">
            <span class="dash-stat-icon"><i class="fas fa-house-chimney"></i></span>
            <span class="dash-stat-label">Household Number</span>
          </div>
          <div class="dash-stat-value mono tabular" style="font-size:1.35rem;"><?= $h($household['household_no']) ?></div>
          <div class="dash-stat-note">Official registry number</div>
        </div>
      </div>
      <div class="col-sm-6 col-lg-3">
        <div class="dash-stat">
          <div class="dash-stat-head">
            <span class="dash-stat-icon" style="background:#EFF6FF;color:#2563EB;"><i class="fas fa-users"></i></span>
            <span class="dash-stat-label">Total Members</span>
          </div>
          <div class="dash-stat-value tabular"><?= count($members) ?></div>
          <div class="dash-stat-note">Registered family members</div>
        </div>
      </div>
      <div class="col-sm-6 col-lg-3">
        <div class="dash-stat">
          <div class="dash-stat-head">
            <span class="dash-stat-icon" style="background:#EDE9FE;color:#7C3AED;"><i class="fas fa-crown"></i></span>
            <span class="dash-stat-label">Head of Family</span>
          </div>
          <div class="dash-stat-value text-truncate" style="font-size:1.15rem;" title="<?= $h($members[0]['name'] ?? 'N/A') ?>">
            <?= $h($members[0]['name'] ?? 'N/A') ?>
          </div>
          <div class="dash-stat-note">Household representative</div>
        </div>
      </div>
      <div class="col-sm-6 col-lg-3">
        <div class="dash-stat">
          <div class="dash-stat-head">
            <span class="dash-stat-icon" style="background:var(--success-bg);color:var(--success-fg);"><i class="fas fa-location-dot"></i></span>
            <span class="dash-stat-label">Location</span>
          </div>
          <div class="dash-stat-value text-truncate" style="font-size:1.15rem;">
            <?= $h($resident['purok_name'] ?? 'Mahayahay') ?>
          </div>
          <div class="dash-stat-note"><?= $h($resident['address'] ?: 'Barangay Mahayahay') ?></div>
        </div>
      </div>
    </div>

    <!-- Members Panel -->
    <div class="dash-panel">
      <div class="dash-panel-head">
        <div>
          <h3>Household Members</h3>
          <p>Family members registered under this household</p>
        </div>
      </div>
      <div class="dash-panel-body p-0">
        <div class="table-responsive">
          <table class="table table-hover align-middle mb-0" style="font-size:0.92rem;">
            <thead class="table-light">
              <tr>
                <th class="ps-4">Member Name</th>
                <th>Relationship / Role</th>
                <th>Resident No.</th>
                <th>Sex</th>
                <th>Age</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($members as $m): ?>
                <tr>
                  <td class="ps-4">
                    <div class="d-flex align-items-center gap-3">
                      <div class="rd-member-avatar<?= $m['head'] ? ' is-head' : '' ?>" style="width:38px;height:38px;font-size:0.95rem;">
                        <?= $h(mb_strtoupper(mb_substr($m['name'], 0, 1))) ?>
                      </div>
                      <div>
                        <strong class="text-dark"><?= $h($m['name']) ?></strong>
                        <?php if ($m['me']): ?>
                          <span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-1">You</span>
                        <?php endif; ?>
                      </div>
                    </div>
                  </td>
                  <td>
                    <?php if ($m['head']): ?>
                      <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle px-2 py-1">
                        <i class="fas fa-crown me-1"></i> Head of Household
                      </span>
                    <?php else: ?>
                      <span class="text-secondary"><?= $h($m['role']) ?></span>
                    <?php endif; ?>
                  </td>
                  <td class="mono small"><?= $h($m['resident_no']) ?></td>
                  <td><?= $h($m['gender']) ?></td>
                  <td><?= $m['age'] !== null ? $m['age'] . ' yrs old' : 'N/A' ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <p class="text-muted small mt-3">
      <i class="fas fa-circle-info me-1"></i>
      To add family members or update relationships, please visit the barangay hall with your household record number.
    </p>

  <?php else: ?>
    <!-- No Household Found -->
    <div class="dash-panel">
      <div class="dash-panel-body py-5 text-center text-muted">
        <i class="fas fa-house-chimney-crack fa-3x mb-3 text-secondary opacity-50"></i>
        <h5 class="fw-semibold text-dark">No Household Linked</h5>
        <p class="small mb-3">Your resident account is not currently linked to a registered household.</p>
        <p class="form-text small mb-0 text-muted">
          Visit the barangay hall and present your proof of residence to link your record to your family's household.
        </p>
      </div>
    </div>
  <?php endif; ?>

</div><!-- /.dash -->

<?php require_once __DIR__ . '/includes/footer.php'; ?>
