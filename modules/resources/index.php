<?php
/**
 * modules/resources/index.php — Manage Resources (admin, mentor, facilitator)
 * ────────────────────────────────────────────────────────────────────────────
 * Reuses the EXISTING `resources` table and the existing uploadFileSecure()
 * helper. No new upload system, no second data structure.
 *
 * WORKFLOW
 *   • Facilitator → uploads only inside THEIR OWN program
 *     (facilitator_field_id, else department_id); can never see, edit or
 *     publish another facilitator's program.
 *   • Facilitator → edits/deletes ONLY what they uploaded themselves; can never
 *     touch content written by an admin or a mentor.
 *   • Mentor / admin / director / dept manager → edit or delete ANY resource and
 *     may approve or reject anything.
 *   • A facilitator's new item is 'pending' and stays OFF the public pages until
 *     a reviewer approves it. Reviewer items publish immediately.
 *
 * SECURITY — every mutation is authorized on the SERVER from the session role
 * (contentRequireAuthor + contentCanEdit) and needs a CSRF token. Hiding a
 * button is cosmetic; the checks below are what actually protect the data.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = contentRequireAuthor();          // 403 unless an allowed author role
$dashTitle = 'Manage Resources';
ensureContentApprovalColumns();
ensureResourceProtectionSchema();   // adds resources.is_protected (defaults 0)

$isReviewer = contentIsReviewer($u);
$facDept    = contentFacilitatorDepartment($u);

// Only these values are accepted from the form — a posted field can never
// reach the SQL string.
$RESOURCE_TYPES = ['pdf','doc','docx','ppt','pptx','xls','xlsx','csv','image','video','audio','link','other'];

$errors = [];
$editId = (int)($_GET['edit'] ?? 0);
$row    = null;

// ══ MUTATIONS ══════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $target = null;
        if ($id > 0) {
            $cur = db()->prepare('SELECT * FROM resources WHERE id = ?');
            $cur->execute([$id]);
            $target = $cur->fetch();
        }
        if (!$target || !contentCanEdit($u, $target)) {
            flash('error', 'You are not allowed to delete that resource.');
        } else {
            if (!empty($target['file_path'])) @unlink(UPLOAD_PATH . 'resources/' . basename($target['file_path']));
            db()->prepare('DELETE FROM resources WHERE id = ?')->execute([$id]);
            logActivity('resource_delete', 'Deleted resource: ' . $target['title'], (int)$u['id']);
            flash('success', 'Resource deleted.');
        }
        redirect(APP_URL . '/modules/resources/index.php');
    }

    if ($action === 'review') {
        if (!$isReviewer) { flash('error', 'Only reviewers can approve or reject.'); redirect(APP_URL . '/modules/resources/index.php'); }
        $id      = (int)($_POST['id'] ?? 0);
        $verdict = ($_POST['verdict'] ?? '') === 'approved' ? 'approved' : 'rejected';
        $note    = sanitize((string)($_POST['review_note'] ?? ''));
        db()->prepare('UPDATE resources SET approval_status = ?, approved_by = ?, approved_at = NOW(),
                            review_note = ?, is_public = ? WHERE id = ?')
            ->execute([$verdict, (int)$u['id'], $note ?: null, $verdict === 'approved' ? 1 : 0, $id]);
        logActivity('resource_review', 'Resource #' . $id . ' ' . $verdict, (int)$u['id']);
        flash('success', $verdict === 'approved' ? 'Resource approved and published.' : 'Resource rejected.');
        redirect(APP_URL . '/modules/resources/index.php');
    }

    if ($action === 'save') {
        $id       = (int)($_POST['id'] ?? 0);
        $title    = sanitize((string)($_POST['title'] ?? ''));
        $desc     = sanitize((string)($_POST['description'] ?? ''));
        $pillar   = sanitize((string)($_POST['pillar'] ?? ''));
        $rtype    = sanitize((string)($_POST['resource_type'] ?? 'other'));
        $extUrl   = sanitize((string)($_POST['external_url'] ?? ''));
        $courseId = ((int)($_POST['course_id'] ?? 0)) ?: null;
        // YEI: opt-in protection. Only meaningful for a course attachment —
        // api/resource.php then requires enrolment/role before serving the file.
        // Defaults to 0 so every existing resource keeps working unchanged.
        $protect  = (isset($_POST['is_protected']) && $_POST['is_protected'] === '1') ? 1 : 0;
        if (!$courseId) $protect = 0;

        if (!in_array($pillar, ['digital_literacy','mental_health','financial_literacy'], true)) $pillar = 'digital_literacy';
        if (!in_array($rtype, $RESOURCE_TYPES, true)) $rtype = 'other';

        // A facilitator is pinned to their own program. The value comes from the
        // SESSION, never from the form, so it cannot be spoofed.
        $deptId = $facDept;
        if ($deptId === null) {
            $posted = (int)($_POST['department_id'] ?? 0);
            $deptId = $posted > 0 ? $posted : null;
        }

        if ($title === '') $errors[] = 'A title is required.';

        if ($id > 0) {
            $s = db()->prepare('SELECT * FROM resources WHERE id = ?');
            $s->execute([$id]);
            $existing = $s->fetch();
            if (!$existing || !contentCanEdit($u, $existing)) {
                flash('error', 'You are not allowed to edit that resource.');
                redirect(APP_URL . '/modules/resources/index.php');
            }
        }

        $filePath = null;
        if (isset($_FILES['file']) && ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $filePath = uploadFileSecure($_FILES['file'], 'resources', null);
            if (!$filePath) $errors[] = 'The file could not be uploaded.';
        }
        if ($filePath === null && $extUrl === '' && $id === 0) {
            $errors[] = 'Please upload a file or provide an external link.';
        }

        if (!$errors) {
            try {
                if ($id > 0) {
                    if ($isReviewer) {
                        db()->prepare('UPDATE resources SET title=?, description=?, pillar=?, resource_type=?,
                                            external_url=?, course_id=?, department_id=?, is_protected=?,
                                            file_path = COALESCE(?, file_path) WHERE id = ?')
                            ->execute([$title, $desc, $pillar, $rtype, $extUrl ?: null, $courseId, $deptId, $protect, $filePath, $id]);
                        flash('success', 'Resource updated.');
                    } else {
                        // A facilitator editing own content re-submits it for review.
                        db()->prepare('UPDATE resources SET title=?, description=?, pillar=?, resource_type=?,
                                            external_url=?, course_id=?, department_id=?, is_protected=?,
                                            file_path = COALESCE(?, file_path),
                                            approval_status = "pending", approved_by = NULL,
                                            approved_at = NULL, is_public = 0 WHERE id = ?')
                            ->execute([$title, $desc, $pillar, $rtype, $extUrl ?: null, $courseId, $deptId, $protect, $filePath, $id]);
                        flash('success', 'Resource updated and sent for review.');
                    }
                    logActivity('resource_edit', 'Updated resource: ' . $title, (int)$u['id']);
                } else {
                    $status = $isReviewer ? 'approved' : 'pending';
                    $pub    = $isReviewer ? 1 : 0;
                    $size   = (isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK)
                                ? (int)$_FILES['file']['size'] : null;
                    db()->prepare('INSERT INTO resources (uploader_id, department_id, pillar, title, description,
                                            resource_type, file_path, external_url, file_size, is_public,
                                            course_id, is_protected, approval_status, approved_by, approved_at)
                                  VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                        ->execute([(int)$u['id'], $deptId, $pillar, $title, $desc, $rtype, $filePath,
                                   $extUrl ?: null, $size, $pub, $courseId, $protect, $status,
                                   $isReviewer ? (int)$u['id'] : null, $isReviewer ? date('Y-m-d H:i:s') : null]);
                    logActivity('resource_add', 'Added resource: ' . $title, (int)$u['id']);
                    flash('success', $isReviewer ? 'Resource published.' : 'Resource submitted for review.');
                }
                redirect(APP_URL . '/modules/resources/index.php');
            } catch (Throwable $e) {
                error_log('resource save: ' . $e->getMessage());
                $errors[] = 'Could not save the resource.';
            }
        }
    }
}

// ══ LOAD LIST ══════════════════════════════════════════════════════════════
$where = []; $params = [];
if ($facDept !== null) { $where[] = 'r.department_id = ?'; $params[] = $facDept; }
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$items = [];
try {
    $stmt = db()->prepare(
        "SELECT r.*, u.first_name, u.last_name, d.name AS department_name
         FROM resources r
         JOIN users u ON u.id = r.uploader_id
         LEFT JOIN departments d ON d.id = r.department_id
         $whereSql ORDER BY r.created_at DESC LIMIT 200"
    );
    $stmt->execute($params);
    $items = $stmt->fetchAll();
} catch (Throwable $e) { error_log('resources list: ' . $e->getMessage()); }

if ($editId > 0) {
    foreach ($items as $it) if ((int)$it['id'] === $editId) { $row = $it; break; }
    if ($row && !contentCanEdit($u, $row)) { http_response_code(403); include __DIR__ . '/../../includes/403.php'; exit; }
}

$departments = [];
try { $departments = db()->query('SELECT id, name FROM departments ORDER BY name')->fetchAll(); } catch (Throwable $e) {}
$courses = [];
try {
    if ($facDept !== null) {
        $c = db()->prepare('SELECT id, title FROM courses WHERE department_id = ? ORDER BY title');
        $c->execute([$facDept]);
        $courses = $c->fetchAll();
    } else {
        $courses = db()->query('SELECT id, title FROM courses ORDER BY title')->fetchAll();
    }
} catch (Throwable $e) {}

include __DIR__ . '/../../includes/dash_header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-folder-open me-2"></i>Manage Resources</h6>
    <p class="text-gray mb-0 small">
      <?= $facDept !== null
            ? 'You can upload and manage materials for your own program only.'
            : 'You can manage every resource across YEI.' ?>
    </p>
  </div>
  <a href="<?= APP_URL ?>/pages/resources.php" class="btn btn-outline-secondary btn-sm"><i class="fa fa-eye me-1"></i>Public Resources Page</a>
</div>

<?php if (!$isReviewer): ?>
  <div class="alert alert-info small"><i class="fa fa-clock me-1"></i>
    Anything you upload stays <strong>pending</strong> and is hidden from the public pages until an
    administrator or mentor approves it.</div>
<?php endif; ?>

<?php foreach ($errors as $err): ?>
  <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="card card-shadow border-0 mb-4">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0">
      <i class="fa <?= $row ? 'fa-pen' : 'fa-plus' ?> me-2"></i><?= $row ? 'Edit Resource #' . (int)$row['id'] : 'Upload a New Resource' ?>
    </h6>
  </div>
  <div class="card-body pt-0">
    <form method="post" enctype="multipart/form-data" action="<?= APP_URL ?>/modules/resources/index.php">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= $row ? (int)$row['id'] : 0 ?>">
      <div class="row g-3">
        <div class="col-12 col-md-6">
          <label class="form-label small fw-600" for="r_title">Title *</label>
          <input class="form-control form-control-sm" id="r_title" name="title" required maxlength="200"
                 value="<?= e($row['title'] ?? '') ?>">
        </div>
        <div class="col-6 col-md-3">
          <label class="form-label small fw-600" for="r_pillar">Pillar</label>
          <select class="form-select form-select-sm" id="r_pillar" name="pillar">
            <?php foreach (['digital_literacy','mental_health','financial_literacy'] as $p): ?>
              <option value="<?= $p ?>" <?= ($row['pillar'] ?? 'digital_literacy') === $p ? 'selected' : '' ?>><?= pillarLabel($p) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-6 col-md-3">
          <label class="form-label small fw-600" for="r_type">Type</label>
          <select class="form-select form-select-sm" id="r_type" name="resource_type">
            <?php foreach ($RESOURCE_TYPES as $t): ?>
              <option value="<?= $t ?>" <?= ($row['resource_type'] ?? 'pdf') === $t ? 'selected' : '' ?>><?= strtoupper($t) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-12">
          <label class="form-label small fw-600" for="r_desc">Description</label>
          <textarea class="form-control form-control-sm" id="r_desc" name="description" rows="2"><?= e($row['description'] ?? '') ?></textarea>
        </div>
        <div class="col-12 col-md-4">
          <label class="form-label small fw-600" for="r_file">Upload file</label>
          <input class="form-control form-control-sm" type="file" id="r_file" name="file">
          <small class="text-gray">PDF, Word, Excel, CSV, PPT, images, video, audio and more.</small>
        </div>
        <div class="col-12 col-md-4">
          <label class="form-label small fw-600" for="r_url">…or an external link</label>
          <input class="form-control form-control-sm" id="r_url" name="external_url" maxlength="500"
                 value="<?= e($row['external_url'] ?? '') ?>" placeholder="https://…">
        </div>
        <div class="col-12 col-md-4">
          <?php if ($facDept !== null): ?>
            <label class="form-label small fw-600">Program</label>
            <input class="form-control form-control-sm" value="Your own program (fixed)" disabled>
          <?php else: ?>
            <label class="form-label small fw-600" for="r_dept">Program</label>
            <select class="form-select form-select-sm" id="r_dept" name="department_id">
              <option value="">— none —</option>
              <?php foreach ($departments as $d): ?>
                <option value="<?= (int)$d['id'] ?>" <?= (int)($row['department_id'] ?? 0) === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option>
              <?php endforeach; ?>
            </select>
          <?php endif; ?>
        </div>
        <div class="col-12 col-md-6">
          <label class="form-label small fw-600" for="r_course">Attach to course (optional)</label>
          <select class="form-select form-select-sm" id="r_course" name="course_id">
            <option value="">— none —</option>
            <?php foreach ($courses as $c2): ?>
              <option value="<?= (int)$c2['id'] ?>" <?= (int)($row['course_id'] ?? 0) === (int)$c2['id'] ? 'selected' : '' ?>><?= e($c2['title']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-12 col-md-6 d-flex align-items-end">
          <div class="form-check mb-1">
            <input class="form-check-input" type="checkbox" id="r_protected" name="is_protected" value="1"
                   <?= !empty($row['is_protected']) ? 'checked' : '' ?>>
            <label class="form-check-label small" for="r_protected">
              Protect this course material
            </label>
            <small class="text-gray d-block">
              Only enrolled participants of the attached course (and their
              facilitator/mentor/admin) may open the file.
            </small>
          </div>
        </div>
      </div>
      <div class="d-flex gap-2 mt-3">
        <button class="btn btn-navy btn-sm" type="submit"><i class="fa fa-save me-1"></i><?= $row ? 'Save Changes' : 'Upload Resource' ?></button>
        <?php if ($row): ?><a href="<?= APP_URL ?>/modules/resources/index.php" class="btn btn-outline-secondary btn-sm">Cancel</a><?php endif; ?>
      </div>
    </form>
  </div>
</div>

<!-- LIST -->
<div class="card card-shadow border-0">
  <div class="card-body p-0">
    <?php if (!$items): ?>
      <p class="text-gray text-center py-5 mb-0">No resources yet. Upload your first material above.</p>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light"><tr>
            <th>Resource</th><th>Program</th><th>Uploaded by</th>
            <th>Status</th><th style="width:230px;">Actions</th>
          </tr></thead>
          <tbody>
          <?php foreach ($items as $it):
            $st      = $it['approval_status'] ?? 'approved';
            $map     = ['approved'=>'success','pending'=>'warning','rejected'=>'danger','draft'=>'secondary'];
            $mayEdit = contentCanEdit($u, $it);
          ?>
            <tr>
              <td>
                <div class="fw-600"><?= e($it['title']) ?></div>
                <div class="small text-gray">
                  <?= strtoupper(e($it['resource_type'])) ?>
                  <?php if (!empty($it['file_size'])): ?> · <?= e(number_format($it['file_size'] / 1048576, 1)) ?> MB<?php endif; ?>
                </div>
              </td>
              <td class="small"><?= e($it['department_name'] ?? '—') ?></td>
              <td class="small"><?= e($it['first_name'] . ' ' . $it['last_name']) ?></td>
              <td><span class="badge bg-<?= $map[$st] ?? 'secondary' ?>"><?= e(ucfirst($st)) ?></span></td>
              <td>
                <div class="btn-group btn-group-sm">
                  <?php if ($mayEdit): ?>
                    <a href="?edit=<?= (int)$it['id'] ?>" class="btn btn-outline-primary" title="Edit"><i class="fa fa-pen"></i></a>
                    <form method="post" class="d-inline" onsubmit="return confirm('Delete this resource?');">
                      <?= csrfField() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$it['id'] ?>">
                      <button class="btn btn-outline-danger" type="submit" title="Delete"><i class="fa fa-trash"></i></button>
                    </form>
                  <?php endif; ?>
                  <?php if ($isReviewer && $st !== 'approved'): ?>
                    <form method="post" class="d-inline">
                      <?= csrfField() ?><input type="hidden" name="action" value="review"><input type="hidden" name="id" value="<?= (int)$it['id'] ?>"><input type="hidden" name="verdict" value="approved">
                      <button class="btn btn-outline-success" type="submit" title="Approve and publish"><i class="fa fa-check"></i></button>
                    </form>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>