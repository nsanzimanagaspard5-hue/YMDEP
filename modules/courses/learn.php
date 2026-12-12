<?php
/**
 * modules/courses/learn.php - Course learning view (read-only for learners)
 *
 * Learners (participant / volunteer) must be enrolled and can only READ the
 * course content: modules, lessons and learning materials. Mentors,
 * facilitators and admins may review the same content read-only so they can
 * follow what students are studying and leave feedback.
 *
 * Lesson activity is recorded in course_lesson_progress so the dashboard
 * progress cards reflect real database activity.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();

$u        = currentUser();
$courseId = (int)($_GET['course_id'] ?? 0);

if ($courseId <= 0) {
    flash('error', 'Invalid course.');
    redirect(APP_URL . '/dashboard/');
}

$course = getCourseOrNull($courseId);
if (!$course) {
    flash('error', 'Course not found.');
    redirect(APP_URL . '/dashboard/');
}

$uid        = (int)$u['id'];
$roleSlug   = $u['role_slug'] ?? '';
$isLearner  = in_array($roleSlug, ['participant', 'volunteer'], true);
$isReviewer = in_array($roleSlug, ['mentor', 'facilitator', 'super_admin', 'director', 'dept_manager'], true);

// ─ Access control ────────────────────────────────────────
$staffMayViewDraft = (!$course['is_published'])
    && (isAdmin() || canManageCourse($course, $u) || $roleSlug === 'mentor');
if (!$course['is_published'] && !$staffMayViewDraft) {
    flash('error', 'This course is not available yet.');
    redirect(APP_URL . '/dashboard/');
}

$enrolled = false;
try {
    $stmt = db()->prepare('SELECT status FROM course_enrollments WHERE course_id = ? AND user_id = ? LIMIT 1');
    $stmt->execute([$courseId, $uid]);
    $enrolled = ($stmt->fetch() !== false);
} catch (Throwable $e) {
    $enrolled = false;
}

if ($isLearner && !$enrolled) {
    flash('info', 'Please enroll in this course to access the learning content.');
    redirect(APP_URL . '/modules/courses/view.php?id=' . $courseId);
}
if (!$isLearner && !$isReviewer) {
    denyAccess('You do not have access to this course content.');
}

// Enforce learning sequence for learners: if an active Pre-test exists on this
// course, learners must complete and submit it before opening course topics.
if ($isLearner) {
    try {
        $ptStmt = db()->prepare(
            'SELECT id FROM tests WHERE course_id = ? AND test_type = "pre_test" AND is_active = 1 LIMIT 1'
        );
        $ptStmt->execute([$courseId]);
        $preTestId = (int)$ptStmt->fetchColumn();
        if ($preTestId > 0) {
            $paStmt = db()->prepare(
                'SELECT id FROM test_attempts WHERE test_id = ? AND user_id = ? AND status = "graded" LIMIT 1'
            );
            $paStmt->execute([$preTestId, $uid]);
            if (!$paStmt->fetchColumn()) {
                flash('warning', 'Please take and submit the course pre-test before starting the learning topics.');
                redirect(APP_URL . '/modules/courses/view.php?id=' . $courseId);
            }
        }
    } catch (Throwable $e) {
        error_log('Pre-test gate check error: ' . $e->getMessage());
    }
}

// ─ Course content ───────────────────────────────────────
$modules   = getCourseModules($courseId);
$lessons   = getCourseLessons($courseId);
$materials = getCourseMaterials($courseId);

$lessonsByModule = [];
foreach ($lessons as $lesson) {
    $lessonsByModule[(int)$lesson['module_id']][] = $lesson;
}

// Lessons already marked read by this user
$completedLessons = [];
try {
    $stmt = db()->prepare('SELECT lesson_id FROM course_lesson_progress
                           WHERE course_id = ? AND user_id = ? AND completed_at IS NOT NULL');
    $stmt->execute([$courseId, $uid]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $lid) {
        $completedLessons[(int)$lid] = true;
    }
} catch (Throwable $e) {}

// Active lesson (the first one when none is requested)
$activeLessonId = (int)($_GET['lesson'] ?? 0);
$activeLesson   = null;
foreach ($lessons as $lesson) {
    if ((int)$lesson['id'] === $activeLessonId) { $activeLesson = $lesson; break; }
}
if (!$activeLesson && $lessons) {
    $activeLesson   = $lessons[0];
    $activeLessonId = (int)$activeLesson['id'];
}

// ─ POST: mark a lesson as read ───────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mark_read') {
    verifyCsrf();
    $markId = (int)($_POST['lesson_id'] ?? 0);

    $belongs = false;
    foreach ($lessons as $lesson) {
        if ((int)$lesson['id'] === $markId) { $belongs = true; break; }
    }

    if (!$belongs) {
        flash('error', 'That lesson does not belong to this course.');
    } elseif (!$isLearner && !$isReviewer) {
        flash('error', 'You cannot update this lesson.');
    } else {
        try {
            db()->prepare('INSERT INTO course_lesson_progress (course_id, lesson_id, user_id, opened_at, completed_at)
                           VALUES (?,?,?,NOW(),NOW())
                           ON DUPLICATE KEY UPDATE completed_at = NOW()')
                ->execute([$courseId, $markId, $uid]);
            logActivity('lesson_completed', 'Lesson #' . $markId . ' read in course: ' . $course['title'], $uid);
            flash('success', 'Lesson marked as read.');
        } catch (Throwable $e) {
            flash('error', 'We could not save your progress. Please try again.');
        }
    }
    redirect(APP_URL . '/modules/courses/learn.php?course_id=' . $courseId . '&lesson=' . $markId);
}

// Opening a lesson counts as real activity for the progress colours
if ($activeLessonId > 0) {
    try {
        db()->prepare('INSERT INTO course_lesson_progress (course_id, lesson_id, user_id, opened_at)
                       VALUES (?,?,?,NOW())
                       ON DUPLICATE KEY UPDATE opened_at = NOW()')
            ->execute([$courseId, $activeLessonId, $uid]);
    } catch (Throwable $e) {}
}

// ─ Progress figures ──────────────────────────────────────
$totalLessons = count($lessons);
$readLessons  = count($completedLessons);
$progressPct  = $totalLessons > 0 ? (int)round($readLessons / $totalLessons * 100) : 0;

// ─ Comments for the active lesson ────────────────────────
$commentsByParent = [];
$commentCount     = 0;
if ($activeLessonId > 0) {
    try {
        $stmt = db()->prepare(
            'SELECT cc.*, u.first_name, u.last_name, u.avatar, r.slug AS author_role
             FROM course_comments cc
             JOIN users u ON u.id = cc.user_id
             LEFT JOIN roles r ON r.id = u.role_id
             WHERE cc.course_id = ? AND cc.lesson_id = ?
             ORDER BY cc.created_at ASC'
        );
        $stmt->execute([$courseId, $activeLessonId]);
        foreach ($stmt->fetchAll() as $c) {
            $commentsByParent[(int)($c['parent_id'] ?? 0)][] = $c;
            $commentCount++;
        }
    } catch (Throwable $e) {}
}

//  Safe video embedding (YouTube / Vimeo only)
if (!function_exists('learnVideoEmbedUrl')) {
    function learnVideoEmbedUrl(string $url): string {
        $url = trim($url);
        if ($url === '') return '';
        if (preg_match('~youtu\.be/([A-Za-z0-9_\-]{6,})~', $url, $m)) {
            return 'https://www.youtube.com/embed/' . $m[1];
        }
        if (preg_match('~youtube\.com/(?:watch\?v=|embed/|shorts/)([A-Za-z0-9_\-]{6,})~', $url, $m)) {
            return 'https://www.youtube.com/embed/' . $m[1];
        }
        if (preg_match('~vimeo\.com/(?:video/)?(\d+)~', $url, $m)) {
            return 'https://player.vimeo.com/video/' . $m[1];
        }
        return '';
    }
}

$pageTitle = e($course['title']) . ' — Learning';
// YMDEP: enable browser content protection for the lesson body.
// Learners can still read, scroll, watch videos, type in the comment box and
// mark lessons as read — only copy/save/print of the protected region is
// discouraged. See includes/protection.php for the honest limits.
$ymdepProtectPage = true;
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/protection.php';
?>

<div class="page-header">
  <div class="container">
    <nav aria-label="breadcrumb">
      <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= APP_URL ?>/">Home</a></li>
        <li class="breadcrumb-item"><a href="<?= APP_URL ?>/dashboard/">Dashboard</a></li>
        <li class="breadcrumb-item"><a href="<?= APP_URL ?>/modules/courses/view.php?id=<?= $courseId ?>"><?= e($course['title']) ?></a></li>
        <li class="breadcrumb-item active">Learning</li>
      </ol>
    </nav>
    <h1><?= e($course['title']) ?></h1>
    <div class="d-flex flex-wrap gap-2 mt-2 align-items-center">
      <span class="badge <?= pillarBadgeClass($course['pillar']) ?>"><?= pillarLabel($course['pillar']) ?></span>
      <span class="badge bg-light text-dark"><?= e((string)$course['department_name']) ?></span>
      <span class="badge bg-light text-dark"><i class="fa fa-book-open me-1"></i><?= $totalLessons ?> lesson<?= $totalLessons === 1 ? '' : 's' ?></span>
      <?php if ($isReviewer): ?>
        <span class="badge bg-info text-dark"><i class="fa fa-eye me-1"></i>Read-only review</span>
      <?php endif; ?>
    </div>
    <div class="mt-3" style="max-width:420px;">
      <div class="d-flex justify-content-between small text-gray">
        <span>Your progress</span>
        <span><?= $readLessons ?> / <?= $totalLessons ?> lessons read (<?= $progressPct ?>%)</span>
      </div>
      <div class="progress mt-1" style="height:8px;">
        <div class="progress-bar" role="progressbar" style="width:<?= $progressPct ?>%;background:#2E8B57;"
             aria-valuenow="<?= $progressPct ?>" aria-valuemin="0" aria-valuemax="100"></div>
      </div>
    </div>
  </div>
</div>

<section class="section">
  <div class="container">
    <?= flashHtml() ?>

    <?php if (!$lessons): ?>
      <div class="alert alert-info">
        <i class="fa fa-circle-info me-1"></i>No lessons have been published for this course yet. Please check back later.
        <div class="mt-2">
          <a class="btn btn-sm btn-outline-secondary" href="<?= APP_URL ?>/modules/courses/view.php?id=<?= $courseId ?>">Back to course</a>
        </div>
      </div>
    <?php else: ?>
      <div class="row g-4">
        <div class="col-lg-8">
          <?php if ($activeLesson): ?>
            <div class="card card-shadow border-0">
              <div class="card-body p-4" data-ymdep-protected="1">
                <div class="d-flex justify-content-between align-items-start gap-3">
                  <h3 class="fw-700 text-navy mb-1"><?= e((string)$activeLesson['title']) ?></h3>
                  <?php if (isset($completedLessons[(int)$activeLesson['id']])): ?>
                    <span class="badge bg-success flex-shrink-0"><i class="fa fa-check me-1"></i>Read</span>
                  <?php endif; ?>
                </div>

                <?php
                $vUrl = trim((string)($activeLesson['video_url'] ?? ''));
                $resolvedVideoUrl = '';
                if ($vUrl !== '') {
                    if (str_starts_with($vUrl, '/uploads/') || str_starts_with($vUrl, 'uploads/')) {
                        $cleanRel = ltrim($vUrl, '/');
                        if (!str_contains($cleanRel, '..')) {
                            $resolvedVideoUrl = APP_URL . '/' . $cleanRel;
                        }
                    } else {
                        $resolvedVideoUrl = safeExternalUrl($vUrl);
                    }
                }
                $embedUrl = $resolvedVideoUrl !== '' ? learnVideoEmbedUrl($resolvedVideoUrl) : null;
                ?>
                <?php if ($embedUrl): ?>
                  <div class="ratio ratio-16x9 my-3">
                    <iframe src="<?= e($embedUrl) ?>" title="<?= e((string)$activeLesson['title']) ?>"
                            allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                            allowfullscreen loading="lazy"></iframe>
                  </div>
                <?php elseif ($resolvedVideoUrl !== '' && preg_match('~\.(mp4|webm|ogg|mov|m4v)(\?.*)?$~i', $resolvedVideoUrl)): ?>
                  <div class="my-3">
                    <video controls playsinline preload="metadata" class="w-100 rounded-3 shadow-sm" style="max-height:480px;background:#000;">
                      <source src="<?= e($resolvedVideoUrl) ?>">
                      Your browser does not support HTML5 video playback.
                    </video>
                  </div>
                <?php elseif ($resolvedVideoUrl !== ''): ?>
                  <p class="mt-3 mb-0">
                    <a class="btn btn-sm btn-outline-secondary" href="<?= e($resolvedVideoUrl) ?>"
                       target="_blank" rel="noopener"><i class="fa fa-play me-1"></i>Open video in a new tab</a>
                  </p>
                <?php endif; ?>

                <?php if (trim((string)($activeLesson['content'] ?? '')) !== ''): ?>
                  <div class="mt-3"><?= renderRichHtml((string)$activeLesson['content']) ?></div>
                <?php else: ?>
                  <p class="text-gray mt-3">This lesson has no written notes yet. Use the learning materials and the AI assistant below.</p>
                <?php endif; ?>

                <hr class="my-4">
                <?php
                $prevLessonId = null;
                $nextLessonId = null;
                foreach ($lessons as $idx => $lsRow) {
                    if ((int)$lsRow['id'] === (int)$activeLesson['id']) {
                        if ($idx > 0) $prevLessonId = (int)$lessons[$idx - 1]['id'];
                        if ($idx + 1 < count($lessons)) $nextLessonId = (int)$lessons[$idx + 1]['id'];
                        break;
                    }
                }
                $learnPostTestId = 0;
                $learnAllDone = $totalLessons > 0 && $readLessons >= $totalLessons;
                if ($isLearner && $learnAllDone) {
                    try {
                        $pts = db()->prepare('SELECT id FROM tests WHERE course_id = ? AND test_type = "post_test" AND is_active = 1 LIMIT 1');
                        $pts->execute([$courseId]);
                        $learnPostTestId = (int)$pts->fetchColumn();
                    } catch (Throwable $e) {}
                }
                ?>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                  <div>
                    <?php if ($isLearner): ?>
                      <?php if (isset($completedLessons[(int)$activeLesson['id']])): ?>
                        <span class="text-success small"><i class="fa fa-circle-check me-1"></i>Topic marked as completed.</span>
                      <?php else: ?>
                        <form method="post" action="<?= APP_URL ?>/modules/courses/learn.php?course_id=<?= $courseId ?>&amp;lesson=<?= (int)$activeLesson['id'] ?>" class="d-inline">
                          <?= csrfField() ?>
                          <input type="hidden" name="action" value="mark_read">
                          <input type="hidden" name="lesson_id" value="<?= (int)$activeLesson['id'] ?>">
                          <button class="btn btn-navy" type="submit"><i class="fa fa-check me-1"></i>Mark Topic as Completed</button>
                        </form>
                      <?php endif; ?>
                    <?php else: ?>
                      <span class="text-gray small">
                        <i class="fa fa-lock me-1"></i>Read-only review mode — learners mark their own lessons as completed.
                      </span>
                    <?php endif; ?>
                  </div>
                  <div class="d-flex flex-wrap gap-2">
                    <?php if ($prevLessonId): ?>
                      <a class="btn btn-sm btn-outline-secondary" href="<?= APP_URL ?>/modules/courses/learn.php?course_id=<?= $courseId ?>&amp;lesson=<?= $prevLessonId ?>"><i class="fa fa-arrow-left me-1"></i>Previous</a>
                    <?php endif; ?>
                    <?php if ($nextLessonId): ?>
                      <a class="btn btn-sm btn-outline-navy" href="<?= APP_URL ?>/modules/courses/learn.php?course_id=<?= $courseId ?>&amp;lesson=<?= $nextLessonId ?>">Next Topic<i class="fa fa-arrow-right ms-1"></i></a>
                    <?php elseif ($learnAllDone && $learnPostTestId > 0): ?>
                      <a class="btn btn-sm btn-gold fw-600" href="<?= APP_URL ?>/modules/courses/take_test.php?test_id=<?= $learnPostTestId ?>"><i class="fa fa-clipboard-check me-1"></i>All Topics Done &mdash; Take Post-Test</a>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
            </div>
          <?php endif; ?>
          <!-- LEARNING MATERIALS (read-only) -->
          <div class="card card-shadow border-0 mt-4">
            <div class="card-body p-4" data-ymdep-protected="1">
              <h5 class="fw-700 text-navy mb-3"><i class="fa fa-folder-open me-2"></i>Learning materials</h5>
              <?php if (!$materials): ?>
                <p class="text-gray mb-0">No learning materials have been uploaded for this course yet.</p>
              <?php else: ?>
                <div class="list-group list-group-flush">
                  <?php foreach ($materials as $m):
                      [$mLabel, $mIcon, $mColor] = materialTypeMeta((string)$m['resource_type']);
                      $mIsLink = ($m['resource_type'] === 'link' && !empty($m['external_url']));
                      $mUrl = $mIsLink
                          ? safeExternalUrl((string)$m['external_url'])
                          : APP_URL . '/api/resource.php?action=download&id=' . (int)$m['id'];
                  ?>
                    <div class="list-group-item px-0 d-flex align-items-start gap-3">
                      <i class="fa <?= $mIcon ?> mt-1" style="color:<?= $mColor ?>;font-size:1.3rem;" aria-hidden="true"></i>
                      <div class="flex-grow-1">
                        <div class="fw-600"><?= e((string)$m['title']) ?></div>
                        <div class="small text-gray">
                          <?= e($mLabel) ?>
                          <?php if (!empty($m['file_size'])): ?><span class="mx-1">&bull;</span><?= formatFileSize((int)$m['file_size']) ?><?php endif; ?>
                          <?php if (!empty($m['module_id'])): ?><span class="mx-1">&bull;</span>Module material<?php endif; ?>
                        </div>
                      </div>
                      <a class="btn btn-sm btn-outline-secondary flex-shrink-0" href="<?= e($mUrl) ?>" target="_blank" rel="noopener">
                        <i class="fa fa-arrow-up-right-from-square me-1"></i><?= $mIsLink ? 'Open' : 'Download' ?>
                      </a>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </div>
          </div>

          <!-- QUESTIONS & MENTOR FEEDBACK -->
          <div class="card card-shadow border-0 mt-4" id="comments">
            <div class="card-body p-4">
              <h5 class="fw-700 text-navy mb-1"><i class="fa fa-comments me-2"></i>Questions &amp; mentor feedback</h5>
              <p class="small text-gray mb-3">
                <?= $isReviewer
                    ? 'Leave feedback for the learners studying this lesson, or reply to their questions.'
                    : 'Ask a question about this lesson. Your mentor or facilitator replies here.' ?>
              </p>

              <form method="post" action="<?= APP_URL ?>/modules/courses/comment_action.php" class="mb-4">
                <?= csrfField() ?>
                <input type="hidden" name="course_id" value="<?= $courseId ?>">
                <input type="hidden" name="lesson_id" value="<?= $activeLessonId ?>">
                <textarea class="form-control" name="body" rows="2" maxlength="2000" required
                          aria-label="Your comment"
                          placeholder="<?= $isReviewer ? 'Write feedback for the learners...' : 'Type your question about this lesson...' ?>"></textarea>
                <button class="btn btn-navy btn-sm mt-2" type="submit"><i class="fa fa-paper-plane me-1"></i>Post comment</button>
              </form>

              <?php $threads = $commentsByParent[0] ?? []; ?>
              <?php if (!$threads): ?>
                <p class="text-gray mb-0">No comments on this lesson yet.</p>
              <?php else: ?>
                <?php foreach ($threads as $c):
                    $cRole    = (string)($c['author_role'] ?? '');
                    $cIsStaff = in_array($cRole, ['mentor','facilitator','super_admin','director','dept_manager'], true);
                    $cName    = trim((string)$c['first_name'] . ' ' . (string)$c['last_name']);
                ?>
                  <div class="border rounded-3 p-3 mb-3<?= $cIsStaff ? ' bg-light' : '' ?>">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                      <div class="small fw-600">
                        <?= e($cName) ?>
                        <span class="badge <?= $cIsStaff ? 'bg-info text-dark' : 'bg-secondary' ?> ms-1 text-capitalize"><?= e($cRole !== '' ? $cRole : 'member') ?></span>
                      </div>
                      <div class="small text-muted text-nowrap"><?= timeAgo((string)$c['created_at']) ?></div>
                    </div>
                    <div class="mt-2"><?= nl2br(e((string)$c['body'])) ?></div>

                    <?php foreach (($commentsByParent[(int)$c['id']] ?? []) as $r):
                        $rRole    = (string)($r['author_role'] ?? '');
                        $rIsStaff = in_array($rRole, ['mentor','facilitator','super_admin','director','dept_manager'], true);
                        $rName    = trim((string)$r['first_name'] . ' ' . (string)$r['last_name']);
                    ?>
                      <div class="mt-3 ps-3 border-start">
                        <div class="d-flex justify-content-between align-items-start gap-2">
                          <div class="small fw-600">
                            <?= e($rName) ?>
                            <span class="badge <?= $rIsStaff ? 'bg-info text-dark' : 'bg-secondary' ?> ms-1 text-capitalize"><?= e($rRole !== '' ? $rRole : 'member') ?></span>
                          </div>
                          <div class="small text-muted text-nowrap"><?= timeAgo((string)$r['created_at']) ?></div>
                        </div>
                        <div class="small mt-1"><?= nl2br(e((string)$r['body'])) ?></div>
                      </div>
                    <?php endforeach; ?>

                    <details class="mt-2">
                      <summary class="small text-navy" style="cursor:pointer;">Reply</summary>
                      <form method="post" action="<?= APP_URL ?>/modules/courses/comment_action.php" class="mt-2">
                        <?= csrfField() ?>
                        <input type="hidden" name="course_id" value="<?= $courseId ?>">
                        <input type="hidden" name="lesson_id" value="<?= $activeLessonId ?>">
                        <input type="hidden" name="parent_id" value="<?= (int)$c['id'] ?>">
                        <textarea class="form-control form-control-sm" name="body" rows="2" maxlength="2000" required
                                  aria-label="Your reply" placeholder="Write your reply..."></textarea>
                        <button class="btn btn-outline-navy btn-sm mt-2" type="submit"><i class="fa fa-reply me-1"></i>Send reply</button>
                      </form>
                    </details>
                  </div>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <!-- MODULE / LESSON NAVIGATION -->
        <div class="col-lg-4">
          <div class="card card-shadow border-0">
            <div class="card-header bg-white fw-600 text-navy border-0 pt-3">
              <i class="fa fa-list-ul me-2"></i>Course content
            </div>
            <div class="card-body pt-0">
              <?php
              $moduleIds = [];
              foreach ($modules as $mod) { $moduleIds[] = (int)$mod['id']; }
              $orphanLessons = [];
              foreach ($lessons as $l) {
                  if (!in_array((int)$l['module_id'], $moduleIds, true)) { $orphanLessons[] = $l; }
              }
              ?>

              <?php if (!$modules && !$orphanLessons): ?>
                <p class="text-gray small mb-0 py-2">The facilitator has not published content yet.</p>
              <?php endif; ?>

              <?php foreach ($modules as $mod):
                  $modLessons = $lessonsByModule[(int)$mod['id']] ?? [];
              ?>
                <div class="py-3 border-bottom">
                  <div class="fw-600 text-navy small text-uppercase" style="letter-spacing:.04em;">
                    <?= e((string)$mod['title']) ?>
                  </div>
                  <?php if (!empty($mod['summary'])): ?>
                    <div class="small text-gray mt-1"><?= e(mb_strimwidth((string)$mod['summary'], 0, 110, '…')) ?></div>
                  <?php endif; ?>
                  <?php if (!$modLessons): ?>
                    <div class="small text-muted mt-2">No lessons in this module yet.</div>
                  <?php else: ?>
                    <div class="list-group list-group-flush mt-2">
                      <?php foreach ($modLessons as $l):
                          $lActive = ((int)$l['id'] === $activeLessonId);
                          $lDone   = isset($completedLessons[(int)$l['id']]);
                          $lIcon   = $lDone ? 'fa-circle-check text-success' : ($lActive ? 'fa-circle-play text-navy' : 'fa-circle text-muted');
                      ?>
                        <a class="list-group-item list-group-item-action px-0 py-2 border-0 d-flex align-items-center gap-2<?= $lActive ? ' fw-600 text-navy' : '' ?>"
                           href="<?= APP_URL ?>/modules/courses/learn.php?course_id=<?= $courseId ?>&amp;lesson=<?= (int)$l['id'] ?>">
                          <i class="fa <?= $lIcon ?>" aria-hidden="true"></i>
                          <span class="small flex-grow-1"><?= e((string)$l['title']) ?></span>
                        </a>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>

              <?php if ($orphanLessons): ?>
                <div class="py-3 border-bottom">
                  <div class="fw-600 text-navy small text-uppercase" style="letter-spacing:.04em;">Lessons</div>
                  <div class="list-group list-group-flush mt-2">
                    <?php foreach ($orphanLessons as $l):
                        $lActive = ((int)$l['id'] === $activeLessonId);
                        $lDone   = isset($completedLessons[(int)$l['id']]);
                        $lIcon   = $lDone ? 'fa-circle-check text-success' : ($lActive ? 'fa-circle-play text-navy' : 'fa-circle text-muted');
                    ?>
                      <a class="list-group-item list-group-item-action px-0 py-2 border-0 d-flex align-items-center gap-2<?= $lActive ? ' fw-600 text-navy' : '' ?>"
                         href="<?= APP_URL ?>/modules/courses/learn.php?course_id=<?= $courseId ?>&amp;lesson=<?= (int)$l['id'] ?>">
                        <i class="fa <?= $lIcon ?>" aria-hidden="true"></i>
                        <span class="small flex-grow-1"><?= e((string)$l['title']) ?></span>
                      </a>
                    <?php endforeach; ?>
                  </div>
                </div>
              <?php endif; ?>

              <?php if ($materials): ?>
                <div class="pt-3 small text-gray">
                  <i class="fa fa-folder-open me-1"></i><?= count($materials) ?> learning material<?= count($materials) === 1 ? '' : 's' ?>
                </div>
              <?php endif; ?>

              <a href="<?= APP_URL ?>/modules/courses/view.php?id=<?= $courseId ?>"
                 class="btn btn-outline-secondary btn-sm w-100 mt-3">
                <i class="fa fa-arrow-left me-1"></i>Back to course page
              </a>
            </div>
          </div>
        </div>
      </div>
    <?php endif; ?>
  </div>
</section>

<!-- YMDEP Learning AI — course-aware study assistant (separate from the website assistant) -->
<?php
$aiContextType  = 'course';
$aiContextId    = (string)$courseId;
$aiContextLabel = $course['title'];
$aiTitle        = 'YEI Learning AI';
$aiSubtitle     = 'Study assistant for this course';
$aiWelcome      = "Hi! I'm the YEI Learning AI 👋\n\n"
    . "I can explain this course's concepts in simple words, give you examples and help you understand why an answer is correct. "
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
