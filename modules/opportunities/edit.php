<?php
/**
 * modules/opportunities/edit.php - Edit an opportunity (admin)
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Edit Opportunity';

if (!in_array($u['role_slug'], ['super_admin','director','dept_manager'], true)) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$id = (int)($_GET['id'] ?? 0);
$opp = null;
try {
    $stmt = db()->prepare('SELECT * FROM opportunities WHERE id = ?');
    $stmt->execute([$id]);
    $opp = $stmt->fetch();
} catch (Throwable $e) { $opp = null; }
if (!$opp) {
    flash('warning', 'Opportunity not found.');
    redirect(APP_URL . '/modules/opportunities/index.php');
}

$categories = ['Scholarship','Fellowship','Grant','Internship','Competition','Job','Training','Conference','Exchange','Volunteer','Entrepreneurship','Other'];

$errors = [];
$newImagePath = null;
$replacedImagePath = null;
$old = [];
foreach (['title','organization','category','description','eligibility','benefits','requirements','application_instructions','application_link','tips','notes','location','deadline','image','is_published','is_featured'] as $k) {
    $old[$k] = $opp[$k];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    foreach ($old as $k => $v) {
        if ($k === 'is_published' || $k === 'is_featured') $old[$k] = isset($_POST[$k]) ? 1 : 0;
        elseif ($k !== 'image') $old[$k] = sanitize($_POST[$k] ?? '');
    }

    if (mb_strlen($old['title']) < 5) $errors[] = 'Title must be at least 5 characters.';
    if (mb_strlen($old['organization']) < 2) $errors[] = 'Organization is required.';
    if (!in_array($old['category'], $categories, true)) $errors[] = 'Invalid category.';
    if (mb_strlen($old['description']) < 10) $errors[] = 'Description must be at least 10 characters.';
    if ($old['deadline'] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $old['deadline'])) $errors[] = 'Invalid deadline date.';
    if ($old['application_link'] !== '' && !filter_var($old['application_link'], FILTER_VALIDATE_URL)) $errors[] = 'Application link must be a valid URL.';

    if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg','jpeg','png','webp'], true)) {
            $errors[] = 'Image must be JPG, JPEG, PNG or WEBP.';
        } else {
            $newImage = uploadFileSecure($_FILES['image'], 'opportunities', ['jpg','jpeg','png','webp']);
            if ($newImage) {
                // Keep the old file until the UPDATE succeeds, so a database
                // failure can never leave the saved record pointing at a
                // deleted image.
                $newImagePath      = $newImage;
                $replacedImagePath = $old['image'] ?: null;
                $old['image']      = $newImage;
            } else {
                $errors[] = 'Image upload failed. ' . uploadErrorReason();
            }
        }
    }

    if ($errors && $newImagePath) {
        $p = uploadedMediaDiskPath($newImagePath, 'opportunities');
        if ($p) @unlink($p);
        $old['image'] = $opp['image'];
        $newImagePath = null;
    }

    if (!$errors) {
        try {
            $stmt = db()->prepare('UPDATE opportunities SET title=?,organization=?,category=?,description=?,eligibility=?,benefits=?,requirements=?,application_instructions=?,application_link=?,tips=?,notes=?,location=?,deadline=?,image=?,is_published=?,is_featured=? WHERE id=?');
            $stmt->execute([
                $old['title'], $old['organization'], $old['category'], $old['description'],
                $old['eligibility'] ?: null, $old['benefits'] ?: null, $old['requirements'] ?: null,
                $old['application_instructions'] ?: null, $old['application_link'] ?: null,
                $old['tips'] ?: null, $old['notes'] ?: null, $old['location'] ?: null,
                $old['deadline'] ?: null, $old['image'], $old['is_published'], $old['is_featured'], (int)$id,
            ]);
            // The row now references the new image — the replaced file is safe
            // to remove.
            if ($replacedImagePath) {
                $p = uploadedMediaDiskPath($replacedImagePath, 'opportunities');
                if ($p) @unlink($p);
            }
            logActivity('opportunity_update', 'Opportunity updated: ' . $old['title'], (int)$u['id']);
            flash('success', 'Opportunity updated successfully.');
            redirect(APP_URL . '/modules/opportunities/index.php');
        } catch (Throwable $e) {
            error_log('Opportunity update error: ' . $e->getMessage());
            $errors[] = 'Failed to update opportunity.';
            if ($newImagePath) {
                $p = uploadedMediaDiskPath($newImagePath, 'opportunities');
                if ($p) @unlink($p);
                $old['image'] = $opp['image'];
            }
        }
    }
}
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>
<div class="card card-shadow border-0">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-pen me-2"></i>Edit Opportunity</h6>
  </div>
  <div class="card-body">
    <form method="post" enctype="multipart/form-data" action="<?= e($_SERVER['PHP_SELF']) ?>?id=<?= (int)$id ?>">
      <?= csrfField() ?>
      <?php foreach ($errors as $err): ?>
        <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($err) ?></div>
      <?php endforeach; ?>

      <div class="row g-3">
        <div class="col-md-8">
          <label class="form-label">Opportunity Title *</label>
          <input class="form-control" name="title" value="<?= e($old['title']) ?>" required maxlength="255">
        </div>
        <div class="col-md-4">
          <label class="form-label">Organization *</label>
          <input class="form-control" name="organization" value="<?= e($old['organization']) ?>" required maxlength="200">
        </div>
        <div class="col-md-4">
          <label class="form-label">Category *</label>
          <select class="form-select" name="category">
            <?php foreach ($categories as $cat): ?>
              <option value="<?= $cat ?>" <?= $old['category'] === $cat ? 'selected' : '' ?>><?= $cat ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-4">
          <label class="form-label">Location</label>
          <input class="form-control" name="location" value="<?= e($old['location']) ?>" maxlength="200">
        </div>
        <div class="col-md-4">
          <label class="form-label">Deadline</label>
          <input class="form-control" type="date" name="deadline" value="<?= e($old['deadline']) ?>">
        </div>
        <div class="col-12">
          <label class="form-label">Description *</label>
          <textarea class="form-control" name="description" rows="4" required><?= e($old['description']) ?></textarea>
        </div>
        <div class="col-12">
          <label class="form-label">Eligibility</label>
          <textarea class="form-control" name="eligibility" rows="3"><?= e($old['eligibility']) ?></textarea>
        </div>
        <div class="col-12">
          <label class="form-label">Benefits</label>
          <textarea class="form-control" name="benefits" rows="3"><?= e($old['benefits']) ?></textarea>
        </div>
        <div class="col-12">
          <label class="form-label">Requirements</label>
          <textarea class="form-control" name="requirements" rows="3"><?= e($old['requirements']) ?></textarea>
        </div>
        <div class="col-12">
          <label class="form-label">Application Instructions</label>
          <textarea class="form-control" name="application_instructions" rows="3"><?= e($old['application_instructions']) ?></textarea>
        </div>
        <div class="col-md-6">
          <label class="form-label">Official Application Link</label>
          <input class="form-control" type="url" name="application_link" value="<?= e($old['application_link']) ?>" maxlength="500">
        </div>
        <div class="col-md-6">
          <label class="form-label">Featured Image</label>
          <input class="form-control" type="file" name="image" accept="image/png,image/jpeg,image/webp">
          <?php $editImgUrl = uploadedMediaUrl($old['image'] ?? null, 'opportunities'); ?>
          <?php if ($editImgUrl !== ''): ?>
            <div class="small text-gray mt-1"><i class="fa fa-check text-success me-1"></i>Current:
              <img src="<?= e($editImgUrl) ?>" alt="" width="60" height="36" style="object-fit:cover;border-radius:6px;">
              Leave empty to keep it.</div>
          <?php endif; ?>
        </div>
        <div class="col-12">
          <label class="form-label">Applicant Tips</label>
          <textarea class="form-control" name="tips" rows="3"><?= e($old['tips']) ?></textarea>
        </div>
        <div class="col-12">
          <label class="form-label">Important Notes</label>
          <textarea class="form-control" name="notes" rows="2"><?= e($old['notes']) ?></textarea>
        </div>
        <div class="col-md-6">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="is_published" id="is_published" value="1" <?= $old['is_published'] ? 'checked' : '' ?>>
            <label class="form-check-label" for="is_published"><i class="fa fa-eye me-1"></i>Published</label>
          </div>
        </div>
        <div class="col-md-6">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="is_featured" id="is_featured" value="1" <?= $old['is_featured'] ? 'checked' : '' ?>>
            <label class="form-check-label" for="is_featured"><i class="fa fa-star me-1"></i>Featured</label>
          </div>
        </div>
        <div class="col-12 mt-4 d-flex gap-2">
          <button class="btn btn-navy btn-lg" type="submit"><i class="fa fa-save me-2"></i>Save Changes</button>
          <a href="<?= APP_URL ?>/modules/opportunities/index.php" class="btn btn-outline-secondary btn-lg">Cancel</a>
        </div>
      </div>
    </form>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>