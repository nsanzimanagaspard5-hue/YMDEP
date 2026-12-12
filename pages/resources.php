<?php
/**
 * pages/resources.php - YMDEP Resources library
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
$pageTitle       = 'Learning Resources';
$pageDescription = 'Browse and download YEI learning resources — PDFs, documents, videos, presentations and more, organized by pillar.';
$pagePillar      = '';

$filter_pillar   = sanitize($_GET['pillar']   ?? '');
$filter_type     = sanitize($_GET['type']     ?? '');
$filter_q        = sanitize($_GET['q']        ?? '');
$filter_fac      = (int)($_GET['facilitator'] ?? 0);

// Add the approval columns if this installation predates the content-review
// workflow, so this public page can never break before/without a manual import.
ensureContentApprovalColumns();

$where  = [];
$params = [];
if (in_array($filter_pillar, ['digital_literacy','mental_health','financial_literacy'], true)) {
    $where[] = 'r.pillar = ?'; $params[] = $filter_pillar;
}
if ($filter_type !== '') {
    $where[] = 'r.resource_type = ?'; $params[] = $filter_type;
}
if ($filter_fac > 0) {
    $where[] = 'r.uploader_id = ?'; $params[] = $filter_fac;
}
if ($filter_q !== '') {
    $where[] = '(r.title LIKE ? OR r.description LIKE ?)';
    $params[] = '%' . $filter_q . '%'; $params[] = '%' . $filter_q . '%';
}
$where[] = 'r.is_public = 1';
// Only APPROVED resources reach the public library. A facilitator's upload stays
// hidden here until an admin/mentor approves it (approval_status column added by
// database/ymdep.sql; existing rows default to 'approved' so nothing disappears).
if (tableHasColumn('resources', 'approval_status')) {
    $where[] = "r.approval_status = 'approved'";
}
$whereSql = 'WHERE ' . implode(' AND ', $where);

$resources = [];
$facilitators = [];
try {
    $facilitators = db()->query("SELECT u.id, u.first_name, u.last_name FROM users u JOIN roles r ON r.id = u.role_id WHERE r.slug = 'facilitator' AND u.is_active = 1 ORDER BY u.first_name")->fetchAll();
    $stmt = db()->prepare("SELECT r.*, u.first_name, u.last_name, s.title AS session_title
        FROM resources r
        JOIN users u ON u.id = r.uploader_id
        LEFT JOIN sessions s ON s.id = r.session_id
        $whereSql ORDER BY r.created_at DESC LIMIT 48");
    $stmt->execute($params);
    $resources = $stmt->fetchAll();
} catch (Throwable $e) {
    $resources = [];
}

$typeMeta = [
    'pdf'  => ['fa-file-pdf',   'text-danger'],
    'docx' => ['fa-file-word',  'text-primary'],
    'pptx' => ['fa-file-powerpoint','text-warning'],
    'image'=> ['fa-file-image', 'text-success'],
    'video'=> ['fa-file-video', 'text-info'],
    'link' => ['fa-link',       'text-navy'],
    'other'=> ['fa-file',       'text-secondary'],
];
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="page-header">
  <div class="container">
    <nav aria-label="breadcrumb"><ol class="breadcrumb">
      <li class="breadcrumb-item"><a href="<?= APP_URL ?>/">Home</a></li>
      <li class="breadcrumb-item active">Resources</li>
    </ol></nav>
    <h1>Learning Resources</h1>
    <p class="mb-0" style="color:rgba(255,255,255,.85);">Free materials to support your learning journey.</p>
  </div>
</section>

<section class="section pt-2">
  <div class="container">
    <!-- Filters -->
    <div class="form-card mb-4">
      <form method="get" action="<?= $_SERVER['PHP_SELF'] ?>" class="row g-3 align-items-end">
        <div class="col-md-3">
          <label class="form-label" for="q">Search</label>
          <input class="form-control" type="text" id="q" name="q" value="<?= e($filter_q) ?>" placeholder="Search resources...">
        </div>
        <div class="col-md-3">
          <label class="form-label" for="pillar">Pillar</label>
          <select class="form-select" id="pillar" name="pillar">
            <option value="">All Pillars</option>
            <option value="digital_literacy"   <?= $filter_pillar === 'digital_literacy'   ? 'selected' : '' ?>>Digital Literacy</option>
            <option value="mental_health"      <?= $filter_pillar === 'mental_health'      ? 'selected' : '' ?>>Mental Health</option>
            <option value="financial_literacy" <?= $filter_pillar === 'financial_literacy' ? 'selected' : '' ?>>Financial Literacy</option>
          </select>
        </div>
        <div class="col-md-3">
          <label class="form-label" for="type">Resource Type</label>
          <select class="form-select" id="type" name="type">
            <option value="">All Types</option>
            <?php foreach (['pdf'=>'PDF','docx'=>'Document','pptx'=>'Presentation','image'=>'Image','video'=>'Video','link'=>'External Link'] as $v => $l): ?>
              <option value="<?= $v ?>" <?= $filter_type === $v ? 'selected' : '' ?>><?= $l ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-3">
          <label class="form-label" for="facilitator">Uploaded By</label>
          <select class="form-select" id="facilitator" name="facilitator">
            <option value="0">Anyone</option>
            <?php foreach ($facilitators as $f): ?>
              <option value="<?= $f['id'] ?>" <?= $filter_fac === (int)$f['id'] ? 'selected' : '' ?>><?= e($f['first_name'] . ' ' . $f['last_name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-3">
          <button class="btn btn-navy w-100" type="submit"><i class="fa fa-filter me-1"></i>Apply Filters</button>
        </div>
      </form>
    </div>

    <?php if (!$resources): ?>
      <div class="text-center py-5">
        <i class="fa fa-folder-open text-muted" style="font-size:3rem;"></i>
        <h4 class="mt-3">No resources found</h4>
        <p class="text-gray">Resources will appear here once sessions publish their materials.</p>
      </div>
    <?php else: ?>
      <div class="row g-4">
        <?php foreach ($resources as $r):
          [$icon, $iconColor] = $typeMeta[$r['resource_type']] ?? $typeMeta['other'];
          $downloadUrl = APP_URL . '/api/resource.php?action=download&id=' . (int)$r['id'];
          ?>
          <div class="col-md-6 col-lg-4">
            <div class="resource-card">
              <div class="d-flex align-items-start gap-3">
                <div class="resource-type-icon"><i class="fa <?= $icon ?> <?= $iconColor ?>"></i></div>
                <div class="flex-grow-1">
                  <span class="badge <?= pillarBadgeClass($r['pillar']) ?> mb-1"><?= pillarLabel($r['pillar']) ?></span>
                  <h6 class="mb-1"><?= e($r['title']) ?></h6>
                  <div class="small text-gray mb-2">
                    <i class="fa fa-user me-1"></i><?= e($r['first_name'] . ' ' . $r['last_name']) ?>
                    <span class="mx-1">•</span><?= formatDate($r['created_at']) ?>
                  </div>
                  <?php if ($r['description']): ?><p class="small text-gray mb-2"><?= e(mb_strimwidth($r['description'], 0, 90, '…')) ?></p><?php endif; ?>
                  <div class="d-flex gap-2">
                    <?php if ($r['resource_type'] === 'link' && $r['external_url']): ?>
                      <a href="<?= e($r['external_url']) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-digital"><i class="fa fa-arrow-up-right-from-square me-1"></i>Open Link</a>
                    <?php elseif ($r['file_path']): ?>
                      <a href="<?= $downloadUrl ?>" class="btn btn-sm btn-navy"><i class="fa fa-download me-1"></i>Download</a>
                    <?php endif; ?>
                    <?php if (isLoggedIn()): ?>
                      <button type="button" class="btn btn-sm btn-outline-secondary" data-bookmark="<?= (int)$r['id'] ?>" aria-pressed="false" aria-label="Bookmark resource">
                        <i class="fa-regular fa-bookmark"></i>
                      </button>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>