<?php
/**
 * cron/process-emails.php
 * ────────────────────────────────────────────────────────────────────────────
 * YMDEP email queue worker.
 *
 * Runs the queue and is safe to call in three ways:
 *
 *  1) CLI / real cron (best):
 *       * * * * * /usr/local/bin/php /home/xxx/cron/process-emails.php
 *
 *  2) Web cron (cron-job.org, UptimeRobot, InfinityFree "Cron" if available):
 *       https://your-domain/cron/process-emails.php?token=YOUR_TOKEN
 *
 *  3) Admin button: Dashboard → Admin Panel → Email Queue → "Process now".
 *
 * It never sends an email twice (jobs are claimed atomically) and it stops
 * after a controlled batch so Gmail's limits are respected.
 * ────────────────────────────────────────────────────────────────────────────
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/email_queue.php';
require_once __DIR__ . '/../includes/mailer.php';

$isCli = (PHP_SAPI === 'cli');

if (!$isCli) {
    header('Content-Type: text/plain; charset=utf-8');
    // The queue worker must never be callable by a random visitor.
    $token = (string)($_GET['token'] ?? $_POST['token'] ?? '');
    if ($token === '' || !hash_equals(YMDEP_CRON_TOKEN, $token)) {
        http_response_code(403);
        echo "Forbidden\n";
        exit;
    }
}

$limit  = isset($_GET['limit']) ? max(1, min(25, (int)$_GET['limit'])) : (int)EMAIL_QUEUE_BATCH;
$worker = $isCli ? 'cron-cli' : 'cron-web';

$start = microtime(true);
$stats = ymdepProcessEmailQueue($limit, $worker);
$ms    = (int)round((microtime(true) - $start) * 1000);

echo '[' . date('Y-m-d H:i:s') . "] YMDEP email worker ({$worker})\n";
echo 'claimed=' . $stats['claimed']
   . ' sent=' . $stats['sent']
   . ' retry=' . $stats['retry']
   . ' failed=' . $stats['failed']
   . ' skipped=' . $stats['skipped']
   . ' reclaimed=' . $stats['reclaimed']
   . " duration={$ms}ms\n";

// Health snapshot (no secrets are ever printed).
$q = ymdepEmailQueueStats();
echo 'queue: total=' . $q['total'] . ' pending=' . $q['pending'] . ' sent=' . $q['sent'] . ' failed=' . $q['failed'] . "\n";
echo 'last_sent=' . ($q['last_sent_at'] ?: 'never') . "\n";
if ($q['last_error']) {
    echo 'last_error=' . preg_replace('/\s+/', ' ', (string)$q['last_error']) . "\n";
}
echo "done\n";
