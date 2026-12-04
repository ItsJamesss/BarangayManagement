<?php
/**
 * DocuNest - Public portal footer + shared scripts.
 * Include just before </body> on pages that include portal-header.php.
 */
$pf         = getSettings();
$pfBarangay = $pf['barangay_name'] ?? 'Barangay Mahayahay';
$pfSystem   = $pf['system_name']   ?? 'DocuNest';
?>
<footer class="site-footer pt-footer">
  <div class="container">
    <div class="pt-footer-grid">
      <div class="pt-footer-brand">
        <span class="pt-footer-mark docunest-brand-mark" aria-hidden="true">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M2.5 10.5L12 2.5L21.5 10.5V20C21.5 20.8 20.8 21.5 20 21.5H4C3.2 21.5 2.5 20.8 2.5 20V10.5Z" fill="#1D4ED8" stroke="#38BDF8" stroke-width="1.8" stroke-linejoin="round"/>
            <path d="M7.5 10C7.5 9.4 7.9 9 8.5 9H13.5L16.5 12V18C16.5 18.6 16.1 19 15.5 19H8.5C7.9 19 7.5 18.6 7.5 18V10Z" fill="#FFFFFF"/>
            <path d="M13.5 9V12H16.5" stroke="#94A3B8" stroke-width="1.2" stroke-linejoin="round"/>
            <line x1="9.5" y1="13" x2="12.5" y2="13" stroke="#2563EB" stroke-width="1.3" stroke-linecap="round"/>
            <line x1="9.5" y1="15" x2="14.5" y2="15" stroke="#2563EB" stroke-width="1.3" stroke-linecap="round"/>
            <line x1="9.5" y1="17" x2="13.5" y2="17" stroke="#2563EB" stroke-width="1.3" stroke-linecap="round"/>
          </svg>
        </span>
        <span>
          <span class="brand-name">DocuNest</span>
          <span class="brand-sub">Barangay E-Record Management System</span>
        </span>
      </div>

      <p class="pt-footer-tagline">Digitizing barangay records, simplifying transactions, and delivering faster, safer, and more efficient public service.</p>

      <nav class="pt-footer-col" aria-label="Quick links">
        <h2 class="pt-footer-title" style="margin: 0 0 10px; font-size: .8rem; font-weight: 700; color: #FFFFFF; letter-spacing: .02em;">Quick Links</h2>
        <ul class="pt-footer-links" style="list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 0; font-size: .875rem; line-height: 1.55;">
          <li style="margin: 0; padding: 0; line-height: 1.55;"><a href="<?= BASE_URL ?>" style="color: #DCE4F7; text-decoration: none; display: inline-block; line-height: 1.55; padding: 0;">Home</a></li>
          <li style="margin: 0; padding: 0; line-height: 1.55;"><a href="<?= BASE_URL ?>resident/signup.php" style="color: #DCE4F7; text-decoration: none; display: inline-block; line-height: 1.55; padding: 0;">Resident Registration</a></li>
          <li style="margin: 0; padding: 0; line-height: 1.55;"><a href="<?= BASE_URL ?>track-request.php" style="color: #DCE4F7; text-decoration: none; display: inline-block; line-height: 1.55; padding: 0;">Track Request</a></li>
          <li style="margin: 0; padding: 0; line-height: 1.55;"><a href="<?= BASE_URL ?>login.php" style="color: #DCE4F7; text-decoration: none; display: inline-block; line-height: 1.55; padding: 0;">Sign in</a></li>
        </ul>
      </nav>

      <nav class="pt-footer-col" aria-label="Support">
        <h2 class="pt-footer-title">Office Location</h2>
        <div class="pt-footer-location-block d-flex align-items-start gap-2 pt-1 text-white-50">
          <i class="fas fa-location-dot text-info mt-1" aria-hidden="true"></i>
          <div>
            <strong class="text-white d-block">Barangay Mahayahay</strong>
            <span>Lingig, Surigao del Sur</span>
          </div>
        </div>
      </nav>

      <div class="pt-footer-privacy" id="privacy">
        <i class="fas fa-shield-halved" aria-hidden="true"></i>
        <div>
          <h2 class="pt-footer-title">Data Privacy &amp; Security</h2>
          <p>Protected under the <strong>Data Privacy Act of 2012 (RA&nbsp;10173)</strong>. Resident records are kept encrypted and confidential on official barangay infrastructure.</p>
        </div>
      </div>
    </div>

    <div class="footer-bottom pt-footer-bottom d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div class="d-flex align-items-center gap-2">
        <i class="fas fa-location-dot text-info" aria-hidden="true"></i>
        <span class="text-white"><strong>Barangay Mahayahay</strong> &middot; Lingig, Surigao del Sur</span>
      </div>
      <span>&copy; <?= date('Y') ?> DocuNest &middot; Barangay E-Record Management System</span>
    </div>
  </div>
</footer>

<script src="<?= BASE_URL ?>assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
<script src="<?= asset('assets/js/portal.js') ?>"></script>
