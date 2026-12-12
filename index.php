<?php
/**
 * index.php - YEI Home Page
 */
require_once __DIR__ . '/includes/helpers.php';
startSecureSession();

$pageTitle       = 'Empowering Rwandan Youth';
$pageDescription = 'YEI empowers Rwandan youth through Digital Literacy, Mental Health Literacy, and Financial Literacy programs — Think well, Learn well, Earn well.';

$stats   = getImpactStats();
$pillars = [
    'digital_literacy'   => ['Digital Literacy', 'fa-laptop-code', 'digital', 'Skills for the digital age — AI tools, programming, online safety, freelancing and remote work.', ['AI Tools & Online Safety','Digital Skills & Programming','Freelancing & Remote Work','Digital Entrepreneurship']],
    'mental_health'      => ['Mental Health Literacy', 'fa-brain', 'mental', 'Building emotionally intelligent, confident young leaders who thrive under pressure.', ['Emotional Intelligence','Stress Management & Wellbeing','Counseling Awareness','Leadership Development']],
    'financial_literacy' => ['Financial Literacy', 'fa-coins', 'financial', 'Smart money habits — saving, budgeting, investing and entrepreneurship for a secure future.', ['Saving Culture & Budgeting','Ejo Heza & Cooperatives','Investment Basics','Financial Planning']],
];
?>
<?php include __DIR__ . '/includes/header.php'; ?>

<!-- HERO — THREE BACKGROUND IMAGES FADE ONE AFTER ANOTHER -->
<section class="hero-slideshow" id="heroSlideshow" aria-label="YEI hero images">
  <?php
  /* The three supplied photos replace the former background videos and fade
     in order (group photo -> lecture hall -> teacher with students). */
  $heroSlides = [
    [
      'image'   => 'uploads/hero/hero-group-photo.jpeg',
      'pillar'  => 'digital',
      'label'   => 'Digital Literacy',
      'icon'    => 'fa-laptop-code',
      'heading' => 'Master the Digital World',
      'sub'     => 'Learn AI tools, programming, online safety and freelancing — skills that open doors to global opportunities right from Rwanda.',
      'cta_txt' => 'Explore Digital Literacy',
      'cta_url' => APP_URL . '/pages/programs/digital-literacy.php',
      'color'   => '#2E75B6',
    ],
    [
      'image'   => 'uploads/hero/hero-lecture-hall.jpeg',
      'pillar'  => 'mental',
      'label'   => 'Mental Health Literacy',
      'icon'    => 'fa-brain',
      'heading' => 'Your Mind Is Your Greatest Asset',
      'sub'     => 'Build emotional intelligence, manage stress and develop the self-confidence to lead — because mental strength drives every success.',
      'cta_txt' => 'Explore Mental Health Program',
      'cta_url' => APP_URL . '/pages/programs/mental-health.php',
      'color'   => '#2E8B57',
    ],
    [
      'image'   => 'uploads/hero/hero-teacher-students.jpeg',
      'pillar'  => 'financial',
      'label'   => 'Financial Literacy',
      'icon'    => 'fa-coins',
      'heading' => 'Build Wealth. Secure Your Future.',
      'sub'     => 'Saving culture, budgeting, Ejo Heza and cooperatives — practical financial skills that transform lives across Rwanda.',
      'cta_txt' => 'Explore Financial Literacy',
      'cta_url' => APP_URL . '/pages/programs/financial-literacy.php',
      'color'   => '#C9971A',
    ],
  ];
  ?>

  <!-- IMAGE STAGE : group photo -> lecture hall -> teacher with students -->
  <div class="hs-media-stage">
    <?php foreach ($heroSlides as $i => $s): ?>
    <img class="hs-photo<?= $i === 0 ? ' is-active' : '' ?>" data-index="<?= $i ?>"
         src="<?= APP_URL ?>/<?= e($s['image']) ?>"
         alt="<?= e($s['label']) ?> at YEI" <?= $i === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?>>
    <?php endforeach; ?>
    <div class="hs-photo-overlay"></div>
  </div>

  <!-- TEXT OVERLAYS : one per image, swapped with the image -->
  <?php foreach ($heroSlides as $i => $slide): ?>
  <div class="hs-slide<?= $i === 0 ? ' active' : '' ?>" data-video="<?= $i ?>" data-pillar="<?= $slide['pillar'] ?>">
    <div class="hs-overlay" style="--pillar-color:<?= $slide['color'] ?>"></div>
    <div class="hs-content container">
      <div class="hs-inner">
        <div class="hs-pillar-badge" style="background:<?= $slide['color'] ?>">
          <i class="fa <?= $slide['icon'] ?> me-2"></i><?= $slide['label'] ?>
        </div>
        <h1 class="hs-heading"><?= $slide['heading'] ?></h1>
        <p class="hs-sub"><?= $slide['sub'] ?></p>
        <div class="hs-actions">
          <a href="<?= $slide['cta_url'] ?>" class="btn hs-btn-primary" style="background:<?= $slide['color'] ?>;border-color:<?= $slide['color'] ?>">
            <?= $slide['cta_txt'] ?> <i class="fa fa-arrow-right ms-2"></i>
          </a>
          <a href="<?= APP_URL ?>/auth/register.php" class="btn hs-btn-outline">Join Free <i class="fa fa-user-plus ms-2"></i></a>
        </div>
      </div>
    </div>
  </div>
  <?php endforeach; ?>

  <!-- Image indicators -->
  <div class="hs-indicators" role="tablist" aria-label="Hero image navigation">
    <?php foreach ($heroSlides as $i => $slide): ?>
    <button class="hs-dot<?= $i === 0 ? ' active' : '' ?>" data-video="<?= $i ?>" type="button"
            style="--dot-color:<?= $slide['color'] ?>"
            role="tab" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>"
            aria-label="Image <?= $i + 1 ?> of <?= count($heroSlides) ?>: <?= $slide['label'] ?>">
      <i class="hs-dot-fill" aria-hidden="true"></i>
    </button>
    <?php endforeach; ?>
  </div>

  <!-- Prev / Next image -->
  <button class="hs-arrow hs-prev" type="button" aria-label="Previous image"><i class="fa fa-chevron-left"></i></button>
  <button class="hs-arrow hs-next" type="button" aria-label="Next image"><i class="fa fa-chevron-right"></i></button>

  <!-- Play / pause slideshow -->
  <button class="hs-slide-btn" id="heroSlideshowToggle" type="button" aria-label="Pause hero slideshow" aria-pressed="false">
    <i class="fa fa-pause"></i>
  </button>
  <button class="hs-playbtn" id="heroPlayBtn" type="button" aria-label="Play hero slideshow">
    <i class="fa fa-play"></i>
  </button>

  <!-- Bottom stats bar -->
  <div class="hs-stats-bar">
    <div class="hs-stat">
      <span class="hs-stat-num" data-counter="<?= (int)$stats['participants'] ?>" data-suffix="+">0</span>
      <span class="hs-stat-lbl">Youth Empowered</span>
    </div>
    <div class="hs-stat-divider"></div>
    <div class="hs-stat">
      <span class="hs-stat-num" data-counter="<?= (int)$stats['sessions'] ?>" data-suffix="+">0</span>
      <span class="hs-stat-lbl">Live Sessions</span>
    </div>
    <div class="hs-stat-divider"></div>
    <div class="hs-stat">
      <span class="hs-stat-num" data-counter="<?= (int)$stats['attendance_rate'] ?>" data-suffix="%">0</span>
      <span class="hs-stat-lbl">Attendance Rate</span>
    </div>
    <div class="hs-stat-divider"></div>
    <div class="hs-stat">
      <span class="hs-stat-num" data-counter="<?= (int)$stats['certificates'] ?>" data-suffix="+">0</span>
      <span class="hs-stat-lbl">Certificates Issued</span>
    </div>
  </div>

</section>

<style>
/* ── HERO SLIDESHOW ─────────────────────────────────────────── */
.hero-slideshow {
  position: relative;
  width: 100%;
  height: 100vh;
  min-height: 580px;
  max-height: 860px;
  overflow: hidden;
  background: #1F3864;
}
.hs-slide {
  position: absolute;
  inset: 0;
  opacity: 0;
  transition: opacity 1.1s ease-in-out;
  pointer-events: none;
  z-index: 3;
}
.hs-slide.active {
  opacity: 1;
  pointer-events: auto;
  z-index: 4;
}
.hs-media-stage {
  position: absolute;
  inset: 0;
  z-index: 1;
  background: #1F3864;
}
.hs-photo {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
  opacity: 0;
  transition: opacity 1.1s ease-in-out;
  pointer-events: none;
}
.hs-photo.is-active { opacity: 1; }
.hs-photo-overlay {
  position: absolute;
  inset: 0;
  z-index: 2;
  background:
    linear-gradient(90deg, rgba(11,22,44,.82) 0%, rgba(11,22,44,.55) 45%, rgba(11,22,44,.35) 100%),
    linear-gradient(180deg, rgba(11,22,44,.35) 0%, rgba(11,22,44,.10) 40%, rgba(11,22,44,.75) 100%);
}
.hs-overlay {
  position: absolute;
  inset: 0;
  background: transparent;
}
.hs-content {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  z-index: 3;
  padding-bottom: 90px;
}
.hs-inner {
  max-width: 680px;
  transform: translateY(28px);
  opacity: 0;
  transition: transform 0.8s ease 0.3s, opacity 0.8s ease 0.3s;
}
.hs-slide.active .hs-inner {
  transform: translateY(0);
  opacity: 1;
}
.hs-pillar-badge {
  display: inline-flex;
  align-items: center;
  color: #fff;
  font-family: 'Poppins', sans-serif;
  font-size: .82rem;
  font-weight: 700;
  letter-spacing: 1px;
  text-transform: uppercase;
  padding: 7px 16px;
  border-radius: 30px;
  margin-bottom: 1.2rem;
  box-shadow: 0 4px 14px rgba(0,0,0,.25);
}
.hs-heading {
  font-family: 'Poppins', sans-serif;
  font-size: clamp(1.9rem, 4.5vw, 3.2rem);
  font-weight: 800;
  color: #fff;
  line-height: 1.18;
  margin-bottom: 1rem;
  text-shadow: 0 2px 12px rgba(0,0,0,.35);
}
.hs-sub {
  font-size: clamp(.95rem, 1.8vw, 1.12rem);
  color: rgba(255,255,255,.9);
  line-height: 1.7;
  margin-bottom: 1.8rem;
  max-width: 580px;
}
.hs-actions { display: flex; flex-wrap: wrap; gap: .9rem; }
.hs-btn-primary {
  color: #fff;
  font-family: 'Poppins', sans-serif;
  font-weight: 700;
  font-size: .95rem;
  padding: .75rem 1.8rem;
  border-radius: 10px;
  border: 2px solid transparent;
  transition: transform .2s, box-shadow .2s;
  box-shadow: 0 6px 20px rgba(0,0,0,.25);
}
.hs-btn-primary:hover { transform: translateY(-2px); box-shadow: 0 10px 28px rgba(0,0,0,.3); color: #fff; }
.hs-btn-outline {
  color: #fff;
  font-family: 'Poppins', sans-serif;
  font-weight: 600;
  font-size: .95rem;
  padding: .75rem 1.8rem;
  border-radius: 10px;
  border: 2px solid rgba(255,255,255,.7);
  background: rgba(255,255,255,.1);
  backdrop-filter: blur(4px);
  transition: background .2s, border-color .2s;
}
.hs-btn-outline:hover { background: rgba(255,255,255,.22); border-color: #fff; color: #fff; }
.hs-indicators {
  position: absolute;
  bottom: 88px;
  left: 50%;
  transform: translateX(-50%);
  display: flex;
  gap: 8px;
  z-index: 10;
}
.hs-dot {
  width: 10px; height: 10px;
  border-radius: 50%;
  background: rgba(255,255,255,.4);
  border: 0;
  cursor: pointer;
  transition: background .3s, transform .3s, width .3s;
  padding: 0;
  position: relative;
  overflow: hidden;
}
.hs-dot.active {
  background: rgba(255,255,255,.35);
  width: 28px;
  border-radius: 5px;
}
.hs-dot-fill {
  position: absolute;
  left: 0; top: 0; bottom: 0;
  width: 0;
  background: #fff;
  transition: width .3s linear;
}
.hs-dot.active .hs-dot-fill { width: var(--hs-progress, 0%); }
.hs-arrow {
  position: absolute;
  top: 50%;
  transform: translateY(-50%);
  z-index: 10;
  width: 48px; height: 48px;
  border-radius: 50%;
  background: rgba(255,255,255,.15);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255,255,255,.3);
  color: #fff;
  font-size: 1rem;
  display: flex; align-items: center; justify-content: center;
  cursor: pointer;
  transition: background .2s;
  margin-top: -45px;
}
.hs-arrow:hover { background: rgba(255,255,255,.3); }
.hs-prev { left: 20px; }
.hs-next { right: 20px; }
.hs-slide-btn {
  position: absolute;
  left: 20px;
  bottom: 90px;
  z-index: 10;
  width: 44px; height: 44px;
  border-radius: 50%;
  background: rgba(255,255,255,.15);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255,255,255,.3);
  color: #fff;
  font-size: .95rem;
  display: flex; align-items: center; justify-content: center;
  cursor: pointer;
  transition: background .2s;
}
.hs-slide-btn:hover { background: rgba(255,255,255,.3); }
.hs-playbtn {
  position: absolute;
  top: 50%; left: 50%;
  transform: translate(-50%, -50%);
  z-index: 11;
  width: 86px; height: 86px;
  border-radius: 50%;
  border: 0;
  background: rgba(31,56,100,.75);
  color: #fff;
  font-size: 1.6rem;
  display: none;
  align-items: center; justify-content: center;
  cursor: pointer;
  backdrop-filter: blur(6px);
  box-shadow: 0 10px 30px rgba(0,0,0,.35);
}
.hero-paused .hs-playbtn { display: flex; }
.hs-stats-bar {
  position: absolute;
  bottom: 0;
  left: 0; right: 0;
  background: rgba(15,28,55,.88);
  backdrop-filter: blur(10px);
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 0;
  padding: 0;
  height: 72px;
  z-index: 10;
  border-top: 1px solid rgba(255,255,255,.1);
}
.hs-stat {
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 0 2.2rem;
}
.hs-stat-num {
  font-family: 'Poppins', sans-serif;
  font-size: 1.45rem;
  font-weight: 800;
  color: #ffd878;
  line-height: 1;
}
.hs-stat-lbl {
  font-size: .72rem;
  color: rgba(255,255,255,.7);
  margin-top: 3px;
  text-transform: uppercase;
  letter-spacing: .8px;
}
.hs-stat-divider {
  width: 1px;
  height: 36px;
  background: rgba(255,255,255,.15);
}
@media (max-width: 767px) {
  .hero-slideshow { height: 100svh; min-height: 520px; }
  .hs-stat { padding: 0 1rem; }
  .hs-stat-num { font-size: 1.1rem; }
  .hs-stat-lbl { font-size: .62rem; }
  .hs-arrow { display: none; }
  .hs-slide-btn { left: 12px; bottom: 72px; width: 40px; height: 40px; }
  .hs-playbtn { width: 68px; height: 68px; font-size: 1.3rem; }
  .hs-heading { font-size: 1.7rem; }
  .hs-stats-bar { height: 60px; }
  .hs-indicators { bottom: 68px; }
  .hs-content { padding-bottom: 70px; }
}
</style>

<script>
(function(){
  var hero = document.getElementById('heroSlideshow');
  if (!hero) { return; }

  var photos  = hero.querySelectorAll('.hs-photo');
  var slides  = hero.querySelectorAll('.hs-slide');
  var dots    = hero.querySelectorAll('.hs-dot');
  var toggle  = document.getElementById('heroSlideshowToggle');
  var playBtn = document.getElementById('heroPlayBtn');
  var total   = photos.length;
  if (!total) { return; }

  var DURATION  = 6500;
  var index     = 0;
  var timer     = null;
  var startedAt = 0;
  var paused    = false;
  var reduced   = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function clearTimer() {
    if (timer) { clearInterval(timer); timer = null; }
  }

  function setProgress(pct) {
    if (dots[index]) { dots[index].style.setProperty('--hs-progress', pct.toFixed(2) + '%'); }
  }

  function updateToggle() {
    hero.classList.toggle('hero-paused', paused);
    if (!toggle) { return; }
    toggle.innerHTML = '<i class="fa ' + (paused ? 'fa-play' : 'fa-pause') + '"></i>';
    toggle.setAttribute('aria-label', paused ? 'Play hero slideshow' : 'Pause hero slideshow');
    toggle.setAttribute('aria-pressed', paused ? 'true' : 'false');
  }

  function startTimer() {
    clearTimer();
    if (paused || reduced || document.hidden) { return; }
    startedAt = Date.now();
    timer = setInterval(function(){
      var elapsed = Date.now() - startedAt;
      var pct = Math.min(100, (elapsed / DURATION) * 100);
      setProgress(pct);
      if (elapsed >= DURATION) { show(index + 1); }
    }, 80);
  }

  function show(i) {
    i = ((i % total) + total) % total;
    index = i;
    photos.forEach(function(p, k){ p.classList.toggle('is-active', k === i); });
    slides.forEach(function(s, k){ s.classList.toggle('active', k === i); });
    dots.forEach(function(d, k){
      d.classList.toggle('active', k === i);
      d.setAttribute('aria-selected', k === i ? 'true' : 'false');
      if (k !== i) { d.style.setProperty('--hs-progress', '0%'); }
    });
    setProgress(0);
    startTimer();
  }

  function pause() { paused = true; clearTimer(); updateToggle(); }
  function resume() { paused = false; updateToggle(); startTimer(); }

  dots.forEach(function(dot, i){
    dot.addEventListener('click', function(){ show(i); });
  });
  var prev = hero.querySelector('.hs-prev');
  var next = hero.querySelector('.hs-next');
  if (prev) { prev.addEventListener('click', function(){ show(index - 1); }); }
  if (next) { next.addEventListener('click', function(){ show(index + 1); }); }

  var touchX = 0;
  hero.addEventListener('touchstart', function(e){ touchX = e.touches[0].clientX; }, {passive:true});
  hero.addEventListener('touchend', function(e){
    var diff = touchX - e.changedTouches[0].clientX;
    if (Math.abs(diff) > 40) { show(diff > 0 ? index + 1 : index - 1); }
  }, {passive:true});

  if (toggle) { toggle.addEventListener('click', function(){ paused ? resume() : pause(); }); }
  if (playBtn) { playBtn.addEventListener('click', resume); }

  document.addEventListener('visibilitychange', function(){
    if (document.hidden) { clearTimer(); }
    else if (!paused) { startTimer(); }
  });

  if (reduced) { paused = true; }
  show(0);
  updateToggle();
})();
</script>

<!-- WHO WE ARE : ABOUT / MISSION / VISION -->
<section class="section section-alt" id="about">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">What is YEI?</span>
      <h2 class="section-title">Young Empowerment Initiative (YEI) Rwanda</h2>
      <p class="section-sub mx-auto">A youth-focused initiative empowering young people through digital literacy, mental health literacy, financial literacy, opportunities, innovation, solution development and community action. <strong>Think well, Learn well, Earn well.</strong></p>
    </div>

    <!-- About -->
    <div class="row align-items-center g-4">
      <div class="col-lg-6">
        <span class="kicker">About YEI</span>
        <h2 class="section-title">A Youth Led Initiative for Sustainable Change</h2>
        <p class="text-gray">Young Empowerment Initiative (YEI) Rwanda is a free, youth led initiative based at UR CE, Rukara Campus, Kayonza, Rwanda. We empower young people through three core departments — <strong>Digital Literacy</strong>, <strong>Mental Health Literacy</strong>, and <strong>Financial Literacy</strong>, paired with <strong>Youth in Action</strong> community outreach. Through training, mentorship, awareness campaigns, opportunity sharing and community projects, YEI equips youth with the knowledge, skills and confidence needed to achieve personal growth, economic independence, psychological well being and positive community impact.</p>
        <p class="text-gray">We serve <strong>students, graduates, unemployed youth and community members</strong> across Rwanda — helping them build digital skills, protect their mental wellbeing, manage their finances, find scholarships and opportunities, and turn their ideas into real solutions. YEI matters because empowered young people become creators of solutions for sustainable development and social transformation.</p>
      </div>
      <div class="col-lg-3">
        <div class="feature-card h-100">
          <div class="f-icon digital-bg"><i class="fa fa-eye"></i></div>
          <span class="kicker">Our Vision</span>
          <p class="text-gray mb-0" style="font-size:.95rem;">To become a youth-led organization in Africa that empowers African youth with digital literacy, mental health literacy, and financial literacy, creating young Africans who are digitally literate, psychologically resilient, and financially responsible citizens who create positive change in their communities and beyond.</p>
        </div>
      </div>
      <div class="col-lg-3">
        <div class="feature-card h-100">
          <div class="f-icon mental-bg"><i class="fa fa-bullseye"></i></div>
          <span class="kicker">Our Mission</span>
          <p class="text-gray mb-0" style="font-size:.95rem;">To empower African youth with digital literacy, psychological resilience, financial knowledge, and opportunities to create solutions, enabling them to achieve personal growth, economic independence, and positive community impact.</p>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- YEI BOARD OF DIRECTORS (replaces the removed Holistic Approach & Core Values sections) -->
<?= renderYeiBoardSection('homepage') ?>

<!-- HOW IT WORKS -->
<section class="section section-alt" id="how-it-works">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">How It Works</span>
      <h2 class="section-title">Your Journey With YEI</h2>
      <p class="section-sub mx-auto">Four simple steps take you from sign up to real skills, community leadership and recognized certificates.</p>
    </div>
    <div class="steps">
      <div class="step-item">
        <div class="step-number">1</div>
        <h5>Create a Free Account</h5>
        <p>Sign up in under two minutes as a youth participant, facilitator, volunteer or mentor.</p>
      </div>
      <div class="step-item">
        <div class="step-number" style="background:var(--mental);">2</div>
        <h5>Choose Your Program</h5>
        <p>Explore Digital Literacy, Mental Health Literacy, Financial Literacy or Youth in Action.</p>
      </div>
      <div class="step-item">
        <div class="step-number" style="background:var(--financial);">3</div>
        <h5>Join Live Sessions</h5>
        <p>Attend interactive sessions with facilitators using automated invitation links and materials.</p>
      </div>
      <div class="step-item">
        <div class="step-number" style="background:var(--navy);">4</div>
        <h5>Earn Certificates &amp; Lead</h5>
        <p>Complete assessments, build practical projects and turn skills into community and career impact.</p>
      </div>
    </div>
  </div>
</section>

<!-- IMPACT IN NUMBERS -->
<section class="section" id="impact">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">Real Time Database Impact</span>
      <h2 class="section-title">YEI Impact in Numbers</h2>
      <p class="section-sub mx-auto">Every metric below is queried live from the YEI platform database.</p>
    </div>
    <div class="row g-4">
      <?php
      $homeImpact = [
          ['participants',    'Youth Empowered',     'fa-users',           'digital'],
          ['facilitators',    'Approved Facilitators','fa-chalkboard-user','mental'],
          ['sessions',        'Sessions Delivered',  'fa-calendar-check',  'financial'],
          ['resources',       'Learning Resources',  'fa-folder-open',     'digital'],
          ['certificates',    'Certificates Issued', 'fa-award',           'mental'],
          ['partners',        'Active Partners',     'fa-handshake',       'navy'],
      ];
      foreach ($homeImpact as [$key, $label, $icon, $color]): ?>
        <div class="col-6 col-md-4 col-lg-2">
          <div class="counter-box">
            <div class="counter-icon text-<?= $color ?>"><i class="fa <?= $icon ?>"></i></div>
            <div class="counter" data-counter="<?= (int)($stats[$key] ?? 0) ?>" data-suffix="+">0</div>
            <div class="counter-label"><?= $label ?></div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- SUCCESS STORIES -->
<section class="section section-alt" id="stories">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">Success Stories</span>
      <h2 class="section-title">Youth Transforming Their Futures</h2>
    </div>
    <?php
    $stories = [];
    try {
        $stmt = db()->query("SELECT * FROM testimonials WHERE is_featured = 1 ORDER BY created_at DESC LIMIT 3");
        $stories = $stmt->fetchAll();
    } catch (Throwable $e) { $stories = []; }
    if (!$stories):
      $stories = [
          ['name'=>'Aline Uwase','role'=>'Digital Literacy Graduate — Kigali','content'=>'Before YEI I had never used a computer. Today I work as a freelance virtual assistant earning an income online. The live sessions and mentors changed my life.'],
          ['name'=>'Eric Niyonzima','role'=>'Financial Literacy Graduate — Huye','content'=>'The saving and budgeting sessions helped me open my own small business account with a cooperative. I now save every month and plan my future with confidence.'],
          ['name'=>'Sandrine Mukamana','role'=>'Mental Health Ambassador — Musanze','content'=>'I learned to manage stress and support my friends through difficult moments. YEI gave me the emotional tools to become a leader in my community.'],
      ];
    endif; ?>
    <div class="row g-4">
      <?php foreach ($stories as $s): ?>
        <div class="col-lg-4 col-md-6">
          <div class="testimonial-card">
            <i class="fa fa-quote-left text-digital mb-3" style="font-size:1.6rem;"></i>
            <p class="quote">"<?= e($s['content'] ?? $s['name']) ?>"</p>
            <div class="d-flex align-items-center gap-3 mt-3">
              <div class="avatar-circle bg-primary text-white d-flex align-items-center justify-content-center fw-700" style="width:48px;height:48px;"><?= strtoupper(substr((string)$s['name'],0,1)) ?></div>
              <div>
                <div class="t-name"><?= e($s['name']) ?></div>
                <div class="t-role"><?= e($s['role'] ?? '') ?></div>
              </div>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- PARTNERS -->
<section class="section py-5" id="partners">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">Our Partners</span>
      <h2 class="section-title">Collaborating for Youth Impact</h2>
      <p class="section-sub mx-auto">Organizations and institutions partnering with YEI to expand opportunities for young people.</p>
    </div>
    <?php
    $partners = [];
    try {
        $stmt = db()->query("SELECT * FROM partners WHERE is_active = 1 ORDER BY sort_order ASC, id DESC LIMIT 12");
        $partners = $stmt->fetchAll();
    } catch (Throwable $e) { $partners = []; }
    if ($partners): ?>
      <div class="row g-4 align-items-center justify-content-center">
        <?php foreach ($partners as $p): ?>
          <div class="col-6 col-md-3 text-center">
            <div class="feature-card p-3 h-100 d-flex flex-column align-items-center justify-content-center">
              <?php if (!empty($p['website'])): ?>
                <a href="<?= e($p['website']) ?>" target="_blank" rel="noopener" class="text-decoration-none">
                  <img class="partner-logo" src="<?= e(partnerLogoUrl($p['logo'] ?? null)) ?>" alt="<?= e($p['name']) ?>" style="max-height:70px;width:auto;max-width:150px;object-fit:contain;" loading="lazy">
                  <div class="small text-gray fw-600 mt-2 partner-name"><?= e($p['name']) ?></div>
                </a>
              <?php else: ?>
                <img class="partner-logo" src="<?= e(partnerLogoUrl($p['logo'] ?? null)) ?>" alt="<?= e($p['name']) ?>" style="max-height:70px;width:auto;max-width:150px;object-fit:contain;" loading="lazy">
                <div class="small text-gray fw-600 mt-2 partner-name"><?= e($p['name']) ?></div>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="row g-4 align-items-center justify-content-center text-center">
        <?php foreach (['Ministry of Youth','Rwanda Cooperation','Schools Network','Tech Partners'] as $name): ?>
          <div class="col-6 col-md-3">
            <div class="partner-logo p-3">
              <i class="fa fa-building text-navy" style="font-size:2rem;"></i>
              <div class="mt-2 fw-600 text-navy"><?= $name ?></div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <div class="cta-band mt-5">
      <h2>Ready to Start Your Journey?</h2>
      <p class="mx-auto mb-4" style="max-width:560px;">Join thousands of Rwandan youth learning digital, mental health and financial skills — completely free.</p>
      <div class="d-flex flex-wrap gap-3 justify-content-center">
        <a href="<?= APP_URL ?>/auth/register.php" class="btn btn-gold btn-lg">Create Free Account</a>
        <a href="<?= APP_URL ?>/pages/get-involved.php" class="btn btn-outline-light btn-lg">Become a Volunteer</a>
      </div>
    </div>
  </div>
</section>

<?php include __DIR__ . '/includes/footer.php'; ?>
