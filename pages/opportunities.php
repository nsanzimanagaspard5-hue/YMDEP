<?php
/**
 * pages/opportunities.php
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
$pageTitle       = 'Opportunities';
$pageDescription = 'Scholarships, fellowships, grants, internships, competitions and more — YEI shares the best opportunities for Rwandan youth.';
$pagePillar      = '';

$category = sanitize($_GET['category'] ?? '');
$search   = sanitize($_GET['q'] ?? '');
$page     = max(1, (int)($_GET['page'] ?? 1));
$perPage  = 9;

$opportunities = [];
$total         = 0;
$categories    = [];

try {
    // Fetch categories for filter
    $categories = db()->query("SELECT DISTINCT category FROM opportunities WHERE is_published = 1 ORDER BY category")->fetchAll(PDO::FETCH_COLUMN);

    $where  = "WHERE is_published = 1";
    $params = [];
    if ($category) { $where .= " AND category = ?"; $params[] = $category; }
    if ($search)   { $where .= " AND (title LIKE ? OR organization LIKE ? OR description LIKE ?)"; $params[] = "%$search%"; $params[] = "%$search%"; $params[] = "%$search%"; }

    $countStmt = db()->prepare("SELECT COUNT(*) FROM opportunities $where");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $offset = ($page - 1) * $perPage;
    $stmt   = db()->prepare("SELECT * FROM opportunities $where ORDER BY is_featured DESC, deadline ASC, created_at DESC LIMIT $perPage OFFSET $offset");
    $stmt->execute($params);
    $opportunities = $stmt->fetchAll();
} catch (Throwable $e) { $opportunities = []; }

$totalPages = max(1, (int)ceil($total / $perPage));

$catIcons = [
    'Scholarship'   => 'fa-graduation-cap',
    'Fellowship'    => 'fa-award',
    'Grant'         => 'fa-hand-holding-dollar',
    'Internship'    => 'fa-briefcase',
    'Competition'   => 'fa-trophy',
    'Job'           => 'fa-building',
    'Training'      => 'fa-chalkboard-user',
    'Conference'    => 'fa-microphone',
    'Exchange'      => 'fa-plane',
    'Volunteer'     => 'fa-hand-holding-heart',
    'Entrepreneurship' => 'fa-rocket',
    'Other'         => 'fa-star',
];
$catColors = [
    'Scholarship'   => '#2E75B6',
    'Fellowship'    => '#2E8B57',
    'Grant'         => '#C9971A',
    'Internship'    => '#1F3864',
    'Competition'   => '#e74c3c',
    'Job'           => '#6c757d',
    'Training'      => '#2E75B6',
    'Conference'    => '#2E8B57',
    'Exchange'      => '#C9971A',
    'Volunteer'     => '#2E8B57',
    'Entrepreneurship' => '#C9971A',
    'Other'         => '#1F3864',
];
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<style>
/* Opportunity cards — consistent media area, aligned actions. */
.opp-card { display:flex; flex-direction:column; height:100%; background:#fff; border:1px solid var(--border, #e5e7eb);
  border-top:4px solid var(--opp-accent, #1F3864); border-radius:var(--radius, 14px); overflow:hidden;
  transition:box-shadow .25s, transform .25s; }
.opp-card:hover { box-shadow:var(--shadow-md, 0 12px 32px rgba(15,23,42,.12)); transform:translateY(-2px); }
.opp-card-media { position:relative; display:block; height:190px; overflow:hidden;
  background:linear-gradient(135deg, #1F3864, #2E75B6); }
.opp-card-media img { width:100%; height:100%; object-fit:cover; display:block; transition:transform .3s; }
.opp-card:hover .opp-card-media img { transform:scale(1.04); }
.opp-card-fallback { position:absolute; inset:0; display:flex; align-items:center; justify-content:center;
  color:rgba(255,255,255,.88); font-size:3rem; }
.opp-badge-cat { position:absolute; left:.7rem; bottom:.7rem; font-size:.72rem; }
.opp-badge-featured { position:absolute; right:.7rem; top:.7rem; background:#ffd878; color:#1F3864; font-size:.72rem; }
.opp-badge-closed { position:absolute; left:.7rem; top:.7rem; background:#6c757d; color:#fff; font-size:.72rem; }
.opp-card-body { padding:1.1rem 1.2rem 1.25rem; display:flex; flex-direction:column; flex:1 1 auto; min-width:0; }
.opp-card-org { font-size:.8rem; color:#6b7280; margin-bottom:.35rem; }
.opp-card-title { font-size:1.03rem; line-height:1.4; margin-bottom:.55rem;
  display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; min-height:2.8em; }
.opp-card-title a { color:var(--navy, #1F3864); text-decoration:none; }
.opp-card-title a:hover { color:#a97c10; }
.opp-card-desc { font-size:.88rem; color:#5b6577; margin-bottom:.9rem;
  display:-webkit-box; -webkit-line-clamp:3; -webkit-box-orient:vertical; overflow:hidden; }
.opp-card-body .btn { margin-top:auto; }
@media (max-width:575.98px){ .opp-card-media { height:210px; } }
</style>

<!-- Page header -->
<section class="page-header">
  <div class="container">
    <nav aria-label="breadcrumb"><ol class="breadcrumb">
      <li class="breadcrumb-item"><a href="<?= APP_URL ?>/">Home</a></li>
      <li class="breadcrumb-item active">Opportunities</li>
    </ol></nav>
    <h1><i class="fa fa-star me-2"></i>Opportunities</h1>
    <p class="mb-0" style="color:rgba(255,255,255,.85);">Scholarships, fellowships, grants, internships, competitions and more — curated for Rwandan youth.</p>
  </div>
</section>

<section class="section">
  <div class="container">

    <!-- Filter bar -->
    <div class="filter-bar mb-4">
      <form method="GET" class="row g-3 align-items-end">
        <div class="col-md-5">
          <label class="form-label">Search Opportunities</label>
          <div class="input-group">
            <span class="input-group-text"><i class="fa fa-search"></i></span>
            <input type="text" name="q" class="form-control" placeholder="Search by title, organization..." value="<?= e($search) ?>">
          </div>
        </div>
        <div class="col-md-4">
          <label class="form-label">Category</label>
          <select name="category" class="form-select">
            <option value="">All Categories</option>
            <?php foreach (array_keys($catIcons) as $cat): ?>
              <option value="<?= e($cat) ?>"<?= $category === $cat ? ' selected' : '' ?>><?= e($cat) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-3">
          <button type="submit" class="btn btn-navy w-100"><i class="fa fa-filter me-2"></i>Filter</button>
        </div>
      </form>
    </div>

    <!-- Category pills -->
    <div class="d-flex flex-wrap gap-2 mb-4">
      <a href="<?= APP_URL ?>/pages/opportunities.php" class="btn btn-sm <?= !$category ? 'btn-navy' : 'btn-outline-secondary' ?>">All</a>
      <?php foreach (array_keys($catIcons) as $cat): ?>
        <a href="?category=<?= urlencode($cat) ?>" class="btn btn-sm <?= $category === $cat ? 'btn-navy' : 'btn-outline-secondary' ?>">
          <i class="fa <?= $catIcons[$cat] ?> me-1"></i><?= $cat ?>
        </a>
      <?php endforeach; ?>
    </div>

    <!-- Results count -->
    <?php if ($search || $category): ?>
      <p class="text-gray mb-4"><strong><?= $total ?></strong> opportunit<?= $total === 1 ? 'y' : 'ies' ?> found<?= $search ? ' for "' . e($search) . '"' : '' ?><?= $category ? ' in ' . e($category) : '' ?>.</p>
    <?php endif; ?>

    <!-- Opportunity cards -->
    <?php if ($opportunities): ?>
      <div class="row g-4">
        <?php foreach ($opportunities as $opp):
          $color = $catColors[$opp['category']] ?? '#1F3864';
          $icon  = $catIcons[$opp['category']] ?? 'fa-star';
          $isExpired = $opp['deadline'] && strtotime($opp['deadline']) < time();
        ?>
          <div class="col-md-6 col-lg-4">
            <?php $oppImgUrl = uploadedMediaUrl($opp['image'] ?? null, 'opportunities'); ?>
            <article class="opp-card" style="--opp-accent:<?= $color ?>;">
              <a href="<?= APP_URL ?>/pages/opportunity-detail.php?id=<?= (int)$opp['id'] ?>"
                 class="opp-card-media" aria-label="<?= e((string)$opp['title']) ?>">
                <?php if ($oppImgUrl !== ''): ?>
                  <img src="<?= e($oppImgUrl) ?>" alt="<?= e((string)$opp['title']) ?>" loading="lazy">
                <?php else: ?>
                  <span class="opp-card-fallback"><i class="fa <?= $icon ?>"></i></span>
                <?php endif; ?>
                <span class="badge opp-badge-cat" style="background:<?= $color ?>;"><?= e((string)$opp['category']) ?></span>
                <?php if ($opp['is_featured']): ?>
                  <span class="badge opp-badge-featured"><i class="fa fa-star me-1"></i>Featured</span>
                <?php endif; ?>
                <?php if ($isExpired): ?>
                  <span class="badge opp-badge-closed">Closed</span>
                <?php endif; ?>
              </a>

              <div class="opp-card-body">
                <div class="opp-card-org"><i class="fa <?= $icon ?> me-1" style="color:<?= $color ?>;"></i><?= e((string)$opp['organization']) ?></div>
                <h5 class="opp-card-title">
                  <a href="<?= APP_URL ?>/pages/opportunity-detail.php?id=<?= (int)$opp['id'] ?>"><?= e((string)$opp['title']) ?></a>
                </h5>
                <p class="opp-card-desc"><?= e(mb_strimwidth(strip_tags((string)$opp['description']), 0, 150, '…')) ?></p>

                <div class="d-flex flex-wrap gap-2 mb-3">
                  <?php if ($opp['location']): ?>
                    <span class="pill-tag"><i class="fa fa-location-dot me-1"></i><?= e((string)$opp['location']) ?></span>
                  <?php endif; ?>
                  <?php if ($opp['deadline']): ?>
                    <span class="pill-tag <?= $isExpired ? 'text-danger' : '' ?>">
                      <i class="fa fa-calendar me-1"></i>
                      <?= $isExpired ? 'Closed' : 'Deadline: ' . formatDate((string)$opp['deadline']) ?>
                    </span>
                  <?php endif; ?>
                </div>

                <a href="<?= APP_URL ?>/pages/opportunity-detail.php?id=<?= (int)$opp['id'] ?>" class="btn btn-sm btn-navy w-100">
                  View Details <i class="fa fa-arrow-right ms-1"></i>
                </a>
              </div>
            </article>
          </div>
        <?php endforeach; ?>
      </div>

      <!-- Pagination -->
      <?php if ($totalPages > 1): ?>
        <nav class="mt-5" aria-label="Opportunities pagination">
          <ul class="pagination justify-content-center">
            <?php if ($page > 1): ?>
              <li class="page-item"><a class="page-link" href="?page=<?= $page-1 ?>&category=<?= urlencode($category) ?>&q=<?= urlencode($search) ?>">Previous</a></li>
            <?php endif; ?>
            <?php for ($p = 1; $p <= $totalPages; $p++): ?>
              <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                <a class="page-link" href="?page=<?= $p ?>&category=<?= urlencode($category) ?>&q=<?= urlencode($search) ?>"><?= $p ?></a>
              </li>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
              <li class="page-item"><a class="page-link" href="?page=<?= $page+1 ?>&category=<?= urlencode($category) ?>&q=<?= urlencode($search) ?>">Next</a></li>
            <?php endif; ?>
          </ul>
        </nav>
      <?php endif; ?>

    <?php else: ?>
      <div class="empty-state">
        <i class="fa fa-star"></i>
        <h4>No opportunities found</h4>
        <p>Check back soon — new opportunities are added regularly.</p>
        <?php if ($search || $category): ?>
          <a href="<?= APP_URL ?>/pages/opportunities.php" class="btn btn-navy">View All Opportunities</a>
        <?php endif; ?>
      </div>
    <?php endif; ?>

  </div>
</section>

<!-- Application Tips -->
<section class="section section-alt">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">Application Tips</span>
      <h2 class="section-title">How to Apply Successfully</h2>
      <p class="section-sub mx-auto">Practical guidance to help you prepare strong applications and avoid common mistakes.</p>
    </div>
    <div class="row g-4">
      <?php
      $tips = [
        ['fa-file-lines','Prepare Your CV','Keep your CV clear, concise and up to date. Highlight relevant skills, education and experience. Use a professional format and proofread carefully.'],
        ['fa-envelope-open-text','Write a Strong Motivation Letter','Explain clearly why you want the opportunity, what you will contribute and how it aligns with your goals. Be specific and authentic.'],
        ['fa-clipboard-list','Read Eligibility Requirements','Always read the full eligibility criteria before applying. Applying when you do not qualify wastes your time and the reviewer\'s.'],
        ['fa-folder-open','Organize Your Documents','Prepare all required documents in advance — certificates, transcripts, references and ID. Keep digital copies ready to upload.'],
        ['fa-calendar-check','Apply Before the Deadline','Never wait until the last day. Technical issues, missing documents or slow internet can cost you the opportunity.'],
        ['fa-magnifying-glass','Verify from Official Sources','Always confirm requirements and deadlines from the official application source. YEI shares opportunities in good faith but cannot guarantee external details.'],
      ];
      foreach ($tips as [$icon, $title, $desc]): ?>
        <div class="col-md-6 col-lg-4">
          <div class="feature-card h-100">
            <div class="f-icon navy-bg"><i class="fa <?= $icon ?>"></i></div>
            <h5><?= $title ?></h5>
            <p class="text-gray mb-0" style="font-size:.92rem;"><?= $desc ?></p>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>
