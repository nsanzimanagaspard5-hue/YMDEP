<?php
// includes/helpers.php
/**
 * ============================================================================
 * SECURITY NOTES — read before editing this project
 * ----------------------------------------------------------------------------
 * 1. All authorization (role, ownership, department, approval status) is
 *    enforced SERVER-SIDE in PHP. Front-end menus/toggles are convenience
 *    only and must never be treated as security.
 * 2. Approval rule (non-negotiable):
 *      facilitator / mentor / partner  ->  approval_status must be 'approved'
 *                                           AND is_active = 1 before login and
 *                                           before any dashboard page loads.
 *    Enforced by requireApprovedRole() / accountAccessProblem().
 * 3. Department isolation: a facilitator may only manage courses (and their
 *    modules/lessons/materials/tests) belonging to the department stored in
 *    users.facilitator_field_id (fallback users.department_id). Enforced by
 *    canManageCourse() / facilitatorDepartmentId().
 * 4. Never print or export password_hash, OTP values, verification tokens,
 *    API keys or Paypack credentials.
 * ============================================================================
 */



require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

// ── YMDEP additive module: canonical profile photo ───────────────────
// avatar.php defines functions only; it re-enters this file with a
// require_once guarded by defined('APP_NAME'), so this is safe here.
require_once __DIR__ . '/avatar.php';

// ── Session ──────────────────────────────────────────────
function startSecureSession(): void {
    if (session_status() === PHP_SESSION_NONE) {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
            || (($_SERVER['SERVER_PORT'] ?? '') == 443);
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Lax');
        if ($isHttps) ini_set('session.cookie_secure', '1');
        session_set_cookie_params([
            'lifetime' => SESSION_LIFETIME,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => $isHttps,
        ]);
        session_start();
    }
}

function isLoggedIn(): bool {
    return isset($_SESSION['user_id']);
}

function currentUser(): ?array {
    if (!isLoggedIn()) return null;
    static $user = null;
    if ($user === null) {
        $stmt = db()->prepare('SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ON u.role_id = r.id WHERE u.id = ?');
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch() ?: null;
    }
    return $user;
}

function requireLogin(): void {
    if (!isLoggedIn()) {
        header('Location: ' . APP_URL . '/auth/login.php');
        exit;
    }
    // Server-side gate: deactivated / deleted / not-yet-approved accounts
    // can never reach a dashboard, even by typing the URL directly.
    enforceAccountAccess();
}

// ── Account access policy (approval + activation) ─────────
// NOTE: rolesRequiringApproval() and requiresAdminApproval() are defined
// further down in the "Role / approval guards" section and are reused here
// so there is exactly one source of truth for which roles need approval.

function pendingApprovalMessage(): string {
    return 'Your account is pending YEI administrator approval. You will be able to log in after your request has been approved.';
}

function rejectedApprovalMessage(): string {
    return 'Your YEI account request was not approved by the administrator. Please contact ' . CONTACT_EMAIL . ' for more information.';
}

function deactivatedAccountMessage(): string {
    return 'Your YEI account has been deactivated. Please contact the YEI administrator if you believe this is a mistake.';
}

/**
 * Ends the current session but keeps a one-time message so the login page
 * can explain why the user was signed out. Used for deactivation, deletion,
 * rejection and "pending approval" logins.
 */
function logoutWithMessage(string $message, string $type = 'warning'): void {
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
    redirect(APP_URL . '/auth/login.php?denied=1');
}

/**
 * Throws the user out when their account is inactive, deleted or awaiting
 * administrator approval. Called by requireLogin() on every dashboard page.
 */
function enforceAccountAccess(): void {
    $user = currentUser();
    if (!$user) {
        logoutWithMessage('Your session has ended. Please log in again.');
    }
    if ((int)($user['is_active'] ?? 1) !== 1) {
        logoutWithMessage(deactivatedAccountMessage(), 'danger');
    }
    $status = (string)($user['approval_status'] ?? 'approved');
    if (requiresAdminApproval((string)($user['role_slug'] ?? '')) && $status !== 'approved') {
        if ($status === 'rejected') {
            logoutWithMessage(rejectedApprovalMessage(), 'danger');
        }
        logoutWithMessage(pendingApprovalMessage());
    }
}

function isApprovedFacilitator(?array $user = null): bool {
    $user = $user ?? currentUser();
    return $user
        && ($user['role_slug'] ?? '') === 'facilitator'
        && isApproved($user);
}

function isApprovedMentor(?array $user = null): bool {
    $user = $user ?? currentUser();
    return $user
        && ($user['role_slug'] ?? '') === 'mentor'
        && isApproved($user);
}

function isApprovedPartner(?array $user = null): bool {
    $user = $user ?? currentUser();
    return $user
        && ($user['role_slug'] ?? '') === 'partner'
        && isApproved($user);
}

function requireRole(array $roles): void {
    requireLogin();
    $user = currentUser();
    if (!in_array($user['role_slug'], $roles, true)) {
        http_response_code(403);
        include __DIR__ . '/../includes/403.php';
        exit;
    }
}

function isRole(string $role): bool {
    $user = currentUser();
    return $user && $user['role_slug'] === $role;
}

function isAdmin(?array $user = null): bool {
    $user = $user ?? currentUser();
    return $user && in_array($user['role_slug'], ['super_admin','director','dept_manager'], true);
}

function isFacilitator(): bool {
    return isRole('facilitator');
}

function isMentor(): bool {
    return isRole('mentor');
}

function isPartner(): bool {
    return isRole('partner');
}

/**
 * The department a facilitator controls. Set at registration
 * (users.facilitator_field_id, falling back to users.department_id).
 */
function facilitatorDepartmentId(?array $user = null): int {
    $user = $user ?: currentUser();
    if (!$user) return 0;
    return (int)($user['facilitator_field_id'] ?? 0) ?: (int)($user['department_id'] ?? 0);
}

/**
 * DEPARTMENT ISOLATION (server-side).
 * Admins manage everything; an approved facilitator may only manage
 * courses that belong to the department stored on their own account.
 */
function canManageCourse(array $course, ?array $user = null): bool {
    $user = $user ?: currentUser();
    if (!$user) return false;
    if (isAdmin($user)) return true;
    if (($user['role_slug'] ?? '') !== 'facilitator') return false;
    if (($user['approval_status'] ?? '') !== 'approved') return false;
    $dept = facilitatorDepartmentId($user);
    if ($dept <= 0) return false;
    return (int)$course['department_id'] === $dept;
}

/**
 * A facilitator may only attach tests/materials to courses they manage.
 */
function requireCanManageCourse(array $course): void {
    if (!canManageCourse($course)) {
        denyAccess('You can only manage courses belonging to your own department.');
    }
}

function denyAccess(string $message = 'You do not have permission to access this page.'): void {
    http_response_code(403);
    $denyMessage = $message;
    include __DIR__ . '/403.php';
    exit;
}

// ── Password policy ──────────────────────────────────────
// Minimum 8 and maximum 16 characters, mixing upper case,
// lower case, numbers and special characters.
function passwordPolicyErrors(string $password): array {
    $errors = [];
    if (mb_strlen($password) < 8) {
        $errors[] = 'Password must be at least 8 characters.';
    }
    if (mb_strlen($password) > 16) {
        $errors[] = 'Password must not be longer than 16 characters.';
    }
    if (!preg_match('/[A-Z]/', $password)) {
        $errors[] = 'Password must include at least one uppercase letter.';
    }
    if (!preg_match('/[a-z]/', $password)) {
        $errors[] = 'Password must include at least one lowercase letter.';
    }
    if (!preg_match('/[0-9]/', $password)) {
        $errors[] = 'Password must include at least one number.';
    }
    if (!preg_match('/[^A-Za-z0-9]/', $password)) {
        $errors[] = 'Password must include at least one special character (e.g. @ # $ !).';
    }
    return $errors;
}

function passwordPolicyOk(string $password): bool {
    return passwordPolicyErrors($password) === [];
}

// ── Upload environment limits ────────────────────────────
// Detects the real limits of the hosting environment so uploads fail
// with a clear message instead of silently trashing the page/data.
function serverUploadLimitBytes(): int {
    $candidates = [];
    foreach (['upload_max_filesize', 'post_max_size', 'memory_limit'] as $key) {
        $val = ini_get($key);
        if ($val === false || $val === '') continue;
        $bytes = (int)$val;
        $unit  = strtolower(substr(trim($val), -1));
        if ($unit === 'g') $bytes *= 1024 * 1024 * 1024;
        elseif ($unit === 'm') $bytes *= 1024 * 1024;
        elseif ($unit === 'k') $bytes *= 1024;
        $candidates[] = $bytes;
    }
    $candidates[] = MAX_UPLOAD_MB * 1024 * 1024;
    $limit = min($candidates);
    // post_max_size must leave room for the rest of the form (~1 MB).
    return max(256 * 1024, $limit);
}

function humanUploadLimit(): string {
    return formatFileSize(serverUploadLimitBytes());
}

function validateUploadLimit(array $file): ?string {
    if (($file['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($file['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE) {
        return 'The file is larger than this server accepts (maximum ' . humanUploadLimit() . '). Please upload a smaller file.';
    }
    if ((int)($file['size'] ?? 0) > serverUploadLimitBytes()) {
        return 'The file is larger than this server accepts (maximum ' . humanUploadLimit() . '). Please upload a smaller file.';
    }
    return null;
}

// ── Account / approval guards ─────────────────────────────
/** Roles that must be approved by an administrator before they can log in. */
function rolesRequiringApproval(): array {
    return ['facilitator', 'mentor', 'partner'];
}

function roleRequiresApproval(?string $roleSlug): bool {
    return in_array((string)$roleSlug, rolesRequiringApproval(), true);
}

/** The exact message shown when an unapproved role tries to use the platform. */
function accountAccessProblem(?array $user): ?string {
    if (!$user) return 'Session expired. Please log in again.';
    if (isset($user['is_active']) && (int)$user['is_active'] !== 1) {
        return 'Your account has been deactivated by a YEI administrator. Please contact ' . CONTACT_EMAIL . '.';
    }
    if (isset($user['approval_status'])) {
        if ($user['approval_status'] === 'rejected') {
            return 'Your YEI registration request was not approved. Please contact ' . CONTACT_EMAIL . ' for more information.';
        }
        if (roleRequiresApproval($user['role_slug'] ?? '') && $user['approval_status'] !== 'approved') {
            return pendingApprovalMessage();
        }
    }
    return null;
}

function isApproved(?array $user = null): bool {
    $user = $user ?? currentUser();
    return $user && ($user['approval_status'] ?? 'approved') === 'approved';
}

/** Dashboard landing page for a role. */
function roleHomeUrl(?string $roleSlug): string {
    return match ($roleSlug) {
        'super_admin', 'director', 'dept_manager' => APP_URL . '/dashboard/admin/',
        'facilitator'                             => APP_URL . '/dashboard/facilitator/',
        'mentor'                                  => APP_URL . '/dashboard/mentor/',
        'partner'                                 => APP_URL . '/dashboard/partner/',
        default                                   => APP_URL . '/dashboard/',
    };
}

/**
 * Require a logged-in, active, APPROVED account with one of the given roles.
 * Unapproved / deactivated accounts are logged out server-side.
 */
function requireApprovedRole(array $roles): array {
    requireLogin();
    $user = currentUser();
    if (!in_array($user['role_slug'] ?? '', $roles, true)) {
        http_response_code(403);
        include __DIR__ . '/403.php';
        exit;
    }
    $problem = accountAccessProblem($user);
    if ($problem !== null) {
        $_SESSION['access_denied_reason'] = $problem;
        try { db()->prepare('UPDATE users SET session_token = NULL WHERE id = ?')->execute([(int)$user['id']]); } catch (Throwable $e) {}
        unset($_SESSION['user_id'], $_SESSION['last_activity']);
        http_response_code(403);
        include __DIR__ . '/../auth/access-denied.php';
        exit;
    }
    return $user;
}

function requireManageCourse(array $course): void {
    if (!canManageCourse($course)) {
        http_response_code(403);
        include __DIR__ . '/403.php';
        exit;
    }
}

/** Course row by id with department info, or null. */
function getCourseOrNull(int $courseId): ?array {
    try {
        $stmt = db()->prepare('SELECT c.*, d.name AS department_name FROM courses c
                               LEFT JOIN departments d ON c.department_id = d.id WHERE c.id = ?');
        $stmt->execute([$courseId]);
        return $stmt->fetch() ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

// ── Password policy ───────────────────────────────────────
function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrf(): void {
    $token    = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $expected = $_SESSION['csrf_token'] ?? '';
    // Reject when EITHER side is empty: hash_equals('', '') would otherwise
    // return true and let a request with no token pass on a brand-new session.
    if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
        http_response_code(403);
        die('CSRF validation failed.');
    }
}

function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken()) . '">';
}

// ── Security ─────────────────────────────────────────────
function e(?string $str): string {
    return htmlspecialchars($str ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function sanitize(?string $str): string {
    return trim(strip_tags($str ?? ''));
}

function generateToken(int $bytes = 32): string {
    return bin2hex(random_bytes($bytes));
}

/**
 * MySQL DATETIME expression for "database now + N seconds".
 *
 * WHY: the auth flow writes token/OTP expiry with PHP's date(), but every
 * validity check uses MySQL's NOW(). PHP runs Africa/Kigali (UTC+2) while
 * InfinityFree's MySQL runs UTC, so a PHP-written expiry was silently two hours
 * longer than intended. Letting the database compute the deadline keeps the
 * writer and the checker on exactly the same clock.
 *
 * Usage: ->execute([$token, TOKEN_EXPIRY_HOURS * 3600, $userId])
 * with "..., expires_col = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id = ?".
 */
function dbNowPlusExpression(): string {
    return 'DATE_ADD(NOW(), INTERVAL ? SECOND)';
}

function generateStrongPassword(): string {
    // 15 characters: uppercase + lowercase + digits + specials.
    // Always inside the YMDEP policy (8–16 chars, all 4 classes).
    $upper   = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower   = 'abcdefghjkmnpqrstuvwxyz';
    $digits  = '23456789';
    $special = '@#$!%&*?';
    $pool    = $upper . $lower . $digits . $special;
    $chars   = [
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
        $special[random_int(0, strlen($special) - 1)],
    ];
    while (count($chars) < 15) {
        $chars[] = $pool[random_int(0, strlen($pool) - 1)];
    }
    shuffle($chars);
    return implode('', $chars);
}

// ── Password policy (8–16 chars, mixed character classes) ──
// Returns a list of human-readable problems; an empty list means valid.
function isValidPassword(string $password): bool {
    return passwordPolicyErrors($password) === [];
}

// ── Role / approval guards ────────────────────────────────
// Roles that MUST be approved by a YMDEP administrator before login.
function requiresAdminApproval(string $roleSlug): bool {
    return in_array($roleSlug, rolesRequiringApproval(), true);
}

function hashPassword(string $password): string {
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
}

function verifyPassword(string $password, string $hash): bool {
    return password_verify($password, $hash);
}

// ── Pillar helpers ────────────────────────────────────────
function pillarLabel(?string $pillar): string {
    $pillar = (string)($pillar ?? '');
    return match($pillar) {
        'digital_literacy'   => 'Digital Literacy',
        'mental_health'      => 'Mental Health Literacy',
        'financial_literacy' => 'Financial Literacy',
        default              => ucwords(str_replace('_', ' ', $pillar)),
    };
}

function pillarColor(?string $pillar): string {
    $pillar = (string)($pillar ?? '');
    return match($pillar) {
        'digital_literacy'   => '#2E75B6',
        'mental_health'      => '#2E8B57',
        'financial_literacy' => '#C9971A',
        default              => '#1F3864',
    };
}

function pillarIcon(?string $pillar): string {
    $pillar = (string)($pillar ?? '');
    return match($pillar) {
        'digital_literacy'   => 'fa-laptop-code',
        'mental_health'      => 'fa-brain',
        'financial_literacy' => 'fa-coins',
        default              => 'fa-star',
    };
}

function pillarBadgeClass(?string $pillar): string {
    $pillar = (string)($pillar ?? '');
    return match($pillar) {
        'digital_literacy'   => 'badge-digital',
        'mental_health'      => 'badge-mental',
        'financial_literacy' => 'badge-financial',
        default              => 'badge-secondary',
    };
}

// ── Session code generator ────────────────────────────────
function generateSessionCode(string $pillar): string {
    $prefix = PILLAR_CODES[$pillar] ?? 'GN';
    $year   = date('Y');
    $rand   = strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
    return 'YEI-' . $prefix . '-' . $year . '-' . $rand;
}

// ── Notifications ─────────────────────────────────────────
function createNotification(int $userId, string $type, string $title, string $message, string $link = ''): void {
    $stmt = db()->prepare('INSERT INTO notifications (user_id,type,title,message,link) VALUES (?,?,?,?,?)');
    $stmt->execute([$userId, $type, $title, $message, $link]);
}

function unreadNotificationCount(int $userId): int {
    $stmt = db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Which columns does a table ACTUALLY have right now?
 *
 * The ensure*Schema() helpers add columns with ALTER TABLE, but shared hosts
 * such as InfinityFree frequently REFUSE DDL on an imported database. When that
 * happens the column is silently missing and every query that names it fails
 * with "Unknown column", which surfaces to the visitor as a blank page or an
 * HTTP 500.
 *
 * Callers use this to build a query that matches the database as it really is,
 * instead of assuming a column that may not exist. The result is cached for the
 * request, and a table that cannot be inspected is reported as "no columns",
 * which makes the caller fall back to its pre-feature behaviour rather than
 * crashing.
 *
 * @return array<int,string> column names, lower-cased as MySQL returns them
 */
function tableColumns(string $table): array {
    static $cache = [];
    $table = preg_replace('/[^A-Za-z0-9_]/', '', $table);
    if ($table === '') return [];
    if (array_key_exists($table, $cache)) return $cache[$table];

    $cols = [];
    try {
        $have = db()->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
        $cols = array_map('strtolower', (array)$have);
    } catch (Throwable $e) {
        $cols = [];   // table absent or not inspectable
    }
    $cache[$table] = $cols;
    return $cols;
}

/** True when the named column is really present. */
function tableHasColumn(string $table, string $column): bool {
    return in_array(strtolower($column), tableColumns($table), true);
}

// ── Activity log ──────────────────────────────────────────
function logActivity(string $action, string $description = '', ?int $userId = null): void {
    try {
        $uid = $userId ?? ($_SESSION['user_id'] ?? null);
        $ip  = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
        $ua  = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $stmt = db()->prepare('INSERT INTO activity_logs (user_id,action,description,ip_address,user_agent) VALUES (?,?,?,?,?)');
        $stmt->execute([$uid, $action, $description, $ip, substr($ua, 0, 500)]);
    } catch (Throwable $e) {
        error_log('YMDEP logActivity failed (' . $action . '): ' . $e->getMessage());
    }
}

// ── Pagination ────────────────────────────────────────────
function paginate(int $total, int $page, int $perPage = ITEMS_PER_PAGE): array {
    $totalPages = max(1, (int)ceil($total / $perPage));
    $page       = max(1, min($page, $totalPages));
    $offset     = ($page - 1) * $perPage;
    return ['total' => $total, 'page' => $page, 'per_page' => $perPage,
            'total_pages' => $totalPages, 'offset' => $offset];
}

// ── File upload ───────────────────────────────────────────
// Extended upload types for YMDEP course learning materials.
function allowedUploadExtensions(): array {
    return ['pdf','doc','docx','ppt','pptx','jpg','jpeg','png','webp','gif','mp4','webm','mov','mp3','m4a','txt','csv','xls','xlsx','zip','rar','odt','ods','odp'];
}

// MIME types we accept (validated with finfo where available).
function allowedUploadMimeTypes(): array {
    return [
        'application/pdf','application/msword','application/vnd.ms-word',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-powerpoint','application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.oasis.opendocument.text','application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation','application/zip','application/x-rar-compressed',
        'application/octet-stream','text/plain','text/csv',
        'image/jpeg','image/png','image/webp','image/gif','image/avif',
        'video/mp4','video/webm','video/quicktime','video/x-msvideo',
        'video/x-m4v','video/ogg',
        'audio/mpeg','audio/mp4','audio/x-m4a','audio/wav','audio/x-wav',
        'audio/wave','audio/ogg','audio/aac','audio/flac','audio/x-flac',
    ];
}

// Convert a php.ini shorthand byte value ("8M", "512K", "1G") to bytes.
function phpIniBytes(string $val): int {
    $val = trim($val);
    if ($val === '' || $val === '-1') return 0;
    $unit = strtolower(substr($val, -1));
    $num  = (float)$val;
    switch ($unit) {
        case 'g': $num *= 1024 * 1024 * 1024; break;
        case 'm': $num *= 1024 * 1024; break;
        case 'k': $num *= 1024; break;
    }
    return (int)$num;
}

/**
 * Detect the effective upload ceiling imposed by PHP/webserver (MB).
 * Never claims unlimited: the host limit is always respected.
 */
function serverUploadLimitMb(): float {
    $limits = [];
    foreach (['upload_max_filesize', 'post_max_size'] as $k) {
        $v = ini_get($k);
        if ($v === false || $v === '') continue;
        $bytes = phpIniBytes((string)$v);
        if ($bytes > 0) $limits[] = $bytes;
    }
    if (!$limits) return (float)MAX_UPLOAD_MB;
    $mb = floor(min($limits) / 1048576 * 10) / 10;
    return $mb > 0 ? $mb : (float)MAX_UPLOAD_MB;
}

// Reason for the most recent upload failure.
$GLOBALS['__YMDEP_UPLOAD_ERROR'] = '';
function uploadErrorReason(): string {
    return (string)($GLOBALS['__YMDEP_UPLOAD_ERROR'] ?? '');
}
function setUploadError(string $msg): void {
    $GLOBALS['__YMDEP_UPLOAD_ERROR'] = $msg;
}


/**
 * Secure upload: validates size against app AND real host ceiling,
 * validates extension + MIME, blocks executables/double extensions,
 * generates a safe random filename, prevents path traversal.
 * Returns 'subdir/filename' on success, null on failure.
 */
function uploadFileSecure(array $file, string $subDir = 'courses', ?array $allowedExt = null): ?string {
    setUploadError('');
    if (!isset($file['error']) || is_array($file['error'])) {
        setUploadError('No file received.');
        return null;
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        setUploadError('This file is larger than the server allows (max ~' . serverUploadLimitMb() . ' MB on this hosting). Please compress it or upload a smaller file.');
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        setUploadError('Upload failed (error code ' . (int)$file['error'] . '). Please try again.');
        return null;
    }

    // HARD CEILING — YMDEP accepts very large media (photos, video, audio), but
    // never a file of 1 GB or more. Checked before anything else so the limit
    // holds even if MAX_UPLOAD_MB or php.ini is raised later.
    if ((int)$file['size'] >= 1073741824) {
        setUploadError('Files of 1 GB or more are not accepted. Please upload a file smaller than 1 GB (900 MB is the YEI maximum).');
        return null;
    }

    $safeName   = (string)$file['name'];
    $ext        = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
    $allowedExt = $allowedExt ?: allowedUploadExtensions();
    if ($ext === '' || !in_array($ext, $allowedExt, true)) {
        setUploadError('File type ".' . ($ext !== '' ? $ext : '?') . '" is not allowed. Allowed types: ' . implode(', ', $allowedExt) . '.');
        return null;
    }

    // Reject dangerous parts anywhere in the name (x.php.jpg, .phtml, ...)
    $dangerous = ['php','php3','php4','php5','php7','php8','phtml','phar','pl','py','rb','cgi','asp','aspx','jsp','sh','bat','cmd','exe','com','scr','js','html','htm','svg','htaccess'];
    foreach (explode('.', strtolower($safeName)) as $part) {
        if (in_array(trim($part), $dangerous, true)) {
            setUploadError('This file type is not permitted for security reasons.');
            return null;
        }
    }

    // MIME sniffing on the real file content
    if (function_exists('finfo_open') && !empty($file['tmp_name']) && is_file($file['tmp_name'])) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = $finfo ? (string)finfo_file($finfo, $file['tmp_name']) : '';
        if ($finfo) finfo_close($finfo);
        if ($mime !== '' && !in_array($mime, allowedUploadMimeTypes(), true)) {
            setUploadError('File content does not match an allowed learning-material format (' . $mime . ').');
            return null;
        }
    }

    $hardMb = (float)min((float)MAX_UPLOAD_MB, serverUploadLimitMb());
    if ($hardMb > 0 && (int)$file['size'] > (int)($hardMb * 1048576)) {
        setUploadError('This file is too large (' . formatFileSize((int)$file['size']) . '). The maximum on this hosting is about ' . $hardMb . ' MB.');
        return null;
    }

    $subDir = trim((string)preg_replace('/[^a-zA-Z0-9_\/-]/', '', $subDir), '/');
    if ($subDir === '' || strpos($subDir, '..') !== false) $subDir = 'courses';
    $dir = UPLOAD_PATH . $subDir . '/';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        setUploadError('The server could not create the upload folder.');
        return null;
    }

    $filename = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . $filename)) {
        setUploadError('The server could not store the uploaded file.');
        return null;
    }
    @chmod($dir . $filename, 0644);
    return $subDir . '/' . $filename;
}

// Kept for backwards compatibility with existing callers; now backed by
// the hardened uploader above.
function uploadFile(array $file, string $subDir = 'resources'): ?string {
    return uploadFileSecure($file, $subDir, ALLOWED_RESOURCE_TYPES);
}

/**
 * Resolve an uploaded file reference into a working public URL.
 *
 * uploadFileSecure() returns "subdir/filename" (e.g. "blog/20261020_ab12.jpg")
 * and that whole string is what gets stored in the database. A template that
 * renders "/uploads/blog/" . $value therefore produces
 * "/uploads/blog/blog/20261020_ab12.jpg" — a 404 — which is exactly why blog
 * cover photos and videos never appeared.
 *
 * This resolver accepts EVERY shape that may already be in the database:
 *   "blog/x.jpg" | "x.jpg" | "/uploads/blog/x.jpg" | "uploads/x.jpg"
 *   "https://…" | "./x.jpg" | "../blog/x.jpg"
 *
 * It verifies the file really exists on disk (case-insensitively, so it also
 * works on case-sensitive Linux hosts) and returns a correct absolute URL, or
 * '' when no usable file is available so the caller can fall back gracefully.
 *
 * It never moves, renames or deletes an uploaded file.
 *
 * @param string|null $value        stored value (e.g. "blog/x.jpg")
 * @param string      $defaultFolder fallback folder for a bare filename
 */
function uploadedMediaUrl(?string $value, string $defaultFolder = ''): string {
    $raw = trim((string)$value);
    if ($raw === '') return '';

    // Already an absolute URL (http/https) — leave it completely alone.
    if (preg_match('~^https?://~i', $raw)) return $raw;

    // Strip any scheme/host and normalise slashes + traversal segments.
    $path = str_replace('\\', '/', $raw);
    $path = preg_replace('~^https?://[^/]+/~i', '', $path);
    $path = preg_replace('~^\./~', '', $path);
    while (str_starts_with($path, '../')) { $path = substr($path, 3); }
    $path = ltrim($path, '/');
    if ($path === '') return '';

    // Remove a leading "uploads/" so "uploads/blog/x.jpg" is not doubled.
    if (str_starts_with(strtolower($path), 'uploads/')) {
        $path = substr($path, 8);
    }
    if ($path === '') return '';

    $appRoot = dirname(__DIR__);
    $baseDir = $appRoot . '/uploads/';
    $candidates = [];

    // Candidate A — the stored path exactly as given under /uploads
    // ("blog/x.jpg" → uploads/blog/x.jpg). This is the normal, correct case.
    $candidates[] = $baseDir . $path;

    if (!str_contains($path, '/')) {
        // Candidate B — a bare filename belongs to the default folder.
        $fallback = trim((string)preg_replace('/[^a-zA-Z0-9_\-]/', '', $defaultFolder), '/');
        if ($fallback !== '') {
            $candidates[] = $baseDir . $fallback . '/' . $path;
        }
        // Candidate C — or it sits directly in /uploads.
        $candidates[] = $baseDir . $path;
    }

    // Case-insensitive resolution: some hosts store "Blog/" or an upper-case
    // filename, so match case-insensitively before giving up.
    $resolved = null;
    foreach (array_unique($candidates) as $candidate) {
        if (is_file($candidate)) { $resolved = realpath($candidate); break; }
    }
    if ($resolved === null) {
        foreach (array_unique($candidates) as $candidate) {
            $dir = dirname($candidate);
            $want = strtolower(basename($candidate));
            if (!is_dir($dir)) continue;
            foreach ((array)scandir($dir) as $entry) {
                if ($entry === '.' || $entry === '..') continue;
                if (strtolower($entry) === $want) { $resolved = $dir . '/' . $entry; break 2; }
            }
        }
    }
    if ($resolved === null) return '';

    // Convert the on-disk path back into a URL relative to /uploads.
    $rel = str_replace('\\', '/', $resolved);
    $rel = preg_replace('~^' . preg_quote(str_replace('\\', '/', $appRoot), '~') . '/uploads/~i', '', (string)$rel);
    if ($rel === null || $rel === '' || str_starts_with($rel, '/')) return '';

    return APP_URL . '/uploads/' . implode('/', array_map('rawurlencode', explode('/', $rel)));
}

function formatFileSize(int $bytes): string {
    if ($bytes >= 1048576) return round($bytes / 1048576, 1) . ' MB';
    if ($bytes >= 1024)    return round($bytes / 1024, 1) . ' KB';
    return $bytes . ' B';
}

/**
 * Resolve a stored upload reference to its real path on disk.
 *
 * Accepts every shape already present in the database:
 *   "blog/x.jpg" | "x.jpg" | "uploads/blog/x.jpg" | "/uploads/blog/x.jpg"
 * Returns '' for remote URLs or files that do not exist. The resolved path is
 * always inside UPLOAD_PATH, so it is safe to pass to unlink().
 */
function uploadedMediaDiskPath(?string $value, string $defaultFolder = ''): string {
    $raw = trim((string)$value);
    if ($raw === '' || preg_match('~^https?://~i', $raw)) return '';

    $path = str_replace('\\', '/', $raw);
    $path = preg_replace('~^https?://[^/]+/~i', '', $path);
    $path = ltrim($path, '/');
    if (str_starts_with(strtolower($path), 'uploads/')) {
        $path = substr($path, 8);
    }
    if ($path === '') return '';

    $folder = trim((string)preg_replace('/[^a-zA-Z0-9_\-]/', '', $defaultFolder), '/');
    if (!str_contains($path, '/') && $folder !== '') {
        $path = $folder . '/' . $path;
    }

    $base = realpath(rtrim(UPLOAD_PATH, '/\\'));
    $full = rtrim(UPLOAD_PATH, '/\\') . '/' . $path;
    $real = realpath($full);
    if ($base === false || $real === false) return '';

    $baseNorm = str_replace('\\', '/', $base) . '/';
    $realNorm = str_replace('\\', '/', $real);
    if (!str_starts_with($realNorm, $baseNorm) || !is_file($real)) return '';
    return $real;
}

// ── Date/time ─────────────────────────────────────────────
function formatDate(?string $date): string {
    if (!$date || trim($date) === '') return '—';
    $ts = strtotime($date);
    return $ts ? date('d M Y', $ts) : '—';
}

/** Long event date used on blog articles: "Sunday, 6 December 2026". */
function formatEventDate(?string $date): string {
    if (!$date || trim($date) === '') return '';
    $ts = strtotime($date);
    return $ts ? date('l, j F Y', $ts) : '';
}

function formatDateTime(?string $dt): string {
    if (!$dt || trim($dt) === '') return '—';
    $ts = strtotime($dt);
    return $ts ? date('d M Y, H:i', $ts) : '—';
}

function timeAgo(?string $datetime): string {
    if (!$datetime || trim($datetime) === '') return '';
    $ts = strtotime($datetime);
    if (!$ts) return '';
    $diff = time() - $ts;
    if ($diff < 60)     return 'just now';
    if ($diff < 3600)   return floor($diff / 60) . 'm ago';
    if ($diff < 86400)  return floor($diff / 3600) . 'h ago';
    if ($diff < 604800) return floor($diff / 86400) . 'd ago';
    return formatDate($datetime);
}

// ── Redirect ──────────────────────────────────────────────
function redirect(string $url): void {
    header('Location: ' . $url);
    exit;
}

function redirectBack(): void {
    redirect($_SERVER['HTTP_REFERER'] ?? APP_URL);
}

// ── Flash messages ────────────────────────────────────────
function flash(string $type, string $message): void {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function getFlash(): ?array {
    if (isset($_SESSION['flash'])) {
        $f = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $f;
    }
    return null;
}

function flashHtml(): string {
    $f = getFlash();
    if (!$f) return '';
    $cls = match($f['type']) {
        'success' => 'alert-success',
        'error'   => 'alert-danger',
        'warning' => 'alert-warning',
        default   => 'alert-info',
    };
    return '<div class="alert ' . $cls . ' alert-dismissible fade show" role="alert">'
         . e($f['message'])
         . '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
}

// ── Settings ──────────────────────────────────────────────
function getSetting(string $key, string $default = ''): string {
    static $cache = [];
    if (!isset($cache[$key])) {
        try {
            $stmt = db()->prepare('SELECT value FROM settings WHERE `key` = ?');
            $stmt->execute([$key]);
            $cache[$key] = $stmt->fetchColumn() ?: $default;
        } catch (Throwable $e) {
            $cache[$key] = $default;
        }
    }
    return $cache[$key];
}

// ── Impact stats (live from DB) ───────────────────────────
/**
 * PHASE 2 — correct, database-backed enrollment analytics.
 * Definitions: eligible = active participant/volunteer accounts (learner
 * roles; staff/suspended excluded, email UNIQUE ⇒ no duplicates). Enrolled =
 * DISTINCT eligible users with ≥1 valid (status<>'dropped') enrollment row.
 * Enrollment rate = enrolled ÷ eligible × 100, NULL when eligible = 0 (never
 * divide by zero). Completion requires the real course completion rules
 * (markCourseCompleted), never enrolment alone. Every value is a live query.
 */
function getImpactStats(): array {
    $defaults = [
        'participants'    => 0,
        'facilitators'   => 0,
        'sessions'       => 0,
        'resources'      => 0,
        'certificates'   => 0,
        'volunteers'     => 0,
        'partners'       => 0,
        'attendance_rate'=> 0,
        'eligible_participants'  => 0,
        'enrolled_participants'  => 0,
        'total_enrollments'      => 0,
        'enrollment_rate'        => null,
        'published_courses'      => 0,
        'completed_enrollments'  => 0,
        'completion_rate'        => null,
        'completed_participants' => 0,
        'active_learners'        => 0,
        'assessments_completed'  => 0,
        'pretest_participants'   => 0,
        'posttest_participants'  => 0,
    ];
    try {
        $pdo = db();
    } catch (Throwable $e) {
        // No database connection at all: honest zeros, never a fatal page.
        return $defaults;
    }

    // Each metric is a live query ISOLATED from the others: one missing
    // table or one failing query may only zero its own figure — never the
    // whole board. Whenever every query succeeds the values are identical
    // to a single big-try implementation.
    $try = static function (callable $fn, $default) {
        try { return $fn(); } catch (Throwable $e) { return $default; }
    };

    $out = $defaults;

    // Average attendance is a SESSION metric. The attendance table also stores
    // an automatic 'COURSE_ENROLLMENT' row (added by includes/attendance.php
    // when somebody enrolls in a course). Counting those would silently push
    // the rate towards 100% and describe course sign-ups as session
    // attendance, so they are excluded here explicitly.
    $out['attendance_rate'] = $try(static function () use ($pdo) {
        $total = (int)$pdo->query(
            "SELECT COUNT(*) FROM attendance
             WHERE (source IS NULL OR source <> 'COURSE_ENROLLMENT')"
        )->fetchColumn();
        if ($total <= 0) return 0;
        $present = (int)$pdo->query(
            "SELECT COUNT(*) FROM attendance
             WHERE status IN ('present','late')
               AND (source IS NULL OR source <> 'COURSE_ENROLLMENT')"
        )->fetchColumn();
        return (int)round(($present / $total) * 100);
    }, 0);

    $participantWhere = "u.role_id IN (SELECT id FROM roles WHERE slug = 'participant') AND u.is_active = 1";
    $volunteerWhere   = "u.role_id IN (SELECT id FROM roles WHERE slug = 'volunteer')   AND u.is_active = 1";
    $learnerWhere     = "u.role_id IN (SELECT id FROM roles WHERE slug IN ('participant','volunteer')) AND u.is_active = 1";

    $out['participants']    = $try(static fn() => (int)$pdo->query("SELECT COUNT(*) FROM users u WHERE $participantWhere")->fetchColumn(), 0);
    $out['facilitators']    = $try(static fn() => (int)$pdo->query("SELECT COUNT(*) FROM users u WHERE u.role_id IN (SELECT id FROM roles WHERE slug = 'facilitator') AND u.is_active = 1")->fetchColumn(), 0);
    $out['sessions']        = $try(static fn() => (int)$pdo->query("SELECT COUNT(*) FROM sessions WHERE status = 'completed'")->fetchColumn(), 0);
    $out['resources']       = $try(static fn() => (int)$pdo->query("SELECT COUNT(*) FROM resources")->fetchColumn(), 0);
    $out['certificates']    = $try(static fn() => (int)$pdo->query("SELECT COUNT(*) FROM certificates")->fetchColumn(), 0);
    $out['volunteers']      = $try(static fn() => (int)$pdo->query("SELECT COUNT(*) FROM users u WHERE $volunteerWhere")->fetchColumn(), 0);
    $out['partners']        = $try(static fn() => (int)$pdo->query("SELECT COUNT(*) FROM partners WHERE is_active = 1")->fetchColumn(), 0);

    $out['eligible_participants'] = $try(static fn() => (int)$pdo->query("SELECT COUNT(*) FROM users u WHERE $learnerWhere")->fetchColumn(), 0);
    $out['enrolled_participants'] = $try(static fn() => (int)$pdo->query("SELECT COUNT(DISTINCT ce.user_id) FROM course_enrollments ce JOIN users u ON u.id = ce.user_id WHERE $learnerWhere AND ce.status <> 'dropped'")->fetchColumn(), 0);
    $out['total_enrollments']     = $try(static fn() => (int)$pdo->query("SELECT COUNT(*) FROM course_enrollments ce JOIN users u ON u.id = ce.user_id WHERE $learnerWhere AND ce.status <> 'dropped'")->fetchColumn(), 0);
    $out['published_courses']     = $try(static fn() => (int)$pdo->query('SELECT COUNT(*) FROM courses WHERE is_published = 1')->fetchColumn(), 0);

    // Completion is counted against the REAL completion rules (chapters done +
    // post-test submitted AND finalized), never the stored flag alone — a
    // stale "completed" row can therefore never inflate the public figure.
    $genuine = $try(static fn() => ymdepGenuineCompletionCounts(), ['enrollments' => 0, 'participants' => 0]);
    $out['completed_enrollments']  = (int)($genuine['enrollments'] ?? 0);
    $out['completed_participants'] = (int)($genuine['participants'] ?? 0);

    $out['active_learners']       = $try(static fn() => (int)$pdo->query("SELECT COUNT(*) FROM users u WHERE $learnerWhere AND ((SELECT COUNT(*) FROM test_attempts ta WHERE ta.user_id = u.id) + (SELECT COUNT(*) FROM course_lesson_progress clp WHERE clp.user_id = u.id)) > 0")->fetchColumn(), 0);

    // "Assessments finalized" really means finalized: an attempt whose written
    // answers are still awaiting marking is NOT a finished assessment.
    $out['assessments_completed'] = $try(static fn() => (int)$pdo->query(
        "SELECT COUNT(*) FROM test_attempts ta
         WHERE ta.status = 'graded'
           AND NOT EXISTS (
                SELECT 1 FROM test_responses tr
                JOIN test_questions tq ON tq.id = tr.question_id
                WHERE tr.attempt_id = ta.id
                  AND tq.question_type IN ('short_answer','long_answer')
                  AND tr.points_earned IS NULL
           )"
    )->fetchColumn(), 0);
    $out['pretest_participants']  = $try(static fn() => (int)$pdo->query("SELECT COUNT(DISTINCT ta.user_id) FROM test_attempts ta JOIN tests t ON t.id = ta.test_id WHERE t.test_type = 'pre_test'")->fetchColumn(), 0);
    $out['posttest_participants'] = $try(static fn() => (int)$pdo->query("SELECT COUNT(DISTINCT ta.user_id) FROM test_attempts ta JOIN tests t ON t.id = ta.test_id WHERE t.test_type = 'post_test'")->fetchColumn(), 0);

    // Derived rates — never divide by zero; NULL while the base is empty.
    $out['enrollment_rate'] = $out['eligible_participants'] > 0
        ? round(($out['enrolled_participants'] / $out['eligible_participants']) * 100, 1)
        : null;
    $out['completion_rate'] = $out['total_enrollments'] > 0
        ? round(($out['completed_enrollments'] / $out['total_enrollments']) * 100, 1)
        : null;

    return $out;
}

/**
 * Count GENUINE course completions straight from the evidence.
 *
 * The `course_enrollments.status` column is derived state, so it can be stale
 * (e.g. a chapter was reset after completion). The public impact figures must
 * therefore be derived from the real completion rules instead:
 *
 *   - every required lesson of the course has a completed_at timestamp
 *   - when the course has a post-test it is SUBMITTED and FINALIZED
 *
 * @return array{enrollments:int,participants:int}
 */
function ymdepGenuineCompletionCounts(): array {
    $out = ['enrollments' => 0, 'participants' => 0];
    try {
        $rows = db()->query(
            'SELECT ce.course_id, ce.user_id
             FROM course_enrollments ce
             JOIN users u ON u.id = ce.user_id
             WHERE ce.status <> "dropped"
               AND u.is_active = 1
               AND u.role_id IN (SELECT id FROM roles WHERE slug IN ("participant","volunteer"))'
        )->fetchAll();

        $users = [];
        foreach ($rows as $r) {
            $courseId = (int)$r['course_id'];
            $userId   = (int)$r['user_id'];
            $state = courseCompletionState($courseId, $userId);
            if (empty($state['can_complete'])) continue;
            $out['enrollments']++;
            $users[$userId] = true;
        }
        $out['participants'] = count($users);
    } catch (Throwable $e) {
        error_log('ymdepGenuineCompletionCounts: ' . $e->getMessage());
    }
    return $out;
}

/**
 * PHASE 2 — course-by-course enrollment coverage (admin / analytics only).
 * One row per course: enrolled eligible participants, missing participants,
 * coverage %, and a 'low' flag when coverage is under 25%. Real rows only.
 */
function ymdepCourseCoverage(): array {
    try {
        $eligible = (int)db()->query(
            "SELECT COUNT(*) FROM users u
             WHERE u.role_id IN (SELECT id FROM roles WHERE slug IN ('participant','volunteer'))
               AND u.is_active = 1"
        )->fetchColumn();
        $rows = db()->query(
            'SELECT c.id, c.title, c.pillar, c.is_published, c.enrollment_limit,
                    d.name AS department_name,
                    (SELECT COUNT(*) FROM course_enrollments ce
                      WHERE ce.course_id = c.id AND ce.status <> "dropped") AS enrolled
             FROM courses c
             LEFT JOIN departments d ON d.id = c.department_id
             ORDER BY c.is_published DESC, c.title ASC'
        )->fetchAll();
        foreach ($rows as &$r) {
            $r['enrolled'] = (int)$r['enrolled'];
            $r['eligible'] = $eligible;
            $r['missing']  = max(0, $eligible - (int)$r['enrolled']);
            $r['coverage'] = $eligible > 0 ? round((int)$r['enrolled'] / $eligible * 100, 1) : null;
            $r['low']      = $eligible > 0 && ((int)$r['enrolled'] / $eligible) < 0.25;
        }
        unset($r);
        return ['eligible' => $eligible, 'courses' => $rows];
    } catch (Throwable $e) {
        return ['eligible' => 0, 'courses' => []];
    }
}

/**
 * PHASE 2 — idempotent bulk enrollment (explicit administrator action only).
 *
 * Enrols every eligible, consented, active learner into ONE published course
 * ($courseId > 0) or ALL published courses ($courseId = 0) that they are not
 * already enrolled in. INSERT IGNORE against the existing
 * UNIQUE(course_id, user_id) key makes repeat runs no-ops, and eligibility,
 * consent, publication state and enrollment limits are all re-checked here —
 * never trusted from the browser. Returns ['courses','inserted','skipped','errors'].
 * Callers MUST be admin-only + CSRF protected.
 */
function ymdepBulkEnroll(int $courseId = 0): array {
    $summary = ['courses' => 0, 'inserted' => 0, 'skipped' => 0, 'errors' => []];
    try {
        if ($courseId > 0) {
            $s = db()->prepare('SELECT id, enrollment_limit FROM courses WHERE id = ? AND is_published = 1');
            $s->execute([$courseId]);
            $courses = $s->fetchAll();
        } else {
            $courses = db()->query('SELECT id, enrollment_limit FROM courses WHERE is_published = 1')->fetchAll();
        }
        if (!$courses) {
            $summary['errors'][] = 'No published courses to enrol participants into.';
            return $summary;
        }

        $s = db()->query(
            "SELECT u.id FROM users u
             WHERE u.role_id IN (SELECT id FROM roles WHERE slug IN ('participant','volunteer'))
               AND u.is_active = 1
               AND u.terms_accepted_at IS NOT NULL
               AND u.media_consent = 1"
        );
        $learners = $s->fetchAll(PDO::FETCH_COLUMN);
        if (!$learners) {
            $summary['errors'][] = 'No eligible consented participants found.';
            return $summary;
        }

        $ins = db()->prepare('INSERT IGNORE INTO course_enrollments (course_id, user_id, status) VALUES (?, ?, "active")');
        $cnt = db()->prepare('SELECT COUNT(*) FROM course_enrollments WHERE course_id = ? AND status <> "dropped"');

        foreach ($courses as $c) {
            $summary['courses']++;
            $cid = (int)$c['id'];
            $max = $c['enrollment_limit'] !== null ? (int)$c['enrollment_limit'] : PHP_INT_MAX;
            $cnt->execute([$cid]);
            $room = max(0, $max - (int)$cnt->fetchColumn());

            foreach ($learners as $uid) {
                if ($room <= 0) { $summary['skipped']++; continue; }
                $ins->execute([$cid, (int)$uid]);
                if ($ins->rowCount() > 0) { $summary['inserted']++; $room--; }
                else { $summary['skipped']++; } // already enrolled → idempotent no-op
            }
        }
        return $summary;
    } catch (Throwable $e) {
        error_log('ymdepBulkEnroll: ' . $e->getMessage());
        $summary['errors'][] = 'Bulk enrollment failed before completing. No data was lost — please retry.';
        return $summary;
    }
}

// ── Slug generator ────────────────────────────────────────
function makeSlug(string $text): string {
    $text = strtolower(trim($text));
    $text = preg_replace('/[^a-z0-9\s-]/', '', $text);
    $text = preg_replace('/[\s-]+/', '-', $text);
    return trim($text, '-');
}

// ── Assessment levels ─────────────────────────────────────
// A participant's level is derived from an assessment percentage
// against the configurable participant_levels table (highest
// matching threshold wins). Returns the level row or null.
function getParticipantLevel(?float $percentage): ?array {
    if ($percentage === null) return null;
    try {
        $stmt = db()->prepare('SELECT * FROM participant_levels
                               WHERE is_active = 1 AND min_percentage <= ?
                               ORDER BY min_percentage DESC LIMIT 1');
        $stmt->execute([(float)$percentage]);
        return $stmt->fetch() ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function participantLevelName(?float $percentage): string {
    $level = getParticipantLevel($percentage);
    return $level ? $level['name'] : 'Not assessed';
}

// ── Safe external links (partners, etc.) ──────────────────
// Only http/https URLs may be used as clickable external links.
// Returns '' for anything else (javascript:, data:, ftp:, ...).
function safeExternalUrl(?string $url): string {
    $url = trim((string)($url ?? ''));
    if ($url === '') return '';
    $parts = parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) return '';
    $scheme = strtolower($parts['scheme']);
    return in_array($scheme, ['http', 'https'], true) ? $url : '';
}

// ── Uploads ───────────────────────────────────────────────
/** Real maximum upload size this server will accept for one file (bytes). */
function maxUploadBytes(): int {
    $toBytes = static function (string $v): int {
        $v = trim($v);
        if ($v === '' || $v === '-1') return 0;
        $unit = strtolower(substr($v, -1));
        $num  = (float)$v;
        return (int)match ($unit) {
            'g' => $num * 1024 * 1024 * 1024,
            'm' => $num * 1024 * 1024,
            'k' => $num * 1024,
            default => (float)$v,
        };
    };
    $limits = array_filter([
        $toBytes((string)ini_get('upload_max_filesize')),
        $toBytes((string)ini_get('post_max_size')),
    ]);
    $server = $limits ? min($limits) : MAX_UPLOAD_MB * 1024 * 1024;
    return max(1, min($server, MAX_UPLOAD_MB * 1024 * 1024));
}

/** Human readable effective upload limit, e.g. "10 MB". */
function effectiveUploadLimitLabel(): string {
    return formatFileSize(maxUploadBytes());
}

function ensureDirectory(string $dir): bool {
    return is_dir($dir) || @mkdir($dir, 0755, true);
}

/**
 * Hardened file upload: validates size/MIME/extension, refuses executable
 * names, stores the file under a random name and returns the path relative to
 * /uploads (e.g. "courses/20260915_ab12.pdf") or null. $error gets the reason.
 */
function safeUploadFile(array $file, string $subDir, array $allowedExt, array $allowedMime, ?string &$error = null): ?string {
    $error = null;
    if (!isset($file['error']) || (int)$file['error'] === UPLOAD_ERR_NO_FILE) {
        $error = 'No file was selected.';
        return null;
    }
    if ((int)$file['error'] !== UPLOAD_ERR_OK) {
        $error = match ((int)$file['error']) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than this server allows (' . effectiveUploadLimitLabel() . ' per file). Please choose a smaller file.',
            UPLOAD_ERR_PARTIAL   => 'The upload was interrupted. Please try again.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'The server could not store the upload (temporary folder unavailable).',
            default => 'Upload failed (code ' . (int)$file['error'] . ').',
        };
        return null;
    }
    if ((int)$file['size'] <= 0) {
        $error = 'The file appears to be empty.';
        return null;
    }
    if ((int)$file['size'] > maxUploadBytes()) {
        $error = 'The file is larger than this hosting environment allows (' . effectiveUploadLimitLabel() . ' per file, detected from the server configuration). Please choose a smaller file.';
        return null;
    }
    $originalExt = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    if (!in_array($originalExt, $allowedExt, true)) {
        $error = 'File type .' . $originalExt . ' is not allowed for learning materials.';
        return null;
    }
    $mime = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) { $mime = (string)finfo_file($finfo, $file['tmp_name']); finfo_close($finfo); }
    }
    if ($mime === '' && function_exists('mime_content_type')) {
        $mime = (string)@mime_content_type($file['tmp_name']);
    }
    if ($mime !== '' && $allowedMime && !in_array($mime, $allowedMime, true)) {
        $error = 'The file content (' . $mime . ') does not match an allowed document, image or media format.';
        return null;
    }
    // Never allow anything the web server could execute.
    $parts = array_map('strtolower', explode('.', basename((string)$file['name'])));
    foreach (['php','php3','php4','php5','php7','php8','phtml','phtm','phar','shtml','cgi','pl','py','sh','exe','bat','cmd','com','jsp','asp','aspx','htaccess'] as $bad) {
        if (in_array($bad, $parts, true)) {
            $error = 'Executable files are not allowed.';
            return null;
        }
    }
    $dir = UPLOAD_PATH . $subDir . '/';
    if (!ensureDirectory($dir)) {
        $error = 'The upload folder could not be created on the server.';
        return null;
    }
    $filename = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $originalExt;
    if (!move_uploaded_file($file['tmp_name'], $dir . $filename)) {
        $error = 'The file could not be moved into the upload folder. Please try again.';
        return null;
    }
    @chmod($dir . $filename, 0644);
    return $subDir . '/' . $filename;
}

/** Extension + MIME whitelists for course learning / teaching materials. */
function learningMaterialTypes(): array {
    return [
        'ext'  => ['jpg','jpeg','png','gif','webp','pdf','doc','docx','ppt','pptx','xls','xlsx','txt','mp4','webm','mov','mp3','m4a'],
        'mime' => [
            'image/jpeg','image/png','image/gif','image/webp',
            'application/pdf','application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'text/plain','video/mp4','video/webm','video/quicktime',
            'audio/mpeg','audio/mp4','audio/x-m4a','application/octet-stream',
        ],
    ];
}

// ── Course progress / status (real database values) ───────
/**
 * COMPLETION RULES (single source of truth for progress, dashboard and the
 * reconcile pass):
 *
 *   1. Every required lesson/chapter (course_lessons) must have a real
 *      course_lesson_progress row with completed_at set — opening a page is
 *      NOT completion.
 *   2. When the course has a post-test it must be SUBMITTED and FINALIZED
 *      (no written answer still awaiting marking). A post-test awaiting
 *      marking does NOT complete the course.
 *   3. A pre-test alone NEVER completes a course. A course with neither
 *      lessons nor a post-test cannot be completed (nothing verifiable).
 *   4. A course with lessons but no post-test completes when all lessons are
 *      completed.
 */
function courseCompletionState(int $courseId, int $userId): array {
    $state = [
        'lessons_total' => 0, 'lessons_done' => 0,
        'tests_total' => 0, 'tests_done' => 0,
        'has_pre' => false, 'pre_submitted' => false,
        'has_post' => false, 'post_submitted' => false,
        'post_pending_marking' => 0, 'post_finalized' => false,
        'can_complete' => false, 'remaining' => [],
    ];
    try {
        $stmt = db()->prepare('SELECT COUNT(*) FROM course_lessons WHERE course_id = ?');
        $stmt->execute([$courseId]);
        $state['lessons_total'] = (int)$stmt->fetchColumn();

        $stmt = db()->prepare(
            'SELECT COUNT(*) FROM course_lesson_progress clp
             JOIN course_lessons cl ON cl.id = clp.lesson_id AND cl.course_id = clp.course_id
             WHERE clp.course_id = ? AND clp.user_id = ? AND clp.completed_at IS NOT NULL'
        );
        $stmt->execute([$courseId, $userId]);
        $state['lessons_done'] = (int)$stmt->fetchColumn();

        $stmt = db()->prepare('SELECT id, test_type FROM tests WHERE course_id = ? AND is_active = 1');
        $stmt->execute([$courseId]);
        $tests = $stmt->fetchAll();
        $state['tests_total'] = count($tests);

        foreach ($tests as $t) {
            $tid = (int)$t['id'];
            $s2  = db()->prepare(
                'SELECT id FROM test_attempts WHERE test_id = ? AND user_id = ? AND status = "graded"
                 ORDER BY submitted_at DESC LIMIT 1'
            );
            $s2->execute([$tid, $userId]);
            $att = $s2->fetch();
            $submitted = (bool)$att;

            if ($t['test_type'] === 'pre_test') {
                $state['has_pre'] = true;
                $state['pre_submitted'] = $state['pre_submitted'] || $submitted;
                if ($submitted) $state['tests_done']++;
            } elseif ($t['test_type'] === 'post_test') {
                $state['has_post'] = true;
                $state['post_submitted'] = $state['post_submitted'] || $submitted;
                if ($submitted) {
                    $s3 = db()->prepare(
                        'SELECT COUNT(*) FROM test_responses tr
                         JOIN test_questions tq ON tq.id = tr.question_id
                         WHERE tr.attempt_id = ? AND tq.question_type IN ("short_answer","long_answer")
                           AND tr.points_earned IS NULL'
                    );
                    $s3->execute([(int)$att['id']]);
                    $pending = (int)$s3->fetchColumn();
                    $state['post_pending_marking'] += $pending;
                    // The post-test counts as a finished activity only when
                    // FINALIZED (objective-only tests finalize at submission).
                    if ($pending === 0) {
                        $state['tests_done']++;
                        $state['post_finalized'] = true;
                    }
                }
            }
        }

        // Completion verdict
        if ($state['lessons_total'] > 0) {
            $contentDone = $state['lessons_done'] >= $state['lessons_total'];
        } else {
            // No lesson rows: content is verifiable only via a post-test.
            $contentDone = $state['has_post'];
        }
        if ($state['has_post']) {
            $state['can_complete'] = $contentDone && $state['post_submitted'] && $state['post_finalized'];
        } else {
            // No post-test → lessons are the requirement. A course with neither
            // lessons nor a post-test (pre-test only) can never complete.
            $state['can_complete'] = $state['lessons_total'] > 0 && $contentDone;
        }

        // Human-readable remaining activities
        if ($state['lessons_total'] > 0 && $state['lessons_done'] < $state['lessons_total']) {
            $state['remaining'][] = 'Course chapters: ' . (int)$state['lessons_done']
                . ' of ' . (int)$state['lessons_total'] . ' completed';
        }
        if ($state['has_pre'] && !$state['pre_submitted']) {
            $state['remaining'][] = 'Take the pre-test';
        }
        if ($state['has_post']) {
            if (!$state['post_submitted']) {
                $state['remaining'][] = 'Take the post-test';
            } elseif ($state['post_pending_marking'] > 0) {
                $state['remaining'][] = 'Facilitator marking of your written answers ('
                    . (int)$state['post_pending_marking'] . ' pending)';
            }
        }
        if (!$state['has_post'] && $state['lessons_total'] === 0) {
            $state['remaining'][] = 'No completed activities are recorded for this course yet';
        }
    } catch (Throwable $e) {
        error_log('courseCompletionState error: ' . $e->getMessage());
    }
    return $state;
}

/**
 * Reconcile ONE stored enrollment with the real completion rules.
 *
 * The enrollment row is DERIVED state, so it is always rewritten from the
 * evidence in the database:
 *
 *   - the course genuinely satisfies the rules  → status = 'completed'
 *     and completed_at is stamped (only once).
 *   - the course does NOT satisfy the rules    → status falls back to
 *     'active' and completed_at is cleared, so a wrongly stored "completed"
 *     can never survive (the change is reversible).
 *
 * Rows with status = 'dropped' are never touched, and NO attempt, mark or
 * lesson-progress row is ever modified by this function. It is idempotent:
 * running it twice produces the same result.
 *
 * @return bool true when the stored enrollment was actually changed
 */
function syncCourseCompletion(int $courseId, int $userId): bool {
    if ($courseId <= 0 || $userId <= 0) return false;
    try {
        $stmt = db()->prepare(
            'SELECT id, status, completed_at FROM course_enrollments
             WHERE course_id = ? AND user_id = ? LIMIT 1'
        );
        $stmt->execute([$courseId, $userId]);
        $enroll = $stmt->fetch();
        if (!$enroll) return false;                       // nothing to reconcile

        $status = (string)$enroll['status'];
        if ($status === 'dropped') return false;          // never re-activate

        $state = courseCompletionState($courseId, $userId);
        $canComplete = !empty($state['can_complete']);
        $changed = false;

        if ($canComplete) {
            if ($status !== 'completed' || empty($enroll['completed_at'])) {
                db()->prepare(
                    'UPDATE course_enrollments
                     SET status = "completed", completed_at = COALESCE(completed_at, NOW())
                     WHERE id = ?'
                )->execute([(int)$enroll['id']]);
                $changed = true;
                logActivity('course_completed', 'Course #' . $courseId . ' completed', $userId);
            }
        } elseif ($status === 'completed' || !empty($enroll['completed_at'])) {
            // The stored "completed" flag is not backed by the evidence any more
            // (e.g. a chapter was reset) — revert it instead of lying.
            db()->prepare(
                'UPDATE course_enrollments SET status = "active", completed_at = NULL WHERE id = ?'
            )->execute([(int)$enroll['id']]);
            $changed = true;
            logActivity('course_reopened', 'Course #' . $courseId . ' completion reverted — requirements no longer met', $userId);
        }
        return $changed;
    } catch (Throwable $e) {
        error_log('syncCourseCompletion error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Real, database-driven course status for a participant.
 *  - completed  : ONLY when the stored enrollment really satisfies the
 *                 completion rules (synced first — a graded post-test alone
 *                 or a pending-marking attempt never means completed)
 *  - in_progress: enrolled, or any test attempt/lesson progress exists
 *  - not_started: no enrollment and no activity
 */
function courseStatusForUser(int $courseId, int $userId): array {
    $status = 'not_started';
    try {
        // Reconcile derived status with the real rules before reporting it.
        syncCourseCompletion($courseId, $userId);

        $stmt = db()->prepare('SELECT status, completed_at FROM course_enrollments WHERE course_id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$courseId, $userId]);
        $enroll = $stmt->fetch();

        $stmt = db()->prepare('SELECT COUNT(*) FROM test_attempts ta JOIN tests t ON ta.test_id = t.id
                               WHERE t.course_id = ? AND ta.user_id = ?');
        $stmt->execute([$courseId, $userId]);
        $anyAttempt = (int)$stmt->fetchColumn();

        if ($enroll && ($enroll['status'] === 'completed' || !empty($enroll['completed_at']))) {
            $status = 'completed';
        } elseif ($enroll || $anyAttempt > 0) {
            $status = 'in_progress';
        }
    } catch (Throwable $e) {
        $status = 'not_started';
    }
    return match ($status) {
        'completed'   => ['status' => 'completed',   'label' => 'Completed',   'color' => '#2E75B6', 'css' => 'status-completed'],
        'in_progress' => ['status' => 'in_progress', 'label' => 'In Progress', 'color' => '#2E8B57', 'css' => 'status-progress'],
        default       => ['status' => 'not_started', 'label' => 'Not Started', 'color' => '#C0392B', 'css' => 'status-not-started'],
    };
}

/**
 * Legacy helper kept for compatibility. It NO LONGER force-completes a
 * course: completion is decided by syncCourseCompletion() against the real
 * rules (chapters done + post-test submitted AND finalized).
 *
 * @return bool true only when the course genuinely satisfies the rules
 */
function markCourseCompleted(int $courseId, int $userId, ?float $scorePercent = null, ?int $attemptId = null): bool {
    try {
        syncCourseCompletion($courseId, $userId);
        $stmt = db()->prepare('SELECT status FROM course_enrollments WHERE course_id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$courseId, $userId]);
        return (string)$stmt->fetchColumn() === 'completed';
    } catch (Throwable $e) {
        error_log('markCourseCompleted error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Reconcile EVERY stored enrollment against the completion rules.
 *
 * Applies the corrected calculation to EXISTING records (spec §5.3): it only
 * rewrites the derived enrollment status — attempts, marks, lesson progress
 * and history are never touched. Idempotent: running it twice is a no-op.
 *
 * @return array{checked:int,changed:int}
 */
function ymdepReconcileCourseCompletions(): array {
    $out = ['checked' => 0, 'changed' => 0];
    try {
        $rows = db()->query(
            'SELECT DISTINCT course_id, user_id FROM course_enrollments WHERE status <> "dropped"'
        )->fetchAll();
        foreach ($rows as $r) {
            $out['checked']++;
            if (syncCourseCompletion((int)$r['course_id'], (int)$r['user_id'])) {
                $out['changed']++;
            }
        }
    } catch (Throwable $e) {
        error_log('ymdepReconcileCourseCompletions: ' . $e->getMessage());
    }
    return $out;
}

// ═════════════════════════════════════════════════════════════
// VERIFICATION-EMAIL RESEND COOLDOWN (per email address)
// ═════════════════════════════════════════════════════════════

/**
 * Make sure users.verify_email_sent_at exists.
 *
 * The column is also added by database/ymdep.sql, but that file only runs when
 * the database is imported. This guard is NON-DESTRUCTIVE (it only ever adds a
 * nullable column, never alters or drops data) so the cooldown works on the
 * live site immediately after uploading the files, with no manual SQL step.
 */
function ymdepEnsureVerifySentAtColumn(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $pdo = db();
        $cols = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'verify_email_sent_at'")->fetchAll();
        if (empty($cols)) {
            $pdo->exec("ALTER TABLE `users`
                        ADD COLUMN `verify_email_sent_at` DATETIME DEFAULT NULL
                        COMMENT 'When the last verification email was sent (resend cooldown)'
                        AFTER `email_verify_expires`");
        }
        $idx = $pdo->query("SHOW INDEX FROM `users` WHERE Key_name = 'idx_verify_sent_at'")->fetchAll();
        if (empty($idx)) {
            // Index is a pure optimisation — safe to skip if the account lacks
            // ALTER privileges, so a failure here must not disable the feature.
            try { $pdo->exec("ALTER TABLE `users` ADD KEY `idx_verify_sent_at` (`verify_email_sent_at`)"); }
            catch (Throwable $e) { error_log('YMDEP: could not add verify_sent_at index: ' . $e->getMessage()); }
        }
        $ok = true;
    } catch (Throwable $e) {
        error_log('YMDEP: verify_email_sent_at unavailable: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/**
 * Hourly resend ceiling — the anti-abuse half of the resend protection.
 *
 * The cooldown above stops a user from hammering the button. This stops a
 * scripted client from spreading requests out over time and still flooding the
 * mailbox (and, more importantly, from making YMDEP look like a spam source to
 * Gmail, which is what gets the sender throttled or blocked).
 *
 * The counter is read from the email_queue itself — no new table, no new
 * column, no extra migration. It counts this user's verification emails that
 * were actually created in the last hour, which is exactly the thing to limit.
 *
 * @return int seconds the user must still wait (0 = may send now)
 */
function ymdepVerifyResendHourlyWaitSeconds(?int $userId): int {
    if ($userId === null || $userId <= 0) return 0;
    $limit = defined('RESEND_HOURLY_MAX') ? (int)RESEND_HOURLY_MAX : 5;
    if ($limit <= 0) return 0;
    try {
        require_once __DIR__ . '/email_queue.php';
        if (!ymdep_email_queue_ready()) return 0;
        // ONLY count emails that were actually accepted by the mail server.
        //
        // WHY: this used to count EVERY verification row, including rows that
        // had already been marked 'failed'. A user whose mail was failing (bad
        // App Password, blocked port, SMTP outage) would therefore burn the
        // whole hourly quota on messages that NEVER reached their inbox, and
        // after 5 attempts be locked out for up to an hour while the page told
        // them "a verification email was already sent to this address". They
        // had in fact received nothing at all — a self-inflicted dead end that
        // looked like the site was deliberately refusing to help them.
        //
        // 'pending', 'processing' and 'sent' are the only states that mean an
        // attempt was genuinely made. 'failed' rows are excluded so a broken
        // mail configuration can NEVER lock a participant out of finishing
        // their registration.
        $stmt = db()->prepare("SELECT COUNT(*) FROM email_queue
                                WHERE user_id = ?
                                  AND email_type = 'verification'
                                  AND status IN ('pending','processing','sent')
                                  AND created_at > (NOW() - INTERVAL 1 HOUR)");
        $stmt->execute([$userId]);
        $count = (int)$stmt->fetchColumn();
        if ($count < $limit) return 0;
        // Find when the oldest email in this window was created; once that one
        // has aged out of the hour the user may send again.
        $stmt2 = db()->prepare("SELECT created_at FROM email_queue
                                 WHERE user_id = ?
                                   AND email_type = 'verification'
                                   AND status IN ('pending','processing','sent')
                                   AND created_at > (NOW() - INTERVAL 1 HOUR)
                                 ORDER BY created_at ASC LIMIT 1");
        $stmt2->execute([$userId]);
        $oldest = $stmt2->fetchColumn();
        if (empty($oldest)) return 0;
        $wait = 3600 - (time() - strtotime((string)$oldest));
        return $wait > 0 ? (int)$wait : 0;
    } catch (Throwable $e) {
        return 0;    // fail open — never lock a legitimate user out
    }
}

/**
 * How many seconds must this email address still wait before another
 * verification email may be requested.
 *
 * Returns 0 when the address may be sent right now. A brand-new visitor who
 * has never requested anything ALWAYS gets 0, so they are never told to wait.
 * The result is hard-capped at RESEND_COOLDOWN_MAX_SECONDS (2 minutes) so the
 * wait can never grow unbounded.
 */
function ymdepVerifyResendWaitSeconds(?int $userId): int {
    if ($userId === null || $userId <= 0) return 0;      // unknown user → never blocked
    if (!ymdepEnsureVerifySentAtColumn()) return 0;      // column missing → never blocked
    $cooldown = (int)RESEND_COOLDOWN_SECONDS;
    $max      = (int)RESEND_COOLDOWN_MAX_SECONDS;
    try {
        $stmt = db()->prepare('SELECT verify_email_sent_at FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $sentAt = $stmt->fetchColumn();
        if (empty($sentAt)) return 0;                    // never requested → send now
        $elapsed = time() - strtotime((string)$sentAt);
        $wait    = $cooldown - $elapsed;
        if ($wait <= 0) return 0;
        return min($wait, $max);                         // never exceed 2 minutes
    } catch (Throwable $e) {
        error_log('YMDEP: verify resend gate error: ' . $e->getMessage());
        return 0;                                         // fail open — never lock a user out
    }
}

/** Stamp "a verification email was just sent" for this account. */
function ymdepMarkVerifyEmailSent(int $userId): void {
    if ($userId <= 0 || !ymdepEnsureVerifySentAtColumn()) return;
    try {
        db()->prepare('UPDATE users SET verify_email_sent_at = NOW() WHERE id = ?')->execute([$userId]);
    } catch (Throwable $e) {
        error_log('YMDEP: could not stamp verify_email_sent_at: ' . $e->getMessage());
    }
}

/**
 * Release the resend cooldown after a send FAILED.
 *
 * WHY THIS EXISTS: the cooldown is stamped BEFORE mailing so that a slow or
 * failing SMTP attempt still cannot be used to hammer the mailbox. That is
 * correct for abuse prevention, but it has an unfair side effect — when the
 * send did not go through, the participant is told to wait even though they
 * received nothing, and the page implies an email is already on its way.
 *
 * The throttle that actually matters is the hourly ceiling above, which only
 * counts rows the mail server genuinely accepted. This function therefore
 * clears the short per-account cooldown on a real failure, so the user can
 * immediately retry instead of being silently stalled, while the anti-abuse
 * protection for repeated successful sends remains untouched.
 */
function ymdepClearVerifyEmailSent(int $userId): void {
    if ($userId <= 0 || !ymdepEnsureVerifySentAtColumn()) return;
    try {
        db()->prepare('UPDATE users SET verify_email_sent_at = NULL WHERE id = ?')->execute([$userId]);
    } catch (Throwable $e) {
        error_log('YMDEP: could not clear verify_email_sent_at: ' . $e->getMessage());
    }
}

// ═════════════════════════════════════════════════════════════════════════════
// PASSWORD-RESET RATE LIMITING (per address, stored server-side)
// ═════════════════════════════════════════════════════════════════════════════

/**
 * Seconds this address must still wait before another reset email.
 *
 * WHY THIS REPLACES THE SESSION COUNTER
 * The page used to count requests in $_SESSION and print "wait 15 minutes",
 * but it never compared the stored timestamp — so the count never reset. Five
 * requests in one browser session locked the user out FOREVER, and clearing
 * cookies reset the counter entirely, so the limit protected nobody.
 *
 * The cooldown is derived from the email queue, which is already where reset
 * emails are recorded, so there is no new table and no new column.
 *
 * It counts only messages the mail server actually ACCEPTED ('pending',
 * 'processing', 'sent'). A failed attempt never reached the inbox, so it must
 * not make a legitimate user wait — otherwise a broken mail configuration
 * becomes a self-inflicted lockout for everybody trying to recover an account.
 *
 * @return int seconds remaining (0 = may send now)
 */
function ymdepResetCooldownSeconds(?string $email): int {
    $email = strtolower(trim((string)$email));
    if ($email === '' || $email === 'n/a') return 0;

    $cooldown = defined('RESET_COOLDOWN_SECONDS') ? (int)RESET_COOLDOWN_SECONDS : 60;
    if ($cooldown <= 0) return 0;

    try {
        require_once __DIR__ . '/email_queue.php';
        if (!ymdep_email_queue_ready()) return 0;

        // TIMESTAMPDIFF against MySQL's own NOW() keeps the wait on ONE clock.
        // The queue timestamps are written by MySQL, while PHP runs Africa/Kigali
        // (UTC+2) — comparing them in PHP is what previously made every wait look
        // far longer than intended.
        $stmt = db()->prepare("SELECT TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) AS age
                                 FROM email_queue
                                WHERE recipient_email = ?
                                  AND email_type = 'password_reset'
                                  AND status IN ('pending','processing','sent')");
        $stmt->execute([$email]);
        $age = $stmt->fetchColumn();
        if ($age === false || $age === null) return 0;   // never sent one → send now

        $wait = $cooldown - (int)$age;
        return $wait > 0 ? $wait : 0;
    } catch (Throwable $e) {
        error_log('YMDEP: reset cooldown check failed: ' . $e->getMessage());
        return 0;                                         // fail open — never lock anyone out
    }
}

/**
 * Hourly ceiling on reset emails for one address (anti-abuse).
 *
 * As with the cooldown, only messages the mail server actually accepted are
 * counted, so a broken configuration can never lock a user out of recovering
 * their own account.
 *
 * @return int seconds remaining (0 = may send now)
 */
function ymdepResetHourlyWaitSeconds(?string $email): int {
    $email = strtolower(trim((string)$email));
    if ($email === '' || $email === 'n/a') return 0;

    $limit = defined('RESET_HOURLY_MAX') ? (int)RESET_HOURLY_MAX : 5;
    if ($limit <= 0) return 0;

    try {
        require_once __DIR__ . '/email_queue.php';
        if (!ymdep_email_queue_ready()) return 0;

        $stmt = db()->prepare("SELECT COUNT(*) AS c,
                                      COALESCE(MIN(created_at), NOW()) AS oldest
                                 FROM email_queue
                                WHERE recipient_email = ?
                                  AND email_type = 'password_reset'
                                  AND status IN ('pending','processing','sent')
                                  AND created_at > (NOW() - INTERVAL 1 HOUR)");
        $stmt->execute([$email]);
        $row = $stmt->fetch();
        if (!$row || (int)$row['c'] < $limit) return 0;

        $ageStmt = db()->prepare('SELECT TIMESTAMPDIFF(SECOND, ?, NOW())');
        $ageStmt->execute([$row['oldest']]);
        $age = (int)$ageStmt->fetchColumn();

        $wait = $age > 0 ? (3600 - $age) : 0;
        return $wait > 0 ? $wait : 0;
    } catch (Throwable $e) {
        return 0;                                         // fail open
    }
}

// ═════════════════════════════════════════════════════════════
// CONTENT MANAGEMENT — shared rules for blog articles + resources
// ═════════════════════════════════════════════════════════════

/**
 * Roles allowed to manage the public-facing content (blog + resources).
 * These are exactly the existing YMDEP role slugs — no second role system.
 *   • reviewer = may approve/reject other people's content (admin + mentor)
 *   • author   = may create content and submit it for review (everyone above)
 */
function contentCanAuthor(array $u): bool {
    return in_array($u['role_slug'] ?? '', ['super_admin','director','dept_manager','facilitator','mentor'], true);
}
function contentIsReviewer(array $u): bool {
    return in_array($u['role_slug'] ?? '', ['super_admin','director','dept_manager','mentor'], true);
}

/**
 * May $actor edit/delete $row?
 *
 * RULES (matching the YMDEP content policy):
 *  • Admin / director / dept manager → may edit or delete ANY content.
 *  • Mentor                       → may edit or delete ANY content.
 *  • Facilitator                  → may ONLY edit/delete content they uploaded
 *                                    themselves. They can never touch content
 *                                    written by an admin or a mentor.
 *
 * A facilitator's own content is still limited to their own program, which is
 * enforced separately by contentFacilitatorDepartment().
 */
function contentCanEdit(array $actor, array $row): bool {
    if (contentIsReviewer($actor)) return true;
    if (($actor['role_slug'] ?? '') === 'facilitator') {
        return (int)($row['author_id'] ?? $row['uploader_id'] ?? 0) === (int)$actor['id'];
    }
    return false;
}

/**
 * The department a facilitator is allowed to publish inside: their
 * facilitator_field_id when set, otherwise their own department_id.
 * Returns null for roles that are not department-scoped.
 */
function contentFacilitatorDepartment(array $u): ?int {
    if (($u['role_slug'] ?? '') !== 'facilitator') return null;
    $id = (int)($u['facilitator_field_id'] ?? 0);
    if ($id <= 0) $id = (int)($u['department_id'] ?? 0);
    return $id > 0 ? $id : null;
}

/**
 * Guard used by every content mutation endpoint. Returns true when the
 * request is allowed, otherwise it has already sent 403 and exited.
 */
function contentRequireAuthor(): array {
    $u = currentUser();
    if (!contentCanAuthor($u)) {
        error_log('YMDEP content: blocked non-author by user ' . (int)($u['id'] ?? 0));
        http_response_code(403);
        include __DIR__ . '/403.php';
        exit;
    }
    return $u;
}

/**
 * Marker key in `settings` recording that the approval columns are installed.
 */
function contentApprovalSchemaMarker(): string {
    // v2 adds the blog media columns (media_path / media_type). Bumping the key
    // means an installation that already ran v1 is checked again ONCE, so the
    // media columns are added even though the old marker said "finished".
    // ensureContentApprovalColumns() only ever ADDs missing columns, so this is
    // safe to re-run and never touches existing rows.
    return 'content_approval_schema_v2';
}

function contentApprovalReadMarker(): ?string {
    try {
        $stmt = db()->prepare('SELECT `value` FROM `settings` WHERE `key` = ? LIMIT 1');
        $stmt->execute([contentApprovalSchemaMarker()]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (string)$v;
    } catch (Throwable $e) {
        return null;   // no settings table yet
    }
}

function contentApprovalWriteMarker(string $value): void {
    try {
        db()->prepare(
            'INSERT INTO `settings` (`key`, `value`) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
        )->execute([contentApprovalSchemaMarker(), $value]);
    } catch (Throwable $e) {
        error_log('contentApprovalWriteMarker: ' . $e->getMessage());
    }
}

/**
 * Add the approval columns to an installation created before the workflow
 * existed. Non-destructive: only ever ADDS nullable/enum columns with a safe
 * default, so nothing already public disappears.
 *
 * PERFORMANCE (important on InfinityFree shared hosting):
 *   This used to run SHOW TABLES + SHOW COLUMNS + up to ten ALTER TABLE
 *   statements on EVERY public page load (the blog, the resources page, the
 *   resource download endpoint and both admin content screens all call it).
 *   On shared hosting that DDL can exceed max_execution_time, which the server
 *   reports as a bare HTTP 500 — the blog page in particular became unusable.
 *
 *   It now follows the exact same pattern as ensureLiveSessionSchema():
 *     1. ONE cheap indexed SELECT against `settings`. When the marker is present
 *        the function returns immediately and issues no DDL at all, so the
 *        normal cost of a page load is a single lookup.
 *     2. The DDL runs only when the marker is missing (first load after deploy),
 *        one statement at a time, each inside its own try/catch.
 */
function ensureContentApprovalColumns(): void {
    static $done = false;
    if ($done) return;

    // Fast path: already installed on this installation.
    if (contentApprovalReadMarker() === '1') {
        $done = true;
        return;
    }

    $done = true;
    $specs = [
        'resources' => [
            'approval_status' => "ENUM('draft','pending','approved','rejected') NOT NULL DEFAULT 'approved'",
            'department_id'   => 'TINYINT UNSIGNED DEFAULT NULL',
            'approved_by'     => 'INT UNSIGNED DEFAULT NULL',
            'approved_at'     => 'DATETIME DEFAULT NULL',
            'review_note'     => 'VARCHAR(500) DEFAULT NULL',
        ],
        'blog_posts' => [
            'approval_status' => "ENUM('draft','pending','approved','rejected') NOT NULL DEFAULT 'approved'",
            'department_id'   => 'TINYINT UNSIGNED DEFAULT NULL',
            'approved_by'     => 'INT UNSIGNED DEFAULT NULL',
            'approved_at'     => 'DATETIME DEFAULT NULL',
            'review_note'     => 'VARCHAR(500) DEFAULT NULL',
            // Optional video for the article body (a photo uses featured_image).
            'media_path'      => 'VARCHAR(255) DEFAULT NULL',
            'media_type'      => 'VARCHAR(80) DEFAULT NULL',
        ],
    ];
    try {
        $pdo = db();
        $allOk = true;
        foreach ($specs as $table => $cols) {
            try {
                $exists = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($table))->fetchColumn();
                if (!$exists) continue;   // table absent — nothing to add
                $have = $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($cols as $col => $def) {
                    if (in_array($col, $have, true)) continue;
                    try {
                        $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
                    } catch (Throwable $e) {
                        $allOk = false;
                        error_log('ensureContentApprovalColumns: ' . $table . '.' . $col
                                  . ' - ' . $e->getMessage());
                    }
                }
            } catch (Throwable $e) {
                $allOk = false;
                error_log('ensureContentApprovalColumns: ' . $table . ' - ' . $e->getMessage());
            }
        }
        // Only mark as finished when nothing was refused, so a host that blocks
        // one ALTER is retried on a later request instead of silently skipped.
        contentApprovalWriteMarker($allOk ? '1' : '0');
    } catch (Throwable $e) {
        error_log('ensureContentApprovalColumns: ' . $e->getMessage());
        contentApprovalWriteMarker('0');
    }
}

// ═════════════════════════════════════════════════════════════
// BLOG MEDIA + COMMENTS (used by pages/blog and modules/blog)
// ═════════════════════════════════════════════════════════════

/**
 * Add the optional `event_date` column to blog_posts (non-destructive).
 *
 * The publication date and the event date are different things: published_at
 * records when the article went live, event_date records when the reported
 * activity actually happened. Safe to call on every blog request; the ALTER is
 * attempted only when the column is genuinely missing.
 */
function ensureBlogEventDateColumn(): void {
    static $done = false;
    if ($done) return;
    $done = true;

    try {
        if (tableHasColumn('blog_posts', 'event_date')) return;
        db()->exec("ALTER TABLE `blog_posts` ADD COLUMN `event_date` DATE DEFAULT NULL");
    } catch (Throwable $e) {
        // A host that refuses ALTER simply disables the field; publishing must
        // continue to work without it.
        error_log('ensureBlogEventDateColumn: ' . $e->getMessage());
    }
}

/**
 * Create/repair the blog_gallery_images table (non-destructive).
 *
 * The original gallery code inserted rows before the article existed and
 * ordered by a non-existent `sort_row` column, so galleries silently broke.
 * This helper guarantees the table, the caption column and a working
 * sort_order column exist without touching existing rows or files.
 */
function ensureBlogGallerySchema(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;

    try {
        $pdo = db();
        $pdo->exec("CREATE TABLE IF NOT EXISTS `blog_gallery_images` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `post_id` INT UNSIGNED NOT NULL,
          `file_path` VARCHAR(255) NOT NULL,
          `file_name` VARCHAR(255) NOT NULL,
          `mime_type` VARCHAR(100) DEFAULT NULL,
          `file_size` INT UNSIGNED DEFAULT NULL,
          `caption` VARCHAR(255) DEFAULT NULL,
          `sort_order` INT NOT NULL DEFAULT 0,
          `uploaded_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `post_id` (`post_id`),
          KEY `sort_order` (`sort_order`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Repair installations created from the earlier migration.
        $have = [];
        foreach ($pdo->query('SHOW COLUMNS FROM `blog_gallery_images`')->fetchAll(PDO::FETCH_ASSOC) as $col) {
            $have[strtolower((string)$col['Field'])] = true;
        }
        if (!isset($have['caption'])) {
            try {
                $pdo->exec("ALTER TABLE `blog_gallery_images` ADD COLUMN `caption` VARCHAR(255) DEFAULT NULL AFTER `file_size`");
            } catch (Throwable $e) {
                error_log('ensureBlogGallerySchema caption: ' . $e->getMessage());
            }
        }
        if (!isset($have['sort_order'])) {
            try {
                $pdo->exec("ALTER TABLE `blog_gallery_images` ADD COLUMN `sort_order` INT NOT NULL DEFAULT 0");
            } catch (Throwable $e) {
                error_log('ensureBlogGallerySchema sort_order: ' . $e->getMessage());
            }
        }
        $ok = true;
    } catch (Throwable $e) {
        error_log('ensureBlogGallerySchema: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/**
 * The MIME type to give a blog video/audio file, derived from its extension.
 * A browser needs a real type (audio/mpeg, video/mp4, …); "audio/mp3" or
 * "video/mov" are not valid and make the player refuse to play the file.
 */
function blogMediaMime(?string $path): string {
    $ext = strtolower((string)pathinfo((string)$path, PATHINFO_EXTENSION));
    return match ($ext) {
        'mp4', 'm4v' => 'video/mp4',
        'webm'       => 'video/webm',
        'mov'        => 'video/quicktime',
        'ogv'        => 'video/ogg',
        'ogg'        => 'video/ogg',
        'mp3'        => 'audio/mpeg',
        'm4a'        => 'audio/mp4',
        'aac'        => 'audio/aac',
        'wav'        => 'audio/wav',
        'flac'       => 'audio/flac',
        default      => '',
    };
}

function blogMediaIsAudio(?string $mime): bool {
    return strpos((string)$mime, 'audio/') === 0;
}

/**
 * Effective ceiling for a blog photo/video/audio upload, in MB.
 *
 * The application never imposes a small "MB" limit: it accepts up to 900 MB
 * (deliberately below 1 GB) OR whatever the host's php.ini allows, whichever
 * is lower. uploadFileSecure() applies the same rule independently.
 */
function blogUploadLimitMb(): float {
    $app = defined('BLOG_MEDIA_MAX_MB') ? (float)BLOG_MEDIA_MAX_MB : 900.0;
    $mb  = min((float)MAX_UPLOAD_MB, $app, serverUploadLimitMb());
    return $mb > 0 ? $mb : 0.1;
}

/**
 * Create the blog_comments table when it does not exist yet.
 *
 * Existing installations get it automatically on their first blog page load;
 * a host that refuses CREATE TABLE simply disables comments (the public page
 * hides the form) instead of breaking the blog. No foreign keys are used on
 * purpose: shared hosts often reject them, and comments are removed explicitly
 * when an article is deleted.
 *
 * @return bool true when comments can be read and written
 */
function ensureBlogCommentsSchema(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;

    if (tableHasColumn('blog_comments', 'id')) {
        $ok = true;
        return true;
    }

    try {
        db()->exec("CREATE TABLE IF NOT EXISTS `blog_comments` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `post_id` INT UNSIGNED NOT NULL,
          `user_id` INT UNSIGNED DEFAULT NULL,
          `parent_id` INT UNSIGNED DEFAULT NULL,
          `author_name` VARCHAR(120) NOT NULL,
          `author_email` VARCHAR(190) DEFAULT NULL,
          `body` TEXT NOT NULL,
          `status` ENUM('visible','hidden') NOT NULL DEFAULT 'visible',
          `ip_hash` CHAR(64) DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `post_status` (`post_id`,`status`,`created_at`),
          KEY `parent_id` (`parent_id`),
          KEY `user_id` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $ok = tableHasColumn('blog_comments', 'id');
    } catch (Throwable $e) {
        error_log('ensureBlogCommentsSchema: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/**
 * May this staff user moderate (hide/delete/reply to) comments on this article?
 *   • admin / director / dept manager / mentor → any article
 *   • facilitator → articles they wrote, or articles inside their own program
 */
function blogCommentCanModerate(array $u, array $post): bool {
    if (contentIsReviewer($u)) return true;
    if (($u['role_slug'] ?? '') !== 'facilitator') return false;
    if ((int)($post['author_id'] ?? 0) === (int)($u['id'] ?? 0)) return true;
    $dept = contentFacilitatorDepartment($u);
    return $dept !== null && (int)($post['department_id'] ?? 0) === $dept;
}

/** Stable, non-reversible client fingerprint used only for comment rate limits. */
function blogCommentIpHash(): string {
    $ip = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
    if (strpos($ip, ',') !== false) $ip = trim(explode(',', $ip)[0]);
    return hash('sha256', $ip . '|ymdep-blog-comments');
}

/**
 * Reusable "is this article publicly visible?" SQL fragment + params.
 * Respects installations where the approval columns were never installed.
 */
function blogPublicPostWhere(): string {
    $where = "p.status = 'published'";
    if (tableHasColumn('blog_posts', 'approval_status')) {
        $where .= " AND p.approval_status = 'approved'";
    }
    return $where;
}

// ═════════════════════════════════════════════════════════════
// Program Modules & Partner Logo Helpers ═════════════════════════════
function ensureProgramModulesSchema(): void {
    try {
        $pdo = db();
        $pdo->exec("CREATE TABLE IF NOT EXISTS `program_modules` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `pillar` ENUM('digital_literacy','mental_health','financial_literacy') NOT NULL,
          `title` VARCHAR(255) NOT NULL,
          `description` TEXT DEFAULT NULL,
          `sort_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
          `is_active` TINYINT(1) NOT NULL DEFAULT 1,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `pillar_active` (`pillar`,`is_active`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Check if courses has module_id
        $cols = $pdo->query("SHOW COLUMNS FROM `courses` LIKE 'module_id'")->fetchAll();
        if (empty($cols)) {
            $pdo->exec("ALTER TABLE `courses` ADD COLUMN `module_id` INT UNSIGNED DEFAULT NULL AFTER `department_id`, ADD KEY `module_id` (`module_id`)");
        }

        // Check if tests has module_id
        $tcols = $pdo->query("SHOW COLUMNS FROM `tests` LIKE 'module_id'")->fetchAll();
        if (empty($tcols)) {
            $pdo->exec("ALTER TABLE `tests` ADD COLUMN `module_id` INT UNSIGNED DEFAULT NULL AFTER `course_id`, ADD KEY `module_id` (`module_id`)");
        }

        // Check count of program_modules
        $cnt = (int)$pdo->query("SELECT COUNT(*) FROM `program_modules`")->fetchColumn();
        if ($cnt === 0) {
            $seedModules = [
                // Digital Literacy (5)
                ['digital_literacy', 'Applying Digital Literacy and Online Safety in Daily Life', 'Learn how to use digital technologies confidently and responsibly in everyday life, including awareness of online safety.', 1],
                ['digital_literacy', 'Effective Use of AI and Digital Literacy for Personal and Professional Development', 'Discover how AI and digital literacy can support your personal development, education and professional growth.', 2],
                ['digital_literacy', 'Unlocking Youth Online Opportunities', 'Explore freelancing, remote jobs and online opportunities to build a portfolio and earn income.', 3],
                ['digital_literacy', 'Digital Content Creation', 'Learn how to create meaningful digital content — writing, design, video, and social media.', 4],
                ['digital_literacy', 'Online Productivity', 'Master practical digital tools that improve your productivity and collaboration.', 5],

                // Mental Health (10)
                ['mental_health', 'Mental Health Awareness', 'Understand what mental health means and how to recognize signs in yourself and others.', 1],
                ['mental_health', 'Self-Efficacy and Mindset Growth', 'Build belief in your abilities and develop a growth mindset to overcome challenges.', 2],
                ['mental_health', 'Motivation and Goal Setting', 'Set meaningful goals, stay motivated and develop discipline.', 3],
                ['mental_health', 'Abnormal Behaviors and Their Prevention', 'Recognize abnormal behavioral patterns and learn strategies to prevent and address them.', 4],
                ['mental_health', 'Study Skills and Time Management', 'Master effective study techniques and time management that reduce stress.', 5],
                ['mental_health', 'Self-Regulation and Stress Management', 'Develop practical techniques to manage emotions and handle stress.', 6],
                ['mental_health', 'Socio-Emotional Intelligence', 'Strengthen your ability to understand, manage and express emotions socially.', 7],
                ['mental_health', 'Metacognition and Cognitive Dissonance', 'Learn to think about your thinking and develop clearer decision-making.', 8],
                ['mental_health', 'Building a Peer-Supporting System', 'Create and participate in supportive peer networks.', 9],
                ['mental_health', 'Conducting Mental Health Awareness Campaigns', 'Plan and lead mental health awareness campaigns in schools and communities.', 10],

                // Financial Literacy (5)
                ['financial_literacy', 'Personal Budgeting Skills', 'Plan income and expenses with the Three-Jar method: Save, Spend, Give.', 1],
                ['financial_literacy', 'Financial Discipline Habits', 'Build daily habits for financial well-being, saving regularly and tracking spending.', 2],
                ['financial_literacy', 'Youth Savings Groups', 'Collective saving, youth cooperatives and community wealth building.', 3],
                ['financial_literacy', 'Introduction to National Programs Like Ejo Heza', 'Understand Rwanda national savings and social protection programs.', 4],
                ['financial_literacy', 'Unlocking Youth Opportunities Through Creating Different Projects', 'Turn financial knowledge into income-generating projects and community ventures.', 5],
            ];

            $stmt = $pdo->prepare("INSERT INTO `program_modules` (`pillar`, `title`, `description`, `sort_order`, `is_active`) VALUES (?, ?, ?, ?, 1)");
            foreach ($seedModules as $m) {
                $stmt->execute($m);
            }
        }
    } catch (Throwable $e) {
        error_log('ensureProgramModulesSchema error: ' . $e->getMessage());
    }
}

function getProgramModules(?string $pillar = null): array {
    static $ensured = false;
    if (!$ensured) {
        ensureProgramModulesSchema();
        $ensured = true;
    }
    try {
        if ($pillar) {
            $stmt = db()->prepare('SELECT * FROM program_modules WHERE pillar = ? AND is_active = 1 ORDER BY sort_order, id');
            $stmt->execute([$pillar]);
        } else {
            $stmt = db()->query('SELECT * FROM program_modules WHERE is_active = 1 ORDER BY pillar, sort_order, id');
        }
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log('getProgramModules error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Resolve approved partner logo URL, stripping any doubled path segments
 * like uploads/ or partners/, and falling back gracefully to SVG placeholder.
 */
function partnerLogoUrl(?string $logo): string {
    if (!$logo || trim($logo) === '') {
        return APP_URL . '/assets/images/partner-placeholder.svg';
    }
    $clean = trim($logo);
    if (filter_var($clean, FILTER_VALIDATE_URL)) {
        return $clean;
    }
    $clean = ltrim($clean, '/\\');
    while (str_starts_with($clean, 'uploads/')) {
        $clean = substr($clean, 8);
    }
    while (str_starts_with($clean, 'partners/')) {
        $clean = substr($clean, 9);
    }
    $appDir = dirname(__DIR__);
    if (is_file($appDir . '/uploads/partners/' . $clean)) {
        return APP_URL . '/uploads/partners/' . $clean;
    }
    if (is_file($appDir . '/uploads/' . $clean)) {
        return APP_URL . '/uploads/' . $clean;
    }
    return APP_URL . '/uploads/partners/' . $clean;
}

/** 
 * ymdep_tinmce_sanitize — Hardened sanitizer for TinyMCE-formatted HTML. 
 * TinyMCE stores rich-text HTML. This function strips dangerous elements, 
 * attributes, and inline styles before the content is saved to the database 
 * or rendered in public pages. It uses the DOM document because regex-based 
 * HTML sanitization is notoriously unreliable. 
 * @param string $html The raw HTML from TinyMCE (may be empty or null). 
 * @return string Sanitized HTML safe for database storage and public rendering. 
 */
function ymdep_tinmce_sanitize(?string $html): string {
    if ($html === null || trim($html) === '') return '';

    // Load HTML into a DOM document — recover from partial/fragment markup.
    // Note: Do NOT call html_entity_decode() before loadHTML(), because that
    // turns escaped &lt;script&gt; inside code blocks back into raw tags.
    $dom = new DOMDocument('1.0', 'UTF-8');
    $libxmlPrev = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($libxmlPrev);

    // Allowed elements and attributes matching TinyMCE rich formatting
    $validElements = [
        'p'          => ['style', 'class'],
        'div'        => ['style', 'class'],
        'span'       => ['style', 'class'],
        'a'          => ['href', 'target', 'title', 'rel'],
        'h1'         => ['style', 'class'],
        'h2'         => ['style', 'class'],
        'h3'         => ['style', 'class'],
        'h4'         => ['style', 'class'],
        'h5'         => ['style', 'class'],
        'h6'         => ['style', 'class'],
        'strong'     => ['style'],
        'b'          => ['style'],
        'em'         => ['style'],
        'i'          => ['style'],
        'u'          => ['style'],
        's'          => ['style'],
        'strike'     => ['style'],
        'del'        => ['style'],
        'mark'       => ['style'],
        'br'         => ['style'],
        'hr'         => ['style', 'class'],
        'blockquote' => ['style'],
        'pre'        => ['class'],
        'code'       => ['class'],
        'ul'         => ['style', 'type'],
        'ol'         => ['style', 'start', 'type'],
        'li'         => ['style', 'value'],
        'dl'         => [],
        'dt'         => [],
        'dd'         => [],
        'figure'     => ['style', 'class'],
        'figcaption' => ['style', 'class'],
        'table'      => ['border', 'cellpadding', 'cellspacing', 'summary', 'style'],
        'thead'      => ['style'],
        'tbody'      => ['style'],
        'tfoot'      => ['style'],
        'tr'         => ['style'],
        'th'         => ['scope', 'abbr', 'headers', 'colspan', 'rowspan', 'style'],
        'td'         => ['scope', 'abbr', 'headers', 'colspan', 'rowspan', 'style'],
        'img'        => ['src', 'alt', 'width', 'height', 'title', 'style'],
        'video'      => ['src', 'controls', 'autoplay', 'muted', 'loop', 'playsinline', 'preload', 'poster', 'width', 'height', 'style', 'class'],
        'audio'      => ['src', 'controls', 'preload', 'style', 'class'],
        'source'     => ['src', 'type'],
        'iframe'     => ['src', 'title', 'width', 'height', 'allow', 'allowfullscreen', 'frameborder', 'loading', 'style', 'class'],
        'sub'        => [],
        'sup'        => [],
    ];

    $allowedCssProps = [
        'text-align', 'color', 'background-color', 'font-family', 'font-size',
        'font-weight', 'font-style', 'text-decoration', 'line-height',
        'margin', 'margin-left', 'margin-right', 'margin-top', 'margin-bottom',
        'padding', 'padding-left', 'padding-right', 'padding-top', 'padding-bottom',
        'width', 'max-width', 'height', 'border', 'border-collapse', 'border-color',
        'border-width', 'border-style', 'border-radius', 'vertical-align', 'list-style-type',
        'float', 'page-break-before', 'page-break-after', 'break-before', 'break-after',
    ];
    $allowedClasses = ['mce-pagebreak', 'align-left', 'align-center', 'align-right', 'table', 'table-bordered'];

    // Remove dangerous active-content containers completely
    $elementsToRemove = ['script', 'style', 'object', 'embed'];
    foreach ($elementsToRemove as $tag) {
        $xpath = new DOMXPath($dom);
        foreach ($xpath->query("//$tag") as $node) {
            if ($node->parentNode) {
                $node->parentNode->removeChild($node);
            }
        }
    }

    // Keep iframe ONLY for safe YouTube / Vimeo embeds; remove any arbitrary iframe
    $xpathIf = new DOMXPath($dom);
    foreach ($xpathIf->query('//iframe') as $ifNode) {
        $src = html_entity_decode(trim((string)$ifNode->getAttribute('src')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $okEmbed = (bool)preg_match(
            '~^https://(?:www\.)?(?:youtube\.com/embed/|youtube-nocookie\.com/embed/|player\.vimeo\.com/video/)[A-Za-z0-9_\-/?=&.%]+$~i',
            $src
        );
        if (!$okEmbed && $ifNode->parentNode) {
            $ifNode->parentNode->removeChild($ifNode);
        }
    }

    $blockedTags = [
        'form', 'input', 'button', 'select', 'textarea',
        'meta', 'link', 'base', 'svg', 'math',
        'track', 'canvas', 'template', 'noscript', 'title',
    ];
    $allowedTags = array_keys($validElements);
    $xpath = new DOMXPath($dom);
    $allElements = [];
    foreach ($xpath->query('//*') as $node) {
        $allElements[] = $node;
    }
    foreach ($allElements as $node) {
        if (!$node->parentNode) {
            continue;
        }
        $tag = strtolower($node->nodeName);
        if ($tag === 'html' || $tag === 'body') {
            continue;
        }
        // Preserve our outer wrapper div until serialization
        if ($node === $dom->documentElement) {
            continue;
        }
        if (in_array($tag, $blockedTags, true)) {
            $node->parentNode->removeChild($node);
            continue;
        }
        if (!in_array($tag, $allowedTags, true)) {
            while ($node->firstChild) {
                $node->parentNode->insertBefore($node->firstChild, $node);
            }
            $node->parentNode->removeChild($node);
        }
    }

    // Strip on* handlers, validate CSS styles strictly, and whitelist attributes
    $xpath = new DOMXPath($dom);
    foreach ($xpath->query('//*') as $node) {
        if ($node === $dom->documentElement) {
            continue;
        }
        $tag = strtolower($node->nodeName);
        if (!array_key_exists($tag, $validElements)) {
            continue;
        }
        $allowed = $validElements[$tag];
        $attrsToRemove = [];
        foreach ($node->attributes as $attr) {
            $attrName = strtolower($attr->name);
            if (str_starts_with($attrName, 'on') || !in_array($attrName, $allowed, true)) {
                $attrsToRemove[] = $attr->name;
            }
        }
        foreach ($attrsToRemove as $badAttr) {
            $node->removeAttribute($badAttr);
        }

        if ($node->hasAttribute('style')) {
            $rawStyle = $node->getAttribute('style');
            $safeDeclarations = [];
            foreach (explode(';', $rawStyle) as $decl) {
                if (strpos($decl, ':') === false) continue;
                [$prop, $val] = explode(':', $decl, 2);
                $prop = strtolower(trim($prop));
                $val  = trim($val);
                if ($prop === '' || $val === '' || !in_array($prop, $allowedCssProps, true)) {
                    continue;
                }
                if (preg_match('/(?:javascript:|vbscript:|expression\s*\(|url\s*\(|@import|-moz-binding|behavior\s*:|[<>])/i', $val)) {
                    continue;
                }
                $safeDeclarations[] = $prop . ': ' . $val;
            }
            if ($safeDeclarations) {
                $node->setAttribute('style', implode('; ', $safeDeclarations));
            } else {
                $node->removeAttribute('style');
            }
        }

        if ($node->hasAttribute('class')) {
            $parts = preg_split('/\s+/', trim($node->getAttribute('class'))) ?: [];
            $kept = array_values(array_intersect($parts, $allowedClasses));
            if ($kept) {
                $node->setAttribute('class', implode(' ', $kept));
            } else {
                $node->removeAttribute('class');
            }
        }
    }

    // Reject script-bearing URL schemes on links, images, and media elements
    $xpath = new DOMXPath($dom);
    foreach (['a' => 'href', 'img' => 'src', 'video' => 'src', 'video_poster' => 'poster', 'audio' => 'src', 'source' => 'src'] as $key => $attr) {
        $tag = ($key === 'video_poster') ? 'video' : $key;
        foreach ($xpath->query("//{$tag}[@{$attr}]") as $node) {
            $raw   = html_entity_decode(trim($node->getAttribute($attr)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $probe = preg_replace('/[\x00-\x20]+/', '', $raw);
            $scheme = parse_url($probe, PHP_URL_SCHEME);
            $allowedSchemes = $tag === 'a'
                ? ['http', 'https', 'mailto', 'tel']
                : ['http', 'https'];
            $badScheme = (bool)preg_match('/^(?:javascript|vbscript|data):/i', $probe);
            if ($badScheme
                || ($scheme !== null && $scheme !== false
                    && !in_array(strtolower((string)$scheme), $allowedSchemes, true))) {
                $node->removeAttribute($attr);
            } elseif ($tag === 'a' && strtolower($node->getAttribute('target')) === '_blank') {
                $rel = trim($node->getAttribute('rel'));
                $parts = preg_split('/\s+/', strtolower($rel)) ?: [];
                foreach (['noopener', 'noreferrer'] as $need) {
                    if (!in_array($need, $parts, true)) {
                        $rel = trim($rel . ' ' . $need);
                    }
                }
                $node->setAttribute('rel', $rel);
            }
        }
    }

    // Remove empty leaf elements except formatting/table/media/pagebreak elements
    $safeEmpty = ['br', 'hr', 'wbr', 'img', 'td', 'th', 'video', 'audio', 'source', 'iframe'];
    $toRemove = [];
    foreach ($dom->getElementsByTagName('*') as $node) {
        if ($node === $dom->documentElement) continue;
        $tag = strtolower($node->nodeName);
        if (in_array($tag, $safeEmpty, true)) continue;
        if ($tag === 'img' && $node->hasAttribute('class') && str_contains($node->getAttribute('class'), 'mce-pagebreak')) continue;
        $childNodes = [];
        collectChildText($node, $childNodes);
        $hasElementChild = false;
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE) {
                $hasElementChild = true;
                break;
            }
        }
        if (!$childNodes && !$hasElementChild) {
            $toRemove[] = $node;
        }
    }
    foreach ($toRemove as $node) {
        if ($node->parentNode) {
            $node->parentNode->removeChild($node);
        }
    }

    // Extract inner HTML of our outer wrapper div
    $wrapper = $dom->documentElement;
    $sanitized = '';
    if ($wrapper) {
        foreach ($wrapper->childNodes as $child) {
            $sanitized .= $dom->saveHTML($child);
        }
    }

    return trim($sanitized);
}

/** Helper: collect all text child nodes of a DOM node. */
function collectChildText($node, array &$children): void {
    if ($node->nodeType === XML_TEXT_NODE) {
        $text = trim($node->textContent);
        if ($text !== '') $children[] = $text;
        return;
    }
    foreach ($node->childNodes as $child) {
        collectChildText($child, $children);
    }
}

/**
 * Render rich text safely: if content contains HTML markup, pass through
 * ymdep_tinmce_sanitize(); if legacy plain text, preserve line breaks safely.
 */
function renderRichHtml(?string $raw): string {
    $raw = (string)($raw ?? '');
    if (trim($raw) === '') {
        return '';
    }
    if (preg_match('/<[a-z][a-z0-9]*\b[^>]*>/i', $raw)) {
        return '<div class="yei-rich-content">' . ymdep_tinmce_sanitize($raw) . '</div>';
    }
    return nl2br(e($raw));
}

// ── Course content helpers ────────────────────────────────
function getCourseModules(int $courseId): array {
    try {
        $stmt = db()->prepare('SELECT * FROM course_modules WHERE course_id = ? ORDER BY sort_order, id');
        $stmt->execute([$courseId]);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

function getCourseLessons(int $courseId, ?int $moduleId = null): array {
    try {
        if ($moduleId === null) {
            $stmt = db()->prepare('SELECT * FROM course_lessons WHERE course_id = ? ORDER BY module_id, sort_order, id');
            $stmt->execute([$courseId]);
        } else {
            $stmt = db()->prepare('SELECT * FROM course_lessons WHERE course_id = ? AND module_id = ? ORDER BY sort_order, id');
            $stmt->execute([$courseId, $moduleId]);
        }
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/** Course learning materials (resources rows linked to this course). */
function getCourseMaterials(int $courseId): array {
    try {
        $stmt = db()->prepare('SELECT * FROM resources WHERE course_id = ? ORDER BY created_at DESC');
        $stmt->execute([$courseId]);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/** Nice label + icon for a stored resource_type. */
function materialTypeMeta(string $type): array {
    return match ($type) {
        'pdf'                  => ['PDF document', 'fa-file-pdf', '#C0392B'],
        'doc', 'docx'          => ['Word document', 'fa-file-word', '#2E75B6'],
        'ppt', 'pptx'          => ['Presentation', 'fa-file-powerpoint', '#C9971A'],
        'xls', 'xlsx'          => ['Spreadsheet', 'fa-file-excel', '#2E8B57'],
        'image'                => ['Image', 'fa-file-image', '#8e44ad'],
        'video'                => ['Video', 'fa-file-video', '#e67e22'],
        'audio'                => ['Audio', 'fa-file-audio', '#16a085'],
        'link'                 => ['Link', 'fa-link', '#1F3864'],
        default                => ['Document', 'fa-file-lines', '#6c757d'],
    };
}

/** Map an uploaded extension to the resources.resource_type enum value. */
function extensionToResourceType(string $ext): string {
    $ext = strtolower($ext);
    return match (true) {
        $ext === 'pdf' => 'pdf',
        in_array($ext, ['doc','docx'], true) => $ext,
        in_array($ext, ['ppt','pptx'], true) => $ext,
        in_array($ext, ['xls','xlsx'], true) => 'other',
        in_array($ext, ['jpg','jpeg','png','gif','webp'], true) => 'image',
        in_array($ext, ['mp4','webm','mov'], true) => 'video',
        in_array($ext, ['mp3','m4a'], true) => 'audio',
        default => 'other',
    };
}

// ── JSON response ─────────────────────────────────────────
function jsonResponse(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

// ── Course / department isolation helpers ─────────────────
// The department a facilitator may manage. Set at registration and
// stored server-side — never trusted from a browser field.
function canViewCourse(array $user, array $course): bool {
    if (isAdmin($user) || ($user['role_slug'] ?? '') === 'mentor') return true;
    if (($user['role_slug'] ?? '') === 'facilitator') return canManageCourse($course, $user);
    return !empty($course['is_published']);
}

// ── Course progress status (red → green → blue cards) ─────
function courseProgressStatus(int $courseId, int $userId): array {
    // Reconcile the stored enrollment with the real completion rules first so
    // this status can never claim "completed" for an unfinished course.
    syncCourseCompletion($courseId, $userId);
    $row = null;
    try {
        $stmt = db()->prepare('SELECT status, completed_at, enrolled_at FROM course_enrollments WHERE course_id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$courseId, $userId]);
        $row = $stmt->fetch() ?: null;
    } catch (Throwable $e) {}
    if (!$row) {
        return ['key' => 'not_started', 'label' => 'Not started', 'class' => 'progress-not-started'];
    }
    if ($row['status'] === 'completed' && !empty($row['completed_at'])) {
        return ['key' => 'completed', 'label' => 'Completed', 'class' => 'progress-completed'];
    }
    // Real activity = graded test attempt OR opened lesson/material
    $activity = false;
    try {
        $stmt = db()->prepare('SELECT COUNT(*) FROM test_attempts WHERE user_id = ? AND status = "graded"
                                AND test_id IN (SELECT id FROM tests WHERE course_id = ?)');
        $stmt->execute([$userId, $courseId]);
        $activity = (int)$stmt->fetchColumn() > 0;
    } catch (Throwable $e) {}
    if (!$activity) {
        try {
            $stmt = db()->prepare('SELECT COUNT(*) FROM course_lesson_progress WHERE user_id = ? AND course_id = ?');
            $stmt->execute([$userId, $courseId]);
            $activity = (int)$stmt->fetchColumn() > 0;
        } catch (Throwable $e) {}
    }
    return $activity
        ? ['key' => 'in_progress', 'label' => 'In progress', 'class' => 'progress-in-progress']
        : ['key' => 'not_started', 'label' => 'Not started', 'class' => 'progress-not-started'];
}

// ── Progress badge markup helper ──────────────────────────
function courseProgressBadge(array $status): string {
    $icon = match ($status['key']) {
        'completed'   => 'fa-circle-check',
        'in_progress' => 'fa-circle-play',
        default       => 'fa-circle',
    };
    return '<span class="course-status ' . e($status['class']) . '"><i class="fa-solid ' . $icon . ' me-1"></i>' . e($status['label']) . '</span>';
}

/**
 * REAL progress for one user in one course, as a percentage.
 *
 * Units (existing model, kept): every lesson in course_lessons + every ACTIVE
 * test in tests. A unit counts as done only when the user really finished it:
 *
 *   lesson  → course_lesson_progress.completed_at set (opening ≠ completing)
 *   pre-test→ attempt submitted
 *   post-test→ attempt submitted AND FINALIZED (all written answers marked;
 *              objective-only tests finalize at submission)
 *
 * The percentage NEVER reaches 100% unless courseCompletionState() says the
 * course genuinely satisfies its completion rules — so submitting a test
 * (especially a pre-test or a post-test awaiting marking) can no longer force
 * a course to 100%.
 *
 * @return array{percent:int,done:int,total:int,lessons_done:int,lessons_total:int,
 *               tests_done:int,tests_total:int,remaining:string[],can_complete:bool}
 */
function courseProgressPercent(int $courseId, int $userId): array {
    $out = [
        'percent' => 0, 'done' => 0, 'total' => 0,
        'lessons_done' => 0, 'lessons_total' => 0,
        'tests_done' => 0, 'tests_total' => 0,
        'remaining' => [], 'can_complete' => false,
    ];
    try {
        $state = courseCompletionState($courseId, $userId);

        $out['lessons_total'] = $state['lessons_total'];
        $out['lessons_done']  = $state['lessons_done'];
        $out['tests_total']   = $state['tests_total'];
        $out['tests_done']    = $state['tests_done'];
        $out['remaining']     = $state['remaining'];
        $out['can_complete']  = $state['can_complete'];

        $out['total'] = $out['lessons_total'] + $out['tests_total'];
        $out['done']  = min($out['lessons_done'] + $out['tests_done'], $out['total']);
        $out['percent'] = $out['total'] > 0
            ? (int)round($out['done'] / $out['total'] * 100)
            : 0;

        // 100% is only ever shown when the completion rules are genuinely met;
        // otherwise cap at 99 so an unfinished course never reads "complete".
        if ($out['percent'] >= 100 && !$state['can_complete']) {
            $out['percent'] = 99;
        }
        if ($state['can_complete']) {
            $out['percent'] = 100;
        }
    } catch (Throwable $e) {
        error_log('courseProgressPercent error: ' . $e->getMessage());
    }
    return $out;
}

// ── YMDEP Cohort 1 Action Plan (W1–W36) ───────────────────
function ensureActionPlanSchema(): void {
    try {
        $pdo = db();
        $pdo->exec("CREATE TABLE IF NOT EXISTS `action_plan` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `week_code` VARCHAR(20) NOT NULL,
          `date_range` VARCHAR(100) NOT NULL,
          `activity_type` VARCHAR(50) NOT NULL,
          `title` VARCHAR(255) NOT NULL,
          `details` TEXT DEFAULT NULL,
          `facilitator_lead` VARCHAR(200) DEFAULT NULL,
          `notes` TEXT DEFAULT NULL COMMENT 'Extra admin notes shown on the YMDEP Schedule',
          `venue` VARCHAR(150) DEFAULT NULL,
          `phase` VARCHAR(50) NOT NULL DEFAULT 'Phase 1',
          `is_break` TINYINT(1) NOT NULL DEFAULT 0,
          `sort_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
          `status` ENUM('scheduled','in_progress','completed') NOT NULL DEFAULT 'scheduled',
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `idx_phase_order` (`phase`, `sort_order`),
          KEY `idx_week` (`week_code`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $count = (int)$pdo->query("SELECT COUNT(*) FROM `action_plan`")->fetchColumn();
        if ($count === 0) {
            $items = [
                // Phase 0: Recruitment & Platform Registration (Sept 1–19, 2026)
                ['W1', 'Sept 1–13, 2026', 'Recruitment', 'Recruit New Members', 'Campus outreach, WhatsApp groups, UR-CE networks.', 'YEI Team', 'UR-CE Campus', 'Phase 0', 0, 1, 'scheduled'],
                ['W2', 'Sept 14–19, 2026', 'Registration', 'Platform Registration Week', 'All interested members must register on the YEI Digital Platform. Mandatory registration.', 'YEI Tech Team', 'Online / Office', 'Phase 0', 0, 2, 'scheduled'],
                ['W3', 'Sept 20, 2026', 'Verification', 'Final Participant Check', 'Verify registered users against attendance list. Prepare materials for Session 1.', 'YEI Team', 'UR-CE Office / Lab', 'Phase 0', 0, 3, 'scheduled'],

                // Phase 1: Foundations & Organization (In-Person) (Sept 20 – Dec 28, 2026)
                ['W4', 'Sept 20, 2026', 'Session 1', 'Launch & Digital Literacy', 'Intro to Digital Literacy, File Management, Folder Structures + online income tips (Final check of registered participants).', 'Elie (Founder) + CS Students', 'Comp Lab', 'Phase 1', 0, 4, 'scheduled'],
                ['W5', 'Sept 27, 2026', 'Session 2', 'Mental Health: Growth Mindset & Self-Efficacy', 'Understanding mental health, developing self-efficacy and belief in abilities.', 'EPS Students + Psych Experts', 'Room NB0R06', 'Phase 1', 0, 5, 'scheduled'],
                ['W6', 'Oct 4, 2026', 'Session 3', 'Financial Literacy: Personal Budgeting', 'Savings Culture, Needs vs. Wants, practical money hunting tips.', 'Financial Experts + Econ Students', 'Room NB0R06', 'Phase 1', 0, 6, 'scheduled'],
                ['W7', 'Oct 11, 2026', 'Session 4', 'Digital Literacy: Professional Documentation', 'Word / Google Docs processing, formatting, and digital income tips.', 'Elie + CS Students', 'Comp Lab', 'Phase 1', 0, 7, 'scheduled'],
                ['W8', 'Oct 18, 2026', 'Session 5', 'Mental Health: Stress Management', 'Self-regulation, emotion management, handling academic and life stress.', 'EPS Students + Psych Experts', 'Room NB0R06', 'Phase 1', 0, 8, 'scheduled'],
                ['W9', 'Oct 25, 2026', 'Session 6', 'Mental Health: Mindfulness Practices', 'Basic Counselling Skills, wellness habits and peer support.', 'EPS Students + Psych Experts', 'Room NB0R06', 'Phase 1', 0, 9, 'scheduled'],
                ['W10', 'Nov 1, 2026', 'Session 7', 'Digital Literacy: Data Handling', 'Spreadsheet tools (Excel / Sheets) for budgets and data tracking + online income tips.', 'Elie + CS Students', 'Comp Lab', 'Phase 1', 0, 10, 'scheduled'],
                ['W11', 'Nov 8, 2026', 'Activity', 'Elect Association Committee & School Selection', 'Elect Chair, Secretary, Treasurer, etc. EPS Students identify and select 2 nearby schools for long-term support.', 'YEI Team + EPS Leads', 'Room NB0R06', 'Phase 1', 0, 11, 'scheduled'],
                ['W12', 'Nov 15, 2026', 'Session 8', 'Financial Literacy: VSLA Formation', 'Village Savings and Loan Associations formation, group dynamics, money hunting tips.', 'Financial Experts + Econ Students', 'Room NB0R06', 'Phase 1', 0, 12, 'scheduled'],
                ['W13', 'Nov 22, 2026', 'Session 9', 'Digital Literacy: Visual Communication', 'Presentations with PowerPoint/Canva, visual design + digital income tips.', 'Elie + CS Students', 'Comp Lab', 'Phase 1', 0, 13, 'scheduled'],
                ['W14', 'Nov 29, 2026', 'Session 10', 'Mental Health: Study Skills', 'Time management and self-regulation techniques for academic excellence.', 'EPS Students + Psych Experts', 'Room NB0R06', 'Phase 1', 0, 14, 'scheduled'],
                ['W15', 'Dec 6, 2026', 'Activity', 'Awareness Event 1: Mental Health Campaign', 'Campus-wide mental health awareness campaign to eliminate stigma.', 'YEI + RYVCP', 'UR-CE Grounds', 'Phase 1', 0, 15, 'scheduled'],
                ['W16', 'Dec 13, 2026', 'Session 11', 'Digital Literacy: Digital Safety & Ethics', 'Online research, privacy, fraud prevention and responsible internet use.', 'Elie + CS Students', 'Comp Lab', 'Phase 1', 0, 16, 'scheduled'],
                ['W17', 'Dec 20, 2026', 'Session 12', 'Mental Health: Abnormal Behaviors', 'Recognizing behavioral patterns and practical prevention strategies.', 'EPS Students + Psych Experts', 'Room NB0R06', 'Phase 1', 0, 17, 'scheduled'],
                ['W18', 'Dec 27, 2026', 'Session 13', 'Financial Literacy: Business Planning Basics', 'Youth project planning + practical soap-making production workshop.', 'RiseUp Fresh Clean Soap + Econ Students', 'Room NB0R06', 'Phase 1', 0, 18, 'scheduled'],

                // Breaks
                ['Holiday Break', 'Dec 28, 2026 – Jan 3, 2027', 'Holiday Break', 'Holiday Break — End of Year Recess', 'No Sunday sessions during the holiday period.', 'YEI Administration', 'Campus Closed', 'Phase 1', 1, 19, 'scheduled'],
                ['Exam Break', 'Jan 4 – Jan 22, 2027', 'Exam Break', 'University Examination Break', 'No Sunday sessions during UR-CE university examinations.', 'Academic Registry', 'UR-CE', 'Phase 1', 1, 20, 'scheduled'],

                // Phase 2: Application, Community Impact & School Support (Hybrid Mode) (Jan – May 2027)
                ['W19', 'Jan 24, 2027', 'Session 14', 'Digital Literacy: Applying AI Tools', 'Effective use of AI tools for personal, academic and professional productivity.', 'Elie + CS Students', 'Comp Lab / Online', 'Phase 2', 0, 21, 'scheduled'],
                ['W20', 'Jan 31, 2027', 'Session 15', 'Mental Health: Motivation & Goal Setting', 'Future self mapping, long-term discipline and goal achievement.', 'EPS Students + Psych Experts', 'Room NB0R06 / Online', 'Phase 2', 0, 22, 'scheduled'],
                ['W21', 'Feb 7, 2027', 'Activity', 'Visit Mental Health Org (VUGA NDAKUMVA)', 'Collaboration meeting with local mental health initiative and facility.', 'YEI Committee', 'External Facility', 'Phase 2', 0, 23, 'scheduled'],
                ['W22', 'Feb 14, 2027', 'Session 16', 'Financial Literacy: National Programs', 'Financial discipline, Ejo Heza, BDF and YouthConnekt opportunities.', 'Financial Experts', 'Room NB0R06 / Online', 'Phase 2', 0, 24, 'scheduled'],
                ['W23', 'Feb 21, 2027', 'Activity', 'Youth in Action Launch & School Support Starts', 'Launch social problem-solving projects. EPS volunteers begin weekly tutoring/mentoring at selected schools.', 'Mentors + RYVCP + EPS', 'Room NB0R06 / Schools', 'Phase 2', 0, 25, 'scheduled'],
                ['W24', 'Feb 28, 2027', 'Session 17', 'Digital Literacy: Online Opportunities', 'Unlocking youth freelancing, remote work and portfolio creation.', 'Elie + Econ Students', 'Comp Lab / Online', 'Phase 2', 0, 26, 'scheduled'],
                ['W25', 'Mar 7, 2027', 'Session 18', 'Mental Health: Socio-Emotional Intelligence', 'Empathy, active listening, social awareness and healthy relationships.', 'EPS Students + Psych Experts', 'Room NB0R06 / Online', 'Phase 2', 0, 27, 'scheduled'],
                ['W26', 'Mar 14, 2027', 'Activity', 'Support Schools (Ongoing)', 'Weekly tutoring and mentoring for students facing learning difficulties.', 'EPS Volunteers', 'Nearby Schools', 'Phase 2', 0, 28, 'scheduled'],
                ['W27', 'Mar 21, 2027', 'Session 19', 'Digital Literacy: Digital Content Creation', 'Creating impactful digital media, graphic design, writing and video.', 'Elie + CS Students', 'Comp Lab / Online', 'Phase 2', 0, 29, 'scheduled'],
                ['W28', 'Mar 28, 2027', 'Activity', 'Awareness Event 2: Financial Well-being', 'Community-wide campaign on youth savings culture and financial habits.', 'YEI + UR-CE', 'UR-CE Grounds', 'Phase 2', 0, 30, 'scheduled'],
                ['W29', 'Apr 4, 2027', 'Session 20', 'Financial Literacy: Profit & Reinvestment', 'Profit calculation, reinvestment strategies, RNIT Fund, Aguka BK Capital.', 'Financial Experts + Econ Students', 'Room NB0R06 / Online', 'Phase 2', 0, 31, 'scheduled'],
                ['W30', 'Apr 11, 2027', 'Activity', 'Youth in Action Check-in', 'Project progress review, market linkages, mentor feedback on ventures.', 'Mentors + RiseUp Fresh', 'Room NB0R06 / Online', 'Phase 2', 0, 32, 'scheduled'],
                ['W31', 'Apr 18, 2027', 'Session 21', 'Mental Health: Well-being Check-in', 'Burnout prevention, self-care routines and peer evaluation.', 'EPS Students + Psych Experts', 'Room NB0R06 / Online', 'Phase 2', 0, 33, 'scheduled'],
                ['W32', 'Apr 25, 2027', 'Activity', 'Student Paper Presentation', '1–2 student researchers present scientific papers on mental health & youth empowerment.', 'Academic Supervisors', 'Conference Room', 'Phase 2', 0, 34, 'scheduled'],
                ['W33', 'May 2, 2027', 'Session 22', 'Digital Literacy: Advanced Digital Tools', 'Workflow automation, digital productivity and advanced digital income tips.', 'Elie + CS Students', 'Comp Lab / Online', 'Phase 2', 0, 35, 'scheduled'],
                ['W34', 'May 9, 2027', 'Activity', 'Awareness Event 3: Youth Innovation Exhibition', 'Showcase youth community projects, soap ventures, tech ideas, and innovations.', 'YEI + Partners', 'UR-CE Grounds', 'Phase 2', 0, 36, 'scheduled'],
                ['W35', 'May 16, 2027', 'Session 23', 'Cohort 1 Reflection & Course Review', 'Overall program synthesis, peer feedback, lessons learned and evaluation.', 'All Facilitators', 'Hybrid Mode', 'Phase 2', 0, 37, 'scheduled'],
                ['W36', 'May 23, 2027', 'Activity', 'Closing, Reflection & Graduation Ceremony', 'Project showcase, award distribution, certificate presentation, partnership celebration.', 'All Partners & Leadership', 'UR-CE Grounds', 'Phase 2', 0, 38, 'scheduled'],
            ];

            $ins = $pdo->prepare("INSERT INTO `action_plan` (`week_code`, `date_range`, `activity_type`, `title`, `details`, `facilitator_lead`, `venue`, `phase`, `is_break`, `sort_order`, `status`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            foreach ($items as $it) {
                $ins->execute($it);
            }
        }
    } catch (Throwable $e) {
        error_log('ensureActionPlanSchema error: ' . $e->getMessage());
    }
}

function getActionPlanItems(?string $phase = null): array {
    static $ensured = false;
    if (!$ensured) {
        ensureActionPlanSchema();
        $ensured = true;
    }
    try {
        if ($phase) {
            $stmt = db()->prepare('SELECT * FROM action_plan WHERE phase = ? ORDER BY sort_order, id');
            $stmt->execute([$phase]);
        } else {
            $stmt = db()->query('SELECT * FROM action_plan ORDER BY sort_order, id');
        }
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log('getActionPlanItems error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Add action_plan.notes to an installation created before the column existed.
 * Non-destructive: only ever ADDS a nullable column. Safe to call repeatedly.
 */
function ensureActionPlanNotesColumn(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo = db();
        $cols = $pdo->query("SHOW COLUMNS FROM `action_plan` LIKE 'notes'")->fetchAll();
        if (empty($cols)) {
            $pdo->exec("ALTER TABLE `action_plan`
                        ADD COLUMN `notes` TEXT DEFAULT NULL
                        COMMENT 'Extra admin notes shown on the YMDEP Schedule'
                        AFTER `facilitator_lead`");
        }
    } catch (Throwable $e) {
        error_log('ensureActionPlanNotesColumn error: ' . $e->getMessage());
    }
}

// ══════════════════════════════════════════════════════════════
// ATTENDANCE + RESULT PUBLICATION + THUMBNAIL HELPERS
// ══════════════════════════════════════════════════════════════
// Loaded once at the end of this file so every existing page (dashboard,
// courses, sessions, …) can call the new helpers without changing its own
// include list. attendance.php itself requires helpers.php, so the circular
// require is safe and only resolved once.
require_once __DIR__ . '/attendance.php';

// ── YMDEP additive module: live session core ─────────────────────────
// Loaded at the very END of this file, AFTER every helper it depends on
// (currentUser, isAdmin, pillarLabel, db(), logActivity, createNotification,
// uploadFileSecure, extensionToResourceType, denyAccess) has been declared.
// live_sessions.php only defines functions and re-enters this file through a
// require_once guarded by defined('APP_NAME'), so no recursion occurs.
require_once __DIR__ . '/live_sessions.php';

// ── YEI Board of Directors & Leadership Module ───────────────────
require_once __DIR__ . '/board.php';

// ── AUTOMATIC, IDEMPOTENT DATABASE INITIALISATION ────────────────────
// Guarantees that the base tables and the official feature migrations exist,
// so a missing table/column can no longer surface as HTTP 500 or a blank page.
// On a healthy installation this is ONE indexed SELECT on `settings`.
// The bootstrap never runs INSERT/UPDATE/DELETE and never drops anything.
// Failures are logged privately; ymdepSchemaHealth() drives the admin banner.
require_once __DIR__ . '/schema_init.php';
try {
    ymdepSchemaBootstrap();
} catch (Throwable $e) {
    error_log('ymdepSchemaBootstrap (helpers hook): ' . $e->getMessage());
}


