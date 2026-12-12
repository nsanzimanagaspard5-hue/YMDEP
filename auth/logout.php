<?php
/**
 * auth/logout.php - Logout
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();

if (isLoggedIn()) {
    logActivity('logout', 'User logged out', (int)$_SESSION['user_id']);
    // Clear remember tokens for this user
    if (isset($_SESSION['user_id'])) {
        try { db()->prepare('DELETE FROM remember_tokens WHERE user_id = ?')->execute([(int)$_SESSION['user_id']]); } catch (Throwable $e) {}
    }
}
session_unset();
session_destroy();
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
}

header('Cache-Control: no-store, no-cache, must-revalidate');
redirect(APP_URL . '/auth/login.php');