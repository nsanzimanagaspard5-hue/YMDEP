<?php
/**
 * modules/youth_action/index.php - Manage Youth in Action community works (admin)
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Manage Youth in Action Activities';

if (!isAdmin()) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$type   = sanitize($_GET['type'] ?? '');
$status = sanitize($_GET['status'] ?? '');
$params  = [];
$where   = '1=1';
if (in_array($type, ['photo','video','activity','other'], true)) {
    $where .= ' AND a.activity_type = ?';
    $params[] = $type;
}
if ($status === 'published') {
    $where .= ' AND a.is_published = 1';
} elseif ($status === 'draft') {
    $where .= ' AND a.is_published = 0';
}

$acts = [];
$tableMissing = false;
try {
    $stmt = db()->prepare("SELECT a.*, u.first_name AS uf, u.last_name AS ul
                               FROM youth_activities a
                               LEFT JOIN users u ON u.id = a.created_by
                               WHERE $where
                               ORDER BY a.created_at DESC LIMIT 100");
    $stmt->execute($params);
    $acts = $stmt->fetchAll();
} catch (Throwable $e) {
    $tableMissing = true;
}

$badges = [
    'photo'    => 'badge-digital',
    'video'    => 'badge-financial',
    'activity' => 'badge-mental',
    'other'    => 'bg-secondary',
];
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div class="d-flex flex-wrap gap-2">
    <a href="?" class="btn btn-sm btn-navy">All</a>
    <a href="?type=photo" class="btn btn-sm <?= $type==='photo' ? 'btn-navy' : 'btn-outline-secondary' ?>">Photos</a>
    <a href="?type=video" class="btn btn-sm <?= $type==='video' ? 'btn-navy' : 'btn-outline-secondary' ?>">Videos</a>
    <a href="?type=activity" class="btn btn-sm <?= $type==='activity' ? 'btn-navy' : 'btn-outline-secondary' ?>">Activities</a>
    <a href="?status=published" class="btn btn-sm <?= $status==='published' ? 'btn-navy' : 'btn-outline-secondary' ?>">Published</a>
    <a href="?status=draft" class="btn btn-sm <?= $status==='draft' ? 'btn-navy' : 'btn-outline-secondary' ?>">Drafts</a>
  </div>
  <a href="<?= APP_URL ?>/modules/youth_action/create.php" class="btn btn-gold btn-sm"><i class="fa fa-plus me-1"></i>New Youth Work</a>
</div>
<div class="card card-shadow border-0">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-hands-holding-circle me-2"></i>Youth in Action Community Works</h6>
  </div>
  <div class="card-body pt-0">
    <?php if ($tableMissing): ?>
      <div class="alert alert-warning">
        <i class="fa fa-triangle-exclamation me-2"></i>The <code>youth_activities</code> table was not found. Import
        <code>database/youth-activities.sql</code> into your database to enable activity management.
      </div>
    <?php elseif ($acts): ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead class="table-light">
            <tr>
              <th>Media</th><th>Title</th><th>Type</th><th>Date</th><th>Status</th><th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($acts as $a): ?>
              <tr>
                <td>
                  <?php if ($a['media_path'] && $a['activity_type'] === 'photo'): ?>
                    <img src="<?= APP_URL ?>/uploads/<?= e($a['media_path']) ?>" width="48" height="36" style="object-fit:cover;border-radius:6px;" alt="" loading="lazy">
                  <?php else: ?>
                    <span class="badge bg-light text-dark">—</span>
                  <?php endif; ?>
                </td>
                <td class="fw-600"><?= e($a['title']) ?></td>
                <td><span class="badge <?= $badges[$a['activity_type']] ?? 'bg-secondary' ?>"><?= e($a['activity_type']) ?></span></td>
                <td><?= $a['activity_date'] ? formatDate($a['activity_date']) : '—' ?></td>
                <td><?= $a['is_published'] ? '<span class="badge bg-success">Published</span>' : '<span class="badge bg-secondary">Draft</span>' ?></td>
                <td>
                  <div class="d-flex flex-wrap gap-1">
                    <form method="post" action="<?= APP_URL ?>/modules/youth_action/action.php" class="d-inline">
                      <?= csrfField() ?>
                      <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                      <input type="hidden" name="action" value="<?= $a['is_published'] ? 'unpublish' : 'publish' ?>">
                      <button class="btn btn-sm btn-outline-secondary" title="Publish / Unpublish"><i class="fa fa-eye"></i></button>
                    </form>
                    <a href="<?= APP_URL ?>/modules/youth_action/edit.php?id=<?= (int)$a['id'] ?>" class="btn btn-sm btn-outline-primary" title="Edit"><i class="fa fa-pen"></i></a>
                    <form method="post" action="<?= APP_URL ?>/modules/youth_action/action.php" class="d-inline" onsubmit="return confirm('Delete this activity permanently?');">
                      <?= csrfField() ?>
                      <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                      <input type="hidden" name="action" value="delete">
                      <button class="btn btn-sm btn-outline-danger" title="Delete"><i class="fa fa-trash"></i></button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <p class="text-gray mb-0 py-4 text-center">
        No youth activities found. <a href="<?= APP_URL ?>/modules/youth_action/create.php">Create your first youth work</a>.
      </p>
    <?php endif; ?>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>
