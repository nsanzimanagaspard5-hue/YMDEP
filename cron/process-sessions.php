<?php
/**
 * cron/process-sessions.php
 * Automatic session lifecycle based on Africa/Kigali time.
 * Run every minute:  * * * * * php /path/to/cron/process-sessions.php
 *
 * Phase 2 rules:
 *  - scheduled -> active/live when the SCHEDULED START is reached
 *  - active/live -> completed/ended when the SCHEDULED END is reached
 *  - a host may end early through the UI; that path finalises attendance itself
 *  - draft, cancelled and already-ended sessions are never re-activated
 *  - all comparisons use the PHP Africa/Kigali clock, not MySQL NOW()/CURDATE()
 *
 * At completion attendance is finalised through finalizeSessionAttendance(),
 * the same function used by an early host end.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/attendance.php';
require_once __DIR__ . '/../includes/live_sessions.php';

$cli = (PHP_SAPI === 'cli');
function logLine(string $msg, bool $cli): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . ($cli ? "\n" : "<br>\n");
}

$pdo = db();
ensureLiveSessionSchema();
$hasLifecycle = liveSessionColumnsReady();
$now = date('Y-m-d H:i:s');
logLine("Session processor started", $cli);

// 1. Activate ONLY published sessions whose scheduled start has arrived and
//    whose scheduled end has not passed. The old CURDATE() test dropped
//    sessions shortly after midnight because MySQL's date can differ from the
//    Africa/Kigali date used everywhere else.
$sql = "SELECT s.*, u.email, u.first_name, u.last_name
          FROM sessions s
          JOIN users u ON u.id = s.facilitator_id
         WHERE s.status = 'scheduled'
           AND CONCAT(s.session_date, ' ', s.start_time) <= ?
           AND CONCAT(s.session_date, ' ', s.end_time) > ?";
if ($hasLifecycle) {
    $sql .= " AND s.publication_status = 'published'
              AND s.live_status <> 'cancelled'";
}
$sql .= " ORDER BY s.session_date ASC, s.start_time ASC LIMIT 50";
$stmt = $pdo->prepare($sql);
$stmt->execute([$now, $now]);
$activated = 0;
while ($row = $stmt->fetch()) {
    $sid = (int)$row['id'];
    if ($hasLifecycle) {
        $upd = $pdo->prepare(
            "UPDATE sessions
                SET status = 'active',
                    live_status = 'live',
                    started_at = COALESCE(started_at, CONCAT(session_date, ' ', start_time)),
                    ended_at = NULL
              WHERE id = ? AND status = 'scheduled'"
        );
    } else {
        $upd = $pdo->prepare("UPDATE sessions SET status = 'active' WHERE id = ? AND status = 'scheduled'");
    }
    $upd->execute([$sid]);
    if ($upd->rowCount() > 0) {
        $activated++;
        logLine("Session #{$sid} '{$row['title']}' is now ACTIVE/LIVE (code: {$row['session_code']})", $cli);
        // Notify facilitator
        try {
            $pdo->prepare('INSERT INTO notifications (user_id,type,title,message,link) VALUES (?,?,?,?,?)')
                ->execute([(int)$row['facilitator_id'], 'session_start',
                    'Your session is live', "Session '{$row['title']}' is now active. Attendance is open.",
                    APP_URL . '/modules/sessions/attendance.php?session=' . $sid]);
        } catch (Throwable $e) {}
    }
}

// 2. Complete sessions whose scheduled end has arrived. `scheduled` is included
//    so a missed cron tick cannot leave a past session permanently live.
$sql = "SELECT * FROM sessions
         WHERE status IN ('scheduled','active')
           AND CONCAT(session_date, ' ', end_time) <= ?";
if ($hasLifecycle) {
    $sql .= " AND publication_status = 'published'
              AND live_status <> 'cancelled'";
}
$sql .= " ORDER BY session_date ASC, end_time ASC LIMIT 50";
$stmt = $pdo->prepare($sql);
$stmt->execute([$now]);
$completed = 0;
while ($row = $stmt->fetch()) {
    $sid = (int)$row['id'];
    $sessionEndTs = strtotime((string)$row['session_date'] . ' ' . (string)$row['end_time']);
    $sessionEnd   = $sessionEndTs !== false ? date('Y-m-d H:i:s', $sessionEndTs) : $now;

    // Finalise durations, late/partial status and absentees. Shared with an
    // early host end so both paths write exactly the same records.
    finalizeSessionAttendance($sid, $sessionEnd);

    if ($hasLifecycle) {
        $pdo->prepare(
            "UPDATE sessions
                SET status = 'completed',
                    live_status = 'ended',
                    started_at = COALESCE(started_at, CONCAT(session_date, ' ', start_time)),
                    ended_at = COALESCE(ended_at, ?)
              WHERE id = ?"
        )->execute([$sessionEnd, $sid]);
    } else {
        $pdo->prepare("UPDATE sessions SET status = 'completed' WHERE id = ?")->execute([$sid]);
    }
    $completed++;
    logLine("Session #{$sid} '{$row['title']}' COMPLETED and archived (code: {$row['session_code']})", $cli);

    // Notify facilitator
    try {
        $pdo->prepare('INSERT INTO notifications (user_id,type,title,message,link) VALUES (?,?,?,?,?)')
            ->execute([(int)$row['facilitator_id'], 'session_complete',
                'Session completed', "Session '{$row['title']}' has ended. Attendance has been saved automatically.",
                APP_URL . '/modules/sessions/attendance.php?session=' . $sid]);
    } catch (Throwable $e) {}
}

logLine("Done. Activated: {$activated}, Completed: {$completed}.", $cli);
