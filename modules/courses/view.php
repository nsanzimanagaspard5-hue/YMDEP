<?php
/**
 * modules/courses/view.php - Public course view page
 * Shows course details, enrollment button, and learning progress.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();

$courseId = (int)($_GET['id'] ?? 0);
if (!$courseId) {
    flash('error', 'Invalid course.');
    redirect(APP_URL . '/dashboard/');
}

// Get course with facilitator info
$stmt = db()->prepare(
    'SELECT c.*, d.name AS department_name,
            u.first_name AS fac_first, u.last_name AS fac_last
     FROM courses c
     JOIN departments d ON c.department_id = d.id
     LEFT JOIN users u ON u.id = c.facilitator_id
     WHERE c.id = ? AND c.is_published = 1'
);
$stmt->execute([$courseId]);
$course = $stmt->fetch();

if (!$course) {
    flash('error', 'Course not found.');
    redirect(APP_URL . '/dashboard/');
}

$u = isLoggedIn() ? currentUser() : null;
$isEnrolled = false;
$enrollment = null;
$preTestAttempt = null;
$postTestAttempt = null;
$preTest = null;
$postTest = null;

if ($u) {
    // Check enrollment
    $stmt = db()->prepare('SELECT * FROM course_enrollments WHERE course_id = ? AND user_id = ?');
    $stmt->execute([$courseId, (int)$u['id']]);
    $enrollment = $stmt->fetch();
    $isEnrolled = (bool)$enrollment;

    // Get tests
    try {
        $stmt = db()->prepare('SELECT * FROM tests WHERE course_id = ? AND is_active = 1 ORDER BY test_type');
        $stmt->execute([$courseId]);
        foreach ($stmt->fetchAll() as $t) {
            if ($t['test_type'] === 'pre_test') $preTest = $t;
            else $postTest = $t;
        }
    } catch (Throwable $e) {}

    // Get test attempts for this user
    if ($preTest) {
        $stmt = db()->prepare('SELECT * FROM test_attempts WHERE test_id = ? AND user_id = ? AND status = "graded" ORDER BY submitted_at DESC LIMIT 1');
        $stmt->execute([(int)$preTest['id'], (int)$u['id']]);
        $preTestAttempt = $stmt->fetch();
    }
    if ($postTest) {
        $stmt = db()->prepare('SELECT * FROM test_attempts WHERE test_id = ? AND user_id = ? AND status = "graded" ORDER BY submitted_at DESC LIMIT 1');
        $stmt->execute([(int)$postTest['id'], (int)$u['id']]);
        $postTestAttempt = $stmt->fetch();
    }
}

// Enrollment count
$enrollmentCount = 0;
try {
    $stmt = db()->prepare('SELECT COUNT(*) FROM course_enrollments WHERE course_id = ? AND status = "active"');
    $stmt->execute([$courseId]);
    $enrollmentCount = (int)$stmt->fetchColumn();
} catch (Throwable $e) {}

$pageTitle = e($course['title']);

// ── COURSE CONTENT PROTECTION ─────────────────────────────────────────────
// The course description and content are protected learning material. Loading
// includes/protection.php here makes the browser-level deterrent active on this
// page for the [data-ymdep-protected] region below.
//
// HONEST SCOPE: this discourages ordinary browser copying, right-click,
// Ctrl+C/S/P/U and printing. It CANNOT and does not claim to stop an
// operating-system screenshot, a camera, a second device, a browser extension
// or developer tools. Server-side authorisation in api/resource.php is what
// actually decides who may read a protected FILE. Reading, scrolling,
// navigation, buttons and form fields all keep working normally.
$ymdepProtectPage = true;
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/protection.php';
?>

<div class="page-header">
  <div class="container">
    <nav aria-label="breadcrumb">
      <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= APP_URL ?>/">Home</a></li>
        <li class="breadcrumb-item"><a href="<?= APP_URL ?>/pages/programs/<?= $course['pillar'] ?>.php"><?= pillarLabel($course['pillar']) ?></a></li>
        <li class="breadcrumb-item active"><?= e($course['title']) ?></li>
      </ol>
    </nav>
    <h1><?= e($course['title']) ?></h1>
    <div class="d-flex flex-wrap gap-2 mt-2">
      <span class="badge <?= pillarBadgeClass($course['pillar']) ?>"><?= pillarLabel($course['pillar']) ?></span>
      <span class="badge bg-light text-dark"><?= e($course['department_name']) ?></span>
      <span class="badge bg-light text-dark"><i class="fa fa-users me-1"></i><?= $enrollmentCount ?> enrolled</span>
    </div>
  </div>
</div>

<div class="container py-4">
  <?= flashHtml() ?>
  <div class="row g-4">
    <!-- Main content -->
    <div class="col-lg-8">
      <?php if (courseThumbnailUrl($course['thumbnail']) !== ''): ?>
        <img src="<?= e(courseThumbnailUrl($course['thumbnail'])) ?>"
             alt="<?= e($course['title']) ?>"
             class="w-100 rounded-3 mb-4"
             style="max-height:360px;object-fit:cover;">
      <?php endif; ?>

      <div class="card card-shadow border-0 mb-4">
        <?php /* Course description + content are PROTECTED learning material.
                The browser-level deterrent (includes/protection.php +
                assets/js/course-protect.js + assets/css/ymdep-protect.css)
                discourages selection, copying, right-click, Ctrl+C/S/P/U and
                printing of this region.

                It deliberately does NOT block reading, scrolling, zooming,
                navigation, buttons, or any form field elsewhere on the page,
                so enrolment and the tests keep working normally. It is a UI
                deterrent only: it cannot stop an operating-system screenshot,
                a camera or developer tools, and the file-level control is the
                server-side authorisation in api/resource.php. */ ?>
        <div class="card-body" data-ymdep-protected="1">
          <h5 class="fw-700 text-navy">About This Course</h5>
          <div class="text-gray"><?= renderRichHtml((string)$course['description']) ?></div>
          <?php if ($course['content']): ?>
            <hr>
            <h6 class="fw-600 text-navy">Course Content</h6>
            <div class="text-gray"><?= renderRichHtml((string)$course['content']) ?></div>
          <?php endif; ?>
        </div>
      </div>

      <?php if ($isEnrolled): ?>
        <!-- Learning progress for enrolled users -->
        <div class="card card-shadow border-0">
          <div class="card-header bg-white border-0 pt-3">
            <h6 class="fw-600 text-navy mb-0"><i class="fa fa-graduation-cap me-2"></i>Your Learning Progress</h6>
          </div>
          <div class="card-body">
            <?php
            // REAL progress: lessons completed (completed_at) + submitted tests,
            // with the post-test only counting once it is FINALIZED.
            $viewProgress = courseProgressPercent($courseId, (int)$u['id']);
            $viewStatus   = courseProgressStatus($courseId, (int)$u['id']);
            ?>
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
              <span class="small text-gray fw-600">
                Overall progress: <?= (int)$viewProgress['percent'] ?>%
              </span>
              <?= courseProgressBadge($viewStatus) ?>
            </div>
            <div class="progress mb-4" style="height:8px;">
              <div class="progress-bar" role="progressbar"
                   style="width:<?= (int)$viewProgress['percent'] ?>%;background:#2E8B57;"
                   aria-valuenow="<?= (int)$viewProgress['percent'] ?>" aria-valuemin="0" aria-valuemax="100"></div>
            </div>
            <?php if (!empty($viewProgress['remaining'])): ?>
              <ul class="small text-gray mb-4 ps-3">
                <?php foreach ($viewProgress['remaining'] as $item): ?>
                  <li><?= e($item) ?></li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
            <div class="row g-3">
          <div class="card-body">
            <div class="row g-3">
              <!-- Pre-test -->
              <div class="col-md-4">
                <div class="border rounded-3 p-3 text-center h-100">
                  <div class="mb-2" style="font-size:2rem;color:<?= $preTestAttempt ? '#2E8B57' : '#2E75B6' ?>;">
                    <i class="fa fa-<?= $preTestAttempt ? 'check-circle' : 'clipboard-list' ?>"></i>
                  </div>
                  <div class="fw-600 mb-1">Pre-Test</div>
                  <?php if ($preTestAttempt): ?>
                    <div class="text-success small fw-600"><?= number_format($preTestAttempt['percentage'], 1) ?>%</div>
                    <div class="text-gray small">Completed</div>
                  <?php elseif ($preTest): ?>
                    <div class="text-gray small mb-2">Not taken yet</div>
                    <a href="<?= APP_URL ?>/modules/courses/take_test.php?test_id=<?= $preTest['id'] ?>"
                       class="btn btn-sm btn-navy">Start Pre-Test</a>
                  <?php else: ?>
                    <div class="text-gray small">Not available</div>
                  <?php endif; ?>
                </div>
              </div>

              <!-- Learning -->
              <div class="col-md-4">
                <div class="border rounded-3 p-3 text-center h-100">
                  <div class="mb-2" style="font-size:2rem;color:#C9971A;">
                    <i class="fa fa-book-open"></i>
                  </div>
                  <div class="fw-600 mb-1">Learning</div>
                  <?php if ($preTestAttempt || !$preTest): ?>
                    <div class="text-gray small mb-2">Course materials</div>
                    <a href="#course-content" class="btn btn-sm btn-gold">Study Now</a>
                  <?php else: ?>
                    <div class="text-gray small">Complete pre-test first</div>
                  <?php endif; ?>
                </div>
              </div>

              <!-- Post-test -->
              <div class="col-md-4">
                <div class="border rounded-3 p-3 text-center h-100">
                  <div class="mb-2" style="font-size:2rem;color:<?= $postTestAttempt ? '#2E8B57' : '#595959' ?>;">
                    <i class="fa fa-<?= $postTestAttempt ? 'check-circle' : 'clipboard-check' ?>"></i>
                  </div>
                  <div class="fw-600 mb-1">Post-Test</div>
                  <?php if ($postTestAttempt): ?>
                    <?php if ($postTestAttempt['percentage'] !== null): ?>
                      <div class="text-success small fw-600"><?= number_format((float)$postTestAttempt['percentage'], 1) ?>%</div>
                    <?php else: ?>
                      <div class="text-warning small fw-600"><i class="fa fa-clock me-1"></i>Awaiting marking</div>
                    <?php endif; ?>
                    <a href="<?= APP_URL ?>/modules/courses/results.php?course_id=<?= $courseId ?>"
                       class="btn btn-sm btn-outline-success mt-1">View Results</a>
                  <?php elseif ($postTest && ($preTestAttempt || !$preTest)): ?>
                    <div class="text-gray small mb-2">After studying</div>
                    <a href="<?= APP_URL ?>/modules/courses/take_test.php?test_id=<?= $postTest['id'] ?>"
                       class="btn btn-sm btn-outline-primary">Take Post-Test</a>
                  <?php else: ?>
                    <div class="text-gray small">Complete pre-test first</div>
                  <?php endif; ?>
                </div>
              </div>
            </div>

            <?php if ($preTestAttempt && $postTestAttempt): ?>
              <div class="mt-3 text-center">
                <a href="<?= APP_URL ?>/modules/courses/results.php?course_id=<?= $courseId ?>"
                   class="btn btn-navy"><i class="fa fa-chart-bar me-2"></i>View Full Results & Progress</a>
              </div>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>
    </div>

    <!-- Sidebar -->
    <div class="col-lg-4">
      <div class="card card-shadow border-0 sticky-top" style="top:80px;">
        <div class="card-body">
          <div class="mb-3">
            <div class="text-gray small">Facilitator</div>
            <div class="fw-600"><?= e($course['fac_first'] . ' ' . $course['fac_last']) ?></div>
          </div>
          <div class="mb-3">
            <div class="text-gray small">Department</div>
            <div class="fw-600"><?= e($course['department_name']) ?></div>
          </div>
          <div class="mb-3">
            <div class="text-gray small">Program</div>
            <span class="badge <?= pillarBadgeClass($course['pillar']) ?>"><?= pillarLabel($course['pillar']) ?></span>
          </div>
          <?php if ($course['enrollment_limit']): ?>
            <div class="mb-3">
              <div class="text-gray small">Enrollment</div>
              <div class="fw-600"><?= $enrollmentCount ?> / <?= $course['enrollment_limit'] ?></div>
            </div>
          <?php endif; ?>

          <hr>

          <?php if (!$u): ?>
            <a href="<?= APP_URL ?>/auth/login.php" class="btn btn-navy w-100 mb-2">
              <i class="fa fa-right-to-bracket me-2"></i>Login to Enroll
            </a>
            <a href="<?= APP_URL ?>/auth/register.php" class="btn btn-outline-secondary w-100">
              Create Free Account
            </a>
          <?php elseif ($isEnrolled): ?>
            <?php
              $vState = courseCompletionState($courseId, (int)$u['id']);
              $topicsTotal = (int)$vState['lessons_total'];
              $topicsDone  = (int)$vState['lessons_done'];
              $topicsLeft  = max(0, $topicsTotal - $topicsDone);
              $allTopicsComplete = ($topicsTotal === 0 || $topicsDone >= $topicsTotal);
              $preTestDone = (!$preTest || (bool)$preTestAttempt);
            ?>
            <div class="alert alert-success small mb-3">
              <i class="fa fa-check-circle me-1"></i>You are enrolled in this course.
            </div>
            <div class="border rounded-3 p-3 bg-light small mb-3">
              <div class="fw-600 text-navy mb-2">Course Learning Path</div>
              <div class="d-flex justify-content-between mb-1">
                <span>1. Pre-Test</span>
                <span class="fw-600 <?= $preTestDone ? 'text-success' : 'text-warning' ?>">
                  <?= !$preTest ? 'Not required' : ($preTestAttempt ? 'Completed' : 'Required first') ?>
                </span>
              </div>
              <div class="d-flex justify-content-between mb-1">
                <span>2. Topics</span>
                <span class="fw-600 <?= $allTopicsComplete ? 'text-success' : 'text-primary' ?>">
                  <?= $topicsTotal > 0 ? ($topicsDone . ' / ' . $topicsTotal . ' completed') : 'Course content' ?>
                </span>
              </div>
              <div class="d-flex justify-content-between">
                <span>3. Post-Test</span>
                <span class="fw-600 <?= $postTestAttempt ? 'text-success' : (($preTestDone && $allTopicsComplete) ? 'text-primary' : 'text-muted') ?>">
                  <?= !$postTest ? 'Not assigned' : ($postTestAttempt ? 'Submitted' : (($preTestDone && $allTopicsComplete) ? 'Unlocked' : 'Locked')) ?>
                </span>
              </div>
            </div>

            <?php if ($preTest && !$preTestAttempt): ?>
              <div class="alert alert-info small mb-3">
                <i class="fa fa-info-circle me-1"></i>Please complete the required pre-test before accessing the learning topics.
              </div>
              <a href="<?= APP_URL ?>/modules/courses/take_test.php?test_id=<?= $preTest['id'] ?>" class="btn btn-navy w-100">
                <i class="fa fa-play me-2"></i>Take Pre-Test (Required First)
              </a>
            <?php else: ?>
              <a href="<?= APP_URL ?>/modules/courses/learn.php?course_id=<?= $courseId ?>" class="btn btn-navy w-100 mb-2">
                <i class="fa fa-book-open me-2"></i><?= $allTopicsComplete ? 'Review Course Content' : 'Continue Learning (' . $topicsLeft . ' topic' . ($topicsLeft === 1 ? '' : 's') . ' left)' ?>
              </a>

              <?php if ($postTest): ?>
                <?php
                  $postMaxAttempts = isset($postTest['max_attempts']) ? (int)$postTest['max_attempts'] : 1;
                  $postUsed = 0;
                  try {
                      $puStmt = db()->prepare('SELECT COUNT(*) FROM test_attempts WHERE test_id = ? AND user_id = ? AND status = "graded"');
                      $puStmt->execute([(int)$postTest['id'], (int)$u['id']]);
                      $postUsed = (int)$puStmt->fetchColumn();
                  } catch (Throwable $e) {}
                  $canAttemptPost = ($postMaxAttempts === 0 || $postUsed < $postMaxAttempts);
                ?>
                <?php if (!$allTopicsComplete): ?>
                  <div class="alert alert-warning small mt-2 mb-0">
                    <i class="fa fa-lock me-1"></i>Complete all remaining course topics (<?= $topicsLeft ?> remaining) to unlock the Post-Test.
                  </div>
                <?php elseif ($postUsed > 0): ?>
                  <a href="<?= APP_URL ?>/modules/courses/results.php?course_id=<?= $courseId ?>" class="btn btn-success w-100 mt-1">
                    <i class="fa fa-chart-bar me-2"></i>View My Results
                  </a>
                  <?php if ($canAttemptPost): ?>
                    <a href="<?= APP_URL ?>/modules/courses/take_test.php?test_id=<?= $postTest['id'] ?>" class="btn btn-outline-navy w-100 mt-2">
                      <i class="fa fa-rotate-right me-2"></i>Retake Post-Test (Attempt <?= $postUsed + 1 ?><?= $postMaxAttempts > 0 ? ' of ' . $postMaxAttempts : '' ?>)
                    </a>
                  <?php endif; ?>
                <?php else: ?>
                  <a href="<?= APP_URL ?>/modules/courses/take_test.php?test_id=<?= $postTest['id'] ?>" class="btn btn-gold w-100 mt-1">
                    <i class="fa fa-clipboard-check me-2"></i>Take Post-Test
                  </a>
                <?php endif; ?>
              <?php elseif ($preTestAttempt): ?>
                <a href="<?= APP_URL ?>/modules/courses/results.php?course_id=<?= $courseId ?>" class="btn btn-outline-success w-100 mt-1">
                  <i class="fa fa-chart-bar me-2"></i>View Pre-Test Results
                </a>
              <?php endif; ?>
            <?php endif; ?>
          <?php else: ?>
            <?php /* Only the learner roles see the enrollment button. Staff accounts
                    (admin / director / dept_manager / facilitator / mentor / partner)
                    may review the course but can never enroll — enroll.php rejects
                    them server-side regardless of this UI. */ ?>
            <?php if ($u && ymdepCanEnrollInCourses($u)): ?>
              <a href="<?= APP_URL ?>/modules/courses/enroll.php?id=<?= $courseId ?>"
                 class="btn btn-navy w-100 btn-lg">
                <i class="fa fa-graduation-cap me-2"></i>Enroll Now
              </a>
              <p class="text-gray small text-center mt-2 mb-0">Free enrollment. No payment required.</p>
            <?php elseif ($u): ?>
              <div class="alert alert-secondary small mb-0">
                <i class="fa fa-shield-halved me-1"></i>
                <strong>Enrollment is for participants only.</strong>
                Your <?= e(ucfirst((string)$u['role_slug'])) ?> account can review this course but cannot enroll in it.
              </div>
            <?php else: ?>
              <?php /* Anonymous visitors keep the original "Enroll Now" link; the
                      enrollment page itself sends them to the login form. */ ?>
              <a href="<?= APP_URL ?>/modules/courses/enroll.php?id=<?= $courseId ?>"
                 class="btn btn-navy w-100 btn-lg">
                <i class="fa fa-graduation-cap me-2"></i>Enroll Now
              </a>
              <p class="text-gray small text-center mt-2 mb-0">Free enrollment. No payment required.</p>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- YMDEP Learning AI — course-aware study assistant (separate from the website assistant) -->
<?php
$aiContextType  = 'course';
$aiContextId    = (string)$courseId;
$aiContextLabel = $course['title'];
$aiTitle        = 'YEI Learning AI';
$aiSubtitle     = 'Study assistant for this course';
$aiWelcome      = "Hi! I'm the YEI Learning AI 👋\n\n"
    . "I can explain this course's concepts in simple words, give you examples, help you understand why an answer is correct, and suggest what to study next. "
    . "What would you like to understand about **" . $course['title'] . "**?";
?>
<section class="section section-alt">
  <div class="container">
    <div class="text-center mb-4">
      <span class="kicker center">Learning Assistant</span>
      <h2 class="section-title">Ask YEI Learning AI</h2>
      <p class="section-sub mx-auto">Your course-aware study assistant — ask anything about this course.</p>
    </div>
    <div class="row justify-content-center">
      <div class="col-12 col-lg-10 col-xl-9">
        <?php include __DIR__ . '/../../includes/ai/embed.php'; ?>
      </div>
    </div>
  </div>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
