<?php
/**
 * dashboard/admin/approvals.php - Facilitator/Mentor Approvals + Social Testimonial Moderation
 */
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/mailer.php';
require_once __DIR__ . '/../../includes/social.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Approval Management';

if (!isAdmin()) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

ensureSocialSchema();

$statusFilter = sanitize($_GET['status'] ?? '');
$roleFilter = sanitize($_GET['role'] ?? '');

$whereParts = [];
$params = [];

if ($statusFilter && in_array($statusFilter, ['pending','approved','rejected'])) {
    $whereParts[] = 'u.approval_status = ?';
    $params[] = $statusFilter;
} else {
    $whereParts[] = "u.approval_status = 'pending'";
}

if ($roleFilter && in_array($roleFilter, ['facilitator','mentor'])) {
    $whereParts[] = 'r.slug = ?';
    $params[] = $roleFilter;
}

$where = 'WHERE ' . implode(' AND ', $whereParts);

$stmt = db()->prepare("SELECT u.*, r.name AS role_name, r.slug AS role_slug, d.name AS department_name 
                       FROM users u 
                       JOIN roles r ON u.role_id = r.id 
                       LEFT JOIN departments d ON u.facilitator_field_id = d.id 
                       $where 
                       ORDER BY u.approval_requested_at DESC");
$stmt->execute($params);
$requests = $stmt->fetchAll();

// Handle approval/rejection actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = sanitize($_POST['action'] ?? '');
    $userId = (int)($_POST['user_id'] ?? 0);

    // Testimonial moderation
    if (in_array($action, ['approve_testimonial','reject_testimonial'], true)) {
        $tid     = (int)($_POST['testimonial_id'] ?? 0);
        $verdict = $action === 'approve_testimonial' ? 'approved' : 'rejected';
        if ($tid > 0) {
            db()->prepare('UPDATE social_testimonials SET status=?, moderated_by=?, moderated_at=NOW() WHERE id=?')
                ->execute([$verdict, (int)$u['id'], $tid]);
            logSocialModeration((int)$u['id'], 'testimonial', $tid, $verdict);
            logActivity('social_testimonial_' . $verdict, 'Testimonial #' . $tid . ' ' . $verdict, (int)$u['id']);
            flash('success', 'Testimonial ' . $verdict . '.');
        }
        redirect(APP_URL . '/dashboard/admin/approvals.php#testimonials');
    }

    // Facilitator/mentor approval
    if ($action && $userId && in_array($action, ['approve','reject'])) {
        $newStatus = $action === 'approve' ? 'approved' : 'rejected';
        try {
            db()->prepare('UPDATE users SET approval_status = ?, approval_processed_at = NOW(), approval_processed_by = ? WHERE id = ?')
                ->execute([$newStatus, (int)$u['id'], $userId]);
            $stmt2 = db()->prepare('SELECT u.email, u.first_name, u.last_name, r.slug AS role_slug FROM users u JOIN roles r ON u.role_id = r.id WHERE u.id = ?');
            $stmt2->execute([$userId]);
            $targetUser = $stmt2->fetch();
            if ($targetUser) {
                createNotification($userId, 'approval',
                    ($newStatus === 'approved' ? 'Application Approved' : 'Application Rejected'),
                    'Your ' . ucfirst($targetUser['role_slug']) . ' application was ' . $newStatus . ' by an administrator.',
                    '/dashboard/');
                sendApprovalStatusEmail($targetUser['email'], $targetUser['first_name'] . ' ' . $targetUser['last_name'], $targetUser['role_slug'], $newStatus);
                logActivity('approval_' . $action, ucfirst($action) . ' ' . $targetUser['role_slug'] . ' application for: ' . $targetUser['email'], $userId);
                flash('success', ucfirst($action) . 'd ' . $targetUser['role_slug'] . ' application for ' . e($targetUser['first_name'] . ' ' . $targetUser['last_name']));
            }
            redirect(APP_URL . '/dashboard/admin/approvals.php');
        } catch (PDOException $e) {
            error_log('Approval action error: ' . $e->getMessage());
            flash('error', 'Failed to process approval. Please try again.');
        }
    }
}
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-user-check me-2"></i>Facilitator & Mentor Approvals</h6>
    <p class="text-gray mb-0 small">Review and approve facilitator and mentor applications.</p>
  </div>
  <div class="d-flex gap-2">
    <form method="get" class="d-inline">
      <select name="role" class="form-select form-select-sm" onchange="this.form.submit()">
        <option value="">All Roles</option>
        <option value="facilitator" <?= $roleFilter === 'facilitator' ? 'selected' : '' ?>>Facilitators</option>
        <option value="mentor" <?= $roleFilter === 'mentor' ? 'selected' : '' ?>>Mentors</option>
      </select>
    </form>
    <form method="get" class="d-inline">
      <select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
        <option value="">All Status</option>
        <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
        <option value="approved" <?= $statusFilter === 'approved' ? 'selected' : '' ?>>Approved</option>
        <option value="rejected" <?= $statusFilter === 'rejected' ? 'selected' : '' ?>>Rejected</option>
      </select>
    </form>
  </div>
</div>

<?= flashHtml() ?>

<div class="card card-shadow border-0">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-list me-2"></i>Applications</h6>
  </div>
  <div class="card-body pt-0">
    <?php if ($requests): ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead class="table-light">
            <tr>
              <th>Name</th>
              <th>Email</th>
              <th>Role</th>
              <th>UR No.</th>
              <th>Phone</th>
              <th>Academic</th>
              <th>Experience</th>
              <th>Field</th>
              <th>Registered</th>
              <th>Requested</th>
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($requests as $req): ?>
              <tr>
                <td>
                  <div class="fw-600"><?= e($req['first_name'] . ' ' . $req['last_name']) ?></div>
                  <div class="small text-gray"><?= e($req['province'] ?? '') ?></div>
                </td>
                <td><?= e($req['email']) ?></td>
                <td>
                  <span class="badge bg-<?= $req['role_slug'] === 'facilitator' ? 'info' : 'warning' ?>">
                    <?= e($req['role_name']) ?>
                  </span>
                </td>
                <td>
                  <?php if ($req['role_slug'] === 'facilitator'): ?>
                    <span class="small"><?= e($req['ur_registration_number'] ?? '—') ?></span>
                  <?php else: ?>
                    <span class="text-muted small">—</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($req['role_slug'] === 'mentor'): ?>
                    <span class="small"><?= e($req['phone'] ?? '—') ?></span>
                  <?php else: ?>
                    <span class="text-muted small">—</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($req['role_slug'] === 'mentor'): ?>
                    <span class="small"><?= e($req['academic_level'] ?? '—') ?></span>
                  <?php else: ?>
                    <span class="text-muted small">—</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($req['role_slug'] === 'mentor'): ?>
                    <span class="small" title="<?= e($req['experience'] ?? '') ?>"><?= e(mb_strimwidth($req['experience'] ?? '', 0, 60, '…')) ?></span>
                  <?php else: ?>
                    <span class="text-muted small">—</span>
                  <?php endif; ?>
                </td>
                <td><?= e($req['department_name'] ?? 'N/A') ?></td>
                <td><?= formatDate($req['created_at']) ?></td>
                <td><?= formatDateTime($req['approval_requested_at']) ?></td>
                <td>
                  <span class="badge bg-<?= $req['approval_status'] === 'approved' ? 'success' : ($req['approval_status'] === 'rejected' ? 'danger' : 'warning') ?>">
                    <?= ucfirst($req['approval_status']) ?>
                  </span>
                </td>
                <td>
                  <?php if ($req['approval_status'] === 'pending'): ?>
                    <form method="post" class="d-inline">
                      <?= csrfField() ?>
                      <input type="hidden" name="user_id" value="<?= (int)$req['id'] ?>">
                      <input type="hidden" name="action" value="approve">
                      <button class="btn btn-sm btn-success" onclick="return confirm('Approve this <?= $req['role_slug'] ?> application?')">
                        <i class="fa fa-check"></i>
                      </button>
                    </form>
                    <form method="post" class="d-inline">
                      <?= csrfField() ?>
                      <input type="hidden" name="user_id" value="<?= (int)$req['id'] ?>">
                      <input type="hidden" name="action" value="reject">
                      <button class="btn btn-sm btn-danger" onclick="return confirm('Reject this <?= $req['role_slug'] ?> application?')">
                        <i class="fa fa-times"></i>
                      </button>
                    </form>
                  <?php else: ?>
                    <span class="text-gray small"><?= $req['approval_processed_at'] ? formatDateTime($req['approval_processed_at']) : '' ?></span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <p class="text-gray mb-0 py-4 text-center">No <?= $statusFilter ?: '' ?> <?= $roleFilter ?: '' ?> applications found.</p>
    <?php endif; ?>
  </div>
</div>

<!-- Social Testimonial Moderation -->
<?php
$pendingTestimonials = [];
try {
    $stmt = db()->prepare(
        'SELECT st.*, u.first_name, u.last_name, u.email
         FROM social_testimonials st
         LEFT JOIN users u ON u.id = st.user_id
         WHERE st.status = "pending"
         ORDER BY st.created_at DESC LIMIT 50'
    );
    $stmt->execute();
    $pendingTestimonials = $stmt->fetchAll();
} catch (Throwable $e) {}
?>
<?php if ($pendingTestimonials): ?>
<div class="card card-shadow border-0 mt-4" id="testimonials">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0">
      <i class="fa fa-comment-dots me-2"></i>Pending Social Testimonials
      <span class="badge bg-warning text-dark ms-2"><?= count($pendingTestimonials) ?></span>
    </h6>
  </div>
  <div class="card-body pt-0">
    <div class="table-responsive">
      <table class="table table-hover align-middle">
        <thead class="table-light">
          <tr><th>Submitted By</th><th>Display Name</th><th>Testimonial</th><th>Date</th><th>Actions</th></tr>
        </thead>
        <tbody>
          <?php foreach ($pendingTestimonials as $t): ?>
            <tr>
              <td class="small"><?= e(($t['first_name'] ?? '') . ' ' . ($t['last_name'] ?? '')) ?><br><span class="text-muted"><?= e($t['email'] ?? 'Guest') ?></span></td>
              <td class="small fw-600"><?= e($t['display_name']) ?></td>
              <td class="small"><?= e(mb_strimwidth($t['content'], 0, 120, '…')) ?></td>
              <td class="small text-gray"><?= formatDate($t['created_at']) ?></td>
              <td>
                <form method="post" class="d-inline">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="approve_testimonial">
                  <input type="hidden" name="testimonial_id" value="<?= (int)$t['id'] ?>">
                  <button class="btn btn-sm btn-success" title="Approve"><i class="fa fa-check"></i></button>
                </form>
                <form method="post" class="d-inline">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="reject_testimonial">
                  <input type="hidden" name="testimonial_id" value="<?= (int)$t['id'] ?>">
                  <button class="btn btn-sm btn-danger" title="Reject"><i class="fa fa-times"></i></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>
