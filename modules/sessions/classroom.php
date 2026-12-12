<?php
/**
 * modules/sessions/classroom.php — YEI DEDICATED LIVE CLASSROOM
 * ────────────────────────────────────────────────────────────────────────────
 * Dedicated responsive virtual classroom layout using the YEI design system.
 * Deliberately excludes the public navbar, donation widgets, public promotional
 * banners, floating public AI chat widget, and public site footer.
 */
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/attendance.php';
startSecureSession();
requireLogin();

ensureLiveSessionSchema();
ensureAttendanceSchema();

$u   = currentUser();
$uid = (int)$u['id'];

// ── POST: record attendance after the camera check ──────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    $fail = static function (int $code, string $msg): void {
        http_response_code($code);
        echo json_encode(['ok' => false, 'error' => $msg]);
        exit;
    };

    $postedCsrf  = (string)($_POST['csrf_token'] ?? '');
    $sessionCsrf = (string)($_SESSION['csrf_token'] ?? '');
    if ($postedCsrf === '' || $sessionCsrf === '' || !hash_equals($sessionCsrf, $postedCsrf)) {
        $fail(403, 'Security check failed. Please refresh the page.');
    }

    $sid  = (int)($_POST['session_id'] ?? 0);
    $sess = $sid > 0 ? liveSessionFind($sid) : null;
    if (!$sess) $fail(404, 'Session not found.');
    if (!canAttendLiveSession($sess, $u)) $fail(403, 'You are not permitted to attend this session.');

    $check     = liveSessionJoinCheck($sess);
    $presenter = isLiveSessionPresenter($sess, $u);
    $manager   = canManageLiveSession($sess, $u);
    $bypass    = ($presenter || $manager) && liveSessionEffectiveStatus($sess) === 'live';

    if (!liveSessionHasAccess($sid, $uid) && !$presenter && !$manager) {
        $fail(403, 'Please open the invitation link provided by your session leader.');
    }
    if (!$check['ok'] && !$bypass) $fail(403, $check['message']);

    $recorded = recordSessionJoinAttendance($sid, $uid);
    if ($recorded) {
        try {
            db()->prepare('INSERT IGNORE INTO session_enrollments (session_id, user_id) VALUES (?,?)')
               ->execute([$sid, $uid]);
        } catch (Throwable $e) {
            error_log('classroom attendance enrollment: ' . $e->getMessage());
        }
        logActivity('session_joined',
            'Joined live session: ' . $sess['title'] . ' (' . liveSessionUidOf($sess) . ')', $uid);
    }

    echo json_encode(['ok' => true, 'recorded' => (bool)$recorded]);
    exit;
}

// ── GET: render the dedicated classroom ─────────────────────────────────────
$sid  = (int)($_GET['session'] ?? $_GET['id'] ?? 0);
$sess = $sid > 0 ? liveSessionFind($sid) : null;

if (!$sess) {
    flash('error', 'That live session could not be found.');
    redirect(APP_URL . '/dashboard/');
}
if (!canAttendLiveSession($sess, $u)) {
    denyAccess('You are not permitted to attend this live session.');
}

$check       = liveSessionJoinCheck($sess);
$isPresenter = isLiveSessionPresenter($sess, $u);
$canManage   = canManageLiveSession($sess, $u);
$isAdm       = isAdmin($u);
$canPresent  = $isPresenter || $isAdm;
$liveStatus  = liveSessionEffectiveStatus($sess);

$managerBypass = ($isPresenter || $canManage) && liveSessionEffectiveStatus($sess) === 'live';

if (!liveSessionHasAccess($sid, $uid) && !$isPresenter && !$canManage) {
    flash('error', 'Please open the invitation link provided by your session leader.');
    redirect(APP_URL . '/modules/sessions/join.php');
}

if (!$check['ok'] && !$managerBypass) {
    flash('error', $check['message']);
    redirect(APP_URL . '/modules/sessions/view.php?id=' . $sid);
}

$recorded = recordSessionJoinAttendance($sid, $uid);

$sessionUid   = liveSessionUidOf($sess);
$leaderName   = liveSessionLeaderName($sess);
$leaderRole   = ucwords(str_replace('_', ' ', (string)($sess['creator_role'] ?? $sess['creator_role_slug'] ?? 'facilitator')));
$deptDisplay  = trim((string)($sess['department_name'] ?? '')) ?: pillarLabel((string)$sess['pillar']);
$materials    = liveSessionMaterials($sid);
$logoSrc      = function_exists('getYeiLogoUrl') ? getYeiLogoUrl() : APP_URL . '/uploads/logo/yei-logo.jpg';
$leaveUrl     = APP_URL . '/modules/sessions/view.php?id=' . $sid;

$boot = [
    'sessionId'   => $sid,
    'sessionUid'  => $sessionUid,
    'title'       => (string)$sess['title'],
    'pillar'      => (string)$sess['pillar'],
    'leader'      => $leaderName,
    'status'      => $liveStatus,
    'isPresenter' => $canPresent,
    'canEnd'      => $isPresenter || $isAdm,
    'canManage'   => $canManage,
    'userId'      => $uid,
    'api'         => APP_URL . '/api/live_session.php',
    'materialApi' => APP_URL . '/api/session-material.php',
    'base'        => APP_URL,
    'leaveUrl'    => $leaveUrl,
    'csrf'        => csrfToken(),
];

$roster = [];
try {
    $stmt = db()->prepare(
        'SELECT a.user_id, a.status, a.join_time, u.first_name, u.last_name, u.avatar,
                r.slug AS role_slug
           FROM attendance a
           JOIN users u      ON u.id = a.user_id
           LEFT JOIN roles r ON r.id = u.role_id
          WHERE a.session_id = ?
          ORDER BY a.join_time ASC
          LIMIT 80'
    );
    $stmt->execute([$sid]);
    $roster = $stmt->fetchAll();
} catch (Throwable $e) {
    $roster = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title><?= e((string)$sess['title']) ?> | YEI Live Classroom</title>
<link rel="icon" type="image/jpeg" href="<?= e($logoSrc) ?>?v=yei2">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@500;600;700&family=Open+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
<link href="<?= assetUrl('assets/css/main.css') ?>" rel="stylesheet">
<style>
  html, body {
    margin: 0;
    padding: 0;
    background: #0b1324;
    color: #f8fafc;
    font-family: 'Open Sans', system-ui, -apple-system, sans-serif;
    overflow-x: hidden;
  }
  .yei-classroom-app {
    display: flex;
    flex-direction: column;
    min-height: 100dvh;
    width: 100%;
    max-width: 100vw;
    overflow-x: hidden;
  }
  .yei-cr-header {
    background: linear-gradient(135deg, #10203d 0%, #1F3864 100%);
    border-bottom: 1px solid rgba(255,255,255,.12);
    padding: .5rem 1rem;
    flex-shrink: 0;
  }
  .yei-cr-brand-logo {
    height: 36px;
    width: auto;
    max-width: 88px;
    object-fit: contain;
    background: #fff;
    border-radius: 7px;
    padding: 2px 4px;
  }
  .yei-cr-meta-pill {
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    background: rgba(255,255,255,.1);
    color: #e2e8f0;
    border: 1px solid rgba(255,255,255,.14);
    border-radius: 999px;
    padding: .2rem .6rem;
    font-size: .74rem;
    line-height: 1.25;
    white-space: nowrap;
  }
  .yei-cr-conn-pill {
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    border-radius: 999px;
    padding: .2rem .65rem;
    font-size: .74rem;
    font-weight: 600;
    background: rgba(245, 158, 11, .18);
    color: #fcd34d;
    border: 1px solid rgba(245, 158, 11, .35);
  }
  .yei-cr-conn-pill.is-connected {
    background: rgba(34, 197, 94, .18);
    color: #86efac;
    border-color: rgba(34, 197, 94, .35);
  }
  .yei-cr-conn-pill.is-reconnecting {
    background: rgba(239, 68, 68, .22);
    color: #fca5a5;
    border-color: rgba(239, 68, 68, .4);
  }
  .yei-cr-workspace {
    display: flex;
    flex: 1 1 auto;
    min-height: 0;
    gap: .75rem;
    padding: .75rem 1rem;
  }
  .yei-cr-main {
    flex: 1 1 auto;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: .65rem;
  }
  .yei-cr-stage-card {
    position: relative;
    flex: 1 1 auto;
    min-height: 280px;
    background: #060b16;
    border: 1px solid rgba(255,255,255,.1);
    border-radius: 14px;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: center;
  }
  #screenVideo {
    width: 100%;
    height: 100%;
    max-height: 68dvh;
    object-fit: contain;
    display: none;
    background: #000;
  }
  .yei-cr-self-pip {
    position: absolute;
    right: 12px;
    bottom: 12px;
    width: 148px;
    height: 98px;
    border-radius: 10px;
    overflow: hidden;
    border: 2px solid rgba(255,255,255,.28);
    background: #111c33;
    box-shadow: 0 8px 20px rgba(0,0,0,.45);
    z-index: 5;
  }
  .yei-cr-self-pip video {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }
  .yei-cr-self-label {
    position: absolute;
    left: 6px;
    bottom: 4px;
    background: rgba(15, 23, 42, .75);
    color: #fff;
    font-size: .68rem;
    padding: 1px 6px;
    border-radius: 4px;
  }
  .yei-cr-peer-strip {
    display: flex;
    flex-wrap: nowrap;
    overflow-x: auto;
    gap: .55rem;
    padding-bottom: .15rem;
  }
  .yei-cr-peer-tile {
    flex: 0 0 auto;
    width: 132px;
    background: #111c33;
    border: 1px solid rgba(255,255,255,.14);
    border-radius: 10px;
    overflow: hidden;
    text-align: center;
  }
  .yei-cr-peer-tile video {
    width: 100%;
    height: 82px;
    object-fit: cover;
    display: block;
    background: #091122;
  }
  .yei-cr-peer-name {
    font-size: .72rem;
    color: #e2e8f0;
    padding: 3px 6px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .yei-cr-toolbar {
    background: #13223e;
    border: 1px solid rgba(255,255,255,.12);
    border-radius: 12px;
    padding: .55rem .75rem;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: .5rem;
    flex-shrink: 0;
  }
  .yei-cr-sidebar {
    width: clamp(310px, 28vw, 395px);
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
    gap: .75rem;
    min-height: 0;
  }
  .yei-cr-panel {
    background: #ffffff;
    color: #1e293b;
    border-radius: 12px;
    border: 1px solid #cbd5e1;
    display: flex;
    flex-direction: column;
    min-height: 0;
    overflow: hidden;
  }
  .yei-cr-panel-roster { flex: 0 1 42%; max-height: 44dvh; }
  .yei-cr-panel-chat   { flex: 1 1 58%; }
  .yei-cr-panel-head {
    padding: .6rem .85rem;
    border-bottom: 1px solid #e2e8f0;
    background: #f8fafc;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: .5rem;
  }
  .yei-cr-panel-body {
    flex: 1 1 auto;
    overflow-y: auto;
    padding: .6rem .75rem;
  }
  .yei-cr-mobile-tabs { display: none; }

  @media (min-width: 992px) {
    .yei-classroom-app { height: 100dvh; overflow: hidden; }
    .yei-cr-workspace { overflow: hidden; }
  }
  @media (max-width: 991.98px) {
    .yei-cr-workspace { flex-direction: column; padding: .5rem .65rem; }
    .yei-cr-stage-card { min-height: 215px; max-height: 45dvh; }
    .yei-cr-self-pip { width: 104px; height: 70px; right: 8px; bottom: 8px; }
    .yei-cr-sidebar { width: 100%; }
    .yei-cr-mobile-tabs { display: flex; gap: .4rem; margin-bottom: .35rem; }
    .yei-cr-panel-roster, .yei-cr-panel-chat { max-height: 46dvh; min-height: 240px; }
    .yei-cr-panel.is-mobile-hidden { display: none !important; }
  }
</style>
</head>
<body>
<div class="yei-classroom-app" id="classroomRoot">

  <!-- ══ A. COMPACT CLASSROOM HEADER ════════════════════════════════════════ -->
  <header class="yei-cr-header">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
      <div class="d-flex align-items-center gap-2 min-w-0">
        <img src="<?= e($logoSrc) ?>" alt="YEI Logo" class="yei-cr-brand-logo flex-shrink-0">
        <div class="min-w-0">
          <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="fw-bold text-white small text-uppercase" style="letter-spacing:.4px;">YEI</span>
            <span class="text-white-50 small">&bull;</span>
            <h1 class="h6 mb-0 text-white fw-bold text-truncate" style="max-width:min(52vw,460px);"><?= e((string)$sess['title']) ?></h1>
            <?php if ($canPresent): ?>
              <span class="badge bg-warning text-dark" style="font-size:.68rem;">Presenter</span>
            <?php endif; ?>
          </div>
          <div class="d-flex flex-wrap align-items-center gap-2 mt-1 small text-white-50" style="font-size:.75rem;">
            <span><i class="fa fa-building me-1"></i><?= e($deptDisplay) ?></span>
            <span>&middot;</span>
            <span><i class="fa fa-chalkboard-user me-1"></i><?= e($leaderName) ?> (<?= e($leaderRole) ?>)</span>
            <span>&middot;</span>
            <span class="text-uppercase fw-semibold text-white"><?= e($sessionUid) ?></span>
          </div>
        </div>
      </div>

      <div class="d-flex flex-wrap align-items-center gap-2">
        <span class="yei-cr-meta-pill"><i class="fa fa-calendar-day"></i><?= e(formatDate((string)$sess['session_date'])) ?></span>
        <span class="yei-cr-meta-pill"><i class="fa fa-clock"></i><?= e(substr((string)$sess['start_time'], 0, 5)) ?>&ndash;<?= e(substr((string)$sess['end_time'], 0, 5)) ?> CAT</span>
        <span class="badge <?= liveSessionStatusBadge($liveStatus) ?>" id="liveStatusBadge"><?= e(liveSessionStatusLabel($liveStatus)) ?></span>
        <span class="yei-cr-conn-pill" id="connStatusBadge"><i class="fa fa-circle fa-2xs"></i><span>Connecting&hellip;</span></span>
      </div>
    </div>
  </header>

  <!-- ══ B. ALERTS (CAMERA / FULLSCREEN / SHARING STATUS) ═══════════════════ -->
  <div class="px-3 pt-2 d-flex flex-column gap-2" id="classroomBanners">
    <div id="camNote" class="alert alert-warning py-2 px-3 small mb-0 d-none align-items-center justify-content-between flex-wrap gap-2">
      <span><i class="fa fa-video-slash me-1"></i>Your camera is off. YEI requests your camera stay on during live sessions to confirm attendance.</span>
      <button id="btnCamBack" class="btn btn-sm btn-navy" type="button">Turn camera on</button>
    </div>
    <div id="fsExitWarn" class="alert alert-info py-2 px-3 small mb-0 d-none align-items-center justify-content-between flex-wrap gap-2">
      <span><i class="fa fa-expand me-1"></i>Fullscreen mode was exited. Click <strong>Return to Fullscreen</strong> to resume distraction-free view.</span>
      <button id="btnFsReturn" class="btn btn-sm btn-navy" type="button">Return to Fullscreen</button>
    </div>
  </div>

  <!-- ══ C. MAIN WORKSPACE ══════════════════════════════════════════════════ -->
  <main class="yei-cr-workspace">

    <!-- LEFT: PRESENTATION STAGE + TOOLBAR -->
    <section class="yei-cr-main" aria-label="Presentation Workspace">
      <div id="screenStage" class="yei-cr-stage-card">
        <video id="screenVideo" autoplay playsinline></video>
        <div id="screenIdle" class="text-center text-white p-4">
          <i class="fa fa-desktop fa-3x mb-2 text-info opacity-75"></i>
          <div class="fw-semibold mb-1" id="screenIdleTitle">Waiting for presentation</div>
          <div class="small text-white-50" id="screenIdleSub">
            <?= $canPresent
                ? 'Click "Share screen" below to broadcast your slides, window, or entire screen to all participants.'
                : 'When the presenter shares a screen or presentation, it will appear here automatically.' ?>
          </div>
        </div>
        <div id="screenBanner" class="position-absolute top-0 start-0 m-2 badge bg-primary d-none" style="z-index:6;">
          <i class="fa fa-tower-broadcast me-1"></i><span id="screenBannerText">Screen Sharing Active</span>
        </div>

        <!-- Self Camera PiP -->
        <div class="yei-cr-self-pip" id="selfPipBox">
          <video id="selfVideo" autoplay playsinline muted></video>
          <span class="yei-cr-self-label">You</span>
        </div>
      </div>

      <!-- Connected Participant Video Strip (compact horizontal scroll only when peers stream video) -->
      <div class="yei-cr-peer-strip d-none" id="peerStrip" aria-label="Participant cameras"></div>

      <!-- Optional Teaching Material Viewer (hidden until opened) -->
      <div id="materialBox" class="card border-0 d-none" style="background:#111c33;color:#fff;">
        <div class="card-header py-2 d-flex justify-content-between align-items-center border-secondary">
          <span class="small fw-semibold"><i class="fa fa-file-pdf text-danger me-1"></i>Session Material</span>
          <button type="button" class="btn btn-sm btn-outline-light py-0" id="btnCloseMat">Close</button>
        </div>
        <div class="card-body p-0">
          <iframe id="materialFrame" title="Session Material" style="width:100%;height:280px;border:0;background:#fff;"></iframe>
        </div>
      </div>

      <!-- MEETING CONTROL TOOLBAR -->
      <div class="yei-cr-toolbar" role="toolbar" aria-label="Meeting controls">
        <div class="d-flex flex-wrap align-items-center gap-2">
          <button id="btnMute" class="btn btn-sm btn-outline-light" type="button" title="Toggle microphone">
            <i class="fa fa-microphone-slash me-1"></i><span>Unmute Mic</span>
          </button>
          <button id="btnCamToggle" class="btn btn-sm btn-success" type="button" title="Toggle camera">
            <i class="fa fa-video me-1"></i><span>Camera On</span>
          </button>
          <?php if ($canPresent): ?>
            <button id="btnShare" class="btn btn-sm btn-primary" type="button" title="Share screen with participants">
              <i class="fa fa-desktop me-1"></i><span>Share Screen</span>
            </button>
          <?php endif; ?>
          <button id="btnFullscreen" class="btn btn-sm btn-outline-light" type="button" title="Toggle fullscreen">
            <i class="fa fa-expand me-1"></i><span>Fullscreen</span>
          </button>
          <button class="btn btn-sm btn-outline-light" type="button" data-bs-toggle="modal" data-bs-target="#sessionDetailsModal" title="View session details">
            <i class="fa fa-circle-info me-1"></i><span>Details</span>
          </button>
          <?php if ($materials): ?>
            <button id="btnOpenMat" class="btn btn-sm btn-outline-info" type="button" title="View session material">
              <i class="fa fa-folder-open me-1"></i><span>Materials</span>
            </button>
          <?php endif; ?>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
          <button id="btnLeave" class="btn btn-sm btn-outline-warning" type="button" title="Leave session (does not close meeting for others)">
            <i class="fa fa-right-from-bracket me-1"></i><span>Leave Session</span>
          </button>
          <?php if ($isPresenter || $isAdm): ?>
            <button id="btnEnd" class="btn btn-sm btn-danger" type="button" title="End session for all participants">
              <i class="fa fa-circle-stop me-1"></i><span>End Session</span>
            </button>
          <?php endif; ?>
        </div>
      </div>
    </section>

    <!-- RIGHT: ATTENDEES & DISCUSSION -->
    <aside class="yei-cr-sidebar" aria-label="Attendees and Discussion">
      <!-- Mobile Tab Bar -->
      <div class="yei-cr-mobile-tabs">
        <button type="button" class="btn btn-sm btn-primary flex-grow-1" data-mobile-panel="roster">
          <i class="fa fa-users me-1"></i>Attendees (<span id="mobileRosterBadge"><?= count($roster) ?></span>)
        </button>
        <button type="button" class="btn btn-sm btn-outline-light flex-grow-1" data-mobile-panel="chat">
          <i class="fa fa-comments me-1"></i>Discussion
        </button>
      </div>

      <!-- Attendee Roster Panel -->
      <div class="yei-cr-panel yei-cr-panel-roster" id="panelRoster">
        <div class="yei-cr-panel-head">
          <span class="fw-bold text-navy small"><i class="fa fa-users me-1 text-primary"></i>Attendees</span>
          <span class="badge bg-primary rounded-pill" id="rosterCount"><?= count($roster) ?></span>
        </div>
        <div class="yei-cr-panel-body" id="rosterBox">
          <?php foreach ($roster as $r):
              $rName = trim((string)$r['first_name'] . ' ' . (string)$r['last_name']);
          ?>
            <div class="d-flex align-items-center gap-2 py-2 border-bottom">
              <?= profilePhotoImgTag(['first_name' => $r['first_name'], 'last_name' => $r['last_name'], 'avatar' => $r['avatar']], 'rounded-circle flex-shrink-0', 30) ?>
              <div class="flex-grow-1 min-w-0">
                <div class="fw-semibold small text-truncate"><?= e($rName) ?></div>
                <div class="text-muted text-capitalize" style="font-size:.72rem;"><?= e(str_replace('_', ' ', (string)($r['role_slug'] ?? 'member'))) ?></div>
              </div>
              <?php if ((int)$r['user_id'] === (int)$sess['facilitator_id']): ?>
                <span class="badge bg-warning text-dark" style="font-size:.66rem;">Host</span>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
          <?php if (!$roster): ?>
            <p class="text-muted small text-center py-3 mb-0">No attendees connected yet.</p>
          <?php endif; ?>
        </div>
      </div>

      <!-- Discussion & Questions Panel -->
      <div class="yei-cr-panel yei-cr-panel-chat is-mobile-hidden" id="panelChat">
        <div class="yei-cr-panel-head">
          <span class="fw-bold text-navy small"><i class="fa fa-comments me-1 text-primary"></i>Discussion &amp; Questions</span>
          <span class="small text-muted" style="font-size:.72rem;">Live</span>
        </div>
        <div class="yei-cr-panel-body" id="msgBox" aria-live="polite">
          <p class="text-muted small text-center py-4 mb-0" id="msgIdle">
            No questions or comments yet. Ask a question or join the conversation below.
          </p>
        </div>
        <div class="p-2 border-top bg-light">
          <form id="msgForm" autocomplete="off">
            <div class="d-flex gap-1 mb-1">
              <select id="msgKind" class="form-select form-select-sm" style="width:108px;" aria-label="Message type">
                <option value="question">Question</option>
                <option value="comment">Comment</option>
              </select>
              <input type="text" id="msgBody" class="form-control form-control-sm"
                     maxlength="1000" placeholder="Ask a question or comment&hellip;" aria-label="Message text">
              <button class="btn btn-sm btn-navy px-3" type="submit" title="Send message" aria-label="Send message">
                <i class="fa fa-paper-plane"></i>
              </button>
            </div>
            <div id="msgErr" class="small text-danger"></div>
          </form>
        </div>
      </div>
    </aside>

  </main>
</div>

<!-- Session Details Modal -->
<div class="modal fade" id="sessionDetailsModal" tabindex="-1" aria-labelledby="sessionDetailsLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content text-dark">
      <div class="modal-header">
        <h5 class="modal-title fw-bold text-navy" id="sessionDetailsLabel">Session Details</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body small">
        <p class="mb-2"><strong>Title:</strong> <?= e((string)$sess['title']) ?></p>
        <p class="mb-2"><strong>Department / Program:</strong> <?= e($deptDisplay) ?></p>
        <p class="mb-2"><strong>Presenter:</strong> <?= e($leaderName) ?> (<?= e($leaderRole) ?>)</p>
        <p class="mb-2"><strong>Session Code:</strong> <code><?= e($sessionUid) ?></code></p>
        <p class="mb-2"><strong>Schedule:</strong> <?= e(formatDate((string)$sess['session_date'])) ?>, <?= e(substr((string)$sess['start_time'], 0, 5)) ?> &ndash; <?= e(substr((string)$sess['end_time'], 0, 5)) ?> (Africa/Kigali)</p>
        <p class="mb-0 text-muted">Need help? Only the presenter or administrator can share a screen or end the meeting for everyone. Use <em>Leave Session</em> to disconnect your own browser.</p>
      </div>
    </div>
  </div>
</div>

<?php if ($materials): ?>
<script>
window.YMDEP_MATERIALS = <?= json_encode(array_map(
    static fn($m) => [
        'id'   => (int)$m['id'],
        'name' => (string)$m['title'],
        'ext'  => strtolower((string)pathinfo((string)$m['title'], PATHINFO_EXTENSION)),
    ],
    $materials
)) ?>;
</script>
<?php else: ?>
<script>window.YMDEP_MATERIALS = [];</script>
<?php endif; ?>
<script>window.YMDEP_BOOT = <?= json_encode($boot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= assetUrl('assets/js/ymdep-live.js') ?>"></script>
</body>
</html>
