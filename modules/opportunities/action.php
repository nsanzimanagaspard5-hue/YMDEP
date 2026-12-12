<?php
/**
 * modules/opportunities/action.php - Publish/unpublish, feature, delete (admin)
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();

if (!in_array($u['role_slug'], ['super_admin','director','dept_manager'], true)) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(APP_URL . '/modules/opportunities/index.php');
}
verifyCsrf();

$id     = (int)($_POST['id'] ?? 0);
$action = $_POST['action'] ?? '';
if (!$id) {
    flash('warning', 'Invalid opportunity.');
    redirect(APP_URL . '/modules/opportunities/index.php');
}

try {
    switch ($action) {
        case 'publish':
            db()->prepare('UPDATE opportunities SET is_published = 1 WHERE id = ?')->execute([$id]);
            logActivity('opportunity_publish', 'Published opportunity #' . $id, (int)$u['id']);
            flash('success', 'Opportunity published.');
            break;
        case 'unpublish':
            db()->prepare('UPDATE opportunities SET is_published = 0 WHERE id = ?')->execute([$id]);
            logActivity('opportunity_unpublish', 'Unpublished opportunity #' . $id, (int)$u['id']);
            flash('success', 'Opportunity moved to draft.');
            break;
        case 'feature':
            db()->prepare('UPDATE opportunities SET is_featured = 1 WHERE id = ?')->execute([$id]);
            logActivity('opportunity_feature', 'Featured opportunity #' . $id, (int)$u['id']);
            flash('success', 'Opportunity marked as featured.');
            break;
        case 'unfeature':
            db()->prepare('UPDATE opportunities SET is_featured = 0 WHERE id = ?')->execute([$id]);
            logActivity('opportunity_unfeature', 'Unfeatured opportunity #' . $id, (int)$u['id']);
            flash('success', 'Opportunity removed from featured.');
            break;
        case 'delete':
            $stmt = db()->prepare('SELECT image FROM opportunities WHERE id = ?');
            $stmt->execute([$id]);
            $img = (string)($stmt->fetchColumn() ?: '');
            db()->prepare('DELETE FROM opportunities WHERE id = ?')->execute([$id]);
            // Remove the cover file only after the row is gone, using the
            // tolerant resolver (stored values already include "opportunities/").
            if ($img !== '') {
                $p = uploadedMediaDiskPath($img, 'opportunities');
                if ($p) @unlink($p);
            }
            logActivity('opportunity_delete', 'Deleted opportunity #' . $id, (int)$u['id']);
            flash('success', 'Opportunity deleted.');
            break;
        default:
            flash('warning', 'Unknown action.');
    }
} catch (Throwable $e) {
    error_log('Opportunity action error: ' . $e->getMessage());
    flash('error', 'Action failed. Please try again.');
}

redirect(APP_URL . '/modules/opportunities/index.php');