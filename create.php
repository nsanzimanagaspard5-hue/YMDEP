<?php
/**
 * api/donations/create.php - YMDEP Donation creation endpoint.
 */
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/paypack-service.php';
startSecureSession();

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit;
}

/* -- Parse body: support both JSON and URL-encoded (donation.js sends URL-encoded) -- */
$rawBody = (string)file_get_contents('php://input');
$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    // URL-encoded body (standard form / fetch with URLSearchParams)
    $payload = $_POST;
    if (empty($payload) && $rawBody !== '') {
        parse_str($rawBody, $payload);
    }
}

/* -- CSRF: accept from header OR body -- */
$csrfSent    = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $payload['csrf_token'] ?? '');
$csrfSession = (string)($_SESSION['csrf_token'] ?? '');
// Initialize CSRF token if not yet set (first request in session)
if ($csrfSession === '') {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Security check failed. Please refresh the page and try again.']);
    exit;
}
if ($csrfSent === '' || !hash_equals($csrfSession, $csrfSent)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Security check failed. Please refresh the page and try again.']);
    exit;
}

/* -- Rate limiting: max 5 attempts / 10 min per session -- */
$rlKey    = 'donation_attempts';
$attempts = $_SESSION[$rlKey] ?? [];
$now      = time();
$attempts = array_values(array_filter($attempts, fn($t) => $now - $t < 600));
if (count($attempts) >= 5) {
    http_response_code(429);
    echo json_encode(['success' => false, 'error' => 'Too many donation attempts. Please wait a few minutes and try again.']);
    exit;
}
if (isLoggedIn()) {
    $uid = (int)$_SESSION['user_id'];
    try {
        $stmt = db()->prepare("SELECT COUNT(*) FROM donations WHERE user_id = ? AND created_at > (NOW() - INTERVAL 10 MINUTE)");
        $stmt->execute([$uid]);
        if ((int)$stmt->fetchColumn() >= 3) {
            http_response_code(429);
            echo json_encode(['success' => false, 'error' => 'Too many donation attempts. Please wait a few minutes and try again.']);
            exit;
        }
    } catch (Throwable $e) { /* best-effort */ }
}
$attempts[] = $now;
$_SESSION[$rlKey] = $attempts;

/* -- Validate input -- */
$errors = [];

$donorName = trim(sanitize((string)($payload['donor_name'] ?? '')));
if (mb_strlen($donorName) < 2 || mb_strlen($donorName) > 120) {
    $errors[] = 'Please enter your full name (between 2 and 120 characters).';
}

$donorPhoneRaw = trim((string)($payload['donor_phone'] ?? ''));
$donorPhone    = pp_normalize_phone($donorPhoneRaw);
if (!$donorPhone) {
    $errors[] = 'Please enter a valid Rwandan mobile money number (e.g. 078xxxxxxx).';
}

$amountRaw = str_replace([',', ' ', 'RWF', 'rwf'], '', trim((string)($payload['amount'] ?? '')));
if (!is_numeric($amountRaw)) {
    $errors[] = 'Please enter a valid donation amount.';
} else {
    $amount = round((float)$amountRaw, 2);
    $minAmt = (float)(defined('PAYPACK_MIN_AMOUNT') ? PAYPACK_MIN_AMOUNT : 100);
    $maxAmt = (float)(defined('PAYPACK_MAX_AMOUNT') ? PAYPACK_MAX_AMOUNT : 1000000);
    if ($amount < $minAmt) $errors[] = 'The minimum donation is ' . number_format($minAmt) . ' RWF.';
    if ($amount > $maxAmt) $errors[] = 'That amount exceeds the maximum accepted (1,000,000 RWF).';
}

$country       = mb_substr(sanitize((string)($payload['country']       ?? '')), 0, 80);
$province_city = mb_substr(sanitize((string)($payload['province_city'] ?? '')), 0, 120);
$district      = mb_substr(sanitize((string)($payload['district']      ?? '')), 0, 120);
$message       = mb_substr(sanitize((string)($payload['message']       ?? '')), 0, 500);

if ($errors) {
    http_response_code(422);
    echo json_encode(['success' => false, 'errors' => $errors]);
    exit;
}

/* -- Insert PENDING donation row before calling Paypack -- */
try {
    $ref     = 'YMDEP-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
    $idemKey = bin2hex(random_bytes(24));
    $userId  = isLoggedIn() ? (int)$_SESSION['user_id'] : null;
    $stmt    = db()->prepare(
        "INSERT INTO donations (donation_reference, user_id, donor_name, donor_phone, amount, currency, provider, idempotency_key, status, country, province_city, district, message)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)"
    );
    $stmt->execute([
        $ref, $userId, $donorName, $donorPhone, $amount,
        defined('PAYPACK_CURRENCY') ? PAYPACK_CURRENCY : 'RWF',
        defined('PAYPACK_PROVIDER') ? PAYPACK_PROVIDER : 'PAYPACK_MTN',
        $idemKey, 'PENDING',
        $country ?: null, $province_city ?: null, $district ?: null, $message ?: null,
    ]);
} catch (Throwable $e) {
    error_log('YMDEP donation insert error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'We could not start your donation. Please try again.']);
    exit;
}

/* -- Initiate Paypack Cash-In -- */
$result = pp_cashin($ref, $amount, $donorPhone, $idemKey);

    if ($result['ok'] && $result['ref']) {
    try {
        db()->prepare(
            "UPDATE donations SET paypack_reference = ?, status = 'PENDING', fee = COALESCE(?, fee), net_amount = COALESCE(?, net_amount), updated_at = NOW() WHERE donation_reference = ?"
        )->execute([
            $result['ref'],
            $result['fee'] !== null ? (string)$result['fee'] : null,
            $result['net'] !== null ? (string)$result['net'] : null,
            $ref,
        ]);
    } catch (Throwable $e) { /* row stays PENDING */ }

    http_response_code(201);
    echo json_encode([
        'success'            => true,
        'donation_reference' => $ref,
        'paypack_reference'  => $result['ref'],
        'status'             => 'PENDING',
        'message'            => 'Your payment request is being processed. Please complete the authorization on your phone if prompted.',
        'receipt_url'        => APP_URL . '/donations/receipt.php?ref=' . rawurlencode($ref),
    ]);
    exit;
}

/* -- Paypack rejected (4xx) -> mark FAILED; network error -> keep PENDING -- */
if ($result['http'] >= 400 && $result['http'] < 500) {
    try {
        db()->prepare("UPDATE donations SET status = 'FAILED', updated_at = NOW() WHERE donation_reference = ?")->execute([$ref]);
    } catch (Throwable $e) {}
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'We could not complete your donation. Please try again.', 'code' => $result['http'], 'donation_reference' => $ref]);
    exit;
}

try {
    db()->prepare("UPDATE donations SET status = 'PENDING', updated_at = NOW() WHERE donation_reference = ?")->execute([$ref]);
} catch (Throwable $e) {}
http_response_code(502);
echo json_encode([
    'success'            => false,
    'error'              => 'We could not complete your donation right now. Please try again.',
    'pending'            => true,
    'donation_reference' => $ref,
    'receipt_url'        => APP_URL . '/donations/receipt.php?ref=' . rawurlencode($ref),
]);
exit;
