<?php
/**
 * modules/courses/create.php - Create New Course
 */
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/tinmce.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Create Course';

// Only facilitators and admins can create courses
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

$errors = [];
$old = [
    'title' => '',
    'description' => '',
    'pillar' => 'digital_literacy',
    'department_id' => '',
    'module_id' => '',
    'content' => '',
    'enrollment_limit' => ''
];

// Get departments
$departments = [];
try {
    $stmt = db()->query('SELECT id, name, pillar FROM departments WHERE pillar != "general" ORDER BY pillar, name');
    $departments = $stmt->fetchAll();
} catch (Throwable $e) {}

$isAdminUser = in_array((string)$u['role_slug'], ['super_admin', 'director', 'dept_manager'], true);
$facDeptId = $isAdminUser ? 0 : facilitatorDepartmentId($u);
if (!$isAdminUser && $facDeptId > 0) {
    $old['department_id'] = $facDeptId;
    foreach ($departments as $d) {
        if ((int)$d['id'] === $facDeptId && !empty($d['pillar'])) {
            $old['pillar'] = (string)$d['pillar'];
            break;
        }
    }
}

 // Get program modules
 $programModules = getProgramModules();

 if ($_SERVER['REQUEST_METHOD'] === 'POST') {
     verifyCsrf();
     
     $old['title'] = sanitize($_POST['title'] ?? '');
     $old['description'] = ymdep_tinmce_sanitize($_POST['description'] ?? '');
     $old['pillar'] = sanitize($_POST['pillar'] ?? 'digital_literacy');
     $old['department_id'] = (int)($_POST['department_id'] ?? 0);
     $old['module_id'] = (int)($_POST['module_id'] ?? 0);
     // TinyMCE stores formatted HTML — sanitize before saving to DB
     $old['content'] = ymdep_tinmce_sanitize($_POST['content'] ?? '');
     $old['enrollment_limit'] = sanitize($_POST['enrollment_limit'] ?? '');
     
     if (mb_strlen($old['title']) < 5) {
         $errors[] = 'Course title must be at least 5 characters.';
     }
     
     if (mb_strlen($old['description']) < 10) {
         $errors[] = 'Course description must be at least 10 characters.';
     }
     
     if (!$old['department_id']) {
         $errors[] = 'Please select a department.';
     }

     // DEPARTMENT ISOLATION: a facilitator may only create courses inside the
     // department stored on their own account — neither department nor program
     // pillar may be spoofed from a browser field.
     if ($u['role_slug'] === 'facilitator') {
         $ownDept = facilitatorDepartmentId($u);
         if ($ownDept <= 0) {
             $errors[] = 'Your account is not linked to a department yet, so you cannot create a course.';
         } elseif ((int)$old['department_id'] !== $ownDept) {
             $errors[] = 'You can only create courses for your own department.';
         } else {
             foreach ($departments as $d) {
                 if ((int)$d['id'] === $ownDept && !empty($d['pillar'])) {
                     $old['pillar'] = (string)$d['pillar'];
                     break;
                 }
             }
         }
     }

     if (!$errors) {
         try {
             db()->prepare(
                 'INSERT INTO courses (title, description, pillar, department_id, facilitator_id, content, is_published, enrollment_limit, created_at)
                  VALUES (?, ?, ?, ?, ?, ?, 0, ?, NOW())'
             )->execute([
                 $old['title'],
                 $old['description'] ?: null,
                 $old['pillar'],
                 $old['department_id'],
                 (int)$u['id'],
                 $old['content'],
                 (int)$old['enrollment_limit']
             ]);
             logActivity('course_create', 'Course created: ' . $old['title'], (int)$u['id']);
             flash('success', 'Course created successfully.');
             redirect(APP_URL . '/modules/courses/index.php');
         } catch (Throwable $e) {
             error_log('Course create error: ' . $e->getMessage());
             $errors[] = 'Failed to save the course. Please try again.';
         }
     }
 }
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="card card-shadow border-0" style="max-width:860px;">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-plus me-2"></i>New Course</h6>
  </div>
  <div class="card-body">
    <?php foreach ($errors as $err): ?>
      <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($err) ?></div>
    <?php endforeach; ?>
    <form method="post" action="<?= $_SERVER['PHP_SELF'] ?>" novalidate>
      <?= csrfField() ?>
      <div class="row g-3">
        <div class="col-12">
          <label class="form-label">Course Title *</label>
          <input class="form-control" type="text" name="title" value="<?= e($old['title']) ?>" required maxlength="200">
        </div>
        <div class="col-12">
          <label class="form-label">Description</label>
          <textarea class="form-control tinmce" name="description" data-upload-subdir="courses" rows="3"><?= e($old['description']) ?></textarea>
        </div>
        <div class="col-md-6">
          <label class="form-label">Program *</label>
          <?php if (!$isAdminUser && $facDeptId > 0): ?>
            <select class="form-select" disabled>
              <?php foreach(['digital_literacy','mental_health','financial_literacy'] as $k): ?>
                <option value="<?= $k ?>" <?= $old['pillar'] === $k ? 'selected' : '' ?>>
                  <?= pillarLabel($k) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <input type="hidden" name="pillar" value="<?= e($old['pillar']) ?>">
            <div class="form-text">Locked to your department's program.</div>
          <?php else: ?>
            <select class="form-select" name="pillar">
              <?php foreach(['digital_literacy','mental_health','financial_literacy'] as $k): ?>
                <option value="<?= $k ?>" <?= $old['pillar'] === $k ? 'selected' : '' ?>>
                  <?= pillarLabel($k) ?>
                </option>
              <?php endforeach; ?>
            </select>
          <?php endif; ?>
        </div>
        <div class="col-md-6">
          <label class="form-label">Department *</label>
          <?php if (!$isAdminUser && $facDeptId > 0): ?>
            <select class="form-select" disabled>
              <?php foreach ($departments as $dept): ?>
                <option value="<?= $dept['id'] ?>" <?= (int)$facDeptId === (int)$dept['id'] ? 'selected' : '' ?>>
                  <?= e($dept['name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <input type="hidden" name="department_id" value="<?= (int)$facDeptId ?>">
            <div class="form-text">Locked to your assigned department.</div>
          <?php else: ?>
            <select class="form-select" name="department_id">
              <option value="">Select department</option>
              <?php foreach ($departments as $dept): ?>
                <option value="<?= $dept['id'] ?>" <?= $old['department_id'] == $dept['id'] ? 'selected' : '' ?>>
                  <?= e($dept['name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          <?php endif; ?>
        </div>
        <div class="col-12">
          <label class="form-label">Course Content *</label>
          <textarea class="form-control tinmce" name="content" data-upload-subdir="courses" rows="10"><?= e($old['content'] ?? '') ?></textarea>
          <p class="text-gray small">Use the rich-text editor toolbar above to format your content.</p>
        </div>
        <div class="col-md-6">
          <label class="form-label">Enrollment Limit (optional)</label>
          <input class="form-control" type="number" name="enrollment_limit" value="<?= e($old['enrollment_limit']) ?>" min="1">
        </div>
        <div class="col-12 mt-4">
          <button class="btn btn-navy btn-lg w-100" type="submit"><i class="fa fa-calendar-plus me-2"></i>Create Course</button>
        </div>
      </div>
    </form>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>