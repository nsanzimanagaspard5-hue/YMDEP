<?php
/**
 * modules/schedule/index.php — YMDEP SCHEDULE
 * ────────────────────────────────────────────────────────────────────────────
 * Shows the YMDEP action plan (date / activity / description / location /
 * responsible) to every authenticated dashboard user, using the EXISTING
 * `action_plan` table and its existing Cohort 1 rows — no new schedule data
 * structure and no invented dates.
 *
 * PERMISSIONS (enforced SERVER-SIDE, not just hidden buttons):
 *   • Every role    → read-only view.
 *   • Administrator → may add / edit / delete schedule items.
 *
 * SECURITY: every mutating request re-checks isAdmin() from the SESSION role
 * on the server and requires a valid CSRF token. A non-admin who hand-crafts a
 * POST, edits a hidden field, or calls the endpoint directly is rejected with
 * 403 before any SQL runs — the role is never read from user input.
 *
 * There is intentionally NO print / export / download / PDF control and no
 * schedule file endpoint for ordinary users.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();                 // redirects anonymous visitors to login
$u = currentUser();
$dashTitle = 'YEI Schedule';

$isAdminUser = isAdmin($u);     // server-side truth, from the session role

// Schema is created on demand by the existing helper; the notes column is
// added non-destructively so older installations keep working.
ensureActionPlanNotesColumn();

// ══════════════════════════════════════════════════════════════
// MUTATIONS — admin only, CSRF-protected, checked before any SQL
// ══════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 1) Hard backend authorization, evaluated BEFORE any posted field is
    //    read, so a non-admin request never reaches the database.
    if (!$isAdminUser) {
        error_log('YMDEP schedule: blocked non-admin mutation by user ' . (int)$u['id']);
        http_response_code(403);
        include __DIR__ . '/../../includes/403.php';
        exit;
    }
    // 2) CSRF — blocks cross-site forged posts.
    verifyCsrf();

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            try {
                db()->prepare('DELETE FROM action_plan WHERE id = ?')->execute([$id]);
                logActivity('schedule_delete', 'Deleted schedule item #' . $id, (int)$u['id']);
                flash('success', 'Schedule item deleted.');
            } catch (Throwable $e) {
                error_log('schedule delete: ' . $e->getMessage());
                flash('error', 'Could not delete that schedule item.');
            }
        }
        redirect(APP_URL . '/modules/schedule/index.php');
    }

    if ($action === 'save') {
        $id        = (int)($_POST['id'] ?? 0);
        $week      = sanitize((string)($_POST['week_code'] ?? ''));
        $dateRange = sanitize((string)($_POST['date_range'] ?? ''));
        $type      = sanitize((string)($_POST['activity_type'] ?? ''));
        $title     = sanitize((string)($_POST['title'] ?? ''));
        $details   = sanitize((string)($_POST['details'] ?? ''));
        $lead      = sanitize((string)($_POST['facilitator_lead'] ?? ''));
        $notes     = sanitize((string)($_POST['notes'] ?? ''));
        $venue     = sanitize((string)($_POST['venue'] ?? ''));
        $phase     = sanitize((string)($_POST['phase'] ?? ''));
        $status    = in_array($_POST['status'] ?? '', ['scheduled','in_progress','completed'], true)
                       ? (string)$_POST['status'] : 'scheduled';
        $order     = max(0, (int)($_POST['sort_order'] ?? 0));
        $isBreak   = !empty($_POST['is_break']) ? 1 : 0;

        if ($title === '' || $dateRange === '') {
            flash('error', 'An activity needs at least a date and a title.');
            redirect(APP_URL . '/modules/schedule/index.php' . ($id > 0 ? '?edit=' . $id : ''));
        }
        if ($week === '')  $week  = 'W' . max(1, $order);
        if ($type === '')  $type  = 'Activity';
        if ($phase === '') $phase = 'Phase 1';

        try {
            if ($id > 0) {
                db()->prepare(
                    'UPDATE action_plan SET week_code=?, date_range=?, activity_type=?, title=?, details=?,
                            facilitator_lead=?, notes=?, venue=?, phase=?, is_break=?, sort_order=?, status=?
                     WHERE id = ?'
                )->execute([$week, $dateRange, $type, $title, $details, $lead, $notes, $venue, $phase, $isBreak, $order, $status, $id]);
                logActivity('schedule_edit', 'Updated schedule item #' . $id, (int)$u['id']);
                flash('success', 'Schedule item updated.');
            } else {
                db()->prepare(
                    'INSERT INTO action_plan (week_code, date_range, activity_type, title, details,
                                              facilitator_lead, notes, venue, phase, is_break, sort_order, status)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
                )->execute([$week, $dateRange, $type, $title, $details, $lead, $notes, $venue, $phase, $isBreak, $order, $status]);
                logActivity('schedule_add', 'Added schedule item: ' . $title, (int)$u['id']);
                flash('success', 'Schedule item added.');
            }
        } catch (Throwable $e) {
            error_log('schedule save: ' . $e->getMessage());
            flash('error', 'Could not save the schedule item.');
        }
        redirect(APP_URL . '/modules/schedule/index.php');
    }
}

// ── Read the schedule ─────────────────────────────────────────
$phaseFilter = sanitize((string)($_GET['phase'] ?? ''));
$items   = getActionPlanItems($phaseFilter !== '' ? $phaseFilter : null);
$phases  = [];
foreach (getActionPlanItems() as $row) { $phases[(string)$row['phase']] = true; }
ksort($phases);
$editId  = (int)($_GET['edit'] ?? 0);
$editing = null;
if ($isAdminUser && $editId > 0) {
    foreach ($items as $row) if ((int)$row['id'] === $editId) { $editing = $row; break; }
}

include __DIR__ . '/../../includes/dash_header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-calendar-days me-2"></i>YEI Schedule</h6>
    <p class="text-gray mb-0 small">The YEI programme activities, in date order.</p>
  </div>
  <div class="d-flex gap-2 align-items-center">
    <a href="<?= APP_URL ?>/dashboard/" class="btn btn-outline-secondary btn-sm"><i class="fa fa-arrow-left me-1"></i>Back to Dashboard</a>
    <?php if ($isAdminUser && !$editing): ?>
      <button class="btn btn-gold btn-sm" data-bs-toggle="collapse" data-bs-target="#addItem">
        <i class="fa fa-plus me-1"></i>Add Activity
      </button>
    <?php endif; ?>
  </div>
</div>

<?php if ($isAdminUser): ?>
  <div class="alert alert-info small">
    <i class="fa fa-shield-halved me-1"></i>
    You are viewing this as an <strong>administrator</strong>, so you can add, edit and delete schedule activities.
  </div>
<?php endif; ?>

<div class="d-flex flex-wrap gap-2 mb-3">
  <a href="<?= APP_URL ?>/modules/schedule/index.php" class="btn btn-sm <?= $phaseFilter === '' ? 'btn-navy' : 'btn-outline-secondary' ?>">All Phases</a>
  <?php foreach (array_keys($phases) as $ph): ?>
    <a href="<?= APP_URL ?>/modules/schedule/index.php?phase=<?= urlencode($ph) ?>" class="btn btn-sm <?= $phaseFilter === $ph ? 'btn-navy' : 'btn-outline-secondary' ?>"><?= e($ph) ?></a>
  <?php endforeach; ?>
</div>

<?php if ($isAdminUser): ?>
<!-- ADMIN: add / edit form — rendered only for administrators -->
<div class="collapse <?= $editing ? 'show' : '' ?> mb-4" id="addItem">
  <div class="card card-shadow border-0">
    <div class="card-header bg-white border-0 pt-3">
      <h6 class="fw-600 text-navy mb-0">
        <i class="fa <?= $editing ? 'fa-pen' : 'fa-plus' ?> me-2"></i><?= $editing ? 'Edit Activity #' . (int)$editing['id'] : 'Add Schedule Activity' ?>
      </h6>
    </div>
    <div class="card-body pt-0">
      <form method="post" action="<?= APP_URL ?>/modules/schedule/index.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= $editing ? (int)$editing['id'] : 0 ?>">
        <div class="row g-3">
          <div class="col-12 col-md-3">
            <label class="form-label small fw-600" for="f_date">Date / Range *</label>
            <input class="form-control form-control-sm" id="f_date" name="date_range" required maxlength="100"
                   value="<?= e($editing['date_range'] ?? '') ?>" placeholder="e.g. Sept 20, 2026">
          </div>
          <div class="col-12 col-md-3">
            <label class="form-label small fw-600" for="f_title">Activity *</label>
            <input class="form-control form-control-sm" id="f_title" name="title" required maxlength="255"
                   value="<?= e($editing['title'] ?? '') ?>" placeholder="e.g. Session 1: Launch">
          </div>
          <div class="col-12 col-md-3">
            <label class="form-label small fw-600" for="f_type">Type</label>
            <input class="form-control form-control-sm" id="f_type" name="activity_type" maxlength="50"
                   value="<?= e($editing['activity_type'] ?? 'Session') ?>">
          </div>
          <div class="col-12 col-md-3">
            <label class="form-label small fw-600" for="f_week">Week code</label>
            <input class="form-control form-control-sm" id="f_week" name="week_code" maxlength="20"
                   value="<?= e($editing['week_code'] ?? '') ?>" placeholder="W1">
          </div>

          <div class="col-12">
            <label class="form-label small fw-600" for="f_details">Description</label>
            <textarea class="form-control form-control-sm" id="f_details" name="details" rows="2"><?= e($editing['details'] ?? '') ?></textarea>
          </div>

          <div class="col-12 col-md-4">
            <label class="form-label small fw-600" for="f_venue">Location / Mode</label>
            <input class="form-control form-control-sm" id="f_venue" name="venue" maxlength="150"
                   value="<?= e($editing['venue'] ?? '') ?>" placeholder="Comp Lab / Online">
          </div>
          <div class="col-12 col-md-4">
            <label class="form-label small fw-600" for="f_lead">Responsible</label>
            <input class="form-control form-control-sm" id="f_lead" name="facilitator_lead" maxlength="200"
                   value="<?= e($editing['facilitator_lead'] ?? '') ?>">
          </div>
          <div class="col-12 col-md-4">
            <label class="form-label small fw-600" for="f_notes">Notes</label>
            <input class="form-control form-control-sm" id="f_notes" name="notes" value="<?= e($editing['notes'] ?? '') ?>">
          </div>

          <div class="col-12 col-md-3">
            <label class="form-label small fw-600" for="f_phase">Phase</label>
            <input class="form-control form-control-sm" id="f_phase" name="phase" maxlength="50"
                   value="<?= e($editing['phase'] ?? 'Phase 1') ?>">
          </div>
          <div class="col-12 col-md-3">
            <label class="form-label small fw-600" for="f_status">Status</label>
            <select class="form-select form-select-sm" id="f_status" name="status">
              <?php foreach (['scheduled','in_progress','completed'] as $st): ?>
                <option value="<?= $st ?>" <?= (($editing['status'] ?? 'scheduled') === $st) ? 'selected' : '' ?>><?= ucfirst(str_replace('_',' ',$st)) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12 col-md-3">
            <label class="form-label small fw-600" for="f_order">Sort order</label>
            <input type="number" class="form-control form-control-sm" id="f_order" name="sort_order" min="0"
                   value="<?= (int)($editing['sort_order'] ?? 0) ?>">
          </div>
          <div class="col-12 col-md-3 d-flex align-items-end">
            <div class="form-check mb-1">
              <input class="form-check-input" type="checkbox" id="f_break" name="is_break" value="1"
                     <?= !empty($editing['is_break']) ? 'checked' : '' ?>>
              <label class="form-check-label small" for="f_break">Break / non-working</label>
            </div>
          </div>
        </div>
        <div class="d-flex gap-2 mt-3">
          <button class="btn btn-navy btn-sm" type="submit"><i class="fa fa-save me-1"></i><?= $editing ? 'Save Changes' : 'Add Activity' ?></button>
          <?php if ($editing): ?>
            <a href="<?= APP_URL ?>/modules/schedule/index.php" class="btn btn-outline-secondary btn-sm">Cancel</a>
          <?php endif; ?>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- SCHEDULE — read-only view for every role -->
<div class="card card-shadow border-0">
  <div class="card-body p-0">
    <?php if (!$items): ?>
      <p class="text-gray text-center py-5 mb-0">No schedule activities found.</p>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light">
            <tr>
              <th style="width:130px;">Date</th>
              <th>Activity</th>
              <th style="min-width:220px;">Description</th>
              <th style="width:150px;">Location / Mode</th>
              <th style="width:180px;">Responsible / Notes</th>
              <?php if ($isAdminUser): ?><th style="width:120px;">Admin</th><?php endif; ?>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($items as $it):
              $rowBadge = $it['status'] === 'completed' ? 'success' : ($it['status'] === 'in_progress' ? 'primary' : 'secondary');
          ?>
            <tr class="<?= !empty($it['is_break']) ? 'table-light' : '' ?>">
              <td class="small fw-600"><?= e($it['date_range']) ?>
                <div class="text-muted" style="font-size:.75rem;"><?= e($it['week_code']) ?></div>
              </td>
              <td>
                <div class="fw-600"><?= e($it['title']) ?></div>
                <span class="badge bg-<?= $rowBadge ?>"><?= e($it['activity_type']) ?></span>
              </td>
              <td class="small text-gray"><?= e($it['details']) ?></td>
              <td class="small"><?= e($it['venue'] ?: '—') ?></td>
              <td class="small">
                <?= e($it['facilitator_lead'] ?: '—') ?>
                <?php if (!empty($it['notes'])): ?>
                  <div class="text-muted" style="font-size:.75rem;"><?= e($it['notes']) ?></div>
                <?php endif; ?>
              </td>
              <?php if ($isAdminUser): ?>
              <td>
                <div class="btn-group btn-group-sm">
                  <a href="<?= APP_URL ?>/modules/schedule/index.php?edit=<?= (int)$it['id'] ?>" class="btn btn-outline-primary" title="Edit"><i class="fa fa-pen"></i></a>
                  <form method="post" action="<?= APP_URL ?>/modules/schedule/index.php" class="d-inline"
                        onsubmit="return confirm('Delete this schedule activity? This cannot be undone.');">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= (int)$it['id'] ?>">
                    <button class="btn btn-outline-danger" type="submit" title="Delete"><i class="fa fa-trash"></i></button>
                  </form>
                </div>
              </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<p class="small text-gray mt-3 mb-0">
  <i class="fa fa-lock me-1"></i>
  This schedule is for on-screen viewing inside your YEI account. It is not published as a downloadable file.
</p>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>