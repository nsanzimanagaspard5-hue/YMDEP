<?php
/**
 * modules/sessions/view.php — LIVE SESSION DETAILS
 * ────────────────────────────────────────────────────────────────────────────
 * The page a member reaches from the [VIEW] button on a program page. It lets
 * somebody read EVERYTHING about a live session BEFORE entering the classroom,
 * exactly as required: title, full description, program, date, start time,
 * end time, session leader, Session ID, current status, joining instructions
 * and the Join button.
 *
 * PUBLIC-SAFE, LOGIN-AWARE:
 *   • an anonymous visitor sees the details and a "Sign in to join" button
 *     that routes into the EXISTING login flow (auth/login.php) — no second
 *     login system is introduced;
 *   • a signed-in YMDEP member of ANY role sees the Join button when the
 *     server says the session is joinable right now.
 *
 * Joinability is NOT decided here. It is decided by liveSessionJoinCheck() in
 * includes/live_sessions.php and enforced again, independently, in
 * modules/sessions/join.php. This page renders what that shared function
 * already decided, so the button and the server check can never disagree.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
ensureLiveSessionSchema();

$sessionId = (int)($_GET['id'] ?? $_GET['session'] ?? 0);
$session   = $sessionId > 0 ? liveSessionFind($sessionId) : null;

// ── No id supplied: show the list of live sessions this member may attend ────
// This is what the dashboard "Live Sessions" menu item opens. It is a listing
// only; joining is always decided server-side by liveSessionJoinCheck().
if ($sessionId <= 0) {
    $listing = [];
    foreach (['digital_literacy', 'mental_health', 'financial_literacy'] as $p) {
        foreach (liveSessionsForPillar($p, 8) as $row) {
            $row['_pillar'] = $p;
            $listing[] = $row;
        }
    }
    usort($listing, static function ($a, $b) {
        $aLive = liveSessionEffectiveStatus($a) === 'live' ? 1 : 0;
        $bLive = liveSessionEffectiveStatus($b) === 'live' ? 1 : 0;
        if ($aLive !== $bLive) return $bLive <=> $aLive;
        $aStart = liveSessionWindow($a)['start'];
        $bStart = liveSessionWindow($b)['start'];
        return strcmp($aStart, $bStart);
    });

    $pageTitle  = 'Live Sessions';
    $pageDescription = 'Every published YEI live session. Open the details, then use the invitation link shared by the session leader.';
    include __DIR__ . '/../../includes/header.php';
    ?>

    <div class="page-header">
      <div class="container">
        <nav aria-label="breadcrumb">
          <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= APP_URL ?>">Home</a></li>
            <li class="breadcrumb-item active">Live Sessions</li>
          </ol>
        </nav>
        <h1>YEI Live Sessions</h1>
        <p class="mb-0" style="color:rgba(255,255,255,.85);">
          Every YEI member — participant, volunteer, facilitator, mentor, partner or
          administrator — is welcome at a live session.
        </p>
      </div>
    </div>

    <div class="section">
      <div class="container">
        <?php if (!$listing): ?>
          <p class="text-gray text-center py-5">
            No live sessions are published yet. Please check back soon.
          </p>
        <?php else: ?>
          <div class="row g-3">
            <?php foreach ($listing as $row):
              $rowId   = (int)$row['id'];
              $rowLive = liveSessionEffectiveStatus($row);
              $rowJoin = liveSessionJoinCheck($row);
            ?>
              <div class="col-md-6 col-lg-4">
                <div class="resource-card h-100 d-flex flex-column">
                  <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                    <span class="badge <?= pillarBadgeClass((string)$row['_pillar']) ?>">
                      <?= e(pillarLabel((string)$row['_pillar'])) ?>
                    </span>
                    <span class="badge <?= liveSessionStatusBadge($rowLive) ?> text-capitalize"><?= e(liveSessionStatusLabel($rowLive)) ?></span>
                  </div>
                  <span class="badge bg-light text-dark text-uppercase mb-2 align-self-start"><?= e(liveSessionUidOf($row)) ?></span>
                  <h5 class="fw-700"><?= e((string)$row['title']) ?></h5>
                  <p class="text-gray small"><?= e(mb_strimwidth(trim(strip_tags((string)($row['description'] ?? ''))), 0, 110, '…')) ?></p>
                  <div class="small text-gray mb-3">
                    <div><i class="fa fa-calendar-day me-1"></i><?= e(formatDate((string)$row['session_date'])) ?></div>
                    <div><i class="fa fa-clock me-1"></i>
                      <?= e(substr((string)$row['start_time'], 0, 5)) ?> &ndash;
                      <?= e(substr((string)$row['end_time'], 0, 5)) ?> (CAT)</div>
                    <div><i class="fa fa-chalkboard-user me-1"></i><?= e(liveSessionLeaderName($row)) ?></div>
                  </div>
                  <div class="d-flex gap-2 mt-auto">
                    <a href="<?= APP_URL ?>/modules/sessions/view.php?id=<?= $rowId ?>"
                       class="btn btn-sm btn-outline-dark flex-grow-1">
                      <i class="fa fa-eye me-1"></i>View
                    </a>
                    <?php $rowJoinLink = liveSessionInvitationUrl($row, true) ?: (APP_URL . '/modules/sessions/view.php?id=' . $rowId); ?>
                    <a href="<?= e($rowJoinLink) ?>"
                       class="btn btn-sm btn-navy flex-grow-1">
                      <i class="fa fa-video me-1"></i>Join session
                    </a>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <?php include __DIR__ . '/../../includes/footer.php'; ?>
    <?php exit;
}

if (!$session) {
    http_response_code(404);
    $pageTitle = 'Session Not Found';
    include __DIR__ . '/../../includes/header.php';
    echo '<div class="section"><div class="container text-center py-5">'
       . '<h1 class="section-title">Session not found</h1>'
       . '<p class="text-gray">This live session is not available. It may have been removed, '
       . 'or the link may be incorrect.</p>'
       . '<a href="' . APP_URL . '" class="btn btn-navy mt-2"><i class="fa fa-house me-2"></i>Back to Home</a>'
       . '</div></div>';
    include __DIR__ . '/../../includes/footer.php';
    exit;
}

$u           = isLoggedIn() ? currentUser() : null;
$window      = liveSessionWindow($session);
$check       = liveSessionJoinCheck($session);
$sessionStatus = liveSessionEffectiveStatus($session);
$uid         = liveSessionUidOf($session);
$leader      = liveSessionLeaderName($session);
$materials   = liveSessionMaterials($sessionId);
$canManage   = $u ? canManageLiveSession($session, $u) : false;
$isPresenter = $u ? isLiveSessionPresenter($session, $u) : false;
// Only the session's own managers ever see the invitation URL. Participants
// receive it by email/WhatsApp; it is never derived from a typed Session ID.
$inviteUrl   = $canManage ? liveSessionInvitationUrl($session, true) : '';

// What will happen after the Join button is pressed — shown BEFORE entry so
// there is no surprise about the camera.
$instructions = [
    'Sign in to YEI (if you have not already).',
    'Confirm the Session ID: <strong>' . e($uid) . '</strong>',
    'Allow camera access — your browser will ask for it. The camera is required for attendance.',
    'Your microphone starts <strong>muted</strong>; unmute only when the session leader calls on you.',
    'Use the discussion panel to ask questions and reply to other members.',
];

$pageTitle       = (string)$session['title'];
$pageDescription = mb_strimwidth((string)($session['description'] ?? 'YEI live session'), 0, 155, '…');
$pagePillar      = (string)($session['pillar'] ?? '');
include __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
  <div class="container">
    <nav aria-label="breadcrumb">
      <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= APP_URL ?>">Home</a></li>
        <?php if ($pagePillar !== ''): ?>
          <li class="breadcrumb-item">
            <a href="<?= APP_URL ?>/pages/programs/<?= e($pagePillar) ?>.php"><?= e(pillarLabel($pagePillar)) ?></a>
          </li>
        <?php endif; ?>
        <li class="breadcrumb-item active">Live Session</li>
      </ol>
    </nav>

    <h1><?= e((string)$session['title']) ?></h1>

    <div class="d-flex flex-wrap gap-2 mt-2">
      <span class="badge <?= pillarBadgeClass((string)$session['pillar']) ?>">
        <?= e(pillarLabel((string)$session['pillar'])) ?>
      </span>
      <?php /* State is always spelled out in words, so nobody has to guess whether
               a session is still running or already over. */ ?>
      <span class="badge <?= liveSessionStatusBadge($sessionStatus) ?> text-capitalize">
        <?= e(liveSessionStatusLabel($sessionStatus)) ?>
      </span>
      <?php if ($sessionStatus === 'live'): ?>
        <span class="badge bg-success"><i class="fa fa-circle-play me-1"></i>Active &mdash; open now</span>
      <?php elseif ($sessionStatus === 'scheduled'): ?>
        <span class="badge bg-warning"><i class="fa fa-clock me-1"></i>Upcoming &mdash; not started yet</span>
      <?php elseif ($sessionStatus === 'cancelled'): ?>
        <span class="badge bg-danger"><i class="fa fa-ban me-1"></i>Cancelled</span>
      <?php elseif ($sessionStatus === 'draft'): ?>
        <span class="badge bg-secondary">Draft &mdash; not published</span>
      <?php else: ?>
        <span class="badge bg-secondary"><i class="fa fa-circle-xmark me-1"></i>Ended &mdash; no longer active</span>
      <?php endif; ?>
      <span class="badge bg-light text-dark text-uppercase">Session ID: <?= e($uid) ?></span>
    </div>
  </div>
</div>

<div class="section">
  <div class="container">
    <div class="row g-4">

      <!-- MAIN -->
      <div class="col-lg-8">
        <div class="card card-shadow border-0 mb-4">
          <div class="card-body p-4">
            <h5 class="fw-700 text-navy mb-3"><i class="fa fa-align-left me-2"></i>About this session</h5>
            <?php if (trim((string)($session['description'] ?? '')) !== ''): ?>
              <div class="mb-0"><?= renderRichHtml((string)$session['description']) ?></div>
            <?php else: ?>
              <p class="text-gray mb-0">The session leader has not added a description yet.</p>
            <?php endif; ?>
          </div>
        </div>

        <div class="card card-shadow border-0 mb-4">
          <div class="card-body p-4">
            <h5 class="fw-700 text-navy mb-3"><i class="fa fa-circle-info me-2"></i>How to join this live session</h5>
            <ol class="mb-3">
              <?php foreach ($instructions as $step): ?>
                <li class="mb-2"><?= $step /* each step contains only e()'d values */ ?></li>
              <?php endforeach; ?>
            </ol>
            <p class="small text-gray mb-0">
              <i class="fa fa-shield-halved me-1"></i>
              Camera access is required so your attendance as an authenticated YEI member can be
              confirmed. YEI does <strong>not</strong> record or store your video, and no facial
              recognition or identification is performed.
            </p>
          </div>
        </div>

        <?php if ($materials && ($canManage || $isPresenter)): ?>
          <div class="card card-shadow border-0">
            <div class="card-body p-4">
              <h5 class="fw-700 text-navy mb-3"><i class="fa fa-folder-open me-2"></i>Teaching material</h5>
              <ul class="list-unstyled mb-0">
                <?php foreach ($materials as $m): ?>
                  <li class="d-flex justify-content-between align-items-center border-bottom py-2">
                    <span><i class="fa fa-file me-2 text-gray"></i><?= e((string)$m['title']) ?></span>
                    <span class="small text-gray"><?= e(formatFileSize((int)$m['file_size'])) ?></span>
                  </li>
                <?php endforeach; ?>
              </ul>
              <p class="small text-gray mb-0 mt-2">
                Files open inside the classroom for authorised attendees only. There is no download link.
              </p>
            </div>
          </div>
        <?php endif; ?>
      </div>

      <!-- SIDEBAR -->
      <div class="col-lg-4">
        <div class="card card-shadow border-0 sticky-top" style="top:80px;">
          <div class="card-body">
            <div class="mb-3">
              <div class="text-gray small">Date</div>
              <div class="fw-600"><?= e(formatDate((string)$session['session_date'])) ?></div>
            </div>
            <div class="mb-3">
              <div class="text-gray small">Time (Rwanda / CAT)</div>
              <div class="fw-600">
                <?= e(substr((string)$session['start_time'], 0, 5)) ?> &ndash;
                <?= e(substr((string)$session['end_time'], 0, 5)) ?>
              </div>
            </div>
            <div class="mb-3">
              <div class="text-gray small">Program</div>
              <span class="badge <?= pillarBadgeClass((string)$session['pillar']) ?>">
                <?= e(pillarLabel((string)$session['pillar'])) ?>
              </span>
            </div>
            <div class="mb-3">
              <div class="text-gray small">Department</div>
              <div class="fw-600"><?= e((string)($session['department_name'] ?: 'YEI')) ?></div>
            </div>
            <div class="mb-3">
              <div class="text-gray small">Session leader</div>
              <div class="d-flex align-items-center gap-2">
                <?php
                $leaderRow = [
                    'first_name' => $session['creator_first'] ?? '',
                    'last_name'  => $session['creator_last']  ?? '',
                    'avatar'     => $session['creator_avatar'] ?? '',
                ];
                echo profilePhotoImgTag($leaderRow, 'rounded-circle', 34);
                ?>
                <span class="fw-600"><?= e($leader) ?></span>
              </div>
            </div>
            <div class="mb-3">
              <div class="text-gray small">Session ID</div>
              <div class="fw-600 text-uppercase"><?= e($uid) ?></div>
            </div>
            <div class="mb-3">
              <div class="text-gray small">Current status</div>
              <span class="badge <?= liveSessionStatusBadge($sessionStatus) ?> text-capitalize">
                <?= e(liveSessionStatusLabel($sessionStatus)) ?>
              </span>
            </div>
            <div class="mb-3">
              <div class="text-gray small">Join window (Africa/Kigali / CAT)</div>
              <div class="small fw-600"><?= e(formatDateTime($window['open'])) ?></div>
              <div class="small text-gray">to <?= e(formatDateTime($window['close'])) ?></div>
            </div>
            <?php if ($canManage || $isPresenter): ?>
              <div class="mb-3">
                <div class="text-gray small">Actual start / end</div>
                <div class="small fw-600"><?= e(!empty($session['started_at']) ? formatDateTime((string)$session['started_at']) : 'Not started') ?></div>
                <div class="small text-gray">Ended: <?= e(!empty($session['ended_at']) ? formatDateTime((string)$session['ended_at']) : 'Not yet') ?></div>
              </div>
            <?php endif; ?>
            <?php if (!$u): ?>
              <a href="<?= APP_URL ?>/auth/login.php?next=<?= urlencode('/modules/sessions/view.php?id=' . $sessionId) ?>"
                 class="btn btn-navy w-100 btn-lg">
                <i class="fa fa-right-to-bracket me-2"></i>Sign in to join
              </a>
              <p class="text-gray small text-center mt-2 mb-0">
                You need a YEI account to enter the live classroom.
              </p>

            <?php elseif ($check['ok']): ?>
              <?php $directJoinUrl = liveSessionInvitationUrl($session, true) ?: (APP_URL . '/modules/sessions/join.php?token=' . urlencode((string)($session['invitation_token'] ?? ''))); ?>
              <a href="<?= e($directJoinUrl) ?>"
                 class="btn btn-navy w-100 btn-lg">
                <i class="fa fa-video me-2"></i>Join session
              </a>
              <p class="text-gray small text-center mt-2 mb-0">
                You will be asked to allow your camera before entering.
              </p>

            <?php else: ?>
              <div class="alert alert-<?= $check['code'] === 'cancelled' ? 'danger' : 'warning' ?> mb-0">
                <i class="fa fa-triangle-exclamation me-1"></i><?= e($check['message']) ?>
              </div>
            <?php endif; ?>

            <?php if ($canManage): ?>
              <?php if ($inviteUrl !== ''): ?>
                <hr>
                <div class="mb-2">
                  <div class="text-gray small mb-1">
                    <i class="fa fa-link me-1"></i>Invitation link (automatic)
                  </div>
                  <input class="form-control form-control-sm" id="inviteUrl" type="text"
                         value="<?= e($inviteUrl) ?>" readonly onclick="this.select();">
                  <div class="d-flex gap-2 mt-2">
                    <button class="btn btn-sm btn-navy flex-grow-1" type="button" id="copyInvite">
                      <i class="fa fa-copy me-1"></i>Copy link
                    </button>
                    <a class="btn btn-sm btn-outline-success"
                       href="https://wa.me/?text=<?= rawurlencode('Join the YEI live session "' . (string)$session['title'] . '": ' . $inviteUrl) ?>"
                       target="_blank" rel="noopener">
                      <i class="fa fa-share-nodes me-1"></i>Share
                    </a>
                  </div>
                  <div class="form-text">
                    Anyone with this link still has to sign in, and the normal
                    publication, time-window and account checks still apply.
                  </div>
                </div>
              <?php else: ?>
                <div class="alert alert-warning small mb-2">
                  <i class="fa fa-triangle-exclamation me-1"></i>
                  The invitation link could not be generated because the
                  <code>invitation_token</code> column is missing. An administrator
                  must run <code>database/migrate.php</code>.
                </div>
              <?php endif; ?>
              <a href="<?= APP_URL ?>/modules/sessions/index.php?session=<?= $sessionId ?>"
                 class="btn btn-outline-secondary w-100 mt-2">
                <i class="fa fa-gear me-2"></i>Manage session
              </a>
            <?php endif; ?>
          </div>
        </div>
      </div>

    </div>
  </div>
</div>

<script>
(function () {
  var btn = document.getElementById('copyInvite');
  var field = document.getElementById('inviteUrl');
  if (!btn || !field) return;
  btn.addEventListener('click', function () {
    var done = function () {
      var old = btn.innerHTML;
      btn.innerHTML = '<i class="fa fa-check me-1"></i>Copied';
      setTimeout(function () { btn.innerHTML = old; }, 1800);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(field.value).then(done, function () {
        field.select(); document.execCommand('copy'); done();
      });
    } else {
      field.select(); document.execCommand('copy'); done();
    }
  });
})();
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
