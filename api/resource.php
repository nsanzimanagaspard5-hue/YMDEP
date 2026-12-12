<?php
/**
 * api/resource.php - Resource download & bookmark actions
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();

// Add the approval columns if this installation predates the content-review
// workflow, so the download endpoint keeps working without a manual import.
ensureContentApprovalColumns();

// Add the opt-in protection flag (defaults to "not protected", so current
// public downloads behave exactly as before).
ensureResourceProtectionSchema();

$action = $_GET['action'] ?? '';

if ($action === 'bookmark') {
    header('Content-Type: application/json');
    requireLogin(); // responds via json? requireLogin redirects; ensure ajax guard
    if (empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
        jsonResponse(['error' => 'Invalid request.'], 403);
    }
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) jsonResponse(['error' => 'Invalid resource.'], 400);

    $stmt = db()->prepare('SELECT id FROM resources WHERE id = ?');
    $stmt->execute([$id]);
    if (!$stmt->fetch()) jsonResponse(['error' => 'Resource not found.'], 404);

    // Toggle
    $uid = (int)$_SESSION['user_id'];
    $chk = db()->prepare('SELECT 1 FROM resource_bookmarks WHERE user_id = ? AND resource_id = ?');
    $chk->execute([$uid, $id]);
    if ($chk->fetch()) {
        db()->prepare('DELETE FROM resource_bookmarks WHERE user_id = ? AND resource_id = ?')->execute([$uid, $id]);
        jsonResponse(['bookmarked' => false]);
    } else {
        db()->prepare('INSERT IGNORE INTO resource_bookmarks (user_id, resource_id) VALUES (?,?)')->execute([$uid, $id]);
        jsonResponse(['bookmarked' => true]);
    }
}

if ($action === 'download') {
    $id = (int)($_GET['id'] ?? 0);

    // Only APPROVED, public resources can be downloaded — the same rule the
    // public library page uses, so a pending upload is not reachable by URL.
    $stmt = db()->prepare("SELECT r.*, u.first_name, u.last_name FROM resources r JOIN users u ON u.id = r.uploader_id
                           WHERE r.id = ? AND r.is_public = 1 AND r.approval_status = 'approved'");
    $stmt->execute([$id]);
    $res = $stmt->fetch();
    if (!$res || !$res['file_path']) {
        http_response_code(404);
        include __DIR__ . '/../includes/404.php';
        exit;
    }

    $path = UPLOAD_PATH . 'resources/' . basename($res['file_path']);
    if (!is_file($path)) {
        http_response_code(404);
        echo 'File not found.';
        exit;
    }

    /* =====================================================================
       YMDEP — PROTECTED COURSE MATERIAL, SERVER-SIDE AUTHORISATION
       ---------------------------------------------------------------------
       A resource flagged `is_protected = 1` (see ensureResourceProtectionSchema)
       is course material rather than open-web content. It is then served ONLY
       to someone the server already trusts for the linked course:
         • admin / director / department manager       → all courses
         • facilitator of that course's department     → that course
         • mentor of that department                    → that course
         • participant/volunteer ENROLLED in the course → that course
       Anyone else — including an anonymous visitor — receives 403. The check
       runs on EVERY request, so protection never depends on JavaScript or on a
       hidden button, and the private path is not exposed in public HTML.

       WHY IT IS OPT-IN: `is_protected` defaults to 0, so every resource that
       is public today keeps downloading exactly as before. A resource that is
       NOT public was already rejected by the is_public = 1 check above.
       ===================================================================== */
    if (empty($res['course_id'])) {
        // Not course material — the original public behaviour applies unchanged.
        db()->prepare('UPDATE resources SET download_count = download_count + 1 WHERE id = ?')->execute([$id]);
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($res['title'] . '.' . pathinfo($res['file_path'], PATHINFO_EXTENSION)) . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-store');
        readfile($path);
        exit;
    }

    if (empty($res['is_protected'])) {
        // Course-linked but still public: original behaviour, byte for byte.
        db()->prepare('UPDATE resources SET download_count = download_count + 1 WHERE id = ?')->execute([$id]);
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($res['title'] . '.' . pathinfo($res['file_path'], PATHINFO_EXTENSION)) . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-store');
        readfile($path);
        exit;
    }

    // ── Protected course material from here on ──
    if (!isLoggedIn()) {
        http_response_code(403);
        echo 'This course material is only available to enrolled participants.';
        exit;
    }
    $viewer   = currentUser();
    $vRole    = (string)($viewer['role_slug'] ?? '');
    $courseId = (int)$res['course_id'];

    $course = getCourseOrNull($courseId);
    if (!$course) {
        http_response_code(404);
        echo 'File not found.';
        exit;
    }

    $allowed = false;
    if (in_array($vRole, ['super_admin', 'director', 'dept_manager'], true)) {
        $allowed = true;                                  // admin scope
    } elseif ($vRole === 'facilitator') {
        $allowed = canManageCourse($course, $viewer);    // department isolation
    } elseif ($vRole === 'mentor') {
        $allowed = (int)$course['department_id'] === facilitatorDepartmentId($viewer);
    } elseif (in_array($vRole, ['participant', 'volunteer'], true)) {
        // Must actually be enrolled in THIS course.
        try {
            $chk = db()->prepare('SELECT id FROM course_enrollments
                                  WHERE course_id = ? AND user_id = ? AND status <> "dropped" LIMIT 1');
            $chk->execute([$courseId, (int)$viewer['id']]);
            $allowed = (bool)$chk->fetch();
        } catch (Throwable $e) {
            $allowed = false;
        }
    }

    if (!$allowed) {
        error_log('YMDEP resource: denied protected material #' . $id . ' to user '
            . (int)($viewer['id'] ?? 0) . ' role ' . $vRole);
        http_response_code(403);
        echo 'You are not authorised to open this course material.';
        exit;
    }

    // Served for viewing inside the browser; never offered as a saved file.
    $inlineTypes = [
        'application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif',
        'text/plain', 'video/mp4', 'video/webm',
    ];
    $mime = function_exists('finfo_open') && is_file($path)
        ? (string)(new finfo(FILEINFO_MIME_TYPE))->file($path)
        : 'application/octet-stream';
    if (in_array($mime, $inlineTypes, true)) {
        header('Content-Type: ' . $mime);
        header('Content-Disposition: inline; filename="' . basename((string)$res['title']) . '"');
    } else {
        // Binary Office formats still stream, but only to an authorised user.
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="'
            . basename($res['title'] . '.' . pathinfo($res['file_path'], PATHINFO_EXTENSION)) . '"');
    }
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, private');
    readfile($path);
    exit;
}

http_response_code(400);
echo 'Invalid action.';
exit;