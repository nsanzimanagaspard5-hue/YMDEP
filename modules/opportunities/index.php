<?php
/**
 * modules/opportunities/index.php - Manage youth opportunities (admin)
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Manage Opportunities';

if (!in_array($u['role_slug'], ['super_admin','director','dept_manager'], true)) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$status  = sanitize($_GET['status'] ?? '');
$q       = sanitize($_GET['q'] ?? '');
$params  = [];
$where   = '1=1';
if ($status === 'published')    { $where .= ' AND o.is_published = 1'; }
elseif ($status === 'draft')     { $where .= ' AND o.is_published = 0'; }
elseif ($status === 'featured')  { $where .= ' AND o.is_featured = 1'; }
if ($q !== '') { $where .= ' AND (o.title LIKE ? OR o.organization LIKE ?)'; $params[] = "%$q%"; $params[] = "%$q%"; }

$opps = [];
$tableMissing = false;
try {
    $stmt = db()->prepare("SELECT o.*, u.first_name AS uf, u.last_name AS ul
                           FROM opportunities o LEFT JOIN users u ON u.id = o.created_by
                           WHERE $where ORDER BY o.created_at DESC LIMIT 100");
    $stmt->execute($params);
    $opps = $stmt->fetchAll();
} catch (Throwable $e) {
    $tableMissing = true;
}

$badge = [
    'Scholarship'=>'badge-digital','Fellowship'=>'badge-mental','Grant'=>'badge-financial',
    'Internship'=>'bg-secondary','Competition'=>'bg-danger','Job'=>'bg-secondary',
    'Training'=>'badge-digital','Conference'=>'badge-mental','Exchange'=>'badge-financial',
    'Volunteer'=>'badge-mental','Entrepreneurship'=>'badge-financial','Other'=>'bg-secondary',
];
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div class="d-flex flex-wrap gap-2">
    <a href="?" class="btn btn-sm btn-navy">All</a>
    <a href="?status=published" class="btn btn-sm <?= $status==='published' ? 'btn-navy' : 'btn-outline-secondary' ?>">Published</a>
    <a href="?status=draft" class="btn btn-sm <?= $status==='draft' ? 'btn-navy' : 'btn-outline-secondary' ?>">Drafts</a>
    <a href="?status=featured" class="btn btn-sm <?= $status==='featured' ? 'btn-navy' : 'btn-outline-secondary' ?>">Featured</a>
  </div>
  <div class="d-flex flex-wrap gap-2">
    <form method="GET" class="d-flex align-items-center gap-1">
      <input type="text" name="q" class="form-control form-control-sm" placeholder="Search..." value="<?= e($q) ?>" style="width:180px;">
      <button class="btn btn-outline-secondary btn-sm" aria-label="Search opportunities"><i class="fa fa-magnifying-glass"></i></button>
    </form>
    <a href="<?= APP_URL ?>/modules/opportunities/create.php" class="btn btn-gold btn-sm"><i class="fa fa-plus me-1"></i>New Opportunity</a>
  </div>
</div>

<div class="card card-shadow border-0">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-star me-2"></i>Opportunities</h6>
  </div>
  <div class="card-body pt-0">
    <?php if ($tableMissing): ?>
      <div class="alert alert-warning">
        <i class="fa fa-triangle-exclamation me-2"></i>The <code>opportunities</code> table was not found. Import
        <code>database/opportunities.sql</code> into your database to enable opportunity management.
      </div>
    <?php elseif ($opps): ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead class="table-light">
            <tr>
              <th>Image</th><th>Title</th><th>Organization</th><th>Category</th><th>Deadline</th><th>Status</th><th>Featured</th><th style="width:200px">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($opps as $o): ?>
              <tr>
                <td>
                  <?php $oImgUrl = uploadedMediaUrl($o['image'] ?? null, 'opportunities'); ?>
                  <?php if ($oImgUrl !== ''): ?>
                    <img src="<?= e($oImgUrl) ?>" alt="" width="48" height="36" style="object-fit:cover;border-radius:6px;">
                  <?php else: ?>
                    <span class="badge bg-light text-dark">—</span>
                  <?php endif; ?>
                </td>
                <td class="fw-600"><?= e($o['title']) ?></td>
                <td><?= $o['organization'] ? e($o['organization']) : '—' ?></td>
                <td><span class="badge <?= $badge[$o['category']] ?? 'bg-secondary' ?>"><?= e($o['category']) ?></span></td>
                <td><?= $o['deadline'] ? formatDate($o['deadline']) : '—' ?></td>
                <td>
                  <?= $o['is_published'] ? '<span class="badge bg-success">Published</span>' : '<span class="badge bg-secondary">Draft</span>' ?>
                </td>
                <td><?= $o['is_featured'] ? '<span class="badge bg-warning text-dark">Featured</span>' : '<span class="text-gray small">—</span>' ?></td>
                <td>
                  <div class="d-flex flex-wrap gap-1">
                    <form method="post" action="<?= APP_URL ?>/modules/opportunities/action.php" class="d-inline" onsubmit="return confirm('Toggle published status for this opportunity?');">
                      <?= csrfField() ?>
                      <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                      <input type="hidden" name="action" value="<?= $o['is_published'] ? 'unpublish' : 'publish' ?>">
                      <button class="btn btn-sm btn-outline-secondary" title="Publish / Unpublish"><i class="fa fa-eye"></i></button>
                    </form>
                    <form method="post" action="<?= APP_URL ?>/modules/opportunities/action.php" class="d-inline">
                      <?= csrfField() ?>
                      <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                      <input type="hidden" name="action" value="<?= $o['is_featured'] ? 'unfeature' : 'feature' ?>">
                      <button class="btn btn-sm btn-outline-warning" title="Toggle featured"><i class="fa fa-star"></i></button>
                    </form>
                    <a href="<?= APP_URL ?>/modules/opportunities/edit.php?id=<?= (int)$o['id'] ?>" class="btn btn-sm btn-outline-primary" title="Edit"><i class="fa fa-pen"></i></a>
                    <a href="<?= APP_URL ?>/pages/opportunity-detail.php?id=<?= (int)$o['id'] ?>" target="_blank" class="btn btn-sm btn-outline-info" title="View"><i class="fa fa-eye"></i></a>
                    <form method="post" action="<?= APP_URL ?>/modules/opportunities/action.php" class="d-inline" onsubmit="return confirm('Delete this opportunity permanently?');">
                      <?= csrfField() ?>
                      <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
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
        No opportunities found. <a href="<?= APP_URL ?>/modules/opportunities/create.php">Create your first opportunity</a>.
      </p>
    <?php endif; ?>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>