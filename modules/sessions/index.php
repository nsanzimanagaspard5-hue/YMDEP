<?php
/**
 * modules/sessions/index.php - LIVE SESSION MANAGEMENT
 * ────────────────────────────────────────────────────────────────────────────
 * UPGRADED IN PLACE. The existing session list, filters and the "Manage
 * Attendance" link are all preserved. Added:
 *
 *   • Session ID column (the code a member types to join)
 *   • Draft / Scheduled / Live / Ended / Cancelled status, computed on the
 *     SERVER from the schedule (liveSessionEffectiveStatus()) — never read
 *     from the stored live_status alone. That stored value is a classroom
 *     switch, and its "ended" default means "has not started", not "finished".
 *   • PUBLISH, UNPUBLISH, START, END, EDIT, CANCEL and TRANSFER LEADERSHIP
 *     actions, every one of them authorized SERVER-SIDE through
 *     canManageLiveSession() / isLiveSessionPresenter() and CSRF-protected.
 *   • Teaching-material upload for the session creator.
 *
 * The scope of the list is unchanged in spirit: an admin sees everything, a
 * facilitator sees their own sessions plus their department's. It is now
 * computed by liveSessionsManageableBy() using the SAME department rule that
 * guards creation, so a facilitator can never see or act on another
 * department's session.
 */
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/mailer.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Manage Live Sessions';

ensureLiveSessionSchema();
ensureResourceProtectionSchema();

if (!canCreateLiveSession($u)) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$focusId = (int)($_GET['session'] ?? 0);

// ══════════════════════════════════════════════════════════════════════════
// ACTIONS — server-side authorization FIRST, then CSRF, then any SQL.
// ══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action = sanitize((string)($_POST['action'] ?? ''));
    $sid    = (int)($_POST['session_id'] ?? 0);
    $target = $sid > 0 ? liveSessionFind($sid) : null;

    if (!$target) {
        flash('error', 'That session could not be found.');
        redirect(APP_URL . '/modules/sessions/index.php');
    }

    if ($action === 'publish') {
        if (!canManageLiveSession($target, $u)) {
            flash('error', 'You are not allowed to publish this session.');
        } else {
            $r = publishLiveSession($target, $u);
            flash($r['ok'] ? 'success' : 'error',
                  $r['ok'] ? ($r['message'] . ' (' . $r['notified'] . ' member(s) notified).')
                           : $r['message']);
        }
        redirect(APP_URL . '/modules/sessions/index.php?session=' . $sid);
    }

    if ($action === 'unpublish') {
        $ok = unpublishLiveSession($target, $u);
        flash($ok ? 'success' : 'error',
              $ok ? 'Session moved back to draft.' : 'You are not allowed to do that.');
        redirect(APP_URL . '/modules/sessions/index.php?session=' . $sid);
    }

    if ($action === 'go_live') {
        // Only the session creator (the presenter) may start the live room.
        // startLiveSession() stamps the ACTUAL start time and sets both the
        // legacy status and the classroom switch consistently.
        $ok = startLiveSession($target, $u);
        flash($ok ? 'success' : 'error',
              $ok ? 'Live classroom started.'
                  : 'Only the session creator can start the live classroom.');
        redirect(APP_URL . '/modules/sessions/index.php?session=' . $sid);
    }

    if ($action === 'end') {
        $ok = endLiveSession($target, $u);
        flash($ok ? 'success' : 'error',
              $ok ? 'Live session ended.' : 'Only the session leader can end it.');
        redirect(APP_URL . '/modules/sessions/index.php?session=' . $sid);
    }

    if ($action === 'cancel') {
        $ok = cancelLiveSession($target, $u);
        flash($ok ? 'success' : 'error',
              $ok ? 'Session cancelled.' : 'You are not allowed to do that.');
        redirect(APP_URL . '/modules/sessions/index.php?session=' . $sid);
    }

    if ($action === 'transfer') {
        $r = liveSessionTransferLeadership($sid, (int)($_POST['new_leader'] ?? 0), $u);
        flash($r['ok'] ? 'success' : 'error', $r['message']);
        redirect(APP_URL . '/modules/sessions/index.php?session=' . $sid);
    }

    if ($action === 'postpone') {
        $r = postponeLiveSession(
            $target, $u,
            sanitize((string)($_POST['new_date'] ?? '')),
            sanitize((string)($_POST['new_start'] ?? '')),
            sanitize((string)($_POST['new_end'] ?? ''))
        );
        flash($r['ok'] ? 'success' : 'error', $r['message']);
        redirect(APP_URL . '/modules/sessions/index.php?session=' . $sid);
    }

    if ($action === 'delete') {
        // The confirmation id must match the form's session id, so a stale or
        // tampered form can never delete the wrong session.
        $confirmId = (int)($_POST['confirm_session_id'] ?? 0);
        if ($confirmId <= 0 || $confirmId !== $sid) {
            flash('error', 'The confirmation did not match the selected session. Nothing was deleted.');
            redirect(APP_URL . '/modules/sessions/index.php?session=' . $sid);
        }
        $r = deleteLiveSession($target, $u);
        flash($r['ok'] ? 'success' : 'error', $r['message']);
        redirect(APP_URL . '/modules/sessions/index.php');
    }

    if ($action === 'material') {
        $res = saveLiveSessionMaterial($sid, $_FILES['material'] ?? [], $u);
        flash($res['ok'] ? 'success' : 'error',
              $res['ok'] ? 'Teaching material attached to the session.'
                         : $res['error']);
        redirect(APP_URL . '/modules/sessions/index.php?session=' . $sid);
    }

    flash('error', 'Unknown action.');
    redirect(APP_URL . '/modules/sessions/index.php');
}

// ── LIST ────────────────────────────────────────────────────────────────────
// Filters use the SAME computed lifecycle status the badges show. "Published"
// is a publication flag, not a clock state, so it is not a filter of its own.
$status       = sanitize($_GET['status'] ?? '');
$statusFilter = ['draft', 'scheduled', 'live', 'ended', 'cancelled'];
$allSessions  = liveSessionsManageableBy($u, 200);
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div class="d-flex flex-wrap gap-2">
    <a href="?status=" class="btn btn-sm <?= $status === '' ? 'btn-navy' : 'btn-outline-secondary' ?>">All</a>
    <?php foreach ($statusFilter as $st): ?>
      <a href="?status=<?= $st ?>" class="btn btn-sm <?= $status === $st ? 'btn-navy' : 'btn-outline-secondary' ?> text-capitalize"><?= $st ?></a>
    <?php endforeach; ?>
  </div>
  <div class="d-flex gap-2">
    <a href="<?= APP_URL ?>/modules/sessions/attendance.php" class="btn btn-outline-secondary btn-sm">
      <i class="fa fa-user-check me-1"></i>Manage Attendance
    </a>
    <a href="<?= APP_URL ?>/modules/sessions/create.php" class="btn btn-gold btn-sm">
      <i class="fa fa-plus me-1"></i>New Session
    </a>
  </div>
</div>

<?php /* ── Action panel for the selected session ─────────────────────────── */
$focus = $focusId > 0 ? liveSessionFind($focusId) : null;
if ($focus && canManageLiveSession($focus, $u)):
    $focusStatus      = liveSessionEffectiveStatus($focus);
    $focusPub         = (string)($focus['publication_status'] ?? 'published');
    $focusUid         = liveSessionUidOf($focus);
    $focusInviteUrl   = liveSessionInvitationUrl($focus, true);
    $focusLeader      = liveSessionLeaderName($focus);
    $focusMats        = liveSessionMaterials((int)$focus['id']);
    $focusIsPresenter = isLiveSessionPresenter($focus, $u);
    $focusCheck       = liveSessionJoinCheck($focus);
    // The presenter may open the room to prepare, either before the scheduled
    // start (status = scheduled) or during the window before the classroom
    // switch has been set (status = live, live_status still "not started").
    $focusSwitchIsLive = (string)($focus['live_status'] ?? 'ended') === 'live';
    $focusCanStart     = $focusIsPresenter && !$focusSwitchIsLive
                         && in_array($focusStatus, ['scheduled', 'live'], true);
?>
  <div class="card card-shadow border-0 mb-4">
    <div class="card-header bg-white border-0 pt-3 d-flex flex-wrap justify-content-between gap-2">
      <h6 class="fw-700 text-navy mb-0"><i class="fa fa-circle-info me-2"></i><?= e((string)$focus['title']) ?></h6>
      <span class="badge bg-light text-dark text-uppercase"><?= e($focusUid) ?></span>
    </div>
    <div class="card-body">
      <div class="row g-3 mb-3 small">
        <div class="col-sm-6 col-lg-3">
          <div class="text-gray">Program</div>
          <div class="fw-600"><?= e(pillarLabel((string)$focus['pillar'])) ?></div>
        </div>
        <div class="col-sm-6 col-lg-3">
          <div class="text-gray">Date &amp; time</div>
          <div class="fw-600">
            <?= e(formatDate((string)$focus['session_date'])) ?>
            <?= e(substr((string)$focus['start_time'], 0, 5)) ?>&ndash;<?= e(substr((string)$focus['end_time'], 0, 5)) ?>
          </div>
        </div>
        <div class="col-sm-6 col-lg-3">
          <div class="text-gray">Session leader / presenter</div>
          <div class="fw-600"><?= e($focusLeader) ?><?= $focusIsPresenter ? ' (you)' : '' ?></div>
        </div>
        <div class="col-sm-6 col-lg-3">
          <div class="text-gray">Status</div>
          <div>
            <span class="badge <?= liveSessionStatusBadge($focusStatus) ?> text-capitalize"><?= e(liveSessionStatusLabel($focusStatus)) ?></span>
          </div>
        </div>
      </div>

      <div class="d-flex flex-wrap gap-2 mb-3">
        <?php if ($focusPub === 'draft'): ?>
          <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="publish">
            <input type="hidden" name="session_id" value="<?= (int)$focus['id'] ?>">
            <button class="btn btn-sm btn-gold"><i class="fa fa-paper-plane me-1"></i>Publish &amp; notify members</button>
          </form>
        <?php elseif ($focusStatus !== 'cancelled' && $focusStatus !== 'live'): ?>
          <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="unpublish">
            <input type="hidden" name="session_id" value="<?= (int)$focus['id'] ?>">
            <button class="btn btn-sm btn-outline-secondary"><i class="fa fa-eye-slash me-1"></i>Back to draft</button>
          </form>
        <?php endif; ?>

        <?php if ($focusCanStart): ?>
          <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="go_live">
            <input type="hidden" name="session_id" value="<?= (int)$focus['id'] ?>">
            <button class="btn btn-sm btn-success"><i class="fa fa-circle-play me-1"></i>Start live classroom</button>
          </form>
        <?php endif; ?>

        <?php if ($focusIsPresenter && $focusStatus === 'live'): ?>
          <form method="post" onsubmit="return confirm('End this live session for everyone?')">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="end">
            <input type="hidden" name="session_id" value="<?= (int)$focus['id'] ?>">
            <button class="btn btn-sm btn-danger"><i class="fa fa-circle-stop me-1"></i>End session</button>
          </form>
        <?php endif; ?>

        <a class="btn btn-sm btn-outline-secondary"
           href="<?= APP_URL ?>/modules/sessions/create.php?edit=<?= (int)$focus['id'] ?>">
          <i class="fa fa-pen me-1"></i>Edit
        </a>
        <a class="btn btn-sm btn-outline-secondary"
           href="<?= APP_URL ?>/modules/sessions/attendance.php?session=<?= (int)$focus['id'] ?>">
          <i class="fa fa-user-check me-1"></i>Attendance
        </a>
        <a class="btn btn-sm btn-outline-secondary"
           href="<?= APP_URL ?>/modules/sessions/view.php?id=<?= (int)$focus['id'] ?>" target="_blank" rel="noopener">
          <i class="fa fa-eye me-1"></i>View page
        </a>
        <?php if ($focusCheck['ok']): ?>
          <a class="btn btn-sm btn-navy" href="<?= APP_URL ?>/modules/sessions/join.php?session=<?= (int)$focus['id'] ?>">
            <i class="fa fa-video me-1"></i>Enter classroom
          </a>
        <?php endif; ?>
        <?php if ($focusLive !== 'cancelled'): ?>
          <form method="post" onsubmit="return confirm('Cancel this session? Members will no longer be able to join.')">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="cancel">
            <input type="hidden" name="session_id" value="<?= (int)$focus['id'] ?>">
            <button class="btn btn-sm btn-outline-danger"><i class="fa fa-ban me-1"></i>Cancel</button>
          </form>
        <?php endif; ?>
      </div>

      <?php /* ── AUTOMATIC INVITATION LINK ─────────────────────────────────────
               No participant ever types a Session ID. This URL carries the
               opaque token and goes straight to join.php. The Session ID is
               still stored and displayed for internal reference. */ ?>
      <?php if ($focusInviteUrl !== ''): ?>
        <hr>
        <h6 class="fw-600 text-navy"><i class="fa fa-link me-2"></i>Invitation link</h6>
        <p class="small text-gray mb-2">
          Share this link with the people you want in the room. They still sign in,
          and the publication, time-window and account checks still apply.
        </p>
        <div class="input-group input-group-sm mb-2" style="max-width:720px;">
          <input class="form-control" id="focusInviteUrl" type="text"
                 value="<?= e($focusInviteUrl) ?>" readonly onclick="this.select();">
          <button class="btn btn-navy" type="button" id="focusCopyInvite">
            <i class="fa fa-copy me-1"></i>Copy
          </button>
          <a class="btn btn-outline-success"
             href="https://wa.me/?text=<?= rawurlencode('Join the YEI live session "' . (string)$focus['title'] . '": ' . $focusInviteUrl) ?>"
             target="_blank" rel="noopener">
            <i class="fa fa-share-nodes me-1"></i>Share
          </a>
        </div>
      <?php else: ?>
        <div class="alert alert-warning small">
          <i class="fa fa-triangle-exclamation me-1"></i>
          The invitation link is unavailable because the <code>invitation_token</code>
          column could not be created. An administrator must run the database migration.
        </div>
      <?php endif; ?>

      <?php /* ── POSTPONE: move the date/time, keep the Session ID and history ── */ ?>
      <?php if ($focusLive !== 'cancelled'): ?>
        <hr>
        <h6 class="fw-600 text-navy"><i class="fa fa-calendar-days me-2"></i>Postpone this session</h6>
        <p class="small text-gray mb-2">
          Change the date and time. The Session ID stays the same, the original date is kept for the
          audit trail, and everyone already enrolled or recorded as attending keeps their history.
        </p>
        <form method="post" class="d-flex flex-wrap gap-2 align-items-end">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="postpone">
          <input type="hidden" name="session_id" value="<?= (int)$focus['id'] ?>">
          <div>
            <label class="form-label small mb-1" for="np_date">New date</label>
            <input type="date" id="np_date" name="new_date" class="form-control form-control-sm"
                   value="<?= e((string)$focus['session_date']) ?>" required>
          </div>
          <div>
            <label class="form-label small mb-1" for="np_start">Start</label>
            <input type="time" id="np_start" name="new_start" class="form-control form-control-sm"
                   value="<?= e(substr((string)$focus['start_time'], 0, 5)) ?>" required>
          </div>
          <div>
            <label class="form-label small mb-1" for="np_end">End</label>
            <input type="time" id="np_end" name="new_end" class="form-control form-control-sm"
                   value="<?= e(substr((string)$focus['end_time'], 0, 5)) ?>" required>
          </div>
          <button class="btn btn-sm btn-navy"><i class="fa fa-clock-rotate-left me-1"></i>Postpone</button>
        </form>
      <?php endif; ?>

      <?php /* ── DELETE: one session at a time, always confirmed ─────────────── */ ?>
      <?php if ($focusLive !== 'cancelled'): ?>
        <hr>
        <h6 class="fw-600 text-danger"><i class="fa fa-trash me-2"></i>Delete this session</h6>
        <?php $focusAttendance = liveSessionAttendanceCount((int)$focus['id']); ?>
        <?php if ($focusAttendance > 0): ?>
          <div class="alert alert-info small">
            <i class="fa fa-circle-info me-1"></i>
            This session already has <strong><?= (int)$focusAttendance ?></strong> attendance record(s).
            A hard delete would erase history the organisation reports on, so only
            <strong>Cancel</strong> is offered here — the session leaves the program pages and nobody
            can join, while every record is preserved.
          </div>
        <?php else: ?>
          <div class="alert alert-warning small">
            <i class="fa fa-triangle-exclamation me-1"></i>
            <strong>Are you sure you want to permanently delete
              "<?= e((string)$focus['title']) ?>"?</strong>
            <div class="mt-1">This session has no attendance yet, so deleting it destroys no history. This cannot be undone.</div>
          </div>
          <form method="post"
                onsubmit="return confirm('Permanently delete &quot;<?= e(addslashes((string)$focus['title'])) ?>&quot;? This cannot be undone.');">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="session_id" value="<?= (int)$focus['id'] ?>">
            <input type="hidden" name="confirm_session_id" value="<?= (int)$focus['id'] ?>">
            <button class="btn btn-sm btn-danger"><i class="fa fa-trash me-1"></i>Delete permanently</button>
          </form>
          <form method="post" class="mt-2"
                onsubmit="return confirm('Cancel this session instead? Members will no longer be able to join and all history is kept.');">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="cancel">
            <input type="hidden" name="session_id" value="<?= (int)$focus['id'] ?>">
            <button class="btn btn-sm btn-outline-secondary"><i class="fa fa-ban me-1"></i>Cancel instead</button>
          </form>
        <?php endif; ?>
      <?php endif; ?>

      <?php /* Teaching material — presenter/admin only, enforced server-side. */ ?>
      <?php if ($focusIsPresenter || isAdmin($u)): ?>
        <hr>
        <h6 class="fw-600 text-navy">Teaching material</h6>
        <?php if ($focusMats): ?>
          <ul class="small">
            <?php foreach ($focusMats as $m): ?>
              <li><i class="fa fa-file me-1 text-gray"></i><?= e((string)$m['title']) ?>
                <span class="text-gray">(<?= e(formatFileSize((int)$m['file_size'])) ?>)</span></li>
            <?php endforeach; ?>
          </ul>
        <?php else: ?>
          <p class="small text-gray">No material attached yet.</p>
        <?php endif; ?>

        <form method="post" enctype="multipart/form-data" class="d-flex flex-wrap gap-2 align-items-center mt-2">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="material">
          <input type="hidden" name="session_id" value="<?= (int)$focus['id'] ?>">
          <input class="form-control form-control-sm" type="file" name="material"
                 accept=".pdf,.ppt,.pptx,.doc,.docx,.xls,.xlsx,.odp,.ods,.odt" required>
          <button class="btn btn-sm btn-navy"><i class="fa fa-upload me-1"></i>Attach</button>
        </form>
        <p class="small text-gray mb-0 mt-1">
          PDF is displayed inside the classroom. Office files are stored for the presenter; they
          are not converted for viewers. Materials are streamed only to authorised attendees and
          have no download link.
        </p>
      <?php endif; ?>

      <?php /* Leadership transfer — admin only, enforced server-side. */ ?>
      <?php if (isAdmin($u)): ?>
        <hr>
        <h6 class="fw-600 text-navy">Transfer leadership</h6>
        <p class="small text-gray">
          The session creator is the presenter. Only an administrator can transfer that role.
        </p>
        <form method="post" class="d-flex flex-wrap gap-2">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="transfer">
          <input type="hidden" name="session_id" value="<?= (int)$focus['id'] ?>">
          <input class="form-control form-control-sm" type="number" name="new_leader"
                 min="1" placeholder="Member ID" required style="width:130px;">
          <button class="btn btn-sm btn-outline-secondary">Transfer</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<div class="card card-shadow border-0">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-calendar-check me-2"></i>Live Sessions</h6>
  </div>
  <div class="card-body pt-0">
    <?php if ($allSessions): ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead class="table-light">
            <tr>
              <th>Session ID</th><th>Title</th><th>Program</th><th>Date</th><th>Time</th>
              <th>Leader</th><th>Status</th><th></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($allSessions as $s):
              $live = liveSessionEffectiveStatus($s);
              $pub  = (string)($s['publication_status'] ?? 'published');
              if ($status !== '' && $live !== $status && $pub !== $status) continue;
              $sid = (int)$s['id'];
            ?>
              <tr class="<?= $sid === $focusId ? 'table-active' : '' ?>">
                <td>
                  <span class="badge bg-light text-dark text-uppercase"><?= e(liveSessionUidOf($s)) ?></span>
                  <?php if ($sid === $focusId): ?><span class="badge bg-info ms-1">selected</span><?php endif; ?>
                </td>
                <td class="fw-600"><?= e((string)$s['title']) ?></td>
                <td><span class="badge <?= pillarBadgeClass((string)$s['pillar']) ?>"><?= e(pillarLabel((string)$s['pillar'])) ?></span></td>
                <td><?= e(formatDate((string)$s['session_date'])) ?></td>
                <td><?= e(substr((string)$s['start_time'], 0, 5)) ?> &ndash; <?= e(substr((string)$s['end_time'], 0, 5)) ?></td>
                <td><?= e(trim(((string)($s['creator_first'] ?? '')) . ' ' . ((string)($s['creator_last'] ?? '')))) ?></td>
                <td>
                  <span class="badge <?= liveSessionStatusBadge($live) ?> text-capitalize"><?= e($live) ?></span>
                  <?php if ($pub === 'draft'): ?><span class="badge bg-secondary">Draft</span><?php endif; ?>
                </td>
                <td class="text-end text-nowrap">
                  <div class="btn-group btn-group-sm" role="group" aria-label="Session actions">
                    <a href="<?= APP_URL ?>/modules/sessions/index.php?session=<?= $sid ?>"
                       class="btn btn-outline-secondary" title="Manage this session">
                      <i class="fa fa-gear"></i><span class="ms-1">Manage</span>
                    </a>
                    <a href="<?= APP_URL ?>/modules/sessions/attendance.php?session=<?= $sid ?>"
                       class="btn btn-outline-secondary" title="Manage attendance">
                      <i class="fa fa-user-check"></i>
                    </a>
                    <a href="<?= APP_URL ?>/modules/sessions/create.php?edit=<?= $sid ?>"
                       class="btn btn-outline-primary" title="Edit this session">
                      <i class="fa fa-pen"></i>
                    </a>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <p class="text-gray mb-0 py-4 text-center">
        No sessions yet. Create your first draft to get started.
      </p>
    <?php endif; ?>
  </div>
</div>

<script>
(function () {
  var btn = document.getElementById('focusCopyInvite');
  var field = document.getElementById('focusInviteUrl');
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

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>


