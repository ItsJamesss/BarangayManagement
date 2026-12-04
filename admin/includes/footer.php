  </div><!-- /.page-content -->

  <!-- Footer -->
  <footer class="app-footer mt-auto">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
      <span>
        &copy; <?= date('Y') ?> <?= htmlspecialchars(getSetting('barangay_name', 'Barangay Mahayahay')) ?>
        &middot; <?= htmlspecialchars(getSetting('system_name', 'DocuNest')) ?> v<?= APP_VERSION ?>
      </span>
      <span><i class="fas fa-lock me-1"></i>For official use only</span>
    </div>
  </footer>

</div><!-- /.main-content -->

<!-- Bootstrap 5.3 JS Bundle -->
<script src="<?= BASE_URL ?>assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
<!-- DataTables JS -->
<script src="<?= BASE_URL ?>assets/vendor/datatables/jquery.dataTables.min.js"></script>
<script src="<?= BASE_URL ?>assets/vendor/datatables/dataTables.bootstrap5.min.js"></script>
<!-- SweetAlert2 -->
<script src="<?= BASE_URL ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
<!-- Custom App JS -->
<script src="<?= asset('assets/js/app.js') ?>"></script>
<!-- Live counts, badges, activity feed and new-work toasts -->
<script src="<?= asset('assets/js/live.js') ?>"></script>

<!-- Offline-first: sync status pill + background sync tick -->
<script>
(function () {
  const pill = document.getElementById('syncPill');
  if (!pill) return;
  async function tick() {
    try {
      const r = await fetch(BASE_URL + 'admin/sync-tick.php', { cache: 'no-store' });
      if (!r.ok) return;
      const s = await r.json();
      pill.dataset.state = s.state;
      pill.querySelector('.sync-text').textContent = s.label;
      pill.title = s.error ? s.error : 'Barangay hall server on the LAN. ' + s.label;
    } catch (e) {
      pill.dataset.state = 'error';
      pill.querySelector('.sync-text').textContent = 'Server unreachable';
    }
  }
  tick();
  setInterval(tick, 120000);
})();
</script>

<!-- Topbar date / time -->
<script>
(function () {
  const el = document.getElementById('topbar-clock');
  if (!el) return;
  function tick() {
    const now = new Date();
    const d = now.toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric' });
    const t = now.toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' });
    el.textContent = d + ' · ' + t;
  }
  tick();
  setInterval(tick, 30000);
})();
</script>
</body>
</html>
