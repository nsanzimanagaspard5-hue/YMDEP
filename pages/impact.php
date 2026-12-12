<?php
/**
 * pages/impact.php - YEI Impact
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
$pageTitle       = 'Our Impact';
$pageDescription = 'See YEI\'s real-time impact across Rwanda — youth empowered, sessions delivered, resources shared and certificates issued.';
$pagePillar      = '';
$stats = getImpactStats();
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="page-header">
  <div class="container">
    <nav aria-label="breadcrumb"><ol class="breadcrumb">
      <li class="breadcrumb-item"><a href="<?= APP_URL ?>/">Home</a></li>
      <li class="breadcrumb-item active">Impact</li>
    </ol></nav>
    <h1>Our Impact</h1>
    <p class="mb-0" style="color:rgba(255,255,255,.85);">Real-time statistics generated from our programs across Rwanda.</p>
  </div>
</section>

<!-- Impact counters -->
<section class="section pt-3">
  <div class="container">
    <div class="row g-4">
      <?php
      $impact = [
          ['participants','Internet Youth Empowered','fa-users','digital'],
          ['facilitators','Expert Facilitators','fa-chalkboard-user','mental'],
          ['sessions','Live Sessions Delivered','fa-calendar-check','financial'],
          ['resources','Resources Shared','fa-folder-open','digital'],
          ['certificates','Certificates Issued','fa-award','mental'],
          ['volunteers','Active Volunteers','fa-hand-holding-heart','financial'],
          ['partners','Partner Organizations','fa-handshake','navy'],
          ['attendance_rate','Average Attendance','fa-user-check','digital'],
      ];
      foreach ($impact as [$key,$label,$icon,$color]): ?>
        <div class="col-6 col-md-3">
          <div class="counter-box">
            <div class="counter-icon text-<?= $color ?>"><i class="fa <?= $icon ?>"></i></div>
            <div class="counter" data-counter="<?= $stats[$key] ?>" data-suffix="<?= $key === 'attendance_rate' ? '%' : '+' ?>">0</div>
            <div class="counter-label"><?= $label ?></div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- ═══════════ PHASE 2 — ENROLLMENT & LEARNING (real database figures) ═══════════ -->
<section class="section section-alt">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">Enrollment &amp; Learning</span>
      <h2 class="section-title">How Many Are Learning?</h2>
      <p class="text-gray mx-auto" style="max-width:640px;">
        Every figure below is queried live from the YEI database &mdash; real registrations and real
        course enrollments, never example values. We publish the true rate, even while it grows.
      </p>
    </div>

    <?php
    $impactDbOk = true;
    try { db()->query('SELECT 1'); } catch (Throwable $e) { $impactDbOk = false; }
    $coverage = $impactDbOk ? ymdepCourseCoverage() : ['eligible' => 0, 'courses' => []];
    ?>

    <?php if (!$impactDbOk): ?>
      <div class="alert alert-warning text-center">
        <i class="fa fa-triangle-exclamation me-2"></i>
        Enrollment statistics are temporarily unavailable. Please refresh this page in a moment.
      </div>
    <?php else: ?>
      <div class="row g-4 mb-4">
        <?php
        $cards = [
            ['eligible_participants', 'Registered Participants', 'fa-user-check', 'Active participant & volunteer accounts', null],
            ['enrolled_participants', 'Enrolled in at least 1 Course', 'fa-graduation-cap', 'Distinct learners with a valid enrollment', null],
            ['enrollment_rate',       'Enrollment Rate', 'fa-percent', 'Enrolled divided by registered times 100', '%'],
            ['total_enrollments',     'Total Course Enrollments', 'fa-layer-group', 'Every participant-course enrollment row', null],
            ['published_courses',     'Published Courses', 'fa-book-open', 'Open for enrollment right now', null],
            ['completion_rate',       'Course Completion Rate', 'fa-medal', 'Completed divided by enrolled enrollments', '%'],
        ];
        foreach ($cards as [$key, $label, $icon, $hint, $suffix]):
            $val = $stats[$key] ?? null;
            if ($val === null): ?>
              <div class="col-6 col-md-4 col-lg-2">
                <div class="counter-box" title="<?= e($hint) ?>">
                  <div class="counter-icon text-navy"><i class="fa <?= $icon ?>"></i></div>
                  <div class="counter" style="font-size:1.4rem;">&mdash;</div>
                  <div class="counter-label"><?= $label ?></div>
                  <div class="small text-muted">Unavailable</div>
                </div>
              </div>
            <?php else: ?>
              <div class="col-6 col-md-4 col-lg-2">
                <div class="counter-box" title="<?= e($hint) ?>">
                  <div class="counter-icon text-navy"><i class="fa <?= $icon ?>"></i></div>
                  <div class="counter" data-counter="<?= (int)round((float)$val) ?>" data-suffix="<?= $suffix ?? '+' ?>">0</div>
                  <div class="counter-label"><?= $label ?></div>
                  <?php if ($suffix === '%'): ?><div class="small text-muted"><?= number_format((float)$val, 1) ?>%</div><?php endif; ?>
                </div>
              </div>
            <?php endif;
        endforeach; ?>
      </div>
      <div class="row g-4 align-items-stretch">
        <div class="col-lg-7">
          <div class="card card-shadow border-0 h-100">
            <div class="card-header bg-white border-0 pt-3">
              <h6 class="fw-600 text-navy mb-0"><i class="fa fa-chart-column me-2"></i>Course Participation Coverage</h6>
            </div>
            <div class="card-body">
              <?php if (!$coverage['courses']): ?>
                <div class="text-center py-4">
                  <i class="fa fa-book-open fa-2x text-muted mb-2"></i>
                  <p class="text-gray mb-0">No courses have been published yet. Course participation figures will appear here as soon as they are.</p>
                </div>
              <?php else: ?>
                <canvas id="coverageChart" height="220" aria-label="Enrolled participants per course" role="img"></canvas>
                <p class="small text-muted mt-2 mb-0">
                  Based on <?= (int)$coverage['eligible'] ?> eligible registered participant<?= $coverage['eligible'] === 1 ? '' : 's' ?>.
                </p>
              <?php endif; ?>
            </div>
          </div>
        </div>
        <div class="col-lg-5">
          <div class="card card-shadow border-0 h-100">
            <div class="card-header bg-white border-0 pt-3">
              <h6 class="fw-600 text-navy mb-0"><i class="fa fa-list-check me-2"></i>Learning Activity</h6>
            </div>
            <div class="card-body pt-0">
              <?php
              $activityRows = [
                  ['Participants with course activity', $stats['active_learners'] ?? 0],
                  ['Participants who completed a course', $stats['completed_participants'] ?? 0],
                  ['Assessments finalized', $stats['assessments_completed'] ?? 0],
                  ['Participants who took a pre-test', $stats['pretest_participants'] ?? 0],
                  ['Participants who took a post-test', $stats['posttest_participants'] ?? 0],
              ];
              foreach ($activityRows as [$l, $v]): ?>
                <div class="d-flex justify-content-between py-2 border-bottom">
                  <span class="text-gray"><?= $l ?></span>
                  <span class="fw-700 text-navy"><?= number_format((int)$v) ?></span>
                </div>
              <?php endforeach; ?>
              <div class="d-flex justify-content-between py-2">
                <span class="text-gray">Average attendance (sessions)</span>
                <span class="fw-700 text-navy"><?= number_format($stats['attendance_rate']) ?>%</span>
              </div>
            </div>
          </div>
        </div>
      </div>

      <?php if ($coverage['courses']): ?>
      <script>
      window.addEventListener('load', function () {
        var el = document.getElementById('coverageChart');
        if (!el || typeof Chart === 'undefined') return;
        new Chart(el, {
          type: 'bar',
          data: {
            labels: <?= json_encode(array_map(static fn($c) => mb_strimwidth($c['title'], 0, 28, '…'), $coverage['courses'])) ?>,
            datasets: [
              { label: 'Enrolled participants',
                data: <?= json_encode(array_map(static fn($c) => (int)$c['enrolled'], $coverage['courses'])) ?>,
                backgroundColor: '#2E75B6' },
              { label: 'Not yet enrolled',
                data: <?= json_encode(array_map(static fn($c) => (int)$c['missing'], $coverage['courses'])) ?>,
                backgroundColor: '#dfe6f0' }
            ]
          },
          options: {
            responsive: true,
            plugins: { legend: { position: 'bottom' } },
            scales: { x: { stacked: true }, y: { stacked: true, beginAtZero: true, ticks: { precision: 0 } } }
          }
        });
      });
      </script>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</section>

<!-- Why it matters -->
<section class="section section-alt">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">Why It Matters</span>
      <h2 class="section-title">Empowerment That Lasts</h2>
    </div>
    <div class="row g-4">
      <?php
      $points = [
          ['fa-laptop-code','Digital Skills, Digital Jobs','Youth gain employable digital skills that open doors to freelancing and remote work.'],
          ['fa-brain','Resilient and Confident Youth','Mental wellbeing support helps youth manage pressure and thrive.'],
          ['fa-coins','Financial Independence','Saving and entrepreneurship skills build a secure financial future.'],
          ['fa-people-group','Strong Communities','Our alumni become mentors, volunteers and leaders in their communities.'],
      ];
      foreach ($points as [$icon,$title,$desc]): ?>
        <div class="col-md-6">
          <div class="feature-card">
            <div class="f-icon digital-bg"><i class="fa <?= $icon ?>"></i></div>
            <h5><?= $title ?></h5>
            <p class="text-gray mb-0"><?= $desc ?></p>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- Call to action -->
<section class="section pt-0">
  <div class="container">
    <div class="cta-band">
      <h2>Be Part of the Impact</h2>
      <p class="mx-auto mb-4" style="max-width:520px;">Join as a participant, volunteer, facilitator or partner and help us reach more youth across Rwanda.</p>
      <div class="d-flex flex-wrap gap-3 justify-content-center">
        <a href="<?= APP_URL ?>/pages/get-involved.php" class="btn btn-gold btn-lg">Get Involved</a>
        <a href="<?= APP_URL ?>/auth/register.php" class="btn btn-outline-light btn-lg">Join Now</a>
      </div>
    </div>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>