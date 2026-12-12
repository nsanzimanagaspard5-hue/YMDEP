<?php
/**
 * dashboard/attendance.php — "MY ATTENDANCE" (participant / volunteer)
 * ────────────────────────────────────────────────────────────────────
 * Shows the signed-in learner their OWN attendance only:
 *   • total attendance
 *   • every course / session they attended (one cell, comma separated)
 *   • the full dated history
 *
 * PRIVACY — enforced server-side: the participant id comes from the SESSION,
 * never from a URL or a form field, so one participant can never read another
 * participant's attendance by editing ?user=. Staff attendance lives in
 * modules/attendance/index.php instead.
 *
 * Enrolling in a course and joining an online session both add an entry here
 * automatically (see includes/attendance.php).
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
requireLogin();
$u   = currentUser();
$uid = (int)$u['id'];
$dashTitle = 'My Attendance';

if (!in_array($u['role_slug'], ['participant', 'volunteer'], true)) {
    http_response_code(403);
    include __DIR__ . '/../includes/403.php';
    exit;
}

ensureAttendanceSchema();

$events = attendanceDetailFor($u, $uid, 300);
$total  = count($events);

// Breakdown by source, so the learner can see WHY they have each count.
$bySource = [];
$items    = [];
$first    = null;
$last     = null;
foreach ($events as $ev) {
    $label = attendanceSourceLabel($ev['source']);
    $bySource[$label] = ($bySource[$label] ?? 0) + 1;
    $name = trim((string)($ev['course_title'] ?: $ev['session_title']));
    if ($name !== '') $items[$name] = true;
    $ts = strtotime((string)$ev['join_time']);
    if ($ts) {
        if ($first === null || $ts < $first) $first = $ts;
        if ($last  === null || $ts > $last)  $last  = $ts;
    }
}
ksort($items);

include __DIR__ . '/../includes/dash_header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-user-check me-2"></i>My Attendance</h6>
    <p class="text-gray mb-0 small">
      Recorded automatically when you enrol in a course or join an online session.
    </p>
  </div>
  <a href="<?= APP_URL ?>/dashboard/" class="btn btn-outline-secondary btn-sm">
    <i class="fa fa-arrow-left me-1"></i>Back to Dashboard
  </a>
</div>

<?php if (!attendanceSchemaReady()): ?>
  <div class="alert alert-warning small">
    <i class="fa fa-triangle-exclamation me-1"></i>
    Attendance reporting is temporarily unavailable. Your existing records are safe.
  </div>
<?php endif; ?>

<div class="row g-3 mb-4">
  <div class="col-6 col-lg-3">
    <div class="stat-card d-flex align-items-center gap-3">
      <div class="stat-icon pillar-digital-bg"><i class="fa fa-check-double"></i></div>
      <div>
        <div class="stat-value"><?= (int)$total ?></div>
        <div class="stat-label">Total Attendance</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card d-flex align-items-center gap-3">
      <div class="stat-icon pillar-digital-bg"><i class="fa fa-graduation-cap"></i></div>
      <div>
        <div class="stat-value"><?= count($items) ?></div>
        <div class="stat-label">Courses/Sessions Attended</div>
      </div>
    </div>
  </div>
  <div class="col-12 col-lg-6">
    <div class="card card-shadow border-0 h-100">
      <div class="card-body py-3">
        <div class="small text-gray">Recorded by</div>
        <?php if ($bySource): ?>
          <?php foreach ($bySource as $label => $n): ?>
            <span class="badge bg-light text-dark border me-1 mt-1">
              <?= e($label) ?>: <strong><?= (int)$n ?></strong>
            </span>
          <?php endforeach; ?>
          <?php if ($first && $last): ?>
            <div class="small text-gray mt-2 mb-0">
              <i class="fa fa-calendar me-1"></i><?= e(date('d M Y', $first)) ?>
              &nbsp;&rarr;&nbsp;<?= e(date('d M Y', $last)) ?> (Africa/Kigali)
            </div>
          <?php endif; ?>
        <?php else: ?>
          <div class="text-gray small mt-1 mb-0">Nothing recorded yet.</div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php if ($items): ?>
  <div class="card card-shadow border-0 mb-4">
    <div class="card-header bg-white border-0 pt-3">
      <h6 class="fw-600 text-navy mb-0"><i class="fa fa-list me-2"></i>Courses/Sessions Attended</h6>
    </div>
    <div class="card-body pt-0">
      <p class="mb-0 small text-gray"><?= e(implode(', ', array_keys($items))) ?></p>
    </div>
  </div>
<?php endif; ?>

<div class="card card-shadow border-0">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-clock-rotate-left me-2"></i>Attendance History</h6>
  </div>
  <div class="card-body pt-0">
    <?php if ($events): ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light">
            <tr>
              <th>Course / Session</th>
              <th>Date</th>
              <th>Time</th>
              <th>Source</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($events as $ev):
              $item = trim((string)($ev['course_title'] ?: $ev['session_title']));
              $ts   = strtotime((string)$ev['join_time']);
            ?>
              <tr>
                <td class="fw-600"><?= e($item !== '' ? $item : '—') ?></td>
                <td class="small"><?= $ts ? e(date('d M Y', $ts)) : '—' ?></td>
                <td class="small"><?= $ts ? e(date('H:i', $ts)) : '—' ?></td>
                <td class="small text-gray"><?= e(attendanceSourceLabel($ev['source'])) ?></td>
                <td>
                  <span class="badge bg-<?= $ev['status'] === 'absent' ? 'secondary' : 'success' ?> text-capitalize">
                    <?= e($ev['status']) ?>
                  </span>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <p class="text-gray mb-0 py-4 text-center">
        <i class="fa fa-inbox me-1"></i>
        You have no attendance recorded yet. Enrol in a course or join a session to start.
      </p>
    <?php endif; ?>
  </div>
</div>

<?php include __DIR__ . '/../includes/dash_footer.php'; ?>