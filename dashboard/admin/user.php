<?php
/**
 * dashboard/admin/user.php — ADMIN USER MANAGEMENT (view / change role / delete)
 * ────────────────────────────────────────────────────────────────────────────
 * ADDED beside the EXISTING dashboard/admin/users.php, which is left exactly as
 * it was (its list, filters and CSV/Excel exports are untouched). This page
 * adds the three per-user controls the requirement asks for:
 *
 *   [View]        read-only detail + every dependent record, counted live
 *   [Change Role] admin-only promotion / demotion on the canonical users table
 *   [Delete]      ONE user at a time, never a bulk action, with a confirmation
 *                 that names the selected person and lists exactly what will
 *                 happen to their records
 *
 * There is NO "Delete All Users" control anywhere in this codebase.
 *
 * EVERY mutating request is: isAdmin() (server-side, read from the database
 * role) -> CSRF -> validate one id -> act. A non-admin, a missing id or a
 * forged request changes nothing.
 */
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/user_admin.php';
startSecureSession();
requireLogin();

// ── HARD SERVER-SIDE GATE ──────────────────────────────────────────────────
$u = currentUser();
if (!isAdmin($u)) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

// ── Load departments for facilitator promotion dropdown ─────────────────────
$departments = [];
try {
    $stmt = db()->query('SELECT id, name FROM departments WHERE pillar != "general" ORDER BY name');
    $departments = $stmt->fetchAll();
} catch (Throwable $e) {
    error_log('Failed to load departments for user change role: ' . $e->getMessage());
}

$dashTitle = 'User Management';
$action = sanitize((string)($_POST['action'] ?? $_GET['action'] ?? ''));

// ══════════════════════════════════════════════════════════════════════════
// ACTIONS — admin only (checked above), then CSRF, then one validated id.
// ══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $targetId = (int)($_POST['user_id'] ?? 0);

    $postDeptId = ($_POST['dept_id'] ?? null);
        if ($action === 'change_role') {
            $newRole = (string)($_POST['new_role'] ?? '');
            // Pass department ID when promoting to facilitator
            $r = changeUserRole($targetId, $newRole, $postDeptId ?? null, $u);
            flash($r['ok'] ? 'success' : 'error', $r['message']);
            redirect(APP_URL . '/dashboard/admin/users.php');
        }

    if ($action === 'delete_user') {
        // The confirmation id must match the form's user id, so a tampered or
        // stale form can never delete the wrong person.
        $confirmId = (int)($_POST['confirm_user_id'] ?? 0);
        if ($confirmId <= 0 || $confirmId !== $targetId) {
            flash('error', 'The confirmation did not match the selected user. Nothing was deleted.');
            redirect(APP_URL . '/dashboard/admin/users.php');
        }
        $r = deleteUserAccount($targetId, (string)($_POST['mode'] ?? 'deactivate'), $u);
        flash($r['ok'] ? 'success' : 'error', $r['message']);
        redirect(APP_URL . '/dashboard/admin/users.php');
    }

    flash('error', 'Unknown action.');
    redirect(APP_URL . '/dashboard/admin/users.php');
}

// ══════════════════════════════════════════════════════════════════════════
// READ
// ══════════════════════════════════════════════════════════════════════════
$viewId   = (int)($_GET['view'] ?? 0);
$subject  = $viewId > 0 ? adminUserById($viewId) : null;
$report   = $subject ? userDependentRecords((int)$subject['id']) : [];
$purgeBlocked = $subject
    ? (userHardDeleteBlocked((int)$subject['id'])
       || in_array((string)$subject['role_slug'], ['super_admin','director','dept_manager'], true))
    : true;

$result = adminSearchUsers(
    (string)($_GET['q'] ?? ''),
    (string)($_GET['role'] ?? ''),
    (int)($_GET['page'] ?? 1),
    25
);
$rows = $result['rows'];
?>

<?php /* The dashboard layout header. Without this the page renders with NO
         stylesheet at all, because dash_header.php is what emits <html>,
         the Bootstrap/Font Awesome/main.css links and the sidebar. */ ?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<?php /* ── Page heading ───────────────────────────────────────────────────── */ ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-user-gear me-2"></i>Change Role &amp; Delete User</h6>
    <p class="text-gray mb-0 small">
      Open a member to see their full details and every record held for them, change their role,
      or deactivate / delete the account.
    </p>
  </div>
  <a href="<?= APP_URL ?>/dashboard/admin/users.php" class="btn btn-sm btn-outline-secondary">
    <i class="fa fa-arrow-left me-1"></i>Back to User Management
  </a>
</div>

<?php /* ── Search ────────────────────────────────────────────────────────── */ ?>
<form method="get" class="row g-2 mb-3">
  <div class="col-md-5">
    <input type="text" name="q" class="form-control form-control-sm"
           placeholder="Search by name, telephone or email&hellip;"
           value="<?= e((string)($_GET['q'] ?? '')) ?>">
  </div>
  <div class="col-md-3">
    <select name="role" class="form-select form-select-sm">
      <option value="">All roles</option>
      <?php foreach (assignableRoleSlugs() as $slug): ?>
        <option value="<?= e($slug) ?>" <?= (string)($_GET['role'] ?? '') === $slug ? 'selected' : '' ?>>
          <?= e(roleLabel($slug)) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="col-md-2">
    <button class="btn btn-navy btn-sm w-100" type="submit">
      <i class="fa fa-magnifying-glass me-1"></i>Search
    </button>
  </div>
</form>

<?php /* ── VIEW + CHANGE ROLE + DELETE for the selected user ─────────────── */ ?>
<?php if ($subject):
  $sid  = (int)$subject['id'];
  $deps = array_filter($report, static fn($r) => $r['count'] > 0);
  $sName = trim($subject['first_name'] . ' ' . $subject['last_name']);
  $sNameJs = addslashes($sName);
?>
  <div class="card card-shadow border-0 mb-4">
    <div class="card-header bg-white border-0 pt-3 d-flex flex-wrap gap-2 justify-content-between align-items-center">
      <div class="d-flex align-items-center gap-2">
        <?= profilePhotoImgTag($subject, 'rounded-circle', 44) ?>
        <div>
          <div class="fw-700 text-navy"><?= e($sName) ?></div>
          <div class="small text-gray">
            <?= e((string)$subject['email']) ?>
            <?php if (!empty($subject['phone'])): ?> &middot; <?= e((string)$subject['phone']) ?><?php endif; ?>
          </div>
        </div>
      </div>
      <div class="d-flex gap-2">
        <span class="badge bg-secondary">Current role: <?= e(roleLabel((string)$subject['role_slug'])) ?></span>
        <span class="badge bg-<?= (int)$subject['is_active'] === 1 ? 'success' : 'danger' ?>">
          <?= (int)$subject['is_active'] === 1 ? 'Active' : 'Deactivated' ?>
        </span>
      </div>
    </div>

    <div class="card-body">
      <div class="row g-3 small mb-3">
        <div class="col-sm-6 col-lg-3">
          <div class="text-gray">User ID</div><div class="fw-600"><?= $sid ?></div>
        </div>
        <div class="col-sm-6 col-lg-3">
          <div class="text-gray">Approval</div>
          <div class="fw-600 text-capitalize"><?= e((string)$subject['approval_status']) ?></div>
        </div>
        <div class="col-sm-6 col-lg-3">
          <div class="text-gray">Registered</div>
          <div class="fw-600"><?= e(formatDate((string)$subject['created_at'])) ?></div>
        </div>
        <div class="col-sm-6 col-lg-3">
          <div class="text-gray">Profile photo</div>
          <div class="fw-600">
            <?= hasProfilePhoto($subject)
                ? '<span class="text-success"><i class="fa fa-check me-1"></i>Uploaded</span>'
                : '<span class="text-gray">Default avatar</span>' ?>
          </div>
        </div>
      </div>

      <?php /* ── DEPENDENT RECORDS (the "inspect before deleting" step) ─── */ ?>
      <h6 class="fw-600 text-navy">Records held for this user</h6>
      <?php if ($deps): ?>
        <div class="row g-2 mb-2">
          <?php foreach ($deps as $rec): ?>
            <div class="col-6 col-md-4 col-lg-3">
              <div class="border rounded-3 p-2 h-100">
                <div class="small text-gray"><?= e($rec['label']) ?></div>
                <div class="fw-700"><?= (int)$rec['count'] ?></div>
                <?php if ($rec['critical']): ?>
                  <div class="small text-danger"><i class="fa fa-triangle-exclamation me-1"></i>historical</div>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <p class="small text-gray">This account holds no YEI records.</p>
      <?php endif; ?>

      <hr>

      <?php /* ── CHANGE ROLE (admin only) ───────────────────────────────── */ ?>
      <h6 class="fw-600 text-navy">Change role</h6>
      <p class="small text-gray mb-2">
        This updates the user's role in the <strong>existing</strong> users table only.
        Their ID, name, contact details, profile photo and every record listed above
        stay attached to the same person, and the next sign-in uses the new dashboard.
      </p>

      <?php if ($sid === (int)$u['id']): ?>
        <div class="alert alert-secondary small mb-3">
          <i class="fa fa-circle-info me-1"></i>
          This is your own account, so you cannot change your own role or delete it.
        </div>
      <?php else: ?>
        <form method="post" class="d-flex flex-wrap gap-2 align-items-center mb-3">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="change_role">
          <input type="hidden" name="user_id" value="<?= $sid ?>">
          <select name="new_role" class="form-select form-select-sm" style="width:200px;" required>
            <?php foreach (assignableRoleSlugs() as $slug): ?>
              <option value="<?= e($slug) ?>" <?= (string)$subject['role_slug'] === $slug ? 'selected' : '' ?>>
                <?= e(roleLabel($slug)) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <!-- Department selection for facilitator promotion -->
          <?php if ((string)$subject['role_slug'] !== 'facilitator'): ?>
            <div class="form-select mb-3" style="width:200px;">
              <label class="form-label small">Department / Field</label>
              <select name="dept_id" class="form-select">
                <option value="">Select department/field</option>
                <?php foreach ($departments as $dept): ?>
                  <option value="<?= $dept['id'] ?>">
                    <?= e($dept['name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
          <?php endif; ?>
          <button class="btn btn-sm btn-navy">
            <i class="fa fa-user-pen me-1"></i>Change role
          </button>
        </form>
      <?php endif; ?>

      <hr>

      <?php /* ── DELETE (one user only, always confirmed) ───────────────── */ ?>
      <h6 class="fw-600 text-danger">Delete this user</h6>

      <div class="alert alert-warning small">
        <i class="fa fa-triangle-exclamation me-1"></i>
        <strong>Are you sure you want to delete <?= e($sName) ?> (ID <?= $sid ?>)?</strong>
        <div class="mt-1">Only this one account is affected. There is no bulk delete in YEI.</div>
      </div>

      <?php if ($purgeBlocked): ?>
        <div class="alert alert-info small">
          <i class="fa fa-circle-info me-1"></i>
          <strong>Permanent erasure is not available for this account.</strong>
          <?php if (in_array((string)$subject['role_slug'], ['super_admin', 'director', 'dept_manager'], true)): ?>
            It is an administrator account.
          <?php else: ?>
            It holds YEI records that the attendance and results reports depend on;
            erasing it would destroy that history.
          <?php endif; ?>
          Use <strong>Deactivate</strong> instead: the person can no longer sign in, and every
          record listed above stays in the reports.
        </div>
        <form method="post"
              onsubmit="return confirm('Deactivate <?= $sNameJs ?>? They will no longer be able to sign in. All of their YEI records will be preserved.');">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="delete_user">
          <input type="hidden" name="user_id" value="<?= $sid ?>">
          <input type="hidden" name="confirm_user_id" value="<?= $sid ?>">
          <input type="hidden" name="mode" value="deactivate">
          <button class="btn btn-sm btn-danger">
            <i class="fa fa-user-slash me-1"></i>Deactivate this user
          </button>
        </form>
      <?php else: ?>
        <p class="small text-gray">
          This account holds no YEI records, so it can be permanently erased without
          affecting any historical report.
        </p>
        <form method="post"
              onsubmit="return confirm('Are you sure you want to PERMANENTLY DELETE <?= $sNameJs ?>? This cannot be undone.');">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="delete_user">
          <input type="hidden" name="user_id" value="<?= $sid ?>">
          <input type="hidden" name="confirm_user_id" value="<?= $sid ?>">
          <input type="hidden" name="mode" value="purge">
          <button class="btn btn-sm btn-danger">
            <i class="fa fa-trash me-1"></i>Permanently delete this user
          </button>
        </form>
        <form method="post" class="mt-2"
              onsubmit="return confirm('Deactivate <?= $sNameJs ?>? They will no longer be able to sign in.');">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="delete_user">
          <input type="hidden" name="user_id" value="<?= $sid ?>">
          <input type="hidden" name="confirm_user_id" value="<?= $sid ?>">
          <input type="hidden" name="mode" value="deactivate">
          <button class="btn btn-sm btn-outline-secondary">
            <i class="fa fa-user-slash me-1"></i>Deactivate instead
          </button>
        </form>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<?php /* ── RESULTS ──────────────────────────────────────────────────────── */ ?>
<div class="card card-shadow border-0">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0">
      <i class="fa fa-users me-2"></i>Users (<?= (int)$result['total'] ?>)
    </h6>
  </div>
  <div class="card-body pt-0">
    <?php if ($rows): ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead class="table-light">
            <tr><th>Name</th><th>Telephone</th><th>Email</th><th>Role</th><th>Status</th><th></th></tr>
          </thead>
          <tbody>
            <?php
            $qStr = urlencode((string)($_GET['q'] ?? ''));
            $rStr = urlencode((string)($_GET['role'] ?? ''));
            foreach ($rows as $row): ?>
              <tr>
                <td>
                  <div class="d-flex align-items-center gap-2">
                    <?= profilePhotoImgTag($row, 'rounded-circle', 30) ?>
                    <div>
                      <div class="fw-600"><?= e(trim($row['first_name'] . ' ' . $row['last_name'])) ?></div>
                      <div class="small text-gray">ID <?= (int)$row['id'] ?></div>
                    </div>
                  </div>
                </td>
                <td><?= e((string)($row['phone'] ?? '—')) ?></td>
                <td class="small"><?= e((string)$row['email']) ?></td>
                <td><span class="badge bg-secondary"><?= e(roleLabel((string)$row['role_slug'])) ?></span></td>
                <td>
                  <span class="badge bg-<?= (int)$row['is_active'] === 1 ? 'success' : 'danger' ?>">
                    <?= (int)$row['is_active'] === 1 ? 'Active' : 'Deactivated' ?>
                  </span>
                </td>
                <td class="text-end text-nowrap">
                  <a class="btn btn-sm btn-outline-secondary"
                     href="<?= APP_URL ?>/dashboard/admin/user.php?view=<?= (int)$row['id'] ?><?= $qStr !== '' ? '&amp;q=' . $qStr : '' ?><?= $rStr !== '' ? '&amp;role=' . $rStr : '' ?>"
                     title="View, change role or delete this user">View</a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php if ((int)$result['pages'] > 1): ?>
        <nav aria-label="User pages">
          <ul class="pagination pagination-sm justify-content-center mb-0">
            <?php for ($pg = 1; $pg <= (int)$result['pages']; $pg++): ?>
              <li class="page-item <?= $pg === (int)$result['page'] ? 'active' : '' ?>">
                <a class="page-link"
                   href="?q=<?= $qStr ?>&amp;role=<?= $rStr ?>&amp;page=<?= $pg ?>"><?= $pg ?></a>
              </li>
            <?php endfor; ?>
          </ul>
        </nav>
      <?php endif; ?>
    <?php else: ?>
      <p class="text-gray mb-0 py-4 text-center">No users matched that search.</p>
    <?php endif; ?>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>

