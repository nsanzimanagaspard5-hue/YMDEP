<?php
/**
 * pages/programs/digital-literacy.php
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
$pageTitle       = 'Digital Literacy Program';
$pageDescription = 'Learn to apply digital literacy, AI tools, online safety, freelancing, digital content creation and online productivity with YEI Rwanda.';
$pagePillar      = 'digital_literacy';

$upcoming = [];
try {
    $stmt = db()->prepare("SELECT * FROM sessions WHERE pillar = 'digital_literacy' AND status = 'scheduled' AND session_date >= CURDATE() ORDER BY session_date ASC LIMIT 4");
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
         WHERE c.is_published = 1 AND c.pillar = 'digital_literacy'
         ORDER BY c.created_at DESC LIMIT 6"
    );
    $stmt->execute();
    $courses = $stmt->fetchAll();
} catch (Throwable $e) { $courses = []; }
?>
<?php include __DIR__ . '/../../includes/header.php'; ?>

<!-- Pillar hero -->
<section class="pillar-hero" style="background:linear-gradient(135deg,#1a3a6b 0%,#2E75B6 100%);padding:4rem 0 5rem;color:#fff;">
  <div class="container">
    <nav aria-label="breadcrumb"><ol class="breadcrumb">
      <li class="breadcrumb-item"><a href="<?= APP_URL ?>/" style="color:rgba(255,255,255,.8);">Home</a></li>
      <li class="breadcrumb-item"><span style="color:rgba(255,255,255,.8);">Programs</span></li>
      <li class="breadcrumb-item active" style="color:#fff;">Digital Literacy</li>
    </ol></nav>
    <div class="row align-items-center">
      <div class="col-lg-8">
        <span class="badge mb-3" style="background:#ffd878;color:#1a3a6b;font-size:.85rem;padding:.5rem 1rem;border-radius:30px;"><i class="fa fa-laptop-code me-1"></i>Pillar 1 — Department 2</span>
        <h1 style="color:#fff;font-weight:800;">Digital Literacy</h1>
        <p style="color:rgba(255,255,255,.92);font-size:1.08rem;max-width:620px;">Equip yourself with the skills to thrive in the digital economy — from applying digital literacy in daily life to unlocking online opportunities, creating content and using AI for personal and professional growth.</p>
        <p style="color:rgba(255,255,255,.75);font-size:.9rem;"><i class="fa fa-users me-1"></i>Supported by <strong>UR-CE Computer Science students</strong></p>
        <div class="d-flex flex-wrap gap-3 mt-4">
          <a href="<?= APP_URL ?>/auth/register.php" class="btn btn-lg" style="background:#ffd878;color:#1a3a6b;font-weight:700;border-radius:10px;"><i class="fa fa-user-plus me-2"></i>Join This Program</a>
          <a href="<?= APP_URL ?>/pages/resources.php?pillar=digital_literacy" class="btn btn-outline-light btn-lg" style="border-radius:10px;"><i class="fa fa-folder-open me-2"></i>View Resources</a>
        </div>
      </div>
      <div class="col-lg-4 d-none d-lg-block text-end">
        <img src="<?= APP_URL ?>/assets/images/pillar-digital.svg" alt="Digital literacy — laptops, code and online skills" class="img-fluid rounded-4 shadow-lg" width="480" height="320" loading="lazy">
      </div>
    </div>
  </div>
</section>

<!-- WHAT YOU WILL LEARN — exact DOCX modules -->
<section class="section">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">What You Will Learn</span>
      <h2 class="section-title">Program Modules</h2>
      <p class="section-sub mx-auto">Five core modules designed to make you confident, safe and productive in the digital world.</p>
    </div>
    <div class="row g-4">

      <!-- Module 1 -->
      <div class="col-md-6 col-lg-4">
        <div class="feature-card h-100" style="border-left:4px solid #2E75B6;">
          <div class="d-flex align-items-center gap-3 mb-3">
            <div class="f-icon digital-bg flex-shrink-0"><i class="fa fa-shield-halved"></i></div>
            <div>
              <div class="text-digital fw-600" style="font-size:.78rem;text-transform:uppercase;letter-spacing:1px;">Module 1</div>
              <h5 class="mb-0">Applying Digital Literacy and Online Safety in Daily Life</h5>
            </div>
          </div>
          <p class="text-gray mb-0" style="font-size:.93rem;">Learn how to use digital technologies confidently and responsibly in everyday life, including awareness of online safety — protecting your identity, avoiding scams and staying secure online.</p>
        </div>
      </div>

      <!-- Module 2 -->
      <div class="col-md-6 col-lg-4">
        <div class="feature-card h-100" style="border-left:4px solid #2E75B6;">
          <div class="d-flex align-items-center gap-3 mb-3">
            <div class="f-icon digital-bg flex-shrink-0"><i class="fa fa-robot"></i></div>
            <div>
              <div class="text-digital fw-600" style="font-size:.78rem;text-transform:uppercase;letter-spacing:1px;">Module 2</div>
              <h5 class="mb-0">Effective Use of AI and Digital Literacy for Personal and Professional Development</h5>
            </div>
          </div>
          <p class="text-gray mb-0" style="font-size:.93rem;">Discover how AI and digital literacy can support your personal development, education and professional growth — using modern AI tools to learn faster, work smarter and create more.</p>
        </div>
      </div>

      <!-- Module 3 -->
      <div class="col-md-6 col-lg-4">
        <div class="feature-card h-100" style="border-left:4px solid #2E75B6;">
          <div class="d-flex align-items-center gap-3 mb-3">
            <div class="f-icon digital-bg flex-shrink-0"><i class="fa fa-globe"></i></div>
            <div>
              <div class="text-digital fw-600" style="font-size:.78rem;text-transform:uppercase;letter-spacing:1px;">Module 3</div>
              <h5 class="mb-0">Unlocking Youth Online Opportunities</h5>
            </div>
          </div>
          <p class="text-gray mb-0" style="font-size:.93rem;">Explore the world of freelancing, remote jobs and online opportunities. Learn how to find clients, build a portfolio and earn income online — from anywhere in Rwanda.</p>
          <div class="mt-3 d-flex flex-wrap gap-2">
            <span class="pill-tag"><i class="fa fa-briefcase me-1"></i>Freelancing</span>
            <span class="pill-tag"><i class="fa fa-house-laptop me-1"></i>Remote Jobs</span>
            <span class="pill-tag"><i class="fa fa-wifi me-1"></i>Online Opportunities</span>
          </div>
        </div>
      </div>

      <!-- Module 4 -->
      <div class="col-md-6 col-lg-4">
        <div class="feature-card h-100" style="border-left:4px solid #2E75B6;">
          <div class="d-flex align-items-center gap-3 mb-3">
            <div class="f-icon digital-bg flex-shrink-0"><i class="fa fa-pen-nib"></i></div>
            <div>
              <div class="text-digital fw-600" style="font-size:.78rem;text-transform:uppercase;letter-spacing:1px;">Module 4</div>
              <h5 class="mb-0">Digital Content Creation</h5>
            </div>
          </div>
          <p class="text-gray mb-0" style="font-size:.93rem;">Learn how to create useful and meaningful digital content — from writing and design to video and social media — and share your ideas with the world.</p>
        </div>
      </div>

      <!-- Module 5 -->
      <div class="col-md-6 col-lg-4">
        <div class="feature-card h-100" style="border-left:4px solid #2E75B6;">
          <div class="d-flex align-items-center gap-3 mb-3">
            <div class="f-icon digital-bg flex-shrink-0"><i class="fa fa-gauge-high"></i></div>
            <div>
              <div class="text-digital fw-600" style="font-size:.78rem;text-transform:uppercase;letter-spacing:1px;">Module 5</div>
              <h5 class="mb-0">Online Productivity</h5>
            </div>
          </div>
          <p class="text-gray mb-0" style="font-size:.93rem;">Master practical digital tools that improve your productivity — from task management and collaboration platforms to cloud storage and communication tools used by professionals worldwide.</p>
        </div>
      </div>

      <!-- CTA card -->
      <div class="col-md-6 col-lg-4">
        <div class="h-100 d-flex flex-column justify-content-center align-items-center text-center p-4 rounded-3" style="background:linear-gradient(135deg,#1a3a6b,#2E75B6);color:#fff;min-height:200px;">
          <i class="fa fa-laptop-code mb-3" style="font-size:2.5rem;color:#ffd878;"></i>
          <h5 style="color:#fff;">Ready to Go Digital?</h5>
          <p style="color:rgba(255,255,255,.85);font-size:.9rem;">Join the Digital Literacy program — free for all Rwandan youth.</p>
          <a href="<?= APP_URL ?>/auth/register.php" class="btn mt-2" style="background:#ffd878;color:#1a3a6b;font-weight:700;border-radius:8px;">Register Free</a>
        </div>
      </div>

    </div>
  </div>
</section>

<!-- Upcoming sessions -->
<section class="section section-alt">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">Live Learning</span>
      <h2 class="section-title">Upcoming Digital Literacy Sessions</h2>
    </div>
    <?php if ($upcoming): ?>
      <div class="row g-4">
        <?php foreach ($upcoming as $s): ?>
          <div class="col-md-6 col-lg-3">
            <div class="resource-card">
              <span class="badge badge-digital mb-2"><?= e(strtoupper($s['session_code'])) ?></span>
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
$liveSessionPillar = 'digital_literacy';
$liveSessionTitle  = 'Digital Literacy Live Sessions';
$liveSessionLimit  = 6;
include __DIR__ . '/../../includes/live_session_cards.php';
?>

<!-- Available courses (created by facilitators) -->
<section class="section">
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
$aiContextId    = 'digital_literacy';
$aiContextLabel = 'Digital Literacy';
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
