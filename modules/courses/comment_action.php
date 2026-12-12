<?php
/**
 * modules/courses/comment_action.php - Post a lesson comment or reply
 *
 * Learners may ask questions on a lesson they are enrolled in; mentors,
 * facilitators and admins may answer them. Every write is CSRF-protected and
 * re-checked server-side (never trusting the posted course/lesson ids).
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(APP_URL . '/dashboard/');
}
verifyCsrf();

$u          = currentUser();
$uid        = (int)$u['id'];
$roleSlug   = (string)($u['role_slug'] ?? '');
$isLearner  = in_array($roleSlug, ['participant', 'volunteer'], true);
$isReviewer = in_array($roleSlug, ['mentor', 'facilitator', 'super_admin', 'director', 'dept_manager'], true);

$courseId = (int)($_POST['course_id'] ?? 0);
$lessonId = (int)($_POST['lesson_id'] ?? 0);
$parentId = (int)($_POST['parent_id'] ?? 0);
$body     = sanitize((string)($_POST['body'] ?? ''));

$backUrl = APP_URL . '/modules/courses/learn.php?course_id=' . $courseId
         . ($lessonId > 0 ? '&lesson=' . $lessonId : '') . '#comments';

if ($courseId <= 0) {
    flash('error', 'Invalid course.');
    redirect(APP_URL . '/dashboard/');
}

$course = getCourseOrNull($courseId);
if (!$course) {
    flash('error', 'Course not found.');
    redirect(APP_URL . '/dashboard/');
}

// ── Permission (server-side) ──────────────────────────────
$allowed = false;
if ($isReviewer) {
    $allowed = isAdmin() || canManageCourse($course, $u) || $roleSlug === 'mentor' || !empty($course['is_published']);
} elseif ($isLearner) {
    try {
        $stmt = db()->prepare('SELECT id FROM course_enrollments WHERE course_id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$courseId, $uid]);
        $allowed = ($stmt->fetch() !== false) && !empty($course['is_published']);
    } catch (Throwable $e) {
        $allowed = false;
    }
}
if (!$allowed) {
    denyAccess('You cannot comment on this course.');
}

// ── Validate the message ──────────────────────────────────
if (mb_strlen($body) < 2) {
    flash('error', 'Please write your comment before posting.');
    redirect($backUrl);
}
if (mb_strlen($body) > 2000) {
    flash('error', 'Your comment is too long (maximum 2000 characters).');
    redirect($backUrl);
}

// ── The lesson must belong to this course ─────────────────
$lessonModuleId = null;
if ($lessonId > 0) {
    try {
        $stmt = db()->prepare('SELECT id, module_id FROM course_lessons WHERE id = ? AND course_id = ? LIMIT 1');
        $stmt->execute([$lessonId, $courseId]);
        $lessonRow = $stmt->fetch();
    } catch (Throwable $e) {
        $lessonRow = false;
    }
    if (!$lessonRow) {
        flash('error', 'That lesson does not belong to this course.');
        redirect(APP_URL . '/modules/courses/learn.php?course_id=' . $courseId . '#comments');
    }
    $lessonModuleId = (int)$lessonRow['module_id'];
}

// ── The parent comment must belong to this course ─────────
$parentRow = null;
if ($parentId > 0) {
    try {
        $stmt = db()->prepare('SELECT id, user_id FROM course_comments WHERE id = ? AND course_id = ? LIMIT 1');
        $stmt->execute([$parentId, $courseId]);
        $parentRow = $stmt->fetch() ?: null;
    } catch (Throwable $e) {
        $parentRow = null;
    }
    if (!$parentRow) {
        flash('error', 'The comment you are replying to no longer exists.');
        redirect($backUrl);
    }
}

// ── Save ──────────────────────────────────────────────────
try {
    db()->prepare('INSERT INTO course_comments (course_id, lesson_id, module_id, user_id, parent_id, body, is_read)
                   VALUES (?,?,?,?,?,?,?)')
        ->execute([
            $courseId,
            $lessonId > 0 ? $lessonId : null,
            $lessonModuleId,
            $uid,
            $parentRow ? (int)$parentRow['id'] : null,
            $body,
            $isReviewer ? 1 : 0,
        ]);
} catch (Throwable $e) {
    error_log('course comment insert failed: ' . $e->getMessage());
    flash('error', 'We could not save your comment. Please try again.');
    redirect($backUrl);
}

$link = '/modules/courses/learn.php?course_id=' . $courseId
      . ($lessonId > 0 ? '&lesson=' . $lessonId : '') . '#comments';

try {
    if ($parentRow && (int)$parentRow['user_id'] !== $uid) {
        createNotification(
            (int)$parentRow['user_id'],
            'course_reply',
            'New reply to your question',
            mb_strimwidth($u['first_name'] . ' ' . $u['last_name'] . ' replied: ' . $body, 0, 180, '…'),
            $link
        );
        if ($isReviewer) {
            db()->prepare('UPDATE course_comments SET is_read = 1 WHERE id = ?')->execute([(int)$parentRow['id']]);
        }
    } elseif (!$parentRow && $isLearner) {
        createNotification(
            (int)$course['facilitator_id'],
            'course_comment',
            'New question in ' . $course['title'],
            mb_strimwidth($u['first_name'] . ' ' . $u['last_name'] . ' asked: ' . $body, 0, 180, '…'),
            $link
        );
    }
} catch (Throwable $e) {
    error_log('course comment notification failed: ' . $e->getMessage());
}

logActivity('course_comment', 'Commented on course: ' . $course['title'], $uid);
flash('success', $parentRow ? 'Your reply has been posted.' : 'Your comment has been posted.');

if (($_POST['return_to'] ?? '') === 'mentor' && $isReviewer) {
    redirect(APP_URL . '/dashboard/mentor/comments.php?course_id=' . $courseId . '#comments');
}
redirect($backUrl);
