<?php
/**
 * modules/youth_action/action.php - Publish/unpublish, delete youth activities (admin)
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();

if (!isAdmin()) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(APP_URL . '/modules/youth_action/index.php');
}
verifyCsrf();

$id     = (int)($_POST['id'] ?? 0);
$action = $_POST['action'] ?? '';
if (!$id) {
    flash('warning', 'Invalid activity.');
    redirect(APP_URL . '/modules/youth_action/index.php');
}

try {
    switch ($action) {
        case 'publish':
            db()->prepare('UPDATE youth_activities SET is_published = 1 WHERE id = ?')->execute([$id]);
            logActivity('youth_activity_publish', 'Published youth activity #' . $id, (int)$u['id']);
            flash('success', 'Activity published — it now appears on the Youth in Action page.');
            break;
        case 'unpublish':
            db()->prepare('UPDATE youth_activities SET is_published = 0 WHERE id = ?')->execute([$id]);
            logActivity('youth_activity_unpublish', 'Unpublished youth activity #' . $id, (int)$u['id']);
            flash('success', 'Activity moved to draft.');
            break;
        case 'delete':
            $stmt = db()->prepare('SELECT media_path, thumbnail_path FROM youth_activities WHERE id = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if ($row) {
                if ($row['media_path'])      @unlink(UPLOAD_PATH . $row['media_path']);
                if ($row['thumbnail_path'])  @unlink(UPLOAD_PATH . $row['thumbnail_path']);
            }
            db()->prepare('DELETE FROM youth_activities WHERE id = ?')->execute([$id]);
            logActivity('youth_activity_delete', 'Deleted youth activity #' . $id, (int)$u['id']);
            flash('success', 'Activity deleted.');
            break;
        default:
            flash('warning', 'Unknown action.');
    }
} catch (Throwable $e) {
    error_log('Youth activity action error: ' . $e->getMessage());
    flash('error', 'Action failed. Please try again.');
}

redirect(APP_URL . '/modules/youth_action/index.php');
