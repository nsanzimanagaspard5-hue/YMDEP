<?php
/**
 * dashboard/admin/levels.php - Configure participant assessment levels.
 * Levels map assessment percentages (pre/post-test) to a participant
 * level name. Admin-only. This is the "minimum sensible level structure"
 * for the YMDEP learning flow.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Assessment Levels';

if (!isAdmin()) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$errors = [];
$editing = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = sanitize($_POST['action'] ?? '');
    $levelId = (int)($_POST['level_id'] ?? 0);

    if ($action === 'save' || $action === 'update') {
        $name = sanitize($_POST['name'] ?? '');
        $minPct = (float)($_POST['min_percentage'] ?? 0);
        $desc = sanitize($_POST['description'] ?? '');

        if (mb_strlen($name) < 2) {
            $errors[] = 'Level name is required.';
        }
        if ($minPct < 0 || $minPct > 100) {
            $errors[] = 'Minimum percentage must be between 0 and 100.';
        }

        if (!$errors) {
            try {
                if ($action === 'save') {
                    db()->prepare('INSERT INTO participant_levels (name, min_percentage, description) VALUES (?,?,?)')
                        ->execute([$name, $minPct, $desc ?: null]);
                    logActivity('level_created', 'Assessment level created: ' . $name);
                } else {
                    db()->prepare('UPDATE participant_levels SET name = ?, min_percentage = ?, description = ? WHERE id = ?')
                        ->execute([$name, $minPct, $desc ?: null, $levelId]);
                    logActivity('level_updated', 'Assessment level updated: ' . $name);
                }
                flash('success', 'Level saved successfully.');
                redirect(APP_URL . '/dashboard/admin/levels.php');
            } catch (PDOException $e) {
                error_log('Level save error: ' . $e->getMessage());
                $errors[] = 'Failed to save level. Percentages must be unique.';
            }
        }
    } elseif ($action === 'delete') {
        if ($levelId) {
            try {
                db()->prepare('DELETE FROM participant_levels WHERE id = ?')->execute([$levelId]);
                logActivity('level_deleted', 'Assessment level deleted #' . $levelId);
                flash('success', 'Level deleted.');
                redirect(APP_URL . '/dashboard/admin/levels.php');
            } catch (PDOException $e) {
                error_log('Level delete error: ' . $e->getMessage());
                $errors[] = 'Failed to delete level.';
            }
        }
    } elseif ($action === 'toggle') {
        if ($levelId) {
            $stmt = db()->prepare('SELECT is_active FROM participant_levels WHERE id = ?');
            $stmt->execute([$levelId]);
            $cur = (int)$stmt->fetchColumn();
            db()->prepare('UPDATE participant_levels SET is_active = ? WHERE id = ?')->execute([$cur ? 0 : 1, $levelId]);
            flash('success', 'Level status updated.');
            redirect(APP_URL . '/dashboard/admin/levels.php');
        }
    }
}

if (isset($_GET['edit'])) {
    $stmt = db()->prepare('SELECT * FROM participant_levels WHERE id = ?');
    $stmt->execute([(int)$_GET['edit']]);
    $editing = $stmt->fetch() ?: null;
}

$levels = [];
try {
    $stmt = db()->query('SELECT * FROM participant_levels ORDER BY min_percentage ASC');
    $levels = $stmt->fetchAll();
} catch (Throwable $e) {}
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-layer-group me-2"></i>Participant Assessment Levels</h6>
    <p class="text-gray mb-0 small">Configure how assessment scores map to participant levels. The highest matching threshold is used.</p>
  </div>
</div>

<?= flashHtml() ?>
<?php foreach ($errors as $err): ?>
  <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($err) ?></div>
<?php endforeach; ?>

<div class="row g-4">
  <div class="col-lg-4">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa <?= $editing ? 'fa-edit' : 'fa-plus' ?> me-2"></i><?= $editing ? 'Edit Level' : 'New Level' ?></h6>
      </div>
      <div class="card-body">
        <form method="post" action="<?= $_SERVER['PHP_SELF'] ?>">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="<?= $editing ? 'update' : 'save' ?>">
          <?php if ($editing): ?>
            <input type="hidden" name="level_id" value="<?= (int)$editing['id'] ?>">
          <?php endif; ?>
          <div class="mb-3">
            <label class="form-label">Level Name *</label>
            <input class="form-control" name="name" value="<?= e($editing['name'] ?? '') ?>" required maxlength="80" placeholder="e.g. Beginner">
          </div>
          <div class="mb-3">
            <label class="form-label">Minimum Percentage *</label>
            <input class="form-control" type="number" name="min_percentage" value="<?= e($editing['min_percentage'] ?? 0) ?>" min="0" max="100" required>
            <small class="text-gray">Score at or above this percentage maps to this level.</small>
          </div>
          <div class="mb-3">
            <label class="form-label">Description</label>
            <textarea class="form-control" name="description" rows="3"><?= e($editing['description'] ?? '') ?></textarea>
          </div>
          <button class="btn btn-navy w-100" type="submit"><?= $editing ? 'Update Level' : 'Save Level' ?></button>
          <?php if ($editing): ?>
            <a href="<?= APP_URL ?>/dashboard/admin/levels.php" class="btn btn-outline-secondary w-100 mt-2">Cancel</a>
          <?php endif; ?>
        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-8">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-list me-2"></i>Configured Levels</h6>
      </div>
      <div class="card-body pt-0">
        <?php if ($levels): ?>
          <div class="table-responsive">
            <table class="table table-hover align-middle">
              <thead class="table-light">
                <tr><th>Level</th><th>Minimum %</th><th>Description</th><th>Status</th><th>Actions</th></tr>
              </thead>
              <tbody>
                <?php foreach ($levels as $lv): ?>
                  <tr>
                    <td class="fw-600"><?= e($lv['name']) ?></td>
                    <td><?= number_format($lv['min_percentage'], 1) ?>%</td>
                    <td class="small text-gray"><?= e(mb_strimwidth($lv['description'] ?? '', 0, 60, '…')) ?></td>
                    <td>
                      <span class="badge bg-<?= $lv['is_active'] ? 'success' : 'secondary' ?>"><?= $lv['is_active'] ? 'Active' : 'Inactive' ?></span>
                    </td>
                    <td>
                      <div class="btn-group">
                        <a href="?edit=<?= (int)$lv['id'] ?>" class="btn btn-sm btn-outline-primary"><i class="fa fa-edit"></i></a>
                        <form method="post" class="d-inline">
                          <?= csrfField() ?>
                          <input type="hidden" name="action" value="toggle">
                          <input type="hidden" name="level_id" value="<?= (int)$lv['id'] ?>">
                          <button class="btn btn-sm btn-outline-secondary" title="Toggle active"><i class="fa fa-power-off"></i></button>
                        </form>
                        <form method="post" class="d-inline">
                          <?= csrfField() ?>
                          <input type="hidden" name="action" value="delete">
                          <input type="hidden" name="level_id" value="<?= (int)$lv['id'] ?>">
                          <button class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this level?')"><i class="fa fa-trash"></i></button>
                        </form>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php else: ?>
          <p class="text-gray mb-0 py-4 text-center">No levels configured yet. Add your first level to get started.</p>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>