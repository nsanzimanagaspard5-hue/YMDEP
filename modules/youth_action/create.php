<?php
/**
 * modules/youth_action/create.php - Add a new Youth in Action work (photos/videos/other)
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Add Youth Work';

if (!isAdmin()) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$types = ['photo' => 'Photo', 'video' => 'Video', 'activity' => 'Activity', 'other' => 'Other'];
$imgExts = ['jpg','jpeg','png','webp','gif'];
$mediaExts = ['jpg','jpeg','png','webp','gif','mp4','mov'];

$errors = [];
$old = [
    'title' => '', 'activity_type' => 'activity', 'description' => '', 'location' => '',
    'activity_date' => '', 'is_published' => 0, 'media_path' => null, 'thumbnail_path' => null,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    foreach ($old as $k => $v) {
        if ($k === 'is_published') {
            $old[$k] = isset($_POST[$k]) ? 1 : 0;
        } elseif ($k !== 'media_path' && $k !== 'thumbnail_path') {
            $old[$k] = sanitize($_POST[$k] ?? '');
        }
    }
    if (!array_key_exists($old['activity_type'], $types)) {
        $errors[] = 'Please choose a valid activity type.';
        $old['activity_type'] = 'activity';
    }
    if (mb_strlen($old['title']) < 3) $errors[] = 'Title must be at least 3 characters.';
    if ($old['activity_date'] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $old['activity_date'])) {
        $errors[] = 'Invalid activity date.';
    }

    // Media upload (photo or video)
    if (isset($_FILES['media_file']) && $_FILES['media_file']['error'] === UPLOAD_ERR_OK) {
        $mext = strtolower(pathinfo($_FILES['media_file']['name'], PATHINFO_EXTENSION));
        if ($old['activity_type'] === 'photo' && !in_array($mext, $imgExts, true)) {
            $errors[] = 'For a photo, the file must be a JPG, PNG, WEBP or GIF image.';
        } elseif (!in_array($mext, $mediaExts, true)) {
            $errors[] = 'Media file must be an image (JPG, PNG, WEBP, GIF) or a video (MP4, MOV).';
        } else {
            $p = uploadFile($_FILES['media_file'], 'community');
            if (!$p) { $errors[] = 'Media upload failed or file too large (max ' . MAX_UPLOAD_MB . 'MB).'; }
            else { $old['media_path'] = $p; }
        }
    }

    // Optional thumbnail (for video / other)
    if (isset($_FILES['thumbnail_file']) && $_FILES['thumbnail_file']['error'] === UPLOAD_ERR_OK) {
        $text = strtolower(pathinfo($_FILES['thumbnail_file']['name'], PATHINFO_EXTENSION));
        if (!in_array($text, $imgExts, true)) {
            $errors[] = 'Thumbnail must be a JPG, PNG, WEBP or GIF image.';
        } else {
            $tp = uploadFile($_FILES['thumbnail_file'], 'community');
            if ($tp) $old['thumbnail_path'] = $tp;
        }
    }

    if (!$errors) {
        try {
            $stmt = db()->prepare('INSERT INTO youth_activities (title, activity_type, description, media_path, thumbnail_path, location, activity_date, created_by, is_published)
                                   VALUES (?,?,?,?,?,?,?,?,?)');
            $stmt->execute([
                $old['title'], $old['activity_type'], $old['description'] ?: null,
                $old['media_path'], $old['thumbnail_path'], $old['location'] ?: null,
                $old['activity_date'] ?: null, (int)$u['id'], $old['is_published'],
            ]);
            logActivity('youth_activity_create', 'Added youth activity: ' . $old['title'], (int)$u['id']);
            flash('success', 'Youth work added successfully.');
            redirect(APP_URL . '/modules/youth_action/index.php');
        } catch (Throwable $e) {
            error_log('Youth activity create error: ' . $e->getMessage());
            $errors[] = 'Saving failed. Did you import database/youth-activities.sql?';
        }
    }
}
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>
<div class="row justify-content-center">
  <div class="col-lg-9">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-hands-holding-circle me-2"></i>Add a Youth in Action Community Work</h6>
      </div>
      <div class="card-body pt-0">
        <?php foreach ($errors as $err): ?>
          <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($err) ?></div>
        <?php endforeach; ?>

        <form method="post" enctype="multipart/form-data" novalidate>
          <?= csrfField() ?>
          <div class="row g-3">
            <div class="col-md-8">
              <label class="form-label">Title *</label>
              <input class="form-control" name="title" value="<?= e($old['title']) ?>" maxlength="255" required placeholder="e.g. Community clean-up in Kayonza">
            </div>
            <div class="col-md-4">
              <label class="form-label">Activity Type *</label>
              <select class="form-select" name="activity_type" id="activity_type">
                <?php foreach ($types as $k => $l): ?>
                  <option value="<?= $k ?>" <?= $old['activity_type'] === $k ? 'selected' : '' ?>><?= $l ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-6">
              <label class="form-label">Media File (photo or video) *</label>
              <input class="form-control" type="file" name="media_file" id="media_file"
                     accept="image/jpeg,image/png,image/webp,image/gif,video/mp4,video/quicktime">
              <div class="form-text">JPG, PNG, WEBP, GIF images or MP4 / MOV videos. Max 50MB.</div>
            </div>
            <div class="col-md-6">
              <label class="form-label">Thumbnail <span class="text-muted small">(for videos, optional)</span></label>
              <input class="form-control" type="file" name="thumbnail_file" accept="image/jpeg,image/png,image/webp,image/gif">
            </div>
            <div class="col-md-4">
              <label class="form-label">Location</label>
              <input class="form-control" name="location" value="<?= e($old['location']) ?>" maxlength="200" placeholder="Kayonza, Rwanda">
            </div>
            <div class="col-md-4">
              <label class="form-label">Activity Date</label>
              <input class="form-control" type="date" name="activity_date" value="<?= e($old['activity_date']) ?>">
            </div>
            <div class="col-md-4">
              <div class="form-check mt-4 pt-2">
                <input class="form-check-input" type="checkbox" name="is_published" id="is_published" value="1" <?= $old['is_published'] ? 'checked' : '' ?>>
                <label class="form-check-label" for="is_published"><i class="fa fa-eye me-1"></i>Publish immediately</label>
              </div>
            </div>
            <div class="col-12">
              <label class="form-label">Description</label>
              <textarea class="form-control" name="description" rows="4" maxlength="2000" placeholder="What did the youth do? Weather, impact, who participated..."><?= e($old['description']) ?></textarea>
            </div>
            <div class="col-12 mt-4 d-flex gap-2">
              <button class="btn btn-navy btn-lg" type="submit"><i class="fa fa-plus me-2"></i>Add Youth Work</button>
              <a href="<?= APP_URL ?>/modules/youth_action/index.php" class="btn btn-outline-secondary btn-lg">Cancel</a>
            </div>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>