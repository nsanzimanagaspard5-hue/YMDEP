<?php
/**
 * cron/kick.php — InfinityFree-compatible email delivery trigger.
 * ────────────────────────────────────────────────────────────────────────────
 * InfinityFree's free plan does not provide cron jobs, and a registration
 * request must not wait for SMTP. So right after a user registers (or asks
 * for a resend / OTP) the browser fires a tiny non-blocking beacon at this
 * endpoint:
 *
 *     <img src="/cron/kick.php?u=USER_ID&k=HMAC&n=2" width="1" height="1" alt="">
 *
 * The beacon starts a SEPARATE PHP process that delivers that user's queued
 * emails (SMTP + retries). The user's page has already rendered, so
 * registration stays instant even if Gmail is slow.
 *
 * SECURITY
 *  - access requires an HMAC derived from YMDEP_CRON_TOKEN and the user id
 *    (ymdepEmailKickKey), so nobody can use it as an open relay/spam trigger;
 *  - it can only ever deliver emails already queued FOR THAT USER;
 *  - output is a 1×1 transparent GIF, so nothing leaks into the page.
 * ────────────────────────────────────────────────────────────────────────────
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/email_queue.php';
require_once __DIR__ . '/../includes/mailer.php';

// Never cache this endpoint.
header('Content-Type: image/gif');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');

$userId = (int)($_GET['u'] ?? 0);
$key    = (string)($_GET['k'] ?? '');
$max    = isset($_GET['n']) ? max(1, min(5, (int)$_GET['n'])) : 2;

$ok = $userId > 0
   && $key !== ''
   && hash_equals(ymdepEmailKickKey($userId), $key);

if ($ok) {
    // Keep the process alive in the background where the SAPI supports it:
    // the browser has already received the page, so this work is invisible.
    try {
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(60);
        }
        ymdepProcessEmailQueueForUser($userId, $max);
    } catch (Throwable $e) {
        error_log('YMDEP kick error: ' . $e->getMessage());
    }
}

// 1×1 transparent GIF (43 bytes).
echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
