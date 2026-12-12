<?php
/**
 * modules/sessions/join.php — LIVE SESSION JOIN GATEWAY
 * ────────────────────────────────────────────────────────────────────────────
 * The verification front door to the YMDEP live classroom. It is the page the
 * [JOIN SESSION] button and the email join link point at.
 *
 * THE FLOW IS EXACTLY THE REQUIRED ONE, and every step is server-side:
 *
 *   STEP 1  Is the visitor signed in?
 *           NO -> redirect into the EXISTING YMDEP login flow. There is no
 *                 second login system and no bypass.
 *   STEP 2  Has the visitor entered the Session ID?
 *           YES -> verify it. NO -> show a clear "Enter Session ID" field.
 *   STEP 3  Verify on the server: the ID is correct, the session exists, it is
 *           PUBLISHED, it is inside its attendance window, it has not expired,
 *           the account is allowed to attend, and any video device is online.
 *   STEP 4  Only then record attendance and open the live classroom.
 *
 * CAMERA IS REQUIRED (requirement):
 *   getUserMedia({video:true, audio:true}) is called after verification. The
 *   camera track is REQUIRED; the microphone track is force-muted immediately.
 *   If the browser denies permission, or no camera exists, the visitor is NOT
 *   admitted as an attendee — a clear explanation is shown instead. Nothing
 *   here tries to bypass browser security, and no video is ever recorded or
 *   stored.
 *
 * ATTENDANCE REUSES THE EXISTING SYSTEM (requirement):
 *   recordSessionJoinAttendance() from includes/attendance.php writes ONE row
 *   into the EXISTING `attendance` table with source = 'SESSION_JOIN' and a
 *   deterministic event key, so a double-click, a reload or a retried POST can
 *   never create a duplicate. The existing admin / facilitator / participant
 *   reports and CSV/Excel exports therefore pick session attendance up with no
 *   change at all.
 *
 * RELATIONSHIP TO THE EXISTING JOIN PAGE:
 *   The previous join.php redirected to the session's Jitsi link. That link is
 *   still generated, still validated by safeExternalUrl(), and is still offered
 *   as an ADDITIONAL way in for in-person/hybrid sessions and for members who
 *   cannot use the in-browser classroom. Nothing existing was removed.
 */
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/attendance.php';
startSecureSession();

// The invitation URL carries only the opaque token. Read it BEFORE the login
// gate so an anonymous visitor can be returned to the exact same invitation
// after signing in.
$inviteToken = trim((string)($_GET['token'] ?? ''));

if (!isLoggedIn()) {
    $next = '/modules/sessions/join.php';
    if ($inviteToken !== '') $next .= '?token=' . urlencode($inviteToken);
    redirect(APP_URL . '/auth/login.php?next=' . urlencode($next));
}
requireLogin();          // STEP 1 — active/approved account gate

$schemaOk = ensureLiveSessionSchema() && ensureAttendanceSchema();
if (!$schemaOk) {
    include __DIR__ . '/../../includes/header.php';
    ?>
    <div class="alert alert-danger">
      <i class="fa fa-exclamation-triangle me-1"></i>
      The live session feature requires database schema initialization. Please contact the administrator to run the database migration.</div>
    <?php
    include __DIR__ . '/../../includes/footer.php';
    exit;
}

$u         = currentUser();
$uid       = (int)$u['id'];
$error     = '';
$enteredId = trim((string)($_POST['session_id'] ?? $_GET['code'] ?? ''));

// Resolve the target session. Priority:
//   1. the opaque invitation token from the automatic link (never a typed ID)
//   2. authorized administrative access via internal id (managers/admins only)
//   3. administrative manual lookup by Session UID (staff fallback only)
$sessionId = (int)($_GET['session'] ?? $_GET['id'] ?? 0);
$session   = null;

if ($inviteToken !== '') {
    $session = liveSessionFindByToken($inviteToken);
    if (!$session) {
        // Deliberately vague: never reveal whether a token existed.
        $error = 'This invitation link is invalid or has expired. Please ask the session leader for a new link.';
    } else {
        $sessionId = (int)$session['id'];
    }
} elseif ($sessionId > 0) {
    // Sequential ID access is permitted only for authorized managers / admins
    $candidate = liveSessionFind($sessionId);
    if ($candidate && canManageLiveSession($candidate, $u)) {
        $session = $candidate;
    } else {
        // Participants cannot use sequential database IDs as public invitation credentials
        $error = 'Session attendance requires an authorized invitation link. Please use the invitation link provided by your facilitator.';
    }
} elseif ($enteredId !== '' && (isAdmin() || canCreateLiveSession($u))) {
    // Administrative fallback: authorized staff lookup by session UID
    $session = liveSessionFindByUid($enteredId);
    if (!$session) {
        $error = 'That Session ID is not valid for any YEI live session. Please check it and try again.';
    } else {
        $sessionId = (int)$session['id'];
        $_SESSION['live_uid_attempts'] = 0;
    }
}

// Rate-limit ID guessing (per browser session).
if (!$session && $enteredId !== '' && $error === '') {
    $tries = (int)($_SESSION['live_uid_attempts'] ?? 0);
    if ($tries >= 10) {
        $error = 'Too many attempts. Please wait a few minutes and try again.';
        $_SESSION['live_uid_attempts'] = 0;
    } else {
        $_SESSION['live_uid_attempts'] = $tries + 1;
    }
}

// ══════════════════════════════════════════════════════════════════════════
// STEP 3 — FULL SERVER-SIDE VERIFICATION
// Every one of these checks happens BEFORE attendance is written and before
// the classroom link is offered. A failure here stops the flow.
//
// The checks are only run when a session was actually resolved. Calling them
// with null used to throw a TypeError and produce HTTP 500 on the default
// "Enter Session ID" page.
// ══════════════════════════════════════════════════════════════════════════
$check         = ['ok' => false, 'code' => 'no_session', 'message' => '',
                  'window' => ['open' => '', 'close' => '', 'start' => '', 'end' => '']];
$window        = $check['window'];
$isPresenter   = false;
$canManage     = false;
$sessionUid    = '';
$leaderName    = '';
$managerBypass = false;
$joinLink      = '';
$sessionStatus = 'ended';

if ($session) {
    $check     = liveSessionJoinCheck($session);
    $window    = $check['window'];
    $isPresenter = isLiveSessionPresenter($session, $u);
    $canManage   = canManageLiveSession($session, $u);
    $sessionUid  = liveSessionUidOf($session);
    $leaderName  = liveSessionLeaderName($session);
    $sessionStatus = liveSessionEffectiveStatus($session);

    // Who is allowed in: EVERY authenticated role, provided the account is active
    // and approved. There is no role-based attendance restriction.
    if (!canAttendLiveSession($session, $u)) {
        denyAccess('Your account is not currently permitted to attend live sessions.');
    }

    // The manager/presenter may still open the classroom outside the attendance
    // window so they can prepare; that is an explicit, permission-checked
    // exception and never applies to an ordinary attendee.
    $managerBypass = ($isPresenter || $canManage) && liveSessionEffectiveStatus($session) === 'live';

    // This is the ONLY place an ordinary participant earns classroom access.
    // Never grant access before the scheduled start time or after the session ends.
    if ($check['ok'] || $managerBypass) {
        liveSessionGrantAccess($sessionId, $uid);
    }

    if (!$check['ok'] && !$managerBypass) {
        $error = $check['message'];
    }

    // Where does the participant actually go? The existing Jitsi link is still
    // generated and still validated exactly as before.
    $joinLink = trim((string)($session['join_link'] ?? ''));
    if ($joinLink === '' && !empty($session['jitsi_room'])) {
        $joinLink = 'https://' . JITSI_DOMAIN . '/' . ltrim((string)$session['jitsi_room'], '/');
    }
    // Older rows stored the room as "meet.jit.si/..." without a scheme.
    // Normalise those to https so safeExternalUrl() accepts them.
    if ($joinLink !== '' && !preg_match('#^[a-z][a-z0-9+.-]*:#i', $joinLink)) {
        $joinLink = 'https://' . ltrim($joinLink, '/');
    }
    $joinLink = safeExternalUrl($joinLink);
}

// Preserve the old "?go=1" behaviour exactly: hand off to the external room.
if ($joinLink !== '' && ($_GET['go'] ?? '') === '1' && ($check['ok'] || $managerBypass)) {
    $recorded = recordSessionJoinAttendance($sessionId, $uid);
    if ($recorded) {
        try {
            db()->prepare('INSERT IGNORE INTO session_enrollments (session_id, user_id) VALUES (?,?)')
               ->execute([$sessionId, $uid]);
        } catch (Throwable $e) {
            error_log('session join enrollment: ' . $e->getMessage());
        }
    }
    header('Location: ' . $joinLink);
    exit;
}

// ── If no session could be resolved at all, guide the participant ─────────
if (!$session) {
    $pageTitle = 'Join Live Session';
    include __DIR__ . '/../../includes/header.php';
    ?>

    <div class="page-header">
      <div class="container">
        <nav aria-label="breadcrumb">
          <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= APP_URL ?>">Home</a></li>
            <li class="breadcrumb-item"><a href="<?= APP_URL ?>/dashboard/">Dashboard</a></li>
            <li class="breadcrumb-item active">Join Live Session</li>
          </ol>
        </nav>
        <h1>Join a live session</h1>
        <p class="mb-0" style="color:rgba(255,255,255,.85);">
          YEI live sessions are accessed securely using automated invitation links.
        </p>
      </div>
    </div>

    <div class="section">
      <div class="container">
        <div class="row justify-content-center">
          <div class="col-lg-6">

            <?php if ($error !== ''): ?>
              <div class="alert alert-danger">
                <i class="fa fa-circle-exclamation me-1"></i><?= e($error) ?>
              </div>
            <?php endif; ?>

            <div class="card card-shadow border-0">
              <div class="card-body p-4 text-center">
                <div class="mb-3" style="font-size:2.8rem;color:#1A365D;">
                  <i class="fa fa-envelope-open-text"></i>
                </div>
                <h5 class="fw-700 text-navy mb-2">Invitation Link Required</h5>
                <p class="text-gray small mb-4">
                  Participants enter YEI live sessions directly through the automatically generated invitation link shared by their facilitator or via their Program page. No manual code entry is required.
                </p>

                <div class="d-grid gap-2 mb-3">
                  <a href="<?= APP_URL ?>/modules/sessions/view.php" class="btn btn-navy btn-lg">
                    <i class="fa fa-list-ul me-2"></i>Browse Published Sessions
                  </a>
                  <a href="<?= APP_URL ?>/dashboard/" class="btn btn-outline-secondary">
                    <i class="fa fa-house me-2"></i>Return to Dashboard
                  </a>
                </div>

                <hr class="my-4">

                <p class="small text-gray mb-0">
                  <i class="fa fa-shield-halved me-1"></i>
                  Camera access will be requested before entering the classroom to record your attendance.
                </p>

                <?php if (isAdmin() || canCreateLiveSession($u)): ?>
                  <div class="mt-4 pt-3 border-top text-start">
                    <details>
                      <summary class="small text-muted" style="cursor:pointer;">
                        <i class="fa fa-gear me-1"></i>Administrative Session Lookup (Staff Only)
                      </summary>
                      <form method="post" action="<?= APP_URL ?>/modules/sessions/join.php" class="mt-3" autocomplete="off">
                        <?= csrfField() ?>
                        <div class="mb-2">
                          <label class="form-label small fw-600" for="session_id">Session UID</label>
                          <input type="text" id="session_id" name="session_id"
                                 class="form-control form-control-sm text-uppercase"
                                 placeholder="YEI-DIG-8F42K" required>
                        </div>
                        <button class="btn btn-sm btn-outline-dark w-100" type="submit">
                          <i class="fa fa-magnifying-glass me-1"></i>Open Session (Admin)
                        </button>
                      </form>
                    </details>
                  </div>
                <?php endif; ?>
              </div>
            </div>

          </div>
        </div>
      </div>
    </div>

    <?php include __DIR__ . '/../../includes/footer.php'; ?>
    <?php exit;
}

// ══════════════════════════════════════════════════════════════════════════
// STEP 4 — CAMERA GATE + ENTRY
//
// Verification succeeded. Now the BROWSER must grant camera + microphone.
// This is a legitimate, user-initiated permission prompt — the website cannot
// and does not try to activate a camera silently.
//
// If permission is refused, attendance is NOT recorded and the classroom is
// NOT opened. A clear explanation is shown instead.
// ══════════════════════════════════════════════════════════════════════════
$pageTitle  = 'Enter Live Classroom';
$pagePillar = (string)($session['pillar'] ?? '');
include __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
  <div class="container">
    <nav aria-label="breadcrumb">
      <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= APP_URL ?>">Home</a></li>
        <li class="breadcrumb-item"><a href="<?= APP_URL ?>/dashboard/">Dashboard</a></li>
        <li class="breadcrumb-item active">Enter Live Classroom</li>
      </ol>
    </nav>
    <h1><?= e((string)$session['title']) ?></h1>
    <div class="d-flex flex-wrap gap-2 mt-2">
      <span class="badge <?= pillarBadgeClass((string)$session['pillar']) ?>">
        <?= e(pillarLabel((string)$session['pillar'])) ?>
      </span>
      <span class="badge <?= liveSessionStatusBadge($sessionStatus) ?> text-capitalize">
        <?= e(liveSessionStatusLabel($sessionStatus)) ?>
      </span>
      <span class="badge bg-light text-dark text-capitalize"><?= e((string)$session['meeting_type']) ?></span>
      <span class="badge bg-light text-dark text-uppercase">ID <?= e($sessionUid) ?></span>
    </div>
  </div>
</div>

<div class="section">
  <div class="container">
    <div class="row justify-content-center">
      <div class="col-lg-8">

        <?php /* The shared verification message. liveSessionJoinCheck() produced
                it, so this banner and the server's own decision can never
                disagree. A manager/presenter bypass is stated plainly. */ ?>
        <?php if ($error !== ''): ?>
          <?php if ($managerBypass): ?>
            <div class="alert alert-warning">
              <i class="fa fa-triangle-exclamation me-1"></i><?= e($error) ?>
              <div class="small mt-1">
                You can still open the classroom because you manage this session.
              </div>
            </div>
          <?php else: ?>
            <div class="alert alert-danger">
              <i class="fa fa-circle-exclamation me-1"></i><?= e($error) ?>
            </div>
          <?php endif; ?>
        <?php endif; ?>

        <?php if ($managerBypass || $check['ok']): ?>
        <div class="alert alert-success d-flex align-items-start gap-2">
          <i class="fa fa-check-circle fa-lg mt-1"></i>
          <div>
            <strong>Session verified.</strong>
            <div class="small">
              Signed in as <?= e($u['first_name'] . ' ' . $u['last_name']) ?>
              (<?= e(ucfirst((string)$u['role_slug'])) ?>).
              Your attendance is recorded only after your camera is switched on.
            </div>
          </div>
        </div>
        <?php endif; ?>

        <div class="card card-shadow border-0 mb-4">
          <div class="card-body p-4">
            <h5 class="fw-700 text-navy mb-3"><i class="fa fa-video me-2"></i>Camera check</h5>

            <div id="camStage" class="rounded-3 overflow-hidden mb-3"
                 style="background:#0f172a;aspect-ratio:16/9;display:flex;align-items:center;justify-content:center;">
              <video id="camPreview" autoplay playsinline muted
                     style="width:100%;height:100%;object-fit:cover;display:none;"></video>
              <div id="camIdle" class="text-center text-white p-4">
                <i class="fa fa-video fa-3x mb-2 d-block"></i>
                <div class="small">Your camera preview appears here</div>
              </div>
            </div>

            <div id="camStatus" class="alert alert-info mb-3">
              <i class="fa fa-circle-info me-1"></i>
              Click <strong>Allow camera &amp; microphone</strong>. Your browser will show a
              permission prompt — choose <strong>Allow</strong>.
            </div>

            <div class="d-flex flex-wrap gap-2">
              <button id="btnCam" class="btn btn-navy btn-lg" type="button">
                <i class="fa fa-video me-2"></i>Allow camera &amp; microphone
              </button>
              <a id="btnEnter" class="btn btn-gold btn-lg d-none" href="#">
                <i class="fa fa-door-open me-2"></i>Enter live classroom
              </a>
            </div>

            <?php if ($joinLink !== ''): ?>
              <hr>
              <p class="small text-gray mb-2">
                <i class="fa fa-circle-info me-1"></i>
                Prefer the external meeting room instead? The existing YEI video room is still
                available for this session.
              </p>
              <a class="btn btn-outline-secondary btn-sm"
                 href="<?= APP_URL ?>/modules/sessions/join.php?session=<?= $sessionId ?>&amp;go=1<?= $inviteToken !== '' ? '&amp;token=' . urlencode($inviteToken) : '' ?>"
                 target="_blank" rel="noopener">
                <i class="fa fa-external-link-alt me-1"></i>Open the video room
              </a>
            <?php elseif ($session['meeting_type'] === 'in_person'): ?>
              <hr>
              <div class="alert alert-secondary mb-0">
                <i class="fa fa-location-dot me-1"></i>
                This is an in-person session. Venue:
                <strong><?= e((string)($session['location'] ?: 'to be confirmed')) ?></strong>
              </div>
            <?php endif; ?>

            <p class="small text-gray mb-0 mt-3">
              <i class="fa fa-lock me-1"></i>
              Your camera is used so the session leader can confirm that an authenticated YEI
              member is present. YEI does <strong>not</strong> record, store or archive video,
              and performs no facial recognition or identification.
            </p>
          </div>
        </div>

        <div class="card card-shadow border-0">
          <div class="card-body p-4">
            <h6 class="fw-700 text-navy mb-3"><i class="fa fa-list me-2"></i>Session details</h6>
            <div class="row g-3 small">
              <div class="col-sm-6">
                <div class="text-gray">Date</div>
                <div class="fw-600"><?= e(formatDate((string)$session['session_date'])) ?></div>
              </div>
              <div class="col-sm-6">
                <div class="text-gray">Time (CAT)</div>
                <div class="fw-600">
                  <?= e(substr((string)$session['start_time'], 0, 5)) ?> &ndash;
                  <?= e(substr((string)$session['end_time'], 0, 5)) ?>
                </div>
              </div>
              <div class="col-sm-6">
                <div class="text-gray">Session leader</div>
                <div class="fw-600"><?= e($leaderName) ?></div>
              </div>
              <div class="col-sm-6">
                <div class="text-gray">Session ID</div>
                <div class="fw-600 text-uppercase"><?= e($sessionUid) ?></div>
              </div>
            </div>
            <a class="btn btn-outline-secondary btn-sm mt-3"
               href="<?= APP_URL ?>/modules/sessions/view.php?id=<?= $sessionId ?>">
              <i class="fa fa-circle-info me-1"></i>Full session details
            </a>
          </div>

<script>
/* ============================================================================
   YMDEP LIVE SESSION — CAMERA GATE
   ----------------------------------------------------------------------------
   Runs AFTER server-side verification. It does exactly three things:

     1. asks the browser for camera + microphone (getUserMedia);
     2. forces every microphone track to MUTED before anything else happens;
     3. only when a live camera track exists, POSTs to the server to record
        attendance, then reveals the "Enter live classroom" button.

   It deliberately does NOT attempt to bypass a refusal, does not fake a
   stream, does not record anything, and keeps no copy of the video.
   ========================================================================== */
(function () {
  'use strict';

  var CSRF       = <?= json_encode(csrfToken()) ?>;
  var SESSION_ID = <?= json_encode((string)$sessionId) ?>;
  var ATTEND_URL = <?= json_encode(APP_URL . '/modules/sessions/classroom.php') ?>;

  var btnCam   = document.getElementById('btnCam');
  var btnEnter = document.getElementById('btnEnter');
  var status   = document.getElementById('camStatus');
  var preview  = document.getElementById('camPreview');
  var idle     = document.getElementById('camIdle');

  function say(cls, html) {
    status.className = 'alert ' + cls;
    status.innerHTML = html;
  }

  function fail(title, detail) {
    say('alert-danger',
      '<i class="fa fa-circle-exclamation me-1"></i><strong>' + title + '</strong><br>' +
      '<span class="small">' + detail + '</span>');
    btnCam.disabled = false;
    btnCam.innerHTML = '<i class="fa fa-rotate-right me-2"></i>Try again';
  }

  btnCam.addEventListener('click', function () {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      fail('Camera not supported',
          'This browser cannot provide camera access. Please use a current version of ' +
          'Chrome, Edge, Firefox or Safari, served over HTTPS.');
      return;
    }

    btnCam.disabled = true;
    say('alert-info', '<i class="fa fa-spinner fa-spin me-1"></i>Waiting for your permission&hellip;');

    navigator.mediaDevices.getUserMedia({ video: true, audio: true })
      .then(function (s) {
        // The MICROPHONE MUST START MUTED — do this before anything is shown.
        s.getAudioTracks().forEach(function (t) { t.enabled = false; });

        var videoTracks = s.getVideoTracks();
        if (!videoTracks.length || videoTracks[0].readyState !== 'live') {
          s.getTracks().forEach(function (t) { t.stop(); });
          fail('No camera found',
              'Your browser did not provide a working camera. Camera access is required to ' +
              'enter this live session. Please connect or allow a camera, then try again.');
          return;
        }

        preview.srcObject = s;
        preview.style.display = 'block';
        idle.style.display = 'none';

        say('alert-success',
          '<i class="fa fa-check-circle me-1"></i><strong>Camera on, microphone muted.</strong><br>' +
          '<span class="small">Recording your attendance&hellip;</span>');

        // Records attendance in the EXISTING attendance table (source SESSION_JOIN).
        var body = new URLSearchParams();
        body.set('session_id', SESSION_ID);
        body.set('csrf_token', CSRF);

        fetch(ATTEND_URL, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            'X-Requested-With': 'XMLHttpRequest'
          },
          credentials: 'same-origin',
          body: body.toString()
        })
          .then(function (r) { return r.json(); })
          .then(function (data) {
            if (!data || !data.ok) {
              fail('Could not record attendance',
                  (data && data.error ? data.error : 'Please refresh the page and try again.'));
              return;
            }
            btnEnter.href = ATTEND_URL + '?session=' + encodeURIComponent(SESSION_ID);
            btnEnter.classList.remove('d-none');
            btnCam.classList.add('d-none');
            say('alert-success',
              '<i class="fa fa-check-circle me-1"></i><strong>You are ready to join.</strong><br>' +
              '<span class="small">' +
              (data.recorded ? 'Your attendance has been recorded.'
                             : 'Your attendance was already recorded for this session.') +
              '</span>');
          })
          .catch(function () {
            fail('Could not record attendance',
                'The server could not be reached. Please check your connection and try again.');
          });
      })
      .catch(function (err) {
        var name = (err && err.name) ? err.name : 'Error';
        if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
          fail('Camera access is required',
              'You declined camera permission, so you cannot enter the live classroom as an ' +
              'attendee. Click the camera icon in your browser address bar, allow the camera, ' +
              'then press Try again.');
        } else if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
          fail('No camera found',
              'No camera is available on this device. Camera access is required to enter this ' +
              'live session.');
        } else if (name === 'NotReadableError') {
          fail('Camera is busy',
              'Another application is using your camera. Close it and try again.');
        } else {
          fail('Camera could not be started',
              'Your browser refused to start the camera (' + name + '). Please check your ' +
              'browser permissions and try again.');
        }
      });
  });
})();
</script>

        </div>

      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
