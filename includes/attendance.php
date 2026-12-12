<?php
/**
 * includes/attendance.php — YMDEP Attendance & Result-Publication helpers
 * ============================================================================
 * ADDITIVE MODULE. It extends the EXISTING `attendance` table (already used by
 * modules/sessions/attendance.php and cron/process-sessions.php) instead of
 * introducing a second, parallel attendance system:
 *
 *   attendance.session_id  -> becomes NULLABLE (existing session rows untouched)
 *   attendance.course_id   -> NEW, the course for a COURSE_ENROLLMENT event
 *   attendance.source      -> NEW, HOW the attendance was produced
 *   attendance.event_key   -> NEW, deterministic dedupe key (UNIQUE)
 *   attendance.notes       -> NEW, optional facilitator remark
 *
 * Everything is created ON DEMAND and NON-DESTRUCTIVELY by
 * ensureAttendanceSchema(), following the pattern already used by
 * ensureContentApprovalColumns() / ensureProgramModulesSchema(). The same
 * statements also exist in database/attendance_results_migration.sql.
 *
 * All times are written in Africa/Kigali (TIMEZONE in config/config.php).
 */

if (!defined('APP_NAME')) {
    require_once __DIR__ . '/helpers.php';
}

/** Roles that are allowed to enrol in participant courses. */
const YMDEP_LEARNER_ROLES = ['participant', 'volunteer'];

/** Roles that must NEVER be able to enrol in participant courses. */
const YMDEP_NON_ENROLLING_ROLES = [
    'super_admin', 'director', 'dept_manager', 'facilitator', 'mentor', 'partner',
];

/** Canonical attendance source labels. */
const YMDEP_ATTENDANCE_SOURCES = [
    'SESSION_MANUAL'    => 'Marked by facilitator',
    'SESSION_JOIN'      => 'Session join',
    'SESSION_CRON'      => 'Automatic (session closed)',
    'COURSE_ENROLLMENT' => 'Course enrollment',
];

/**
 * True only for the participant/volunteer learner roles.
 * Used BOTH by the enrollment page (server-side rejection) and by the UI to
 * hide the "Enroll" button. The UI is only a convenience — enroll.php enforces
 * this again on the server before touching the database.
 */
function ymdepCanEnrollInCourses(?array $user = null): bool {
    $user = $user ?? currentUser();
    if (!$user) return false;
    if (in_array((string)($user['role_slug'] ?? ''), YMDEP_NON_ENROLLING_ROLES, true)) {
        return false;
    }
    return in_array((string)($user['role_slug'] ?? ''), YMDEP_LEARNER_ROLES, true);
}

/** Human label for an attendance source code. */
function attendanceSourceLabel(?string $source): string {
    $source = strtoupper(trim((string)$source));
    if ($source === '') return 'Not recorded';
    return YMDEP_ATTENDANCE_SOURCES[$source] ?? ucwords(str_replace('_', ' ', $source));
}

/**
 * Map a ROLE SLUG (from the database) to the attendance identity recorded for
 * a person. The browser never supplies this value.
 */
function attendanceTypeFromRole(?string $roleSlug): string {
    $slug = strtolower(trim((string)$roleSlug));
    return match ($slug) {
        'super_admin', 'director', 'dept_manager' => 'administrator',
        'facilitator' => 'facilitator',
        'mentor'      => 'mentor',
        'volunteer'   => 'volunteer',
        'partner'     => 'partner',
        default       => 'participant',
    };
}

/** Human label for an attendance identity/type value. */
function attendanceTypeLabel(?string $type): string {
    $type = strtolower(trim((string)$type));
    return match ($type) {
        'administrator' => 'Administrator',
        'facilitator'   => 'Facilitator',
        'mentor'        => 'Mentor',
        'volunteer'     => 'Volunteer',
        'partner'       => 'Partner',
        'participant', '' => 'Participant',
        default         => ucwords(str_replace('_', ' ', $type)),
    };
}

/** Current Africa/Kigali timestamp string for a DATETIME column. */
function ymdepKigaliNow(): string {
    return date('Y-m-d H:i:s'); // config/config.php sets Africa/Kigali globally
}

/**
 * The attendance_type recorded for an authenticated account.
 * Resolved from the database role — never from a browser field.
 */
function attendanceTypeForUser(int $userId): string {
    static $cache = [];
    if (isset($cache[$userId])) return $cache[$userId];

    $type = 'participant';
    try {
        $stmt = db()->prepare(
            'SELECT r.slug FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? LIMIT 1'
        );
        $stmt->execute([$userId]);
        $type = attendanceTypeFromRole((string)($stmt->fetchColumn() ?: ''));
    } catch (Throwable $e) {
        $type = 'participant';
    }
    $cache[$userId] = $type;
    return $type;
}

/** A unique, non-sequential public attendance reference. */
function newAttendanceCode(): string {
    return 'YMDEP-ATT-' . strtoupper(bin2hex(random_bytes(8)));
}

// ══════════════════════════════════════════════════════════════
// SCHEMA GUARD — non-destructive, idempotent
// ══════════════════════════════════════════════════════════════
function ensureAttendanceSchema(): bool {
    static $done = false;
    if ($done) return true;
    try {
        $pdo = db();
        $has = static function (string $table) use ($pdo): bool {
            return (bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($table))->fetchColumn();
        };
        if (!$has('attendance')) {
            error_log('ensureAttendanceSchema: attendance table missing');
            return false;
        }

        $cols = static function (string $table) use ($pdo): array {
            return $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
        };
        $idx = static function (string $table) use ($pdo): array {
            return $pdo->query("SHOW INDEX FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
        };

        // 1) session_id must allow NULL so a course event can use the same table.
        foreach ($cols('attendance') as $c) {
            if ($c['Field'] === 'session_id' && $c['Null'] === 'NO') {
                $pdo->exec('ALTER TABLE `attendance` MODIFY COLUMN `session_id` INT UNSIGNED DEFAULT NULL');
                break;
            }
        }

        // 2) Add the new columns only when genuinely missing.
        $attCols = array_column($cols('attendance'), 'Field');
        $add = [
            'course_id'       => 'ALTER TABLE `attendance` ADD COLUMN `course_id` INT UNSIGNED DEFAULT NULL AFTER `session_id`',
            'source'          => "ALTER TABLE `attendance` ADD COLUMN `source` VARCHAR(32) NOT NULL DEFAULT 'SESSION_MANUAL' AFTER `status`",
            'event_key'       => 'ALTER TABLE `attendance` ADD COLUMN `event_key` VARCHAR(191) DEFAULT NULL AFTER `source`',
            'notes'           => 'ALTER TABLE `attendance` ADD COLUMN `notes` VARCHAR(255) DEFAULT NULL AFTER `event_key`',
            'exit_time'       => 'ALTER TABLE `attendance` ADD COLUMN `exit_time` DATETIME DEFAULT NULL AFTER `join_time`',
            'duration_minutes'=> 'ALTER TABLE `attendance` ADD COLUMN `duration_minutes` SMALLINT UNSIGNED DEFAULT NULL AFTER `exit_time`',
            'attendance_code' => 'ALTER TABLE `attendance` ADD COLUMN `attendance_code` VARCHAR(64) DEFAULT NULL',
            'attendance_type' => "ALTER TABLE `attendance` ADD COLUMN `attendance_type` VARCHAR(32) NOT NULL DEFAULT 'participant'",
        ];
        $addedCode = false;
        $addedType = false;
        foreach ($add as $name => $sql) {
            if (!in_array($name, $attCols, true)) {
                $pdo->exec($sql);
                if ($name === 'attendance_code') $addedCode = true;
                if ($name === 'attendance_type') $addedType = true;
            }
        }

        // 2b) Back-fill the unique attendance reference and the recorded type
        //     for rows that existed before these columns were added. The code
        //     check also repairs rows left blank by an interrupted earlier run,
        //     so the unique index below can be created.
        $needsCodeBackfill = $addedCode;
        if (!$needsCodeBackfill) {
            try {
                $needsCodeBackfill = (bool)$pdo->query(
                    "SELECT 1 FROM `attendance`
                      WHERE `attendance_code` IS NULL OR `attendance_code` = '' LIMIT 1"
                )->fetchColumn();
            } catch (Throwable $e) {
                error_log('ensureAttendanceSchema: attendance_code check - ' . $e->getMessage());
            }
        }
        if ($needsCodeBackfill) {
            try {
                $pdo->exec("UPDATE `attendance`
                               SET `attendance_code` = CONCAT('YMDEP-ATT-', LPAD(`id`, 8, '0'))
                             WHERE `attendance_code` IS NULL OR `attendance_code` = ''");
            } catch (Throwable $e) {
                error_log('ensureAttendanceSchema: attendance_code backfill - ' . $e->getMessage());
            }
        }
        if ($addedType) {
            try {
                $pdo->exec("UPDATE `attendance` a
                              JOIN `users` u ON u.id = a.user_id
                              JOIN `roles` r ON r.id = u.role_id
                               SET a.`attendance_type` = CASE
                                     WHEN r.slug IN ('super_admin','director','dept_manager') THEN 'administrator'
                                     WHEN r.slug = 'facilitator' THEN 'facilitator'
                                     WHEN r.slug = 'mentor'      THEN 'mentor'
                                     WHEN r.slug = 'volunteer'   THEN 'volunteer'
                                     WHEN r.slug = 'partner'     THEN 'partner'
                                     ELSE 'participant'
                                   END");
            } catch (Throwable $e) {
                error_log('ensureAttendanceSchema: attendance_type backfill - ' . $e->getMessage());
            }
        }

        // 3) Indexes used by the report queries + the dedupe guarantee.
        $idxNames = array_unique(array_column($idx('attendance'), 'Key_name'));
        if (!in_array('course_id', $idxNames, true)) {
            $pdo->exec('ALTER TABLE `attendance` ADD KEY `course_id` (`course_id`)');
        }
        if (!in_array('user_id', $idxNames, true)) {
            $pdo->exec('ALTER TABLE `attendance` ADD KEY `user_id` (`user_id`)');
        }
        if (!in_array('join_time', $idxNames, true)) {
            $pdo->exec('ALTER TABLE `attendance` ADD KEY `join_time` (`join_time`)');
        }
        if (!in_array('uq_attendance_event', $idxNames, true)) {
            try {
                $duplicateEvent = $pdo->query(
                    "SELECT 1 FROM `attendance`
                      WHERE `event_key` IS NOT NULL AND `event_key` <> ''
                      GROUP BY `event_key` HAVING COUNT(*) > 1 LIMIT 1"
                )->fetchColumn();
                if ($duplicateEvent) {
                    // Never delete or merge attendance history automatically.
                    error_log('ensureAttendanceSchema: duplicate event_key rows prevent uq_attendance_event');
                } else {
                    $pdo->exec('ALTER TABLE `attendance` ADD UNIQUE KEY `uq_attendance_event` (`event_key`)');
                }
            } catch (Throwable $e) {
                error_log('ensureAttendanceSchema: event_key index - ' . $e->getMessage());
            }
        }
        if (!in_array('uq_attendance_code', $idxNames, true)) {
            try {
                $pdo->exec('ALTER TABLE `attendance` ADD UNIQUE KEY `uq_attendance_code` (`attendance_code`)');
            } catch (Throwable $e) {
                error_log('ensureAttendanceSchema: attendance_code index - ' . $e->getMessage());
            }
        }

        // One row per user per session is the core uniqueness rule. The base
        // schema already has UNIQUE(session_id,user_id); this adds it safely on
        // installations whose table was created another way.
        $hasSessionUserUnique = false;
        $byKey = [];
        foreach ($idx('attendance') as $ix) {
            if ((int)$ix['Non_unique'] === 0
                && in_array($ix['Column_name'], ['session_id', 'user_id'], true)) {
                $byKey[$ix['Key_name']][] = $ix['Column_name'];
            }
        }
        foreach ($byKey as $colsInKey) {
            if (in_array('session_id', $colsInKey, true) && in_array('user_id', $colsInKey, true)) {
                $hasSessionUserUnique = true;
                break;
            }
        }
        if (!$hasSessionUserUnique) {
            try {
                $duplicatePair = $pdo->query(
                    "SELECT 1 FROM `attendance`
                      WHERE `session_id` IS NOT NULL AND `user_id` IS NOT NULL
                      GROUP BY `session_id`, `user_id` HAVING COUNT(*) > 1 LIMIT 1"
                )->fetchColumn();
                if ($duplicatePair) {
                    // Keep the historical rows intact; report the conflict for
                    // an administrator to resolve manually.
                    error_log('ensureAttendanceSchema: duplicate session/user rows prevent a unique index');
                } else {
                    $pdo->exec('ALTER TABLE `attendance` ADD UNIQUE KEY `uq_attendance_session_user` (`session_id`,`user_id`)');
                }
            } catch (Throwable $e) {
                error_log('ensureAttendanceSchema: session/user unique index - ' . $e->getMessage());
            }
        }

        // 4) Smallest safe schema extension: attendance_intervals
        // Supports participants leaving and rejoining without overwriting earlier durations
        if (!$has('attendance_intervals')) {
            try {
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS `attendance_intervals` (
                        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        `session_id` INT UNSIGNED NOT NULL,
                        `user_id` INT UNSIGNED NOT NULL,
                        `join_time` DATETIME NOT NULL,
                        `exit_time` DATETIME DEFAULT NULL,
                        `duration_minutes` INT UNSIGNED DEFAULT NULL,
                        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        KEY `idx_sess_user` (`session_id`, `user_id`),
                        KEY `idx_join_time` (`join_time`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
                );
            } catch (Throwable $e) {
                error_log('ensureAttendanceSchema: attendance_intervals table - ' . $e->getMessage());
            }
        }

        $done = true;
        return true;
    } catch (Throwable $e) {
        error_log('ensureAttendanceSchema: ' . $e->getMessage());
        return false;
    }
}

/** True when the new attendance columns are actually usable. */
function attendanceSchemaReady(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    if (!ensureAttendanceSchema()) return $ok = false;
    try {
        $have = db()->query('SHOW COLUMNS FROM `attendance`')->fetchAll(PDO::FETCH_COLUMN);
        $ok = in_array('course_id', $have, true)
           && in_array('event_key', $have, true)
           && in_array('attendance_code', $have, true)
           && in_array('attendance_type', $have, true);
    } catch (Throwable $e) {
        $ok = false;
    }
    return $ok;
}

// ══════════════════════════════════════════════════════════════
// RECORDING — automatic attendance events (idempotent)
// ══════════════════════════════════════════════════════════════
/**
 * Insert ONE attendance row for a real-world event, safely.
 *
 * Dedupe is enforced at the DATABASE level by the UNIQUE index on
 * attendance.event_key, so a double-clicked button, a retried POST or a page
 * refresh can never create a second row for the same event.
 *
 * @param string   $source One of the YMDEP_ATTENDANCE_SOURCES codes.
 * @param int|null $sessionId Session id, or null for a course event.
 * @param int|null $courseId  Course id, or null for a session event.
 * @param string   $eventKey Deterministic dedupe key.
 * @return bool True when a row exists for this event afterwards.
 */
function recordAttendanceEvent(
    int $userId,
    string $source,
    ?int $sessionId = null,
    ?int $courseId = null,
    string $eventKey = '',
    string $status = 'present',
    ?string $notes = null
): bool {
    if ($userId <= 0) return false;
    if (!attendanceSchemaReady()) return false;
    if (!in_array($source, array_keys(YMDEP_ATTENDANCE_SOURCES), true)) $source = 'SESSION_MANUAL';
    if (!in_array($status, ['present', 'late', 'partial', 'absent'], true)) $status = 'present';

    try {
        $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        $now = ymdepKigaliNow();
        $attendanceCode = newAttendanceCode();
        $attendanceType = attendanceTypeForUser($userId);

        if ($source === 'SESSION_JOIN') {
            /*
             * The table already carries UNIQUE(session_id, user_id) from the
             * original schema, so a facilitator (or the cron "absent" sweep) may
             * already have a row for this participant + session. A real join must
             * therefore UPGRADE that row instead of being silently discarded by
             * ON DUPLICATE KEY — otherwise a participant who genuinely joined
             * could still show as 'absent'.
             * Any other status is left untouched so a manual mark is never
             * overwritten by a page refresh.
             */
            db()->prepare(
                'INSERT INTO attendance
                    (session_id, course_id, user_id, join_time, duration_minutes, status, source, event_key, notes, ip_address, attendance_code, attendance_type)
                 VALUES (?,?,?,?,NULL,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                    attendance_code = COALESCE(attendance_code, VALUES(attendance_code)),
                    attendance_type = VALUES(attendance_type),
                    id = id'
            )->execute([
                $sessionId, $courseId, $userId, $now, $status,
                $source, $eventKey !== '' ? $eventKey : null, $notes, $ip,
                $attendanceCode, $attendanceType,
            ]);

            if ($status === 'present') {
                db()->prepare(
                    "UPDATE attendance
                     SET join_time = ?, status = 'present', source = ?,
                         event_key = COALESCE(event_key, ?),
                         attendance_code = COALESCE(attendance_code, ?),
                         attendance_type = ?
                     WHERE session_id = ? AND user_id = ? AND status = 'absent'"
                )->execute([$now, $source, $eventKey !== '' ? $eventKey : null,
                            $attendanceCode, $attendanceType, $sessionId, $userId]);
            }
            return true;
        }

        db()->prepare(
            'INSERT INTO attendance
                (session_id, course_id, user_id, join_time, duration_minutes, status, source, event_key, notes, ip_address, attendance_code, attendance_type)
             VALUES (?,?,?,?,NULL,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
                attendance_code = COALESCE(attendance_code, VALUES(attendance_code)),
                attendance_type = VALUES(attendance_type),
                id = id'
        )->execute([
            $sessionId,
            $courseId,
            $userId,
            $now,
            $status,
            $source,
            $eventKey !== '' ? $eventKey : null,
            $notes,
            $ip,
            $attendanceCode,
            $attendanceType,
        ]);
        return true;
    } catch (Throwable $e) {
        error_log('recordAttendanceEvent: ' . $e->getMessage());
        return false;
    }
}

/**
 * Automatic attendance for a successful COURSE ENROLLMENT.
 * Called from modules/courses/enroll.php right after the enrollment row is
 * created. One event per participant per course, forever.
 */
function recordCourseEnrollmentAttendance(int $courseId, int $userId): bool {
    if ($courseId <= 0 || $userId <= 0) return false;
    return recordAttendanceEvent(
        userId:       $userId,
        source:       'COURSE_ENROLLMENT',
        sessionId:    null,
        courseId:     $courseId,
        eventKey:     'COURSE_ENROLLMENT:' . $courseId . ':' . $userId,
        status:       'present',
        notes:        'Automatic attendance recorded on course enrollment',
    );
}

/**
 * Automatic attendance for an online SESSION JOIN.
 * Called from modules/sessions/join.php. Re-joining the same session creates an interval
 * in attendance_intervals so multiple attendance periods accumulate accurately.
 */
function recordSessionJoinAttendance(int $sessionId, int $userId): bool {
    if ($sessionId <= 0 || $userId <= 0) return false;
    $ok = recordAttendanceEvent(
        userId:       $userId,
        source:       'SESSION_JOIN',
        sessionId:    $sessionId,
        courseId:     null,
        eventKey:     'SESSION_JOIN:' . $sessionId . ':' . $userId,
        status:       'present',
        notes:        'Automatic attendance recorded when the participant joined the online session',
    );
    if ($ok) {
        recordAttendanceIntervalJoin($sessionId, $userId);
    }
    return $ok;
}

/**
 * Close the attendance records of a session when the room ends (scheduled end
 * reached or the host ends it early). Idempotent: rows already finalised keep
 * their real exit time and duration.
 *
 * This is shared by cron/process-sessions.php and endLiveSession() so an early
 * host end no longer waits for the scheduled end to write the final records.
 */
function finalizeSessionAttendance(int $sessionId, ?string $now = null): void {
    if ($sessionId <= 0) return;
    $now = $now !== null && trim($now) !== '' ? $now : ymdepKigaliNow();

    try {
        db()->prepare(
            'UPDATE attendance
                SET exit_time = COALESCE(exit_time, ?),
                    duration_minutes = TIMESTAMPDIFF(MINUTE, join_time, COALESCE(exit_time, ?))
              WHERE session_id = ? AND duration_minutes IS NULL'
        )->execute([$now, $now, $sessionId]);
    } catch (Throwable $e) {
        error_log('finalizeSessionAttendance durations: ' . $e->getMessage());
    }

    // late / partial is measured against the SESSION row. The old query
    // referenced session_date/start_time on the attendance table, where those
    // columns do not exist, which aborted the cron before the session status
    // could be updated.
    try {
        db()->prepare(
            "UPDATE attendance a
               JOIN sessions s ON s.id = a.session_id
                SET a.status = CASE
                     WHEN TIMESTAMPDIFF(MINUTE, a.join_time, CONCAT(s.session_date, ' ', s.start_time)) < -10 THEN 'late'
                     WHEN TIMESTAMPDIFF(MINUTE, a.join_time, CONCAT(s.session_date, ' ', s.start_time)) < -5  THEN 'partial'
                     ELSE a.status END
              WHERE a.session_id = ? AND a.status = 'present'"
        )->execute([$sessionId]);
    } catch (Throwable $e) {
        error_log('finalizeSessionAttendance status: ' . $e->getMessage());
    }

    // Enrolled members who never joined are marked absent (history preserved).
    try {
        db()->prepare(
            "INSERT IGNORE INTO attendance
                (session_id, user_id, join_time, exit_time, duration_minutes, status)
             SELECT ?, u.id, ?, ?, 0, 'absent'
               FROM users u
               JOIN session_enrollments se ON se.user_id = u.id
              WHERE se.session_id = ?"
        )->execute([$sessionId, $now, $now, $sessionId]);
    } catch (Throwable $e) {
        // session_enrollments is optional; keep the finalised rows either way.
    }
}

/**
 * Record a new joining interval for a participant in a session.
 * Idempotent against immediate page refreshes (within 60 seconds).
 */
function recordAttendanceIntervalJoin(int $sessionId, int $userId): void {
    if ($sessionId <= 0 || $userId <= 0) return;
    try {
        $pdo = db();
        $hasTable = (bool)$pdo->query("SHOW TABLES LIKE 'attendance_intervals'")->fetchColumn();
        if (!$hasTable) return;

        // Check if an open interval already exists (avoid duplicate on fast reload)
        $stmt = $pdo->prepare(
            'SELECT id, join_time FROM attendance_intervals
             WHERE session_id = ? AND user_id = ? AND exit_time IS NULL
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$sessionId, $userId]);
        $open = $stmt->fetch();
        if ($open) {
            return;
        }

        $now = ymdepKigaliNow();
        $pdo->prepare(
            'INSERT INTO attendance_intervals (session_id, user_id, join_time) VALUES (?, ?, ?)'
        )->execute([$sessionId, $userId, $now]);
    } catch (Throwable $e) {
        error_log('recordAttendanceIntervalJoin: ' . $e->getMessage());
    }
}

/**
 * Record leaving a session: closes the open interval and sums all intervals
 * to update the parent attendance row duration.
 */
function recordAttendanceIntervalLeave(int $sessionId, int $userId): int {
    if ($sessionId <= 0 || $userId <= 0) return 0;
    try {
        $pdo = db();
        $hasTable = (bool)$pdo->query("SHOW TABLES LIKE 'attendance_intervals'")->fetchColumn();
        $now = ymdepKigaliNow();

        if ($hasTable) {
            $stmt = $pdo->prepare(
                'SELECT id, join_time FROM attendance_intervals
                 WHERE session_id = ? AND user_id = ? AND exit_time IS NULL
                 ORDER BY id DESC LIMIT 1'
            );
            $stmt->execute([$sessionId, $userId]);
            $open = $stmt->fetch();
            if ($open) {
                $diffSec = max(0, strtotime($now) - strtotime((string)$open['join_time']));
                $durMin = max(1, (int)round($diffSec / 60));
                $pdo->prepare(
                    'UPDATE attendance_intervals SET exit_time = ?, duration_minutes = ? WHERE id = ?'
                )->execute([$now, $durMin, (int)$open['id']]);
            }

            // Sum all intervals for this session and user
            $stmt = $pdo->prepare(
                'SELECT COALESCE(SUM(duration_minutes), 0) FROM attendance_intervals
                 WHERE session_id = ? AND user_id = ?'
            );
            $stmt->execute([$sessionId, $userId]);
            $totalMin = (int)$stmt->fetchColumn();

            if ($totalMin > 0) {
                $pdo->prepare(
                    'UPDATE attendance SET exit_time = ?, duration_minutes = ?
                     WHERE session_id = ? AND user_id = ?'
                )->execute([$now, $totalMin, $sessionId, $userId]);
                return $totalMin;
            }
        }

        // Fallback if no interval table: single-interval calculation
        $pdo->prepare(
            'UPDATE attendance
                SET exit_time = ?,
                    duration_minutes = GREATEST(1, TIMESTAMPDIFF(MINUTE, join_time, ?))
              WHERE session_id = ? AND user_id = ?'
        )->execute([$now, $now, $sessionId, $userId]);

        $stmt = $pdo->prepare('SELECT duration_minutes FROM attendance WHERE session_id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$sessionId, $userId]);
        return (int)($stmt->fetchColumn() ?: 0);
    } catch (Throwable $e) {
        error_log('recordAttendanceIntervalLeave: ' . $e->getMessage());
        return 0;
    }
}

// ══════════════════════════════════════════════════════════════
// REPORTING — scoped, filtered, aggregated attendance queries
// ══════════════════════════════════════════════════════════════
/**
 * Build the WHERE clause that limits the report to what the viewer may see.
 *
 *  - admin / director / dept_manager : every attendance row in YMDEP
 *  - facilitator : rows for COURSES in their own department, plus rows for the
 *                  SESSIONS they facilitate (department isolation preserved)
 *  - mentor      : rows for COURSES in the department they registered for
 *  - anyone else : only their own rows
 *
 * Returns [sql, params]. Never trusts anything from the browser.
 */
function attendanceScopeClause(?array $viewer): array {
    $viewer = $viewer ?? currentUser();
    $role   = (string)($viewer['role_slug'] ?? '');
    $uid    = (int)($viewer['id'] ?? 0);

    if (in_array($role, ['super_admin', 'director', 'dept_manager'], true)) {
        return ['1=1', []];
    }

    if ($role === 'facilitator') {
        return [
            '(a.user_id = ?
              OR a.course_id IN (SELECT c.id FROM courses c WHERE c.department_id = ?)
              OR a.session_id IN (SELECT s.id FROM sessions s WHERE s.facilitator_id = ?))',
            [$uid, facilitatorDepartmentId($viewer), $uid],
        ];
    }

    if ($role === 'mentor') {
        return [
            '(a.user_id = ?
              OR a.course_id IN (SELECT c.id FROM courses c WHERE c.department_id = ?))',
            [$uid, facilitatorDepartmentId($viewer)],
        ];
    }

    // Participants/volunteers/partners: their own attendance only.
    return ['a.user_id = ?', [$uid]];
}

/** Normalise raw GET filters into safe, bounded values (always bound as params). */
function attendanceFiltersFromRequest(array $get): array {
    $q        = trim((string)($get['q'] ?? ''));
    $year     = trim((string)($get['year'] ?? ''));
    $level    = trim((string)($get['level'] ?? ''));
    $minCount = trim((string)($get['min_attendance'] ?? ''));
    $source   = trim((string)($get['source'] ?? ''));

    return [
        'q'              => mb_substr($q, 0, 120),
        'year'           => mb_substr($year, 0, 40),
        'level'          => mb_substr($level, 0, 120),
        'min_attendance' => ($minCount !== '' && is_numeric($minCount)) ? max(0, (int)$minCount) : null,
        'source'         => in_array($source, array_keys(YMDEP_ATTENDANCE_SOURCES), true) ? $source : '',
    ];
}

/**
 * The attendee summary report.
 *
 * ONE ROW PER PARTICIPANT (never one row per course), sorted by attendance
 * count DESC with a stable alphabetical secondary sort, exactly as required.
 * Filtering, counting, grouping and sorting all happen in MySQL — the browser
 * only ever receives the current page.
 *
 * @return array{rows:array,total:int,page:int,per_page:int,total_pages:int}
 */
function attendanceSummaryReport(?array $viewer, array $filters, int $page = 1, int $perPage = 25): array {
    $perPage = max(5, min(100, $perPage));
    $empty = ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'total_pages' => 1];
    if (!attendanceSchemaReady()) return $empty;

    // GROUP_CONCAT defaults to a 1024-byte cap, which would silently truncate the
    // "Courses/Sessions Attended" cell for an active participant. Raise it for
    // this connection only; failure here is harmless (the value is still valid).
    try {
        db()->exec('SET SESSION group_concat_max_len = 65535');
    } catch (Throwable $e) {
        error_log('attendanceSummaryReport group_concat_max_len: ' . $e->getMessage());
    }

    [$scopeSql, $params] = attendanceScopeClause($viewer);
    $where = [$scopeSql];

    // Partial search across name, telephone and email.
    if ($filters['q'] !== '') {
        $where[] = '(u.first_name LIKE ? OR u.last_name LIKE ? OR u.phone LIKE ? OR u.email LIKE ? OR CONCAT(u.first_name," ",u.last_name) LIKE ?)';
        $like = '%' . $filters['q'] . '%';
        array_push($params, $like, $like, $like, $like, $like);
    }
    // Academic year and level are stored as free text on `users`.
    if ($filters['year'] !== '') {
        $where[]  = 'u.year_of_study LIKE ?';
        $params[] = '%' . $filters['year'] . '%';
    }
    if ($filters['level'] !== '') {
        $where[] = '(u.combination LIKE ? OR u.academic_level LIKE ?)';
        $like = '%' . $filters['level'] . '%';
        array_push($params, $like, $like);
    }
    if ($filters['source'] !== '') {
        $where[]  = 'a.source = ?';
        $params[] = $filters['source'];
    }

    $whereSql = implode(' AND ', $where);

    // HAVING keeps the attendance-count filter inside the database.
    $having = '';
    if (!empty($filters['min_attendance'])) {
        $having   = ' HAVING total_attendance >= ?';
        $params[] = (int)$filters['min_attendance'];
    }

    try {
        $stmt = db()->prepare(
            "SELECT COUNT(*) FROM (
                SELECT u.id, COUNT(a.id) AS total_attendance
                FROM attendance a
                JOIN users u ON u.id = a.user_id
                WHERE $whereSql
                GROUP BY u.id$having
            ) t"
        );
        $stmt->execute($params);
        $total = (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        error_log('attendanceSummaryReport count: ' . $e->getMessage());
        return $empty;
    }

    $totalPages = max(1, (int)ceil($total / $perPage));
    $page       = max(1, min($page, $totalPages));
    $offset     = ($page - 1) * $perPage;

    // GROUP_CONCAT puts every attended course/session name in ONE cell.
    $sql = "SELECT
                u.id AS user_id, u.first_name, u.last_name, u.phone, u.email,
                u.year_of_study, u.combination, u.academic_level,
                u.province, u.school_organization,
                COUNT(a.id) AS total_attendance,
                GROUP_CONCAT(DISTINCT COALESCE(c.title, s.title)
                             ORDER BY COALESCE(c.title, s.title) SEPARATOR ', ') AS attended_items
            FROM attendance a
            JOIN users u ON u.id = a.user_id
            LEFT JOIN courses  c ON c.id = a.course_id
            LEFT JOIN sessions s ON s.id = a.session_id
            WHERE $whereSql
            GROUP BY u.id, u.first_name, u.last_name, u.phone, u.email,
                     u.year_of_study, u.combination, u.academic_level,
                     u.province, u.school_organization
            $having
            ORDER BY total_attendance DESC, u.first_name ASC, u.last_name ASC
            LIMIT $perPage OFFSET $offset";

    try {
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log('attendanceSummaryReport rows: ' . $e->getMessage());
        return $empty;
    }

    foreach ($rows as $i => $row) {
        $rows[$i]['rank'] = $offset + $i + 1;
    }

    return ['rows' => $rows, 'total' => $total, 'page' => $page,
            'per_page' => $perPage, 'total_pages' => $totalPages];
}

/**
 * One participant's individual attendance events (for the details view and the
 * detailed export). Scope-checked exactly like the summary report, so a mentor
 * or facilitator can never read a participant outside their scope.
 */
function attendanceDetailFor(?array $viewer, int $userId, int $limit = 500): array {
    if ($userId <= 0 || !attendanceSchemaReady()) return [];

    [$scopeSql, $params] = attendanceScopeClause($viewer);
    $limit = max(1, min(2000, $limit));

    $sql = "SELECT a.id, a.user_id, a.session_id, a.course_id, a.join_time, a.status,
                   a.source, a.duration_minutes, a.notes,
                   u.first_name, u.last_name, u.phone, u.email,
                   u.year_of_study, u.combination, u.academic_level,
                   c.title AS course_title, s.title AS session_title, s.session_date
            FROM attendance a
            JOIN users u ON u.id = a.user_id
            LEFT JOIN courses  c ON c.id = a.course_id
            LEFT JOIN sessions s ON s.id = a.session_id
            WHERE $scopeSql AND a.user_id = ?
            ORDER BY a.join_time DESC, a.id DESC
            LIMIT $limit";

    try {
        $stmt = db()->prepare($sql);
        $stmt->execute(array_merge($params, [$userId]));
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log('attendanceDetailFor: ' . $e->getMessage());
        return [];
    }
}

/** Best-effort "Level" label for the report (combination, else academic level). */
function attendanceLevelLabel(array $row): string {
    $combination = trim((string)($row['combination'] ?? ''));
    if ($combination !== '') return $combination;
    $academic = trim((string)($row['academic_level'] ?? ''));
    return $academic !== '' ? $academic : '—';
}

/** Best-effort "Academic Year" label for the report. */
function attendanceYearLabel(array $row): string {
    $year = trim((string)($row['year_of_study'] ?? ''));
    return $year !== '' ? $year : '—';
}

// ══════════════════════════════════════════════════════════════
// EXPORT HELPERS — CSV / Excel, respecting the applied filters
// ══════════════════════════════════════════════════════════════
/** UTF-8 BOM so Excel renders accents and commas correctly. */
function attendanceCsvBom(): string { return "\xEF\xBB\xBF"; }

/**
 * Stream a CSV file straight to the browser.
 * fputcsv() quotes/escapes commas, quotes and newlines automatically, so a
 * name such as "Jean, Jr" or a course title containing a comma is safe.
 */
function sendAttendanceCsv(array $header, array $rows, string $filename): void {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'w');
    fwrite($out, attendanceCsvBom());
    fputcsv($out, $header);
    foreach ($rows as $row) fputcsv($out, $row);
    fclose($out);
    exit;
}

/**
 * Stream a genuine .xlsx workbook without any third-party library.
 * A .xlsx file is a ZIP container of XML parts, so we assemble the minimal,
 * specification-compliant package in a temp folder and stream it out.
 * If the ZIP extension is unavailable we fall back to CSV rather than failing.
 */
function sendAttendanceXlsx(string $sheetName, array $header, array $rows, string $filename): void {
    $fallback = preg_replace('/\.xlsx$/', '.csv', $filename);
    if (!class_exists('ZipArchive')) sendAttendanceCsv($header, $rows, $fallback);

    $tmp = sys_get_temp_dir() . '/ymdep_att_' . bin2hex(random_bytes(6));
    foreach (['/_rels', '/xl/_rels', '/xl/worksheets'] as $sub) {
        if (!is_dir($tmp . $sub) && !@mkdir($tmp . $sub, 0777, true) && !is_dir($tmp . $sub)) {
            sendAttendanceCsv($header, $rows, $fallback);
        }
    }

    // Strip characters XML 1.0 cannot represent, then escape properly.
    $esc = static function ($v): string {
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string)$v);
        return htmlspecialchars((string)$v, ENT_QUOTES | ENT_XML1, 'UTF-8');
    };
    // 0 -> A, 25 -> Z, 26 -> AA ...
    $cellRef = static function (int $col, int $row): string {
        $letters = '';
        for ($i = $col; $i >= 0; $i = intdiv($i, 26) - 1) {
            $letters = chr(65 + ($i % 26)) . $letters;
        }
        return $letters . $row;
    };

    $sheetRows = '';
    foreach (array_merge([$header], $rows) as $r => $row) {
        $cells = '';
        foreach (array_values((array)$row) as $c => $value) {
            $ref = $cellRef($c, $r + 1);
            if (is_int($value) || is_float($value)) {
                $cells .= '<c r="' . $ref . '"><v>' . $value . '</v></c>';
            } else {
                $cells .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">'
                        . $esc($value) . '</t></is></c>';
            }
        }
        $sheetRows .= '<row r="' . ($r + 1) . '">' . $cells . '</row>';
    }

    $parts = [
        '[Content_Types].xml' =>
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '</Types>',
        '_rels/.rels' =>
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>',
        'xl/workbook.xml' =>
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'
            . '<sheet name="' . $esc(mb_substr($sheetName, 0, 31)) . '" sheetId="1" r:id="rId1"/>'
            . '</sheets></workbook>',
        'xl/_rels/workbook.xml.rels' =>
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '</Relationships>',
        'xl/worksheets/sheet1.xml' =>
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetData>' . $sheetRows . '</sheetData></worksheet>',
    ];
    foreach ($parts as $rel => $xml) @file_put_contents($tmp . '/' . $rel, $xml);

    $zipPath = $tmp . '/report.xlsx';
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        sendAttendanceCsv($header, $rows, $fallback);
    }
    foreach (array_keys($parts) as $rel) $zip->addFile($tmp . '/' . $rel, $rel);
    $zip->close();

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('Cache-Control: no-store');
    header('Content-Length: ' . (string)filesize($zipPath));
    readfile($zipPath);

    @unlink($zipPath);
    foreach (array_keys($parts) as $rel) @unlink($tmp . '/' . $rel);
    @rmdir($tmp . '/_rels'); @rmdir($tmp . '/xl/_rels'); @rmdir($tmp . '/xl/worksheets');
    @rmdir($tmp . '/xl'); @rmdir($tmp);
    exit;
}

// ══════════════════════════════════════════════════════════════
// PHASE 3 — ASSESSMENT ENGINE SCHEMA GUARD
// ══════════════════════════════════════════════════════════════
/**
 * Non-destructive, idempotent guard for Phase 3 assessment columns.
 * Adds multiple_answer/long_answer types, rubric, scoring_policy,
 * marker columns on responses, and objective/subjective split on attempts.
 */
function ensureAssessmentSchema(): bool {
    static $done = false;
    if ($done) return true;
    try {
        $pdo = db();
        $tableExists = static fn(string $t) => (bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn();
        if (!$tableExists('test_questions') || !$tableExists('test_responses') || !$tableExists('test_attempts')) {
            return false;
        }

        // 1) Widen question_type ENUM
        $row = $pdo->query("SHOW COLUMNS FROM `test_questions` LIKE 'question_type'")->fetch();
        if ($row && strpos((string)$row['Type'], 'multiple_answer') === false) {
            $pdo->exec("ALTER TABLE `test_questions` MODIFY COLUMN `question_type`
                ENUM('multiple_choice','multiple_answer','true_false','short_answer','long_answer')
                NOT NULL DEFAULT 'multiple_choice'");
        }

        // 2-3) scoring_policy and rubric
        $qCols = $pdo->query("SHOW COLUMNS FROM `test_questions`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('scoring_policy', $qCols, true)) {
            $pdo->exec("ALTER TABLE `test_questions`
                ADD COLUMN `scoring_policy` ENUM('exact','partial') NOT NULL DEFAULT 'exact' AFTER `points`");
        }
        if (!in_array('rubric', $qCols, true)) {
            $pdo->exec('ALTER TABLE `test_questions` ADD COLUMN `rubric` TEXT DEFAULT NULL AFTER `scoring_policy`');
        }

        // 4-7) Marker columns on test_responses
        $rCols = $pdo->query("SHOW COLUMNS FROM `test_responses`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('marker_id', $rCols, true)) {
            $pdo->exec('ALTER TABLE `test_responses`
                ADD COLUMN `marker_id`    INT UNSIGNED DEFAULT NULL AFTER `points_earned`,
                ADD COLUMN `marked_at`    DATETIME DEFAULT NULL     AFTER `marker_id`,
                ADD COLUMN `marker_notes` TEXT DEFAULT NULL         AFTER `marked_at`,
                ADD COLUMN `feedback`     TEXT DEFAULT NULL         AFTER `marker_notes`');
        }

        // 8-10) Objective/subjective split + finalization on test_attempts
        $aCols = $pdo->query("SHOW COLUMNS FROM `test_attempts`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('course_id', $aCols, true)) {
            $pdo->exec('ALTER TABLE `test_attempts` ADD COLUMN `course_id` INT UNSIGNED DEFAULT NULL AFTER `test_id`');
            $aCols = $pdo->query("SHOW COLUMNS FROM `test_attempts`")->fetchAll(PDO::FETCH_COLUMN);
        }
        if (!in_array('objective_score', $aCols, true)) {
            $pdo->exec('ALTER TABLE `test_attempts`
                ADD COLUMN `objective_score`  DECIMAL(7,2) DEFAULT NULL AFTER `percentage`,
                ADD COLUMN `subjective_score` DECIMAL(7,2) DEFAULT NULL AFTER `objective_score`,
                ADD COLUMN `is_finalized`     TINYINT(1) NOT NULL DEFAULT 0 AFTER `subjective_score`');
        }

        // 11) total_marks & max_attempts on tests
        $tCols = $pdo->query("SHOW COLUMNS FROM `tests`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('total_marks', $tCols, true)) {
            $pdo->exec('ALTER TABLE `tests` ADD COLUMN `total_marks` DECIMAL(7,2) DEFAULT NULL AFTER `passing_score`');
        }
        if (!in_array('max_attempts', $tCols, true)) {
            $pdo->exec('ALTER TABLE `tests` ADD COLUMN `max_attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 1 AFTER `time_limit_minutes`');
        }

        // 11b) Widen attempts score columns: DECIMAL(5,2) silently caps totals
        //      at 999.99 raw marks, which truncates large assessments.
        foreach (['score', 'total_points'] as $col) {
            $row = $pdo->query("SHOW COLUMNS FROM `test_attempts` LIKE '$col'")->fetch();
            if ($row && stripos((string)$row['Type'], 'decimal(5,2)') !== false) {
                $pdo->exec("ALTER TABLE `test_attempts` MODIFY COLUMN `$col` DECIMAL(7,2) DEFAULT NULL");
            }
        }

        // 11c) Overall marker comment (one comment per attempt, optional).
        $aCols2 = $pdo->query("SHOW COLUMNS FROM `test_attempts`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('marker_comment', $aCols2, true)) {
            $pdo->exec('ALTER TABLE `test_attempts` ADD COLUMN `marker_comment` TEXT DEFAULT NULL AFTER `is_finalized`');
        }

        // 11d) Unique response guard: one row per attempt + question so a racing
        //      double-submit can never duplicate marks. Only added when no
        //      duplicates already exist (existing data is never destroyed).
        $dupes = (int)$pdo->query(
            'SELECT COUNT(*) FROM (
                SELECT attempt_id, question_id FROM test_responses
                GROUP BY attempt_id, question_id HAVING COUNT(*) > 1
             ) d'
        )->fetchColumn();
        $idxNames2 = array_unique(array_column(
            $pdo->query("SHOW INDEX FROM `test_responses`")->fetchAll(PDO::FETCH_ASSOC), 'Key_name'
        ));
        if ($dupes === 0 && !in_array('uq_attempt_question', $idxNames2, true)) {
            try {
                $pdo->exec('ALTER TABLE `test_responses` ADD UNIQUE KEY `uq_attempt_question` (`attempt_id`,`question_id`)');
            } catch (Throwable $e) { /* racing request added it first — harmless */ }
        }

        // Back-fill is_finalized for existing fully-objective graded attempts
        $pdo->exec("UPDATE `test_attempts` ta
            SET ta.`is_finalized` = 1,
                ta.`objective_score` = COALESCE(ta.`objective_score`, ta.`score`)
            WHERE ta.`status` = 'graded' AND ta.`is_finalized` = 0
              AND NOT EXISTS (
                SELECT 1 FROM `test_questions` tq
                WHERE tq.`test_id` = ta.`test_id`
                  AND tq.`question_type` IN ('short_answer','long_answer')
              )");

        $done = true;
        return true;
    } catch (Throwable $e) {
        error_log('ensureAssessmentSchema: ' . $e->getMessage());
        return false;
    }
}

// ══════════════════════════════════════════════════════════════
// RESULT PUBLICATION
// ══════════════════════════════════════════════════════════════
/**
 * Non-destructive, idempotent guard for the publication columns.
 * Existing rows default to published, so no current result ever disappears.
 */
function ensureResultsPublicationSchema(): bool {
    static $done = false;
    if ($done) return true;
    try {
        $pdo = db();
        $has = static function (string $t) use ($pdo): bool {
            return (bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn();
        };
        if (!$has('tests') || !$has('test_attempts')) return false;

        $tCols = $pdo->query("SHOW COLUMNS FROM `tests`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('publish_mode', $tCols, true)) {
            $pdo->exec("ALTER TABLE `tests` ADD COLUMN `publish_mode` ENUM('auto','manual') NOT NULL DEFAULT 'auto' AFTER `is_active`");
        }
        if (!in_array('results_published', $tCols, true)) {
            $pdo->exec('ALTER TABLE `tests` ADD COLUMN `results_published` TINYINT(1) NOT NULL DEFAULT 1 AFTER `publish_mode`');
        }

        $aCols = $pdo->query("SHOW COLUMNS FROM `test_attempts`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('is_published', $aCols, true)) {
            $pdo->exec('ALTER TABLE `test_attempts` ADD COLUMN `is_published` TINYINT(1) NOT NULL DEFAULT 1 AFTER `status`');
        }
        if (!in_array('published_at', $aCols, true)) {
            $pdo->exec('ALTER TABLE `test_attempts` ADD COLUMN `published_at` DATETIME DEFAULT NULL AFTER `is_published`');
        }
        if (!in_array('published_by', $aCols, true)) {
            $pdo->exec('ALTER TABLE `test_attempts` ADD COLUMN `published_by` INT UNSIGNED DEFAULT NULL AFTER `published_at`');
        }

        $idx = array_unique(array_column(
            $pdo->query("SHOW INDEX FROM `test_attempts`")->fetchAll(PDO::FETCH_ASSOC), 'Key_name'
        ));
        if (!in_array('idx_attempt_published', $idx, true)) {
            $pdo->exec('ALTER TABLE `test_attempts` ADD KEY `idx_attempt_published` (`test_id`,`is_published`)');
        }
        $done = true;
        return true;
    } catch (Throwable $e) {
        error_log('ensureResultsPublicationSchema: ' . $e->getMessage());
        return false;
    }
}

/** Publication mode for a test row ('auto' | 'manual'). */
function testPublishMode(array $test): string {
    ensureResultsPublicationSchema();
    $mode = (string)($test['publish_mode'] ?? 'auto');
    return $mode === 'manual' ? 'manual' : 'auto';
}

/**
 * Is this attempt's mark visible to the PARTICIPANT?
 *
 * Staff (facilitator/admin) always see real marks — that is their job. For a
 * participant the answer depends on the test's mode and publication switch.
 */
function attemptVisibleToParticipant(array $attempt, array $test = []): bool {
    ensureResultsPublicationSchema();
    // Older rows / installations without the column behave exactly as before.
    if (!array_key_exists('is_published', $attempt)) return true;
    if (testPublishMode($test) === 'auto') return true;
    return (int)($attempt['is_published'] ?? 0) === 1;
}

/** Publish or unpublish every graded attempt of a test (facilitator/admin). */
function setTestResultsPublished(int $testId, bool $published, int $actorId): bool {
    ensureResultsPublicationSchema();
    try {
        $sql = $published
            ? 'UPDATE test_attempts SET is_published = 1, published_at = NOW(), published_by = ?
               WHERE test_id = ? AND status = "graded"'
            : 'UPDATE test_attempts SET is_published = 0, published_at = NULL, published_by = ?
               WHERE test_id = ? AND status = "graded"';
        db()->prepare($sql)->execute([$actorId, $testId]);
        return true;
    } catch (Throwable $e) {
        error_log('setTestResultsPublished: ' . $e->getMessage());
        return false;
    }
}

/** Set the publication mode of a test. */
function setTestPublishMode(int $testId, string $mode): bool {
    ensureResultsPublicationSchema();
    if (!in_array($mode, ['auto', 'manual'], true)) return false;
    try {
        db()->prepare('UPDATE tests SET publish_mode = ?, results_published = 1 WHERE id = ?')
            ->execute([$mode, $testId]);
        return true;
    } catch (Throwable $e) {
        error_log('setTestPublishMode: ' . $e->getMessage());
        return false;
    }
}

// ══════════════════════════════════════════════════════════════
// SECTION BREAKDOWN + SERVER-SIDE RECALCULATION (idempotent)
// ══════════════════════════════════════════════════════════════
/**
 * Question-type sections used by the result report.
 *
 * The schema has no separate "section weights" table — real weights are
 * DERIVED from the configured maximum marks of each section
 * (weight = section raw max ÷ assessment raw max × 100), so the configured
 * section weights always total exactly 100% and no value is invented.
 * multiple_answer rolls into the Multiple-choice section, matching the
 * report layout required for participants.
 */
function assessmentSectionDefs(): array {
    return [
        'multiple_choice' => ['label' => 'Multiple-choice', 'types' => ['multiple_choice', 'multiple_answer'], 'subjective' => false],
        'true_false'      => ['label' => 'True/False',      'types' => ['true_false'],                      'subjective' => false],
        'short_answer'    => ['label' => 'Short answer',    'types' => ['short_answer'],                    'subjective' => true],
        'long_answer'     => ['label' => 'Long answer',     'types' => ['long_answer'],                     'subjective' => true],
    ];
}

/** Float normaliser so sums read cleanly (0.30000000000000004 → 0.3). */
function ymdepRound4(float $v): float {
    return round($v, 4);
}

/**
 * Build the per-section result breakdown for one attempt's responses.
 *
 * Section percentage    = earned ÷ max × 100
 * Section weight (%)    = max ÷ assessment raw max × 100  (weights sum to 100)
 * Weighted contribution = earned ÷ max × weight           (percentage points)
 *
 * Subjective sections with unmarked responses are reported as PENDING — never
 * as zero marks and never as wrong.
 *
 * @param array $responses Rows exposing question_type, max_points, points_earned
 */
function assessmentSectionBreakdown(array $responses): array {
    $defs = assessmentSectionDefs();
    $secs = [];
    foreach ($defs as $key => $d) {
        $secs[$key] = [
            'key' => $key, 'label' => $d['label'], 'subjective' => $d['subjective'],
            'earned' => 0.0, 'max' => 0.0, 'count' => 0, 'pending' => 0,
            'weight_pct' => 0.0, 'section_pct' => null, 'weighted' => null,
        ];
    }

    foreach ($responses as $r) {
        $type = (string)($r['question_type'] ?? '');
        foreach ($defs as $key => $d) {
            if (!in_array($type, $d['types'], true)) continue;
            $secs[$key]['count']++;
            $secs[$key]['max'] += (float)($r['max_points'] ?? 0);
            if (array_key_exists('points_earned', $r) && $r['points_earned'] !== null) {
                $secs[$key]['earned'] += (float)$r['points_earned'];
            } elseif ($d['subjective']) {
                $secs[$key]['pending']++;
            }
            break;
        }
    }

    $rawMax = 0.0;
    foreach ($secs as $s) $rawMax += $s['max'];

    // Weights derived from raw maxima, largest-remainder rounded to 1 decimal
    // so the displayed weights always total exactly 100.0%.
    $weightSum = 0.0;
    if ($rawMax > 0) {
        foreach ($secs as $k => $s) {
            $floored = floor(($s['max'] / $rawMax * 100) * 10) / 10;
            $secs[$k]['weight_pct'] = $floored;
            $weightSum += $floored;
        }
        $remainder = round(100.0 - $weightSum, 1);
        if ($remainder >= 0.05) {
            $order = array_keys($secs);
            usort($order, static fn($a, $b) => $secs[$b]['max'] <=> $secs[$a]['max']);
            $i = 0;
            while ($remainder >= 0.05 && $order) {
                $k = $order[$i % count($order)];
                $secs[$k]['weight_pct'] = round($secs[$k]['weight_pct'] + 0.1, 1);
                $remainder = round($remainder - 0.1, 1);
                $i++;
                if ($i > 50) break;
            }
        }
    }

    foreach ($secs as $k => $s) {
        if ($s['max'] > 0) {
            $secs[$k]['section_pct'] = round($s['earned'] / $s['max'] * 100, 1);
            // Weighted contribution only once the section is fully marked; while
            // subjective marks are pending it stays null → shown as "pending".
            if (!($s['subjective'] && $s['pending'] > 0)) {
                $secs[$k]['weighted'] = round($s['earned'] / $s['max'] * $s['weight_pct'], 1);
            }
        }
    }

    $objectiveMax      = $secs['multiple_choice']['max'] + $secs['true_false']['max'];
    $objectiveEarned   = $secs['multiple_choice']['earned'] + $secs['true_false']['earned'];
    $subjectiveMax     = $secs['short_answer']['max'] + $secs['long_answer']['max'];
    $subjectiveEarned  = $secs['short_answer']['earned'] + $secs['long_answer']['earned'];
    $subjectivePending = $secs['short_answer']['pending'] + $secs['long_answer']['pending'];

    return [
        'sections'           => array_values($secs),
        'objective_earned'   => ymdepRound4($objectiveEarned),
        'objective_max'      => $objectiveMax,
        'subjective_earned'  => ymdepRound4($subjectiveEarned),
        'subjective_max'     => $subjectiveMax,
        'subjective_pending' => $subjectivePending,
        'raw_max'            => $rawMax,
        'raw_earned'         => ymdepRound4($objectiveEarned + $subjectiveEarned),
    ];
}

/**
 * Recalculate ONE attempt's stored scores from its saved responses and the
 * question maxima — server-side, idempotent, never duplicating anything.
 *
 *  - objective_score : marks auto-earned by radio / checkbox / true-false rows
 *  - subjective_score : marks awarded so far by an authorised human marker
 *  - is_finalized     : 1 only when NO short/long answer response is pending
 *  - score/percentage : published only when finalized; the provisional
 *                       objective result stays visible via objective_score
 *
 * @return array|null the fresh attempt row (plus pending_subjective /
 *                    has_subjective), or null when the attempt is missing
 */
function recalculateAttemptScores(int $attemptId): ?array {
    ensureAssessmentSchema();
    ensureResultsPublicationSchema();
    if ($attemptId <= 0) return null;
    try {
        $stmt = db()->prepare(
            'SELECT ta.*, t.passing_score, t.total_marks AS configured_total,
                    t.title AS test_title, t.test_type
             FROM test_attempts ta JOIN tests t ON t.id = ta.test_id
             WHERE ta.id = ?'
        );
        $stmt->execute([$attemptId]);
        $attempt = $stmt->fetch();
        if (!$attempt) return null;

        $s = db()->prepare(
            'SELECT tq.question_type, tq.points AS max_points, tr.points_earned
             FROM test_responses tr JOIN test_questions tq ON tq.id = tr.question_id
             WHERE tr.attempt_id = ?'
        );
        $s->execute([$attemptId]);
        $rows = $s->fetchAll();

        $breakdown = assessmentSectionBreakdown($rows);

        // Raw assessment maximum: configured total when present, otherwise the
        // real sum of the question maxima.
        $totalRaw = max((float)($attempt['configured_total'] ?? 0), $breakdown['raw_max']);

        $hasSubjective   = $breakdown['subjective_max'] > 0;
        $pending         = $breakdown['subjective_pending'];
        $isFinalized     = $pending === 0;
        $objectiveScore  = ymdepRound4($breakdown['objective_earned']);
        $subjectiveScore = ymdepRound4($breakdown['subjective_earned']);

        if ($isFinalized) {
            $score = ymdepRound4($objectiveScore + $subjectiveScore);
            $pct   = $totalRaw > 0 ? round($score / $totalRaw * 100, 2) : 0.0;
        } else {
            $score = null;
            $pct   = null;
        }

        db()->prepare(
            'UPDATE test_attempts
             SET objective_score = ?, subjective_score = ?, score = ?,
                 percentage = ?, total_points = ?, is_finalized = ?, status = "graded"
             WHERE id = ?'
        )->execute([
            $objectiveScore, $subjectiveScore, $score, $pct,
            $totalRaw, $isFinalized ? 1 : 0, $attemptId,
        ]);

        $stmt->execute([$attemptId]);
        $fresh = $stmt->fetch();
        if ($fresh) {
            $fresh['pending_subjective'] = $pending;
            $fresh['has_subjective']     = $hasSubjective;
        }
        return $fresh;
    } catch (Throwable $e) {
        error_log('recalculateAttemptScores: ' . $e->getMessage());
        return null;
    }
}

/**
 * Notify the participant that a FINAL result has been published.
 *
 *  1. The dashboard notification is ALWAYS written first (deduplicated per
 *     attempt: one row per publication event — a re-mark UPDATES that row
 *     instead of creating a second one). It never depends on Gmail.
 *  2. An email is ATTEMPTED afterwards through the existing YMDEP mailer /
 *     queue (same official sender, no new provider, no credentials exposed).
 *     Failures are logged and never block the dashboard notification.
 *
 * @return bool true when the dashboard notification exists after this call
 */
function notifyResultPublished(int $attemptId, ?int $actorId = null, ?bool &$emailQueued = null): bool {
    $emailQueued = false;
    if ($attemptId <= 0) return false;

    $link = '';
    try {
        $stmt = db()->prepare(
            'SELECT ta.id, ta.user_id, ta.percentage, ta.score, ta.total_points, ta.is_finalized,
                    t.title AS test_title, t.test_type, t.passing_score, c.id AS course_id,
                    c.title AS course_title, u.email, u.first_name, u.last_name
             FROM test_attempts ta
             JOIN tests t ON t.id = ta.test_id
             JOIN courses c ON c.id = t.course_id
             JOIN users u ON u.id = ta.user_id
             WHERE ta.id = ?'
        );
        $stmt->execute([$attemptId]);
        $row = $stmt->fetch();
        if (!$row) return false;

        $courseId = (int)$row['course_id'];
        $link     = '/modules/courses/results.php?course_id=' . $courseId . '#attempt-' . $attemptId;
        $type     = $row['test_type'] === 'post_test' ? 'Post-test' : 'Pre-test';
        $when     = date('d M Y, H:i');
        $isFinal  = (int)$row['is_finalized'] === 1;

        $title = 'Result published: ' . $row['test_title'];
        $message = 'Your final result for "' . $row['test_title'] . '" (' . $type . ') in the course "'
                 . $row['course_title'] . '" has been published on ' . $when . '.';
        if (!$isFinal) {
            $message .= ' Some written answers are still awaiting marking — the result shown is provisional.';
        }
        if ($row['percentage'] !== null) {
            $message .= ' Score: ' . number_format((float)$row['score'], 1) . '/'
                      . number_format((float)$row['total_points'], 1)
                      . ' (' . number_format((float)$row['percentage'], 1) . '%).';
        }
        $message .= ' Log in to view your full report.';

        // ── 1) Dashboard notification (deduplicated per attempt) ──
        $chk = db()->prepare(
            "SELECT id FROM notifications
             WHERE user_id = ? AND type = 'result_published' AND link = ? LIMIT 1"
        );
        $chk->execute([(int)$row['user_id'], $link]);
        $existing = $chk->fetch();
        if ($existing) {
            db()->prepare(
                'UPDATE notifications SET title = ?, message = ?, created_at = NOW(), is_read = 0 WHERE id = ?'
            )->execute([$title, $message, (int)$existing['id']]);
        } else {
            db()->prepare(
                "INSERT INTO notifications (user_id, type, title, message, link) VALUES (?, 'result_published', ?, ?, ?)"
            )->execute([(int)$row['user_id'], $title, $message, $link]);
        }

        // ── 2) Email attempt (existing official YMDEP sender, non-blocking) ──
        try {
            require_once __DIR__ . '/mailer.php';
            if (function_exists('sendMailQueued')) {
                $html = '<p>Dear ' . e($row['first_name'] . ' ' . $row['last_name']) . ',</p>'
                      . '<p>' . e($message) . '</p>'
                      . '<p><a href="' . e(APP_URL . $link) . '">Log in to view your full report</a></p>'
                      . '<p>Kind regards,<br>The YEI Team</p>';
                $emailQueued = (bool)sendMailQueued(
                    (string)$row['email'],
                    trim($row['first_name'] . ' ' . $row['last_name']),
                    'YEI — Your assessment result is available',
                    $html,
                    'result_published',
                    (int)$row['user_id'],
                    'result_published_' . $attemptId,   // one email per publication event
                    3
                );
            }
        } catch (Throwable $e) {
            // Email failure must never undo the dashboard notification.
            error_log('notifyResultPublished email failed for attempt ' . $attemptId . ': ' . $e->getMessage());
        }

        logActivity('result_published', 'Result published for attempt #' . $attemptId
            . ($actorId ? ' by user #' . $actorId : ''), $attemptId);
        return true;
    } catch (Throwable $e) {
        error_log('notifyResultPublished: ' . $e->getMessage());
        return $link !== '';
    }
}

/**
 * Add resources.is_protected when missing (non-destructive, idempotent).
 *
 * The column defaults to 0, which means "not protected" — so every resource
 * that is downloadable today keeps behaving exactly as it does today. A
 * facilitator/admin can then opt a course material in to protection, and only
 * then does api/resource.php require an enrolment/role check.
 */
function ensureResourceProtectionSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo = db();
        if (!$pdo->query('SHOW TABLES LIKE ' . $pdo->quote('resources'))->fetchColumn()) return;
        $cols = $pdo->query("SHOW COLUMNS FROM `resources`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('is_protected', $cols, true)) {
            $pdo->exec('ALTER TABLE `resources` ADD COLUMN `is_protected` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_public`');
        }
    } catch (Throwable $e) {
        error_log('ensureResourceProtectionSchema: ' . $e->getMessage());
    }
}

// ══════════════════════════════════════════════════════════════
// COURSE THUMBNAIL RESOLVER
// ══════════════════════════════════════════════════════════════
/**
 * Turn whatever is stored in `courses.thumbnail` into a URL the browser can load.
 *
 * WHY THIS EXISTS
 * uploadFile() stores a value RELATIVE TO /uploads — e.g. "courses/20260916_ab12.jpg".
 * The old templates rendered that as  /uploads/courses/ + value , producing
 * "/uploads/courses/courses/20260916_ab12.jpg", which is a 404 — this is why
 * uploaded thumbnails did not appear on course cards.
 *
 * This resolver accepts EVERY shape that may already be in the database:
 *   "courses/x.jpg" | "x.jpg" | "/uploads/courses/x.jpg" | "uploads/x.jpg"
 *   "https://…/x.jpg" | "./x.jpg" | "../courses/x.jpg"
 * It verifies the file really exists on disk (case-insensitively, matching
 * case-sensitive Linux hosts) and returns a correct absolute URL, or '' when no
 * usable image is available so the caller can fall back to its existing icon.
 *
 * It never moves, renames or deletes an uploaded file.
 */
function courseThumbnailUrl(?string $thumbnail): string {
    $raw = trim((string)$thumbnail);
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

    // Remove a leading "uploads/" so "uploads/courses/x.jpg" is not doubled.
    if (str_starts_with(strtolower($path), 'uploads/')) {
        $path = substr($path, 8);
    }
    if ($path === '') return '';

    $appRoot = dirname(__DIR__);
    $baseDir = $appRoot . '/uploads/';
    $candidates = [];

    // Candidate A — take the stored path exactly as given under /uploads.
    $candidates[] = $baseDir . $path;

    // Candidate B — it already begins with a folder ("courses/…"): that is the
    // normal uploadFile() result, so this is the correct one.
    if (str_contains($path, '/')) {
        $candidates[] = $baseDir . $path;
    } else {
        // Candidate C — a bare filename belongs to uploads/courses/.
        $candidates[] = $baseDir . 'courses/' . $path;
        $candidates[] = $baseDir . 'community/' . $path;
        $candidates[] = $baseDir . $path;
    }

    // Case-insensitive resolution: some hosts store "Courses/" or an upper-case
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
    $rel = preg_replace('~^' . preg_quote(str_replace('\\', '/', $appRoot), '~') . '/uploads/~i', '', $rel);
    if ($rel === null || $rel === '' || str_starts_with($rel, '/')) return '';

    return APP_URL . '/uploads/' . implode('/', array_map('rawurlencode', explode('/', $rel)));
}

/**
 * Render a course thumbnail <img> with an accessible fallback.
 * Keeps the existing YMDEP card styling; returns '' when no image resolves so
 * the caller can keep its own placeholder icon markup.
 */
function courseThumbnailImg(?string $thumbnail, string $alt, string $style = ''): string {
    $url = courseThumbnailUrl($thumbnail);
    if ($url === '') return '';
    return '<img src="' . e($url) . '" alt="' . e($alt) . '" loading="lazy" decoding="async"'
         . ($style !== '' ? ' style="' . e($style) . '"' : '') . '>';
}

// ══════════════════════════════════════════════════════════════

// ══════════════════════════════════════════════════════════════
// COURSE PROGRESSION TRACKING (Phase 5)
// ══════════════════════════════════════════════════════════════

/** Track course progress for a user in a course.
 * Records completion of a lesson or test attempt.
 * Uses the existing attendance table infrastructure — no new tables needed.
 *
 * @param int $courseId Course ID
 * @param int $userId User ID
 * @param string $eventType 'lesson_completed' or 'test_completed'
 * @param string $eventKey Unique dedupe key (prevents duplicate records)
 * @param string $status 'completed' or 'failed'
 * @param int|null $score Score percentage (for tests, 0-100)
 * @param string|null $completedAt ISO datetime (defaults to now)
 * @return bool true on success
 */
function recordCourseProgress(int $courseId, int $userId, string $eventType, string $eventKey, string $status, ?int $score = null, ?string $completedAt = null): bool {
    if ($courseId <= 0 || $userId <= 0) return false;
    if (!in_array($eventType, ['lesson_completed', 'test_completed'], true)) return false;
    if ($status !== 'completed' && $status !== 'failed') return false;

    $completedAt = $completedAt !== null ? $completedAt : ymdepKigaliNow();
    $scoreParam = $score !== null ? $score : 0;

    try {
        // Record the progress event in the attendance table
        $stmt = db()->prepare(
            "INSERT INTO attendance
                (session_id, user_id, course_id, source, event_key, status, score, notes, exit_time, duration_minutes, attendance_type)
            VALUES
                (NULL, ?, ?, 'COURSE_ENROLLMENT', ?, ?, ?, 'Lesson progress recorded', NULL, NULL, 'present')"
        );
        $ok = $stmt->execute([$userId, $eventKey, $status, $scoreParam]);
        if (!$ok) return false;

        // Use INSERT ... ON DUPLICATE KEY UPDATE for idempotency on course_progress
        // (course_progress table must have UNIQUE(course_id, user_id) or similar)
        $stmt2 = db()->prepare(
            "INSERT INTO course_progress (course_id, user_id, last_accessed, status, score, completed_at)
            VALUES (?, ?, NOW(), ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                last_accessed = NOW(),
                status = VALUES(status),
                score = VALUES(score),
                completed_at = VALUES(completed_at)"
        );
        $ok2 = $stmt2->execute([$courseId, $userId, $status, $scoreParam, $completedAt]);

        return $ok2 ? true : false;
    } catch (Throwable $e) {
        error_log('recordCourseProgress: ' . $e->getMessage());
        return false;
    }
}

/** Get course progress for a user in a specific course.
 * Builds the progress record from course_progress + attendance event counts.
 *
 * @param int $courseId Course ID
 * @param int $userId User ID
 * @return array progress data including percentage, counts, last_accessed, status
 */
function getCourseProgress(int $courseId, int $userId): array {
    $courseId = (int)$courseId;
    $userId = (int)$userId;

    try {
        // Get the latest course progress record
        $stmt = db()->prepare(
            "SELECT cp.*, u.first_name, u.last_name, r.slug AS role_slug
            FROM course_progress cp
            JOIN users u ON u.id = cp.user_id
            LEFT JOIN roles r ON r.id = u.role_id
            WHERE cp.course_id = ? AND cp.user_id = ?
            ORDER BY cp.completed_at DESC LIMIT 1"
        );
        $stmt->execute([$courseId, $userId]);
        $row = $stmt->fetch();

        if (!$row) return [
            'course_id' => $courseId,
            'user_id' => $userId,
            'progress_percentage' => 0,
            'lessons_completed' => 0,
            'lessons_total' => 0,
            'test_attempts' => 0,
            'tests_passed' => 0,
            'last_accessed' => null,
            'status' => 'not_started',
            'role_slug' => '',
            'user_name' => '',
        ];

        // Count lessons from attendance events (source = COURSE_ENROLLMENT)
        $attStmt = db()->prepare(
            "SELECT
                SUM(CASE WHEN source = 'COURSE_ENROLLMENT' AND status = 'completed' THEN 1 ELSE 0 END) AS lessons_completed,
                COUNT(*) AS lessons_total
            FROM attendance
            WHERE course_id = ? AND user_id = ?"
        );
        $attStmt->execute([$courseId, $userId]);
        $attRow = $attStmt->fetch();

        // Count test attempts from attendance events with event_key starting with TEST_
        $testStmt = db()->prepare(
            "SELECT
                COUNT(*) AS test_attempts,
                SUM(CASE WHEN status = 'completed' AND score >= 50 THEN 1 ELSE 0 END) AS tests_passed
            FROM attendance
            WHERE course_id = ? AND user_id = ?
            AND source = 'COURSE_ENROLLMENT'
            AND event_key LIKE 'TEST_%'"
        );
        $testStmt->execute([$courseId, $userId]);
        $testRow = $testStmt->fetch();

        $totalLessons = (int)($attRow['lessons_total'] ?? 0);
        $completedLessons = (int)($attRow['lessons_completed'] ?? 0);
        $progressPct = $totalLessons > 0 ? round(($completedLessons / $totalLessons) * 100) : 0;

        return [
            'course_id' => $courseId,
            'user_id' => $userId,
            'progress_percentage' => min(100, max(0, $progressPct)),
            'lessons_completed' => $completedLessons,
            'lessons_total' => $totalLessons,
            'test_attempts' => (int)($testRow['test_attempts'] ?? 0),
            'tests_passed' => (int)($testRow['tests_passed'] ?? 0),
            'last_accessed' => $row['last_accessed'] ?? null,
            'status' => $row['status'] ?? 'not_started',
            'role_slug' => $row['role_slug'] ?? '',
            'user_name' => $row['first_name'] . ' ' . $row['last_name'],
        ];
    } catch (Throwable $e) {
        error_log('getCourseProgress: ' . $e->getMessage());
        return [
            'course_id' => $courseId,
            'user_id' => $userId,
            'progress_percentage' => 0,
            'lessons_completed' => 0,
            'lessons_total' => 0,
            'test_attempts' => 0,
            'tests_passed' => 0,
            'last_accessed' => null,
            'status' => 'not_started',
            'role_slug' => '',
            'user_name' => '',
        ];
    }
}

/** Mark a lesson as completed for a user in a course.
 * Convenience wrapper around recordCourseProgress.
 *
 * @param int $courseId Course ID
 * @param int $userId User ID
 * @param string $lessonKey Unique lesson identifier/key
 * @return bool true on success
 */
function markLessonCompleted(int $courseId, int $userId, string $lessonKey): bool {
    return recordCourseProgress($courseId, $userId, 'lesson_completed', $lessonKey, 'completed');
}

/** Mark a test as completed for a user in a course.
 * Convenience wrapper around recordCourseProgress with a score.
 *
 * @param int $courseId Course ID
 * @param int $userId User ID
 * @param string $testKey Unique test identifier/key
 * @param int $score Score percentage (0-100)
 * @return bool true on success
 */
function markTestCompleted(int $courseId, int $userId, string $testKey, int $score): bool {
    return recordCourseProgress($courseId, $userId, 'test_completed', $testKey, 'completed', $score);
}

/** Get the overall progress of all courses for a user.
 * Aggregates progress across all courses the user has attended.
 *
 * @param int $userId User ID
 * @return array overall progress including per-course breakdown and overall percentage
 */
function getUserCourseProgress(int $userId): array {
    $userId = (int)$userId;

    try {
        // Get all distinct courses the user has progress records for
        $stmt = db()->prepare(
            "SELECT DISTINCT course_id FROM course_progress WHERE user_id = ?"
        );
        $stmt->execute([$userId]);
        $courseIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $progress = [];
        foreach ($courseIds as $courseId) {
            $progress[] = getCourseProgress((int)$courseId, $userId);
        }

        // Calculate overall statistics
        $totalCourses = count($progress);
        $totalProgress = array_sum(array_column($progress, 'progress_percentage'));
        $overallPct = $totalCourses > 0 ? round($totalProgress / $totalCourses) : 0;

        return [
            'user_id' => $userId,
            'total_courses' => $totalCourses,
            'overall_progress_percentage' => $overallPct,
            'course_progress' => $progress,
        ];
    } catch (Throwable $e) {
        error_log('getUserCourseProgress: ' . $e->getMessage());
        return [
            'user_id' => $userId,
            'total_courses' => 0,
            'overall_progress_percentage' => 0,
            'course_progress' => [],
        ];
    }
}
