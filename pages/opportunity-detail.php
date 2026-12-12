<?php
/**
 * pages/opportunity-detail.php
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();

$id  = (int)($_GET['id'] ?? 0);
$opp = null;
try {
    $stmt = db()->prepare("SELECT * FROM opportunities WHERE id = ? AND is_published = 1");
    $stmt->execute([$id]);
    $opp = $stmt->fetch();
} catch (Throwable $e) { $opp = null; }

if (!$opp) {
    http_response_code(404);
    $pageTitle = 'Opportunity Not Found';
    include __DIR__ . '/../includes/header.php';
    echo '<div class="container py-5 text-center"><h2>Opportunity not found</h2><a href="' . APP_URL . '/pages/opportunities.php" class="btn btn-navy mt-3">Back to Opportunities</a></div>';
    include __DIR__ . '/../includes/footer.php';
    exit;
}

$pageTitle       = (string)$opp['title'] . ' — Opportunity';
$pageDescription = mb_substr(trim(strip_tags((string)$opp['description'])), 0, 160);
$isExpired       = $opp['deadline'] && strtotime($opp['deadline']) < time();

$catColors = ['Scholarship'=>'#2E75B6','Fellowship'=>'#2E8B57','Grant'=>'#C9971A','Internship'=>'#1F3864','Competition'=>'#e74c3c','Job'=>'#6c757d','Training'=>'#2E75B6','Conference'=>'#2E8B57','Exchange'=>'#C9971A','Volunteer'=>'#2E8B57','Entrepreneurship'=>'#C9971A','Other'=>'#1F3864'];
$catIcons  = ['Scholarship'=>'fa-graduation-cap','Fellowship'=>'fa-award','Grant'=>'fa-hand-holding-dollar','Internship'=>'fa-briefcase','Competition'=>'fa-trophy','Job'=>'fa-building','Training'=>'fa-chalkboard-user','Conference'=>'fa-microphone','Exchange'=>'fa-plane','Volunteer'=>'fa-hand-holding-heart','Entrepreneurship'=>'fa-rocket','Other'=>'fa-star'];
$color = $catColors[$opp['category']] ?? '#1F3864';
$icon  = $catIcons[$opp['category']] ?? 'fa-star';
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="page-header" style="background:linear-gradient(135deg,<?= $color ?> 0%,#1F3864 100%);">
  <div class="container">
    <nav aria-label="breadcrumb"><ol class="breadcrumb">
      <li class="breadcrumb-item"><a href="<?= APP_URL ?>/">Home</a></li>
      <li class="breadcrumb-item"><a href="<?= APP_URL ?>/pages/opportunities.php">Opportunities</a></li>
      <li class="breadcrumb-item active"><?= e($opp['category']) ?></li>
    </ol></nav>
    <div class="d-flex align-items-center gap-3 mb-2">
      <div style="width:52px;height:52px;border-radius:14px;background:rgba(255,255,255,.2);display:flex;align-items:center;justify-content:center;flex-shrink:0;">
        <i class="fa <?= $icon ?>" style="color:#fff;font-size:1.4rem;"></i>
      </div>
      <div>
        <span class="badge" style="background:rgba(255,255,255,.2);color:#fff;font-size:.8rem;"><?= e($opp['category']) ?></span>
        <div style="color:rgba(255,255,255,.8);font-size:.9rem;"><?= e($opp['organization']) ?></div>
      </div>
    </div>
    <h1><?= e($opp['title']) ?></h1>
    <?php if ($isExpired): ?>
      <span class="badge bg-secondary">Application Closed</span>
    <?php elseif ($opp['deadline']): ?>
      <span class="badge" style="background:#ffd878;color:#1F3864;"><i class="fa fa-calendar me-1"></i>Deadline: <?= formatDate($opp['deadline']) ?></span>
    <?php endif; ?>
  </div>
</section>

<section class="section">
  <div class="container">
    <style>
      /* Opportunity details — static two-column layout. No sticky positioning,
         no fixed heights, so the page always grows with its content and the
         footer stays below everything. */
      .opp-detail-main, .opp-detail-side { min-width: 0; }
      .opp-detail-card { background:#fff; border:1px solid var(--border, #e5e7eb); border-radius:var(--radius, 14px);
        padding:1.5rem; box-shadow:var(--shadow-sm, 0 2px 10px rgba(15,23,42,.04)); overflow-wrap:anywhere; }
      .opp-detail-cover { border-radius:.75rem; overflow:hidden; background:#eef1f6; margin-bottom:1.3rem; }
      .opp-detail-cover img { width:100%; height:auto; max-height:420px; object-fit:cover; display:block; }
      .opp-detail-title { font-family:var(--font-head, inherit); font-weight:800; color:var(--navy, #1F3864);
        font-size:1.65rem; line-height:1.3; overflow-wrap:anywhere; }
      .opp-detail-body { color:#44506a; font-size:.97rem; line-height:1.8; overflow-wrap:anywhere; }
      .opp-detail-section + .opp-detail-section { margin-top:1.25rem; padding-top:1.25rem;
        border-top:1px solid var(--border, #e5e7eb); }
      .opp-detail-section h2 { font-size:1.05rem; font-weight:700; color:var(--navy, #1F3864); margin-bottom:.6rem; }
      .opp-side-list { list-style:none; padding:0; margin:0; }
      .opp-side-list li { display:flex; gap:.65rem; align-items:flex-start; padding:.6rem 0;
        border-bottom:1px dashed var(--border, #e5e7eb); font-size:.9rem; color:#44506a; }
      .opp-side-list li:last-child { border-bottom:0; }
      .opp-side-list i { color:#2E75B6; width:18px; text-align:center; margin-top:.2rem; flex:0 0 18px; }
      .opp-side-eligibility { background:#f7f9fc; border:1px solid var(--border,#e5e7eb); border-radius:.55rem;
        padding:.7rem .8rem; font-size:.86rem; color:#5b6577; line-height:1.6; margin-top:1rem; }
      @media (max-width:991.98px){ .opp-detail-card { padding:1.2rem; } .opp-detail-title { font-size:1.4rem; } }
    </style>

    <div class="row g-4 align-items-start">

      <!-- Main content -->
      <div class="col-lg-8 opp-detail-main">
        <article class="opp-detail-card">
          <?php $oppImgUrl = uploadedMediaUrl($opp['image'] ?? null, 'opportunities'); ?>
          <?php if ($oppImgUrl !== ''): ?>
            <div class="opp-detail-cover">
              <img src="<?= e($oppImgUrl) ?>" alt="<?= e((string)$opp['title']) ?>">
            </div>
          <?php endif; ?>

          <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <span class="badge" style="background:<?= $color ?>1a;color:<?= $color ?>;"><?= e((string)$opp['category']) ?></span>
            <?php if (!empty($opp['is_featured'])): ?>
              <span class="badge" style="background:#ffd878;color:#1F3864;"><i class="fa fa-star me-1"></i>Featured</span>
            <?php endif; ?>
            <?php if ($isExpired): ?>
              <span class="badge bg-secondary">Application Closed</span>
            <?php endif; ?>
          </div>

          <h1 class="opp-detail-title mb-2"><?= e((string)$opp['title']) ?></h1>
          <p class="text-gray mb-4"><i class="fa fa-building me-2" style="color:<?= $color ?>;"></i><?= e((string)$opp['organization']) ?></p>

          <div class="opp-detail-section">
            <h2><i class="fa <?= $icon ?> me-2" style="color:<?= $color ?>;"></i>About This Opportunity</h2>
            <div class="opp-detail-body"><?= nl2br(e((string)$opp['description'])) ?></div>
          </div>

          <?php if (!empty($opp['eligibility'])): ?>
            <div class="opp-detail-section">
              <h2><i class="fa fa-user-check me-2 text-mental"></i>Eligibility</h2>
              <div class="opp-detail-body"><?= nl2br(e((string)$opp['eligibility'])) ?></div>
            </div>
          <?php endif; ?>

          <?php if (!empty($opp['benefits'])): ?>
            <div class="opp-detail-section">
              <h2><i class="fa fa-gift me-2 text-financial"></i>Benefits</h2>
              <div class="opp-detail-body"><?= nl2br(e((string)$opp['benefits'])) ?></div>
            </div>
          <?php endif; ?>

          <?php if (!empty($opp['requirements'])): ?>
            <div class="opp-detail-section">
              <h2><i class="fa fa-clipboard-list me-2 text-navy"></i>Application Requirements</h2>
              <div class="opp-detail-body"><?= nl2br(e((string)$opp['requirements'])) ?></div>
            </div>
          <?php endif; ?>

          <?php if (!empty($opp['application_instructions'])): ?>
            <div class="opp-detail-section">
              <h2><i class="fa fa-paper-plane me-2 text-digital"></i>How to Apply</h2>
              <div class="opp-detail-body"><?= nl2br(e((string)$opp['application_instructions'])) ?></div>
            </div>
          <?php endif; ?>

          <?php if (!empty($opp['tips'])): ?>
            <div class="opp-detail-section">
              <h2><i class="fa fa-lightbulb me-2 text-financial"></i>Applicant Tips</h2>
              <div class="opp-detail-body"><?= nl2br(e((string)$opp['tips'])) ?></div>
            </div>
          <?php endif; ?>

          <?php if (!empty($opp['notes'])): ?>
            <div class="opp-detail-section">
              <h2><i class="fa fa-circle-info me-2 text-digital"></i>Additional Information</h2>
              <div class="opp-detail-body"><?= nl2br(e((string)$opp['notes'])) ?></div>
            </div>
          <?php endif; ?>
        </article>

        <div class="alert alert-warning mt-4 mb-0" style="font-size:.88rem;">
          <i class="fa fa-triangle-exclamation me-2"></i>YEI shares this opportunity in good faith. Always verify final requirements and deadlines from the official application source before submitting.
        </div>
      </div>

      <!-- Information sidebar -->
      <aside class="col-lg-4 opp-detail-side">
        <div class="opp-detail-card">
          <h2 class="h6 fw-700 mb-3" style="color:var(--navy);"><i class="fa fa-circle-info me-2"></i>Quick Information</h2>

          <ul class="opp-side-list">
            <li><i class="fa fa-tag"></i><span><strong class="d-block text-navy">Category</strong><?= e((string)$opp['category']) ?></span></li>
            <li><i class="fa fa-building"></i><span><strong class="d-block text-navy">Organization</strong><?= e((string)$opp['organization']) ?></span></li>
            <?php if (!empty($opp['location'])): ?>
              <li><i class="fa fa-location-dot"></i><span><strong class="d-block text-navy">Location</strong><?= e((string)$opp['location']) ?></span></li>
            <?php endif; ?>
            <?php if (!empty($opp['deadline'])): ?>
              <li><i class="fa fa-calendar"></i><span><strong class="d-block text-navy">Application Deadline</strong>
                <span class="<?= $isExpired ? 'text-danger' : 'text-success' ?> fw-600"><?= $isExpired ? 'Closed' : formatDate((string)$opp['deadline']) ?></span>
              </span></li>
            <?php endif; ?>
            <?php if (!empty($opp['is_featured'])): ?>
              <li><i class="fa fa-star"></i><span><strong class="d-block text-navy">Status</strong>Featured opportunity</span></li>
            <?php endif; ?>
          </ul>

          <?php if (trim((string)$opp['eligibility']) !== ''): ?>
            <div class="opp-side-eligibility">
              <strong class="text-navy d-block mb-1"><i class="fa fa-user-check me-1"></i>Eligibility summary</strong>
              <?= e(mb_strimwidth(trim(strip_tags((string)$opp['eligibility'])), 0, 220, '…')) ?>
            </div>
          <?php endif; ?>

          <div class="d-grid gap-2 mt-4">
            <?php $applyUrl = safeExternalUrl($opp['application_link'] ?? null); ?>
            <?php if ($applyUrl !== '' && !$isExpired): ?>
              <a href="<?= e($applyUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-navy">
                <i class="fa fa-external-link-alt me-2"></i>Apply Now
              </a>
            <?php elseif ($isExpired): ?>
              <span class="btn btn-secondary disabled">Application Closed</span>
            <?php endif; ?>

            <a href="<?= APP_URL ?>/pages/opportunities.php" class="btn btn-outline-navy">
              <i class="fa fa-arrow-left me-2"></i>Back to Opportunities
            </a>
          </div>
        </div>
      </aside>

    </div>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>
