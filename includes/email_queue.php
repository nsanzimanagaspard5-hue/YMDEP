<?php
/**
 * includes/email_queue.php
 * ────────────────────────────────────────────────────────────────────────────
 * Lightweight, dependency-free email queue for YMDEP.
 *
 * WHY: on shared hosting (InfinityFree) an SMTP connection can be slow or
 * blocked, and a registration request must never hang or lose the
 * verification / OTP email. Registration therefore:
 *
 *     SAVE USER → CREATE VERIFICATION/OTP RECORD → ENQUEUE EMAIL JOB → DONE
 *
 * and delivery happens in a worker (cron/process-emails.php, the lightweight
 * "kick" endpoint, or the Admin "Process now" button).
 *
 * GUARANTEES
 *  - one row per email; every row stores its own recipient + user_id, so an
 *    OTP / verification link can never be delivered to another user;
 *  - a job is CLAIMED atomically (UPDATE … WHERE status='pending') so two
 *    workers can never deliver the same email twice;
 *  - bounded retries with exponential backoff, then FAILED;
 *  - duplicate submits are absorbed (unique dedupe key);
 *  - no Redis / RabbitMQ / Node / Docker — plain MySQL + PHP only, as the
 *    current hosting requires.
 *
 * SECURITY: SMTP credentials are only ever read from config/config.php by
 * includes/mailer.php. Nothing here logs or returns a password.
 * ────────────────────────────────────────────────────────────────────────────
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

/**
 * Add email_queue.body_text when it is missing.
 *
 * Non-destructive: only ever ADDS a nullable column. Shared hosting accounts
 * often lack ALTER privileges, so a failure is logged and ignored — the queue
 * still works and ymdep_transport_send() derives the text part from the HTML.
 */
function ymdepEnsureEmailQueueTextColumn(): bool {
    static $done = null;
    if ($done !== null) return $done;
    try {
        $cols = db()->query("SHOW COLUMNS FROM `email_queue` LIKE 'body_text'")->fetchAll();
        if (empty($cols)) {
            db()->exec("ALTER TABLE `email_queue` ADD COLUMN `body_text` MEDIUMTEXT DEFAULT NULL AFTER `body_html`");
        }
        $done = true;
    } catch (Throwable $e) {
        error_log('YMDEP email_queue body_text column unavailable: ' . $e->getMessage());
        $done = false;
    }
    return $done;
}

/** Has this install got the body_text column? (worker uses it to pass AltBody) */
function ymdep_email_queue_has_text(): bool {
    return ymdepEnsureEmailQueueTextColumn();
}

/** Has the queue table been verified during this request? */
function ymdep_email_queue_ready(): bool {
    static $ready = null;
    if ($ready === null) {
        $ready = ymdepEnsureEmailQueue();
    }
    return $ready;
}

/**
 * Incremental, NON-DESTRUCTIVE migration.
 * Creates email_queue only when it does not exist; never alters/drops data.
 */
function ymdepEnsureEmailQueue(): bool {
    static $done = null;
    if ($done !== null) return $done;

    $columns = "
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `user_id` INT UNSIGNED DEFAULT NULL,
        `recipient_email` VARCHAR(191) NOT NULL,
        `recipient_name` VARCHAR(160) DEFAULT NULL,
        `subject` VARCHAR(255) NOT NULL,
        `body_html` MEDIUMTEXT NOT NULL,
        `body_text` MEDIUMTEXT DEFAULT NULL,
        `email_type` VARCHAR(40) NOT NULL DEFAULT 'generic',
        `dedupe_key` VARCHAR(191) DEFAULT NULL,
        `status` ENUM('pending','processing','sent','failed','cancelled') NOT NULL DEFAULT 'pending',
        `priority` TINYINT UNSIGNED NOT NULL DEFAULT 5,
        `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
        `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 5,
        `available_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `locked_at` DATETIME DEFAULT NULL,
        `locked_by` VARCHAR(60) DEFAULT NULL,
        `last_attempt_at` DATETIME DEFAULT NULL,
        `sent_at` DATETIME DEFAULT NULL,
        `error_message` VARCHAR(500) DEFAULT NULL,
        `transport` VARCHAR(24) DEFAULT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_dedupe` (`dedupe_key`),
        KEY `idx_status_available` (`status`,`available_at`),
        KEY `idx_recipient` (`recipient_email`),
        KEY `idx_user_type` (`user_id`,`email_type`),
        KEY `idx_created` (`created_at`)";

    try {
        if (db()->query("SHOW TABLES LIKE 'email_queue'")->fetchColumn()) {
            // The table already exists. Add body_text if an older install does
            // not have it yet. This ALTER is NON-DESTRUCTIVE (nullable column
            // only, no data touched) and is a pure optimisation: when it fails
            // the queue still works and the transport falls back to building
            // the text part from the HTML.
            ymdepEnsureEmailQueueTextColumn();
            $done = true;
            return true;
        }
    } catch (Throwable $e) {
        error_log('YMDEP email_queue lookup error: ' . $e->getMessage());
    }

    // 1st attempt: with the optional FK (keeps referential integrity).
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS `email_queue` ($columns,
            CONSTRAINT `fk_emailq_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $done = true;
        return true;
    } catch (Throwable $e) {
        error_log('YMDEP email_queue create (FK) error: ' . $e->getMessage());
    }

    // 2nd attempt: without the FK, for hosts that reject it on existing data.
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS `email_queue` ($columns
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $done = true;
    } catch (Throwable $e2) {
        error_log('YMDEP email_queue create error: ' . $e2->getMessage());
        $done = false;
    }
    return $done;
}

/**
 * Add an email job to the queue.
 *
 * @param array $opts dedupe_key (string|null), priority (int), available_at (mysql datetime)
 * @return array{queued:bool,id:?int,reason:string,skipped:bool}
 */
function ymdepEnqueueEmail(
    string $toEmail,
    string $toName,
    string $subject,
    string $htmlBody,
    string $type = 'generic',
    ?int $userId = null,
    array $opts = []
): array {
    $result = ['queued' => false, 'id' => null, 'reason' => '', 'skipped' => false];

    $toEmail = strtolower(trim($toEmail));
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        $result['reason'] = 'invalid_recipient';
        return $result;
    }
    if (!ymdep_email_queue_ready()) {
        $result['reason'] = 'queue_unavailable';
        return $result;
    }

    // Absorb accidental double submits (same recipient + type + dedupe key).
    if (!empty($opts['dedupe_key'])) {
        try {
            $dup = db()->prepare('SELECT id FROM email_queue
                                  WHERE recipient_email = ? AND email_type = ? AND dedupe_key = ? LIMIT 1');
            $dup->execute([$toEmail, $type, (string)$opts['dedupe_key']]);
            if ($existing = $dup->fetchColumn()) {
                $result['id']      = (int)$existing;
                $result['reason']  = 'duplicate';
                $result['skipped'] = true;
                return $result;
            }
        } catch (Throwable $e) { /* fall through and try to insert */ }
    }

    try {
        // available_at is written with MySQL's OWN clock (NOW()), never with
        // PHP's date(). The worker claims jobs with "available_at <= NOW()", so
        // mixing a PHP timestamp (Africa/Kigali, UTC+2) with a MySQL timestamp
        // (UTC on InfinityFree) scheduled every job ~2 hours in the future and
        // silently delayed or cancelled all YMDEP email. Both sides must speak
        // the same clock.
        $hasText = ymdep_email_queue_has_text();
        $sql = 'INSERT INTO email_queue
                 (user_id, recipient_email, recipient_name, subject, body_html, email_type,
                  dedupe_key, status, priority, attempts, max_attempts, available_at, created_at'
               . ($hasText ? ', body_text' : '') . ')
                VALUES (?,?,?,?,?,?,?,\'pending\',?,0,?,COALESCE(?, NOW()),NOW()'
               . ($hasText ? ',?' : '') . ')';
        $params = [
            $userId ?: null,
            $toEmail,
            $toName !== '' ? mb_substr($toName, 0, 160) : null,
            mb_substr($subject, 0, 255),
            $htmlBody,
            $type,
            $opts['dedupe_key'] ?? null,
            max(1, min(9, (int)($opts['priority'] ?? 5))),
            (int)EMAIL_QUEUE_MAX_ATTEMPTS,
            // Only pass an explicit schedule when the caller really wants one
            // (used by the retry back-off). Normal sends leave it NULL so the
            // column defaults to the database's current time.
            $opts['available_at'] ?? null,
        ];
        // The hand-written plain-text alternative, so a job delivered later by
        // the background worker still carries the real verification URL.
        if ($hasText) $params[] = ($opts['body_text'] ?? '');
        db()->prepare($sql)->execute($params);
        $result['queued'] = true;
        $result['id']     = (int)db()->lastInsertId();
        $result['reason'] = 'queued';
        return $result;
    } catch (PDOException $e) {
        // 23000 = duplicate dedupe key → the same job is already queued.
        if ((string)$e->getCode() === '23000') {
            $result['reason']  = 'duplicate';
            $result['skipped'] = true;
            return $result;
        }
        error_log('YMDEP enqueue error: ' . $e->getMessage());
        $result['reason'] = 'db_error';
        return $result;
    }
}

/** Put jobs abandoned by a crashed worker back into PENDING. */
function ymdepReclaimStuckEmailJobs(): int {
    try {
        $stmt = db()->prepare("UPDATE email_queue
                                  SET status = 'pending', locked_at = NULL, locked_by = NULL
                                WHERE status = 'processing'
                                  AND locked_at IS NOT NULL
                                  AND locked_at < (NOW() - INTERVAL ? MINUTE)");
        $stmt->execute([(int)EMAIL_QUEUE_STUCK_MINUTES]);
        return $stmt->rowCount();
    } catch (Throwable $e) {
        return 0;
    }
}
/**
 * Deliver pending jobs. Safe to call concurrently: each job is atomically
 * claimed before it is sent, so no email can ever be sent twice.
 *
 * @return array{claimed:int,sent:int,failed:int,retry:int,skipped:int,reclaimed:int}
 */
function ymdepProcessEmailQueue(int $limit = 0, string $worker = 'auto'): array {
    $stats = ['claimed' => 0, 'sent' => 0, 'failed' => 0, 'retry' => 0, 'skipped' => 0, 'reclaimed' => 0];

    if (!ymdep_email_queue_ready()) {
        $stats['skipped'] = 1;
        return $stats;
    }

    $limit  = $limit > 0 ? min(50, $limit) : (int)EMAIL_QUEUE_BATCH;
    $worker = mb_substr($worker, 0, 60);
    $stats['reclaimed'] = ymdepReclaimStuckEmailJobs();

    try {
        $stmt = db()->prepare("SELECT id FROM email_queue
                                WHERE status = 'pending' AND available_at <= NOW()
                                ORDER BY priority ASC, id ASC
                                LIMIT " . max(1, $limit));
        $stmt->execute();
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        error_log('YMDEP queue select error: ' . $e->getMessage());
        $stats['skipped'] = 1;
        return $stats;
    }

    foreach ($ids as $id) {
        ymdepPaceEmailSend();
        $one = ymdepClaimAndDeliver((int)$id, $worker);
        foreach ($stats as $k => $v) { if (isset($one[$k])) $stats[$k] += $one[$k]; }
    }
    return $stats;
}

/**
 * Spacing between consecutive SMTP handshakes from this server.
 *
 * WHY: when many participants register at once, the queue is the thing that
 * saves us — but without pacing, every waiting worker would open its own
 * connection to smtp.gmail.com in the same second. A burst like that is exactly
 * the pattern Gmail answers with 421-4.7.x / "unauthenticated" style
 * throttling, and it is why a legitimate programme suddenly starts bouncing.
 *
 * A small file lock holds the "last send" timestamp, so the gap is enforced
 * ACROSS separate PHP processes (kick beacon, footer drain, cron, admin
 * button), not just inside one request.
 */
function ymdepPaceEmailSend(): void {
    $gapMs = defined('EMAIL_SEND_MIN_GAP_MS') ? (int)EMAIL_SEND_MIN_GAP_MS : 0;
    if ($gapMs <= 0) return;

    $file = ymdep_mail_log_path() . '.pace';
    $fh = @fopen($file, 'c+');
    if ($fh === false) return;                 // never let pacing break delivery

    try {
        if (!flock($fh, LOCK_EX)) return;
        $now  = (int)round(microtime(true) * 1000);
        $last = 0;
        if (($raw = stream_get_contents($fh)) !== false && trim($raw) !== '') {
            $last = (int)trim($raw);
        }
        $waitMs = ($last > 0) ? ($last + $gapMs - $now) : 0;
        if ($waitMs > 0) {
            // Cap the wait so one request can never be blocked for long; the
            // remaining jobs simply stay pending for the next worker run.
            $maxWait = 3000;
            if ($waitMs > $maxWait) $waitMs = $maxWait;
            usleep($waitMs * 1000);
            $now = (int)round(microtime(true) * 1000);
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, (string)$now);
        fflush($fh);
    } catch (Throwable $e) {
        // pacing is best-effort only
    } finally {
        @flock($fh, LOCK_UN);
        @fclose($fh);
    }
}

/** Process only the pending jobs of one user (used by the instant "kick"). */
function ymdepProcessEmailQueueForUser(int $userId, int $limit = 3): array {
    $stats = ['claimed' => 0, 'sent' => 0, 'failed' => 0, 'retry' => 0, 'skipped' => 0, 'reclaimed' => 0];
    if ($userId <= 0 || !ymdep_email_queue_ready()) { $stats['skipped'] = 1; return $stats; }
    try {
        $stmt = db()->prepare("SELECT id FROM email_queue
                                WHERE user_id = ? AND status = 'pending' AND available_at <= NOW()
                                ORDER BY priority ASC, id ASC LIMIT " . max(1, min(10, $limit)));
        $stmt->execute([$userId]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) { $stats['skipped'] = 1; return $stats; }

    foreach ($ids as $id) {
        ymdepPaceEmailSend();
        $one = ymdepClaimAndDeliver((int)$id, 'kick');
        foreach ($stats as $k => $v) { if (isset($one[$k])) $stats[$k] += $one[$k]; }
    }
    return $stats;
}
/**
 * Atomic claim + deliver + status update for a single job.
 * Uses a conditional UPDATE so only one worker in the world can claim it.
 */
function ymdepClaimAndDeliver(int $id, string $worker = 'worker', bool $allowFailedRetry = false): array {
    $stats = ['claimed' => 0, 'sent' => 0, 'failed' => 0, 'retry' => 0, 'skipped' => 0, 'reclaimed' => 0];
    if ($id <= 0 || !ymdep_email_queue_ready()) { $stats['skipped'] = 1; return $stats; }

    $statuses = $allowFailedRetry ? "('pending','failed')" : "('pending')";
    try {
        $claim = db()->prepare("UPDATE email_queue
                                   SET status = 'processing',
                                       attempts = attempts + 1,
                                       last_attempt_at = NOW(),
                                       locked_at = NOW(),
                                       locked_by = ?
                                 WHERE id = ? AND status IN $statuses AND available_at <= NOW()");
        $claim->execute([mb_substr($worker, 0, 60), $id]);
        if ($claim->rowCount() !== 1) { $stats['skipped'] = 1; return $stats; }
    } catch (Throwable $e) {
        error_log('YMDEP queue claim error: ' . $e->getMessage());
        $stats['skipped'] = 1;
        return $stats;
    }
    $stats['claimed'] = 1;

    try {
        $g = db()->prepare('SELECT * FROM email_queue WHERE id = ?');
        $g->execute([$id]);
        $job = $g->fetch();
    } catch (Throwable $e) { $job = null; }
    if (!$job) { $stats['skipped'] = 1; return $stats; }

    $error = null;
    $transport = null;
    $ok = false;
    try {
        if (function_exists('ymdep_transport_send')) {
            $ok = ymdep_transport_send(
                (string)$job['recipient_email'],
                (string)($job['recipient_name'] ?? ''),
                (string)$job['subject'],
                (string)$job['body_html'],
                $error,
                $transport,
                true,   // body is already a complete HTML document
                // The hand-written plain-text alternative stored with the job, so
                // a deferred delivery still carries the real verification URL.
                (string)($job['body_text'] ?? '')
            );
        } else {
            $error = 'transport_missing';
        }
    } catch (Throwable $e) {
        $error = 'exception: ' . $e->getMessage();
        $ok = false;
    }

    try {
        if ($ok) {
            db()->prepare("UPDATE email_queue
                              SET status = 'sent', sent_at = NOW(), error_message = NULL,
                                  transport = ?, locked_at = NULL, locked_by = NULL
                            WHERE id = ? AND status = 'processing'")
                ->execute([(string)$transport, $id]);
            $stats['sent'] = 1;
        } else {
            $attempts = (int)$job['attempts'];
            $max      = max(1, (int)$job['max_attempts']);
            $errText  = mb_substr((string)($error ?: 'unknown_smtp_error'), 0, 500);

            // A PERMANENT rejection must never be retried. Retrying a policy
            // block only burns more of the sender's daily allowance and looks
            // abusive to Gmail, so those jobs fail immediately and are recorded
            // for an administrator to read.
            //
            //   5.7.x  → sender blocked / policy rejection   (PERMANENT)
            //   5.1.x  → bad or unknown recipient            (PERMANENT)
            //   535    → authentication failed               (PERMANENT)
            //   5.4.5  → daily sending limit reached          (TEMPORARY —
            //            it clears when the quota resets, so retrying is correct)
            //   4xx    → temporary network / busy condition  (TEMPORARY)
            //
            // ymdep_mail_is_temporary() encodes exactly this table in one place
            // so the queue and the diagnostics never disagree.
            $permanent = function_exists('ymdep_mail_is_temporary')
                ? !ymdep_mail_is_temporary($errText)
                : (bool)preg_match('/\b(5\.7\.\d+|5\.1\.\d+|535)\b/i', $errText);
            if ($permanent || $attempts >= $max) {
                db()->prepare("UPDATE email_queue
                                  SET status = 'failed', error_message = ?,
                                      locked_at = NULL, locked_by = NULL
                                WHERE id = ? AND status = 'processing'")
                    ->execute([$errText, $id]);
                $stats['failed'] = 1;
                $stage = function_exists('ymdep_mail_stage_of') ? ymdep_mail_stage_of($errText) : 'smtp';
                ymdep_mail_log('job #' . $id . ($permanent ? ' PERMANENTLY REJECTED' :
                          ' FAILED after ' . $attempts . ' attempt(s)')
                          . ' stage=' . $stage
                          . ' to=' . (string)$job['recipient_email']
                          . ' : ' . $errText);
            } else {
                // Exponential backoff, capped at 1 hour, with a small random
                // jitter so a burst of simultaneous failures does not retry in
                // lockstep (which Gmail sees as a spike).
                $delay = min(3600, (int)EMAIL_QUEUE_RETRY_BASE * (2 ** max(0, $attempts - 1)));
                $delay += random_int(0, max(1, (int)($delay * 0.2)));

                // A DAILY QUOTA is not a transient fault: it clears on a rolling
                // 24-hour window, so the normal 2-minute backoff would simply
                // burn every remaining attempt and hammer Gmail all day. Hold the
                // job for the full pause window instead. The shared circuit
                // breaker in ymdep_mail_gate() also stops the other jobs, so this
                // delay only governs when THIS job is picked up again.
                if (function_exists('ymdep_mail_is_quota_error')
                    && ymdep_mail_is_quota_error($errText)) {
                    $delay = max($delay, defined('MAIL_QUOTA_COOLDOWN')
                        ? (int)MAIL_QUOTA_COOLDOWN : 3600);
                }
                db()->prepare("UPDATE email_queue
                                  SET status = 'pending',
                                      available_at = (NOW() + INTERVAL ? SECOND),
                                      error_message = ?,
                                      locked_at = NULL, locked_by = NULL
                                WHERE id = ? AND status = 'processing'")
                    ->execute([$delay, $errText, $id]);
                $stats['retry'] = 1;
                ymdep_mail_log('job #' . $id . ' retry in ' . $delay . 's (attempt ' . $attempts . '/' . $max . ') : ' . $errText);
            }
        }
    } catch (Throwable $e) {
        error_log('YMDEP queue update error: ' . $e->getMessage());
        try {
            db()->prepare("UPDATE email_queue SET status = 'pending', locked_at = NULL
                            WHERE id = ? AND status = 'processing'")->execute([$id]);
        } catch (Throwable $e2) {}
    }
    return $stats;
}

/** Queue counters for the admin email screen / health checks. */
function ymdepEmailQueueStats(): array {
    $out = ['total' => 0, 'pending' => 0, 'processing' => 0, 'sent' => 0, 'failed' => 0,
            'cancelled' => 0, 'last_sent_at' => null, 'last_error' => null];
    if (!ymdep_email_queue_ready()) return $out;
    try {
        foreach (db()->query("SELECT status, COUNT(*) AS c FROM email_queue GROUP BY status")->fetchAll() as $r) {
            $st = (string)$r['status'];
            if (array_key_exists($st, $out)) $out[$st] = (int)$r['c'];
            $out['total'] += (int)$r['c'];
        }
        $lastSent = db()->query("SELECT MAX(sent_at) FROM email_queue WHERE status = 'sent'")->fetchColumn();
        $out['last_sent_at'] = $lastSent ?: null;
        $lastErr = db()->query("SELECT error_message FROM email_queue
                                 WHERE error_message IS NOT NULL ORDER BY id DESC LIMIT 1")->fetchColumn();
        $out['last_error'] = $lastErr ?: null;
    } catch (Throwable $e) {}
    return $out;
}

/** Most recent jobs (admin list). */
function ymdepEmailQueueRecent(int $limit = 50): array {
    if (!ymdep_email_queue_ready()) return [];
    try {
        $stmt = db()->prepare('SELECT id, user_id, recipient_email, recipient_name, subject, email_type,
                                      status, attempts, max_attempts, available_at, last_attempt_at, sent_at,
                                      error_message, transport, created_at
                                 FROM email_queue ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)));
        $stmt->execute();
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Move permanently FAILED jobs back to PENDING so they can be delivered again.
 *
 * WHY THIS IS NEEDED: a job that fails with a permanent error (a wrong App
 * Password gives "535", a blocked host gives a connection error) is marked
 * 'failed' and, by design, is NEVER picked up by a worker again. That is
 * correct while the fault persists — retrying into a wall just burns the
 * sender's allowance — but it means every participant who registered while
 * mail was broken has a link sitting in the queue that will never arrive, even
 * after the App Password is corrected.
 *
 * Without this, fixing the configuration only helps NEW emails; the people who
 * were already stuck stay stuck. This puts their jobs back in line so the very
 * next worker run delivers them.
 *
 * Only 'failed' rows are touched, and their attempt counter is reset, so this
 * is safe to run repeatedly.
 *
 * @return int number of jobs requeued
 */
function ymdepRequeueFailedEmailJobs(int $limit = 200): int {
    if (!ymdep_email_queue_ready()) return 0;
    try {
        $limit = max(1, min(1000, $limit));
        // Deliberately restricted to ACCOUNT emails (verification / otp / reset).
        // A permanently rejected broadcast or partnership notice should not be
        // silently resent, and a 'failed' job of those types is usually a real
        // rejection worth reading rather than retrying.
        $types = "'verification','otp','password_reset','reset'";
        $sql = "UPDATE email_queue
                   SET status = 'pending',
                       attempts = 0,
                       available_at = NOW(),
                       error_message = NULL,
                       locked_at = NULL,
                       locked_by = NULL
                 WHERE status = 'failed'
                   AND email_type IN ($types)
                 ORDER BY id ASC
                 LIMIT " . (int)$limit;
        $n = (int)db()->exec($sql);
        if ($n > 0) {
            ymdep_mail_log('REQUEUED ' . $n . ' previously failed account email(s) after a configuration fix');
        }
        return $n;
    } catch (Throwable $e) {
        error_log('YMDEP requeue failed emails error: ' . $e->getMessage());
        return 0;
    }
}

/** Per-user HMAC key so a public page can trigger delivery without a global secret. */
function ymdepEmailKickKey(int $userId): string {
    return substr(hash_hmac('sha256', 'ymdep-email-kick-' . $userId, YMDEP_CRON_TOKEN), 0, 32);
}

/**
 * Nudge the queue right after a registration / OTP page load so the user gets
 * the email within seconds when SMTP is reachable, without ever letting a
 * failure break the page. Runs at most once per request.
 */
function ymdepEmailQueueNudge(?int $userId = null): void {
    static $already = false;
    if ($already || !EMAIL_QUEUE_ENABLED) return;
    $already = true;
    try {
        if ($userId) {
            ymdepProcessEmailQueueForUser($userId, 2);
        } else {
            ymdepProcessEmailQueue(2, 'nudge');
        }
    } catch (Throwable $e) {
        error_log('YMDEP queue nudge error: ' . $e->getMessage());
    }
}
 
/**
 * Deliver a user's queued emails AFTER the current response has been flushed.
 *
 * Why this exists: InfinityFree's free plan gives NO cron jobs, and the kick
 * beacon (a 1x1 <img>) depends on the visitor's browser actually requesting it.
 * This hook finishes the HTTP response first (PHP-FPM / LiteSpeed) and then
 * sends the mail in the very same process, so a verification link, OTP or
 * password-reset link leaves the server within seconds on EVERY host.
 *
 * It is safe to call many times: only the first call registers the hook, jobs
 * are claimed atomically (a queued email can never be sent twice) and any error
 * is logged instead of bubbling up into the page.
 */
function ymdepEmailQueueAfterResponse(?int $userId = null, int $limit = 2): void {
    static $registered = false;
    if ($registered) return;
    if (!defined('EMAIL_QUEUE_ENABLED') || !EMAIL_QUEUE_ENABLED) return;
    $registered = true;

    register_shutdown_function(function () use ($userId, $limit) {
        $flushed = false;
        if (!headers_sent()) {
            // Send the finished page to the visitor before touching SMTP.
            if (function_exists('fastcgi_finish_request')) {
                try { @fastcgi_finish_request(); $flushed = true; } catch (Throwable $e) {}
            } elseif (function_exists('litespeed_finish_request')) {
                try { @litespeed_finish_request(); $flushed = true; } catch (Throwable $e) {}
            }
        }
        if (function_exists('ignore_user_abort')) { @ignore_user_abort(true); }
        if (function_exists('set_time_limit')) { @set_time_limit($flushed ? 60 : 20); }

        try {
            if ($userId !== null && $userId > 0) {
                ymdepProcessEmailQueueForUser($userId, $limit);
            } else {
                ymdepProcessEmailQueue($limit, 'shutdown');
            }
        } catch (Throwable $e) {
            error_log('YMDEP background email delivery error: ' . $e->getMessage());
        }
    });
}

/**
 * Render a lightweight, non-blocking beacon <img> tag that kicks
 * delivery for $userId in a background request.
 */
function ymdepEmailKickTag(int $userId, int $limit = 2): string {
    if ($userId <= 0) return '';
    $key = ymdepEmailKickKey($userId);
    $url = APP_URL . '/cron/kick.php?u=' . $userId . '&k=' . urlencode($key) . '&n=' . max(1, min(5, $limit));
    return '<img src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" width="1" height="1" alt="" style="display:none;position:absolute;left:-9999px;" loading="eager">';
}

/** Cheap check: how many emails are waiting to be delivered right now? */
function ymdepEmailQueuePendingCount(): int {
    if (!ymdep_email_queue_ready()) return 0;
    try {
        return (int)db()->query("SELECT COUNT(*) FROM email_queue
                                  WHERE status = 'pending' AND available_at <= NOW()")->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Site-wide safety net for hosts WITHOUT cron jobs (InfinityFree free plan).
 *
 * includes/footer.php calls this on every page. It is deliberately cheap:
 *  - at most one check per visitor per minute (session throttle);
 *  - one indexed COUNT() query, and only when something is actually waiting;
 *  - delivery then happens AFTER the page has been flushed (see
 *    ymdepEmailQueueAfterResponse), so no visitor ever waits for SMTP.
 *
 * This guarantees a password-reset / verification email is delivered even when
 * a browser blocks the 1x1 "kick" beacon.
 */
function ymdepEmailQueueFooterDrain(int $limit = 3): void {
    if (!defined('EMAIL_QUEUE_ENABLED') || !EMAIL_QUEUE_ENABLED) return;
    // Only throttle when we own a session (avoids writing sessions on pages
    // that intentionally do not start one).
    if (session_status() === PHP_SESSION_ACTIVE) {
        $last = (int)($_SESSION['__ymdep_q_drain'] ?? 0);
        if ($last > 0 && (time() - $last) < 60) return;
        $_SESSION['__ymdep_q_drain'] = time();
    }
    if (ymdepEmailQueuePendingCount() < 1) return;
    ymdepEmailQueueAfterResponse(null, $limit);
}

