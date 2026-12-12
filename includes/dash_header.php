<?php
/**
 * includes/dash_header.php - Dashboard layout header
 * Expects $dashTitle. Requires login.
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
requireLogin();

$u = currentUser();
$dashTitle = $dashTitle ?? 'Dashboard';
$menu = [
    'overview'   => ['Dashboard',   '/dashboard/',            'fa-gauge-high'],
    'profile'    => ['My Profile',  '/dashboard/profile.php', 'fa-user'],
    'ai'         => ['YEI AI',      '/dashboard/ymdep-ai.php', 'fa-robot'],
    'messages'   => ['Messages',    '/modules/messages/index.php', 'fa-envelope'],
];
if (in_array($u['role_slug'], ['participant','volunteer'], true)) {
    $menu['donations'] = ['My Donations', '/dashboard/donations.php', 'fa-hand-holding-heart'];
    // "My Courses" — enrolled + available courses with real progress.
    $menu['mycourses'] = ['My Courses', '/dashboard/my-courses.php', 'fa-graduation-cap'];
    // "My Attendance" — the participant's OWN attendance only (server-enforced).
    $menu['myattendance'] = ['My Attendance', '/dashboard/attendance.php', 'fa-calendar-check'];
}
// "YEI Schedule" is viewable by EVERY authenticated role. Editing rights are
// enforced on the server by modules/schedule/index.php (isAdmin + CSRF), never
// by hiding this link.
$menu['schedule'] = ['YEI Schedule', '/modules/schedule/index.php', 'fa-calendar-days'];

// Content management: blog + resources for the roles that author public content
// (admin, director, dept_manager, facilitator, mentor). A facilitator is scoped
// to their own program and can only edit their OWN uploads; mentors/admins can
// edit or delete anything. All of that is enforced on the server in
// modules/blog/index.php and modules/resources/index.php.
if (in_array($u['role_slug'], ['super_admin','director','dept_manager','facilitator','mentor'], true)) {
    $menu['manageblog']     = ['Manage Blog', '/modules/blog/index.php', 'fa-newspaper'];
    // Reader feedback on blog articles. The page itself scopes facilitators to
    // their own program and checks every action server-side.
    $menu['blogcomments']   = ['Blog Comments', '/modules/blog/comments.php', 'fa-comments'];
    $menu['mresources']     = ['Manage Resources', '/modules/resources/index.php', 'fa-folder-open'];
}
if (in_array($u['role_slug'], ['super_admin','director','dept_manager'], true)) {
    $menu['stats'] = ['Impact Analytics', '/dashboard/analytics.php', 'fa-chart-line'];
    // ADDED: per-user view / change-role / delete tools. Individual users only —
    // there is deliberately NO "delete all users" control anywhere.
    $menu['usermgmt'] = ['Manage Users', '/dashboard/admin/user.php', 'fa-user-gear'];
}
// ADDED: live sessions are open to EVERY authenticated role (participant,
// volunteer, facilitator, mentor, partner and admins). Attendance permission is
// enforced on the server in modules/sessions/join.php, not by hiding a link.
$menu['livesessions'] = ['Live Sessions', '/modules/sessions/view.php', 'fa-video'];
// Course/session management is only visible to approved facilitators and admins.
// Pending/rejected facilitators still see the menu but the pages deny access server-side.
if ($u['role_slug'] === 'facilitator') {
    if ($u['approval_status'] === 'approved') {
        $menu['courses'] = ['Manage Courses', '/modules/courses/index.php', 'fa-graduation-cap'];
        $menu['sessions'] = ['Manage Sessions', '/modules/sessions/index.php', 'fa-calendar-check'];
    }
} elseif (in_array($u['role_slug'], ['super_admin','director','dept_manager'], true)) {
    $menu['courses'] = ['Manage Courses', '/modules/courses/index.php', 'fa-graduation-cap'];
    $menu['sessions'] = ['Manage Sessions', '/modules/sessions/index.php', 'fa-calendar-check'];
}
if (in_array($u['role_slug'], ['facilitator','super_admin','director','dept_manager'], true)) {
    if ($u['role_slug'] !== 'facilitator' || $u['approval_status'] === 'approved') {
        // Existing per-session attendance marking (unchanged).
        $menu['attendance'] = ['Attendance', '/modules/sessions/attendance.php', 'fa-user-check'];
        // New searchable/filterable attendance REPORTS + CSV/Excel export.
        $menu['attreports'] = ['Attendance Reports', '/modules/attendance/index.php', 'fa-chart-simple'];
    }
}
// Mentors may VIEW the attendance report for their department but never
// download it; modules/attendance/index.php enforces that server-side.
if ($u['role_slug'] === 'mentor' && $u['approval_status'] === 'approved') {
    $menu['attreports'] = ['Attendance Reports', '/modules/attendance/index.php', 'fa-chart-simple'];
}
if (in_array($u['role_slug'], ['super_admin','director','dept_manager'], true)) {
    $menu['opportunities'] = ['Opportunities', '/modules/opportunities/index.php', 'fa-star'];
}
if (in_array($u['role_slug'], ['super_admin','director','dept_manager'], true)) {
    // Admin management area
    $menu['myadmin']  = ['Admin Panel', '/dashboard/admin/index.php', 'fa-shield-halved'];
    $menu['boardmgmt'] = ['Board of Directors', '/dashboard/admin/board.php', 'fa-sitemap'];
    $menu['approvals'] = ['Approvals', '/dashboard/admin/approvals.php', 'fa-user-check'];
    $menu['users'] = ['Users & Export', '/dashboard/admin/users.php', 'fa-users'];
    $menu['partners'] = ['Partners', '/dashboard/admin/partners.php', 'fa-handshake'];
    $menu['levels'] = ['Assessment Levels', '/dashboard/admin/levels.php', 'fa-layer-group'];
    $menu['youth']    = ['Youth in Action', '/modules/youth_action/index.php', 'fa-hands-holding-circle'];
    $menu['adcredentials'] = ['Change Admin Credentials', '/dashboard/admin/credentials.php', 'fa-user-lock'];
    $menu['admindonations'] = ['Donation Management', '/dashboard/admin/donations.php', 'fa-hand-holding-heart'];
    $menu['aisettings'] = ['AI Assistant Settings', '/dashboard/admin/ai.php', 'fa-sliders'];
}
$menu['notifications'] = ['Notifications', '/modules/notifications/index.php', 'fa-bell'];

// Social Growth Platform — available to every authenticated role
$menu['mysocials'] = ['Manage Socials', '/modules/social/manage.php', 'fa-share-nodes'];

$current = basename(strtok($_SERVER['REQUEST_URI'], '?'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($dashTitle) ?> | YEI Dashboard</title>
<meta name="robots" content="noindex, nofollow">
<?php
$_dhLogoSrc = function_exists('getYeiLogoUrl') ? getYeiLogoUrl() : APP_URL . '/uploads/logo/yei-logo.jpg';
?>
<link rel="icon" type="image/jpeg" href="<?= e($_dhLogoSrc) ?>?v=yei2">
<link rel="shortcut icon" type="image/jpeg" href="<?= e($_dhLogoSrc) ?>?v=yei2">
<link rel="apple-touch-icon" href="<?= e($_dhLogoSrc) ?>?v=yei2">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
<link href="<?= APP_URL ?>/assets/css/main.css" rel="stylesheet">
<style>
/* ── Dashboard layout: sidebar never overlaps content ── */
.dash-sidebar {
  width: 240px;
  min-height: 100vh;
  flex-shrink: 0;
  position: sticky;
  top: 0;
  height: 100vh;
  overflow-y: auto;
  background: var(--navy-dark, #16294a);
}
.dash-main { min-width: 0; }
.dash-sidebar .nav-link { color: rgba(255,255,255,.78); border-radius: 9px; padding: .6rem .9rem; font-size: .92rem; }
.dash-sidebar .nav-link:hover, .dash-sidebar .nav-link.active { background: rgba(255,255,255,.14); color: #fff; }
@media (max-width: 767.98px) {
  .dash-sidebar { display: none !important; }
}
</style>
</head>
<body style="background:var(--gray-bg);">
<div class="d-flex">
  <!-- SIDEBAR -->
  <aside class="dash-sidebar text-white d-none d-md-block">
    <div class="d-flex align-items-center gap-2 mb-4 px-2">
      <img src="<?= e($_dhLogoSrc) ?>" alt="YEI Logo" width="40" height="40" style="height:40px;width:auto;max-width:100px;object-fit:contain;border-radius:8px;background:#fff;padding:2px;">
      <div>
        <div class="fw-700" style="font-family:var(--font-head);">YEI</div>
        <div class="small" style="color:rgba(255,255,255,.65);">Dashboard</div>
      </div>
    </div>
    <nav class="nav flex-column gap-1" aria-label="Dashboard">
      <?php foreach ($menu as $key => [$label, $href, $icon]):
        $active = ($key === 'overview' && ($current === '' || $current === 'index.php')) || ($current === basename($href)); ?>
        <a class="nav-link <?= $active ? 'active' : '' ?>" href="<?= APP_URL . $href ?>"><i class="fa <?= $icon ?> me-2"></i><?= $label ?></a>
      <?php endforeach; ?>
      <a class="nav-link" href="<?= APP_URL ?>/"><i class="fa fa-house me-2"></i>Back to Site</a>
      <a class="nav-link" href="<?= APP_URL ?>/auth/logout.php" style="color:#ffb4a2;"><i class="fa fa-right-from-bracket me-2"></i>Logout</a>
    </nav>
  </aside>

  <!-- MAIN -->
  <div class="dash-main flex-grow-1">
    <!-- TOPBAR -->
    <div class="bg-white border-bottom px-4 py-3 d-flex justify-content-between align-items-center sticky-top">
      <h5 class="mb-0" style="font-family:var(--font-head);font-weight:700;color:var(--navy);">
        <button class="navbar-toggler d-md-none border-0 me-2" type="button" data-bs-toggle="collapse" data-bs-target="#dashMobileNav" aria-controls="dashMobileNav" aria-expanded="false"><i class="fa fa-bars"></i></button>
        <?= e($dashTitle) ?>
      </h5>
      <div class="dropdown">
        <button class="btn btn-outline-secondary btn-sm dropdown-toggle d-flex align-items-center gap-2" data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
          <?= profilePhotoImgTag($u, 'rounded-circle', 28, 'Your profile photo') ?>
          <?= e($u['first_name']) ?> <span class="badge bg-secondary ms-1"><?= e(ucwords(str_replace('_', ' ', (string)($u['role_slug'] ?? '')))) ?></span>
        </button>
        <ul class="dropdown-menu dropdown-menu-end">
          <li><a class="dropdown-item" href="<?= APP_URL ?>/dashboard/profile.php"><i class="fa fa-user me-2"></i>My Profile</a></li>
          <li><a class="dropdown-item" href="<?= APP_URL ?>/"><i class="fa fa-house me-2"></i>Public Site</a></li>
          <li><hr class="dropdown-divider"></li>
          <li><a class="dropdown-item text-danger" href="<?= APP_URL ?>/auth/logout.php"><i class="fa fa-right-from-bracket me-2"></i>Logout</a></li>
        </ul>
      </div>
    </div>
    <!-- Mobile sidebar -->
    <div class="collapse d-md-none" id="dashMobileNav">
      <div class="bg-white border-bottom p-2">
        <?php foreach ($menu as $key => [$label, $href, $icon]): ?>
          <a class="d-block px-3 py-2 text-decoration-none" style="color:var(--navy);" href="<?= APP_URL . $href ?>"><i class="fa <?= $icon ?> me-2"></i><?= $label ?></a>
        <?php endforeach; ?>
        <a class="d-block px-3 py-2 text-decoration-none text-danger" href="<?= APP_URL ?>/auth/logout.php"><i class="fa fa-right-from-bracket me-2"></i>Logout</a>
      </div>
    </div>
    <div class="p-4">
<?= function_exists('flashHtml') ? flashHtml() : '' ?>
<?php
// Administrator-only diagnostic: keeps a failed schema repair from looking like
// a mysterious 500. Participants never see it, and no SQL, credentials or stack
// trace is ever printed.
if (function_exists('ymdepSchemaHealth')
    && in_array((string)($u['role_slug'] ?? ''), ['super_admin', 'director', 'dept_manager'], true)) {
    $__schemaHealth = ymdepSchemaHealth();
    if (empty($__schemaHealth['ok'])) {
        echo '<div class="alert alert-warning small mb-3" role="status">'
           . '<i class="fa fa-database me-1"></i><strong>Database setup needs attention.</strong> '
           . e(ymdepSchemaStatusLabel($__schemaHealth))
           . '</div>';
    }
}
?>
