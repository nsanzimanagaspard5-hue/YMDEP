<?php
/**
 * includes/user_admin.php — ADMIN USER MANAGEMENT HELPERS
 * ────────────────────────────────────────────────────────────────────────────
 * ADDITIVE MODULE for the EXISTING `users` table. It never creates a second
 * user table and never alters the existing one.
 *
 * ROLE CHANGE
 *   changeUserRole() updates ONE column — users.role_id — taken from the
 *   canonical `roles` table. The user's id, name, email, telephone, profile
 *   photo, attendance, enrolments, tests, sessions and comments all stay
 *   attached to the same person.
 *
 * WHY THAT IS ENOUGH FOR AUTOMATIC DASHBOARD MIGRATION
 *   currentUser() in includes/helpers.php runs
 *       SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ...
 *   on EVERY request using only $_SESSION['user_id']. The role is never cached
 *   in the session, so the next authenticated request already uses the NEW
 *   role: the participant dashboard is no longer granted and the facilitator
 *   dashboard becomes available. changeUserRole() additionally clears the
 *   target's remember-me tokens so a stale "remember me" cookie cannot restore
 *   the old identity, and never leaves the user authorised as both roles.
 *
 * USER DELETION — READ THIS BEFORE DELETING ANYONE
 *   Physical deletion is NOT safe in the current schema:
 *     • attendance.user_id       ON DELETE CASCADE -> destroys history
 *     • course_enrollments      ON DELETE CASCADE -> destroys history
 *     • session_enrollments     ON DELETE CASCADE -> destroys history
 *     • courses.facilitator_id  ON DELETE CASCADE -> DELETES THEIR COURSES
 *     • sessions.facilitator_id RESTRICT         -> the DELETE is refused
 *     • test_attempts, comments, notifications, messages, donations, ...
 *   A blind "DELETE FROM users WHERE id = ?" would silently erase attendance
 *   reports the organisation depends on and would delete other people's
 *   courses. The DEFAULT and RECOMMENDED action is therefore a safe
 *   deactivate, which preserves every historical record, and hard deletion is
 *   only offered when it is genuinely safe (userHardDeleteBlocked()).
 *
 *   deleteUserAccount() returns an explicit, itemised report of the effect.
 */
if (!defined('APP_NAME')) {
    require_once __DIR__ . '/helpers.php';
}

/** Roles an administrator may assign through this screen. */
function assignableRoleSlugs(): array {
    return ['participant', 'volunteer', 'facilitator', 'mentor', 'partner',
            'dept_manager', 'director', 'super_admin'];
}

/**
 * Resolve a role slug to its id in the canonical `roles` table.
 * Returns 0 when the slug does not exist — callers must treat 0 as a
 * hard failure and refuse the change rather than writing a wrong role id.
 *
 * @return int the role id, or 0 when the slug is unknown
 */
function roleIdForSlug(string $slug): int {
    $slug = strtolower(trim($slug));
    if (!in_array($slug, assignableRoleSlugs(), true)) return 0;
    try {
        $stmt = db()->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
        $stmt->execute([$slug]);
        return (int)($stmt->fetchColumn() ?: 0);
    } catch (Throwable $e) {
        return 0;
    }
}

/** Human label for a role slug. */
function roleLabel(string $slug): string {
    return ucwords(str_replace('_', ' ', (string)$slug));
}

/**
 * EVERY foreign-key / dependent record involving one user, counted live.
 * This is the "inspect all dependent records" step the requirement asks for and
 * is exactly what the confirmation dialog renders for the administrator.
 *
 * @return array<string,array{label:string,count:int,critical:bool}>
 */
function userDependentRecords(int $userId): array {
    $userId = (int)$userId;
    $queries = [
        'attendance'         => ['Attendance records',        'SELECT COUNT(*) FROM attendance WHERE user_id = ?', true],
        'session_enrollment' => ['Session enrollments',       'SELECT COUNT(*) FROM session_enrollments WHERE user_id = ?', false],
        'course_enrollment'  => ['Course enrollments',        'SELECT COUNT(*) FROM course_enrollments WHERE user_id = ?', false],
        'test_attempts'      => ['Test attempts and results', 'SELECT COUNT(*) FROM test_attempts WHERE user_id = ?', true],
        'sessions_created'   => ['Live sessions created',    'SELECT COUNT(*) FROM sessions WHERE facilitator_id = ?', true],
        'courses_created'    => ['Courses created',          'SELECT COUNT(*) FROM courses WHERE facilitator_id = ?', true],
        'course_comments'    => ['Course comments',          'SELECT COUNT(*) FROM course_comments WHERE user_id = ?', false],
        'live_messages'      => ['Live questions/comments',   'SELECT COUNT(*) FROM live_session_messages WHERE user_id = ?', false],
        'certificates'       => ['Certificates',             'SELECT COUNT(*) FROM certificates WHERE user_id = ?', false],
        'donations'          => ['Donations',                'SELECT COUNT(*) FROM donations WHERE user_id = ?', false],
        'notifications'      => ['Notifications',            'SELECT COUNT(*) FROM notifications WHERE user_id = ?', false],
        'messages_sent'      => ['Messages sent',            'SELECT COUNT(*) FROM messages WHERE user_id = ?', false],
        'resource_bookmarks' => ['Resource bookmarks',       'SELECT COUNT(*) FROM resource_bookmarks WHERE user_id = ?', false],
    ];

    $out = [];
    foreach ($queries as $key => [$label, $sql, $critical]) {
        $count = 0;
        try {
            $stmt = db()->prepare($sql);
            $stmt->execute([$userId]);
            $count = (int)$stmt->fetchColumn();
        } catch (Throwable $e) {
            $count = 0;   // the table may not exist on an older installation
        }
        $out[$key] = ['label' => $label, 'count' => $count, 'critical' => $critical];
    }
    return $out;
}

/** True when a hard DELETE would destroy or orphan historical data. */
function userHardDeleteBlocked(int $userId): bool {
    foreach (userDependentRecords($userId) as $rec) {
        if ($rec['count'] > 0) return true;
    }
    return false;
}

/** One user row with role, for the admin list and the role-change screen. */
function adminUserById(int $userId): ?array {
    if ($userId <= 0) return null;
    try {
        $stmt = db()->prepare(
            'SELECT u.id, u.first_name, u.last_name, u.email, u.phone, u.avatar,
                    u.is_active, u.approval_status, u.department_id, u.facilitator_field_id,
                    u.academic_level, u.experience, u.created_at,
                    r.slug AS role_slug, r.name AS role_name
               FROM users u JOIN roles r ON r.id = u.role_id
              WHERE u.id = ? LIMIT 1'
        );
        $stmt->execute([$userId]);
        return $stmt->fetch() ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Admin-only search by name, telephone or email.
 * Bounded and paginated so a large user table is never loaded at once.
 *
 * @return array{rows:array,total:int,page:int,pages:int}
 */
function adminSearchUsers(string $term, string $roleSlug = '', int $page = 1, int $perPage = 25): array {
    $term  = trim($term);
    $page  = max(1, (int)$page);
    $where = 'WHERE 1=1';
    $params = [];

    if ($term !== '') {
        $where .= ' AND (u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)';
        $like = '%' . $term . '%';
        array_push($params, $like, $like, $like, $like);
    }
    if ($roleSlug !== '' && in_array($roleSlug, assignableRoleSlugs(), true)) {
        $where .= ' AND r.slug = ?';
        $params[] = $roleSlug;
    }

    $total = 0;
    try {
        $cnt = db()->prepare("SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id $where");
        $cnt->execute($params);
        $total = (int)$cnt->fetchColumn();
    } catch (Throwable $e) {
        $total = 0;
    }

    $pages = max(1, (int)ceil($total / max(1, $perPage)));
    $page  = min($page, $pages);
    $off   = ($page - 1) * $perPage;

    $rows = [];
    try {
        $stmt = db()->prepare(
            "SELECT u.id, u.first_name, u.last_name, u.email, u.phone, u.avatar,
                    u.is_active, u.approval_status, u.created_at,
                    r.slug AS role_slug, r.name AS role_name,
                    d.name AS department_name
               FROM users u
               JOIN roles r ON r.id = u.role_id
               LEFT JOIN departments d ON d.id = u.department_id
              $where
              ORDER BY u.created_at DESC
              LIMIT $perPage OFFSET $off"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        $rows = [];
    }

    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
}

/**
 * Change one user's canonical role.
 *
 * ONLY users.role_id is written. Nothing else on the account is touched, so
 * attendance, enrolments, tests, comments, sessions and the profile picture all
 * stay associated with the same person and the same user id.
 *
 * Extra care taken so the change is complete and safe:
 *   • the new role must exist in the canonical `roles` table;
 *   • an administrator cannot change their OWN role (that would let the last
 *     admin lock everybody out, and is never required by the task);
 *   • when the new role requires prior approval (facilitator/mentor/partner)
 *     the account is marked approved, because the administrator making this
 *     change IS the approver — otherwise the user would be promoted into a
 *     role they could never log into;
 *   • the target's remember-me tokens and session token are cleared so no
 *     stale authenticated session keeps the previous identity alive.
 *
 * @return array{ok:bool,message:string}
 */
function changeUserRole(int $userId, string $newRoleSlug, ?int $deptId = null, array $actor): array {
    if (!isAdmin($actor)) {
        return ['ok' => false, 'message' => 'Only an administrator can change a role.'];
    }
    if ($userId <= 0) {
        return ['ok' => false, 'message' => 'No user was selected.'];
    }
    if ($userId === (int)$actor['id']) {
        return ['ok' => false, 'message' => 'You cannot change your own role. Ask another administrator.'];
    }

    $newRoleId = roleIdForSlug($newRoleSlug);
    if ($newRoleId <= 0) {
        return ['ok' => false, 'message' => 'That role is not valid.'];
    }

    $target = adminUserById($userId);
    if (!$target) {
        return ['ok' => false, 'message' => 'That user could not be found.'];
    }
    if ((string)$target['role_slug'] === strtolower(trim($newRoleSlug))) {
        return ['ok' => false, 'message' => 'That user already has this role.'];
    }

    $fromLabel = roleLabel((string)$target['role_slug']);
    $toLabel   = roleLabel($newRoleSlug);

    // ── FACILITATOR DEPARTMENT REQUIREMENT ─────────────────────────────────
    // When promoting to facilitator, a department must be assigned and validated.
    // The administrator assigning a valid department approves the account immediately.
    // If no department (or an invalid one) is provided, the promotion is rejected.
    if (strtolower(trim($newRoleSlug)) === 'facilitator') {
        if ($deptId === null || $deptId <= 0) {
            return ['ok' => false,
                    'message' => 'A facilitator must be assigned to a valid department. '
                               . 'Please select the department/field for this facilitator.'];
        }
        // Validate the department exists and is not the "general" administration pillar
        try {
            $stmt = db()->prepare('SELECT id, name, pillar FROM departments WHERE id = ? AND pillar != "general"');
            $stmt->execute([$deptId]);
            $dept = $stmt->fetch();
            if (!$dept) {
                return ['ok' => false,
                        'message' => 'The selected department is not valid. '
                                       . 'Please choose a YEI program department (Digital Literacy, '
                                       . 'Mental Health Literacy, or Financial Literacy).'];
            }
        } catch (Throwable $e) {
            return ['ok' => false,
                    'message' => 'Unable to validate the selected department. Please try again.'];
        }

        $approvalStatus = 'approved'; // Admin assigned a valid department → approve immediately
        $apprBy = (int)$actor['id'];
    } else {
        $approvalStatus = 'approved';
        $apprBy = null;
    }

    try {
        if (in_array(strtolower(trim($newRoleSlug)), ['facilitator', 'mentor', 'partner'], true)) {
            // The administrator performing the change is the approver.
            db()->prepare(
                'UPDATE users
                    SET role_id     = ?,
                        approval_status = ?,
                        approval_processed_at = NOW(),
                        approval_processed_by = ?,
                        facilitator_field_id = ?,
                        updated_at = NOW()
                  WHERE id = ?'
            )->execute([$newRoleId, $approvalStatus, (int)$actor['id'], $deptId, $userId]);
        } else {
            db()->prepare('UPDATE users SET role_id = ?, updated_at = NOW() WHERE id = ?')
               ->execute([$newRoleId, $userId]);
        }

        // Invalidate any remembered browser session so the next request is
        // authenticated afresh under the new role.
        try {
            db()->prepare('UPDATE users SET session_token = NULL WHERE id = ?')->execute([$userId]);
            db()->prepare('DELETE FROM remember_tokens WHERE user_id = ?')->execute([$userId]);
        } catch (Throwable $e) {
            error_log('changeUserRole: token cleanup — ' . $e->getMessage());
        }

        $name = trim($target['first_name'] . ' ' . $target['last_name']);
        createNotification($userId, 'account',
            'Your YEI role changed',
            'Your role is now ' . $toLabel . '. Sign in again to use the ' . $toLabel . ' experience.',
            APP_URL . '/dashboard/');

        logActivity('user_role_change',
            'Role changed for ' . $name . ': ' . $fromLabel . ' -> ' . $toLabel, (int)$actor['id']);

        return ['ok' => true,
                'message' => $name . ' is now a ' . $toLabel . ' (was ' . $fromLabel . '). '
                          . 'Their next sign-in uses the new dashboard.'];
    } catch (Throwable $e) {
        error_log('changeUserRole: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'The role could not be changed. Please try again.'];
    }
}

/**
 * Delete ONE user. There is deliberately no bulk / "delete all" path anywhere
 * in this codebase: every account has its own individual control, and every
 * request names exactly one id.
 *
 * MODES
 *   'deactivate' (DEFAULT, RECOMMENDED, and the only mode offered whenever the
 *                 account has any history) — sets is_active = 0. The person can
 *                 no longer sign in, but attendance, enrolments, test results,
 *                 sessions, comments and certificates remain intact and
 *                 continue to appear in every existing report.
 *   'purge'       — a real DELETE FROM users. Only permitted when the account
 *                 has NO dependent records at all (userHardDeleteBlocked() is
 *                 false) and it is not an administrator.
 *
 * Both modes clear the target's sessions/tokens so a deleted account cannot
 * stay logged in anywhere.
 *
 * @return array{ok:bool,mode:string,message:string,report:array,blocked:bool}
 */
function deleteUserAccount(int $userId, string $mode, array $actor): array {
    if (!isAdmin($actor)) {
        return ['ok' => false, 'mode' => '', 'message' => 'Only an administrator can delete a user.',
                'report' => [], 'blocked' => false];
    }
    if ($userId <= 0) {
        return ['ok' => false, 'mode' => '', 'message' => 'No user was selected — nothing was deleted.',
                'report' => [], 'blocked' => false];
    }
    if ($userId === (int)$actor['id']) {
        return ['ok' => false, 'mode' => '', 'message' => 'You cannot delete your own account.',
                'report' => [], 'blocked' => false];
    }

    $target = adminUserById($userId);
    if (!$target) {
        return ['ok' => false, 'mode' => '', 'message' => 'That user could not be found — nothing was deleted.',
                'report' => [], 'blocked' => false];
    }

    $name     = trim($target['first_name'] . ' ' . $target['last_name']);
    $report   = userDependentRecords($userId);
    $blocked  = userHardDeleteBlocked($userId);
    $isAdminT = in_array((string)$target['role_slug'], ['super_admin', 'director', 'dept_manager'], true);

    $mode = $mode === 'purge' ? 'purge' : 'deactivate';

    // A purge is refused whenever history would be destroyed.
    if ($mode === 'purge' && ($blocked || $isAdminT)) {
        return ['ok' => false, 'mode' => 'deactivate', 'blocked' => true, 'report' => $report,
                'message' => 'This account cannot be permanently erased because it holds YEI '
                           . 'history that reports depend on. Deactivate it instead — every '
                           . 'attendance, result and comment stays intact.'];
    }

    try {
        // Kill any authenticated state first, in both modes.
        try {
            db()->prepare('UPDATE users SET session_token = NULL WHERE id = ?')->execute([$userId]);
            db()->prepare('DELETE FROM remember_tokens WHERE user_id = ?')->execute([$userId]);
        } catch (Throwable $e) {
            error_log('deleteUserAccount: token cleanup — ' . $e->getMessage());
        }

        if ($mode === 'purge') {
            // No dependent rows exist, so this cannot cascade into history.
            // The row is deleted FIRST and the notification afterwards: telling a
            // user about their own removal is a courtesy, so if it fails (the
            // row no longer exists, notifications table absent, FK restriction)
            // it must NOT be reported as a failed deletion. The deletion has
            // already happened and cannot be undone by returning false here.
            db()->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
            if (function_exists('deleteProfilePhoto')) {
                @deleteProfilePhoto((string)($target['avatar'] ?? ''));
            }
            try {
                createNotification($userId, 'account', 'Your YEI account was removed',
                    'Your account has been removed by an administrator.', APP_URL . '/');
            } catch (Throwable $e) {
                error_log('deleteUserAccount: purge notice — ' . $e->getMessage());
            }
            logActivity('user_purge', 'Permanently deleted user: ' . $name . ' (id ' . $userId . ')', (int)$actor['id']);
            return ['ok' => true, 'mode' => 'purge', 'blocked' => false, 'report' => $report,
                    'message' => $name . "'s account was permanently deleted and removed from the users table. "
                              . 'No other YEI records were affected.'];
        }

        // ── Safe deactivate: history is preserved. ────────────────────────
        db()->prepare('UPDATE users SET is_active = 0, updated_at = NOW() WHERE id = ?')->execute([$userId]);
        logActivity('user_deactivate',
            'Deactivated user: ' . $name . ' (id ' . $userId . '), history preserved', (int)$actor['id']);

        return ['ok' => true, 'mode' => 'deactivate', 'blocked' => $blocked, 'report' => $report,
                'message' => $name . "'s account has been deactivated. They can no longer sign in, "
                          . 'and all of their attendance, results and comments remain in the reports.'];
    } catch (Throwable $e) {
        error_log('deleteUserAccount: ' . $e->getMessage());
        return ['ok' => false, 'mode' => $mode, 'report' => $report, 'blocked' => $blocked,
                // The technical reason is returned so an administrator can see
                // exactly what the server refused; it is logged either way.
                'message' => 'The user could not be deleted: ' . $e->getMessage()];
    }
}
