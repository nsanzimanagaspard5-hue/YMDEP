<?php
/**
 * modules/courses/edit.php - Edit Course, Modules, Topics/Lessons & Materials
 */
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/attendance.php';
require_once __DIR__ . '/../../includes/tinmce.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Edit Course';

$courseId = (int)($_POST['course_id'] ?? $_GET['id'] ?? 0);
if (!$courseId) {
    redirect(APP_URL . '/modules/courses/index.php');
}

// Get course details — use LEFT JOIN so we never crash if department row is missing
$stmt = db()->prepare(
    'SELECT c.*, COALESCE(d.name, "") AS department_name FROM courses c LEFT JOIN departments d ON c.department_id = d.id WHERE c.id = ?'
);
$stmt->execute([$courseId]);
$course = $stmt->fetch();

if (!$course) {
    flash('error', 'Course not found.');
    redirect(APP_URL . '/modules/courses/index.php');
}

// Department isolation: an approved facilitator may only edit courses of their
// OWN department; admins manage everything. Mentors/participants may not.
if (!isAdmin() && !canManageCourse($course, $u)) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

ensureResourceProtectionSchema();

$errors = [];
$old = [
    'title'            => (string)($course['title'] ?? ''),
    'description'      => (string)($course['description'] ?? ''),
    'pillar'           => (string)($course['pillar'] ?? 'digital_literacy'),
    'department_id'    => (int)($course['department_id'] ?? 0),
    'module_id'        => (int)($course['module_id'] ?? 0),
    'content'          => (string)($course['content'] ?? ''),
    'enrollment_limit' => $course['enrollment_limit'] !== null ? (string)$course['enrollment_limit'] : '',
];

$departments = [];
try {
    $stmt = db()->query('SELECT id, name, pillar FROM departments WHERE pillar != "general" ORDER BY pillar, name');
    $departments = $stmt->fetchAll();
} catch (Throwable $e) {}

/** Validate optional video path or HTTPS URL for a lesson. */
function yeiNormalizeLessonVideoUrl(string $raw): string {
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (str_starts_with($raw, '/uploads/') || str_starts_with($raw, 'uploads/')) {
        $norm = '/' . ltrim($raw, '/');
        return str_contains($norm, '..') ? '' : $norm;
    }
    return safeExternalUrl($raw);
}

$allowedVideoExts = ['mp4', 'webm', 'mov', 'm4v', 'ogg'];
$allowedVideoMime = [
    'video/mp4', 'video/webm', 'video/quicktime', 'video/x-m4v', 'video/ogg', 'application/ogg',
];

// Handle all POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = sanitize($_POST['action'] ?? '');

    // ── UPDATE COURSE CONTENT ─────────────────────────────────────
    if ($action === 'update') {
        $old['title']       = sanitize($_POST['title'] ?? '');
        $old['description'] = ymdep_tinmce_sanitize($_POST['description'] ?? '');
        $old['content']     = ymdep_tinmce_sanitize($_POST['content'] ?? '');
        $old['pillar']      = sanitize($_POST['pillar'] ?? $course['pillar']);
        $old['department_id'] = (int)($_POST['department_id'] ?? $course['department_id']);
        $rawLimit = trim((string)($_POST['enrollment_limit'] ?? ''));
        $old['enrollment_limit'] = $rawLimit;
        $enrollmentLimit = ($rawLimit !== '' && ctype_digit($rawLimit) && (int)$rawLimit > 0) ? (int)$rawLimit : null;

        // Department isolation: a facilitator may only stay inside their own department & pillar
        if (!isAdmin()) {
            $facDept = facilitatorDepartmentId($u);
            if ($facDept > 0) {
                $old['department_id'] = $facDept;
                foreach ($departments as $d) {
                    if ((int)$d['id'] === $facDept && !empty($d['pillar'])) {
                        $old['pillar'] = (string)$d['pillar'];
                        break;
                    }
                }
            }
        }
        if (!in_array($old['pillar'], ['digital_literacy', 'mental_health', 'financial_literacy'], true)) {
            $old['pillar'] = (string)$course['pillar'];
        }

        if (mb_strlen($old['title']) < 5) {
            $errors[] = 'Course title must be at least 5 characters.';
        }

        if (!$errors) {
            try {
                db()->prepare(
                    'UPDATE courses SET title = ?, description = ?, pillar = ?, department_id = ?, content = ?, enrollment_limit = ?, updated_at = NOW() WHERE id = ?'
                )->execute([
                    $old['title'],
                    $old['description'] ?: null,
                    $old['pillar'],
                    $old['department_id'],
                    $old['content'],
                    $enrollmentLimit,
                    $courseId,
                ]);
                logActivity('course_update', 'Course updated: ' . $old['title'], (int)$u['id']);
                flash('success', 'Course updated successfully.');
                redirect(APP_URL . '/modules/courses/edit.php?id=' . $courseId);
            } catch (Throwable $e) {
                error_log('Course update error: ' . $e->getMessage());
                $errors[] = 'Failed to update the course. Please try again.';
            }
        }
    }

    // ── ADD MODULE ────────────────────────────────────────────────
    elseif ($action === 'add_module') {
        $mTitle = sanitize($_POST['module_title'] ?? '');
        $mSummary = trim((string)($_POST['module_summary'] ?? ''));
        $mSort = max(0, (int)($_POST['module_sort'] ?? 0));
        if (mb_strlen($mTitle) < 2) {
            $errors[] = 'Module title must be at least 2 characters.';
        } else {
            try {
                if ($mSort === 0) {
                    $ns = db()->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM course_modules WHERE course_id = ?');
                    $ns->execute([$courseId]);
                    $mSort = (int)$ns->fetchColumn();
                }
                db()->prepare(
                    'INSERT INTO course_modules (course_id, title, summary, sort_order) VALUES (?, ?, ?, ?)'
                )->execute([$courseId, $mTitle, $mSummary !== '' ? $mSummary : null, $mSort]);
                logActivity('course_module_add', 'Added module "' . $mTitle . '" to course #' . $courseId, (int)$u['id']);
                flash('success', 'Module "' . $mTitle . '" added.');
                redirect(APP_URL . '/modules/courses/edit.php?id=' . $courseId . '#curriculum');
            } catch (Throwable $e) {
                error_log('Add module error: ' . $e->getMessage());
                $errors[] = 'Could not add module.';
            }
        }
    }

    // ── UPDATE MODULE ─────────────────────────────────────────────
    elseif ($action === 'update_module') {
        $mid = (int)($_POST['module_id'] ?? 0);
        $mTitle = sanitize($_POST['module_title'] ?? '');
        $mSummary = trim((string)($_POST['module_summary'] ?? ''));
        $mSort = max(0, (int)($_POST['module_sort'] ?? 0));
        if ($mid <= 0 || mb_strlen($mTitle) < 2) {
            $errors[] = 'Valid module and title are required.';
        } else {
            try {
                db()->prepare(
                    'UPDATE course_modules SET title = ?, summary = ?, sort_order = ?, updated_at = NOW() WHERE id = ? AND course_id = ?'
                )->execute([$mTitle, $mSummary !== '' ? $mSummary : null, $mSort, $mid, $courseId]);
                flash('success', 'Module updated.');
                redirect(APP_URL . '/modules/courses/edit.php?id=' . $courseId . '#curriculum');
            } catch (Throwable $e) {
                error_log('Update module error: ' . $e->getMessage());
                $errors[] = 'Could not update module.';
            }
        }
    }

    // ── DELETE MODULE ─────────────────────────────────────────────
    elseif ($action === 'delete_module') {
        $mid = (int)($_POST['module_id'] ?? 0);
        if ($mid > 0) {
            try {
                db()->prepare('DELETE FROM course_modules WHERE id = ? AND course_id = ?')->execute([$mid, $courseId]);
                flash('success', 'Module and its topics were removed.');
                redirect(APP_URL . '/modules/courses/edit.php?id=' . $courseId . '#curriculum');
            } catch (Throwable $e) {
                error_log('Delete module error: ' . $e->getMessage());
                $errors[] = 'Could not delete module.';
            }
        }
    }

    // ── ADD TOPIC / LESSON ────────────────────────────────────────
    elseif ($action === 'add_lesson') {
        $mid = (int)($_POST['module_id'] ?? 0);
        $lTitle = sanitize($_POST['lesson_title'] ?? '');
        $lContent = ymdep_tinmce_sanitize($_POST['lesson_content'] ?? '');
        $lVideo = yeiNormalizeLessonVideoUrl((string)($_POST['lesson_video_url'] ?? ''));
        $lSort = max(0, (int)($_POST['lesson_sort'] ?? 0));

        // Verify selected module belongs to this course
        $mChk = db()->prepare('SELECT id FROM course_modules WHERE id = ? AND course_id = ?');
        $mChk->execute([$mid, $courseId]);
        if (!$mChk->fetchColumn()) {
            $errors[] = 'Please select a valid module in this course before adding a topic.';
        } elseif (mb_strlen($lTitle) < 2) {
            $errors[] = 'Topic title must be at least 2 characters.';
        } else {
            if (!empty($_FILES['lesson_video_file']['name'])) {
                $upErr = null;
                $relPath = safeUploadFile($_FILES['lesson_video_file'], 'courses', $allowedVideoExts, $allowedVideoMime, $upErr);
                if ($relPath === null) {
                    $errors[] = 'Topic video upload failed: ' . ($upErr ?: 'Unknown error.');
                } else {
                    $lVideo = '/uploads/' . $relPath;
                }
            }
        }

        if (!$errors) {
            try {
                if ($lSort === 0) {
                    $ns = db()->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM course_lessons WHERE course_id = ? AND module_id = ?');
                    $ns->execute([$courseId, $mid]);
                    $lSort = (int)$ns->fetchColumn();
                }
                db()->prepare(
                    'INSERT INTO course_lessons (course_id, module_id, title, content, video_url, sort_order) VALUES (?, ?, ?, ?, ?, ?)'
                )->execute([$courseId, $mid, $lTitle, $lContent !== '' ? $lContent : null, $lVideo !== '' ? $lVideo : null, $lSort]);
                logActivity('course_lesson_add', 'Added topic "' . $lTitle . '" to course #' . $courseId, (int)$u['id']);
                flash('success', 'Topic "' . $lTitle . '" added.');
                redirect(APP_URL . '/modules/courses/edit.php?id=' . $courseId . '#curriculum');
            } catch (Throwable $e) {
                error_log('Add lesson error: ' . $e->getMessage());
                $errors[] = 'Could not save topic.';
            }
        }
    }

    // ── UPDATE TOPIC / LESSON ─────────────────────────────────────
    elseif ($action === 'update_lesson') {
        $lid = (int)($_POST['lesson_id'] ?? 0);
        $mid = (int)($_POST['module_id'] ?? 0);
        $lTitle = sanitize($_POST['lesson_title'] ?? '');
        $lContent = ymdep_tinmce_sanitize($_POST['lesson_content'] ?? '');
        $lVideo = yeiNormalizeLessonVideoUrl((string)($_POST['lesson_video_url'] ?? ''));
        $lSort = max(0, (int)($_POST['lesson_sort'] ?? 0));

        $mChk = db()->prepare('SELECT id FROM course_modules WHERE id = ? AND course_id = ?');
        $mChk->execute([$mid, $courseId]);
        if ($lid <= 0 || !$mChk->fetchColumn() || mb_strlen($lTitle) < 2) {
            $errors[] = 'Valid topic, module, and title are required.';
        } else {
            if (!empty($_FILES['lesson_video_file']['name'])) {
                $upErr = null;
                $relPath = safeUploadFile($_FILES['lesson_video_file'], 'courses', $allowedVideoExts, $allowedVideoMime, $upErr);
                if ($relPath === null) {
                    $errors[] = 'Topic video upload failed: ' . ($upErr ?: 'Unknown error.');
                } else {
                    $lVideo = '/uploads/' . $relPath;
                }
            }
        }

        if (!$errors) {
            try {
                db()->prepare(
                    'UPDATE course_lessons SET module_id = ?, title = ?, content = ?, video_url = ?, sort_order = ?, updated_at = NOW() WHERE id = ? AND course_id = ?'
                )->execute([$mid, $lTitle, $lContent !== '' ? $lContent : null, $lVideo !== '' ? $lVideo : null, $lSort, $lid, $courseId]);
                flash('success', 'Topic updated.');
                redirect(APP_URL . '/modules/courses/edit.php?id=' . $courseId . '#curriculum');
            } catch (Throwable $e) {
                error_log('Update lesson error: ' . $e->getMessage());
                $errors[] = 'Could not update topic.';
            }
        }
    }

    // ── DELETE TOPIC / LESSON ─────────────────────────────────────
    elseif ($action === 'delete_lesson') {
        $lid = (int)($_POST['lesson_id'] ?? 0);
        if ($lid > 0) {
            try {
                db()->prepare('DELETE FROM course_lessons WHERE id = ? AND course_id = ?')->execute([$lid, $courseId]);
                flash('success', 'Topic removed.');
                redirect(APP_URL . '/modules/courses/edit.php?id=' . $courseId . '#curriculum');
            } catch (Throwable $e) {
                error_log('Delete lesson error: ' . $e->getMessage());
                $errors[] = 'Could not delete topic.';
            }
        }
    }

    // ── ADD COURSE MATERIAL ───────────────────────────────────────
    elseif ($action === 'add_material') {
        $matTitle = sanitize($_POST['material_title'] ?? '');
        $matDesc  = sanitize($_POST['material_description'] ?? '');
        $matUrl   = safeExternalUrl((string)($_POST['material_external_url'] ?? ''));
        $isProt   = !empty($_POST['is_protected']) ? 1 : 0;

        if (mb_strlen($matTitle) < 2) {
            $errors[] = 'Material title must be at least 2 characters.';
        } else {
            $filePath = null;
            $fileSize = null;
            $resType  = 'link';

            if (!empty($_FILES['material_file']['name'])) {
                $mt = learningMaterialTypes();
                $upErr = null;
                $relPath = safeUploadFile($_FILES['material_file'], 'courses', $mt['ext'], $mt['mime'], $upErr);
                if ($relPath === null) {
                    $errors[] = $upErr ?: 'Could not upload learning material.';
                } else {
                    $filePath = $relPath;
                    $fileSize = (int)($_FILES['material_file']['size'] ?? 0);
                    $ext = strtolower(pathinfo((string)$_FILES['material_file']['name'], PATHINFO_EXTENSION));
                    $resType = extensionToResourceType($ext);
                }
            } elseif ($matUrl === '') {
                $errors[] = 'Please upload a file or provide an HTTPS/HTTP material link.';
            }

            if (!$errors) {
                try {
                    db()->prepare(
                        'INSERT INTO resources
                         (course_id, uploader_id, pillar, department_id, title, description, resource_type, file_path, external_url, file_size, is_public, is_protected, approval_status)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, "approved")'
                    )->execute([
                        $courseId,
                        (int)$u['id'],
                        (string)$course['pillar'],
                        !empty($course['department_id']) ? (int)$course['department_id'] : null,
                        $matTitle,
                        $matDesc !== '' ? $matDesc : null,
                        $resType,
                        $filePath,
                        $matUrl !== '' ? $matUrl : null,
                        $fileSize,
                        $isProt,
                    ]);
                    flash('success', 'Learning material added to course.');
                    redirect(APP_URL . '/modules/courses/edit.php?id=' . $courseId . '#materials');
                } catch (Throwable $e) {
                    error_log('Add course material error: ' . $e->getMessage());
                    $errors[] = 'Could not save learning material.';
                }
            }
        }
    }

    // ── DELETE COURSE MATERIAL ────────────────────────────────────
    elseif ($action === 'delete_material') {
        $rid = (int)($_POST['resource_id'] ?? 0);
        if ($rid > 0) {
            try {
                db()->prepare('DELETE FROM resources WHERE id = ? AND course_id = ?')->execute([$rid, $courseId]);
                flash('success', 'Course material removed.');
                redirect(APP_URL . '/modules/courses/edit.php?id=' . $courseId . '#materials');
            } catch (Throwable $e) {
                error_log('Delete course material error: ' . $e->getMessage());
                $errors[] = 'Could not remove material.';
            }
        }
    }

    // ── DELETE COURSE ─────────────────────────────────────────────
    elseif ($action === 'delete') {
        try {
            db()->prepare('DELETE FROM courses WHERE id = ?')->execute([$courseId]);
            logActivity('course_deleted', 'Course deleted: ' . $course['title'], $courseId);
            flash('success', 'Course deleted successfully.');
            redirect(APP_URL . '/modules/courses/index.php');
        } catch (PDOException $e) {
            error_log('Course deletion error: ' . $e->getMessage());
            flash('error', 'Failed to delete course. Please try again.');
        }
    }
}

$modules   = getCourseModules($courseId);
$lessons   = getCourseLessons($courseId);
$materials = getCourseMaterials($courseId);
$lessonsByModule = [];
foreach ($lessons as $ls) {
    $lessonsByModule[(int)$ls['module_id']][] = $ls;
}

$editLessonId = (int)($_GET['edit_lesson'] ?? 0);
$editingLesson = null;
if ($editLessonId > 0) {
    foreach ($lessons as $ls) {
        if ((int)$ls['id'] === $editLessonId) {
            $editingLesson = $ls;
            break;
        }
    }
}
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div>
    <h5 class="fw-700 text-navy mb-0"><i class="fa fa-edit me-2"></i><?= e($course['title']) ?></h5>
    <div class="small text-gray">
      <?= pillarLabel($course['pillar']) ?>
      <?= !empty($course['department_name']) ? ' · ' . e($course['department_name']) : '' ?>
      · <?= count($modules) ?> module(s) · <?= count($lessons) ?> topic(s)
    </div>
  </div>
  <div class="d-flex flex-wrap gap-2">
    <a class="btn btn-sm btn-outline-secondary" href="<?= APP_URL ?>/modules/courses/index.php"><i class="fa fa-arrow-left me-1"></i>Courses</a>
    <a class="btn btn-sm btn-outline-primary" href="<?= APP_URL ?>/modules/courses/view.php?id=<?= $courseId ?>"><i class="fa fa-eye me-1"></i>Preview</a>
    <a class="btn btn-sm btn-outline-success" href="<?= APP_URL ?>/modules/courses/learn.php?course_id=<?= $courseId ?>"><i class="fa fa-book-open me-1"></i>Learn View</a>
    <a class="btn btn-sm btn-navy" href="<?= APP_URL ?>/modules/courses/tests.php?id=<?= $courseId ?>"><i class="fa fa-clipboard-check me-1"></i>Manage Tests</a>
  </div>
</div>

<?php foreach ($errors as $err): ?>
  <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($err) ?></div>
<?php endforeach; ?>

<div class="card card-shadow border-0 mb-4" style="max-width:960px;">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-sliders me-2"></i>Course Overview &amp; Settings</h6>
  </div>
  <div class="card-body">
    <form method="post" action="<?= APP_URL ?>/modules/courses/edit.php?id=<?= $courseId ?>" novalidate>
      <?= csrfField() ?>
      <input type="hidden" name="action" value="update">
      <input type="hidden" name="course_id" value="<?= $courseId ?>">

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
          <select class="form-select" name="pillar" <?= !isAdmin() ? 'disabled' : '' ?>>
            <?php foreach (['digital_literacy', 'mental_health', 'financial_literacy'] as $k): ?>
              <option value="<?= $k ?>" <?= $old['pillar'] === $k ? 'selected' : '' ?>>
                <?= pillarLabel($k) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <?php if (!isAdmin()): ?>
            <input type="hidden" name="pillar" value="<?= e($old['pillar']) ?>">
          <?php endif; ?>
        </div>
        <div class="col-md-6">
          <label class="form-label">Department *</label>
          <select class="form-select" name="department_id" <?= !isAdmin() ? 'disabled' : '' ?>>
            <option value="">Select department</option>
            <?php foreach ($departments as $dept): ?>
              <option value="<?= $dept['id'] ?>" <?= $old['department_id'] == $dept['id'] ? 'selected' : '' ?>>
                <?= e($dept['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <?php if (!isAdmin()): ?>
            <input type="hidden" name="department_id" value="<?= (int)$old['department_id'] ?>">
            <div class="form-text">Course department is locked to your assigned department.</div>
          <?php endif; ?>
        </div>
        <div class="col-12">
          <label class="form-label">Course Syllabus / Overview Content</label>
          <textarea class="form-control tinmce" name="content" data-upload-subdir="courses" rows="8"><?= e($old['content'] ?? '') ?></textarea>
          <p class="text-gray small mb-0">Supports rich text, images, and local or embedded videos via Insert &rarr; Media.</p>
        </div>
        <div class="col-md-6">
          <label class="form-label">Enrollment Limit</label>
          <input class="form-control" type="number" name="enrollment_limit" value="<?= e($old['enrollment_limit']) ?>" min="1" placeholder="Leave blank for unlimited">
        </div>
        <div class="col-12 mt-3 d-flex flex-wrap gap-2">
          <button class="btn btn-navy" type="submit"><i class="fa fa-save me-2"></i>Save Course Overview</button>
          <a class="btn btn-outline-secondary" href="<?= APP_URL ?>/modules/courses/index.php">Back to Courses</a>
        </div>
      </div>
    </form>
  </div>
</div>

<!-- ── CURRICULUM: MODULES & TOPICS/LESSONS ───────────────────────────────── -->
<div class="card card-shadow border-0 mb-4" id="curriculum" style="max-width:960px;">
  <div class="card-header bg-white border-0 pt-3 d-flex justify-content-between align-items-center">
    <div>
      <h6 class="fw-600 text-navy mb-0"><i class="fa fa-layer-group me-2"></i>Curriculum Modules &amp; Topics (Lessons)</h6>
      <div class="small text-gray">Organize structured learning topics. Learners must finish the Pre-Test first, complete every topic, and then unlock the Post-Test.</div>
    </div>
  </div>
  <div class="card-body">
    <!-- Add Module Form -->
    <form method="post" action="<?= APP_URL ?>/modules/courses/edit.php?id=<?= $courseId ?>#curriculum" class="border rounded-3 p-3 bg-light mb-4">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="add_module">
      <input type="hidden" name="course_id" value="<?= $courseId ?>">
      <h6 class="fw-600 small text-navy mb-2"><i class="fa fa-folder-plus me-1"></i>Add Module</h6>
      <div class="row g-2 align-items-end">
        <div class="col-md-5">
          <label class="form-label small mb-1">Module Title *</label>
          <input class="form-control form-control-sm" type="text" name="module_title" required maxlength="200" placeholder="e.g., Module 1: Foundations">
        </div>
        <div class="col-md-4">
          <label class="form-label small mb-1">Summary (optional)</label>
          <input class="form-control form-control-sm" type="text" name="module_summary" placeholder="Brief summary">
        </div>
        <div class="col-md-1">
          <label class="form-label small mb-1">Order</label>
          <input class="form-control form-control-sm" type="number" name="module_sort" min="0" value="<?= count($modules) + 1 ?>">
        </div>
        <div class="col-md-2">
          <button class="btn btn-sm btn-navy w-100" type="submit"><i class="fa fa-plus me-1"></i>Add Module</button>
        </div>
      </div>
    </form>

    <?php if ($modules): ?>
      <?php foreach ($modules as $mod):
        $mid = (int)$mod['id'];
        $modLessons = $lessonsByModule[$mid] ?? [];
      ?>
        <div class="border rounded-3 p-3 mb-3">
          <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
            <div>
              <span class="badge bg-primary-subtle text-primary me-1">#<?= (int)$mod['sort_order'] ?></span>
              <strong class="text-navy"><?= e($mod['title']) ?></strong>
              <?php if (!empty($mod['summary'])): ?>
                <div class="small text-gray mt-1"><?= e($mod['summary']) ?></div>
              <?php endif; ?>
            </div>
            <div class="d-flex gap-2">
              <button class="btn btn-xs btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#editMod<?= $mid ?>">Edit Module</button>
              <form method="post" action="<?= APP_URL ?>/modules/courses/edit.php?id=<?= $courseId ?>#curriculum" onsubmit="return confirm('Delete this module and all topics inside it?');" class="d-inline">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete_module">
                <input type="hidden" name="course_id" value="<?= $courseId ?>">
                <input type="hidden" name="module_id" value="<?= $mid ?>">
                <button class="btn btn-xs btn-outline-danger" type="submit"><i class="fa fa-trash"></i></button>
              </form>
            </div>
          </div>

          <div class="collapse mb-3" id="editMod<?= $mid ?>">
            <form method="post" action="<?= APP_URL ?>/modules/courses/edit.php?id=<?= $courseId ?>#curriculum" class="bg-light rounded p-2">
              <?= csrfField() ?>
              <input type="hidden" name="action" value="update_module">
              <input type="hidden" name="course_id" value="<?= $courseId ?>">
              <input type="hidden" name="module_id" value="<?= $mid ?>">
              <div class="row g-2">
                <div class="col-md-5"><input class="form-control form-control-sm" type="text" name="module_title" value="<?= e($mod['title']) ?>" required></div>
                <div class="col-md-4"><input class="form-control form-control-sm" type="text" name="module_summary" value="<?= e($mod['summary'] ?? '') ?>" placeholder="Summary"></div>
                <div class="col-md-1"><input class="form-control form-control-sm" type="number" name="module_sort" value="<?= (int)$mod['sort_order'] ?>" min="0"></div>
                <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit">Save</button></div>
              </div>
            </form>
          </div>

          <?php if ($modLessons): ?>
            <ul class="list-group list-group-flush mb-2">
              <?php foreach ($modLessons as $ls): ?>
                <li class="list-group-item px-0 py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                  <div>
                    <span class="badge bg-light text-dark border me-1"><?= (int)$ls['sort_order'] ?></span>
                    <span class="fw-600"><?= e($ls['title']) ?></span>
                    <?php if (!empty($ls['video_url'])): ?>
                      <span class="badge bg-info-subtle text-info ms-1"><i class="fa fa-video me-1"></i>Video</span>
                    <?php endif; ?>
                  </div>
                  <div class="d-flex gap-2">
                    <a class="btn btn-xs btn-outline-primary" href="<?= APP_URL ?>/modules/courses/edit.php?id=<?= $courseId ?>&edit_lesson=<?= (int)$ls['id'] ?>#topic-editor">Edit Topic</a>
                    <form method="post" action="<?= APP_URL ?>/modules/courses/edit.php?id=<?= $courseId ?>#curriculum" onsubmit="return confirm('Delete this topic?');" class="d-inline">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="delete_lesson">
                      <input type="hidden" name="course_id" value="<?= $courseId ?>">
                      <input type="hidden" name="lesson_id" value="<?= (int)$ls['id'] ?>">
                      <button class="btn btn-xs btn-outline-danger" type="submit"><i class="fa fa-trash"></i></button>
                    </form>
                  </div>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php else: ?>
            <div class="small text-muted fst-italic">No topics in this module yet.</div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>

      <!-- Add / Edit Topic Form -->
      <div class="border rounded-3 p-3 bg-white mt-3" id="topic-editor">
        <h6 class="fw-600 text-navy mb-3">
          <i class="fa fa-book-medical me-1"></i>
          <?= $editingLesson ? 'Edit Topic: ' . e($editingLesson['title']) : 'Add New Topic / Lesson' ?>
        </h6>
        <form method="post" enctype="multipart/form-data" action="<?= APP_URL ?>/modules/courses/edit.php?id=<?= $courseId ?>#curriculum">
          <?= csrfField() ?>
          <input type="hidden" name="course_id" value="<?= $courseId ?>">
          <?php if ($editingLesson): ?>
            <input type="hidden" name="action" value="update_lesson">
            <input type="hidden" name="lesson_id" value="<?= (int)$editingLesson['id'] ?>">
          <?php else: ?>
            <input type="hidden" name="action" value="add_lesson">
          <?php endif; ?>

          <div class="row g-3">
            <div class="col-md-5">
              <label class="form-label small fw-600">Module *</label>
              <select class="form-select" name="module_id" required>
                <?php foreach ($modules as $mOpt): ?>
                  <option value="<?= (int)$mOpt['id'] ?>" <?= ($editingLesson && (int)$editingLesson['module_id'] === (int)$mOpt['id']) ? 'selected' : '' ?>>
                    <?= e($mOpt['title']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-5">
              <label class="form-label small fw-600">Topic Title *</label>
              <input class="form-control" type="text" name="lesson_title" required maxlength="200" value="<?= e($editingLesson['title'] ?? '') ?>" placeholder="e.g., Understanding Phishing Attacks">
            </div>
            <div class="col-md-2">
              <label class="form-label small fw-600">Order</label>
              <input class="form-control" type="number" name="lesson_sort" min="0" value="<?= $editingLesson ? (int)$editingLesson['sort_order'] : (count($lessons) + 1) ?>">
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-600">Video URL (YouTube, Vimeo, MP4/WebM link, or uploaded path)</label>
              <input class="form-control" type="text" name="lesson_video_url" value="<?= e($editingLesson['video_url'] ?? '') ?>" placeholder="https://... or leave blank when uploading below">
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-600">Or Upload Local Topic Video (MP4, WebM, MOV, up to <?= e(effectiveUploadLimitLabel()) ?>)</label>
              <input class="form-control" type="file" name="lesson_video_file" accept=".mp4,.webm,.mov,.m4v,.ogg,video/*">
            </div>
            <div class="col-12">
              <label class="form-label small fw-600">Topic Content</label>
              <textarea class="form-control tinmce" name="lesson_content" data-upload-subdir="courses" rows="8"><?= e($editingLesson['content'] ?? '') ?></textarea>
            </div>
            <div class="col-12 d-flex gap-2">
              <button class="btn btn-navy" type="submit">
                <i class="fa fa-save me-1"></i><?= $editingLesson ? 'Update Topic' : 'Add Topic' ?>
              </button>
              <?php if ($editingLesson): ?>
                <a class="btn btn-outline-secondary" href="<?= APP_URL ?>/modules/courses/edit.php?id=<?= $courseId ?>#curriculum">Cancel Edit</a>
              <?php endif; ?>
            </div>
          </div>
        </form>
      </div>
    <?php else: ?>
      <div class="alert alert-info small mb-0"><i class="fa fa-info-circle me-1"></i>Add at least one module above before creating topics.</div>
    <?php endif; ?>
  </div>
</div>

<!-- ── COURSE LEARNING MATERIALS ──────────────────────────────────────────── -->
<div class="card card-shadow border-0 mb-4" id="materials" style="max-width:960px;">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-file-arrow-up me-2"></i>Course Learning Materials &amp; Attachments</h6>
  </div>
  <div class="card-body">
    <form method="post" enctype="multipart/form-data" action="<?= APP_URL ?>/modules/courses/edit.php?id=<?= $courseId ?>#materials" class="border rounded-3 p-3 bg-light mb-3">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="add_material">
      <input type="hidden" name="course_id" value="<?= $courseId ?>">
      <div class="row g-2">
        <div class="col-md-4">
          <label class="form-label small mb-1">Material Title *</label>
          <input class="form-control form-control-sm" type="text" name="material_title" required maxlength="200" placeholder="e.g., Week 1 Workbook">
        </div>
        <div class="col-md-4">
          <label class="form-label small mb-1">Upload File (max <?= e(effectiveUploadLimitLabel()) ?>)</label>
          <input class="form-control form-control-sm" type="file" name="material_file">
        </div>
        <div class="col-md-4">
          <label class="form-label small mb-1">Or External HTTPS Link</label>
          <input class="form-control form-control-sm" type="url" name="material_external_url" placeholder="https://...">
        </div>
        <div class="col-md-8">
          <input class="form-control form-control-sm" type="text" name="material_description" placeholder="Optional description">
        </div>
        <div class="col-md-2 d-flex align-items-center">
          <div class="form-check small mb-0">
            <input class="form-check-input" type="checkbox" name="is_protected" value="1" id="matProt">
            <label class="form-check-label" for="matProt">Enrolled only</label>
          </div>
        </div>
        <div class="col-md-2">
          <button class="btn btn-sm btn-navy w-100" type="submit"><i class="fa fa-plus me-1"></i>Attach</button>
        </div>
      </div>
    </form>

    <?php if ($materials): ?>
      <div class="list-group list-group-flush">
        <?php foreach ($materials as $m):
          [$mLabel, $mIcon, $mColor] = materialTypeMeta((string)($m['resource_type'] ?? 'other'));
        ?>
          <div class="list-group-item px-0 d-flex justify-content-between align-items-center gap-2">
            <div>
              <i class="fa <?= e($mIcon) ?> me-2" style="color:<?= e($mColor) ?>;"></i>
              <strong><?= e($m['title']) ?></strong>
              <span class="badge bg-light text-dark border ms-1"><?= e($mLabel) ?></span>
              <?php if (!empty($m['is_protected'])): ?>
                <span class="badge bg-warning-subtle text-warning ms-1">Protected</span>
              <?php endif; ?>
            </div>
            <form method="post" action="<?= APP_URL ?>/modules/courses/edit.php?id=<?= $courseId ?>#materials" onsubmit="return confirm('Remove this material?');">
              <?= csrfField() ?>
              <input type="hidden" name="action" value="delete_material">
              <input type="hidden" name="course_id" value="<?= $courseId ?>">
              <input type="hidden" name="resource_id" value="<?= (int)$m['id'] ?>">
              <button class="btn btn-xs btn-outline-danger" type="submit"><i class="fa fa-trash"></i></button>
            </form>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="small text-muted">No attached learning materials yet.</div>
    <?php endif; ?>
  </div>
</div>

<div class="card card-shadow border-0" style="max-width:960px;">
  <div class="card-body d-flex justify-content-between align-items-center">
    <div class="small text-gray">Danger Zone: permanently delete this course and its curriculum.</div>
    <form method="post" action="<?= APP_URL ?>/modules/courses/edit.php?id=<?= $courseId ?>" onsubmit="return confirm('Are you sure you want to DELETE this course? This cannot be undone.');">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="delete">
      <input type="hidden" name="course_id" value="<?= $courseId ?>">
      <button class="btn btn-sm btn-outline-danger" type="submit"><i class="fa fa-trash me-1"></i>Delete Course</button>
    </form>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>
