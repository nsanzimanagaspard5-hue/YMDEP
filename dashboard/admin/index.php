<?php
/**
 * dashboard/admin/index.php - Admin panel overview
 * The admin (super_admin / director / dept_manager) manages everything from here.
 * The admin account is pre-created by database/setup.php — admins never sign up
 * like regular users; they only log in with their managed credentials.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Admin Panel';

if (!isAdmin()) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$stats = [];
try {
    $stats['participants'] = (int)db()->query('SELECT COUNT(*) FROM users WHERE role_id = 5')->fetchColumn();
    $stats['facilitators'] = (int)db()->query('SELECT COUNT(*) FROM users WHERE role_id = 4')->fetchColumn();
    $stats['volunteers']   = (int)db()->query('SELECT COUNT(*) FROM users WHERE role_id = 6')->fetchColumn();
    $stats['sessions']     = (int)db()->query('SELECT COUNT(*) FROM sessions')->fetchColumn();
    $stats['opportunities']= (int)db()->query('SELECT COUNT(*) FROM opportunities')->fetchColumn();
    $stats['activities']   = (int)db()->query('SELECT COUNT(*) FROM youth_activities')->fetchColumn();
} catch (Throwable $e) {
    // Tables may not exist yet on a fresh database — that's fine, stats default to 0.
    $stats = [
        'participants' => 0, 'facilitators' => 0, 'volunteers' => 0, 'sessions' => 0,
        'opportunities' => 0, 'activities' => 0,
    ];
}
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-shield-halved me-2"></i>Welcome, <?= e($u['first_name'] . ' ' . $u['last_name']) ?></h6>
    <p class="text-gray mb-0 small">From here you manage everything on YEI — sessions, opportunities, youth activities, board governance and your admin credentials.</p>
  </div>
  <a href="<?= APP_URL ?>/dashboard/admin/credentials.php" class="btn btn-gold btn-sm"><i class="fa fa-key me-1"></i>Change Admin Credentials</a>
</div>

<div class="row g-3 mb-4">
  <?php
  $cards = [
      ['participants', 'fa-users',          'Participants',     'digital'],
      ['facilitators', 'fa-chalkboard-user','Facilitators',    'mental'],
      ['volunteers',   'fa-handshake',      'Volunteers',      'financial'],
      ['sessions',     'fa-calendar-check', 'Sessions',        'navy'],
      ['opportunities','fa-star',           'Opportunities',   'financial'],
      ['activities',   'fa-hands-holding-circle', 'Youth Activities', 'mental'],
  ];
  foreach ($cards as [$key, $icon, $label, $color]):
      $bg = $color === 'mental' ? 'pillar-mental-bg' : ($color === 'financial' ? 'pillar-financial-bg' : 'pillar-digital-bg'); ?>
    <div class="col-6 col-lg-2">
      <div class="stat-card d-flex align-items-center gap-2">
        <div class="stat-icon <?= $bg ?>"><i class="fa <?= $icon ?>"></i></div>
        <div>
          <div class="stat-value"><?= number_format($stats[$key]) ?></div>
          <div class="stat-label"><?= $label ?></div>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<div class="row g-4">
  <div class="col-lg-6">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3"><h6 class="fw-600 text-navy mb-0"><i class="fa fa-screwdriver-wrench me-2"></i>Management Tools</h6></div>
      <div class="card-body pt-0">
        <div class="list-group list-group-flush">
          <a class="list-group-item px-0 d-flex justify-content-between align-items-center" href="<?= APP_URL ?>/dashboard/admin/board.php">
            <span><i class="fa fa-sitemap me-2 text-primary"></i>YEI Board of Directors &amp; Hierarchy</span><i class="fa fa-chevron-right text-gray small"></i>
          </a>
          <a class="list-group-item px-0 d-flex justify-content-between align-items-center" href="<?= APP_URL ?>/dashboard/admin/approvals.php">
            <span><i class="fa fa-user-check me-2 text-navy"></i>Facilitator & Mentor Approvals</span><i class="fa fa-chevron-right text-gray small"></i>
          </a>
          <a class="list-group-item px-0 d-flex justify-content-between align-items-center" href="<?= APP_URL ?>/dashboard/admin/users.php">
            <span><i class="fa fa-users me-2 text-navy"></i>User Management & Export</span><i class="fa fa-chevron-right text-gray small"></i>
          </a>
          <a class="list-group-item px-0 d-flex justify-content-between align-items-center" href="<?= APP_URL ?>/dashboard/admin/partners.php">
            <span><i class="fa fa-handshake me-2 text-navy"></i>Partner Management</span><i class="fa fa-chevron-right text-gray small"></i>
          </a>
          <a class="list-group-item px-0 d-flex justify-content-between align-items-center" href="<?= APP_URL ?>/dashboard/admin/levels.php">
            <span><i class="fa fa-layer-group me-2 text-navy"></i>Participant Assessment Levels</span><i class="fa fa-chevron-right text-gray small"></i>
          </a>
          <a class="list-group-item px-0 d-flex justify-content-between align-items-center" href="<?= APP_URL ?>/modules/sessions/index.php">
            <span><i class="fa fa-calendar-check me-2 text-navy"></i>Manage Sessions</span><i class="fa fa-chevron-right text-gray small"></i>
          </a>
          <a class="list-group-item px-0 d-flex justify-content-between align-items-center" href="<?= APP_URL ?>/modules/opportunities/index.php">
            <span><i class="fa fa-star me-2 text-navy"></i>Manage Opportunities</span><i class="fa fa-chevron-right text-gray small"></i>
          </a>
          <a class="list-group-item px-0 d-flex justify-content-between align-items-center" href="<?= APP_URL ?>/modules/youth_action/index.php">
            <span><i class="fa fa-hands-holding-circle me-2 text-navy"></i>Youth in Action — Share Community Works</span><i class="fa fa-chevron-right text-gray small"></i>
          </a>
          <a class="list-group-item px-0 d-flex justify-content-between align-items-center" href="<?= APP_URL ?>/dashboard/analytics.php">
            <span><i class="fa fa-chart-line me-2 text-navy"></i>Impact Analytics</span><i class="fa fa-chevron-right text-gray small"></i>
          </a>
          <a class="list-group-item px-0 d-flex justify-content-between align-items-center" href="<?= APP_URL ?>/dashboard/ymdep-ai.php">
            <span><i class="fa fa-robot me-2 text-navy"></i>YEI AI — Program &amp; Learning Assistant</span><i class="fa fa-chevron-right text-gray small"></i>
          </a>
          <a class="list-group-item px-0 d-flex justify-content-between align-items-center" href="<?= APP_URL ?>/dashboard/admin/ai.php">
            <span><i class="fa fa-sliders me-2 text-navy"></i>AI Assistant Settings &amp; Usage</span><i class="fa fa-chevron-right text-gray small"></i>
          </a>
          <a class="list-group-item px-0 d-flex justify-content-between align-items-center" href="<?= APP_URL ?>/dashboard/admin/donations.php">
            <span><i class="fa fa-hand-holding-heart me-2 text-navy"></i>Donation Management</span><i class="fa fa-chevron-right text-gray small"></i>
          </a>
          <a class="list-group-item px-0 d-flex justify-content-between align-items-center" href="<?= APP_URL ?>/dashboard/admin/credentials.php">
            <span><i class="fa fa-key me-2 text-navy"></i>Change Admin Login Credentials</span><i class="fa fa-chevron-right text-gray small"></i>
          </a>
        </div>
      </div>
    </div>
  </div>

  <div class="col-lg-6">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3"><h6 class="fw-600 text-navy mb-0"><i class="fa fa-hands-holding-circle me-2"></i>Youth in Action — Latest Published Works</h6></div>
      <div class="card-body pt-0">
        <?php
        $acts = [];
        try {
            $stmt = db()->query('SELECT * FROM youth_activities WHERE is_published = 1 ORDER BY created_at DESC LIMIT 4');
            $acts = $stmt->fetchAll();
        } catch (Throwable $e) {}
        ?>
        <?php if ($acts): ?>
          <div class="row g-3">
            <?php foreach ($acts as $a): ?>
              <div class="col-md-6">
                <div class="d-flex align-items-center gap-2 border rounded-3 p-2 h-100">
                  <?php if ($a['media_path'] && $a['activity_type'] === 'photo'): ?>
                    <img src="<?= APP_URL ?>/uploads/<?= e($a['media_path']) ?>" alt="<?= e($a['title']) ?>" width="64" height="48" style="object-fit:cover;border-radius:6px;" loading="lazy">
                  <?php else: ?>
                    <div class="d-flex align-items-center justify-content-center" style="width:64px;height:48px;background:var(--gray-bg);border-radius:6px;"><i class="fa <?= $a['activity_type']==='video' ? 'fa-video' : 'fa-hands-holding-circle' ?> text-navy"></i></div>
                  <?php endif; ?>
                  <div class="small">
                    <div class="fw-600"><?= e(mb_strimwidth($a['title'],0,38,'…')) ?></div>
                    <div class="text-gray"><?= $a['activity_date'] ? formatDate($a['activity_date']) : '' ?></div>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <p class="text-gray mb-0 py-3 text-center">No published activities yet.<br>
            <a class="small" href="<?= APP_URL ?>/modules/youth_action/create.php">Share the first youth work now</a>.</p>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>