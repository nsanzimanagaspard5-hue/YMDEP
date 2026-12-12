<?php
/**
 * dashboard/analytics.php - Impact analytics (admin roles)
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
if (!in_array($u['role_slug'], ['super_admin','director','dept_manager'], true)) {
    http_response_code(403);
    include __DIR__ . '/../includes/403.php';
    exit;
}
$dashTitle = 'Impact Analytics';
$stats = getImpactStats();

// Pillar breakdown
$pillarStats = [];
try {
    $stmt = db()->query("SELECT pillar, COUNT(*) AS total FROM sessions GROUP BY pillar");
    $pillarStats = $stmt->fetchAll();
} catch (Throwable $e) {}
?>
<?php include __DIR__ . '/../includes/dash_header.php'; ?>

<div class="row g-3 mb-4">
  <?php
  $cards = [
      ['participants', 'fa-users', 'Youth Empowered', 'digital'],
      ['sessions', 'fa-calendar-check', 'Sessions', 'mental'],
      ['attendance_rate', 'fa-user-check', 'Attendance Rate', 'financial'],
      ['certificates', 'fa-award', 'Certificates', 'navy'],
  ];
  foreach ($cards as [$key, $icon, $label, $color]):
      $bg = $color === 'mental' ? 'pillar-mental-bg' : ($color === 'financial' ? 'pillar-financial-bg' : 'pillar-digital-bg');
      $suffix = $key === 'attendance_rate' ? '%' : '+'; ?>
    <div class="col-6 col-lg-3">
      <div class="stat-card d-flex align-items-center gap-3">
        <div class="stat-icon <?= $bg ?>"><i class="fa <?= $icon ?>"></i></div>
        <div>
          <div class="stat-value"><?= number_format($stats[$key]) ?><?= $suffix ?></div>
          <div class="stat-label"><?= $label ?></div>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<div class="row g-4">
  <div class="col-lg-7">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-chart-pie me-2"></i>Sessions by Pillar</h6>
      </div>
      <div class="card-body">
        <canvas id="pillarChart" height="220"></canvas>
      </div>
    </div>
  </div>
  <div class="col-lg-5">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-chart-column me-2"></i>Key Metrics</h6>
      </div>
      <div class="card-body">
        <div class="d-flex justify-content-between py-2 border-bottom">
          <span class="text-gray">Resources Uploaded</span><span class="fw-700 text-navy"><?= number_format($stats['resources']) ?></span>
        </div>
        <div class="d-flex justify-content-between py-2 border-bottom">
          <span class="text-gray">Facilitators</span><span class="fw-700 text-navy"><?= number_format($stats['facilitators']) ?></span>
        </div>
        <div class="d-flex justify-content-between py-2 border-bottom">
          <span class="text-gray">Volunteers</span><span class="fw-700 text-navy"><?= number_format($stats['volunteers']) ?></span>
        </div>
        <div class="d-flex justify-content-between py-2 border-bottom">
          <span class="text-gray">Partners</span><span class="fw-700 text-navy"><?= number_format($stats['partners']) ?></span>
        </div>
        <div class="d-flex justify-content-between py-2">
          <span class="text-gray">Attendance Rate</span><span class="fw-700 text-navy"><?= number_format($stats['attendance_rate']) ?>%</span>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  var ctx = document.getElementById('pillarChart');
  if (!ctx) return;
  new Chart(ctx, {
    type: 'doughnut',
    data: {
      labels: ['Digital Literacy', 'Mental Health', 'Financial Literacy'],
      datasets: [{
        data: [<?= $pillarStats['digital_literacy']['total'] ?? 0 ?>, <?= $pillarStats['mental_health']['total'] ?? 0 ?>, <?= $pillarStats['financial_literacy']['total'] ?? 0 ?>],
        backgroundColor: ['#2E75B6', '#2E8B57', '#C9971A']
      }]
    },
    options: { responsive: true, plugins: { legend: { position: 'bottom' } } }
  });
});
</script>

<?php include __DIR__ . '/../includes/dash_footer.php'; ?>