<?php
/**
 * modules/courses/index.php - Course Management for Facilitators
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Course Management';

// Only facilitators and admins can access
if (!in_array($u['role_slug'], ['facilitator','super_admin','director','dept_manager'], true)) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

// Check if facilitator is approved
if ($u['role_slug'] === 'facilitator' && $u['approval_status'] !== 'approved') {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$statusFilter = sanitize($_GET['status'] ?? '');
$where = '';
$params = [];

// Facilitators only see (and manage) courses of their OWN department — the
// department is stored server-side on their account, never taken from a field.
if ($u['role_slug'] === 'facilitator') {
    $dept = facilitatorDepartmentId($u);
    if ($dept > 0) {
        $where = 'WHERE c.department_id = ' . $dept;
    } else {
        $where = 'WHERE c.facilitator_id = ' . (int)$u['id'];
    }
} else {
    $where = 'WHERE 1=1';
}

if ($statusFilter && in_array($statusFilter, ['published','unpublished'])) {
    $where .= ' AND c.is_published = ' . ($statusFilter === 'published' ? '1' : '0');
}

$stmt = db()->prepare("SELECT c.*, d.name AS department_name, u.first_name AS fac_first, u.last_name AS fac_last 
                       FROM courses c 
                       JOIN departments d ON c.department_id = d.id 
                       LEFT JOIN users u ON u.id = c.facilitator_id 
                       $where 
                       ORDER BY c.created_at DESC 
                       LIMIT 50");
$stmt->execute($params);
$courses = $stmt->fetchAll();
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-graduation-cap me-2"></i>Course Management</h6>
    <p class="text-gray mb-0 small">Create and manage your courses.</p>
  </div>
  <div class="d-flex gap-2">
    <a href="?status=" class="btn btn-sm <?= $statusFilter === '' ? 'btn-navy' : 'btn-outline-secondary' ?>">All</a>
    <a href="?status=published" class="btn btn-sm <?= $statusFilter === 'published' ? 'btn-navy' : 'btn-outline-secondary' ?>">Published</a>
    <a href="?status=unpublished" class="btn btn-sm <?= $statusFilter === 'unpublished' ? 'btn-navy' : 'btn-outline-secondary' ?>">Unpublished</a>
    <a href="<?= APP_URL ?>/modules/courses/create.php" class="btn btn-gold btn-sm"><i class="fa fa-plus me-1"></i>New Course</a>
  </div>
</div>

<div class="card card-shadow border-0">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-list me-2"></i>My Courses</h6>
  </div>
  <div class="card-body pt-0">
    <?php if ($courses): ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead class="table-light">
            <tr>
              <th>Course</th>
              <th>Department</th>
              <th>Pillar</th>
              <th>Facilitator</th>
              <th>Status</th>
              <th>Enrollments</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($courses as $course): 
              $enrollmentCount = 0;
              try {
                  $stmt = db()->prepare('SELECT COUNT(*) FROM course_enrollments WHERE course_id = ?');
                  $stmt->execute([(int)$course['id']]);
                  $enrollmentCount = (int)$stmt->fetchColumn();
              } catch (Throwable $e) {}
            ?>
              <tr>
                <td>
                  <div class="d-flex align-items-center gap-2">
                    <?php if (courseThumbnailUrl($course['thumbnail']) !== ''): ?>
                      <img src="<?= e(courseThumbnailUrl($course['thumbnail'])) ?>" alt="<?= e($course['title']) ?>" width="50" height="35" style="object-fit:cover;border-radius:4px;">
                    <?php else: ?>
                      <div class="bg-light d-flex align-items-center justify-content-center" style="width:50px;height:35px;border-radius:4px;">
                        <i class="fa fa-book text-gray"></i>
                      </div>
                    <?php endif; ?>
                    <div>
                      <div class="fw-600"><?= e($course['title']) ?></div>
                      <div class="small text-gray"><?= e(mb_strimwidth(trim(strip_tags((string)$course['description'])), 0, 50, '…')) ?></div>
                    </div>
                  </div>
                </td>
                <td><?= e($course['department_name']) ?></td>
                <td><span class="badge <?= pillarBadgeClass($course['pillar']) ?>"><?= pillarLabel($course['pillar']) ?></span></td>
                <td><?= e($course['fac_first'] . ' ' . $course['fac_last']) ?></td>
                <td>
                  <span class="badge bg-<?= $course['is_published'] ? 'success' : 'secondary' ?>">
                    <?= $course['is_published'] ? 'Published' : 'Draft' ?>
                  </span>
                </td>
                <td><?= $enrollmentCount ?></td>
                <td>
                  <div class="btn-group">
                    <a href="<?= APP_URL ?>/modules/courses/edit.php?id=<?= $course['id'] ?>" class="btn btn-sm btn-outline-primary">
                      <i class="fa fa-edit"></i>
                    </a>
                    <a href="<?= APP_URL ?>/modules/courses/tests.php?id=<?= $course['id'] ?>" class="btn btn-sm btn-outline-secondary">
                      <i class="fa fa-clipboard-list"></i>
                    </a>
                    <a href="<?= APP_URL ?>/modules/courses/view.php?id=<?= $course['id'] ?>" class="btn btn-sm btn-outline-info">
                      <i class="fa fa-eye"></i>
                    </a>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <p class="text-gray mb-0 py-4 text-center">No courses found. <a href="<?= APP_URL ?>/modules/courses/create.php">Create your first course</a>.</p>
    <?php endif; ?>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>