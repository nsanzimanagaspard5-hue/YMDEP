<?php
/**
 * dashboard/mentor/comments.php - Course feedback queue for mentors
 *
 * Lists the questions learners left on the courses this mentor follows so the
 * mentor can answer them and mark them read. Learners see the answers on
 * modules/courses/learn.php.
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
$dashTitle = 'Course Feedback';
$deptId    = facilitatorDepartmentId($u);

// ─ Courses this mentor follows ───────────────────────────
$courses = [];
try {
    if ($deptId > 0) {
        $stmt = db()->prepare('SELECT c.id, c.title FROM courses c WHERE c.department_id = ? ORDER BY c.title');
        $stmt->execute([$deptId]);
    } else {
        $stmt = db()->query('SELECT c.id, c.title FROM courses c WHERE c.is_published = 1 ORDER BY c.title');
    }
    $courses = $stmt->fetchAll();
} catch (Throwable $e) {
    $courses = [];
}

$courseIds = [];
$courseTitles = [];
foreach ($courses as $c) {
    $courseIds[]                = (int)$c['id'];
    $courseTitles[(int)$c['id']] = (string)$c['title'];
}

$filterCourseId = (int)($_GET['course_id'] ?? 0);
if ($filterCourseId > 0 && !in_array($filterCourseId, $courseIds, true)) {
    denyAccess('That course is not part of your mentoring field.');
}
if (!$courseIds) {
    include __DIR__ . '/../../includes/dash_header.php';
    ?>
    <div class="alert alert-info">
      <i class="fa fa-circle-info me-1"></i>No courses are linked to your mentoring field yet, so there is nothing to review.
    </div>
    <?php
    include __DIR__ . '/../../includes/dash_footer.php';
    exit;
}

$ph = implode(',', array_fill(0, count($courseIds), '?'));

// ── POST: mark a comment as read ──────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mark_read') {
    verifyCsrf();
    $commentId = (int)($_POST['comment_id'] ?? 0);
    $done      = false;
    if ($commentId > 0) {
        try {
            $stmt = db()->prepare("UPDATE course_comments SET is_read = 1
                                   WHERE id = ? AND course_id IN ($ph)");
            $stmt->execute(array_merge([$commentId], $courseIds));
            $done = ($stmt->rowCount() > 0);
        } catch (Throwable $e) {
            $done = false;
        }
    }
    flash($done ? 'success' : 'error', $done ? 'Comment marked as read.' : 'That comment could not be updated.');
    $back = APP_URL . '/dashboard/mentor/comments.php' . ($filterCourseId > 0 ? '?course_id=' . $filterCourseId : '');
    redirect($back);
}

// ── Unread learner questions per course ───────────────────
$unreadPerCourse = [];
try {
    $stmt = db()->prepare("SELECT cc.course_id, COUNT(*) AS total
                           FROM course_comments cc
                           JOIN users cu ON cu.id = cc.user_id
                           LEFT JOIN roles cr ON cr.id = cu.role_id
                           WHERE cc.course_id IN ($ph) AND cc.parent_id IS NULL AND cc.is_read = 0
                             AND cr.slug IN ('participant','volunteer')
                           GROUP BY cc.course_id");
    $stmt->execute($courseIds);
    foreach ($stmt->fetchAll() as $r) { $unreadPerCourse[(int)$r['course_id']] = (int)$r['total']; }
} catch (Throwable $e) {}

$totalUnread = 0;
foreach ($unreadPerCourse as $n) { $totalUnread += (int)$n; }

// ── Comments to review (newest unanswered first) ──────────
$threads         = [];
$repliesByParent  = [];

try {
    $sql    = "SELECT cc.*, c.title AS course_title, l.title AS lesson_title,
                      cu.first_name, cu.last_name, cr.slug AS author_role
               FROM course_comments cc
               JOIN courses c ON c.id = cc.course_id
               LEFT JOIN course_lessons l ON l.id = cc.lesson_id
               JOIN users cu ON cu.id = cc.user_id
               LEFT JOIN roles cr ON cr.id = cu.role_id
               WHERE cc.course_id IN ($ph)";
    $params = $courseIds;
    if ($filterCourseId > 0) {
        $sql .= ' AND cc.course_id = ?';
        $params[] = $filterCourseId;
    }
    $sql .= ' ORDER BY cc.created_at DESC LIMIT 300';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    foreach ($stmt->fetchAll() as $row) {
        $parent = (int)($row['parent_id'] ?? 0);
        if ($parent === 0) {
            $threads[] = $row;
        } else {
            $repliesByParent[$parent][] = $row;
        }
    }
} catch (Throwable $e) {
    $threads = [];
}

$pageTitle = $dashTitle;
include __DIR__ . '/../../includes/dash_header.php';
?>

<div class="card card-shadow border-0 mb-4">
  <div class="card-body">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div>
        <h6 class="fw-700 text-navy mb-1"><i class="fa fa-comments me-2"></i>Course feedback queue</h6>
        <p class="text-gray small mb-0">
          <?= $totalUnread ?> learner question<?= $totalUnread === 1 ? '' : 's' ?> still waiting for an answer.
          Your answers appear immediately on the lesson page for the learners.
        </p>
      </div>
      <a href="<?= APP_URL ?>/dashboard/mentor/index.php" class="btn btn-outline-secondary btn-sm">
        <i class="fa fa-gauge-high me-1"></i>Back to dashboard
      </a>
    </div>
    <div class="d-flex flex-wrap gap-2 mt-3">
      <a href="<?= APP_URL ?>/dashboard/mentor/comments.php"
         class="btn btn-sm <?= $filterCourseId === 0 ? 'btn-navy' : 'btn-outline-secondary' ?>">All courses</a>
      <?php foreach ($courses as $c): $ccid = (int)$c['id']; ?>
        <a href="<?= APP_URL ?>/dashboard/mentor/comments.php?course_id=<?= $ccid ?>"
           class="btn btn-sm <?= $filterCourseId === $ccid ? 'btn-navy' : 'btn-outline-secondary' ?>">
          <?= e((string)$c['title']) ?>
          <?php if (!empty($unreadPerCourse[$ccid])): ?><span class="badge bg-danger ms-1"><?= (int)$unreadPerCourse[$ccid] ?></span><?php endif; ?>
        </a>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<?php if (!$threads): ?>
  <div class="alert alert-success"><i class="fa fa-circle-check me-1"></i>No comments to review yet.</div>
<?php else: ?>
  <?php foreach ($threads as $t):
      $tRole        = (string)($t['author_role'] ?? '');
      $tFromLearner = in_array($tRole, ['participant', 'volunteer'], true);
      $tUnread      = ((int)$t['is_read'] === 0 && $tFromLearner);
      $tName        = trim((string)$t['first_name'] . ' ' . (string)$t['last_name']);
      $tLessonUrl   = APP_URL . '/modules/courses/learn.php?course_id=' . (int)$t['course_id']
                    . ((int)$t['lesson_id'] > 0 ? '&lesson=' . (int)$t['lesson_id'] : '') . '#comments';
  ?>
    <div class="card card-shadow border-0 mb-3">
      <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between gap-2">
          <div class="small">
            <span class="fw-600"><?= e($tName) ?></span>
            <span class="badge bg-secondary ms-1 text-capitalize"><?= e($tRole !== '' ? $tRole : 'member') ?></span>
            <span class="text-gray">on</span>
            <span class="fw-600 text-navy"><?= e((string)$t['course_title']) ?></span>
            <?php if (!empty($t['lesson_title'])): ?>
              <span class="text-gray">&bull; <?= e((string)$t['lesson_title']) ?></span>
            <?php endif; ?>
          </div>
          <div class="d-flex align-items-center gap-2">
            <?php if ($tUnread): ?><span class="badge bg-danger">Unread</span><?php endif; ?>
            <span class="small text-muted text-nowrap"><?= timeAgo((string)$t['created_at']) ?></span>
          </div>
        </div>
        <div class="mt-2"><?= nl2br(e((string)$t['body'])) ?></div>

        <?php foreach (($repliesByParent[(int)$t['id']] ?? []) as $r):
            $rRole = (string)($r['author_role'] ?? '');
            $rName = trim((string)$r['first_name'] . ' ' . (string)$r['last_name']);
        ?>
          <div class="mt-3 ps-3 border-start">
            <div class="small fw-600">
              <?= e($rName) ?>
              <span class="badge bg-info text-dark ms-1 text-capitalize"><?= e($rRole !== '' ? $rRole : 'member') ?></span>
              <span class="text-muted fw-normal ms-1"><?= timeAgo((string)$r['created_at']) ?></span>
            </div>
            <div class="small mt-1"><?= nl2br(e((string)$r['body'])) ?></div>
          </div>
        <?php endforeach; ?>

        <div class="d-flex flex-wrap gap-2 mt-3">
          <?php if ($tUnread): ?>
            <form method="post" class="d-inline">
              <?= csrfField() ?>
              <input type="hidden" name="action" value="mark_read">
              <input type="hidden" name="comment_id" value="<?= (int)$t['id'] ?>">
              <button class="btn btn-sm btn-outline-secondary" type="submit"><i class="fa fa-check me-1"></i>Mark as read</button>
            </form>
          <?php endif; ?>
          <a class="btn btn-sm btn-outline-navy" href="<?= e($tLessonUrl) ?>">
            <i class="fa fa-book-open me-1"></i>Open lesson
          </a>
        </div>

        <form method="post" action="<?= APP_URL ?>/modules/courses/comment_action.php" class="mt-3">
          <?= csrfField() ?>
          <input type="hidden" name="course_id" value="<?= (int)$t['course_id'] ?>">
          <input type="hidden" name="lesson_id" value="<?= (int)$t['lesson_id'] ?>">
          <input type="hidden" name="parent_id" value="<?= (int)$t['id'] ?>">
          <input type="hidden" name="return_to" value="mentor">
          <textarea class="form-control form-control-sm" name="body" rows="2" maxlength="2000" required
                    aria-label="Your answer" placeholder="Write your answer or feedback..."></textarea>
          <button class="btn btn-navy btn-sm mt-2" type="submit"><i class="fa fa-reply me-1"></i>Send reply</button>
        </form>
      </div>
    </div>
  <?php endforeach; ?>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>