<?php
/**
 * includes/header.php
 * Shared site header. Set $pageTitle, $pageDescription, $pagePillar before including.
 * All asset/page URLs are built via assetUrl() / APP_URL from config/config.php — the
 * single central config. No URL is hardcoded anywhere in this file.
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();

$pageTitle       = $pageTitle       ?? APP_FULL_NAME;
$pageDescription = $pageDescription ?? 'YEI empowers Rwandan youth through Digital Literacy, Mental Health Literacy, and Financial Literacy programs — Think well, Learn well, Earn well.';
$pagePillar      = $pagePillar      ?? '';
$canonicalUrl    = APP_URL . ($_SERVER['REQUEST_URI'] ?? '/');
$ogImage         = (function_exists('getYeiLogoUrl') ? getYeiLogoUrl() : assetUrl('uploads/logo/yei-logo.jpg')) . '?v=yei2';
$activeUri       = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if (!function_exists('navActive')) {
    function navActive(string $href, string $current): string {
        $hPath = parse_url($href, PHP_URL_PATH);
        if ($hPath === '/' || $hPath === '') return ($current === '/' || $current === '') ? ' active' : '';
        return (strpos($current, $hPath) === 0) ? ' active' : '';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta http-equiv="X-UA-Compatible" content="IE=edge">

<title><?= e($pageTitle) ?> | YEI Rwanda</title>
<meta name="description" content="<?= e($pageDescription) ?>">
<meta name="robots" content="index, follow">
<link rel="canonical" href="<?= e($canonicalUrl) ?>">

<!-- Open Graph -->
<meta property="og:type" content="website">
<meta property="og:title" content="<?= e($pageTitle) ?> | YEI Rwanda">
<meta property="og:description" content="<?= e($pageDescription) ?>">
<meta property="og:image" content="<?= e($ogImage) ?>">
<meta property="og:url" content="<?= e($canonicalUrl) ?>">
<meta property="og:site_name" content="YEI Rwanda">

<!-- Twitter Card -->
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?= e($pageTitle) ?> | YEI Rwanda">
<meta name="twitter:description" content="<?= e($pageDescription) ?>">
<meta name="twitter:image" content="<?= e($ogImage) ?>">

<!-- Schema.org -->
<script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "Organization",
  "name": "YEI Rwanda",
  "url": "<?= APP_URL ?>",
  "logo": "<?= e(function_exists('getYeiLogoUrl') ? getYeiLogoUrl() : APP_URL . '/uploads/logo/yei-logo.jpg') ?>",
  "contactPoint": {"@type": "ContactPoint", "email": "<?= CONTACT_EMAIL ?>", "telephone": "+250786834272", "contactType": "customer service"}
}
</script>

<!-- Fonts -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&family=Open+Sans:wght@400;500;600&display=swap" rel="stylesheet">

<!-- Bootstrap 5 -->
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<!-- Font Awesome -->
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
<!-- Main CSS — path resolved from APP_URL in config/config.php -->
<link href="<?= assetUrl('assets/css/main.css') ?>" rel="stylesheet">
<!-- Donation CSS -->
<link href="<?= assetUrl('assets/css/donation.css') ?>" rel="stylesheet">
<?php if (in_array($pagePillar, ['digital_literacy','mental_health','financial_literacy'], true)): ?>
<link href="<?= assetUrl('assets/css/pillar-' . $pagePillar . '.css') ?>" rel="stylesheet">
<?php endif; ?>

<?php
$_logoSrc = function_exists('getYeiLogoUrl') ? getYeiLogoUrl() : APP_URL . '/uploads/logo/yei-logo.jpg';
$_favVer  = 'yei2';
?>
<link rel="icon" type="image/jpeg" href="<?= e($_logoSrc) ?>?v=<?= $_favVer ?>">
<link rel="shortcut icon" type="image/jpeg" href="<?= e($_logoSrc) ?>?v=<?= $_favVer ?>">
<link rel="apple-touch-icon" href="<?= e($_logoSrc) ?>?v=<?= $_favVer ?>">

<!-- Inline critical CSS: ensures navbar renders even before main.css loads (InfinityFree CDN latency) -->
<style>
body{font-family:'Open Sans',Arial,sans-serif;margin:0;background:#fff}
.ymdep-navbar{background:linear-gradient(90deg,#1F3864,#2c4a80)!important}
.navbar-toggler-icon{background-image:url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 30 30'%3e%3cpath stroke='rgba%28255%2c255%2c255%2c0.85%29' stroke-linecap='round' stroke-miterlimit='10' stroke-width='2' d='M4 7h22M4 15h22M4 23h22'/%3e%3c/svg%3e")!important}
[data-counter]{min-width:2ch;display:inline-block}
</style>
</head>
<?php /* YMDEP: a page may opt into browser content protection by setting
        $ymdepProtectPage = true; BEFORE including this header. The attribute is
        inert unless the page also loads includes/protection.php, so existing
        pages are completely unaffected. */ ?>
<body class="<?= $pagePillar ? 'pillar-' . e($pagePillar) : '' ?>"<?= !empty($ymdepProtectPage) ? ' data-ymdep-protect="1"' : '' ?>>

<?php if (!empty($ymdepProtectPage)): ?>
  <div class="ymdep-protected-note" data-ymdep-protected-print-note="1">
    <strong>Protected YEI course material.</strong><br>
    Printing this page is not permitted. Your reading, answers and submissions are not affected.
  </div>
<?php endif; ?>

<script>
  window.APP_URL = '<?= APP_URL ?>';
  window.CSRF    = '<?= function_exists('csrfToken') ? csrfToken() : '' ?>';
</script>

<!-- Skip to content (accessibility) -->
<a href="#main-content" class="visually-hidden-focusable skip-link">Skip to main content</a>

<!-- NAVBAR -->
<nav class="navbar navbar-expand-lg navbar-dark ymdep-navbar sticky-top" role="navigation" aria-label="Main navigation">
  <div class="container">
    <a class="navbar-brand d-flex align-items-center gap-2" href="<?= APP_URL ?>/">
      <img src="<?= e($_logoSrc) ?>" alt="YEI Logo" width="42" height="42" style="height:42px;width:auto;max-width:120px;object-fit:contain;border-radius:8px;background:#fff;padding:2px;">
      <div>
        <span class="brand-name">YEI</span>
        <span class="brand-sub d-none d-md-block">Young Empowerment Initiative</span>
      </div>
    </a>

    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navMain"
            aria-controls="navMain" aria-expanded="false" aria-label="Toggle navigation">
      <span class="navbar-toggler-icon"></span>
    </button>

    <div class="collapse navbar-collapse" id="navMain">
      <ul class="navbar-nav mx-auto gap-1">
        <li class="nav-item">
          <a class="nav-link<?= navActive('/', $activeUri) ?>" href="<?= APP_URL ?>/">Home</a>
        </li>
        <li class="nav-item">
          <a class="nav-link<?= navActive('/pages/about.php', $activeUri) ?>" href="<?= APP_URL ?>/pages/about.php">About</a>
        </li>
        <li class="nav-item dropdown">
          <a class="nav-link dropdown-toggle<?= (strpos($activeUri, '/programs/') !== false) ? ' active' : '' ?>"
             href="#" data-bs-toggle="dropdown" role="button" aria-haspopup="true" aria-expanded="false">Programs</a>
          <ul class="dropdown-menu">
            <li><a class="dropdown-item" href="<?= APP_URL ?>/pages/programs/digital-literacy.php">
              <i class="fa fa-laptop-code text-primary me-2"></i>Digital Literacy</a></li>
            <li><a class="dropdown-item" href="<?= APP_URL ?>/pages/programs/mental-health.php">
              <i class="fa fa-brain text-success me-2"></i>Mental Health Literacy</a></li>
            <li><a class="dropdown-item" href="<?= APP_URL ?>/pages/programs/financial-literacy.php">
              <i class="fa fa-coins text-warning me-2"></i>Financial Literacy</a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="<?= APP_URL ?>/pages/programs/youth-in-action.php">
              <i class="fa fa-hands-holding-circle text-danger me-2"></i>Youth In Action</a></li>
          </ul>
        </li>
        <li class="nav-item">
          <a class="nav-link<?= navActive('/pages/impact.php', $activeUri) ?>" href="<?= APP_URL ?>/pages/impact.php">Impact</a>
        </li>
        <li class="nav-item">
          <a class="nav-link<?= navActive('/pages/resources.php', $activeUri) ?>" href="<?= APP_URL ?>/pages/resources.php">Resources</a>
        </li>
        <li class="nav-item">
          <a class="nav-link<?= navActive('/pages/opportunities.php', $activeUri) ?>" href="<?= APP_URL ?>/pages/opportunities.php">Opportunities</a>
        </li>
        <li class="nav-item">
          <a class="nav-link<?= (strpos($activeUri, '/blog/') !== false) ? ' active' : '' ?>" href="<?= APP_URL ?>/pages/blog/index.php">Blog</a>
        </li>
        <li class="nav-item">
          <a class="nav-link<?= navActive('/pages/social.php', $activeUri) ?>" href="<?= APP_URL ?>/pages/social.php">Social</a>
        </li>
        <li class="nav-item">
          <a class="nav-link<?= navActive('/pages/get-involved.php', $activeUri) ?>" href="<?= APP_URL ?>/pages/get-involved.php">Get Involved</a>
        </li>
        <li class="nav-item">
          <a class="nav-link<?= navActive('/pages/contact.php', $activeUri) ?>" href="<?= APP_URL ?>/pages/contact.php">Contact</a>
        </li>
      </ul>

      <div class="d-flex align-items-center gap-2 mt-2 mt-lg-0">
        <?php if (isLoggedIn()): $u = currentUser(); ?>
          <div class="dropdown">
            <button class="btn btn-outline-light btn-sm dropdown-toggle d-flex align-items-center gap-2"
                    data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
              <?php /* Canonical profile photo resolver (includes/avatar.php) —
                        works for EVERY role and never renders a broken image. */ ?>
              <?= profilePhotoImgTag($u, 'rounded-circle', 28, 'Your profile photo') ?>
              <?= e($u['first_name']) ?>
              <?php $unread = function_exists('unreadNotificationCount') ? unreadNotificationCount($u['id']) : 0;
              if ($unread > 0): ?>
                <span class="badge bg-danger rounded-pill"><?= $unread ?></span>
              <?php endif; ?>
            </button>
            <ul class="dropdown-menu dropdown-menu-end">
              <li><h6 class="dropdown-header"><?= e($u['first_name'] . ' ' . $u['last_name']) ?></h6></li>
              <li><a class="dropdown-item" href="<?= APP_URL ?>/dashboard/"><i class="fa fa-gauge me-2"></i>Dashboard</a></li>
              <li><a class="dropdown-item" href="<?= APP_URL ?>/dashboard/profile.php"><i class="fa fa-user me-2"></i>Profile</a></li>
              <li><a class="dropdown-item" href="<?= APP_URL ?>/modules/notifications/index.php">
                <i class="fa fa-bell me-2"></i>Notifications
                <?php if ($unread > 0): ?><span class="badge bg-danger"><?= $unread ?></span><?php endif; ?>
              </a></li>
              <li><hr class="dropdown-divider"></li>
              <li><a class="dropdown-item text-danger" href="<?= APP_URL ?>/auth/logout.php">
                <i class="fa fa-right-from-bracket me-2"></i>Logout</a></li>
            </ul>
          </div>
        <?php else: ?>
          <a href="<?= APP_URL ?>/auth/login.php" class="btn btn-outline-light btn-sm">Login</a>
          <a href="<?= APP_URL ?>/auth/register.php" class="btn btn-gold btn-sm">Join Now</a>
        <?php endif; ?>
      </div>
    </div>
  </div>
</nav>

<main id="main-content">
<?= function_exists('flashHtml') ? flashHtml() : '' ?>
