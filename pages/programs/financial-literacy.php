<?php
/**
 * pages/programs/financial-literacy.php
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
$pageTitle       = 'Financial Literacy Program';
$pageDescription = 'Learn personal budgeting, financial discipline, youth savings groups, Ejo Heza and project-based opportunities with YEI Rwanda.';
$pagePillar      = 'financial_literacy';

$upcoming = [];
try {
    $stmt = db()->prepare("SELECT * FROM sessions WHERE pillar = 'financial_literacy' AND status = 'scheduled' AND session_date >= CURDATE() ORDER BY session_date ASC LIMIT 4");
    $stmt->execute();
    $upcoming = $stmt->fetchAll();
} catch (Throwable $e) { $upcoming = []; }

// Published facilitator courses for this program (visible to visitors/users)
$courses = [];
try {
    $stmt = db()->prepare(
        "SELECT c.*, u.first_name AS fac_first, u.last_name AS fac_last,
                (SELECT COUNT(*) FROM course_enrollments ce WHERE ce.course_id = c.id AND ce.status = 'active') AS enrollments
         FROM courses c
         LEFT JOIN users u ON u.id = c.facilitator_id
         WHERE c.is_published = 1 AND c.pillar = 'financial_literacy'
         ORDER BY c.created_at DESC LIMIT 6"
    );
    $stmt->execute();
    $courses = $stmt->fetchAll();
} catch (Throwable $e) { $courses = []; }
?>
<?php include __DIR__ . '/../../includes/header.php'; ?>

<!-- Pillar hero -->
<section class="pillar-hero" style="background:linear-gradient(135deg,#6b4200 0%,#C9971A 100%);padding:4rem 0 5rem;color:#fff;">
  <div class="container">
    <nav aria-label="breadcrumb"><ol class="breadcrumb">
      <li class="breadcrumb-item"><a href="<?= APP_URL ?>/" style="color:rgba(255,255,255,.8);">Home</a></li>
      <li class="breadcrumb-item"><span style="color:rgba(255,255,255,.8);">Programs</span></li>
      <li class="breadcrumb-item active" style="color:#fff;">Financial Literacy</li>
    </ol></nav>
    <div class="row align-items-center">
      <div class="col-lg-8">
        <span class="badge mb-3" style="background:#fff;color:#6b4200;font-size:.85rem;padding:.5rem 1rem;border-radius:30px;"><i class="fa fa-coins me-1"></i>Pillar 3 — Department 3</span>
        <h1 style="color:#fff;font-weight:800;">Financial Literacy</h1>
        <p style="color:rgba(255,255,255,.92);font-size:1.08rem;max-width:620px;">Build smart money habits — personal budgeting, financial discipline, savings groups, national programs and project-based opportunities — to secure your future and contribute to a thriving economy.</p>
        <p style="color:rgba(255,255,255,.75);font-size:.9rem;"><i class="fa fa-users me-1"></i>Supported by <strong>UR-CE Mathematics and Economics students</strong> and <strong>financial experts</strong></p>
        <div class="d-flex flex-wrap gap-3 mt-4">
          <a href="<?= APP_URL ?>/auth/register.php" class="btn btn-lg" style="background:#fff;color:#6b4200;font-weight:700;border-radius:10px;"><i class="fa fa-user-plus me-2"></i>Join This Program</a>
          <a href="<?= APP_URL ?>/pages/resources.php?pillar=financial_literacy" class="btn btn-outline-light btn-lg" style="border-radius:10px;"><i class="fa fa-folder-open me-2"></i>View Resources</a>
        </div>
      </div>
      <div class="col-lg-4 d-none d-lg-block text-end">
        <img src="<?= APP_URL ?>/assets/images/pillar-financial.svg" alt="Financial literacy — saving, coins and growth" class="img-fluid rounded-4 shadow-lg" width="480" height="320" loading="lazy">
      </div>
    </div>
  </div>
</section>

<!-- WHAT YOU WILL LEARN — exact 5 DOCX modules -->
<section class="section">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">What You Will Learn</span>
      <h2 class="section-title">Core Program Modules</h2>
      <p class="section-sub mx-auto">Five practical modules that give you the financial knowledge and habits to take control of your money and your future.</p>
    </div>
    <div class="row g-4">

      <!-- Module 1 -->
      <div class="col-md-6 col-lg-4">
        <div class="feature-card h-100" style="border-left:4px solid #C9971A;">
          <div class="d-flex align-items-center gap-3 mb-3">
            <div class="f-icon financial-bg flex-shrink-0"><i class="fa fa-calculator"></i></div>
            <div>
              <div class="fw-600" style="font-size:.78rem;text-transform:uppercase;letter-spacing:1px;color:#C9971A;">Module 1</div>
              <h5 class="mb-0">Personal Budgeting Skills</h5>
            </div>
          </div>
          <p class="text-gray mb-3" style="font-size:.93rem;">Learn how to plan your income and expenses so every franc works for you. Master the <strong>"Three-Jar" method</strong> — a simple, powerful system that supports financial control and reduces money-related stress.</p>
          <div class="d-flex align-items-center gap-2 p-2 rounded-2" style="background:#fff8e6;border:1px solid #f0d080;">
            <i class="fa fa-jar text-financial"></i>
            <span style="font-size:.85rem;color:#6b4200;font-weight:600;">Three-Jar Method: Save · Spend · Give</span>
          </div>
        </div>
      </div>

      <!-- Module 2 -->
      <div class="col-md-6 col-lg-4">
        <div class="feature-card h-100" style="border-left:4px solid #C9971A;">
          <div class="d-flex align-items-center gap-3 mb-3">
            <div class="f-icon financial-bg flex-shrink-0"><i class="fa fa-shield-halved"></i></div>
            <div>
              <div class="fw-600" style="font-size:.78rem;text-transform:uppercase;letter-spacing:1px;color:#C9971A;">Module 2</div>
              <h5 class="mb-0">Financial Discipline Habits</h5>
            </div>
          </div>
          <p class="text-gray mb-0" style="font-size:.93rem;">Build the daily habits that support long-term personal well-being and financial security. Learn how consistent small actions — saving regularly, avoiding unnecessary debt and tracking spending — create lasting financial freedom.</p>
        </div>
      </div>

      <!-- Module 3 -->
      <div class="col-md-6 col-lg-4">
        <div class="feature-card h-100" style="border-left:4px solid #C9971A;">
          <div class="d-flex align-items-center gap-3 mb-3">
            <div class="f-icon financial-bg flex-shrink-0"><i class="fa fa-people-group"></i></div>
            <div>
              <div class="fw-600" style="font-size:.78rem;text-transform:uppercase;letter-spacing:1px;color:#C9971A;">Module 3</div>
              <h5 class="mb-0">Youth Savings Groups</h5>
            </div>
          </div>
          <p class="text-gray mb-0" style="font-size:.93rem;">Discover how youth savings groups and cooperatives create a safe, supportive space for addressing socio-economic challenges together. Learn how collective saving builds community wealth and opens doors to shared opportunities.</p>
        </div>
      </div>

      <!-- Module 4 -->
      <div class="col-md-6 col-lg-4">
        <div class="feature-card h-100" style="border-left:4px solid #C9971A;">
          <div class="d-flex align-items-center gap-3 mb-3">
            <div class="f-icon financial-bg flex-shrink-0"><i class="fa fa-building-columns"></i></div>
            <div>
              <div class="fw-600" style="font-size:.78rem;text-transform:uppercase;letter-spacing:1px;color:#C9971A;">Module 4</div>
              <h5 class="mb-0">Introduction to National Programs Like Ejo Heza</h5>
            </div>
          </div>
          <p class="text-gray mb-0" style="font-size:.93rem;">Understand Rwanda's national savings and social protection programs — including <strong>Ejo Heza</strong> — and how they can secure your future. Learn how to access and benefit from relevant national savings opportunities.</p>
        </div>
      </div>

      <!-- Module 5 -->
      <div class="col-md-6 col-lg-4">
        <div class="feature-card h-100" style="border-left:4px solid #C9971A;">
          <div class="d-flex align-items-center gap-3 mb-3">
            <div class="f-icon financial-bg flex-shrink-0"><i class="fa fa-rocket"></i></div>
            <div>
              <div class="fw-600" style="font-size:.78rem;text-transform:uppercase;letter-spacing:1px;color:#C9971A;">Module 5</div>
              <h5 class="mb-0">Unlocking Youth Opportunities Through Creating Different Projects</h5>
            </div>
          </div>
          <p class="text-gray mb-0" style="font-size:.93rem;">See how financial knowledge connects with project creation and real opportunities. Learn how to turn your financial skills into income-generating projects, social ventures and community-based initiatives.</p>
        </div>
      </div>

      <!-- CTA card -->
      <div class="col-md-6 col-lg-4">
        <div class="h-100 d-flex flex-column justify-content-center align-items-center text-center p-4 rounded-3" style="background:linear-gradient(135deg,#6b4200,#C9971A);color:#fff;min-height:200px;">
          <i class="fa fa-coins mb-3" style="font-size:2.5rem;color:#fff;"></i>
          <h5 style="color:#fff;">Take Control of Your Money</h5>
          <p style="color:rgba(255,255,255,.85);font-size:.9rem;">Join the Financial Literacy program — free for all Rwandan youth.</p>
          <a href="<?= APP_URL ?>/auth/register.php" class="btn mt-2" style="background:#fff;color:#6b4200;font-weight:700;border-radius:8px;">Register Free</a>
        </div>
      </div>

    </div>
  </div>
</section>

<!-- UPCOMING FINANCIAL TOPICS -->
<section class="section section-alt">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">Coming Soon</span>
      <h2 class="section-title">Upcoming Financial Topics</h2>
      <p class="section-sub mx-auto">After completing the core saving journey, participants will explore these advanced financial topics in upcoming events and sessions.</p>
    </div>
    <div class="row g-4 justify-content-center">
      <?php
      $upcomingTopics = [
        ['fa-chart-bar',      'Stock Market and Bonds Investment',          'Learn how the stock market works and how bonds can generate steady returns as part of a diversified investment strategy.'],
        ['fa-building',       'Buying Shares and Becoming a Company Investor','Discover how to buy shares in companies and become a part-owner — building long-term wealth through equity investment.'],
        ['fa-house',          'Real Estate Investment',                      'Explore how real estate works as an investment vehicle and how young people can start building property assets.'],
        ['fa-bitcoin-sign',   'Digital Finance: Forex and Cryptocurrency Awareness','Understand the basics of foreign exchange markets and cryptocurrency — including risks, opportunities and responsible use.'],
        ['fa-store',          'Starting and Growing Your Own Company',       'Learn the fundamentals of starting a business — from idea validation and registration to growth strategies and sustainability.'],
      ];
      foreach ($upcomingTopics as [$icon, $title, $desc]): ?>
        <div class="col-md-6 col-lg-4">
          <div class="feature-card h-100 position-relative" style="border-top:4px solid #C9971A;">
            <span class="badge position-absolute top-0 end-0 m-2" style="background:#fff8e6;color:#C9971A;border:1px solid #f0d080;font-size:.72rem;">Upcoming</span>
            <div class="f-icon financial-bg mb-3"><i class="fa <?= $icon ?>"></i></div>
            <h5><?= $title ?></h5>
            <p class="text-gray mb-0" style="font-size:.92rem;"><?= $desc ?></p>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="text-center mt-4">
      <p class="text-gray">Register now to be notified when these sessions open.</p>
      <a href="<?= APP_URL ?>/auth/register.php" class="btn btn-gold">Get Notified <i class="fa fa-bell ms-2"></i></a>
    </div>
  </div>
</section>

<!-- Upcoming sessions from DB -->
<section class="section">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">Live Learning</span>
      <h2 class="section-title">Upcoming Financial Literacy Sessions</h2>
    </div>
    <?php if ($upcoming): ?>
      <div class="row g-4">
        <?php foreach ($upcoming as $s): ?>
          <div class="col-md-6 col-lg-3">
            <div class="resource-card">
              <span class="badge badge-financial mb-2"><?= e(strtoupper($s['session_code'])) ?></span>
              <h6><?= e($s['title']) ?></h6>
              <div class="small text-gray">
                <div><i class="fa fa-calendar-day me-1"></i><?= formatDate($s['session_date']) ?></div>
                <div><i class="fa fa-clock me-1"></i><?= substr($s['start_time'],0,5) ?> – <?= substr($s['end_time'],0,5) ?> (CAT)</div>
                <div><i class="fa fa-<?= $s['meeting_type'] === 'in_person' ? 'location-dot' : 'video' ?> me-1"></i><?= ucfirst(str_replace('_',' ',$s['meeting_type'])) ?></div>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="text-center py-4">
        <p class="text-gray">New sessions are scheduled regularly. <a href="<?= APP_URL ?>/auth/register.php">Create an account</a> to get notified.</p>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php
/* ── YMDEP LIVE SESSIONS (published) for this program ──────────────────────
   Added alongside the existing block above; nothing above was changed. Each
   card carries the [VIEW] and [JOIN SESSION] buttons and the Session ID. */
$liveSessionPillar = 'financial_literacy';
$liveSessionTitle  = 'Financial Literacy Live Sessions';
$liveSessionLimit  = 6;
include __DIR__ . '/../../includes/live_session_cards.php';
?>

<!-- Available courses (created by facilitators) -->

<!-- Available courses (created by facilitators) -->
<section class="section section-alt">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">Learn at Your Pace</span>
      <h2 class="section-title">Available Courses</h2>
      <p class="section-sub mx-auto">Enroll in courses facilitated by approved YEI facilitators. Each course starts with a pre-test and finishes with a post-test so you can see how much you have grown.</p>
    </div>
    <?php if ($courses): ?>
      <div class="row g-4">
        <?php foreach ($courses as $c): ?>
          <div class="col-md-6 col-lg-4">
            <div class="resource-card h-100 d-flex flex-column">
              <?php if (courseThumbnailUrl($c['thumbnail']) !== ''): ?>
                <img src="<?= e(courseThumbnailUrl($c['thumbnail'])) ?>" alt="<?= e($c['title']) ?>" class="w-100 rounded-3 mb-3" style="height:160px;object-fit:cover;" loading="lazy">
              <?php else: ?>
                <div class="w-100 rounded-3 mb-3 d-flex align-items-center justify-content-center" style="height:160px;background:var(--gray-bg);"><i class="fa fa-graduation-cap fa-2x text-navy"></i></div>
              <?php endif; ?>
              <h5 class="fw-700"><?= e($c['title']) ?></h5>
              <p class="text-gray small"><?= e(mb_strimwidth($c['description'] ?? '', 0, 110, '…')) ?></p>
              <div class="small text-gray mb-3">
                <i class="fa fa-user me-1"></i><?= e(trim(($c['fac_first'] ?? '') . ' ' . ($c['fac_last'] ?? '')) ?: 'YEI Facilitator') ?>
                &nbsp;<i class="fa fa-users me-1"></i><?= (int)$c['enrollments'] ?> enrolled
              </div>
              <div class="d-flex gap-2 mt-auto">
                <a href="<?= APP_URL ?>/modules/courses/view.php?id=<?= (int)$c['id'] ?>" class="btn btn-sm btn-outline-dark flex-grow-1">View</a>
                <a href="<?= APP_URL ?>/modules/courses/enroll.php?id=<?= (int)$c['id'] ?>" class="btn btn-sm btn-navy flex-grow-1">Enroll Now</a>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="text-center py-4">
        <p class="text-gray">New courses for this program are being prepared by our facilitators. Check back soon.</p>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php
/* ── YMDEP AI (separate intelligent assistant) context for this program ── */
$aiContextType  = 'pillar';
$aiContextId    = 'financial_literacy';
$aiContextLabel = 'Financial Literacy';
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
