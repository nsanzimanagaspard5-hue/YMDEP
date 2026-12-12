<?php
/**
 * dashboard/facilitator/index.php - Facilitator Dashboard Landing
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();

$u = currentUser();
if (!in_array($u['role_slug'] ?? '', ['facilitator', 'super_admin', 'director', 'dept_manager'], true)) {
    redirect(APP_URL . '/dashboard/');
}

// Render via the unified dashboard engine
require __DIR__ . '/../index.php';
