<?php
/**
 * api/session-material.php — AUTHORISED TEACHING-MATERIAL STREAM
 * ────────────────────────────────────────────────────────────────────────────
 * The ONLY way a live-session teaching file can be read. There is no public
 * directory, no guessable URL and no download endpoint: a request must present
 * a valid YMDEP session cookie for a member who is allowed in this session,
 * while the session is inside its attendance window.
 *
 * WHAT IT ENFORCES, ON EVERY SINGLE REQUEST
 *   1. requireLogin()                 — authenticated, active, approved
 *   2. canAttendLiveSession()         — the session is published and permitted
 *   3. liveSessionJoinCheck()         — inside the attendance window, not ended
 *   4. the file really belongs to that session (single joined query)
 *   5. path traversal guard + realpath containment inside uploads/
 *
 * HOW IT IS SERVED
 *   Content-Disposition: INLINE — the browser renders it in the classroom.
 *   There is deliberately NO attachment/download path for teaching material,
 *   and X-Content-Type-Options: nosniff stops a browser from re-interpreting
 *   the bytes as something executable.
 *
 * NOTE ON FORMATS: PDF is rendered natively in the browser. Office formats
 * (PPTX/DOCX/XLSX) are streamed but are not converted — a browser cannot
 * display them, and adding a conversion service is explicitly out of scope for
 * this change. See the deployment report.
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
requireLogin();

ensureLiveSessionSchema();

$resourceId = (int)($_GET['id'] ?? 0);
if ($resourceId <= 0) {
    http_response_code(400);
    echo 'Invalid request.';
    exit;
}

$viewer = currentUser();

if (liveSessionMaterialStream($resourceId, $viewer)) {
    exit;   // liveSessionMaterialStream() streamed the bytes
}

http_response_code(403);
header('Content-Type: text/plain; charset=UTF-8');
echo 'You are not authorised to open this session material.';
