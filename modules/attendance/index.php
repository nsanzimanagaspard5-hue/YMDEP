<?php
/**
 * modules/attendance/index.php — ATTENDANCE REPORTS
 * ────────────────────────────────────────────────────────────────
 * One clean, searchable, sortable summary of who attended, when and what.
 *
 * PERMISSIONS (all enforced SERVER-SIDE from the session role):
 *   admin / director / dept_manager → full YMDEP report + CSV/Excel export
 *   facilitator (approved)          → own department's courses + own sessions,
 *                                     plus CSV/Excel export
 *   mentor (approved)               → view only, NO export
 *   anybody else                    → redirected away
 *
 * Ranking: highest attendance first, alphabetical as the tie-breaker.
 * Every filter runs in MySQL (WHERE/HAVING/GROUP BY) — the browser only ever
 * receives the current page, never the whole table.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Attendance Reports';

$role    = (string)$u['role_slug'];
$isMentor = ($role === 'mentor');

// Mentors may VIEW but must never download.
$canExport = in_array($role, ['super_admin', 'director', 'dept_manager'], true)
          || ($role === 'facilitator' && $u['approval_status'] === 'approved');

if (!$canExport && !$isMentor) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}
if ($isMentor && $u['approval_status'] !== 'approved') {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

// Make sure the extended attendance columns exist before querying them.
ensureAttendanceSchema();

$filters = attendanceFiltersFromRequest($_GET);
$page    = max(1, (int)($_GET['page'] ?? 1));
$report  = attendanceSummaryReport($u, $filters, $page, 25);
$rows    = $report['rows'];

$detailUser = (int)($_GET['user'] ?? 0);
$detailRows = [];
$detailName = '';
if ($detailUser > 0) {
    $detailRows = attendanceDetailFor($u, $detailUser, 400);
    if ($detailRows) {
        $detailName = trim($detailRows[0]['first_name'] . ' ' . $detailRows[0]['last_name']);
    } else {
        $detailUser = 0; // out of scope / no data — do not leak anything
    }
}

$hasFilters = $filters['q'] !== '' || $filters['year'] !== '' || $filters['level'] !== ''
           || !empty($filters['min_attendance']) || $filters['source'] !== '';

// Rebuild the current query string (for pagination + export links).
$qs = $_GET;
unset($qs['page'], $qs['user']);
$queryString = http_build_query($qs);
$selfUrl     = APP_URL . '/modules/attendance/index.php'
             . ($queryString !== '' ? '?' . $queryString : '');

include __DIR__ . '/../../includes/dash_header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-user-check me-2"></i>Attendance Reports</h6>
    <p class="text-gray mb-0 small">
      Ranked from the highest number of attendances to the lowest.
      <?php if ($role === 'facilitator'): ?>
        <i class="fa fa-shield-halved me-1"></i>Scoped to your department and the sessions you facilitate.
      <?php elseif ($isMentor): ?>
        <i class="fa fa-eye me-1"></i>View only — mentors cannot download attendance data.
      <?php else: ?>
        <i class="fa fa-shield-halved me-1"></i>Complete YEI attendance.
      <?php endif; ?>
    </p>
  </div>
  <?php if ($canExport): ?>
    <div class="d-flex flex-wrap gap-2">
      <a class="btn btn-success btn-sm" target="_blank" rel="noopener"
         href="<?= APP_URL ?>/modules/attendance/export.php?format=csv&amp;<?= e($queryString) ?>"
         title="Download the filtered attendance report as CSV">
        <i class="fa fa-file-csv me-1"></i>Export CSV
      </a>
      <a class="btn btn-outline-success btn-sm" target="_blank" rel="noopener"
         href="<?= APP_URL ?>/modules/attendance/export.php?format=xlsx&amp;<?= e($queryString) ?>"
         title="Download the filtered attendance report as Excel (.xlsx)">
        <i class="fa fa-file-excel me-1"></i>Export Excel
      </a>
    </div>
  <?php endif; ?>
</div>

<?php if (!attendanceSchemaReady()): ?>
  <div class="alert alert-warning small">
    <i class="fa fa-triangle-exclamation me-1"></i>
    The attendance table could not be extended on this server, so reporting is
    temporarily unavailable. Existing attendance data is untouched.
  </div>
<?php endif; ?>

<!-- SEARCH / FILTER -->
<div class="card card-shadow border-0 mb-4">
  <div class="card-body">
    <form method="get" action="<?= APP_URL ?>/modules/attendance/index.php" class="row g-2 align-items-end">
      <div class="col-12 col-lg-3">
        <label class="form-label small fw-600 mb-1" for="q">Search Attendees</label>
        <input class="form-control form-control-sm" type="search" id="q" name="q"
               value="<?= e($filters['q']) ?>" placeholder="Jean, 078…, jean@gmail.com">
      </div>
      <div class="col-6 col-lg-2">
        <label class="form-label small fw-600 mb-1" for="year">Academic Year</label>
        <input class="form-control form-control-sm" type="text" id="year" name="year"
               value="<?= e($filters['year']) ?>" placeholder="e.g. 2026">
      </div>
      <div class="col-6 col-lg-2">
        <label class="form-label small fw-600 mb-1" for="level">Level</label>
        <input class="form-control form-control-sm" type="text" id="level" name="level"
               value="<?= e($filters['level']) ?>" placeholder="e.g. S5">
      </div>
      <div class="col-6 col-lg-2">
        <label class="form-label small fw-600 mb-1" for="min_attendance">Attendance &ge;</label>
        <input class="form-control form-control-sm" type="number" id="min_attendance" name="min_attendance"
               value="<?= $filters['min_attendance'] !== null ? (int)$filters['min_attendance'] : '' ?>"
               min="0" placeholder="10">
      </div>
      <div class="col-6 col-lg-2">
        <label class="form-label small fw-600 mb-1" for="source">Source</label>
        <select class="form-select form-select-sm" id="source" name="source">
          <option value="">All sources</option>
          <?php foreach (YMDEP_ATTENDANCE_SOURCES as $code => $label): ?>
            <option value="<?= e($code) ?>" <?= $filters['source'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-12 col-lg-1 d-flex gap-2">
        <button class="btn btn-navy btn-sm flex-grow-1" type="submit">
          <i class="fa fa-magnifying-glass me-1"></i>Search
        </button>
        <?php if ($hasFilters): ?>
          <a class="btn btn-outline-secondary btn-sm" href="<?= APP_URL ?>/modules/attendance/index.php"
             title="Clear all filters"><i class="fa fa-xmark"></i></a>
        <?php endif; ?>
      </div>
    </form>
  </div>
</div>

<!-- SUMMARY TABLE -->
<div class="card card-shadow border-0">
  <div class="card-header bg-white border-0 pt-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
    <h6 class="fw-600 text-navy mb-0">
      <i class="fa fa-users me-2"></i>Attendees
      <span class="badge bg-light text-dark ms-1"><?= (int)$report['total'] ?></span>
    </h6>
    <small class="text-gray">Total Attendance &mdash; highest first</small>
  </div>
  <div class="card-body pt-0">
    <?php if ($rows): ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light">
            <tr>
              <th style="width:60px;">Rank</th>
              <th>Full Name</th>
              <th>Telephone</th>
              <th>Email</th>
              <th>Academic Year</th>
              <th>Level</th>
              <th class="text-center">Total Attendance</th>
              <th>Courses/Sessions Attended</th>
              <th style="width:90px;"></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $r):
              $fullName = trim($r['first_name'] . ' ' . $r['last_name']);
              $rowUrl   = $selfUrl . ($selfUrl !== '' && str_contains($selfUrl, '?') ? '&' : '?')
                        . 'user=' . (int)$r['user_id'] . '#details';
            ?>
              <tr>
                <td class="fw-700 text-navy"><?= (int)$r['rank'] ?></td>
                <td class="fw-600"><?= e($fullName) ?></td>
                <td class="small"><?= e($r['phone'] ?: '—') ?></td>
                <td class="small"><?= e($r['email']) ?></td>
                <td class="small"><?= e(attendanceYearLabel($r)) ?></td>
                <td class="small"><?= e(attendanceLevelLabel($r)) ?></td>
                <td class="text-center">
                  <span class="badge bg-primary"><?= (int)$r['total_attendance'] ?></span>
                </td>
                <td class="small text-gray"><?= e($r['attended_items'] ?: '—') ?></td>
                <td class="text-end">
                  <a class="btn btn-sm btn-outline-navy" href="<?= e($rowUrl) ?>"
                     title="View attendance details"><i class="fa fa-eye"></i></a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php if ($report['total_pages'] > 1): ?>
        <nav class="mt-3" aria-label="Attendance pages">
          <ul class="pagination pagination-sm mb-0 justify-content-end">
            <?php
              $baseUrl = APP_URL . '/modules/attendance/index.php'
                . ($queryString !== '' ? '?' . $queryString . '&' : '?');
              $window  = 2;
              for ($p = 1; $p <= $report['total_pages']; $p++):
                if ($p > 1 && $p <= (int)$report['page'] - $window - 1 && $p < (int)$report['page'] + $window) {
                  if ($p === 2) echo '<li class="page-item disabled"><span class="page-link">…</span></li>';
                  continue;
                }
                if ($p > (int)$report['page'] + $window && $p < $report['total_pages'] - 1) {
                  if ($p === $report['total_pages'] - 1) echo '<li class="page-item disabled"><span class="page-link">…</span></li>';
                  continue;
                }
            ?>
              <li class="page-item <?= $p === (int)$report['page'] ? 'active' : '' ?>">
                <a class="page-link" href="<?= e($baseUrl) ?>page=<?= $p ?>#top"><?= $p ?></a>
              </li>
            <?php endfor; ?>
          </ul>
        </nav>
      <?php endif; ?>
    <?php else: ?>
      <p class="text-gray mb-0 py-4 text-center">
        <i class="fa fa-inbox me-1"></i>
        No attendees found<?= $hasFilters ? ' for the current search or filters' : ' yet' ?>.
      </p>
    <?php endif; ?>
  </div>
</div>

<!-- ATTENDANCE DETAILS — shown below the clean summary table -->
<?php if ($detailUser > 0 && $detailRows):
  $d0 = $detailRows[0];
?>
<div class="card card-shadow border-0 mt-4" id="details">
  <div class="card-header bg-white border-0 pt-3 d-flex justify-content-between align-items-start gap-2">
    <div>
      <h6 class="fw-600 text-navy mb-0">
        <i class="fa fa-list-check me-2"></i>Attendance Details — <?= e($detailName) ?>
      </h6>
      <div class="small text-gray">
        <?= e($d0['phone'] ?: '—') ?> &nbsp;&bull;&nbsp; <?= e($d0['email']) ?>
        &nbsp;&bull;&nbsp; Academic Year: <?= e(attendanceYearLabel($d0)) ?>
        &nbsp;&bull;&nbsp; Level: <?= e(attendanceLevelLabel($d0)) ?>
        &nbsp;&bull;&nbsp; Total Attendance: <strong><?= count($detailRows) ?></strong>
      </div>
    </div>
    <a class="btn btn-sm btn-outline-secondary flex-shrink-0" href="<?= e($selfUrl) ?>#top">
      <i class="fa fa-xmark me-1"></i>Close
    </a>
  </div>
  <div class="card-body pt-0">
    <div class="table-responsive">
      <table class="table table-sm table-hover align-middle mb-0">
        <thead class="table-light">
          <tr>
            <th>Course / Session Attended</th>
            <th>Attendance Date</th>
            <th>Time</th>
            <th>Source</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($detailRows as $d):
            $item = trim((string)($d['course_title'] ?: $d['session_title']));
            $ts   = strtotime((string)$d['join_time']);
          ?>
            <tr>
              <td class="fw-600"><?= e($item !== '' ? $item : '—') ?></td>
              <td class="small"><?= $ts ? e(date('d M Y', $ts)) : '—' ?></td>
              <td class="small"><?= $ts ? e(date('H:i', $ts)) : '—' ?></td>
              <td class="small text-gray"><?= e(attendanceSourceLabel($d['source'])) ?></td>
              <td>
                <span class="badge bg-<?= $d['status'] === 'absent' ? 'secondary' : 'success' ?> text-capitalize">
                  <?= e($d['status']) ?>
                </span>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="small text-gray mt-3 mb-0">
      <i class="fa fa-clock me-1"></i>All dates and times are Africa/Kigali.
    </p>
  </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>