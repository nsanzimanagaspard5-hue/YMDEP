<?php
/**
 * api/ai/chat.php — Unified YEI AI Assistant Endpoint (Groq)
 * Serves both the public floating website widget and embedded/dashboard YEI AI.
 *
 * The Groq API key is used only server-side (config/ai.php + config/secrets.php).
 * Retrieved website/document context is treated as untrusted reference data.
 */
// Never expose PHP warnings, filesystem paths or stack traces to a client.
@ini_set('display_errors', '0');
@ini_set('display_startup_errors', '0');

require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'ok'              => false,
        'answer'          => 'Method not allowed.',
        'mode'            => 'error',
        'conversation_id' => 0,
        'sources'         => [],
    ]);
    exit;
}

// Accept both JSON payloads and standard form-urlencoded POST requests
$input = $_POST;
$rawBody = file_get_contents('php://input');
$contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > 20000 || (is_string($rawBody) && strlen($rawBody) > 20000)) {
    http_response_code(413);
    echo json_encode([
        'ok'              => false,
        'answer'          => 'Your request is too large. Please shorten your question and try again.',
        'mode'            => 'error',
        'conversation_id' => 0,
        'sources'         => [],
    ]);
    exit;
}
if (is_string($rawBody) && $rawBody !== '' && empty($input)) {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $input = $decoded;
    }
}

// CSRF is required for every POST. If the session token cannot be read, fail
// closed rather than silently accepting an unverified request.
$sessionToken = (string)($_SESSION['csrf_token'] ?? '');
$sentToken    = (string)($input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
if ($sessionToken === '' || $sentToken === '' || !hash_equals($sessionToken, $sentToken)) {
    http_response_code(403);
    echo json_encode([
        'ok'              => false,
        'answer'          => 'Security check failed. Please refresh the page and try again.',
        'mode'            => 'error',
        'conversation_id' => 0,
        'sources'         => [],
    ]);
    exit;
}

// Per-session rapid-fire cooldown (2 seconds)
$rateKey = 'yei_ai_cooldown_' . md5((string)($_SERVER['REMOTE_ADDR'] ?? ''));
$now     = time();
$cooldown = defined('AI_DEFAULT_COOLDOWN_SECONDS') ? (int)AI_DEFAULT_COOLDOWN_SECONDS : 2;
if ((($_SESSION[$rateKey] ?? 0) + $cooldown) > $now) {
    http_response_code(429);
    echo json_encode([
        'ok'              => false,
        'answer'          => 'Please wait a moment before sending another question.',
        'mode'            => 'rate',
        'conversation_id' => 0,
        'sources'         => [],
    ]);
    exit;
}
$_SESSION[$rateKey] = $now;

$question       = trim((string)($input['message'] ?? $input['question'] ?? ''));
$conversationId = (int)($input['conversation_id'] ?? 0);
$resetNew       = !empty($input['reset']);

$ctxType  = sanitize((string)($input['context_type'] ?? 'general'));
$ctxId    = sanitize((string)($input['context_id'] ?? ''));
$ctxLabel = sanitize((string)($input['context_label'] ?? ''));
if (!in_array($ctxType, ['general', 'pillar', 'course', 'resources', 'opportunities'], true)) {
    $ctxType = 'general';
}
$context = ['type' => $ctxType, 'id' => $ctxId, 'label' => $ctxLabel];

$user = isLoggedIn() ? currentUser() : null;

try {
    require_once __DIR__ . '/../../includes/ai/core.php';
} catch (Throwable $e) {
    error_log('YEI AI load error: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode([
        'ok'              => false,
        'answer'          => 'The YEI AI Assistant is temporarily unavailable. Please try again shortly.',
        'mode'            => 'unavailable',
        'conversation_id' => 0,
        'sources'         => [],
    ]);
    exit;
}

if (!defined('YMDEP_AI_ENABLED') || !YMDEP_AI_ENABLED) {
    http_response_code(503);
    echo json_encode([
        'ok'              => false,
        'answer'          => 'The YEI AI Assistant is currently disabled.',
        'mode'            => 'disabled',
        'conversation_id' => 0,
        'sources'         => [],
    ]);
    exit;
}

try {
    $result = ymdep_ai_compose_answer($question, $context, $user, $conversationId, $resetNew);
} catch (Throwable $e) {
    error_log('YEI AI compose error: ' . $e->getMessage());
    http_response_code(503);
    $result = [
        'ok'              => false,
        'answer'          => 'The YEI AI Assistant is temporarily unavailable right now. Please try again in a moment.',
        'mode'            => 'unavailable',
        'conversation_id' => $conversationId,
        'sources'         => [],
    ];
}

if (($result['mode'] ?? '') === 'rate' || ($result['mode'] ?? '') === 'quota_exhausted') {
    http_response_code(429);
} elseif (in_array(($result['mode'] ?? ''), ['disabled', 'unavailable'], true)) {
    http_response_code(503);
} elseif (($result['mode'] ?? '') === 'error' || ($result['mode'] ?? '') === 'empty') {
    http_response_code(400);
}

echo json_encode([
    'ok'              => (bool)($result['ok'] ?? false),
    'answer'          => (string)($result['answer'] ?? 'The YEI AI Assistant is temporarily unavailable.'),
    'mode'            => (string)($result['mode'] ?? 'unavailable'),
    'conversation_id' => (int)($result['conversation_id'] ?? 0),
    'sources'         => $result['sources'] ?? [],
    'web'             => false,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit;
