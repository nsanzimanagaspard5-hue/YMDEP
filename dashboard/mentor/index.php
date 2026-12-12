<?php
/**
 * dashboard/mentor/index.php - Mentor dashboard
 *
 * A mentor follows the learners of the courses in the department they
 * registered to mentor: they read the course content (read-only) and answer
 * the questions the learners leave on the lessons.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();

$u = currentUser();
if (($u['role_slug'] ?? '') !== 'mentor') {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$uid       = (int)$u['id'];
$dashTitle = 'Mentor Dashboard';
$deptId    = facilitatorDepartmentId($u);

// ── Courses this mentor follows ───────────────────────────
// A mentor normally follows the department/field chosen at registration.
// Accounts created before that field existed fall back to every published
// course so the dashboard is never empty.
$courses = [];
try {
    if ($deptId > 0) {
        $stmt = db()->prepare(
            'SELECT c.*, d.name AS department_name, uf.first_name AS fac_first, uf.last_name AS fac_last
             FROM courses c
             JOIN departments d ON d.id = c.department_id
             JOIN users uf ON uf.id = c.facilitator_id
             WHERE c.department_id = ?
             ORDER BY c.is_published DESC, c.updated_at DESC'
        );
        $stmt->execute([$deptId]);
    } else {
        $stmt = db()->query(
            'SELECT c.*, d.name AS department_name, uf.first_name AS fac_first, uf.last_name AS fac_last
             FROM courses c
             JOIN departments d ON d.id = c.department_id
             JOIN users uf ON uf.id = c.facilitator_id
             WHERE c.is_published = 1
             ORDER BY c.updated_at DESC'
        );
    }
    $courses = $stmt->fetchAll();
} catch (Throwable $e) {
    $courses = [];
}

$courseIds = [];
foreach ($courses as $c) { $courseIds[] = (int)$c['id']; }

// ── Per-course totals ─────────────────────────────────────
$enrollCounts  = [];
$lessonCounts  = [];
$questionCount = [];
$openQuestions = [];

if ($courseIds) {
    $ph = implode(',', array_fill(0, count($courseIds), '?'));

    try {
        $stmt = db()->prepare("SELECT course_id, COUNT(*) AS total FROM course_enrollments
                               WHERE course_id IN ($ph) AND status = 'active' GROUP BY course_id");
        $stmt->execute($courseIds);
        foreach ($stmt->fetchAll() as $r) { $enrollCounts[(int)$r['course_id']] = (int)$r['total']; }
    } catch (Throwable $e) {}

    try {
        $stmt = db()->prepare("SELECT course_id, COUNT(*) AS total FROM course_lessons
                               WHERE course_id IN ($ph) GROUP BY course_id");
        $stmt->execute($courseIds);
        foreach ($stmt->fetchAll() as $r) { $lessonCounts[(int)$r['course_id']] = (int)$r['total']; }
    } catch (Throwable $e) {}

    try {
        $stmt = db()->prepare("SELECT cc.course_id, COUNT(*) AS total
                               FROM course_comments cc
                               JOIN users cu ON cu.id = cc.user_id
                               LEFT JOIN roles cr ON cr.id = cu.role_id
                               WHERE cc.course_id IN ($ph) AND cc.parent_id IS NULL AND cc.is_read = 0
                                 AND cr.slug IN ('participant','volunteer')
                               GROUP BY cc.course_id");
        $stmt->execute($courseIds);
        foreach ($stmt->fetchAll() as $r) { $questionCount[(int)$r['course_id']] = (int)$r['total']; }
    } catch (Throwable $e) {}

    // Learner questions that no one has answered yet
    try {
        $stmt = db()->prepare(
            "SELECT cc.id, cc.body, cc.created_at, cc.course_id, cc.lesson_id,
                    c.title AS course_title, l.title AS lesson_title,
                    cu.first_name, cu.last_name
             FROM course_comments cc
             JOIN courses c ON c.id = cc.course_id
             LEFT JOIN course_lessons l ON l.id = cc.lesson_id
             JOIN users cu ON cu.id = cc.user_id
             LEFT JOIN roles cr ON cr.id = cu.role_id
             WHERE cc.course_id IN ($ph) AND cc.parent_id IS NULL
               AND cr.slug IN ('participant','volunteer')
               AND NOT EXISTS (SELECT 1 FROM course_comments rp WHERE rp.parent_id = cc.id)
             ORDER BY cc.created_at DESC
             LIMIT 8"
        );
        $stmt->execute($courseIds);
        $openQuestions = $stmt->fetchAll();
    } catch (Throwable $e) {}
}

$totalOpenQuestions = 0;
foreach ($questionCount as $n) { $totalOpenQuestions += (int)$n; }

include __DIR__ . '/../../includes/dash_header.php';

$deptName = '';
if ($deptId > 0) {
    try {
        $stmt = db()->prepare('SELECT name FROM departments WHERE id = ? LIMIT 1');
        $stmt->execute([$deptId]);
        $deptName = (string)$stmt->fetchColumn();
    } catch (Throwable $e) {}
}
if ($deptName === '') $deptName = 'All published courses';
?>

<div class="card card-shadow border-0 mb-4">
  <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
    <div>
      <h6 class="fw-700 text-navy mb-1"><i class="fa fa-hands-holding-child me-2"></i>Welcome, <?= e($u['first_name']) ?></h6>
      <p class="text-gray mb-0 small">
        Mentoring field: <strong><?= e($deptName) ?></strong>
        <?php if (!empty($u['academic_level'])): ?>
          <span class="mx-1">&bull;</span>Academic level: <strong><?= e((string)$u['academic_level']) ?></strong>
        <?php endif; ?>
        <br>You review the course content read-only and answer the questions learners leave on each lesson.
      </p>
    </div>
    <div class="d-flex gap-2">
      <a href="<?= APP_URL ?>/dashboard/mentor/comments.php" class="btn btn-navy btn-sm">
        <i class="fa fa-comments me-1"></i>Course Feedback
        <?php if ($totalOpenQuestions > 0): ?><span class="badge bg-danger ms-1"><?= $totalOpenQuestions ?></span><?php endif; ?>
      </a>
      <a href="<?= APP_URL ?>/dashboard/profile.php" class="btn btn-outline-secondary btn-sm"><i class="fa fa-user me-1"></i>My Profile</a>
    </div>
  </div>
</div>

<div class="row g-3 mb-4">
  <div class="col-6 col-lg-3">
    <div class="card card-shadow border-0 h-100">
      <div class="card-body">
        <div class="small text-gray">Courses followed</div>
        <div class="fs-3 fw-700 text-navy"><?= count($courses) ?></div>
      </div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card card-shadow border-0 h-100">
      <div class="card-body">
        <div class="small text-gray">Active learners</div>
        <div class="fs-3 fw-700" style="color:#2E8B57;"><?= array_sum($enrollCounts) ?></div>
      </div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card card-shadow border-0 h-100">
      <div class="card-body">
        <div class="small text-gray">Lessons to review</div>
        <div class="fs-3 fw-700" style="color:#2E75B6;"><?= array_sum($lessonCounts) ?></div>
      </div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card card-shadow border-0 h-100">
      <div class="card-body">
        <div class="small text-gray">Open questions</div>
        <div class="fs-3 fw-700" style="color:#C0392B;"><?= $totalOpenQuestions ?></div>
      </div>
    </div>
  </div>
</div>

<div class="card card-shadow border-0 mb-4">
  <div class="card-header bg-white fw-600 text-navy border-0 pt-3">
    <i class="fa fa-graduation-cap me-2"></i>Courses you follow
  </div>
  <div class="card-body pt-0">
    <?php if (!$courses): ?>
      <p class="text-gray mb-0 py-3">
        No courses are linked to your mentoring field yet. An administrator can assign your field, or it is set at registration.
      </p>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table align-middle mb-0">
          <thead>
            <tr class="small text-gray">
              <th>Course</th>
              <th>Facilitator</th>
              <th class="text-center">Lessons</th>
              <th class="text-center">Learners</th>
              <th class="text-center">Open questions</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($courses as $c):
                $cid = (int)$c['id'];
            ?>
              <tr>
                <td>
                  <div class="fw-600 text-navy"><?= e((string)$c['title']) ?></div>
                  <div class="small text-gray">
                    <span class="badge <?= pillarBadgeClass($c['pillar']) ?>"><?= pillarLabel($c['pillar']) ?></span>
                    <span class="ms-1"><?= e((string)$c['department_name']) ?></span>
                    <?php if (!$c['is_published']): ?>
                      <span class="badge bg-warning text-dark ms-1">Draft</span>
                    <?php endif; ?>
                  </div>
                </td>
                <td class="small"><?= e(trim((string)$c['fac_first'] . ' ' . (string)$c['fac_last'])) ?></td>
                <td class="small text-center"><?= (int)($lessonCounts[$cid] ?? 0) ?></td>
                <td class="small text-center"><?= (int)($enrollCounts[$cid] ?? 0) ?></td>
                <td class="small text-center">
                  <?php $open = (int)($questionCount[$cid] ?? 0); ?>
                  <?php if ($open > 0): ?>
                    <span class="badge bg-danger"><?= $open ?></span>
                  <?php else: ?>
                    <span class="text-muted">0</span>
                  <?php endif; ?>
                </td>
                <td class="text-end text-nowrap">
                  <a href="<?= APP_URL ?>/modules/courses/learn.php?course_id=<?= $cid ?>"
                     class="btn btn-sm btn-outline-secondary" title="Open the course content (read-only)">
                    <i class="fa fa-book-open me-1"></i>Read
                  </a>
                  <a href="<?= APP_URL ?>/dashboard/mentor/comments.php?course_id=<?= $cid ?>"
                     class="btn btn-sm btn-outline-navy" title="Review questions and leave feedback">
                    <i class="fa fa-comments me-1"></i>Feedback
                  </a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<div class="card card-shadow border-0">
  <div class="card-header bg-white fw-600 text-navy border-0 pt-3">
    <i class="fa fa-circle-question me-2"></i>Learner questions waiting for an answer
  </div>
  <div class="card-body pt-0">
    <?php if (!$openQuestions): ?>
      <p class="text-gray mb-0 py-3">
        <i class="fa fa-circle-check me-1 text-success"></i>No unanswered questions right now.
      </p>
    <?php else: ?>
      <?php foreach ($openQuestions as $q): ?>
        <div class="border rounded-3 p-3 mt-3">
          <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap">
            <div class="small">
              <span class="fw-600"><?= e(trim((string)$q['first_name'] . ' ' . (string)$q['last_name'])) ?></span>
              <span class="text-gray">asked in</span>
              <span class="fw-600 text-navy"><?= e((string)$q['course_title']) ?></span>
              <?php if (!empty($q['lesson_title'])): ?>
                <span class="text-gray">&bull; <?= e((string)$q['lesson_title']) ?></span>
              <?php endif; ?>
            </div>
            <div class="small text-muted text-nowrap"><?= timeAgo((string)$q['created_at']) ?></div>
          </div>
          <div class="mt-2"><?= nl2br(e((string)$q['body'])) ?></div>
          <form method="post" action="<?= APP_URL ?>/modules/courses/comment_action.php" class="mt-2">
            <?= csrfField() ?>
            <input type="hidden" name="course_id" value="<?= (int)$q['course_id'] ?>">
            <input type="hidden" name="lesson_id" value="<?= (int)$q['lesson_id'] ?>">
            <input type="hidden" name="parent_id" value="<?= (int)$q['id'] ?>">
            <input type="hidden" name="return_to" value="mentor">
            <textarea class="form-control form-control-sm" name="body" rows="2" maxlength="2000" required
                      aria-label="Your answer" placeholder="Write your answer..."></textarea>
            <div class="d-flex flex-wrap gap-2 mt-2">
              <button class="btn btn-navy btn-sm" type="submit"><i class="fa fa-reply me-1"></i>Send answer</button>
              <a class="btn btn-outline-secondary btn-sm"
                 href="<?= APP_URL ?>/modules/courses/learn.php?course_id=<?= (int)$q['course_id'] ?>&amp;lesson=<?= (int)$q['lesson_id'] ?>#comments">
                Open lesson
              </a>
            </div>
          </form>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>
