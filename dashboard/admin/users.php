<?php
/**
 * dashboard/admin/users.php - User Management and Export
 */
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/user_admin.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'User Management';

if (!isAdmin()) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

// ══════════════════════════════════════════════════════════════════════════
// DELETE — one user at a time, admin only, CSRF protected, always confirmed.
// The confirmation id must match the form's user id, so a tampered or stale
// form can never delete the wrong person. deleteUserAccount() itself refuses
// to erase an account whose history other reports depend on and falls back
// to a safe deactivate.
// ══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_user') {
    verifyCsrf();
    $targetId = (int)($_POST['user_id'] ?? 0);
    $confirmId = (int)($_POST['confirm_user_id'] ?? 0);

    if ($confirmId <= 0 || $confirmId !== $targetId) {
        flash('error', 'The confirmation did not match the selected user. Nothing was deleted.');
        redirect(APP_URL . '/dashboard/admin/users.php');
    }

    $r = deleteUserAccount($targetId, (string)($_POST['mode'] ?? 'deactivate'), $u);
    flash($r['ok'] ? 'success' : 'error', $r['message']);
    redirect(APP_URL . '/dashboard/admin/users.php');
}

// Handle CSV & Excel-compatible exports (POST + CSRF protected)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['export']) && in_array($_POST['export'], ['csv', 'xls'], true)) {
    verifyCsrf();
    $exportType = $_POST['export'];
    
    $stmt = db()->prepare("SELECT u.id, u.first_name, u.last_name, u.email, u.phone, u.province, 
                           r.name AS role_name, u.approval_status, u.email_verified, 
                           u.terms_accepted_at, u.media_consent, u.is_active, u.created_at,
                           d.name AS department_name, d2.name AS facilitator_field_name,
                           u.otp_verified_at, u.media_consent_at,
                           u.ur_registration_number, u.academic_level, u.experience
                           FROM users u 
                           JOIN roles r ON u.role_id = r.id 
                           LEFT JOIN departments d ON u.department_id = d.id 
                           LEFT JOIN departments d2 ON u.facilitator_field_id = d2.id 
                           ORDER BY u.created_at DESC");
    $stmt->execute();
    $users = $stmt->fetchAll();
    
    if ($exportType === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="yei_users_' . date('Y-m-d') . '.csv"');
    header('Pragma: no-cache');
    header('Expires: 0');
    
    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel displays accents correctly
    fputcsv($output, ['ID', 'First Name', 'Last Name', 'Email', 'Phone', 'Province', 'Role',
                 'Approval Status', 'Email Verified', 'OTP Verified', 'Terms Accepted', 'Media Consent',
                 'Active', 'Department', 'Facilitator Field', 'Registration Date',
                 'UR Registration Number', 'Academic Level', 'Experience']);
    
    foreach ($users as $user) {
        fputcsv($output, [
            $user['id'],
            $user['first_name'],
            $user['last_name'],
            $user['email'],
            $user['phone'] ?? '',
            $user['province'] ?? '',
            $user['role_name'],
            $user['approval_status'],
            $user['email_verified'] ? 'Yes' : 'No',
            !empty($user['otp_verified_at']) ? 'Yes' : 'No',
            $user['terms_accepted_at'] ? 'Yes' : 'No',
            $user['media_consent'] ? 'Yes' : 'No',
            $user['is_active'] ? 'Yes' : 'No',
            $user['department_name'] ?? '',
            $user['facilitator_field_name'] ?? '',
            $user['created_at'],
            $user['ur_registration_number'] ?? '',
            $user['academic_level'] ?? '',
            $user['experience'] ?? '',
        ]);
    }
    
    fclose($output);
        exit;
    }

    // ── Excel-compatible (.xls via HTML table) export ──────────
header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
header('Content-Disposition: attachment; filename="yei_users_' . date('Y-m-d') . '.xls"');
echo "\xEF\xBB\xBF";
echo '<table border="1" cellpadding="5" cellspacing="0">';
echo '<tr>';
$headers = ['ID', 'First Name', 'Last Name', 'Email', 'Phone', 'Province', 'Role',
             'Approval Status', 'Email Verified', 'OTP Verified', 'Terms Accepted', 'Media Consent',
             'Active', 'Department', 'Facilitator Field', 'Registration Date',
             'UR Registration Number', 'Academic Level', 'Experience'];
foreach ($headers as $h) echo '<th>' . htmlspecialchars($h, ENT_QUOTES, 'UTF-8') . '</th>';
echo '</tr>';
foreach ($users as $user) {
    $row = [
        $user['id'], $user['first_name'], $user['last_name'], $user['email'],
        $user['phone'] ?? '', $user['province'] ?? '', $user['role_name'],
        $user['approval_status'],
        $user['email_verified'] ? 'Yes' : 'No',
        !empty($user['otp_verified_at']) ? 'Yes' : 'No',
        $user['terms_accepted_at'] ? 'Yes' : 'No',
        $user['media_consent'] ? 'Yes' : 'No',
        $user['is_active'] ? 'Yes' : 'No',
        $user['department_name'] ?? '',
        $user['facilitator_field_name'] ?? '',
        $user['created_at'],
        $user['ur_registration_number'] ?? '',
        $user['academic_level'] ?? '',
        $user['experience'] ?? '',
    ];
    echo '<tr>';
    foreach ($row as $cell) echo '<td>' . htmlspecialchars((string)$cell, ENT_QUOTES, 'UTF-8') . '</td>';
    echo '</tr>';
}
echo '</table>';
exit;
}

// Handle filters
$roleFilter = sanitize($_GET['role'] ?? '');
$statusFilter = sanitize($_GET['status'] ?? '');
$search = sanitize($_GET['search'] ?? '');

$where = "WHERE 1=1";
$params = [];

if ($roleFilter) {
    $where .= " AND r.slug = ?";
    $params[] = $roleFilter;
}

if ($statusFilter) {
    $where .= " AND u.approval_status = ?";
    $params[] = $statusFilter;
}

if ($search) {
    $where .= " AND (u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ?)";
    $searchParam = "%$search%";
    $params[] = $searchParam;
    $params[] = $searchParam;
    $params[] = $searchParam;
}

$stmt = db()->prepare("SELECT u.*, r.name AS role_name, r.slug AS role_slug, d.name AS department_name 
                       FROM users u 
                       JOIN roles r ON u.role_id = r.id 
                       LEFT JOIN departments d ON u.department_id = d.id 
                       $where 
                       ORDER BY u.created_at DESC 
                       LIMIT 100");
$stmt->execute($params);
$users = $stmt->fetchAll();
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-users me-2"></i>User Management</h6>
    <p class="text-gray mb-0 small">View and export registered users.</p>
  </div>
  <div class="d-flex gap-2">
    <form method="get" class="d-inline">
      <input type="text" name="search" class="form-control form-control-sm" placeholder="Search users..." value="<?= e($search) ?>">
    </form>
    <form method="get" class="d-inline">
      <select name="role" class="form-select form-select-sm" onchange="this.form.submit()">
        <option value="">All Roles</option>
        <option value="participant" <?= $roleFilter === 'participant' ? 'selected' : '' ?>>Participants</option>
        <option value="facilitator" <?= $roleFilter === 'facilitator' ? 'selected' : '' ?>>Facilitators</option>
        <option value="mentor" <?= $roleFilter === 'mentor' ? 'selected' : '' ?>>Mentors</option>
        <option value="volunteer" <?= $roleFilter === 'volunteer' ? 'selected' : '' ?>>Volunteers</option>
        <option value="partner" <?= $roleFilter === 'partner' ? 'selected' : '' ?>>Partners</option>
      </select>
    </form>
    <form method="get" class="d-inline">
      <select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
        <option value="">All Status</option>
        <option value="approved" <?= $statusFilter === 'approved' ? 'selected' : '' ?>>Approved</option>
        <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
        <option value="rejected" <?= $statusFilter === 'rejected' ? 'selected' : '' ?>>Rejected</option>
      </select>
    </form>
    <form method="post" class="d-inline" onsubmit="return confirm('Download user export as CSV?')">
      <?= csrfField() ?>
      <input type="hidden" name="export" value="csv">
      <button class="btn btn-success btn-sm" type="submit" title="Download registered users as CSV">
        <i class="fa fa-download me-1"></i>Export CSV
      </button>
    </form>
    <form method="post" class="d-inline" onsubmit="return confirm('Download user export as Excel-compatible file?')">
      <?= csrfField() ?>
      <input type="hidden" name="export" value="xls">
      <button class="btn btn-outline-success btn-sm" type="submit" title="Download registered users as Excel-compatible file">
        <i class="fa fa-file-excel me-1"></i>Export Excel
      </button>
    </form>
  </div>
</div>

<div class="card card-shadow border-0">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-list me-2"></i>Registered Users</h6>
  </div>
  <div class="card-body pt-0">
    <?php if ($users): ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead class="table-light">
            <tr>
              <th>Name</th>
              <th>Email</th>
              <th>Role</th>
              <th>Status</th>
              <th>Verified</th>
              <th>Department</th>
              <th>Registered</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($users as $user): ?>
              <tr>
                <td>
                  <div class="d-flex align-items-center gap-2">
                    <?php
                    /* Canonical profile photo for every role — ONE resolver,
                       ONE column, ONE folder. Never a broken image. */
                    echo profilePhotoImgTag($user, 'rounded-circle', 32);
                    ?>
                    <div>
                      <div class="fw-600"><?= e($user['first_name'] . ' ' . $user['last_name']) ?></div>
                      <div class="small text-gray"><?= e($user['phone'] ?? '') ?></div>
                    </div>
                  </div>
                </td>
                <td><?= e($user['email']) ?></td>
                <td>
                  <span class="badge bg-secondary"><?= e($user['role_name']) ?></span>
                </td>
                <td>
                  <span class="badge bg-<?= $user['approval_status'] === 'approved' ? 'success' : ($user['approval_status'] === 'rejected' ? 'danger' : 'warning') ?>">
                    <?= ucfirst($user['approval_status']) ?>
                  </span>
                  <?php if ((int)($user['is_active'] ?? 1) !== 1): ?>
                    <span class="badge bg-danger">Deactivated</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($user['email_verified']): ?>
                    <i class="fa fa-check-circle text-success"></i>
                  <?php else: ?>
                    <i class="fa fa-times-circle text-danger"></i>
                  <?php endif; ?>
                </td>
                <td><?= e($user['department_name'] ?? 'N/A') ?></td>
                <td><?= formatDate($user['created_at']) ?></td>
                <td class="text-end text-nowrap">
                  <?php /* Per-user actions only. There is deliberately NO
                           "Delete All Users" control anywhere in YEI.
                           $rowId is the CURRENT administrator, who can never
                           delete their own account. */ ?>
                  <?php $rowId = (int)$user['id']; ?>
                  <?php if ($rowId !== (int)$u['id']): ?>
                    <div class="btn-group btn-group-sm" role="group" aria-label="User actions">
                      <a class="btn btn-outline-secondary"
                         href="<?= APP_URL ?>/dashboard/admin/user.php?view=<?= $rowId ?>"
                         title="View full details, change role or delete this user">
                        <i class="fa fa-eye"></i><span class="ms-1">View</span>
                      </a>
                      <a class="btn btn-outline-primary"
                         href="<?= APP_URL ?>/dashboard/admin/user.php?view=<?= $rowId ?>"
                         title="Change this user's role">
                        <i class="fa fa-user-pen"></i>
                      </a>
                      <?php /* One user at a time. A hard erase is only possible when the
                               account holds NO history; otherwise the server forces a
                               safe deactivate, so attendance/results are never lost. */ ?>
                      <?php $rowBlocked = userHardDeleteBlocked($rowId)
                          || in_array((string)$user['role_slug'], ['super_admin','director','dept_manager'], true); ?>
                      <form method="post" class="d-inline"
                            onsubmit="return confirm('Delete <?= e(addslashes(trim($user['first_name'] . ' ' . $user['last_name']))) ?>?\n\nIf this account holds YEI history it will be DEACTIVATED instead, so no attendance or results are lost. This cannot be undone.');">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete_user">
                        <input type="hidden" name="user_id" value="<?= $rowId ?>">
                        <input type="hidden" name="confirm_user_id" value="<?= $rowId ?>">
                        <input type="hidden" name="mode" value="<?= $rowBlocked ? 'deactivate' : 'purge' ?>">
                        <button class="btn btn-outline-danger" type="submit"
                                title="<?= $rowBlocked ? 'Deactivate this user (history is preserved)' : 'Permanently delete this user' ?>">
                          <i class="fa <?= $rowBlocked ? 'fa-user-slash' : 'fa-trash' ?>"></i>
                          <span class="ms-1"><?= $rowBlocked ? 'Deactivate' : 'Delete' ?></span>
                        </button>
                      </form>
                    </div>
                  <?php else: ?>
                    <span class="badge bg-info">This is you</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <p class="text-gray mb-0 py-4 text-center">No users found matching your criteria.</p>
    <?php endif; ?>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>