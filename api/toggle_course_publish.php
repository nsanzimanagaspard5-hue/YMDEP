<?php
/**
 * api/toggle_course_publish.php - Toggle course publication status
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
requireLogin();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['success' => false, 'error' => 'Method not allowed'], 405);
}

verifyCsrf();

$u = currentUser();
$courseId = (int)($_POST['course_id'] ?? 0);
$publish = isset($_POST['publish']) ? (int)$_POST['publish'] : 0;

if (!$courseId) {
    jsonResponse(['success' => false, 'error' => 'Invalid course ID'], 400);
}

// Get course details
$stmt = db()->prepare('SELECT * FROM courses WHERE id = ?');
$stmt->execute([$courseId]);
$course = $stmt->fetch();

if (!$course) {
    jsonResponse(['success' => false, 'error' => 'Course not found'], 404);
}

// Check permissions — an approved facilitator may only publish courses of
// their OWN department; admins manage everything. Mentors/participants may not.
if (!isAdmin() && !canManageCourse($course, $u)) {
    jsonResponse(['success' => false, 'error' => 'Permission denied'], 403);
}

try {
    db()->prepare('UPDATE courses SET is_published = ? WHERE id = ?')->execute([$publish, $courseId]);
    logActivity('course_publish', 'Course ' . ($publish ? 'published' : 'unpublished') . ': ' . $course['title'], $courseId);
    jsonResponse(['success' => true]);
} catch (PDOException $e) {
    error_log('Course publish toggle error: ' . $e->getMessage());
    jsonResponse(['success' => false, 'error' => 'Failed to update course status'], 500);
}