<?php
/**
 * DocuNest - Public Landing Page
 * Barangay Mahayahay E-Record Management System
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';

$settings = getSettings();
$barangayName = $settings['barangay_name'] ?? 'Barangay Mahayahay';
$systemName   = $settings['system_name']   ?? 'DocuNest';
$captainName  = $settings['captain_name']  ?? 'Hon. Fredie P. Cayao';
$municipality = $settings['municipality']  ?? 'Municipality of Lingig';
$province     = $settings['province']      ?? 'Surigao del Sur';
$logo         = $settings['barangay_logo']     ?? '';
$logo2        = $settings['municipality_logo'] ?? '';

// Fetch published announcements
$announcements = [];
try {
    $db = getDB();
    $stmt = $db->prepare(
        "SELECT a.*, u.name as author
         FROM announcements a
         LEFT JOIN users u ON a.created_by = u.id
         WHERE a.status = 'published'
         ORDER BY a.is_pinned DESC, a.published_at DESC
         LIMIT 20"
    );
    $stmt->execute();
    $announcements = $stmt->fetchAll();
} catch (Exception $e) {
    // DB not yet set up - show empty state
}

// Get unique categories for filter
$categories = array_unique(array_column($announcements, 'category'));

// Hero stats
$totalResidents  = 0;
$totalHouseholds = 0;
$pendingRequests = 0;
try {
    ['residents' => $totalResidents, 'households' => $totalHouseholds, 'pendingRequests' => $pendingRequests] = portalStats();
} catch (Exception $e) {}
?>
<?php
$hasLogo  = !empty($logo)  && file_exists(UPLOAD_PATH . 'logos/' . $logo);
$hasLogo2 = !empty($logo2) && file_exists(UPLOAD_PATH . 'logos/' . $logo2);
$captainInitial = strtoupper(substr(trim(preg_replace('/^Hon\.?\s*/i', '', $captainName)), 0, 1));

// Shown once after a resident submits a certificate request
$certSubmitted = $_SESSION['cert_submitted'] ?? null;
unset($_SESSION['cert_submitted']);
?>
<!DOCTYPE html>
<html lang="en" data-theme="portal" data-bs-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>DocuNest — Barangay E-Record Management System</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@700;800;900&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/bootstrap/bootstrap.min.css">
<link rel="stylesheet" href="<?= BASE_URL ?>assets/vendor/fontawesome/css/all.min.css">
<link rel="stylesheet" href="<?= asset('assets/css/public.css') ?>">
</head>
<body>

<?php require __DIR__ . '/includes/portal-header.php'; ?>

<!-- ════════════════ DOCUNEST HERO ════════════════ -->
<section class="docunest-hero" id="main" tabindex="-1" aria-labelledby="heroTitle">
  <div class="container">
    <div class="row align-items-center g-5">
      <!-- Left Column: Content & Information -->
      <div class="col-lg-6 docunest-hero-content">
        <!-- Official Government Badge -->
        <div class="docunest-badge mb-3">
          <i class="fas fa-shield-halved me-2" aria-hidden="true"></i>
          <span>Official Barangay E-Record System</span>
        </div>

        <!-- Main Heading: DocuNest -->
        <h1 class="docunest-hero-title" id="heroTitle">DocuNest</h1>

        <!-- Subtitle: Barangay E-Record Management System -->
        <h2 class="docunest-hero-subtitle">Barangay E-Record Management System</h2>

        <!-- Description -->
        <p class="docunest-hero-desc">
          “Digitizing barangay records, simplifying transactions, and delivering faster, safer, and more efficient public service.”
        </p>

        <!-- Call-to-Action Buttons -->
        <div class="docunest-hero-actions d-flex flex-wrap gap-3 mb-4">
          <a href="<?= BASE_URL ?>resident/signup.php" class="btn btn-primary docunest-btn-primary">
            <i class="fas fa-user-plus me-1" aria-hidden="true"></i>
            Resident Registration
          </a>
          <a href="<?= BASE_URL ?>track-request.php" class="btn btn-ghost-light docunest-btn-ghost">
            <i class="fas fa-magnifying-glass me-1" aria-hidden="true"></i>
            Track Request
          </a>
        </div>

        <!-- Location Information near bottom-left corner -->
        <div class="docunest-hero-location d-flex align-items-center gap-2">
          <i class="fas fa-location-dot" aria-hidden="true"></i>
          <div>
            <div class="docunest-location-brgy">Barangay Mahayahay</div>
            <div class="docunest-location-sub">Lingig, Surigao del Sur</div>
          </div>
        </div>
      </div>

      <!-- Right Column: Vector Illustration (Laptop, Records, Documents, Folder, Shield) -->
      <div class="col-lg-6 docunest-hero-visual">
        <svg class="docunest-hero-art" viewBox="0 0 640 430" fill="none" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Illustration of DocuNest digital record management system featuring a laptop dashboard, resident record, official certificates, records folder, and security shield">
          <defs>
            <radialGradient id="dnGlow" cx="50%" cy="50%" r="50%">
              <stop offset="0%" stop-color="#1D4ED8" stop-opacity="0.32"/>
              <stop offset="100%" stop-color="#0F172A" stop-opacity="0"/>
            </radialGradient>
            <linearGradient id="dnScreen" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stop-color="#0F1F47"/>
              <stop offset="100%" stop-color="#081430"/>
            </linearGradient>
            <linearGradient id="dnShield" x1="0" y1="0" x2="1" y2="1">
              <stop offset="0%" stop-color="#2563EB"/>
              <stop offset="100%" stop-color="#0D2E80"/>
            </linearGradient>
            <linearGradient id="dnGold" x1="0" y1="0" x2="1" y2="1">
              <stop offset="0%" stop-color="#FBBF24"/>
              <stop offset="100%" stop-color="#D97706"/>
            </linearGradient>
            <filter id="dnShadow" x="-20%" y="-20%" width="140%" height="140%">
              <feDropShadow dx="0" dy="16" stdDeviation="16" flood-color="#020817" flood-opacity="0.55"/>
            </filter>
          </defs>

          <!-- Ambient background glow -->
          <circle cx="330" cy="215" r="210" fill="url(#dnGlow)"/>

          <!-- Tech dot grid -->
          <g fill="#38BDF8" opacity="0.15">
            <circle cx="90" cy="70" r="1.5"/><circle cx="115" cy="70" r="1.5"/><circle cx="140" cy="70" r="1.5"/>
            <circle cx="90" cy="95" r="1.5"/><circle cx="115" cy="95" r="1.5"/><circle cx="140" cy="95" r="1.5"/>
            <circle cx="530" cy="280" r="1.5"/><circle cx="555" cy="280" r="1.5"/><circle cx="580" cy="280" r="1.5"/>
            <circle cx="530" cy="305" r="1.5"/><circle cx="555" cy="305" r="1.5"/><circle cx="580" cy="305" r="1.5"/>
          </g>

          <!-- 1. LAPTOP & DIGITAL DASHBOARD -->
          <ellipse cx="320" cy="375" rx="230" ry="14" fill="#020617" opacity="0.6"/>
          <path d="M120 355 L520 355 L542 372 H98 Z" fill="#1E293B" stroke="#334155" stroke-width="1.8"/>
          <rect x="270" y="358" width="100" height="7" rx="2.5" fill="#0F172A"/>
          <rect x="98" y="372" width="444" height="4" rx="2" fill="#090E17"/>

          <!-- Laptop Display outer lid -->
          <rect x="150" y="90" width="340" height="265" rx="14" fill="#0F172A" stroke="#334155" stroke-width="2.5"/>
          <circle cx="320" cy="100" r="2.5" fill="#475569"/>

          <!-- Screen inner display -->
          <rect x="162" y="108" width="316" height="236" rx="6" fill="url(#dnScreen)"/>

          <!-- Screen App Bar -->
          <rect x="162" y="108" width="316" height="28" fill="#0A183D" stroke="#1E293B" stroke-width="0.5"/>
          <circle cx="178" cy="122" r="3.5" fill="#EF4444"/>
          <circle cx="189" cy="122" r="3.5" fill="#F59E0B"/>
          <circle cx="200" cy="122" r="3.5" fill="#10B981"/>
          <text x="215" y="126" fill="#93C5FD" font-size="8.5" font-weight="600" font-family="'Plus Jakarta Sans', sans-serif">DocuNest E-Record Portal &middot; Barangay Mahayahay</text>

          <!-- Screen Content: Mini Stats Row -->
          <g transform="translate(172, 144)">
            <!-- Stat 1: Residents -->
            <rect x="0" y="0" width="92" height="38" rx="5" fill="#0C2050" stroke="#1D4ED8" stroke-width="1"/>
            <text x="8" y="14" fill="#93C5FD" font-size="7" font-weight="600" font-family="'Plus Jakarta Sans', sans-serif">TOTAL RESIDENTS</text>
            <rect x="8" y="21" width="38" height="10" rx="3" fill="#FFFFFF" opacity="0.85"/>
            <rect x="68" y="10" width="16" height="16" rx="3" fill="#1E3A8A"/>
            <path d="M72 20 C72 17 74 15 76 15 C78 15 80 17 80 20 Z" fill="#60A5FA"/>
            <circle cx="76" cy="14" r="2" fill="#60A5FA"/>

            <!-- Stat 2: Households -->
            <rect x="100" y="0" width="92" height="38" rx="5" fill="#0C2050" stroke="#1D4ED8" stroke-width="1"/>
            <text x="108" y="14" fill="#93C5FD" font-size="7" font-weight="600" font-family="'Plus Jakarta Sans', sans-serif">HOUSEHOLDS</text>
            <rect x="108" y="21" width="28" height="10" rx="3" fill="#FFFFFF" opacity="0.85"/>
            <rect x="168" y="10" width="16" height="16" rx="3" fill="#1E3A8A"/>
            <path d="M172 21 V18 L176 15 L180 18 V21 Z" fill="#38BDF8"/>

            <!-- Stat 3: Clearances / Verified -->
            <rect x="200" y="0" width="96" height="38" rx="5" fill="#0C2050" stroke="#1D4ED8" stroke-width="1"/>
            <text x="208" y="14" fill="#93C5FD" font-size="7" font-weight="600" font-family="'Plus Jakarta Sans', sans-serif">RECORD STATUS</text>
            <text x="208" y="30" fill="#34D399" font-size="11" font-weight="800" font-family="'Plus Jakarta Sans', sans-serif">VERIFIED</text>
            <circle cx="282" cy="19" r="6" fill="#065F46"/>
            <path d="M279 19 L281 21 L285 17" stroke="#34D399" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>
          </g>

          <!-- Screen Content: Records Table Grid -->
          <g transform="translate(172, 192)">
            <rect x="0" y="0" width="296" height="140" rx="6" fill="#08173B" stroke="#172F66" stroke-width="1"/>
            <rect x="0" y="0" width="296" height="22" rx="6" fill="#0D2357"/>
            <text x="10" y="15" fill="#94A3B8" font-size="7.5" font-weight="700" font-family="'Plus Jakarta Sans', sans-serif">NAME</text>
            <text x="120" y="15" fill="#94A3B8" font-size="7.5" font-weight="700" font-family="'Plus Jakarta Sans', sans-serif">RESIDENT ID</text>
            <text x="210" y="15" fill="#94A3B8" font-size="7.5" font-weight="700" font-family="'Plus Jakarta Sans', sans-serif">VERIFICATION</text>

            <!-- Row 1 -->
            <line x1="0" y1="46" x2="296" y2="46" stroke="#132B66" stroke-width="0.8"/>
            <circle cx="16" cy="34" r="5" fill="#2563EB"/>
            <rect x="27" y="30" width="72" height="7" rx="3.5" fill="#FFFFFF" opacity="0.8"/>
            <rect x="120" y="30" width="70" height="7" rx="3.5" fill="#93C5FD" opacity="0.55"/>
            <rect x="210" y="27" width="54" height="14" rx="7" fill="#064E3B"/>
            <text x="217" y="37" fill="#6EE7B7" font-size="6.5" font-weight="700">MATCHED</text>

            <!-- Row 2 -->
            <line x1="0" y1="72" x2="296" y2="72" stroke="#132B66" stroke-width="0.8"/>
            <circle cx="16" cy="59" r="5" fill="#7C3AED"/>
            <rect x="27" y="55" width="66" height="7" rx="3.5" fill="#FFFFFF" opacity="0.8"/>
            <rect x="120" y="55" width="70" height="7" rx="3.5" fill="#93C5FD" opacity="0.55"/>
            <rect x="210" y="52" width="54" height="14" rx="7" fill="#064E3B"/>
            <text x="217" y="62" fill="#6EE7B7" font-size="6.5" font-weight="700">MATCHED</text>

            <!-- Row 3 -->
            <line x1="0" y1="98" x2="296" y2="98" stroke="#132B66" stroke-width="0.8"/>
            <circle cx="16" cy="85" r="5" fill="#0284C7"/>
            <rect x="27" y="81" width="58" height="7" rx="3.5" fill="#FFFFFF" opacity="0.8"/>
            <rect x="120" y="81" width="70" height="7" rx="3.5" fill="#93C5FD" opacity="0.55"/>
            <rect x="210" y="78" width="54" height="14" rx="7" fill="#064E3B"/>
            <text x="217" y="88" fill="#6EE7B7" font-size="6.5" font-weight="700">MATCHED</text>

            <!-- Row 4 -->
            <circle cx="16" cy="111" r="5" fill="#059669"/>
            <rect x="27" y="107" width="62" height="7" rx="3.5" fill="#FFFFFF" opacity="0.8"/>
            <rect x="120" y="107" width="70" height="7" rx="3.5" fill="#93C5FD" opacity="0.55"/>
            <rect x="210" y="104" width="54" height="14" rx="7" fill="#064E3B"/>
            <text x="217" y="114" fill="#6EE7B7" font-size="6.5" font-weight="700">MATCHED</text>
          </g>

          <!-- 2. FLOATING RESIDENT RECORD CARD -->
          <g transform="translate(370, 48)" filter="url(#dnShadow)">
            <rect width="216" height="128" rx="10" fill="#FFFFFF" stroke="#E2E8F0" stroke-width="1.5"/>
            <!-- Top Navy Header Banner -->
            <path d="M0 10 C0 4.5 4.5 0 10 0 H206 C211.5 0 216 4.5 216 10 V24 H0 Z" fill="#1E3A8A"/>
            <circle cx="14" cy="12" r="4" fill="#F59E0B"/>
            <text x="24" y="16" fill="#FFFFFF" font-size="8" font-weight="800" letter-spacing="0.6" font-family="'Plus Jakarta Sans', sans-serif">BARANGAY RESIDENT ID CARD</text>

            <!-- Photo Avatar Silhouette -->
            <rect x="14" y="34" width="44" height="50" rx="6" fill="#EFF6FF" stroke="#BFDBFE" stroke-width="1"/>
            <circle cx="36" cy="51" r="10" fill="#93C5FD"/>
            <path d="M22 76 C22 68 28 65 36 65 C44 65 50 68 50 76 Z" fill="#3B82F6"/>

            <!-- Resident Metadata -->
            <rect x="68" y="38" width="96" height="10" rx="3" fill="#0F172A"/>
            <rect x="68" y="53" width="86" height="7" rx="3.5" fill="#2563EB" opacity="0.7"/>
            <rect x="68" y="66" width="80" height="6" rx="3" fill="#CBD5E1"/>
            <rect x="68" y="76" width="64" height="6" rx="3" fill="#CBD5E1"/>

            <!-- Status Badge -->
            <rect x="14" y="94" width="112" height="20" rx="10" fill="#DCFCE7" stroke="#86EFAC" stroke-width="0.8"/>
            <circle cx="24" cy="104" r="3" fill="#16A34A"/>
            <text x="32" y="107" fill="#15803D" font-size="7.5" font-weight="800" font-family="'Plus Jakarta Sans', sans-serif">VERIFIED CITIZEN</text>

            <!-- Mini QR stamp -->
            <g transform="translate(172, 86)">
              <rect width="28" height="28" rx="3" fill="#F8FAFC" stroke="#CBD5E1"/>
              <rect x="4" y="4" width="8" height="8" fill="#1E293B"/>
              <rect x="16" y="4" width="8" height="8" fill="#1E293B"/>
              <rect x="4" y="16" width="8" height="8" fill="#1E293B"/>
              <rect x="16" y="16" width="4" height="4" fill="#1E293B"/>
              <rect x="20" y="20" width="4" height="4" fill="#1E293B"/>
            </g>
          </g>

          <!-- 3. FLOATING RECORDS FOLDER & DOCUMENTS -->
          <g transform="translate(36, 175)" filter="url(#dnShadow)">
            <!-- Back of Folder with tab -->
            <path d="M0 16 C0 11.5 3.5 8 8 8 H52 L68 22 H152 C156.5 22 160 25.5 160 30 V132 C160 136.5 156.5 140 152 140 H8 C3.5 140 0 136.5 0 132 Z" fill="#1E40AF"/>
            <text x="14" y="18" fill="#DBEAFE" font-size="6.5" font-weight="700" font-family="'Plus Jakarta Sans', sans-serif">BARANGAY ARCHIVE</text>

            <!-- White Document 1 (Barangay Clearance) poking out -->
            <g transform="translate(18, -12) rotate(-5)">
              <rect width="95" height="125" rx="5" fill="#FFFFFF" stroke="#CBD5E1" stroke-width="1"/>
              <rect x="10" y="10" width="75" height="6" rx="2" fill="#1E3A8A"/>
              <circle cx="20" cy="24" r="5" fill="#F59E0B"/>
              <rect x="30" y="22" width="55" height="4" rx="1.5" fill="#94A3B8"/>
              <line x1="12" y1="36" x2="83" y2="36" stroke="#E2E8F0" stroke-width="2"/>
              <line x1="12" y1="44" x2="83" y2="44" stroke="#E2E8F0" stroke-width="2"/>
              <line x1="12" y1="52" x2="70" y2="52" stroke="#E2E8F0" stroke-width="2"/>
              <line x1="12" y1="60" x2="78" y2="60" stroke="#E2E8F0" stroke-width="2"/>
              <circle cx="70" cy="88" r="10" fill="none" stroke="#DC2626" stroke-width="1.2" stroke-dasharray="2 1"/>
              <text x="70" y="90" text-anchor="middle" fill="#DC2626" font-size="5" font-weight="800">ISSUED</text>
            </g>

            <!-- White Document 2 (Residency Certificate) upright -->
            <g transform="translate(42, 6)">
              <rect width="98" height="120" rx="5" fill="#F8FAFC" stroke="#CBD5E1" stroke-width="1"/>
              <rect x="12" y="10" width="74" height="6" rx="2" fill="#2563EB"/>
              <line x1="12" y1="24" x2="86" y2="24" stroke="#CBD5E1" stroke-width="1.8"/>
              <line x1="12" y1="32" x2="76" y2="32" stroke="#CBD5E1" stroke-width="1.8"/>
              <line x1="12" y1="40" x2="86" y2="40" stroke="#CBD5E1" stroke-width="1.8"/>
              <line x1="12" y1="48" x2="65" y2="48" stroke="#CBD5E1" stroke-width="1.8"/>
              <rect x="62" y="66" width="22" height="22" rx="2" fill="#FFFFFF" stroke="#94A3B8"/>
              <rect x="65" y="69" width="6" height="6" fill="#0F172A"/>
              <rect x="75" y="69" width="6" height="6" fill="#0F172A"/>
              <rect x="65" y="79" width="6" height="6" fill="#0F172A"/>
              <rect x="75" y="79" width="3" height="3" fill="#0F172A"/>
            </g>

            <!-- Front Folder Flap (overlapping) -->
            <path d="M0 38 H160 V132 C160 136.5 156.5 140 152 140 H8 C3.5 140 0 136.5 0 132 Z" fill="#2563EB" opacity="0.96"/>
            <!-- Folder Front Label Tab -->
            <rect x="14" y="52" width="132" height="24" rx="4" fill="#1E3A8A"/>
            <text x="24" y="67" fill="#FFFFFF" font-size="8.5" font-weight="700" font-family="'Plus Jakarta Sans', sans-serif">BARANGAY RECORD &middot; 2026</text>
          </g>

          <!-- 4. SECURITY SHIELD -->
          <g transform="translate(470, 215)" filter="url(#dnShadow)">
            <path d="M38 0 L76 15 V48 C76 74 58 94 38 102 C18 94 0 74 0 48 V15 Z" fill="url(#dnShield)" stroke="url(#dnGold)" stroke-width="3"/>
            <path d="M38 7 L68 20 V48 C68 69 52 86 38 93 C24 86 8 69 8 48 V20 Z" fill="#0C1F4A"/>
            <circle cx="38" cy="46" r="16" fill="rgba(37, 99, 235, 0.4)"/>
            <path d="M26 46 L34 54 L50 36" stroke="#FFFFFF" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round"/>

            <g transform="translate(-10, 108)">
              <rect width="96" height="20" rx="10" fill="#081A42" stroke="#38BDF8" stroke-width="1.2"/>
              <circle cx="12" cy="10" r="3" fill="#38BDF8"/>
              <text x="20" y="13.5" fill="#E0F2FE" font-size="7.5" font-weight="800" font-family="'Plus Jakarta Sans', sans-serif">RA 10173 SECURE</text>
            </g>
          </g>
        </svg>
      </div>
    </div>
  </div>
</section>

<!-- Live figures -->
<div class="container pt-stats-wrap">
  <div class="pt-stats" data-live-stats="<?= BASE_URL ?>api/portal-stats.php" data-state="live" aria-label="Live barangay figures">
    <div class="pt-stat">
      <span class="pt-stat-icon is-navy" aria-hidden="true"><i class="fas fa-users"></i></span>
      <div>
        <div class="pt-stat-num tabular" data-count="<?= (int)$totalResidents ?>" data-key="residents"><?= number_format($totalResidents) ?></div>
        <div class="pt-stat-lbl">Registered residents</div>
      </div>
    </div>
    <div class="pt-stat">
      <span class="pt-stat-icon is-green" aria-hidden="true"><i class="fas fa-house"></i></span>
      <div>
        <div class="pt-stat-num tabular" data-count="<?= (int)$totalHouseholds ?>" data-key="households"><?= number_format($totalHouseholds) ?></div>
        <div class="pt-stat-lbl">Active households</div>
      </div>
    </div>
    <div class="pt-stat">
      <span class="pt-stat-icon is-orange" aria-hidden="true"><i class="fas fa-file-lines"></i></span>
      <div>
        <div class="pt-stat-num tabular" data-count="<?= (int)$pendingRequests ?>" data-key="pendingRequests"><?= number_format($pendingRequests) ?></div>
        <div class="pt-stat-lbl">Pending requests</div>
      </div>
    </div>
    <span class="live-stamp visually-hidden" aria-live="polite">Updated <?= date('g:i A') ?></span>
  </div>
</div>

<!-- Main content -->
<div class="container pt-main">
  <!-- Heading spans both columns so the announcements and the contact card start level -->
  <div class="pt-section-head" id="announcements">
    <div>
      <h2 class="pt-section-title" id="annTitle">Latest Announcements</h2>
      <p><span id="annCount"><?= count($announcements) ?> notice<?= count($announcements) !== 1 ? 's' : '' ?></span> from the barangay hall</p>
    </div>
    <?php if (count($announcements) > 3): ?>
    <button type="button" class="pt-more" id="annMore" aria-expanded="false" aria-controls="annList">View all <i class="fas fa-arrow-right" aria-hidden="true"></i></button>
    <?php endif; ?>
  </div>
  <div class="row g-4">
    <div class="col-lg-8">

      <!-- Announcements -->
      <section class="pt-section" aria-labelledby="annTitle">

        <?php if (empty($announcements)): ?>
          <div class="empty-state">
            <div class="empty-icon"><i class="fas fa-bullhorn"></i></div>
            <h5>No announcements yet</h5>
            <p class="mb-0">Check back later for updates from <?= htmlspecialchars($barangayName) ?>.</p>
          </div>
        <?php else: ?>
          <div class="pt-ann-list" id="annList">
            <?php foreach ($announcements as $i => $ann):
              $annId   = 'ann' . (int)$ann['id'];
              $content = (string)$ann['content'];
              $long    = mb_strlen($content) > 180;
              $hasImg  = !empty($ann['image']) && file_exists(UPLOAD_PATH . 'announcements/' . $ann['image']);
            ?>
            <article class="pt-ann<?= $ann['is_pinned'] ? ' is-pinned' : '' ?>" data-category="<?= htmlspecialchars($ann['category'] ?: 'General') ?>"<?= $i >= 3 ? ' data-more hidden' : '' ?>>
              <?php if ($hasImg): ?>
                <img src="<?= UPLOAD_URL ?>announcements/<?= htmlspecialchars($ann['image']) ?>" class="pt-ann-thumb" alt="" loading="lazy" decoding="async">
              <?php else: ?>
                <span class="pt-ann-thumb is-placeholder" aria-hidden="true"><i class="fas fa-bullhorn"></i></span>
              <?php endif; ?>
              <div class="pt-ann-body">
                <span class="pt-ann-cat"><?= htmlspecialchars($ann['category'] ?: 'General') ?></span>
                <h3 class="pt-ann-title"><?= htmlspecialchars($ann['title']) ?></h3>
                <div class="pt-ann-meta">
                  <span><i class="fa-regular fa-calendar" aria-hidden="true"></i><?= formatDate($ann['published_at'] ?: $ann['created_at']) ?></span>
                  <span class="pt-ann-status"><?= $ann['is_pinned'] ? 'Pinned' : 'Published' ?></span>
                </div>
                <p class="pt-ann-text" id="<?= $annId ?>-short"><?= htmlspecialchars(truncate($content, 180)) ?></p>
                <?php if ($long): ?>
                <p class="pt-ann-text" id="<?= $annId ?>-full" hidden><?= nl2br(htmlspecialchars($content)) ?></p>
                <?php endif; ?>
              </div>
              <?php if ($long): ?>
              <button type="button" class="pt-ann-toggle" data-ann="<?= $annId ?>" aria-expanded="false" aria-label="Read the full announcement: <?= htmlspecialchars($ann['title']) ?>">
                <i class="fas fa-chevron-right" aria-hidden="true"></i>
              </button>
              <?php endif; ?>
            </article>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>
    </div>

    <!-- Leadership and contact -->
    <aside class="col-lg-4">
      <div class="pt-side" id="contact">
        <div class="pt-leader">
          <span class="pt-leader-icon" aria-hidden="true"><i class="fas fa-building-columns"></i></span>
          <div>
            <span class="pt-eyebrow">Barangay Leadership</span>
            <span class="pt-leader-name"><?= htmlspecialchars($captainName) ?></span>
            <span class="pt-leader-role">Punong Barangay</span>
          </div>
        </div>
        <h2 class="pt-side-title">Contact the Barangay</h2>
        <ul class="pt-contact">
          <?php if (!empty($settings['contact_number'])): ?>
          <li><span class="pt-contact-icon" aria-hidden="true"><i class="fas fa-phone"></i></span><span><span class="pt-contact-lbl">Telephone</span><?= htmlspecialchars($settings['contact_number']) ?></span></li>
          <?php endif; ?>
          <?php if (!empty($settings['email'])): ?>
          <li><span class="pt-contact-icon" aria-hidden="true"><i class="fas fa-envelope"></i></span><span><span class="pt-contact-lbl">Email</span><?= htmlspecialchars($settings['email']) ?></span></li>
          <?php endif; ?>
          <li><span class="pt-contact-icon" aria-hidden="true"><i class="fas fa-location-dot"></i></span><span><span class="pt-contact-lbl">Office</span><?= htmlspecialchars($barangayName) ?> Hall, <?= htmlspecialchars($municipality) ?>, <?= htmlspecialchars($province) ?></span></li>
        </ul>
      </div>
    </aside>
  </div>
</div>

<?php require __DIR__ . '/includes/portal-footer.php'; ?>

<?php if ($certSubmitted): ?>
<!-- Certificate request confirmation -->
<div class="modal fade" id="requestDone" tabindex="-1" aria-labelledby="requestDoneTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content request-done">
      <div class="modal-body text-center p-4 p-md-5">
        <div class="success-panel border-0 shadow-none p-0">
          <div class="success-icon"><i class="fas fa-check"></i></div>
        </div>
        <h2 class="h4 fw-600 mb-2" id="requestDoneTitle">Request submitted</h2>
        <p class="text-muted mb-4">Your request for a <strong><?= htmlspecialchars($certSubmitted['name']) ?></strong> has been received.</p>
        <div class="ref-box mx-auto mb-4">
          <div class="ref-label">Your reference number</div>
          <div class="ref-no"><?= htmlspecialchars($certSubmitted['ref']) ?></div>
          <button type="button" class="btn btn-outline-secondary btn-sm mt-2" id="copyRef">Copy</button>
        </div>
        <ol class="next-steps text-start mx-auto mb-4">
          <li>Barangay staff will review your request.</li>
          <?php if ((float)$certSubmitted['fee'] > 0): ?>
          <li>Once approved, pay <strong><?= formatCurrency((float)$certSubmitted['fee']) ?></strong> at the barangay hall and present your reference number.</li>
          <?php else: ?>
          <li>This certificate is free of charge.</li>
          <?php endif; ?>
          <li>Claim your printed certificate at the barangay hall. Bring a valid ID.</li>
        </ol>
        <p class="text-muted small mb-4">Save your reference number. You'll need it and your contact number to check the status.</p>
        <div class="d-flex gap-2 justify-content-center flex-wrap">
          <a href="<?= BASE_URL ?>track-request.php?ref=<?= urlencode($certSubmitted['ref']) ?>" class="btn btn-outline-secondary">Track this request</a>
          <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Done</button>
        </div>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if ($certSubmitted): ?>
<script>
(function () {
  const el = document.getElementById('requestDone');
  new bootstrap.Modal(el).show();
  document.getElementById('copyRef').addEventListener('click', function () {
    navigator.clipboard.writeText(<?= json_encode($certSubmitted['ref']) ?>).then(() => { this.textContent = 'Copied'; });
  });
  // Drop ?requested=1 so a page refresh doesn't look like a new submission
  history.replaceState(null, '', location.pathname);
})();
</script>
<?php endif; ?>
<script>
// Announcements: "View all" reveals older notices; the chevron expands a long notice in place
(function () {
  const more = document.getElementById('annMore');
  if (more) more.addEventListener('click', function () {
    const open = more.getAttribute('aria-expanded') !== 'true';
    document.querySelectorAll('#annList [data-more]').forEach(function (a) { a.hidden = !open; });
    more.setAttribute('aria-expanded', String(open));
    more.firstChild.textContent = open ? 'Show fewer ' : 'View all ';
  });
  document.querySelectorAll('.pt-ann-toggle').forEach(function (btn) {
    btn.addEventListener('click', function () {
      const open = btn.getAttribute('aria-expanded') !== 'true';
      document.getElementById(btn.dataset.ann + '-short').hidden = open;
      document.getElementById(btn.dataset.ann + '-full').hidden = !open;
      btn.setAttribute('aria-expanded', String(open));
    });
  });
})();
</script>
</body>
</html>
