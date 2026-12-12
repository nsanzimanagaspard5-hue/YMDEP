<?php
/**
 * donations/webhook.php — YMDEP Paypack event/webhook endpoint.
 *
 * Receives Paypack transaction events, verifies them, and updates the donation.
 * SECURITY: duplicate-event prevention (unique event_id), payload-hash logging,
 * webhook-mode check, optional shared-secret header check, amount/reference
 * verification, parameterized SQL, sanitized logging. NEVER leaks secrets or
 * internal errors. A donation becomes SUCCESSFUL only here — never from the
 * initial Cash-In API response.
 */
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/paypack-service.php';
startSecureSession();

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed.']);
    exit;
}

$rawBody = file_get_contents('php://input');
if (!is_string($rawBody) || strlen($rawBody) > 2000000) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid payload.']);
    exit;
}
$payloadHash = hash('sha256', $rawBody ?: '');
$payload = json_decode($rawBody ?: '', true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid JSON.']);
    exit;
}

/* ── 1) Webhook-mode check ── */
$modeHeader = trim((string)($_SERVER['HTTP_X_WEBHOOK_MODE'] ?? ''));
$cfgMode    = defined('PAYPACK_WEBHOOK_MODE') ? (string)PAYPACK_WEBHOOK_MODE : '';
if ($modeHeader !== '' && $cfgMode !== '' && strcasecmp($modeHeader, $cfgMode) !== 0) {
    pp_log('WEBHOOK', 'mode mismatch header=' . $modeHeader);
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Invalid mode.']);
    exit;
}

/* ── 2) Optional shared-secret check ── */
$cfgSecret = defined('PAYPACK_WEBHOOK_SECRET') ? (string)PAYPACK_WEBHOOK_SECRET : '';
if ($cfgSecret !== '') {
    $sentSecret = $_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? trim((string)($_GET['secret'] ?? ''));
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (stripos($authHeader, 'bearer ') === 0) {
        $sentSecret = trim(substr($authHeader, 7));
    }
    if (!is_string($sentSecret) || !hash_equals($cfgSecret, $sentSecret)) {
        pp_log('WEBHOOK', 'secret mismatch');
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Unauthorized.']);
        exit;
    }
}

/* ── 3) Identify the event and the transaction reference ── */
$eventId   = (string)(pp_str($payload, ['id'], ['event_id'], ['event', 'id'], ['data', 'id'], ['data', 'event_id']) ?? '');
$eventType = (string)(pp_str($payload, ['type'], ['event_type'], ['event', 'type'], ['data', 'type'], ['data', 'event_type']) ?? '');
$ref = pp_str($payload,
    ['ref'], ['reference'], ['transaction_ref'],
    ['transaction', 'ref'], ['transaction', 'reference'],
    ['data', 'ref'], ['data', 'reference'], ['data', 'transaction', 'ref']
);
if (!$ref) {
    pp_log('WEBHOOK', 'payload without reference');
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Missing reference.']);
    exit;
}
if ($eventId === '') {
    $eventId = 'evt-' . $ref . '-' . pp_map_status(pp_str($payload, ['status'], ['data', 'status'])) . '-' . substr($payloadHash, 0, 12);
}

/* ── 4) Duplicate prevention ── */
try {
    $chk = db()->prepare('SELECT id, processing_status FROM donation_webhook_events WHERE event_id = ? LIMIT 1');
    $chk->execute([$eventId]);
    $existing = $chk->fetch();
    if ($existing) {
        if ($existing['processing_status'] !== 'processed') {
            db()->prepare("UPDATE donation_webhook_events SET processing_status = 'duplicate', processed_at = NOW() WHERE id = ?")->execute([(int)$existing['id']]);
        }
        echo json_encode(['status' => 'duplicate']);
        exit;
    }
    $ins = db()->prepare(
        "INSERT INTO donation_webhook_events (event_id, event_type, paypack_reference, payload_hash, payload_json, processing_status, received_at) VALUES (?,?,?,?,?,?,NOW())"
    );
    $ins->execute([$eventId, $eventType ?: null, $ref, $payloadHash, $rawBody, 'received']);
} catch (Throwable $e) {
    pp_log('WEBHOOK', 'dedupe insert failed: ' . $e->getMessage());
    echo json_encode(['status' => 'duplicate']);
    exit;
}

/* ── 5) Find the donation this event belongs to ── */
try {
    $stmt = db()->prepare(
        "SELECT id, donation_reference, amount, currency, status, user_id, donor_name
         FROM donations WHERE paypack_reference = ? OR donation_reference = ? LIMIT 1"
    );
    $stmt->execute([$ref, $ref]);
    $donation = $stmt->fetch();
} catch (Throwable $e) {
    pp_log('WEBHOOK', 'donation lookup failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Server error.']);
    exit;
}
if (!$donation) {
    pp_log('WEBHOOK', 'unknown ref ' . $ref);
    try {
        db()->prepare("UPDATE donation_webhook_events SET processing_status = 'ignored', processed_at = NOW() WHERE event_id = ?")->execute([$eventId]);
    } catch (Throwable $e) {}
    echo json_encode(['status' => 'ignored']);
    exit;
}

/* ── 6) Verify the expected amount ── */
$evtAmount = pp_num($payload, 'amount', 'amounts')
    ?? (is_array($payload['data'] ?? null) ? pp_num($payload['data'], 'amount') : null)
    ?? (is_array($payload['transaction'] ?? null) ? pp_num($payload['transaction'], 'amount') : null);
if ($evtAmount !== null && abs($evtAmount - (float)$donation['amount']) > 0.99) {
    pp_log('WEBHOOK', 'amount mismatch ref ' . $ref);
    try {
        db()->prepare("UPDATE donation_webhook_events SET processing_status = 'failed', processed_at = NOW(), error_message = 'amount mismatch' WHERE event_id = ?")->execute([$eventId]);
    } catch (Throwable $e) {}
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Verification failed.']);
    exit;
}

/* ── 7) Map + apply the final status ── */
$newStatus = pp_map_status(pp_str($payload,
    ['status'], ['data', 'status'], ['transaction', 'status']
));
$fee = pp_num($payload, 'fee', 'charges')
    ?? (is_array($payload['data'] ?? null) ? pp_num($payload['data'], 'fee') : null)
    ?? (is_array($payload['transaction'] ?? null) ? pp_num($payload['transaction'], 'fee') : null);
$net = pp_num($payload, 'net_amount', 'net')
    ?? (is_array($payload['data'] ?? null) ? pp_num($payload['data'], 'net_amount') : null)
    ?? (is_array($payload['transaction'] ?? null) ? pp_num($payload['transaction'], 'net_amount') : null);

$wasTerminal = in_array($donation['status'], ['SUCCESSFUL', 'FAILED', 'CANCELLED', 'EXPIRED'], true);
if (!$wasTerminal && in_array($newStatus, ['SUCCESSFUL', 'FAILED', 'CANCELLED', 'EXPIRED'], true)) {
    $completedAt = $newStatus === 'SUCCESSFUL' ? ', completed_at = NOW()' : '';
    $setFee      = $fee !== null ? ', fee = ?' : '';
    $setNet      = $net !== null ? ', net_amount = ?' : '';
    $sql    = "UPDATE donations SET status = ?, updated_at = NOW()" . $completedAt . $setFee . $setNet . " WHERE id = ?";
    $params = [$newStatus];
    if ($fee !== null) $params[] = (string)$fee;
    if ($net !== null) $params[] = (string)$net;
    $params[] = (int)$donation['id'];
    try {
        db()->prepare($sql)->execute($params);
        if ((int)$donation['user_id'] > 0) {
            $notifyTitle = $newStatus === 'SUCCESSFUL' ? 'Donation Received' : 'Donation ' . ucfirst(strtolower($newStatus));
            $notifyMsg   = $newStatus === 'SUCCESSFUL'
                ? 'Thank you! Your donation of ' . number_format((float)$donation['amount']) . ' ' . ($donation['currency'] ?? 'RWF') . ' (ref ' . $donation['donation_reference'] . ') was received. Your support empowers young people through YEI programs.'
                : 'Your donation (ref ' . $donation['donation_reference'] . ') was marked ' . ucfirst(strtolower($newStatus)) . '. If you believe this is an error, please contact us.';
            try {
                createNotification((int)$donation['user_id'], 'donation', $notifyTitle, $notifyMsg, APP_URL . '/dashboard/donations.php');
            } catch (Throwable $e) {}
        }
    } catch (Throwable $e) {
        pp_log('WEBHOOK', 'status update failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Server error.']);
        exit;
    }
}

/* ── 8) Mark the event processed ── */
try {
    db()->prepare("UPDATE donation_webhook_events SET processing_status = 'processed', processed_at = NOW(), event_type = ? WHERE event_id = ?")->execute([$eventType ?: null, $eventId]);
} catch (Throwable $e) {
    pp_log('WEBHOOK', 'event finalize failed: ' . $e->getMessage());
}

echo json_encode(['status' => 'ok']);
exit;
