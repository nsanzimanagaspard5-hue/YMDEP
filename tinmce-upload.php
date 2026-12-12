<?php
/**
 * tinmce-upload.php — TinyMCE Image & Local Video/Audio Upload Handler
 * Processes authenticated, CSRF-protected image and media uploads from TinyMCE
 * for authorized YEI content authors via the hardened uploadFileSecure() helper.
 */
if (!defined('APP_NAME')) {
    require_once __DIR__ . '/config/config.php';
    require_once __DIR__ . '/config/database.php';
    require_once __DIR__ . '/includes/helpers.php';
    startSecureSession();
}

header('Content-Type: application/json; charset=UTF-8');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['error' => 'Please sign in before uploading.']);
    exit;
}

$u = currentUser();
$role = (string)($u['role_slug'] ?? '');
$canAuthor = in_array($role, ['super_admin', 'director', 'dept_manager'], true)
    || (in_array($role, ['facilitator', 'mentor'], true) && ($u['approval_status'] ?? '') === 'approved');
if (!$canAuthor) {
    http_response_code(403);
    echo json_encode(['error' => 'You are not authorized to upload editor media.']);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

$csrfToken     = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
$expectedToken = csrfToken();
if ($csrfToken === '' || !hash_equals($expectedToken, $csrfToken)) {
    http_response_code(403);
    echo json_encode(['error' => 'CSRF validation failed. Please refresh the page and try again.']);
    exit;
}

// Detect PHP POST/upload ceiling exceedances even when $_FILES is empty
$contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
$limitMb       = function_exists('serverUploadLimitMb') ? serverUploadLimitMb() : 10;
if (empty($_FILES) && $contentLength > 0) {
    http_response_code(413);
    echo json_encode(['error' => 'The uploaded file exceeds the hosting server maximum (' . $limitMb . ' MB). Please compress the file or embed an external video URL.']);
    exit;
}

if (!isset($_FILES['file'])) {
    http_response_code(400);
    echo json_encode(['error' => 'No file received.']);
    exit;
}

$fileErr = (int)($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE);
if ($fileErr === UPLOAD_ERR_INI_SIZE || $fileErr === UPLOAD_ERR_FORM_SIZE) {
    http_response_code(413);
    echo json_encode(['error' => 'File exceeds the hosting server maximum (~' . $limitMb . ' MB). Please compress the video or use an external link.']);
    exit;
}
if ($fileErr !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo json_encode(['error' => 'Upload failed (error code ' . $fileErr . '). Please try again.']);
    exit;
}

$allowedSubDirs = ['courses', 'blog', 'sessions', 'resources'];
$subDir = isset($_POST['subDir']) && is_string($_POST['subDir']) ? trim($_POST['subDir']) : 'resources';
if (!in_array($subDir, $allowedSubDirs, true)) {
    $subDir = 'resources';
}

$mediaType = isset($_POST['mediaType']) && is_string($_POST['mediaType']) ? strtolower(trim($_POST['mediaType'])) : 'image';
if ($mediaType === 'media') {
    $allowedExts = ['mp4', 'webm', 'mov', 'm4v', 'ogg', 'mp3', 'm4a', 'wav'];
} else {
    $allowedExts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
}

$result = uploadFileSecure($_FILES['file'], $subDir, $allowedExts);
if ($result === null) {
    http_response_code(422);
    echo json_encode(['error' => uploadErrorReason()]);
    exit;
}

$ext = strtolower((string)pathinfo($result, PATHINFO_EXTENSION));
$location = APP_URL . '/uploads/' . ltrim($result, '/');

echo json_encode([
    'location'  => $location,
    'mediaType' => $mediaType,
    'ext'       => $ext,
]);
exit;
