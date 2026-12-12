<?php
/**
 * modules/opportunities/create.php - Create a new opportunity (admin)
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Create Opportunity';

if (!in_array($u['role_slug'], ['super_admin','director','dept_manager'], true)) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$categories = ['Scholarship','Fellowship','Grant','Internship','Competition','Job','Training','Conference','Exchange','Volunteer','Entrepreneurship','Other'];

$errors = [];
$uploadedImageThisRequest = null;
$old = [
    'title'=>'','organization'=>'','category'=>'Scholarship','description'=>'','eligibility'=>'',
    'benefits'=>'','requirements'=>'','application_instructions'=>'','application_link'=>'',
    'tips'=>'','notes'=>'','location'=>'','deadline'=>'','is_published'=>0,'is_featured'=>0,'image'=>null,
];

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
            $old['image'] = uploadFileSecure($_FILES['image'], 'opportunities', ['jpg','jpeg','png','webp']);
            if (!$old['image']) $errors[] = 'Image upload failed. ' . uploadErrorReason();
            else $uploadedImageThisRequest = $old['image'];
        }
    }

    if ($errors && $uploadedImageThisRequest) {
        // The record was not saved — never leave an unreferenced file behind.
        $p = uploadedMediaDiskPath($uploadedImageThisRequest, 'opportunities');
        if ($p) @unlink($p);
        $old['image'] = null;
    }

    if (!$errors) {
        try {
            $stmt = db()->prepare('INSERT INTO opportunities (title, organization, category, description, eligibility, benefits, requirements, application_instructions, application_link, tips, notes, location, deadline, image, is_published, is_featured, created_by)
                                   VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $stmt->execute([
                $old['title'], $old['organization'], $old['category'], $old['description'],
                $old['eligibility'] ?: null, $old['benefits'] ?: null, $old['requirements'] ?: null,
                $old['application_instructions'] ?: null, $old['application_link'] ?: null,
                $old['tips'] ?: null, $old['notes'] ?: null, $old['location'] ?: null,
                $old['deadline'] ?: null, $old['image'], $old['is_published'], $old['is_featured'], (int)$u['id'],
            ]);
            $oid = (int)db()->lastInsertId();
            logActivity('opportunity_create', 'Opportunity created: ' . $old['title'], (int)$u['id']);
            flash('success', 'Opportunity created successfully.');
            redirect(APP_URL . '/modules/opportunities/edit.php?id=' . $oid);
        } catch (Throwable $e) {
            error_log('Opportunity create error: ' . $e->getMessage());
            $errors[] = 'Failed to create opportunity. If the opportunities table has not been imported, run database/opportunities.sql first.';
            if ($uploadedImageThisRequest) {
                $p = uploadedMediaDiskPath($uploadedImageThisRequest, 'opportunities');
                if ($p) @unlink($p);
                $old['image'] = null;
            }
        }
    }
}
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>
<div class="card card-shadow border-0">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-plus me-2"></i>New Opportunity</h6>
  </div>
  <div class="card-body">
    <form method="post" enctype="multipart/form-data" action="<?= $_SERVER['PHP_SELF'] ?>">
      <?= csrfField() ?>
      <?php foreach ($errors as $err): ?>
        <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($err) ?></div>
      <?php endforeach; ?>

      <div class="row g-3">
        <div class="col-md-8">
          <label class="form-label">Opportunity Title *</label>
          <input class="form-control" name="title" value="<?= e($old['title']) ?>" required maxlength="255" placeholder="e.g. Mastercard Foundation Scholars Program 2027">
        </div>
        <div class="col-md-4">
          <label class="form-label">Organization *</label>
          <input class="form-control" name="organization" value="<?= e($old['organization']) ?>" required maxlength="200" placeholder="e.g. Mastercard Foundation">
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
          <input class="form-control" name="location" value="<?= e($old['location']) ?>" maxlength="200" placeholder="Rwanda / Remote / Abroad">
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
          <input class="form-control" type="url" name="application_link" value="<?= e($old['application_link']) ?>" maxlength="500" placeholder="https://...">
        </div>
        <div class="col-md-6">
          <label class="form-label">Featured Image</label>
          <input class="form-control" type="file" name="image" accept="image/png,image/jpeg,image/webp">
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
            <label class="form-check-label" for="is_published"><i class="fa fa-eye me-1"></i>Publish immediately</label>
          </div>
        </div>
        <div class="col-md-6">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="is_featured" id="is_featured" value="1" <?= $old['is_featured'] ? 'checked' : '' ?>>
            <label class="form-check-label" for="is_featured"><i class="fa fa-star me-1"></i>Mark as featured</label>
          </div>
        </div>
        <div class="col-12 mt-4 d-flex gap-2">
          <button class="btn btn-navy btn-lg" type="submit"><i class="fa fa-star me-2"></i>Create Opportunity</button>
          <a href="<?= APP_URL ?>/modules/opportunities/index.php" class="btn btn-outline-secondary btn-lg">Cancel</a>
        </div>
      </div>
    </form>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>