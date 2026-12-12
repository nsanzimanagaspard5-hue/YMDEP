<?php
/**
 * modules/youth_action/edit.php - Edit a Youth in Action work (admin)
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Edit Youth Work';

if (!isAdmin()) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$id = (int)($_GET['id'] ?? 0);
$types = ['photo' => 'Photo', 'video' => 'Video', 'activity' => 'Activity', 'other' => 'Other'];
$imgExts = ['jpg','jpeg','png','webp','gif'];
$mediaExts = ['jpg','jpeg','png','webp','gif','mp4','mov'];

$stmt = db()->prepare('SELECT * FROM youth_activities WHERE id = ?');
$stmt->execute([$id]);
$a = $stmt->fetch();
if (!$a) {
    flash('warning', 'Activity not found.');
    redirect(APP_URL . '/modules/youth_action/index.php');
}

$errors = [];
$old = $a;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $post = [
        'title' => sanitize($_POST['title'] ?? ''),
        'activity_type' => sanitize($_POST['activity_type'] ?? 'activity'),
        'description' => sanitize($_POST['description'] ?? ''),
        'location' => sanitize($_POST['location'] ?? ''),
        'activity_date' => sanitize($_POST['activity_date'] ?? ''),
        'is_published' => isset($_POST['is_published']) ? 1 : 0,
    ];
    if (!array_key_exists($post['activity_type'], $types)) {
        $errors[] = 'Please choose a valid activity type.';
        $post['activity_type'] = 'activity';
    }
    if (mb_strlen($post['title']) < 3) $errors[] = 'Title must be at least 3 characters.';
    if ($post['activity_date'] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $post['activity_date'])) {
        $errors[] = 'Invalid activity date.';
    }

    // New media (optional)
    if (isset($_FILES['media_file']) && $_FILES['media_file']['error'] === UPLOAD_ERR_OK) {
        $mext = strtolower(pathinfo($_FILES['media_file']['name'], PATHINFO_EXTENSION));
        if ($post['activity_type'] === 'photo' && !in_array($mext, $imgExts, true)) {
            $errors[] = 'For a photo, the file must be a JPG, PNG, WEBP or GIF image.';
        } elseif (!in_array($mext, $mediaExts, true)) {
            $errors[] = 'Media file must be an image (JPG, PNG, WEBP, GIF) or a video (MP4, MOV).';
        } else {
            $p = uploadFile($_FILES['media_file'], 'community');
            if (!$p) { $errors[] = 'Media upload failed or file too large.'; }
            else { $post['media_path'] = $p; }
        }
    }
    // New thumbnail (optional)
    if (isset($_FILES['thumbnail_file']) && $_FILES['thumbnail_file']['error'] === UPLOAD_ERR_OK) {
        $text = strtolower(pathinfo($_FILES['thumbnail_file']['name'], PATHINFO_EXTENSION));
        if (in_array($text, $imgExts, true)) {
            $tp = uploadFile($_FILES['thumbnail_file'], 'community');
            if ($tp) $post['thumbnail_path'] = $tp;
        } else {
            $errors[] = 'Thumbnail must be a JPG, PNG, WEBP or GIF image.';
        }
    }

    if (!$errors) {
        try {
            db()->prepare('UPDATE youth_activities SET title = ?, activity_type = ?, description = ?, media_path = ?, thumbnail_path = ?, location = ?, activity_date = ?, is_published = ? WHERE id = ?')
                ->execute([
                    $post['title'], $post['activity_type'], $post['description'] ?: null,
                    $post['media_path'] ?? $a['media_path'], $post['thumbnail_path'] ?? $a['thumbnail_path'],
                    $post['location'] ?: null, $post['activity_date'] ?: null, $post['is_published'], $id,
                ]);
            logActivity('youth_activity_update', 'Edited youth activity #' . $id, (int)$u['id']);
            flash('success', 'Youth work updated successfully.');
            redirect(APP_URL . '/modules/youth_action/index.php');
        } catch (Throwable $e) {
            error_log('Youth activity update error: ' . $e->getMessage());
            $errors[] = 'Update failed.';
        }
    }
}
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>
<div class="row justify-content-center">
  <div class="col-lg-9">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-pen-to-square me-2"></i>Edit Youth Work</h6>
      </div>
      <div class="card-body pt-0">
        <div class="d-flex align-items-center gap-3 mb-3 border rounded-3 p-2">
          <?php if ($a['media_path'] && $a['activity_type'] === 'photo'): ?>
            <img src="<?= APP_URL ?>/uploads/<?= e($a['media_path']) ?>" width="64" height="48" style="object-fit:cover;border-radius:6px;" alt="">
          <?php else: ?>
            <div class="d-flex align-items-center justify-content-center" style="width:64px;height:48px;background:var(--gray-bg);border-radius:6px;"><i class="fa <?= $a['activity_type']==='video' ? 'fa-video' : 'fa-hands-holding-circle' ?> text-navy"></i></div>
          <?php endif; ?>
          <div class="small text-gray">Current media: <code><?= e($a['media_path'] ?: 'none') ?></code></div>
        </div>

        <?php foreach ($errors as $err): ?>
          <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
        <?php endforeach; ?>

        <form method="post" enctype="multipart/form-data" novalidate>
          <?= csrfField() ?>
          <div class="row g-3">
            <div class="col-md-8">
              <label class="form-label">Title *</label>
              <input class="form-control" name="title" value="<?= e($old['title']) ?>" maxlength="255" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Activity Type *</label>
              <select class="form-select" name="activity_type">
                <?php foreach ($types as $k => $l): ?>
                  <option value="<?= $k ?>" <?= $old['activity_type'] === $k ? 'selected' : '' ?>><?= $l ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-6">
              <label class="form-label">Replace Media <span class="text-muted small">(optional)</span></label>
              <input class="form-control" type="file" name="media_file" accept="image/jpeg,image/png,image/webp,image/gif,video/mp4,video/quicktime">
            </div>
            <div class="col-md-6">
              <label class="form-label">Replace Thumbnail <span class="text-muted small">(optional)</span></label>
              <input class="form-control" type="file" name="thumbnail_file" accept="image/jpeg,image/png,image/webp,image/gif">
            </div>
            <div class="col-md-4">
              <label class="form-label">Location</label>
              <input class="form-control" name="location" value="<?= e($old['location'] ?: '') ?>" maxlength="200">
            </div>
            <div class="col-md-4">
              <label class="form-label">Activity Date</label>
              <input class="form-control" type="date" name="activity_date" value="<?= e($old['activity_date'] ?: '') ?>">
            </div>
            <div class="col-md-4">
              <div class="form-check mt-2 pt-2">
                <input class="form-check-input" type="checkbox" name="is_published" id="is_published" value="1" <?= $old['is_published'] ? 'checked' : '' ?>>
                <label class="form-check-label" for="is_published"><i class="fa fa-eye me-1"></i>Published</label>
              </div>
            </div>
            <div class="col-12">
              <label class="form-label">Description</label>
              <textarea class="form-control" name="description" rows="4" maxlength="2000"><?= e($old['description'] ?: '') ?></textarea>
            </div>
            <div class="col-12 mt-4 d-flex gap-2">
              <button class="btn btn-navy btn-lg" type="submit"><i class="fa fa-floppy-disk me-2"></i>Save Changes</button>
              <a href="<?= APP_URL ?>/modules/youth_action/index.php" class="btn btn-outline-secondary btn-lg">Cancel</a>
            </div>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>