<?php
/**
 * dashboard/my-courses.php — Participant "My Courses"
 * ────────────────────────────────────────────────────────────────────────────
 * Shows every course the signed-in participant is enrolled in, plus the
 * published catalogue they are NOT enrolled in yet.
 *
 * PROGRESS IS REAL. Nothing here is stored or invented: the percentage comes
 * from courseProgressPercent() (includes/helpers.php), which derives it from
 * the existing course_lesson_progress + test_attempts rows the learner
 * actually created.
 *
 * Reuses the existing course system: course_enrollments, courses, the existing
 * thumbnail column, and the existing view / learn / enroll pages.
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
requireLogin();
$u   = currentUser();
$uid = (int)$u['id'];
$dashTitle = 'My Courses';

// Participants and volunteers are the learner roles in YMDEP — the same roles
// the existing course_enroll page and dashboard course cards already accept.
if (!in_array($u['role_slug'], ['participant', 'volunteer'], true)) {
    http_response_code(403);
    include __DIR__ . '/../includes/403.php';
    exit;
}

// ── Enrolled courses ─────────────────────────────────────────
$enrolled = [];
try {
    $stmt = db()->prepare(
        'SELECT c.*, ce.status AS enrollment_status, ce.enrolled_at, ce.completed_at,
                d.name AS department_name,
                f.first_name AS fac_first, f.last_name AS fac_last
         FROM course_enrollments ce
         JOIN courses c     ON c.id = ce.course_id
         JOIN departments d ON d.id = c.department_id
         JOIN users f       ON f.id = c.facilitator_id
         WHERE ce.user_id = ? AND ce.status <> "dropped"
         ORDER BY ce.enrolled_at DESC'
    );
    $stmt->execute([$uid]);
    $enrolled = $stmt->fetchAll();
} catch (Throwable $e) { error_log('my-courses enrollments: ' . $e->getMessage()); }

// ── Published catalogue the participant is NOT enrolled in ──
$available = [];
try {
    $stmt = db()->prepare(
        'SELECT c.*, d.name AS department_name
         FROM courses c
         JOIN departments d ON d.id = c.department_id
         WHERE c.is_published = 1
           AND c.id NOT IN (
                 SELECT course_id FROM course_enrollments
                 WHERE user_id = ? AND status <> "dropped"
           )
         ORDER BY c.created_at DESC'
    );
    $stmt->execute([$uid]);
    $available = $stmt->fetchAll();
} catch (Throwable $e) { error_log('my-courses catalogue: ' . $e->getMessage()); }

include __DIR__ . '/../includes/dash_header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-graduation-cap me-2"></i>My Courses</h6>
    <p class="text-gray mb-0 small">Your enrolled courses and the progress you have made so far.</p>
  </div>
  <a href="<?= APP_URL ?>/dashboard/" class="btn btn-outline-secondary btn-sm"><i class="fa fa-arrow-left me-1"></i>Back to Dashboard</a>
</div>

<!-- ENROLLED -->
<div class="d-flex align-items-center gap-2 mb-3">
  <h6 class="fw-700 text-navy mb-0"><i class="fa fa-circle-check me-2" style="color:#2E8B57;"></i>Enrolled</h6>
  <span class="badge bg-success"><?= count($enrolled) ?></span>
</div>
<?php if (!$enrolled): ?>
  <div class="card card-shadow border-0 mb-4">
    <div class="card-body text-center py-5">
      <i class="fa fa-graduation-cap fa-3x text-gray mb-3"></i>
      <p class="text-gray mb-2">You are not enrolled in any course yet.</p>
      <p class="small text-gray mb-0">Browse the available courses below and enrol to get started.</p>
    </div>
  </div>
<?php else: ?>
  <div class="row g-3 mb-4">
    <?php foreach ($enrolled as $c):
        $cid    = (int)$c['id'];
        $prog   = courseProgressPercent($cid, $uid);
        $status = courseProgressStatus($cid, $uid);
        $cState = courseCompletionState($cid, $uid);
        $topicsTotal = (int)$cState['lessons_total'];
        $topicsDone  = (int)$cState['lessons_done'];
        $topicsLeft  = max(0, $topicsTotal - $topicsDone);
        $preDone     = (!$cState['has_pre'] || $cState['pre_submitted']);
        $postReady   = ($cState['has_post'] && $preDone && ($topicsTotal === 0 || $topicsDone >= $topicsTotal));
        $attCount    = 0;
        try {
            $acs = db()->prepare('SELECT COUNT(*) FROM test_attempts WHERE course_id = ? AND user_id = ? AND status = "graded"');
            $acs->execute([$cid, $uid]);
            $attCount = (int)$acs->fetchColumn();
        } catch (Throwable $e) {}
        // A course the system marks completed reads 100%; otherwise show the
        // real calculated figure.
        $percent = ($status['key'] === 'completed') ? 100 : $prog['percent'];
        $bar     = $percent >= 100 ? '#2E8B57' : ($percent > 0 ? '#2E75B6' : '#c9d3dd');
    ?>
      <div class="col-12 col-md-6 col-xl-4">
        <div class="card card-shadow border-0 h-100">
          <?php if (courseThumbnailUrl($c['thumbnail']) !== ''): ?>
            <img src="<?= e(courseThumbnailUrl($c['thumbnail'])) ?>" alt="<?= e($c['title']) ?>" style="width:100%;height:150px;object-fit:cover;border-radius:.5rem .5rem 0 0;">
          <?php endif; ?>
          <div class="card-body">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
              <h6 class="fw-700 mb-0"><?= e($c['title']) ?></h6>
              <?= courseProgressBadge($status) ?>
            </div>

            <p class="small text-gray mb-2">
              <i class="fa fa-layer-group me-1"></i><?= e($c['department_name']) ?>
              &nbsp;<span class="badge <?= pillarBadgeClass($c['pillar']) ?>"><?= pillarLabel($c['pillar']) ?></span>
            </p>

            <div class="d-flex justify-content-between small text-gray mb-1">
              <span>Progress</span>
              <strong style="color:var(--navy);"><?= (int)$percent ?>%</strong>
            </div>
            <div class="progress mb-2" style="height:8px;">
              <div class="progress-bar" role="progressbar" style="width:<?= (int)$percent ?>%;background:<?= $bar ?>;" aria-valuenow="<?= (int)$percent ?>" aria-valuemin="0" aria-valuemax="100"></div>
            </div>

            <?php if ($prog['total'] > 0): ?>
              <p class="small text-gray mb-2">
                <?= (int)$prog['done'] ?> of <?= (int)$prog['total'] ?> activities completed
                <span class="text-muted">(<?= $topicsDone ?>/<?= $topicsTotal ?> topics<?= $topicsLeft > 0 ? ', ' . $topicsLeft . ' remaining' : '' ?>,
                <?= (int)$prog['tests_done'] ?>/<?= (int)$prog['tests_total'] ?> tests)</span>
              </p>
            <?php else: ?>
              <p class="small text-gray mb-2">Course content has not been published yet.</p>
            <?php endif; ?>

            <div class="small mb-3 d-flex flex-wrap gap-1">
              <?php if ($cState['has_pre']): ?>
                <span class="badge bg-<?= $cState['pre_submitted'] ? 'success' : 'warning text-dark' ?>">
                  Pre-test: <?= $cState['pre_submitted'] ? 'Done' : 'Required' ?>
                </span>
              <?php endif; ?>
              <?php if ($cState['has_post']): ?>
                <span class="badge bg-<?= $cState['post_submitted'] ? ((int)$cState['post_pending_marking'] > 0 ? 'warning text-dark' : 'success') : ($postReady ? 'primary' : 'secondary') ?>">
                  Post-test: <?= $cState['post_submitted'] ? ((int)$cState['post_pending_marking'] > 0 ? 'Pending marking' : 'Done') : ($postReady ? 'Eligible' : 'Locked') ?>
                </span>
              <?php endif; ?>
              <?php if ($attCount > 0): ?>
                <span class="badge bg-light text-dark border"><?= $attCount ?> test attempt<?= $attCount === 1 ? '' : 's' ?></span>
              <?php endif; ?>
            </div>

            <div class="d-flex flex-wrap gap-2">
              <a href="<?= APP_URL ?>/modules/courses/view.php?id=<?= $cid ?>" class="btn btn-sm btn-navy">
                <i class="fa <?= $status['key'] === 'completed' ? 'fa-eye' : 'fa-play' ?> me-1"></i><?= $status['key'] === 'completed' ? 'View Course' : 'Continue' ?>
              </a>
              <?php if ($prog['total'] > 0): ?>
                <a href="<?= APP_URL ?>/modules/courses/learn.php?course_id=<?= $cid ?>" class="btn btn-sm btn-outline-secondary">Lessons</a>
              <?php endif; ?>
              <?php if ($attCount > 0): ?>
                <a href="<?= APP_URL ?>/modules/courses/results.php?course_id=<?= $cid ?>" class="btn btn-sm btn-outline-success">Results</a>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<!-- NOT ENROLLED -->
<div class="d-flex align-items-center gap-2 mb-3 mt-4">
  <h6 class="fw-700 text-navy mb-0"><i class="fa fa-book me-2" style="color:#7a7a7a;"></i>Available Courses</h6>
  <span class="badge bg-secondary"><?= count($available) ?></span>
  <span class="small text-gray">— not enrolled yet</span>
</div>

<?php if (!$available): ?>
  <div class="card card-shadow border-0">
    <div class="card-body text-center py-4">
      <p class="text-gray mb-0">No other published courses are available right now.</p>
    </div>
  </div>
<?php else: ?>
  <div class="row g-3">
    <?php foreach ($available as $c): $cid = (int)$c['id']; ?>
      <div class="col-12 col-md-6 col-xl-4">
        <div class="card card-shadow border-0 h-100">
          <?php if (courseThumbnailUrl($c['thumbnail']) !== ''): ?>
            <img src="<?= e(courseThumbnailUrl($c['thumbnail'])) ?>" alt="<?= e($c['title']) ?>" style="width:100%;height:150px;object-fit:cover;border-radius:.5rem .5rem 0 0;">
          <?php endif; ?>
          <div class="card-body">
            <h6 class="fw-700 mb-2"><?= e($c['title']) ?></h6>
            <p class="small text-gray mb-2">
              <i class="fa fa-layer-group me-1"></i><?= e($c['department_name']) ?>
              &nbsp;<span class="badge <?= pillarBadgeClass($c['pillar']) ?>"><?= pillarLabel($c['pillar']) ?></span>
            </p>
            <p class="small text-gray mb-3"><?= e(mb_strimwidth((string)$c['description'], 0, 110, '…')) ?></p>
            <span class="badge bg-light text-secondary border mb-3">Not enrolled</span>
            <div>
              <a href="<?= APP_URL ?>/modules/courses/view.php?id=<?= $cid ?>" class="btn btn-sm btn-outline-primary">View Details</a>
              <a href="<?= APP_URL ?>/modules/courses/enroll.php?id=<?= $cid ?>" class="btn btn-sm btn-navy">Enrol Now</a>
            </div>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php include __DIR__ . '/../includes/dash_footer.php'; ?>