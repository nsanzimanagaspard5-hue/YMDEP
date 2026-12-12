<?php
/**
 * pages/programs/youth-in-action.php
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
$pageTitle       = 'Youth in Action';
$pageDescription = 'Youth in Action — YEI\'s fourth pillar empowering young people to identify opportunities, design projects, build solutions and create community impact across Rwanda.';
$pagePillar      = '';
?>
<?php include __DIR__ . '/../../includes/header.php'; ?>

<!-- IMAGE SLIDER HERO -->
<section style="position:relative;width:100%;height:520px;overflow:hidden;background:#1F3864;" id="yiaSlider" aria-label="Youth in Action photo slideshow">
  <?php
  $yiaSlides = [
    ['https://images.unsplash.com/photo-1593113598332-cd288d649433?w=1200&h=520&fit=crop&auto=format', 'Youth volunteering together in the community'],
    ['https://images.unsplash.com/photo-1488521787991-ed7bbaae773c?w=1200&h=520&fit=crop&auto=format', 'Young people planting trees for environmental conservation'],
    ['https://images.unsplash.com/photo-1529156069898-49953e39b3ac?w=1200&h=520&fit=crop&auto=format', 'Youth teamwork and collaboration on community projects'],
    ['https://images.unsplash.com/photo-1517486808906-6ca8b3f04846?w=1200&h=520&fit=crop&auto=format', 'Youth innovation and entrepreneurship in action'],
    ['https://images.unsplash.com/photo-1582213782179-e0d53f98f2ca?w=1200&h=520&fit=crop&auto=format', 'Young leaders supporting vulnerable community members'],
  ];
  foreach ($yiaSlides as $i => [$img, $alt]): ?>
    <div class="yia-slide<?= $i === 0 ? ' active' : '' ?>" style="position:absolute;inset:0;opacity:<?= $i === 0 ? '1' : '0' ?>;transition:opacity 1.1s ease-in-out;z-index:<?= $i === 0 ? '2' : '1' ?>;">
      <img src="<?= $img ?>" alt="<?= $alt ?>" style="width:100%;height:100%;object-fit:cover;display:block;" loading="<?= $i === 0 ? 'eager' : 'lazy' ?>">
      <div style="position:absolute;inset:0;background:linear-gradient(135deg,rgba(15,28,55,.80) 0%,rgba(15,28,55,.45) 60%,rgba(15,28,55,.20) 100%);"></div>
    </div>
  <?php endforeach; ?>

  <!-- Overlay content -->
  <div style="position:absolute;inset:0;z-index:10;display:flex;align-items:center;">
    <div class="container">
      <nav aria-label="breadcrumb"><ol class="breadcrumb mb-3">
        <li class="breadcrumb-item"><a href="<?= APP_URL ?>/" style="color:rgba(255,255,255,.8);">Home</a></li>
        <li class="breadcrumb-item"><span style="color:rgba(255,255,255,.8);">Programs</span></li>
        <li class="breadcrumb-item active" style="color:#fff;">Youth in Action</li>
      </ol></nav>
      <span class="badge mb-3" style="background:#ffd878;color:#1F3864;font-size:.85rem;padding:.5rem 1rem;border-radius:30px;"><i class="fa fa-hands-holding-circle me-1"></i>Pillar 4 — Youth for Solution</span>
      <h1 style="color:#fff;font-weight:800;font-size:clamp(1.8rem,4vw,3rem);text-shadow:0 2px 12px rgba(0,0,0,.4);">Youth in Action</h1>
      <p style="color:rgba(255,255,255,.92);font-size:1.05rem;max-width:580px;">Young people are not only learning — they are taking action, creating solutions and building a better Rwanda. Join us.</p>
      <div class="d-flex flex-wrap gap-3 mt-3">
        <a href="<?= APP_URL ?>/auth/register.php" class="btn btn-lg" style="background:#ffd878;color:#1F3864;font-weight:700;border-radius:10px;"><i class="fa fa-user-plus me-2"></i>Get Involved</a>
        <a href="<?= APP_URL ?>/pages/opportunities.php" class="btn btn-outline-light btn-lg" style="border-radius:10px;"><i class="fa fa-star me-2"></i>View Opportunities</a>
      </div>
    </div>
  </div>

  <!-- Slider dots -->
  <div style="position:absolute;bottom:20px;left:50%;transform:translateX(-50%);display:flex;gap:8px;z-index:15;">
    <?php foreach ($yiaSlides as $i => $_): ?>
      <button class="yia-dot<?= $i === 0 ? ' active' : '' ?>" data-yia="<?= $i ?>"
              style="width:<?= $i === 0 ? '28px' : '10px' ?>;height:10px;border-radius:5px;background:<?= $i === 0 ? '#ffd878' : 'rgba(255,255,255,.5)' ?>;border:0;padding:0;cursor:pointer;transition:all .3s;"
              aria-label="Slide <?= $i + 1 ?>"></button>
    <?php endforeach; ?>
  </div>
  <!-- Arrows -->
  <button onclick="yiaGo(yiaCurrent-1)" style="position:absolute;left:16px;top:50%;transform:translateY(-50%);z-index:15;width:44px;height:44px;border-radius:50%;background:rgba(255,255,255,.15);border:1px solid rgba(255,255,255,.3);color:#fff;font-size:.95rem;cursor:pointer;" aria-label="Previous"><i class="fa fa-chevron-left"></i></button>
  <button onclick="yiaGo(yiaCurrent+1)" style="position:absolute;right:16px;top:50%;transform:translateY(-50%);z-index:15;width:44px;height:44px;border-radius:50%;background:rgba(255,255,255,.15);border:1px solid rgba(255,255,255,.3);color:#fff;font-size:.95rem;cursor:pointer;" aria-label="Next"><i class="fa fa-chevron-right"></i></button>
</section>

<script>
var yiaCurrent = 0;
var yiaSlides  = document.querySelectorAll('.yia-slide');
var yiaDots    = document.querySelectorAll('.yia-dot');
var yiaTimer;
function yiaGo(n) {
  yiaSlides[yiaCurrent].style.opacity = '0'; yiaSlides[yiaCurrent].style.zIndex = '1';
  yiaDots[yiaCurrent].style.width = '10px'; yiaDots[yiaCurrent].style.background = 'rgba(255,255,255,.5)';
  yiaCurrent = (n + yiaSlides.length) % yiaSlides.length;
  yiaSlides[yiaCurrent].style.opacity = '1'; yiaSlides[yiaCurrent].style.zIndex = '2';
  yiaDots[yiaCurrent].style.width = '28px'; yiaDots[yiaCurrent].style.background = '#ffd878';
}
yiaDots.forEach(function(d,i){ d.addEventListener('click', function(){ yiaGo(i); clearInterval(yiaTimer); yiaTimer = setInterval(function(){ yiaGo(yiaCurrent+1); }, 4500); }); });
yiaTimer = setInterval(function(){ yiaGo(yiaCurrent+1); }, 4500);
</script>

<!-- WHAT IS YOUTH IN ACTION -->
<section class="section section-alt">
  <div class="container">
    <div class="row align-items-center g-5">
      <div class="col-lg-6">
        <span class="kicker">Youth for Solution</span>
        <h2 class="section-title">What is Youth in Action?</h2>
        <p class="text-gray">Youth in Action is YEI's fourth pillar — based on the <strong>Youth for Solution: Applications &amp; Project Development</strong> program. It is designed to transform young people from learners into <strong>active creators of solutions</strong>.</p>
        <p class="text-gray">Participants are trained to identify challenges in their communities, find opportunities, develop ideas, build projects and create measurable impact — while working with mentors, partners and fellow youth across Rwanda.</p>
        <div class="row g-3 mt-2">
          <?php foreach ([
            ['fa-magnifying-glass','Identify Challenges','Spot real problems worth solving'],
            ['fa-lightbulb','Develop Ideas','Turn observations into actionable plans'],
            ['fa-hammer','Build Projects','Create community-based solutions'],
            ['fa-chart-line','Measure Impact','Document and share your achievements'],
          ] as [$ic,$tt,$dd]): ?>
            <div class="col-6">
              <div class="d-flex align-items-start gap-2">
                <div style="width:36px;height:36px;border-radius:9px;background:#1F3864;display:flex;align-items:center;justify-content:center;flex-shrink:0;"><i class="fa <?= $ic ?>" style="color:#ffd878;font-size:.9rem;"></i></div>
                <div><div class="fw-600" style="font-size:.9rem;"><?= $tt ?></div><div class="text-gray" style="font-size:.82rem;"><?= $dd ?></div></div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="col-lg-6">
        <div class="p-4 rounded-3" style="background:linear-gradient(135deg,#1F3864,#2c4a80);color:#fff;">
          <h5 style="color:#ffd878;"><i class="fa fa-quote-left me-2"></i>Our Purpose</h5>
          <p style="color:rgba(255,255,255,.9);font-size:.97rem;line-height:1.8;">YEI wants young people to <strong style="color:#ffd878;">identify challenges</strong>, learn useful skills, find opportunities, develop ideas, create projects, participate in community activities, work with others, create practical solutions and document their impact.</p>
          <p style="color:rgba(255,255,255,.8);font-size:.9rem;margin-bottom:0;">This is not just another classroom program. This is where learning becomes action.</p>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- WHAT YOU WILL LEARN — 7 DOCX activities -->
<section class="section">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">What You Will Learn &amp; Do</span>
      <h2 class="section-title">Program Activities</h2>
      <p class="section-sub mx-auto">Seven activity areas that take you from identifying opportunities to building funded, impactful projects.</p>
    </div>
    <div class="row g-4">

      <?php
      $yiaModules = [
        ['fa-magnifying-glass-dollar', '#2E75B6', 'Identifying Opportunities',
         'Learn how to find and apply for scholarships, fellowships, grants, competitions and internships — turning awareness into real opportunities for your future.',
         ['Scholarships','Fellowships','Grants','Competitions','Internships']],
        ['fa-file-pen', '#2E8B57', 'Application and Career Document Writing',
         'Master the art of writing strong applications — from CVs and motivation letters to proposals and concept notes that get noticed.',
         ['Proposal Writing','CV Writing','Motivation Letter Writing','Concept Note Writing']],
        ['fa-earth-africa', '#C9971A', 'SDG-Based Project Design',
         'Design projects that address real community needs and align with the Sustainable Development Goals — creating solutions that matter.',
         ['SDG Alignment','Community Needs Assessment','Project Design','Social Impact Planning']],
        ['fa-store', '#1F3864', 'Social Enterprises and Innovative Solutions',
         'Develop social enterprises, innovative solutions and community-based projects that create lasting positive change.',
         ['Social Enterprise Development','Innovation Methodology','Community-Based Projects','Solution Prototyping']],
        ['fa-hand-holding-dollar', '#2E75B6', 'Funding Applications',
         'Learn how to prepare strong, compelling funding applications that attract donors, grants and investment for your projects.',
         ['Grant Writing','Donor Communication','Budget Planning','Funding Strategy']],
        ['fa-people-arrows', '#2E8B57', 'Mentorship and Partnerships',
         'Connect with experienced mentors, donors and partner organizations who can guide, support and amplify your work.',
         ['Mentor Matching','Partnership Building','Donor Engagement','Network Development']],
        ['fa-chart-bar', '#C9971A', 'Project Monitoring and Impact Documentation',
         'Learn how to monitor your projects, document activities, measure impact and communicate your achievements to the world.',
         ['Project Monitoring','Activity Documentation','Impact Measurement','Achievement Communication']],
      ];
      foreach ($yiaModules as $idx => [$icon, $color, $title, $desc, $tags]): ?>
        <div class="col-md-6 col-lg-4">
          <div class="feature-card h-100" style="border-left:4px solid <?= $color ?>;">
            <div class="d-flex align-items-center gap-3 mb-3">
              <div class="f-icon flex-shrink-0" style="background:<?= $color ?>;"><i class="fa <?= $icon ?>"></i></div>
              <div>
                <div class="fw-600" style="font-size:.78rem;text-transform:uppercase;letter-spacing:1px;color:<?= $color ?>;">Activity <?= $idx + 1 ?></div>
                <h5 class="mb-0"><?= $title ?></h5>
              </div>
            </div>
            <p class="text-gray mb-3" style="font-size:.93rem;"><?= $desc ?></p>
            <div class="d-flex flex-wrap gap-1">
              <?php foreach ($tags as $tag): ?>
                <span class="pill-tag"><?= $tag ?></span>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      <?php endforeach; ?>

      <!-- CTA card -->
      <div class="col-md-6 col-lg-4">
        <div class="h-100 d-flex flex-column justify-content-center align-items-center text-center p-4 rounded-3" style="background:linear-gradient(135deg,#1F3864,#2c4a80);color:#fff;min-height:200px;">
          <i class="fa fa-hands-holding-circle mb-3" style="font-size:2.5rem;color:#ffd878;"></i>
          <h5 style="color:#fff;">Ready to Take Action?</h5>
          <p style="color:rgba(255,255,255,.85);font-size:.9rem;">Join Youth in Action and start building solutions for Rwanda.</p>
          <a href="<?= APP_URL ?>/auth/register.php" class="btn mt-2" style="background:#ffd878;color:#1F3864;font-weight:700;border-radius:8px;">Join Now</a>
        </div>
      </div>

    </div>
  </div>
</section>

<!-- COMMUNITY GALLERY (admin-shared youth works) -->
<?php
// Community works shared by the admin under the "Youth in Action" pillar.
$communityWorks = [];
try {
    $stmt = db()->prepare("SELECT * FROM youth_activities WHERE is_published = 1 ORDER BY created_at DESC, activity_date DESC LIMIT 24");
    $stmt->execute();
    $communityWorks = $stmt->fetchAll();
} catch (Throwable $e) {
    $communityWorks = [];
}
?>
<section class="section" id="yia-community">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">Youth Community Work, Photo &amp; Video</span>
      <h2 class="section-title">Youth in Action — Community Works</h2>
      <p class="section-sub mx-auto">Real photos, videos and stories of young people taking action across Rwanda — shared by our team.</p>
    </div>

    <?php if ($communityWorks): ?>
      <div class="row g-4">
        <?php foreach ($communityWorks as $w): ?>
          <div class="col-md-6 col-lg-4">
            <div class="feature-card h-100">
              <div class="yia-media mb-3" style="position:relative;border-radius:12px;overflow:hidden;">
                <?php if ($w['activity_type'] === 'video' && $w['media_path']): ?>
                  <?php if (strtolower(pathinfo($w['media_path'], PATHINFO_EXTENSION)) === 'mp4' || strtolower(pathinfo($w['media_path'], PATHINFO_EXTENSION)) === 'mov'): ?>
                    <video controls preload="none" style="width:100%;height:200px;object-fit:cover;background:#0d1b33;">
                      <source src="<?= APP_URL ?>/uploads/<?= e($w['media_path']) ?>" type="video/mp4">
                      Your browser does not support video playback.
                    </video>
                  <?php else: ?>
                    <?php if ($w['thumbnail_path']): ?>
                      <img src="<?= APP_URL ?>/uploads/<?= e($w['thumbnail_path']) ?>" alt="<?= e($w['title']) ?>" style="width:100%;height:200px;object-fit:cover;" loading="lazy">
                    <?php else: ?>
                      <div class="d-flex align-items-center justify-content-center" style="height:200px;background:#0d1b33;">
                        <i class="fa fa-video text-white" style="font-size:3rem;"></i>
                      </div>
                    <?php endif; ?>
                  <?php endif; ?>
                <?php elseif ($w['media_path']): ?>
                  <a href="<?= APP_URL ?>/uploads/<?= e($w['media_path']) ?>" target="_blank" rel="noopener">
                    <img src="<?= APP_URL ?>/uploads/<?= e($w['media_path']) ?>" alt="<?= e($w['title']) ?>" style="width:100%;height:200px;object-fit:cover;" loading="lazy">
                  </a>
                <?php else: ?>
                  <div class="d-flex align-items-center justify-content-center" style="height:200px;background:var(--gray-bg);">
                    <i class="fa <?= $w['activity_type']==='activity' ? 'fa-hands-holding-circle' : 'fa-images' ?>" style="font-size:3rem;color:#1F3864;"></i>
                  </div>
                <?php endif; ?>

                <?php if ($w['activity_type'] !== 'photo'): ?>
                  <span class="badge" style="position:absolute;top:10px;left:10px;background:rgba(15,28,55,.78);color:#fff;">
                    <i class="fa <?= $w['activity_type']==='video' ? 'fa-video' : 'fa-hands-holding-circle' ?> me-1"></i><?= e(ucfirst($w['activity_type'])) ?></span>
                <?php endif; ?>
              </div>

              <h5 class="mb-1"><?= e($w['title']) ?></h5>
              <?php if ($w['activity_date']): ?><div class="small text-gray"><i class="fa fa-calendar-day me-1"></i><?= formatDate($w['activity_date']) ?><?= $w['location'] ? ' &middot; ' . e($w['location']) : '' ?></div><?php endif; ?>
              <?php if ($w['description']): ?><p class="text-gray mb-0 small" style="font-size:.87rem;"><?= e(mb_strimwidth($w['description'], 0, 160, '…')) ?></p><?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="text-center py-5">
        <i class="fa fa-hands-holding-circle text-muted" style="font-size:3rem;"></i>
        <h4 class="mt-3">Community works coming soon</h4>
        <p class="text-gray">Photos, videos and stories of youth in action across Rwanda will be shared here.</p>
      </div>
    <?php endif; ?>
  </div>
</section>
<!-- OPPORTUNITIES LINK -->
<section class="section section-alt">
  <div class="container">
    <div class="cta-band">
      <h2>Find Your Next Opportunity</h2>
      <p class="mx-auto mb-4" style="max-width:560px;">Youth in Action connects you with scholarships, fellowships, grants, competitions and internships — all in one place.</p>
      <div class="d-flex flex-wrap gap-3 justify-content-center">
        <a href="<?= APP_URL ?>/pages/opportunities.php" class="btn btn-gold btn-lg"><i class="fa fa-star me-2"></i>Browse Opportunities</a>
        <a href="<?= APP_URL ?>/auth/register.php" class="btn btn-outline-light btn-lg">Create Free Account</a>
      </div>
    </div>
  </div>
</section>

<?php
/* ── YMDEP AI (separate intelligent assistant) context for this program ── */
$aiContextType  = 'general';
$aiContextId    = 'youth_in_action';
$aiContextLabel = 'Youth in Action';
?>

<!-- YMDEP AI — program assistant -->
<section class="section section-alt">
  <div class="container">
    <div class="text-center mb-4">
      <span class="kicker center">Intelligent Assistant</span>
      <h2 class="section-title">Ask YEI AI</h2>
      <p class="section-sub mx-auto">Your intelligent learning and opportunity assistant. Ask about this program, learning paths, resources, articles or current opportunities.</p>
    </div>
    <div class="row justify-content-center">
      <div class="col-12 col-lg-10 col-xl-9">
        <?php include __DIR__ . '/../../includes/ai/embed.php'; ?>
      </div>
    </div>
  </div>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
