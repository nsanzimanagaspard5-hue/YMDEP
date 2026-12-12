<?php
/**
 * api/live_session.php — LIVE SESSION SIGNALLING, PRESENCE & DISCUSSION API
 * ────────────────────────────────────────────────────────────────────────────
 * Stateless HTTP/JSON signalling & moderation gateway for the YEI WebRTC
 * live classroom (shared-hosting friendly, server-authoritative on every call).
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
requireLogin();

ensureLiveSessionSchema();
ensureAttendanceSchema();

$u   = currentUser();
$uid = (int)$u['id'];

$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');

/** Ensure WebRTC signal & live presence tables exist (idempotent). */
function ensureLiveClassroomTables(): bool {
    static $done = false;
    if ($done) return true;
    try {
        $pdo = db();
        $pdo->exec("CREATE TABLE IF NOT EXISTS `live_session_signals` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `session_id` INT UNSIGNED NOT NULL,
          `from_user_id` INT UNSIGNED NOT NULL,
          `to_user_id` INT UNSIGNED NOT NULL,
          `kind` VARCHAR(20) NOT NULL,
          `payload` MEDIUMTEXT NOT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `session_to` (`session_id`,`to_user_id`,`id`),
          KEY `created_at` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS `live_session_presence` (
          `session_id` INT UNSIGNED NOT NULL,
          `user_id` INT UNSIGNED NOT NULL,
          `cam_on` TINYINT(1) NOT NULL DEFAULT 1,
          `mic_on` TINYINT(1) NOT NULL DEFAULT 0,
          `is_sharing` TINYINT(1) NOT NULL DEFAULT 0,
          `is_removed` TINYINT(1) NOT NULL DEFAULT 0,
          `last_seen_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`session_id`, `user_id`),
          KEY `idx_lsp_seen` (`session_id`, `last_seen_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $done = true;
        return true;
    } catch (Throwable $e) {
        error_log('ensureLiveClassroomTables: ' . $e->getMessage());
        return false;
    }
}

/** Re-authorise a session for this request. Sends JSON + exit on failure. */
function liveApiGuard(int $sessionId, array $user, bool $needWindow = true): array {
    if ($sessionId <= 0) jsonResponse(['ok' => false, 'error' => 'Invalid session.'], 400);

    $session = liveSessionFind($sessionId);
    if (!$session) jsonResponse(['ok' => false, 'error' => 'Session not found.'], 404);
    if (!canAttendLiveSession($session, $user)) {
        jsonResponse(['ok' => false, 'error' => 'You are not permitted to attend this session.'], 403);
    }

    $uid         = (int)($user['id'] ?? 0);
    $isPresenter = isLiveSessionPresenter($session, $user);
    $canManage   = canManageLiveSession($session, $user);

    if (!liveSessionHasAccess($sessionId, $uid) && !$isPresenter && !$canManage) {
        jsonResponse(['ok' => false, 'error' => 'Please open the invitation link provided by your session leader.'], 403);
    }

    // Check host removal moderation
    if (!$isPresenter && !isAdmin($user) && ensureLiveClassroomTables()) {
        try {
            $rm = db()->prepare('SELECT is_removed FROM live_session_presence WHERE session_id = ? AND user_id = ? LIMIT 1');
            $rm->execute([$sessionId, $uid]);
            if ((int)$rm->fetchColumn() === 1) {
                unset($_SESSION['live_session_access'][$sessionId]);
                jsonResponse(['ok' => false, 'removed' => true, 'error' => 'You were removed from this live session by the host.'], 403);
            }
        } catch (Throwable $e) {}
    }

    if ($needWindow) {
        $check  = liveSessionJoinCheck($session);
        $bypass = ($isPresenter || $canManage) && liveSessionEffectiveStatus($session) === 'live';
        if (!$check['ok'] && !$bypass) {
            jsonResponse([
                'ok'     => false,
                'error'  => $check['message'],
                'code'   => $check['code'],
                'status' => liveSessionEffectiveStatus($session),
            ], 403);
        }
    }
    return $session;
}

/** CSRF check for mutating actions (JSON error, never a redirect). */
function liveApiCsrf(): void {
    $token    = (string)($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $expected = (string)($_SESSION['csrf_token'] ?? '');
    if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
        jsonResponse(['ok' => false, 'error' => 'Security check failed. Please refresh the page.'], 403);
    }
}

/** True when this user is an attendee of this session (via attendance or active presence). */
function liveApiIsAttendee(int $sessionId, int $userId): bool {
    try {
        $stmt = db()->prepare('SELECT 1 FROM attendance WHERE session_id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$sessionId, $userId]);
        if ($stmt->fetch()) return true;
        $stmt2 = db()->prepare('SELECT 1 FROM live_session_presence WHERE session_id = ? AND user_id = ? AND is_removed = 0 LIMIT 1');
        $stmt2->execute([$sessionId, $userId]);
        return (bool)$stmt2->fetch();
    } catch (Throwable $e) {
        return false;
    }
}

/* ── presence: announce media state & return live roster + active sharer ──── */
if ($action === 'presence') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(['ok' => false], 405);
    liveApiCsrf();
    ensureLiveClassroomTables();

    $sid     = (int)($_POST['session_id'] ?? 0);
    $session = liveApiGuard($sid, $u);

    $canPresent = isLiveSessionPresenter($session, $u) || isAdmin($u);
    $camOn      = ((string)($_POST['cam_on'] ?? '1') === '1') ? 1 : 0;
    $micOn      = ((string)($_POST['mic_on'] ?? '0') === '1') ? 1 : 0;
    $isSharing  = ($canPresent && (string)($_POST['is_sharing'] ?? '0') === '1') ? 1 : 0;

    // Make sure this attendee is in attendance (idempotent).
    $recorded = recordSessionJoinAttendance($sid, $uid);

    // Upsert live presence state (never resets is_removed=1 unless presenter/admin)
    try {
        db()->prepare(
            'INSERT INTO live_session_presence (session_id, user_id, cam_on, mic_on, is_sharing, is_removed, last_seen_at)
             VALUES (?, ?, ?, ?, ?, 0, NOW())
             ON DUPLICATE KEY UPDATE
               cam_on = VALUES(cam_on),
               mic_on = VALUES(mic_on),
               is_sharing = IF(is_removed = 1, 0, VALUES(is_sharing)),
               last_seen_at = NOW()'
        )->execute([$sid, $uid, $camOn, $micOn, $isSharing]);
    } catch (Throwable $e) {
        error_log('live presence upsert: ' . $e->getMessage());
    }

    // Active attendees currently present OR recorded in attendance (within session)
    $roster = [];
    $activeScreenUserId = 0;
    try {
        $stmt = db()->prepare(
            'SELECT a.user_id, a.join_time, u.first_name, u.last_name, u.avatar, r.slug AS role_slug,
                    (s.facilitator_id = a.user_id) AS is_host,
                    COALESCE(p.cam_on, 0) AS cam_on,
                    COALESCE(p.mic_on, 0) AS mic_on,
                    COALESCE(p.is_sharing, 0) AS is_sharing,
                    COALESCE(p.is_removed, 0) AS is_removed,
                    (p.last_seen_at IS NOT NULL AND p.last_seen_at >= DATE_SUB(NOW(), INTERVAL 28 SECOND)) AS is_online
               FROM attendance a
               JOIN users u       ON u.id = a.user_id
               LEFT JOIN roles r  ON r.id = u.role_id
               JOIN sessions s    ON s.id = a.session_id
               LEFT JOIN live_session_presence p ON p.session_id = a.session_id AND p.user_id = a.user_id
              WHERE a.session_id = ?
                AND COALESCE(p.is_removed, 0) = 0
              ORDER BY is_online DESC, is_host DESC, a.join_time ASC
              LIMIT 80'
        );
        $stmt->execute([$sid]);
        $roster = $stmt->fetchAll();
    } catch (Throwable $e) {
        $roster = [];
    }

    $onlineCount = 0;
    foreach ($roster as &$r) {
        $r['avatar']       = (string)($r['avatar'] ?? '');
        $r['user_id']      = (int)$r['user_id'];
        $r['is_host']      = (int)($r['is_host'] ?? 0) === 1;
        $r['is_presenter'] = $r['is_host'] || in_array((string)($r['role_slug'] ?? ''), ['super_admin', 'director', 'dept_manager'], true);
        $r['cam_on']       = (int)($r['cam_on'] ?? 0) === 1;
        $r['mic_on']       = (int)($r['mic_on'] ?? 0) === 1;
        $r['is_online']    = (int)($r['is_online'] ?? 0) === 1;
        $r['is_sharing']   = $r['is_online'] && ((int)($r['is_sharing'] ?? 0) === 1);
        if ($r['is_online']) $onlineCount++;
        if ($r['is_sharing'] && $r['is_presenter']) {
            $activeScreenUserId = $r['user_id'];
        }
    }
    unset($r);

    $canEnd = isLiveSessionPresenter($session, $u) || isAdmin($u);
    jsonResponse([
        'ok'                     => true,
        'recorded'               => (bool)$recorded,
        'status'                 => liveSessionEffectiveStatus($session),
        'online_count'           => $onlineCount,
        'active_screen_user_id'  => $activeScreenUserId,
        'roster'                 => $roster,
        'me'                     => [
            'user_id'      => $uid,
            'first_name'   => (string)$u['first_name'],
            'last_name'    => (string)$u['last_name'],
            'avatar'       => (string)($u['avatar'] ?? ''),
            'role_slug'    => (string)($u['role_slug'] ?? ''),
            'is_presenter' => $canPresent,
            'can_end'      => $canEnd,
        ],
    ]);
}

/* ── signal: queue a WebRTC payload for one specific peer ───────────────── */
if ($action === 'signal') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(['ok' => false], 405);
    liveApiCsrf();
    if (!ensureLiveClassroomTables()) jsonResponse(['ok' => false, 'error' => 'Signalling unavailable.'], 503);

    $sid     = (int)($_POST['session_id'] ?? 0);
    $toUser  = (int)($_POST['to_user'] ?? 0);
    $kind    = (string)($_POST['kind'] ?? '');
    $payload = (string)($_POST['payload'] ?? '');

    $session = liveApiGuard($sid, $u);

    if ($toUser <= 0 || $toUser === $uid) jsonResponse(['ok' => false, 'error' => 'Invalid recipient.'], 400);
    if (!in_array($kind, ['offer', 'answer', 'ice', 'screen', 'screen-stop', 'bye'], true)) {
        jsonResponse(['ok' => false, 'error' => 'Invalid signal type.'], 400);
    }
    if ($payload === '' || strlen($payload) > 32000) {
        jsonResponse(['ok' => false, 'error' => 'Invalid payload.'], 400);
    }
    $decoded = json_decode($payload, true);
    if (!is_array($decoded)) jsonResponse(['ok' => false, 'error' => 'Invalid payload.'], 400);

    if (!liveApiIsAttendee($sid, $toUser)) {
        jsonResponse(['ok' => false, 'error' => 'That member is not in this session.'], 403);
    }
    if (in_array($kind, ['screen', 'screen-stop'], true)) {
        if (!isLiveSessionPresenter($session, $u) && !isAdmin($u)) {
            jsonResponse(['ok' => false, 'error' => 'Only an authorized presenter or administrator can share a screen.'], 403);
        }
    }

    try {
        db()->prepare(
            'INSERT INTO live_session_signals (session_id, from_user_id, to_user_id, kind, payload)
             VALUES (?,?,?,?,?)'
        )->execute([$sid, $uid, $toUser, $kind, $payload]);
    } catch (Throwable $e) {
        error_log('live_session signal insert: ' . $e->getMessage());
        jsonResponse(['ok' => false, 'error' => 'The signal could not be sent.'], 500);
    }

    try {
        db()->prepare('DELETE FROM live_session_signals WHERE created_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)')->execute();
    } catch (Throwable $e) {}

    jsonResponse(['ok' => true]);
}

/* ── poll: fetch signalling payloads addressed to me ────────────────────── */
if ($action === 'poll') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(['ok' => false], 405);
    liveApiCsrf();
    if (!ensureLiveClassroomTables()) jsonResponse(['ok' => false, 'error' => 'Signalling unavailable.'], 503);

    $sid    = (int)($_POST['session_id'] ?? 0);
    $since  = (int)($_POST['since'] ?? 0);
    $after  = max(0, $since);
    $limit  = max(1, min(80, (int)($_POST['limit'] ?? 50)));

    $session = liveApiGuard($sid, $u);

    try {
        $stmt = db()->prepare(
            'SELECT id, from_user_id, kind, payload
               FROM live_session_signals
              WHERE session_id = ? AND to_user_id = ? AND id > ?
              ORDER BY id ASC LIMIT ' . $limit
        );
        $stmt->execute([$sid, $uid, $after]);
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        jsonResponse(['ok' => false, 'error' => 'Signalling unavailable.'], 503);
    }

    if ($rows) {
        $ids = array_map(static fn($r) => (int)$r['id'], $rows);
        try {
            db()->prepare('DELETE FROM live_session_signals WHERE id IN (' . implode(',', $ids) . ')')->execute();
        } catch (Throwable $e) {}
    }

    jsonResponse([
        'ok'      => true,
        'status'  => liveSessionEffectiveStatus($session),
        'last_id' => $rows ? (int)end($rows)['id'] : $after,
        'signals' => array_map(static fn($r) => [
            'from'    => (int)$r['from_user_id'],
            'kind'    => (string)$r['kind'],
            'payload' => json_decode((string)$r['payload'], true),
        ], $rows),
    ]);
}

/* ── moderate: host/admin removes an attendee or issues mute notice ─────── */
if ($action === 'moderate') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(['ok' => false], 405);
    liveApiCsrf();
    ensureLiveClassroomTables();

    $sid       = (int)($_POST['session_id'] ?? 0);
    $targetUid = (int)($_POST['target_user_id'] ?? 0);
    $modAction = (string)($_POST['mod_action'] ?? '');

    $session = liveApiGuard($sid, $u, false);

    if (!isLiveSessionPresenter($session, $u) && !isAdmin($u)) {
        jsonResponse(['ok' => false, 'error' => 'Only the presenter or administrator can moderate attendees.'], 403);
    }
    if ($targetUid <= 0 || $targetUid === $uid) {
        jsonResponse(['ok' => false, 'error' => 'Invalid attendee target.'], 400);
    }

    if ($modAction === 'remove') {
        try {
            db()->prepare(
                'INSERT INTO live_session_presence (session_id, user_id, cam_on, mic_on, is_sharing, is_removed, last_seen_at)
                 VALUES (?, ?, 0, 0, 0, 1, NOW())
                 ON DUPLICATE KEY UPDATE is_removed = 1, is_sharing = 0, last_seen_at = NOW()'
            )->execute([$sid, $targetUid]);
            recordAttendanceIntervalLeave($sid, $targetUid);
            logActivity('session_moderate_remove', 'Removed attendee #' . $targetUid . ' from session #' . $sid, $uid);
            jsonResponse(['ok' => true]);
        } catch (Throwable $e) {
            error_log('moderate remove: ' . $e->getMessage());
            jsonResponse(['ok' => false, 'error' => 'Could not remove participant.'], 500);
        }
    }

    jsonResponse(['ok' => false, 'error' => 'Unsupported moderation action.'], 400);
}

/* ── messages: the discussion thread ─────────────────────────────────────── */
if ($action === 'messages') {
    $sid   = (int)($_GET['session_id'] ?? 0);
    $since = (int)($_GET['since'] ?? 0);
    liveApiGuard($sid, $u, false);

    $rows = liveSessionMessages($sid, 200);
    if ($since > 0) {
        $rows = array_values(array_filter($rows, static fn($r) => (int)$r['id'] > $since));
    }

    foreach ($rows as &$r) {
        $r['id']           = (int)$r['id'];
        $r['parent_id']    = (int)$r['parent_id'];
        $r['user_id']      = (int)$r['user_id'];
        $r['is_presenter'] = (int)($r['is_presenter'] ?? 0) === 1;
        $r['is_deleted']   = (int)$r['is_deleted'] === 1;
        $r['avatar']       = (string)($r['avatar'] ?? '');
    }
    unset($r);

    jsonResponse(['ok' => true, 'messages' => $rows]);
}

/* ── post: write a question / comment / reply ───────────────────────────── */
if ($action === 'post') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(['ok' => false], 405);
    liveApiCsrf();

    $sid    = (int)($_POST['session_id'] ?? 0);
    $body   = (string)($_POST['body'] ?? '');
    $kind   = (string)($_POST['kind'] ?? 'comment');
    $parent = (int)($_POST['parent_id'] ?? 0);

    liveApiGuard($sid, $u);

    try {
        $chk = db()->prepare(
            'SELECT COUNT(*) FROM live_session_messages
              WHERE session_id = ? AND user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 MINUTE)'
        );
        $chk->execute([$sid, $uid]);
        if ((int)$chk->fetchColumn() > 12) {
            jsonResponse(['ok' => false, 'error' => 'You are sending messages too quickly. Please pause for a moment.'], 429);
        }
    } catch (Throwable $e) {}

    $res = addLiveSessionMessage($sid, $uid, $body, $kind, $parent);
    jsonResponse(['ok' => $res['ok'], 'error' => $res['error'], 'id' => $res['id']], $res['ok'] ? 200 : 400);
}

/* ── delete: soft-delete one message ────────────────────────────────────── */
if ($action === 'delete') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(['ok' => false], 405);
    liveApiCsrf();
    $mid = (int)($_POST['message_id'] ?? 0);
    $sid = (int)($_POST['session_id'] ?? 0);
    liveApiGuard($sid, $u, false);
    jsonResponse(['ok' => deleteLiveSessionMessage($mid, $u)]);
}

/* ── end: the presenter or an administrator ends the live session ──────── */
if ($action === 'end') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(['ok' => false], 405);
    liveApiCsrf();
    $sid     = (int)($_POST['session_id'] ?? 0);
    $session = liveApiGuard($sid, $u, false);

    if (!isLiveSessionPresenter($session, $u) && !isAdmin($u)) {
        jsonResponse(['ok' => false, 'error' => 'Only the session leader or an administrator can end this session.'], 403);
    }
    jsonResponse(['ok' => endLiveSession($session, $u)]);
}

/* ── leave: record attendee leaving the live classroom ──────────────────── */
if ($action === 'leave') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(['ok' => false], 405);
    liveApiCsrf();
    $sid = (int)($_POST['session_id'] ?? 0);
    if ($sid > 0) {
        require_once __DIR__ . '/../includes/attendance.php';
        recordAttendanceIntervalLeave($sid, $uid);
        if (ensureLiveClassroomTables()) {
            try {
                db()->prepare(
                    'UPDATE live_session_presence SET is_sharing = 0, cam_on = 0, mic_on = 0, last_seen_at = DATE_SUB(NOW(), INTERVAL 2 MINUTE) WHERE session_id = ? AND user_id = ?'
                )->execute([$sid, $uid]);
            } catch (Throwable $e) {}
        }
    }
    jsonResponse(['ok' => true]);
}

jsonResponse(['ok' => false, 'error' => 'Unknown action.'], 400);
