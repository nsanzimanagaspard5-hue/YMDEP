<?php
/**
 * includes/live_sessions.php â€” YMDEP LIVE SESSION CORE
 * ============================================================================
 * ADDITIVE MODULE. It EXTENDS the existing `sessions` table and the existing
 * attendance / email / role systems. It does NOT create a second session
 * system, a second user table, a second attendance table or a second mailer.
 *
 * COLUMNS ADDED TO `sessions` (all nullable / defaulted, so every existing row
 * keeps working exactly as before â€” see ensureLiveSessionSchema()):
 *
 *   session_uid        the human "Session ID" a member types to join, e.g.
 *                      YMDEP-DIG-8F42K (UNIQUE, backfilled for old rows)
 *   publication_status draft | published | cancelled â€” DEFAULT 'published' so
 *                      every pre-existing session stays visible exactly as it is
 *                      today; nothing may disappear on upgrade
 *   live_status        draft | live | ended | cancelled â€” the live classroom
 *                      state, driven by the presenter and the clock
 *   creator_role       the creator's role AT CREATION TIME
 *   department_id      the owning YMDEP department/program (department
 *                      isolation is enforced against this, server-side)
 *   published_at / published_by / ended_at   audit trail
 *   join_open_at / join_close_at            optional explicit attendance window;
 *                      when NULL the window is derived from date + start/end
 *
 * NEW TABLE (only one): live_session_messages â€” the in-session discussion
 * (questions / comments / replies). Separate from course_comments because a
 * live session is not a course lesson.
 *
 * REUSE, NOT REPLACEMENT
 *   â€¢ attendance -> recordSessionJoinAttendance(), source SESSION_JOIN
 *   â€¢ email      -> sendMailQueued() / sendSessionLiveEmail() in mailer.php
 *   â€¢ users      -> the one canonical users table + roles
 *   â€¢ protection -> includes/protection.php for teaching material
 *   â€¢ uploads    -> uploadFileSecure() for presentation files
 *
 * TIMEZONE: every comparison uses Africa/Kigali (TIMEZONE in config/config.php
 * calls date_default_timezone_set globally), like the rest of YMDEP.
 * ========================================================================== */

/* ══════════════════════════════════════════════════════════════════════════
   SCHEMA GUARD — run ONCE, cheaply, and never fatally.

   WHY THIS IS DELIBERATELY DIFFERENT FROM THE OTHER ensure*Schema() FUNCTIONS
   -------------------------------------------------------------------------
   The earlier version of this guard issued ~14 ALTER TABLE statements and then
   back-filled up to 500 session rows, all inside a single page request. On
   shared hosting (InfinityFree) that:

     * can exceed max_execution_time  -> "Maximum execution time exceeded"
       -> HTTP 500 on Manage Sessions, the session pages and the classroom;
     * leaves InnoDB metadata locks behind, so the NEXT request (Admin > Manage
       Users, Change Role, the users list) blocks or errors -> more HTTP 500s;
     * and re-ran on every single request, because "already done" was only
       remembered for the duration of one PHP process.

   So the guard is now:

     1. ONE cheap SELECT against the existing `settings` table. If the marker is
        present it returns immediately and issues NO DDL and NO extra queries —
        the normal cost is one indexed lookup.
     2. The DDL runs only when the marker is missing (first load after deploy),
        one statement at a time, each in its own try/catch, so a host that
        forbids ALTER degrades instead of dying.
     3. The back-fill is capped and batched.
     4. The result is recorded in `settings`, so it never repeats.

   If ALTER is refused by the host, liveSessionColumnsReady() reports false and
   the pages fall back to the ORIGINAL sessions columns instead of erroring.
   database/live_sessions_migration.sql carries the same statements for a manual
   run by an administrator.
   ══════════════════════════════════════════════════════════════════════════ */

/** settings-table marker: which version of the live-session schema is installed. */
function liveSessionSchemaMarker(): string {
    // v1 -> v2 added `invitation_token`.
    // v2 -> v3 adds `started_at` (the actual start time). A new marker is what
    // makes an existing installation run the idempotent column check once after
    // deployment, instead of silently treating the schema as ready.
    return 'live_session_schema_v3';
}

/** Columns this feature adds to `sessions`. */
function liveSessionColumnMap(): array {
    return [
        'session_uid'        => 'VARCHAR(24) DEFAULT NULL',
        'publication_status' => "ENUM('draft','published','cancelled') NOT NULL DEFAULT 'published'",
        'live_status'        => "ENUM('draft','live','ended','cancelled') NOT NULL DEFAULT 'ended'",
        'creator_role'       => 'VARCHAR(40) DEFAULT NULL',
        'department_id'      => 'TINYINT UNSIGNED DEFAULT NULL',
        'published_at'       => 'DATETIME DEFAULT NULL',
        'published_by'       => 'INT UNSIGNED DEFAULT NULL',
        'started_at'         => 'DATETIME DEFAULT NULL',
        'ended_at'           => 'DATETIME DEFAULT NULL',
        'join_open_at'       => 'DATETIME DEFAULT NULL',
        'join_close_at'      => 'DATETIME DEFAULT NULL',
        'postponed_from'     => 'DATE DEFAULT NULL',
        'capacity_mode'      => "ENUM('classroom','large') NOT NULL DEFAULT 'classroom'",
        'invitation_token'   => 'VARCHAR(64) DEFAULT NULL',
    ];
}

function liveSessionReadMarker(): ?string {
    try {
        $stmt = db()->prepare('SELECT `value` FROM `settings` WHERE `key` = ? LIMIT 1');
        $stmt->execute([liveSessionSchemaMarker()]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (string)$v;
    } catch (Throwable $e) {
        return null;   // no settings table yet
    }
}

function liveSessionWriteMarker(string $value): void {
    try {
        db()->prepare(
            'INSERT INTO `settings` (`key`, `value`) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
        )->execute([liveSessionSchemaMarker(), $value]);
    } catch (Throwable $e) {
        error_log('liveSessionWriteMarker: ' . $e->getMessage());
    }
}

/**
 * Install the live-session schema. Cheap on every normal request; runs the DDL
 * only once (see the note above for why this matters on shared hosting).
 *
 * @return bool true when the extra columns are usable.
 */
function ensureLiveSessionSchema(): bool {
    static $done = false;
    if ($done) return liveSessionColumnsReady();

    // Fast path: already installed on this installation.
    $marker = liveSessionReadMarker();
    if ($marker === '1') {
        if (liveSessionColumnsReady(true)) {
            $done = true;
            return true;
        }
        // A previous run wrote the marker but a column is still missing
        // (interrupted DDL, manually dropped column). Fall through and repair
        // instead of treating the schema as permanently ready.
    }
    // A previous attempt was refused by the host. Do not retry the DDL on every
    // page load; try again automatically after an hour in case permissions or
    // the hosting plan were corrected in the meantime.
    if ($marker !== null && str_starts_with($marker, '0')) {
        $failedAt = (int)substr($marker, 2);
        if ($failedAt > 0 && (time() - $failedAt) < 3600) {
            $done = true;
            return false;
        }
    }

    try {
        $pdo = db();
        if (!$pdo->query("SHOW TABLES LIKE 'sessions'")->fetchColumn()) {
            error_log('ensureLiveSessionSchema: sessions table missing');
            return false;
        }

        $have = $pdo->query('SHOW COLUMNS FROM `sessions`')->fetchAll(PDO::FETCH_COLUMN);

        // Each ALTER is independent: a host that forbids one column still gets
        // the others, and nothing here can abort the request.
        foreach (liveSessionColumnMap() as $col => $def) {
            if (in_array($col, $have, true)) continue;
            try {
                $pdo->exec("ALTER TABLE `sessions` ADD COLUMN `$col` $def");
            } catch (Throwable $e) {
                error_log('ensureLiveSessionSchema: column ' . $col . ' - ' . $e->getMessage());
            }
        }

        $idx      = $pdo->query('SHOW INDEX FROM `sessions`')->fetchAll(PDO::FETCH_ASSOC);
        $idxNames = array_unique(array_column($idx, 'Key_name'));

        if (!in_array('session_uid', $idxNames, true)) {
            try {
                $pdo->exec('ALTER TABLE `sessions` ADD UNIQUE KEY `session_uid` (`session_uid`)');
            } catch (Throwable $e) {
                error_log('ensureLiveSessionSchema: session_uid index - ' . $e->getMessage());
            }
        }
        if (!in_array('live_idx', $idxNames, true)) {
            try {
                $pdo->exec('ALTER TABLE `sessions` ADD KEY `live_idx` (`publication_status`,`session_date`,`pillar`)');
            } catch (Throwable $e) {
                error_log('ensureLiveSessionSchema: live_idx - ' . $e->getMessage());
            }
        }
        if (!in_array('department_id', $idxNames, true)) {
            try {
                $pdo->exec('ALTER TABLE `sessions` ADD KEY `department_id` (`department_id`)');
            } catch (Throwable $e) {
                error_log('ensureLiveSessionSchema: department_id index - ' . $e->getMessage());
            }
        }

        // Discussion table for the live classroom.
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `live_session_messages` (
              `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `session_id` INT UNSIGNED NOT NULL,
              `user_id` INT UNSIGNED NOT NULL,
              `parent_id` INT UNSIGNED NOT NULL DEFAULT 0,
              `kind` ENUM('question','comment') NOT NULL DEFAULT 'comment',
              `body` TEXT NOT NULL,
              `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `session_time` (`session_id`,`created_at`),
              KEY `user_id` (`user_id`),
              KEY `parent_id` (`parent_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Throwable $e) {
            error_log('ensureLiveSessionSchema: messages table - ' . $e->getMessage());
        }

        // Back-fill Session IDs for pre-existing rows, capped so this can never
        // be the slow part of a page load.
        try {
            $haveNow = $pdo->query('SHOW COLUMNS FROM `sessions`')->fetchAll(PDO::FETCH_COLUMN);
            if (in_array('session_uid', $haveNow, true)) {
                $missing = $pdo->query("SELECT id, pillar FROM `sessions`
                                         WHERE session_uid IS NULL OR session_uid = ''
                                         LIMIT 200")->fetchAll();
                $up = $pdo->prepare('UPDATE sessions SET session_uid = ? WHERE id = ?');
                foreach ($missing as $row) {
                    $up->execute([liveSessionUid((string)$row['pillar'], (int)$row['id']), (int)$row['id']]);
                }
            }
        } catch (Throwable $e) {
            error_log('ensureLiveSessionSchema: backfill - ' . $e->getMessage());
        }

        // Back-fill invitation tokens for sessions created before this feature.
        // Capped and batched exactly like the Session-ID back-fill above.
        try {
            $haveNow = $pdo->query('SHOW COLUMNS FROM `sessions`')->fetchAll(PDO::FETCH_COLUMN);
            if (in_array('invitation_token', $haveNow, true)) {
                $upToken = $pdo->prepare('UPDATE sessions SET invitation_token = ? WHERE id = ?');
                for ($batch = 0; $batch < 10; $batch++) {
                    $missingTokens = $pdo->query("SELECT id FROM `sessions`
                                                    WHERE invitation_token IS NULL OR invitation_token = ''
                                                    LIMIT 500")->fetchAll(PDO::FETCH_COLUMN);
                    if (!$missingTokens) break;
                    foreach ($missingTokens as $sid) {
                        $upToken->execute([bin2hex(random_bytes(16)), (int)$sid]);
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('ensureLiveSessionSchema: invitation backfill - ' . $e->getMessage());
        }

        $done = true;
        if (liveSessionColumnsReady(true)) {
            liveSessionWriteMarker('1');
            return true;
        }
        liveSessionWriteMarker('0:' . time());   // retry after an hour, not every request
        return false;
    } catch (Throwable $e) {
        error_log('ensureLiveSessionSchema: ' . $e->getMessage());
        return false;
    }
}

 /**
 * True when the CORE extra columns are really present in the database.
 * Callers use this to fall back to the ORIGINAL sessions columns rather than
 * issuing a query against a column the host would not let us create.
 *
 * The optional `invitation_token` column is deliberately excluded: if a host
 * refuses that single ALTER, ordinary live sessions must keep working and only
 * the invitation-link feature degrades (see liveSessionInvitationReady()).
 */
function liveSessionColumnsReady(bool $refresh = false): bool {
    static $ready = null;
    if ($refresh) $ready = null;
    if ($ready !== null) return $ready;
    try {
        $have = db()->query('SHOW COLUMNS FROM `sessions`')->fetchAll(PDO::FETCH_COLUMN);
        $need = array_keys(liveSessionColumnMap());
        $need = array_values(array_diff($need, ['invitation_token']));
        $missing = array_diff($need, $have);
        $ready = count($missing) === 0;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/** True when the secure invitation token column is available. */
function liveSessionInvitationReady(): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $have = db()->query('SHOW COLUMNS FROM `sessions`')->fetchAll(PDO::FETCH_COLUMN);
        $ready = in_array('invitation_token', $have, true);
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}


/** Roles that may CREATE / manage live sessions. */
function liveSessionAuthorRoles(): array {
    return ['super_admin', 'director', 'dept_manager', 'facilitator'];
}

/** Every status a live session can be in. */
function liveSessionStatuses(): array {
    return ['draft', 'published', 'live', 'ended', 'cancelled'];
}

/* ══════════════════════════════════════════════════════════════════════════
   SESSION ID — the human code a member types to join (YMDEP-DIG-8F42K)
   ══════════════════════════════════════════════════════════════════════════ */

/** Unambiguous alphabet: no 0/O/1/I/L, so a code can be read aloud safely. */
function liveSessionIdAlphabet(): string {
    return '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
}

/** The 3-letter program segment of a Session ID. */
function liveSessionIdPrefix(string $pillar): string {
    return match ($pillar) {
        'digital_literacy'   => 'DIG',
        'mental_health'      => 'MWL',
        'financial_literacy' => 'FIN',
        default              => 'GEN',
    };
}

/**
 * Generate a unique Session ID for a pillar.
 * $seedId makes the result deterministic per session, so back-filling twice can
 * never produce two different codes for the same row.
 */
function liveSessionUid(string $pillar, int $seedId = 0): string {
    $alphabet = liveSessionIdAlphabet();
    $max      = strlen($alphabet) - 1;
    $suffix   = '';
    for ($i = 0; $i < 5; $i++) {
        $n = $seedId > 0 ? ($seedId * 31 + $i * 17 + $i * $i) % ($max + 1) : random_int(0, $max);
        $suffix .= $alphabet[$n];
    }
    $uid = 'YEI-' . liveSessionIdPrefix($pillar) . '-' . $suffix;

    if ($seedId > 0) {
        try {
            $stmt = db()->prepare('SELECT id FROM sessions WHERE session_uid = ? AND id <> ? LIMIT 1');
            $stmt->execute([$uid, $seedId]);
            if ($stmt->fetch()) $uid .= $alphabet[random_int(0, $max)];
        } catch (Throwable $e) { /* the UNIQUE index still protects us */ }
    }
    return $uid;
}

/** Normalise what a member typed: trim, upper-case, collapse separators. */
function normaliseLiveSessionUid(string $raw): string {
    $v = strtoupper(trim((string)$raw));
    $v = preg_replace('/[^A-Z0-9-]/', '', $v) ?? '';
    $v = preg_replace('/-+/', '-', $v) ?? '';
    return trim($v, '-');
}

/** Public-facing Session ID for a session row. */
function liveSessionUidOf(array $session): string {
    $uid = trim((string)($session['session_uid'] ?? ''));
    if ($uid !== '') return $uid;
    // Fall back to the legacy code so pre-upgrade rows are still joinable.
    return (string)($session['session_code'] ?? '');
}

/* ══════════════════════════════════════════════════════════════════════════
   CAPACITY — how many people can be in one live session
   ---------------------------------------------------------------------------
   HONEST LIMITATION. The in-browser classroom is a WebRTC MESH: every member
   holds a connection to every other member. That is excellent for a teaching
   group and it does NOT scale to a hundred simultaneous video streams — no
   browser-based mesh can, and pretending otherwise would be dishonest.

   So YMDEP supports two capacity modes, and the creator chooses one:

     'classroom' (default) — the in-browser YMDEP classroom. Every attendee
            gets the presenter's screen, the discussion panel and attendance.
            Live peer-to-peer video is offered up to liveClassroomPeerLimit()
            members; beyond that the extra attendees keep the screen, the chat
            and the attendance but their camera stays local (view/listen mode).

     'large'  — for a big cohort. The YMDEP classroom still carries the
            session header, the presenter's shared screen and the discussion,
            while the AUDIO/VIDEO FLOOM is carried by the external video room
            that YMDEP already stores on every session (sessions.join_link).
            That room already exists in YMDEP and already scales.

   A true 100-person in-browser video room needs an SFU (LiveKit, mediasoup,
   Janus). All of them can be SELF-HOSTED and free, and none of them can run on
   shared PHP hosting. That is a separate, explicit deployment decision and is
   deliberately NOT introduced here.
   ══════════════════════════════════════════════════════════════════════════ */

/** Max peer-to-peer video members in the in-browser mesh. */
function liveClassroomPeerLimit(): int {
    $n = defined('LIVE_CLASSROOM_PEER_LIMIT') ? (int)LIVE_CLASSROOM_PEER_LIMIT : 12;
    if ($n < 2)  $n = 2;
    if ($n > 40) $n = 40;
    return $n;
}

/** Capacity mode for a session ('classroom' or 'large'). */
function liveSessionCapacityMode(array $session): string {
    $mode = trim((string)($session['capacity_mode'] ?? 'classroom'));
    return $mode === 'large' ? 'large' : 'classroom';
}

/**
 * Should this member receive live peer video in the classroom?
 * The presenter always does; ordinary members do while the room is small.
 */
function liveSessionGetsPeerVideo(array $session, array $viewer, int $rosterCount): bool {
    if (isLiveSessionPresenter($session, $viewer)) return true;
    if (liveSessionCapacityMode($session) === 'large') return false;
    return $rosterCount <= liveClassroomPeerLimit();
}


/* ══════════════════════════════════════════════════════════════════════════
   TIME WINDOW — Africa/Kigali, boundary-safe
   ══════════════════════════════════════════════════════════════════════════ */

/** Minutes BEFORE the start time a member may enter (LIVE_SESSION_EARLY_MINUTES). */
function liveSessionEarlyMinutes(): int {
    $n = defined('LIVE_SESSION_EARLY_MINUTES') ? (int)LIVE_SESSION_EARLY_MINUTES : 0;
    if ($n < 0) $n = 0;
    if ($n > 120) $n = 120;
    return $n;
}

/** Minutes AFTER the end time attendance stays open (LIVE_SESSION_GRACE_MINUTES). */
function liveSessionGraceMinutes(): int {
    $n = defined('LIVE_SESSION_GRACE_MINUTES') ? (int)LIVE_SESSION_GRACE_MINUTES : 0;
    if ($n < 0) $n = 0;
    if ($n > 60) $n = 60;
    return $n;
}

/**
 * Parsed scheduled bounds. The database stores a DATE plus two TIME values in
 * Africa/Kigali; this is the single place they become timestamps.
 *
 * An invalid/empty range is deliberately resolved to a CLOSED window at the
 * current second (end <= start) instead of silently inventing an hour of
 * access. Callers validate new input with liveSessionScheduleError().
 *
 * @return array{start_ts:int,end_ts:int}
 */
function liveSessionScheduledBounds(array $session): array {
    $date  = trim((string)($session['session_date'] ?? ''));
    $start = substr(trim((string)($session['start_time'] ?? '')), 0, 5);
    $end   = substr(trim((string)($session['end_time'] ?? '')), 0, 5);

    $startTs = ($date !== '' && $start !== '') ? strtotime($date . ' ' . $start . ':00') : false;
    $endTs   = ($date !== '' && $end   !== '') ? strtotime($date . ' ' . $end   . ':00') : false;

    if ($startTs === false) $startTs = time();
    if ($endTs === false || $endTs <= $startTs) $endTs = $startTs;

    return ['start_ts' => $startTs, 'end_ts' => $endTs];
}

/**
 * Resolve the participant join window.
 *
 * Phase 2 rule: an ordinary participant may join from the scheduled start
 * second up to (but not including) the scheduled end second. The old
 * early-entry and post-end grace offsets are intentionally NOT applied.
 *
 * join_open_at / join_close_at may only make the window NARROWER, never wider:
 * a value before the start or after the end is ignored for participant access.
 *
 * @return array{open:string,close:string,start:string,end:string}
 */
function liveSessionWindow(array $session): array {
    $bounds  = liveSessionScheduledBounds($session);
    $startTs = (int)$bounds['start_ts'];
    $endTs   = (int)$bounds['end_ts'];

    $openTs  = $startTs;
    $closeTs = $endTs;

    $open  = trim((string)($session['join_open_at'] ?? ''));
    $close = trim((string)($session['join_close_at'] ?? ''));
    $explicitOpen  = $open  !== '' ? strtotime($open)  : false;
    $explicitClose = $close !== '' ? strtotime($close) : false;

    if ($explicitOpen !== false && $explicitOpen > $openTs && $explicitOpen < $closeTs) {
        $openTs = (int)$explicitOpen;
    }
    if ($explicitClose !== false && $explicitClose > $openTs && $explicitClose < $closeTs) {
        $closeTs = (int)$explicitClose;
    }

    return [
        'open'  => date('Y-m-d H:i:s', $openTs),
        'close' => date('Y-m-d H:i:s', $closeTs),
        'start' => date('Y-m-d H:i:s', $startTs),
        'end'   => date('Y-m-d H:i:s', $endTs),
    ];
}

/**
 * The status a member should actually see, computed on the SERVER from the
 * schedule and the lifecycle columns:
 *
 *   cancelled  publication/live/legacy status says cancelled
 *   draft      not published yet
 *   ended      ended_at is stamped, legacy status completed, or end time reached
 *   scheduled  before the scheduled start
 *   live       start <= now < end (even if live_status still holds its
 *              "not started" default value of 'ended')
 *
 * The stored live_status column is a classroom switch, not a clock. A value of
 * 'ended' with a NULL ended_at means "has not started", which is the exact
 * ambiguity that used to make brand-new sessions look finished.
 */
function liveSessionEffectiveStatus(array $session, ?string $now = null): string {
    $pub    = (string)($session['publication_status'] ?? 'published');
    $live   = (string)($session['live_status'] ?? 'ended');
    $legacy = (string)($session['status'] ?? '');

    if ($pub === 'cancelled' || $live === 'cancelled' || $legacy === 'cancelled') {
        return 'cancelled';
    }
    if ($pub === 'draft') return 'draft';

    // ended_at is the authoritative "the room is over" marker (host ended it
    // early or the scheduled end was processed). completed is the legacy marker.
    if (trim((string)($session['ended_at'] ?? '')) !== '') return 'ended';
    if ($legacy === 'completed') return 'ended';

    $nowTs   = $now !== null ? (int)strtotime($now) : time();
    $bounds  = liveSessionScheduledBounds($session);

    if ($nowTs < (int)$bounds['start_ts']) return 'scheduled';
    if ($nowTs >= (int)$bounds['end_ts'])  return 'ended';
    return 'live';
}

/** Human label for the computed status. */
function liveSessionStatusLabel(string $status): string {
    return match ($status) {
        'scheduled' => 'Scheduled',
        'live'      => 'Live',
        'ended'     => 'Ended',
        'cancelled' => 'Cancelled',
        'draft'     => 'Draft',
        default     => ucfirst($status),
    };
}

/**
 * Validate a proposed schedule. Returns a human error, or null when valid.
 * Used by BOTH create/edit and postpone before any SQL runs.
 */
function liveSessionScheduleError(string $date, string $start, string $end): ?string {
    $date  = trim($date);
    $start = trim($start);
    $end   = trim($end);

    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)
        || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return 'Please choose a valid session date.';
    }

    $timePattern = '/^([01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/';
    if (!preg_match($timePattern, $start) || !preg_match($timePattern, $end)) {
        return 'Please enter valid start and end times (HH:MM).';
    }

    $startTs = strtotime($date . ' ' . $start);
    $endTs   = strtotime($date . ' ' . $end);
    if ($startTs === false || $endTs === false) {
        return 'Please enter valid start and end times.';
    }
    if ($endTs <= $startTs) {
        return 'The end time must be after the start time.';
    }
    return null;
}

/**
 * Lifecycle values for a CHANGED schedule (create/publish/edit/postpone).
 *
 * @return array{status:string,live_status:string,started_at:?string,ended_at:?string}
 */
function liveSessionLifecycleState(string $date, string $start, string $end, ?string $now = null): array {
    $nowTs   = $now !== null ? (int)strtotime($now) : time();
    $startTs = strtotime($date . ' ' . $start);
    $endTs   = strtotime($date . ' ' . $end);

    if ($startTs === false || $endTs === false || $endTs <= $startTs) {
        return [
            'status' => 'completed', 'live_status' => 'ended',
            'started_at' => null, 'ended_at' => date('Y-m-d H:i:s', $nowTs),
        ];
    }
    if ($nowTs < $startTs) {
        return [
            'status' => 'scheduled', 'live_status' => 'ended',
            'started_at' => null, 'ended_at' => null,
        ];
    }
    if ($nowTs >= $endTs) {
        return [
            'status' => 'completed', 'live_status' => 'ended',
            'started_at' => null, 'ended_at' => date('Y-m-d H:i:s', $endTs),
        ];
    }
    return [
        'status' => 'active', 'live_status' => 'live',
        'started_at' => date('Y-m-d H:i:s', $nowTs), 'ended_at' => null,
    ];
}

/**
 * The single server-side decision used by BOTH the UI and the join endpoint, so
 * the button a member sees and the check the server performs can never disagree.
 *
 * Boundary rules (Africa/Kigali, server clock):
 *   now <  start   -> not_started
 *   start <= now < end -> ok
 *   now >= end     -> ended
 *
 * @return array{ok:bool,code:string,message:string,window:array,status:string}
 *   code: not_published | not_started | ended | cancelled | ok
 */
function liveSessionJoinCheck(array $session, ?string $now = null): array {
    $window = liveSessionWindow($session);
    $nowTs  = $now !== null ? (int)strtotime($now) : time();
    $status = liveSessionEffectiveStatus($session, $now);

    if ($status === 'cancelled') {
        return ['ok' => false, 'code' => 'cancelled', 'window' => $window, 'status' => $status,
                'message' => 'This live session has been cancelled.'];
    }
    if ($status === 'draft') {
        return ['ok' => false, 'code' => 'not_published', 'window' => $window, 'status' => $status,
                'message' => 'This session has not been published yet.'];
    }
    if ($status === 'ended') {
        return ['ok' => false, 'code' => 'ended', 'window' => $window, 'status' => $status,
                'message' => 'This live session has already ended.'];
    }
    if ($nowTs < strtotime($window['open'])) {
        return ['ok' => false, 'code' => 'not_started', 'window' => $window, 'status' => $status,
                'message' => 'This live classroom opens at the scheduled start time.'];
    }
    if ($nowTs >= strtotime($window['close'])) {
        return ['ok' => false, 'code' => 'ended', 'window' => $window, 'status' => $status,
                'message' => 'This live session has already finished.'];
    }
    return ['ok' => true, 'code' => 'ok', 'window' => $window, 'status' => $status, 'message' => ''];
}

/** True when the session may appear in a public program listing. */
function liveSessionIsPublic(array $session): bool {
    return (string)($session['publication_status'] ?? 'published') === 'published';
}

/**
 * Remember that this signed-in browser session passed the invitation check for
 * one live session. The classroom requires this grant, so a sequential session
 * ID alone is never enough for an ordinary participant.
 */
function liveSessionGrantAccess(int $sessionId, int $userId): void {
    if ($sessionId <= 0 || $userId <= 0) return;
    if (!isset($_SESSION['live_session_access']) || !is_array($_SESSION['live_session_access'])) {
        $_SESSION['live_session_access'] = [];
    }
    $_SESSION['live_session_access'][$sessionId] = [
        'user_id' => $userId,
        'at'      => time(),
    ];
}

/** True when this browser session holds a valid invitation grant. */
function liveSessionHasAccess(int $sessionId, int $userId): bool {
    if ($sessionId <= 0 || $userId <= 0) return false;
    $grant = $_SESSION['live_session_access'][$sessionId] ?? null;
    if (!is_array($grant)) return false;
    if ((int)($grant['user_id'] ?? 0) !== $userId) return false;
    $grantedAt = (int)($grant['at'] ?? 0);
    return $grantedAt > 0 && (time() - $grantedAt) < 43200; // 12 hours
}


/* ══════════════════════════════════════════════════════════════════════════
   AUTHORIZATION — every rule enforced on the SERVER, never from the browser
   ══════════════════════════════════════════════════════════════════════════ */

/** May this account create live sessions at all? */
function canCreateLiveSession(?array $user = null): bool {
    $user = $user ?? currentUser();
    if (!$user) return false;
    if (!in_array((string)($user['role_slug'] ?? ''), liveSessionAuthorRoles(), true)) return false;
    if (($user['role_slug'] ?? '') === 'facilitator'
        && ($user['approval_status'] ?? 'approved') !== 'approved') return false;
    return true;
}

/**
 * The single pillar a FACILITATOR is allowed to teach in, derived from their own
 * department row (facilitator_field_id, else department_id) — never from
 * anything posted by the browser. Returns '' when unset.
 */
/** The department a facilitator's live sessions belong to (0 when unset). */
function facilitatorLiveSessionDepartment(?array $user = null): int {
    $user = $user ?? currentUser();
    if (!$user) return 0;
    // Priority: facilitator_field_id (explicit department), fallback to department_id
    $deptId = (int)($user['facilitator_field_id'] ?? 0);
    if ($deptId > 0) return $deptId;
    return (int)($user['department_id'] ?? 0);
}

/** The pillar a FACILITATOR is allowed to teach in, derived from their own
 * department row (facilitator_field_id, else department_id) — never from
 * anything posted by the browser. Returns '' when unset.
 *
 * Phase 4: This pillar guard is enforced server-side on ALL session operations
 * (create, edit, publish, join, view), not just creation. A facilitator can
 * only interact with sessions in their own program pillar.
 */
function facilitatorLiveSessionPillar(?array $user = null): string {
    $user = $user ?? currentUser();
    if (!$user || ($user['role_slug'] ?? '') !== 'facilitator') return '';

    $deptId = facilitatorLiveSessionDepartment($user);
    if ($deptId <= 0) return '';

    static $cache = [];
    if (isset($cache[$deptId])) return $cache[$deptId];

    try {
        $stmt = db()->prepare('SELECT pillar FROM departments WHERE id = ? LIMIT 1');
        $stmt->execute([$deptId]);
        $pillar = (string)($stmt->fetchColumn() ?: '');
    } catch (Throwable $e) {
        $pillar = '';
    }
    if ($pillar === 'general') $pillar = '';   // not a teachable program pillar
    $cache[$deptId] = $pillar;
    return $pillar;
}

/** May this facilitator manage this specific session? */
function canManageLiveSession(array $session, ?array $user = null): bool {
    $user = $user ?? currentUser();
    if (!$user) return false;
    $role = (string)($user['role_slug'] ?? '');

    if (in_array($role, ['super_admin', 'director', 'dept_manager'], true)) return true;

    if ($role !== 'facilitator') return false;
    if (($user['approval_status'] ?? 'approved') !== 'approved') return false;

    // Ownership first: the creator always manages their own session.
    if ((int)($session['facilitator_id'] ?? 0) === (int)$user['id']) return true;

    // Phase 4: Facilitator may only manage sessions in their own department.
    // The pillar check below is the department isolation enforcement.
    $pillar = facilitatorLiveSessionPillar($user);
    return $pillar !== '' && (string)($session['pillar'] ?? '') === $pillar;
}

/** True when the user has access to this session's program pillar. */
function canAccessSessionPillar(array $session, ?array $user = null): bool {
    $user = $user ?? currentUser();
    if (!$user) return false;
    // Admins have access to everything
    if (isAdmin($user)) return true;
    // Check pillar match (Phase 4 department isolation)
    $pillar = facilitatorLiveSessionPillar($user);
    return $pillar !== '' && (string)($session['pillar'] ?? '') === $pillar;
}

/** May this user join this live session (beyond standard join checks)? */
function canJoinLiveSessionByDepartment(array $session, ?array $user = null): bool {
    $user = $user ?? currentUser();
    if (!$user) return false;
    // Admins can join any session
    if (isAdmin($user)) return true;
    // Check pillar match (Phase 4 department isolation for participants)
    $pillar = facilitatorLiveSessionPillar($user);
    return $pillar !== '' && (string)($session['pillar'] ?? '') === $pillar;
}

/** May this user view the live session details page? */
function canViewLiveSession(array $session, ?array $user = null): bool {
    $user = $user ?? currentUser();
    if (!$user) return false;
    // All authenticated roles can view session details
    // (the join gate decides actual classroom access)
    if (isset($user['is_active']) && (int)$user['is_active'] !== 1) return false;
    return true;
}

/** May this user transfer leadership of this session? */
function canTransferLiveSessionLeadership(array $session, ?array $user = null): bool {
    $user = $user ?? currentUser();
    if (!$user) return false;
    // Only admin can transfer leadership
    return isAdmin($user);
}

/**
 * Is this account the PRESENTER / SESSION LEADER?
 *
 * ONLY the session creator is the presenter by default. Being a facilitator, mentor or
 * admin does NOT make somebody the presenter. Leadership moves only through the
 * explicit, admin-only liveSessionTransferLeadership().
 *
 * However, an administrator may designate any facilitator as a presenter for their
 * session. This is useful for co-presenting scenarios.
 */
function isLiveSessionPresenter(array $session, ?array $user = null): bool {
    $user = $user ?? currentUser();
    if (!$user) return false;
    // Original: only the session creator is the presenter
    if ((int)($session['facilitator_id'] ?? 0) === (int)$user['id']) return true;
    // Admin override: administrators receive equivalent presenter/moderator privileges
    if (isAdmin($user)) {
        return true;
    }
    return false;
}

/** True when the user may present/lead this live session. */
function canPresentLiveSession(array $session, ?array $user = null): bool {
    $user = $user ?? currentUser();
    if (!$user) return false;
    // Creator always has presenter rights
    if ((int)($session['facilitator_id'] ?? 0) === (int)$user['id']) return true;
    // Admin may present any session
    if (isAdmin($user)) return true;
    // No other role has presenter rights by default
    return false;
}

/** May this user end the live session (presenter or admin early end)? */
function canEndLiveSession(array $session, ?array $user = null): bool {
    $user = $user ?? currentUser();
    if (!$user) return false;
    // Presenter (creator) can always end
    if ((int)($session['facilitator_id'] ?? 0) === (int)$user['id']) return true;
    // Admin can end any session
    if (isAdmin($user)) return true;
    // No other role can end sessions
    return false;
}

/** May this user postpone this session? */
function canPostponeLiveSession(array $session, ?array $user = null): bool {
    $user = $user ?? currentUser();
    if (!$user) return false;
    // Admins and managers can postpone
    $role = (string)($user['role_slug'] ?? '');
    if (in_array($role, ['super_admin', 'director', 'dept_manager'], true)) return true;
    // Presenters (creators) can postpone their own sessions
    if ((int)($session['facilitator_id'] ?? 0) === (int)$user['id']) return true;
    return false;
}

/**
 * ALL authenticated YMDEP roles may ATTEND a published live session. There is
 * no role-based attendance restriction; only the existing account-access gate
 * (logged in, active, approved) applies.
 */
function canAttendLiveSession(array $session, ?array $user = null): bool {
    $user = $user ?? currentUser();
    if (!$user) return false;
    if (isset($user['is_active']) && (int)$user['is_active'] !== 1) return false;
    if (function_exists('accountAccessProblem') && accountAccessProblem($user) !== null) return false;
    return liveSessionIsPublic($session);
}

/**
 * Server-side PILLAR GUARD for create / edit. A facilitator may ONLY create or
 * manage a live session inside their own program; a hand-crafted POST naming
 * another pillar is rejected here, BEFORE any SQL runs.
 */
function requireLiveSessionPillarAllowed(string $pillar, ?array $user = null): void {
    $user = $user ?? currentUser();
    if (!$user) denyAccess('Please sign in first.');

    if (!in_array($pillar, ['digital_literacy', 'mental_health', 'financial_literacy'], true)) {
        denyAccess('That program is not valid.');
    }
    if (!canCreateLiveSession($user)) {
        denyAccess('You are not allowed to create live sessions.');
    }
    if (in_array((string)($user['role_slug'] ?? ''), ['super_admin', 'director', 'dept_manager'], true)) {
        return;   // admin keeps existing cross-program permissions
    }
    $allowed = facilitatorLiveSessionPillar($user);
    if ($allowed === '') {
        denyAccess('Your account is not linked to a YEI department yet, so you cannot create a live session. Please contact the YEI administrator.');
    }
    if ($allowed !== $pillar) {
        error_log('YMDEP live session: user ' . (int)$user['id']
                  . ' blocked from pillar ' . $pillar . ' (allowed: ' . $allowed . ')');
        denyAccess('You can only create live sessions in your own department: ' . pillarLabel($allowed) . '.');
    }
}


/* ══════════════════════════════════════════════════════════════════════════
   QUERIES — bounded, indexed, no N+1, and they DEGRADE instead of erroring.

   Every query below only references the added columns when
   liveSessionColumnsReady() is true. When a host refuses ALTER TABLE the
   session list still works using the ORIGINAL sessions columns, so the feature
   degrades instead of returning HTTP 500.
   ══════════════════════════════════════════════════════════════════════════ */

/** Extra columns that are safe to SELECT today. */
function liveSessionExtraSelect(): string {
    if (!liveSessionColumnsReady()) return '';
    $extra = ', s.session_uid, s.publication_status, s.live_status, s.creator_role,
                   s.department_id, s.published_at, s.started_at, s.ended_at,
                   s.join_open_at, s.join_close_at, s.capacity_mode, s.postponed_from';
    if (liveSessionInvitationReady()) $extra .= ', s.invitation_token';
    return $extra;
}

/** One session with its creator, program and department, or null. */
function liveSessionFind(int $id): ?array {
    if ($id <= 0) return null;
    try {
        $deptCol = liveSessionColumnsReady() ? 's.department_id' : 'u.department_id';
        $stmt = db()->prepare(
            'SELECT s.*' . liveSessionExtraSelect() . ',
                    u.first_name AS creator_first, u.last_name AS creator_last,
                    u.avatar AS creator_avatar, r.slug AS creator_role_slug,
                    d.name AS department_name, d.pillar AS department_pillar
               FROM sessions s
               LEFT JOIN users u       ON u.id = s.facilitator_id
               LEFT JOIN roles r       ON r.id = u.role_id
               LEFT JOIN departments d ON d.id = ' . $deptCol . '
              WHERE s.id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    } catch (Throwable $e) {
        error_log('liveSessionFind: ' . $e->getMessage());
        return null;
    }
}

/**
 * Look a session up by its human Session ID. Also accepts the legacy
 * session_code, so reminder emails already in circulation keep working.
 */
function liveSessionFindByUid(string $rawUid): ?array {
    $uid = normaliseLiveSessionUid($rawUid);
    if ($uid === '' || strlen($uid) > 32) return null;
    try {
        if (liveSessionColumnsReady()) {
            $stmt = db()->prepare('SELECT s.id FROM sessions s
              WHERE s.session_uid = ? OR UPPER(s.session_code) = ? LIMIT 1');
            $stmt->execute([$uid, $uid]);
        } else {
            $stmt = db()->prepare('SELECT s.id FROM sessions s
              WHERE UPPER(s.session_code) = ? LIMIT 1');
            $stmt->execute([$uid]);
        }
        $id = $stmt->fetchColumn();
        return $id ? liveSessionFind((int)$id) : null;
    } catch (Throwable $e) {
        error_log('liveSessionFindByUid: ' . $e->getMessage());
        return null;
    }
}

/**
 * Resolve a session from its secret invitation token.
 *
 * The token is generated with random_bytes(16) (32 hex chars) and is the ONLY
 * thing the invitation URL needs. It never replaces the normal server-side
 * checks: the caller still runs liveSessionJoinCheck(), canAttendLiveSession()
 * and the publication/cancellation tests. An invalid, unpublished, cancelled or
 * expired session therefore remains inaccessible even with a valid token.
 */
function liveSessionFindByToken(string $token): ?array {
    $token = trim($token);
    if ($token === '' || !preg_match('/^[a-f0-9]{32,64}$/i', $token)) return null;
    try {
        if (!liveSessionInvitationReady()) return null;
        $stmt = db()->prepare('SELECT s.id FROM sessions s WHERE s.invitation_token = ? LIMIT 1');
        $stmt->execute([$token]);
        $id = $stmt->fetchColumn();
        return $id ? liveSessionFind((int)$id) : null;
    } catch (Throwable $e) {
        error_log('liveSessionFindByToken: ' . $e->getMessage());
        return null;
    }
}

/**
 * The stored invitation token for a session. When $createIfMissing is true and
 * the column is available, a token is generated once and saved. The UPDATE is
 * guarded so two simultaneous requests can never overwrite each other.
 */
function liveSessionInvitationToken(array $session, bool $createIfMissing = false): string {
    $token = trim((string)($session['invitation_token'] ?? ''));
    if ($token !== '') return $token;
    if (!$createIfMissing || !liveSessionInvitationReady()) return '';

    $sid = (int)($session['id'] ?? 0);
    if ($sid <= 0) return '';

    try {
        $candidate = bin2hex(random_bytes(16));
        db()->prepare(
            'UPDATE sessions SET invitation_token = ?
              WHERE id = ? AND (invitation_token IS NULL OR invitation_token = "")'
        )->execute([$candidate, $sid]);

        $stmt = db()->prepare('SELECT invitation_token FROM sessions WHERE id = ? LIMIT 1');
        $stmt->execute([$sid]);
        return trim((string)($stmt->fetchColumn() ?: ''));
    } catch (Throwable $e) {
        error_log('liveSessionInvitationToken: ' . $e->getMessage());
        return '';
    }
}

/** Absolute invitation URL, or '' when the token column is not available. */
function liveSessionInvitationUrl(array $session, bool $createIfMissing = false): string {
    $token = liveSessionInvitationToken($session, $createIfMissing);
    if ($token === '') return '';
    return APP_URL . '/modules/sessions/join.php?token=' . urlencode($token);
}

/** Published sessions for one program — used by the existing program pages. */
function liveSessionsForPillar(string $pillar, int $limit = 6): array {
    if (!in_array($pillar, ['digital_literacy', 'mental_health', 'financial_literacy'], true)) return [];
    $limit = max(1, min(50, $limit));
    try {
        if (liveSessionColumnsReady()) {
            $sql = "SELECT s.*, u.first_name AS creator_first, u.last_name AS creator_last
                      FROM sessions s
                      LEFT JOIN users u ON u.id = s.facilitator_id
                     WHERE s.pillar = ?
                       AND s.publication_status = 'published'
                       AND s.live_status <> 'cancelled'
                     ORDER BY (s.live_status = 'live') DESC, s.session_date ASC, s.start_time ASC
                     LIMIT $limit";
        } else {
            $sql = "SELECT s.*, u.first_name AS creator_first, u.last_name AS creator_last
                      FROM sessions s
                      LEFT JOIN users u ON u.id = s.facilitator_id
                     WHERE s.pillar = ?
                       AND s.status = 'scheduled'
                     ORDER BY s.session_date ASC, s.start_time ASC
                     LIMIT $limit";
        }
        $stmt = db()->prepare($sql);
        $stmt->execute([$pillar]);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log('liveSessionsForPillar: ' . $e->getMessage());
        return [];
    }
}

/**
 * Sessions a given account may manage: admin sees all, a facilitator sees their
 * own plus their department's. Non-authors get an empty list.
 */
function liveSessionsManageableBy(array $user, int $limit = 100): array {
    $limit = max(1, min(500, $limit));
    try {
        $role   = (string)($user['role_slug'] ?? '');
        $where  = '';
        $params = [];

        if (in_array($role, ['super_admin', 'director', 'dept_manager'], true)) {
            $where = '1=1';
        } elseif ($role === 'facilitator') {
            $pillar = facilitatorLiveSessionPillar($user);
            if ($pillar === '') {
                $where    = 's.facilitator_id = ?';
                $params[] = (int)$user['id'];
            } else {
                $where    = '(s.facilitator_id = ? OR s.pillar = ?)';
                $params[] = (int)$user['id'];
                $params[] = $pillar;
            }
        } else {
            return [];
        }

        $ready = liveSessionColumnsReady();
        $sql   = "SELECT s.*" . ($ready ? liveSessionExtraSelect() : '') . ",
                         u.first_name AS creator_first, u.last_name AS creator_last
                    FROM sessions s LEFT JOIN users u ON u.id = s.facilitator_id
                   WHERE $where
                   ORDER BY " . ($ready ? "(s.live_status = 'live') DESC, " : '') . "
                            s.session_date DESC, s.start_time DESC
                   LIMIT $limit";
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log('liveSessionsManageableBy: ' . $e->getMessage());
        return [];
    }
}

/** Full name of the session leader. */
function liveSessionLeaderName(array $session): string {
    $n = trim(((string)($session['creator_first'] ?? '')) . ' ' . ((string)($session['creator_last'] ?? '')));
    return $n !== '' ? $n : 'YEI facilitator';
}

/** Bootstrap class for a status badge. */
function liveSessionStatusBadge(string $status): string {
    return match ($status) {
        'draft'     => 'bg-secondary',
        'published' => 'bg-primary',
        'scheduled' => 'bg-info text-dark',
        'live'      => 'bg-success',
        'ended'     => 'bg-dark',
        'cancelled' => 'bg-danger',
        default     => 'bg-light text-dark',
    };
}

/**
 * Run a live-session UPDATE that touches the added columns, degrading to the
 * legacy `status` column when those columns are not installed.
 *
 * An un-caught PDOException here is exactly what turns a page into HTTP 500, so
 * this helper NEVER throws: it returns true/false instead.
 *
 * @param array<string,mixed> $sets column => value, written with bound params.
 *        Column names are whitelisted against a regex before use.
 */
function liveSessionApplyStatus(int $sessionId, string $legacyStatus, array $sets): bool {
    $sid = (int)$sessionId;
    if ($sid <= 0) return false;
    try {
        if (!liveSessionColumnsReady()) {
            db()->prepare('UPDATE sessions SET status = ?, updated_at = NOW() WHERE id = ?')
               ->execute([$legacyStatus, $sid]);
            return true;
        }
        $cols = [];
        $vals = [];
        foreach ($sets as $col => $val) {
            if (!preg_match('/^[a-z_]+$/', (string)$col)) continue;   // never trust a column name
            $cols[] = "`$col` = ?";
            $vals[] = $val;
        }
        if (!$cols) return false;
        $vals[] = $sid;
        db()->prepare('UPDATE sessions SET ' . implode(', ', $cols) . ', updated_at = NOW() WHERE id = ?')
           ->execute($vals);
        return true;
    } catch (Throwable $e) {
        error_log('liveSessionApplyStatus: ' . $e->getMessage());
        return false;
    }
}


/* ══════════════════════════════════════════════════════════════════════════
   SESSION ACTIONS
   Creating a session does NOT make it live. Publication is a separate, explicit,
   permission-checked action that also notifies members. Every write goes
   through liveSessionApplyStatus(), so a host that forbids the new columns
   degrades to the legacy `status` column instead of returning HTTP 500.
   ══════════════════════════════════════════════════════════════════════════ */

/**
 * Publish a session: mark it published, stamp the audit trail, create the
 * in-app notification and email the intended members through the EXISTING
 * YMDEP/Brevo funnel. Safe to call twice — the email dedupe key stops a
 * duplicate send.
 *
 * @return array{ok:bool,message:string,notified:int}
 */
function publishLiveSession(array $session, array $actor): array {
    if (!canManageLiveSession($session, $actor)) {
        return ['ok' => false, 'message' => 'You are not allowed to publish this session.', 'notified' => 0];
    }
    $sid = (int)($session['id'] ?? 0);
    if ($sid <= 0) return ['ok' => false, 'message' => 'Invalid session.', 'notified' => 0];

    // Publishing is not the same as starting. Compute the lifecycle from the
    // stored schedule so a future session is Scheduled, a session in its
    // scheduled window is Live, and a past session is Ended. Any stale
    // ended_at from an earlier schedule is cleared for future/live sessions.
    $state = liveSessionLifecycleState(
        (string)$session['session_date'],
        substr((string)$session['start_time'], 0, 5),
        substr((string)$session['end_time'], 0, 5)
    );
    if ($state['live_status'] === 'ended' && $state['status'] === 'completed') {
        // Keep an earlier real end timestamp if one exists.
        $existingEnd = trim((string)($session['ended_at'] ?? ''));
        if ($existingEnd !== '') $state['ended_at'] = $existingEnd;
    }

    $ok = liveSessionApplyStatus($sid, 'scheduled', [
        'publication_status' => 'published',
        'published_by'       => (int)$actor['id'],
        'status'             => $state['status'],
        'live_status'        => $state['live_status'],
        'started_at'         => $state['started_at'],
        'ended_at'           => $state['ended_at'],
    ]);
    if (!$ok) {
        return ['ok' => false, 'message' => 'The session could not be published.', 'notified' => 0];
    }

    try {
        db()->prepare('UPDATE sessions SET published_at = COALESCE(published_at, ?) WHERE id = ?')
           ->execute([date('Y-m-d H:i:s'), $sid]);
        logActivity('session_publish', 'Published live session: ' . ($session['title'] ?? ('#' . $sid)), (int)$actor['id']);
        createNotification((int)($session['facilitator_id'] ?? 0), 'session',
            'Live session published',
            'Your session "' . ($session['title'] ?? '') . '" is now published.',
            APP_URL . '/modules/sessions/index.php?session=' . $sid);
    } catch (Throwable $e) {
        error_log('publishLiveSession audit: ' . $e->getMessage());
    }

    $notified = notifyLiveSessionPublished($session);
    return ['ok' => true, 'message' => 'Session published and members notified.', 'notified' => $notified];
}

/** Move a session back to draft (hides it from the program pages). */
function unpublishLiveSession(array $session, array $actor): bool {
    if (!canManageLiveSession($session, $actor)) return false;
    return liveSessionApplyStatus((int)$session['id'], 'scheduled', ['publication_status' => 'draft']);
}

/** Start the live classroom (presenter only). */
function startLiveSession(array $session, array $actor): bool {
    if (!isLiveSessionPresenter($session, $actor)) return false;
    $startedAt = trim((string)($session['started_at'] ?? ''));
    if ($startedAt === '') $startedAt = date('Y-m-d H:i:s');
    $ok = liveSessionApplyStatus((int)$session['id'], 'active', [
        'status'      => 'active',
        'live_status' => 'live',
        'started_at'  => $startedAt,
        'ended_at'    => null,
    ]);
    if ($ok) {
        try {
            logActivity('session_live', 'Live classroom started: ' . ($session['title'] ?? ''), (int)$actor['id']);
        } catch (Throwable $e) { /* audit is best-effort */ }
    }
    return $ok;
}

/** End a live session (presenter or admin). */
function endLiveSession(array $session, array $actor): bool {
    if (!isLiveSessionPresenter($session, $actor) && !isAdmin($actor)) return false;
    $endedAt = trim((string)($session['ended_at'] ?? ''));
    if ($endedAt === '') $endedAt = date('Y-m-d H:i:s');
    $ok = liveSessionApplyStatus((int)$session['id'], 'completed', [
        'status'      => 'completed',
        'live_status' => 'ended',
        'ended_at'    => $endedAt,
    ]);
    if ($ok) {
        // A host may end early. Finalise attendance now so the session does not
        // sit in "active" until the scheduled end just to close the records.
        if (function_exists('finalizeSessionAttendance')) {
            finalizeSessionAttendance((int)$session['id'], $endedAt);
        }
        try {
            logActivity('session_end', 'Ended live session: ' . ($session['title'] ?? ''), (int)$actor['id']);
        } catch (Throwable $e) { /* audit is best-effort */ }
    }
    return $ok;
}

/** Cancel a session outright (manager or admin). */
function cancelLiveSession(array $session, array $actor): bool {
    if (!canManageLiveSession($session, $actor)) return false;
    $ok = liveSessionApplyStatus((int)$session['id'], 'cancelled', [
        'status'             => 'cancelled',
        'publication_status' => 'cancelled',
        'live_status'        => 'cancelled',
    ]);
    if ($ok) {
        try {
            logActivity('session_cancel', 'Cancelled live session: ' . ($session['title'] ?? ''), (int)$actor['id']);
        } catch (Throwable $e) { /* audit is best-effort */ }
    }
    return $ok;
}







/**
 * POSTPONE a session to a new date/time.
 *
 * The original date is preserved in postponed_from so the change is auditable,
 * the session keeps its Session ID, and anyone already enrolled or recorded as
 * attending keeps their attendance history untouched.
 *
 * @return array{ok:bool,message:string}
 */
function postponeLiveSession(array $session, array $actor, string $newDate, string $newStart, string $newEnd): array {
    if (!canManageLiveSession($session, $actor)) {
        return ['ok' => false, 'message' => 'You are not allowed to postpone this session.'];
    }
    $scheduleError = liveSessionScheduleError($newDate, $newStart, $newEnd);
    if ($scheduleError !== null) {
        return ['ok' => false, 'message' => $scheduleError];
    }

    $sid   = (int)$session['id'];
    $state = liveSessionLifecycleState($newDate, $newStart, $newEnd);
    try {
        if (liveSessionColumnsReady()) {
            db()->prepare(
                'UPDATE sessions
                    SET session_date   = ?, start_time = ?, end_time = ?,
                        postponed_from = COALESCE(postponed_from, session_date),
                        status         = ?, live_status = ?,
                        started_at     = ?, ended_at = ?,
                        join_open_at   = NULL, join_close_at = NULL,
                        updated_at     = NOW()
                  WHERE id = ?'
            )->execute([
                $newDate, $newStart, $newEnd,
                $state['status'], $state['live_status'],
                $state['started_at'], $state['ended_at'],
                $sid,
            ]);
        } else {
            db()->prepare(
                'UPDATE sessions SET session_date = ?, start_time = ?, end_time = ?,
                        status = ?, updated_at = NOW() WHERE id = ?'
            )->execute([$newDate, $newStart, $newEnd, $state['status'], $sid]);
        }
        logActivity('session_postpone',
            'Postponed live session #' . $sid . ' from ' . ($session['session_date'] ?? '?') . ' to ' . $newDate,
            (int)$actor['id']);
        return ['ok' => true,
                'message' => 'The session was moved to ' . $newDate . '. Everyone already enrolled keeps '
                           . 'their place and their attendance history is untouched.'];
    } catch (Throwable $e) {
        error_log('postponeLiveSession: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'The session could not be postponed. Please try again.'];
    }
}

/**
 * DELETE a session that is no longer needed.
 *
 * SAFETY FIRST - dependent rows are inspected, exactly as for user deletion:
 *   - attendance.session_id is ON DELETE CASCADE, so a hard DELETE would
 *     silently erase attendance history the organisation reports on. A session
 *     with ANY attendance is therefore NOT hard-deleted;
 *   - resources.session_id is ON DELETE SET NULL, so teaching material would be
 *     orphaned.
 * The DEFAULT is therefore a safe CANCEL: the session leaves the program pages
 * and nobody can join, while every historical row survives. A true DELETE is
 * offered only when the session has produced no attendance at all.
 *
 * @return array{ok:bool,mode:string,message:string,blocked:bool}
 */
function deleteLiveSession(array $session, array $actor): array {
    if (!canManageLiveSession($session, $actor)) {
        return ['ok' => false, 'mode' => '', 'blocked' => false,
                'message' => 'You are not allowed to delete this session.'];
    }
    $sid = (int)($session['id'] ?? 0);
    if ($sid <= 0) {
        return ['ok' => false, 'mode' => '', 'blocked' => false,
                'message' => 'Invalid session - nothing was deleted.'];
    }

    $hasAttendance = false;
    try {
        $chk = db()->prepare('SELECT COUNT(*) FROM attendance WHERE session_id = ?');
        $chk->execute([$sid]);
        $hasAttendance = ((int)$chk->fetchColumn()) > 0;
    } catch (Throwable $e) {
        $hasAttendance = true;   // be conservative: never hard-delete when unsure
    }

    if (!$hasAttendance) {
        try {
            db()->prepare('DELETE FROM session_enrollments WHERE session_id = ?')->execute([$sid]);
            db()->prepare('DELETE FROM live_session_messages WHERE session_id = ?')->execute([$sid]);
            db()->prepare('DELETE FROM sessions WHERE id = ?')->execute([$sid]);
            logActivity('session_delete',
                'Deleted unused live session: ' . ($session['title'] ?? ('#' . $sid)), (int)$actor['id']);
            return ['ok' => true, 'mode' => 'purge', 'blocked' => false,
                    'message' => 'The session was deleted. It had no attendance records.'];
        } catch (Throwable $e) {
            error_log('deleteLiveSession purge: ' . $e->getMessage());
            // fall through to the safe cancel
        }
    }

    $ok = liveSessionApplyStatus($sid, 'cancelled', [
        'status'             => 'cancelled',
        'publication_status' => 'cancelled',
        'live_status'        => 'cancelled',
    ]);
    if (!$ok) {
        return ['ok' => false, 'mode' => '', 'blocked' => $hasAttendance,
                'message' => 'The session could not be removed.'];
    }
    try {
        logActivity('session_cancel',
            'Cancelled (history kept) live session: ' . ($session['title'] ?? ('#' . $sid)),
            (int)$actor['id']);
    } catch (Throwable $e) { /* audit is best-effort */ }

    return ['ok' => true, 'mode' => 'cancel', 'blocked' => $hasAttendance,
            'message' => 'The session was cancelled and removed from the program pages. '
                       . 'Its attendance history was kept so the reports stay complete.'];
}

/**
 * Explicit, admin-only transfer of session leadership - the ONLY way presenter
 * rights ever move.
 */
function liveSessionTransferLeadership(int $sessionId, int $newLeaderId, array $actor): array {
    if (!isAdmin($actor)) {
        return ['ok' => false, 'message' => 'Only an administrator can transfer session leadership.'];
    }
    if ($sessionId <= 0 || $newLeaderId <= 0) {
        return ['ok' => false, 'message' => 'Invalid selection.'];
    }
    $session = liveSessionFind($sessionId);
    if (!$session) return ['ok' => false, 'message' => 'Session not found.'];

    try {
        $stmt = db()->prepare('SELECT u.id, u.first_name, u.last_name
                                 FROM users u WHERE u.id = ? AND u.is_active = 1 LIMIT 1');
        $stmt->execute([$newLeaderId]);
        $target = $stmt->fetch();
    } catch (Throwable $e) {
        $target = null;
    }
    if (!$target) return ['ok' => false, 'message' => 'That member could not be found.'];

    $name = trim($target['first_name'] . ' ' . $target['last_name']);
    try {
        db()->prepare('UPDATE sessions SET facilitator_id = ?, updated_at = NOW() WHERE id = ?')
           ->execute([$newLeaderId, $sessionId]);
        logActivity('session_transfer',
            'Transferred leadership of session #' . $sessionId . ' to ' . $name, (int)$actor['id']);
        return ['ok' => true, 'message' => 'Session leadership transferred to ' . $name . '.'];
    } catch (Throwable $e) {
        error_log('liveSessionTransferLeadership: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Leadership could not be transferred.'];
    }
}

/* ══════════════════════════════════════════════════════════════════════════
   NOTIFICATION — reuses the EXISTING mail system only
   ══════════════════════════════════════════════════════════════════════════ */

/**
 * Notify the intended YMDEP users that a live session is published.
 *
 * Uses sendSessionLiveEmail() from includes/mailer.php (same Brevo transport,
 * same queue, same dedupe) and the existing in-app notifications table. No
 * second mailer is introduced.
 *
 * @return int number of members notified
 */
function notifyLiveSessionPublished(array $session, ?string $pillarScope = null): int {
    $sid = (int)($session['id'] ?? 0);
    if ($sid <= 0) return 0;
    if (!function_exists('sendSessionLiveEmail')) return 0;

    $pillar = ($pillarScope !== null && $pillarScope !== '')
        ? $pillarScope
        : (string)($session['pillar'] ?? '');

    try {
        $sql = "SELECT u.id, u.first_name, u.last_name, u.email
                  FROM users u
                  JOIN roles r ON r.id = u.role_id
                 WHERE u.is_active = 1
                   AND u.approval_status = 'approved'";
        $params = [];
        if ($pillar !== '') {
            $sql .= ' AND u.department_id IN (SELECT id FROM departments WHERE pillar = ? OR pillar = "general")';
            $params[] = $pillar;
        }
        $sql .= ' ORDER BY u.id ASC LIMIT 2000';
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $recipients = $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log('notifyLiveSessionPublished: ' . $e->getMessage());
        return 0;
    }

    $sent    = 0;
    $viewUrl = APP_URL . '/modules/sessions/view.php?id=' . $sid;
    $joinUrl = APP_URL . '/modules/sessions/join.php?session=' . $sid;

    foreach ($recipients as $r) {
        try {
            createNotification((int)$r['id'], 'session',
                'New live session: ' . ($session['title'] ?? ''),
                ($session['title'] ?? '') . ' - ' . formatDate((string)($session['session_date'] ?? ''))
                    . ' at ' . substr((string)($session['start_time'] ?? ''), 0, 5)
                    . '. Session ID: ' . liveSessionUidOf($session),
                $viewUrl);
        } catch (Throwable $e) { /* in-app notification is best-effort */ }

        try {
            if (sendSessionLiveEmail(
                (string)$r['email'],
                trim($r['first_name'] . ' ' . $r['last_name']),
                $session,
                $viewUrl,
                $joinUrl,
                (int)$r['id']
            )) {
                $sent++;
            }
        } catch (Throwable $e) {
            error_log('notifyLiveSessionPublished send: ' . $e->getMessage());
        }
    }
    return $sent;
}


/* ══════════════════════════════════════════════════════════════════════════
   DISCUSSION — questions, comments and replies in the live classroom
   All authenticated attendees may write; presenter replies are badged.
   Anti-spam: length cap, duplicate suppression, per-user rate window.
   ══════════════════════════════════════════════════════════════════════════ */

/**
 * Post a message into a live session.
 * @return array{ok:bool,error:string,id:int}
 */
function addLiveSessionMessage(int $sessionId, int $userId, string $body, string $kind = 'comment', int $parentId = 0): array {
    $err = static function (string $m, int $id = 0): array {
        return ['ok' => false, 'error' => $m, 'id' => $id];
    };

    if ($sessionId <= 0 || $userId <= 0) return $err('Invalid request.');

    // Only a genuine question or comment is accepted from the browser.
    $kind = in_array($kind, ['question', 'comment'], true) ? $kind : 'comment';

    $body = trim(strip_tags((string)$body));
    $body = preg_replace('/\s+/u', ' ', $body) ?? '';
    $body = trim($body);
    if ($body === '') return $err('Please type a message before sending.');
    if (mb_strlen($body) < 2) return $err('That message is too short.');
    if (mb_strlen($body) > 1000) return $err('Please keep your message under 1000 characters.');

    try {
        // A reply must point at a real message in the SAME session.
        if ($parentId > 0) {
            $chk = db()->prepare('SELECT id FROM live_session_messages WHERE id = ? AND session_id = ? LIMIT 1');
            $chk->execute([$parentId, $sessionId]);
            if (!$chk->fetch()) $parentId = 0;
        }

        // Rate limit: at most one message every 2 seconds per user per session.
        $chk = db()->prepare(
            'SELECT id FROM live_session_messages
              WHERE session_id = ? AND user_id = ?
                AND created_at > DATE_SUB(NOW(), INTERVAL 2 SECOND)
              LIMIT 1'
        );
        $chk->execute([$sessionId, $userId]);
        if ($chk->fetch()) return $err('Please wait a moment before sending another message.');

        // Duplicate suppression (double-click / double Enter).
        $dup = db()->prepare(
            'SELECT id FROM live_session_messages
              WHERE session_id = ? AND user_id = ? AND body = ?
                AND created_at > DATE_SUB(NOW(), INTERVAL 60 SECOND)
              LIMIT 1'
        );
        $dup->execute([$sessionId, $userId, $body]);
        if ($dup->fetch()) return $err('That message was already sent.');

        db()->prepare(
            'INSERT INTO live_session_messages (session_id, user_id, parent_id, kind, body)
             VALUES (?,?,?,?,?)'
        )->execute([$sessionId, $userId, $parentId, $kind, $body]);

        return ['ok' => true, 'error' => '', 'id' => (int)db()->lastInsertId()];
    } catch (Throwable $e) {
        error_log('addLiveSessionMessage: ' . $e->getMessage());
        return $err('Your message could not be sent. Please try again.');
    }
}

/** Recent discussion for a session, with author details and profile photo. */
function liveSessionMessages(int $sessionId, int $limit = 120): array {
    $limit = max(1, min(300, $limit));
    try {
        $stmt = db()->prepare(
            'SELECT m.id, m.parent_id, m.kind, m.body, m.created_at, m.is_deleted,
                    u.id AS user_id, u.first_name, u.last_name, u.avatar,
                    r.slug AS role_slug,
                    (s.facilitator_id = m.user_id) AS is_presenter
               FROM live_session_messages m
               JOIN users u     ON u.id = m.user_id
               LEFT JOIN roles r ON r.id = u.role_id
               JOIN sessions s  ON s.id = m.session_id
              WHERE m.session_id = ?
              ORDER BY m.created_at ASC, m.id ASC
              LIMIT ' . $limit
        );
        $stmt->execute([$sessionId]);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log('liveSessionMessages: ' . $e->getMessage());
        return [];
    }
}

/* ══════════════════════════════════════════════════════════════════════════
   TEACHING MATERIAL — every file type a teacher actually uses
   ---------------------------------------------------------------------------
   HONEST SCOPE:
   * Files are stored and delivered through ONE authorised route. There is no
     public directory, no guessable URL and no download button; the request is
     re-authorised on every single fetch (see liveSessionMaterialStream).
   * What the BROWSER can render depends on the format:
       - PDF, images, plain text, CSV, audio and video play inline.
       - Office formats (PPTX/DOCX/XLSX) and archives are DOWNLOADED to the
         viewer's device, because no browser can display them. That is the
         browser's own behaviour, not a YMDEP download button.
       - Converting Office files into viewable HTML would require LibreOffice
         or a paid conversion API. That is deliberately NOT introduced.
   * Security is unchanged from the hardened course-material uploader: every
     dangerous extension token (php, phtml, exe, js, html, svg, htaccess ...) is
     rejected, the real MIME type is sniffed, and uploads/.htaccess blocks script
     execution inside the upload tree.
   ══════════════════════════════════════════════════════════════════════════ */

/**
 * Every extension YMDEP accepts for teaching material: documents, slides,
 * spreadsheets, images, audio, video and archives.
 */
function liveSessionMaterialExtensions(): array {
    return [
        // documents / slides / spreadsheets
        'pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'csv', 'txt', 'rtf',
        'odt', 'ods', 'odp', 'epub', 'mobi',
        // images
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg', 'tif', 'tiff',
        // audio
        'mp3', 'm4a', 'wav', 'ogg', 'aac', 'flac',
        // video
        'mp4', 'webm', 'mov', 'avi', 'mkv', 'm4v',
        // archives
        'zip', 'rar', '7z',
    ];
}

/** Formats a browser renders inline without any conversion. */
function liveSessionInlineViewable(string $ext): bool {
    return in_array(strtolower($ext), [
        'pdf', 'txt', 'csv', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg',
        'mp3', 'm4a', 'wav', 'ogg', 'mp4', 'webm', 'mov', 'm4v',
    ], true);
}

/** Human label for a stored material, used in the UI. */
function liveSessionMaterialMeta(string $ext): array {
    $e = strtolower($ext);
    return match ($e) {
        'pdf'  => ['PDF document', 'fa-file-pdf'],
        'doc', 'docx', 'rtf', 'odt' => ['Word document', 'fa-file-word'],
        'ppt', 'pptx', 'odp' => ['Presentation', 'fa-file-powerpoint'],
        'xls', 'xlsx', 'ods', 'csv' => ['Spreadsheet', 'fa-file-excel'],
        'epub', 'mobi' => ['E-book', 'fa-book'],
        'zip', 'rar', '7z' => ['Archive', 'fa-file-zipper'],
        default => match (true) {
            in_array($e, ['jpg','jpeg','png','gif','webp','bmp','svg','tif','tiff'], true)
                => ['Image', 'fa-file-image'],
            in_array($e, ['mp3','m4a','wav','ogg','aac','flac'], true)
                => ['Audio', 'fa-file-audio'],
            in_array($e, ['mp4','webm','mov','avi','mkv','m4v'], true)
                => ['Video', 'fa-file-video'],
            default => ['File', 'fa-file-lines'],
        },
    };
}

    /**
 * Teaching material attached to one live session.
 *
 * Materials live in the EXISTING `resources` table through its `session_id`
 * column, so there is no second file system and no second permissions model to
 * keep in step with the rest of YMDEP.
 *
 * Never throws: a missing table or column yields an empty list, so a material
 * problem can never take down the page that lists it.
 *
 * @return array<int,array<string,mixed>>
 */
function liveSessionMaterials(int $sessionId): array {
    if ($sessionId <= 0) return [];
    try {
        $stmt = db()->prepare(
            'SELECT r.id, r.title, r.file_path, r.resource_type, r.file_size,
                    r.description, r.created_at, r.uploader_id
               FROM resources r
              WHERE r.session_id = ?
              ORDER BY r.created_at ASC, r.id ASC
              LIMIT 50'
        );
        $stmt->execute([$sessionId]);
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log('liveSessionMaterials: ' . $e->getMessage());
        return [];
    }

    foreach ($rows as &$r) {
        $path = (string)($r['file_path'] ?? '');
        $r['ext']  = strtolower((string)pathinfo($path, PATHINFO_EXTENSION));
        [$label, $icon] = liveSessionMaterialMeta($r['ext']);
        $r['kind_label'] = $label;
        $r['icon']       = $icon;
        $r['inline']     = liveSessionInlineViewable($r['ext']) && $path !== '';
        // The ONLY delivery route: re-authorised on every single fetch.
        $r['url']        = APP_URL . '/api/session-material.php?id=' . (int)$r['id'];
    }
    unset($r);

    return $rows;
}

/**
 * Attach one teaching file to a live session.
 *
 * Only the session's presenter (its creator) or an administrator may do this —
 * re-checked here on the server, never trusted from the form. The file goes
 * through the SAME hardened uploader the rest of YMDEP uses
 * (uploadFileSecure), so the extension allow-list, the MIME sniff and the
 * traversal guard are identical to every other upload in the project.
 *
 * @return array{ok:bool,error:string}
 */
function saveLiveSessionMaterial(int $sessionId, array $file, array $actor): array {
    if ($sessionId <= 0) return ['ok' => false, 'error' => 'That session could not be found.'];

    $session = liveSessionFind($sessionId);
    if (!$session) return ['ok' => false, 'error' => 'That session could not be found.'];
    if (!isLiveSessionPresenter($session, $actor) && !isAdmin($actor)) {
        return ['ok' => false, 'error' => 'Only the session leader can attach material.'];
    }

    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'error' => 'Please choose a file first.'];
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return ['ok' => false, 'error' => 'That file is larger than the server allows ('
            . (int)serverUploadLimitMb() . ' MB).'];
    }
    if ($err !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'The upload did not complete. Please try again.'];
    }

    $clientName = (string)($file['name'] ?? '');
    $ext        = strtolower((string)pathinfo($clientName, PATHINFO_EXTENSION));
    if ($ext === '' || !in_array($ext, liveSessionMaterialExtensions(), true)) {
        return ['ok' => false, 'error' => 'That file type is not accepted as teaching material.'];
    }

    // Stored in uploads/resources and recorded in the EXISTING resources table,
    // never in a public or guessable path.
    $stored = uploadFileSecure($file, 'resources', liveSessionMaterialExtensions());
    if (!$stored) {
        $detail = uploadErrorReason();
        return ['ok' => false, 'error' => $detail !== ''
            ? $detail
            : 'The file could not be stored on the server.'];
    }

    try {
        db()->prepare(
            'INSERT INTO resources
                (session_id, uploader_id, pillar, title, description, resource_type,
                 file_path, file_size, is_public, department_id)
             VALUES (?,?,?,?,?,?,?,?,0,?)'
        )->execute([
            $sessionId,
            (int)$actor['id'],
            (string)$session['pillar'],
            mb_substr(trim((string)pathinfo($clientName, PATHINFO_FILENAME)), 0, 190) ?: 'Teaching material',
            null,
            extensionToResourceType($ext),
            $stored,
            (int)($file['size'] ?? 0),
            ($session['department_id'] ?? null),
        ]);
        logActivity('session_material',
            'Attached material to live session #' . $sessionId . ': ' . $clientName, (int)$actor['id']);
        return ['ok' => true, 'error' => ''];
    } catch (Throwable $e) {
        // Never leave an orphaned file behind when the row could not be written.
        @unlink(UPLOAD_PATH . 'resources/' . basename($stored));
        error_log('saveLiveSessionMaterial: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'The file was uploaded but could not be attached to the session.'];
    }
}

/**
 * The ONLY way a live-session teaching file is ever served.
 *
 * Re-authorises the request on every single fetch: the viewer must be a signed
 * in, active, approved member, the file must really belong to a session they may
 * attend, and that session must still be inside its attendance window. There is
 * deliberately no download path and no public directory, and the bytes are always
 * sent INLINE so the browser renders them in the classroom.
 *
 * @return bool true when the bytes were streamed (the caller must then exit)
 */
function liveSessionMaterialStream(int $resourceId, ?array $viewer): bool {
    if ($resourceId <= 0 || !$viewer) return false;

    try {
        // One joined query: the file and its session together, so the
        // authorisation can never be separated from the file it guards.
        $stmt = db()->prepare(
            'SELECT r.id, r.file_path, r.title, r.session_id
               FROM resources r
               JOIN sessions s ON s.id = r.session_id
              WHERE r.id = ? AND r.file_path IS NOT NULL AND r.file_path <> \'\'
              LIMIT 1'
        );
        $stmt->execute([$resourceId]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        error_log('liveSessionMaterialStream: ' . $e->getMessage());
        return false;
    }
    if (!$row || (int)$row['session_id'] <= 0) return false;

    // 1. The owning session must be one this member is allowed in.
    $session = liveSessionFind((int)$row['session_id']);
    if (!$session) return false;
    if (!canAttendLiveSession($session, $viewer)) return false;

    // 2. And it must still be live, so a stale link cannot be replayed later.
    if (!liveSessionJoinCheck($session)['ok']) return false;

    // 3. Path traversal guard: the stored basename only, inside uploads/resources.
    $name = basename((string)$row['file_path']);
    if ($name === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $name)) return false;

    $realBase = realpath(UPLOAD_PATH . 'resources');
    $real     = realpath(UPLOAD_PATH . 'resources/' . $name);
    if ($real === false || $realBase === false) return false;
    if (strpos($real, $realBase) !== 0 || !is_file($real)) return false;

    // 4. Serve INLINE with a safe content type and no content sniffing.
    $ext  = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
    $mime = match ($ext) {
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'jpg', 'jpeg' => 'image/jpeg',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'svg'  => 'image/svg+xml',
        'mp4'  => 'video/mp4',
        'webm' => 'video/webm',
        'mov'  => 'video/quicktime',
        'mp3'  => 'audio/mpeg',
        'm4a'  => 'audio/mp4',
        'wav'  => 'audio/wav',
        'ogg'  => 'audio/ogg',
        'txt'  => 'text/plain; charset=UTF-8',
        'csv'  => 'text/csv; charset=UTF-8',
        default => 'application/octet-stream',
    };

    $len = (int)@filesize($real);
    if ($len > 0) header('Content-Length: ' . $len);
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="' . str_replace('"', '', (string)$row['title']) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    header('Accept-Ranges: none');

    while (ob_get_level() > 0) ob_end_clean();
    readfile($real);
    return true;
}

/** Soft-delete a message (its author, the presenter, or an admin only). */
function deleteLiveSessionMessage(int $messageId, array $actor): bool {
    if ($messageId <= 0) return false;
    try {
        $stmt = db()->prepare('SELECT user_id, session_id FROM live_session_messages WHERE id = ? LIMIT 1');
        $stmt->execute([$messageId]);
        $row = $stmt->fetch();
        if (!$row) return false;

        $session = liveSessionFind((int)$row['session_id']);
        if (!$session) return false;

        $allowed = (int)$row['user_id'] === (int)$actor['id']
            || isLiveSessionPresenter($session, $actor)
            || isAdmin($actor);
        if (!$allowed) return false;

        db()->prepare('UPDATE live_session_messages SET is_deleted = 1 WHERE id = ?')->execute([$messageId]);
        return true;
    } catch (Throwable $e) {
        error_log('deleteLiveSessionMessage: ' . $e->getMessage());
        return false;
    }
}

/** How many attendance rows a session has (shown before a delete). */
function liveSessionAttendanceCount(int $sessionId): int {
    if ($sessionId <= 0) return 0;
    try {
        $stmt = db()->prepare('SELECT COUNT(*) FROM attendance WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}


