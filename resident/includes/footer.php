  </div><!-- /.page-content -->

  <!-- Footer -->
  <footer class="app-footer mt-auto">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
      <span>
        &copy; <?= date('Y') ?> <?= htmlspecialchars(getSetting('barangay_name', 'Barangay Mahayahay')) ?>
        &middot; <?= htmlspecialchars(getSetting('system_name', 'DocuNest')) ?>
      </span>
      <span><i class="fas fa-shield-halved me-1"></i>Resident Portal &middot; Official E-Record System</span>
    </div>
  </footer>

</div><!-- /.main-content -->

<!-- Bootstrap 5.3 JS Bundle -->
<script src="<?= BASE_URL ?>assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
<!-- SweetAlert2 -->
<script src="<?= BASE_URL ?>assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
<!-- Custom App JS (powers sidebar toggle, tooltips, responsive layout) -->
<script src="<?= asset('assets/js/app.js') ?>"></script>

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

