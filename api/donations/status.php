<?php
/**
 * api/donations/status.php — lightweight DB-driven status lookup (NO Paypack polling).
 * Used by the receipt page for occasional refreshes. Returns only sanitized fields —
 * never full phone numbers or any internal error details.
 */
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/paypack-service.php';
startSecureSession();

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit;
}

$ref = trim((string)($_GET['ref'] ?? ''));
if (!preg_match('/^[A-Za-z0-9\-]{8,}$/', $ref)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid donation reference.']);
    exit;
}

try {
    $stmt = db()->prepare(
        "SELECT donation_reference, amount, currency, provider, status, fee, net_amount,
                created_at, completed_at, donor_phone
         FROM donations WHERE donation_reference = ? LIMIT 1"
    );
    $stmt->execute([$ref]);
    $row = $stmt->fetch();
    if (!$row) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Donation not found.']);
        exit;
    }
    echo json_encode([
        'success'            => true,
        'donation_reference' => $row['donation_reference'],
        'amount'             => (float)$row['amount'],
        'currency'           => $row['currency'],
        'provider'           => $row['provider'],
        'status'             => $row['status'],
        'fee'                => $row['fee'] !== null ? (float)$row['fee'] : null,
        'net_amount'         => $row['net_amount'] !== null ? (float)$row['net_amount'] : null,
        'masked_phone'       => function_exists('pp_mask_phone') ? pp_mask_phone((string)$row['donor_phone']) : '',
        'created_at'         => $row['created_at'],
        'completed_at'       => $row['completed_at'],
    ]);
    exit;
} catch (Throwable $e) {
    error_log('YMDEP donation status error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not check the donation status. Please try again.']);
    exit;
}
