<?php
/**
 * pages/about.php - About YMDEP
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
$pageTitle       = 'About Us';
$pageDescription = 'Learn about YEI — our vision, mission, history, founder, departments, and Board of Directors empowering youth across Rwanda. Think well, Learn well, Earn well.';
$pagePillar      = '';
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="page-header">
  <div class="container">
    <nav aria-label="breadcrumb"><ol class="breadcrumb">
      <li class="breadcrumb-item"><a href="<?= APP_URL ?>/">Home</a></li>
      <li class="breadcrumb-item active">About</li>
    </ol></nav>
    <h1>About YEI</h1>
    <p class="mb-0" style="color:rgba(255,255,255,.85);">Young Empowerment Initiative</p>
  </div>
</section>

<!-- Vision & Mission -->
<section class="section pt-2">
  <div class="container">
    <div class="row g-4">
      <div class="col-lg-6">
        <div class="feature-card">
          <div class="f-icon digital-bg"><i class="fa fa-eye"></i></div>
          <span class="kicker">Our Vision</span>
          <h3>Positive Change, Community Impact</h3>
          <p class="text-gray">To become a youth-led organization in Africa that empowers African youth with digital literacy, mental health literacy, and financial literacy, creating young Africans who are digitally literate, psychologically resilient, and financially responsible citizens who create positive change in their communities and beyond.</p>
        </div>
      </div>
      <div class="col-lg-6">
        <div class="feature-card">
          <div class="f-icon mental-bg"><i class="fa fa-bullseye"></i></div>
          <span class="kicker">Our Mission</span>
          <h3>Youth-Led Empowerment</h3>
          <p class="text-gray">To empower African youth with digital literacy, psychological resilience, financial knowledge, and opportunities to create solutions, enabling them to achieve personal growth, economic independence, and positive community impact.</p>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- Values / Pillars -->
<section class="section section-alt">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">What We Stand For</span>
      <h2 class="section-title">Our Core Values</h2>
    </div>
    <div class="row g-4">
    <?php
    $values = [
        ['fa-handshake','Integrity','We build trust through transparency and accountability.'],
        ['fa-lightbulb','Innovation','We embrace new ideas and modern methods to deliver smart solutions.'],
        ['fa-users','Youth Leadership','Young people lead, shape and drive every initiative.'],
        ['fa-people-group','Inclusion','Every young person belongs, regardless of background or location.'],
        ['fa-hands-holding-circle','Collaboration','We grow stronger by working with partners and communities.'],
        ['fa-star','Excellence','We pursue quality and continuous improvement in all we do.'],
        ['fa-shield-halved','Accountability','We take ownership of our actions and their impact.'],
        ['fa-hand-holding-heart','Respect','We treat every person with dignity, fairness and care.'],
        ['fa-earth-africa','Community Impact','We measure success by the positive difference we create.'],
        ['fa-book-open-reader','Lifelong Learning','We never stop learning, growing and inspiring others.'],
    ];
    foreach ($values as [$icon,$title,$desc]): ?>
      <div class="col-6 col-md-3 col-lg-2">
        <div class="feature-card text-center">
          <div class="f-icon navy-bg mx-auto"><i class="fa <?= $icon ?>"></i></div>
          <h6><?= $title ?></h6>
          <p class="text-gray mb-0" style="font-size:.9rem;"><?= $desc ?></p>
        </div>
      </div>
    <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- YEI BOARD OF DIRECTORS (immediately follows Core Values) -->
<?= renderYeiBoardSection('about') ?>

<!-- Three-Department Blended Model -->
<section class="section">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">How We Are Structured</span>
      <h2 class="section-title">A Blended Three-Department Model</h2>
      <p class="section-sub mx-auto">YEI is delivered through <strong>three departments</strong>, each responsible for one of the core pillars. University students from UR-CE apply what they learn in their studies while supporting students from other academic disciplines and empowering youth in the wider community.</p>
    </div>
    <div class="row g-4">
      <div class="col-md-4">
        <div class="feature-card h-100 pillar-top mental">
          <div class="f-icon mental-bg"><i class="fa fa-brain"></i></div>
          <span class="badge badge-mental">Department 1</span>
          <h4>Mental Health Literacy Department</h4>
          <p class="text-gray">Supports the <strong>Mental Health Literacy</strong> pillar — helping youth build psychological coping skills, emotional well-being and mental resilience.</p>
          <div class="small fw-600" style="color:var(--mental);"><i class="fa fa-users me-1"></i>Supported by <strong>UR-CE Educational Psychology students</strong> and <strong>professional psychologists</strong>.</div>
        </div>
      </div>
      <div class="col-md-4">
        <div class="feature-card h-100 pillar-top digital">
          <div class="f-icon digital-bg"><i class="fa fa-laptop-code"></i></div>
          <span class="badge badge-digital">Department 2</span>
          <h4>Digital Literacy Department</h4>
          <p class="text-gray">Supports the <strong>Digital Literacy</strong> pillar — teaching digital skills, online safety, AI tools, freelancing, content creation and online productivity.</p>
          <div class="mt-2 fw-600" style="color:var(--digital);"><i class="fa fa-users me-1"></i>Supported by <strong>UR-CE Computer Science students</strong>.</div>
        </div>
      </div>
      <div class="col-md-4">
        <div class="feature-card h-100 pillar-top financial">
          <div class="f-icon financial-bg"><i class="fa fa-coins"></i></div>
          <span class="badge badge-financial">Department 3</span>
          <h4>Financial Literacy Department</h4>
          <p class="text-gray">Supports the <strong>Financial Literacy</strong> pillar — teaching budgeting, saving, investing and national programs like Ejo Heza.</p>
          <div class="mt-2 fw-600" style="color:var(--financial);"><i class="fa fa-users me-1"></i>Supported by <strong>UR-CE Mathematics and Economics students</strong> and <strong>financial experts</strong>.</div>
        </div>
      </div>
    </div>
    <div class="alert alert-light border mt-4" style="background:#f5f8fd;">
      <i class="fa fa-circle-info text-digital me-2"></i><strong>Youth in Action</strong> is the fourth programmatic pillar — not a fourth department. It works across the three departments wherever relevant, especially around opportunities, projects, innovation, community action and solution development.
    </div>
  </div>
</section>

<section class="section">
  <div class="container">
    <div class="row align-items-center g-5">
      <div class="col-lg-6">
        <span class="kicker">Our Story</span>
        <h2 class="section-title">A Journey of Hope and Growth</h2>
        <p class="text-gray">YEI was founded to answer one question: <em>how can every young person in Rwanda thrive in the modern era?</em></p>
        <p class="text-gray">We began with small community training sessions and grew into a national platform bringing together youth, facilitators, volunteers, mentors, schools and partners. Today we deliver live programs in digital literacy, mental health and financial responsibility — Think well, Learn well, Earn well.</p>
        <ul class="text-gray" style="font-size:.95rem;">
          <li class="my-1"><i class="fa fa-check text-digital me-2"></i>Community-led live training sessions</li>
          <li class="my-1"><i class="fa fa-check text-digital me-2"></i>Free learning resources for all youth</li>
          <li class="my-1"><i class="fa fa-check text-digital me-2"></i>Mentorship and volunteer networks</li>
          <li class="my-1"><i class="fa fa-check text-digital me-2"></i>Partnerships with schools and institutions</li>
        </ul>
      </div>
      <div class="col-lg-6">
        <div class="feature-card">
          <div class="d-flex align-items-center gap-3 mb-3">
            <div class="avatar-circle bg-financial text-white d-flex align-items-center justify-content-center fw-700" style="width:64px;height:64px;font-size:1.4rem;">E</div>
            <div>
              <h4 class="mb-0">Elie Ufashijwenimana</h4>
              <div class="text-gray">Founder, YEI</div>
            </div>
          </div>
          <p class="text-gray fst-italic">"I started YEI because I believe every young African has the potential to lead — if they are given the right skills, the right support, and the right community. Our mission is to make sure no young person is left behind."</p>
        </div>
      </div>
    </div>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>