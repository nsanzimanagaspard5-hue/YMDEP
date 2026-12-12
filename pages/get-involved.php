<?php
/**
 * pages/get-involved.php - Get Involved with YMDEP
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
$pageTitle       = 'Get Involved';
$pageDescription = 'Join YEI as a youth participant, facilitator, volunteer, mentor or partner and help empower youth across Rwanda.';
$pagePillar      = '';
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="page-header">
  <div class="container">
    <nav aria-label="breadcrumb"><ol class="breadcrumb">
      <li class="breadcrumb-item"><a href="<?= APP_URL ?>/">Home</a></li>
      <li class="breadcrumb-item active">Get Involved</li>
    </ol></nav>
    <h1>Get Involved</h1>
    <p class="mb-0" style="color:rgba(255,255,255,.85);">There are many ways to be part of the YEI movement.</p>
  </div>
</section>

<section class="section pt-2">
  <div class="container">
    <div class="row g-4">
      <!-- Youth -->
      <div class="col-md-6 col-lg-4">
        <div class="pillar-card pillar-top">
          <div class="pillar-icon pillar-digital-bg"><i class="fa fa-user-graduate"></i></div>
          <h4>Join as a Youth</h4>
          <p class="text-gray">Participate in free live sessions, access resources, earn certificates and grow with a community of motivated peers.</p>
          <ul>
            <li>Free live training sessions</li>
            <li>Certificates on completion</li>
            <li>Community &amp; mentorship access</li>
          </ul>
          <a href="<?= APP_URL ?>/auth/register.php?role=participant" class="btn btn-digital mt-2">Register Now</a>
        </div>
      </div>
      <!-- Facilitator -->
      <div class="col-md-6 col-lg-4">
        <div class="pillar-card pillar-top mental">
          <div class="pillar-icon pillar-mental-bg"><i class="fa fa-chalkboard-user"></i></div>
          <h4>Become a Facilitator</h4>
          <p class="text-gray">Lead live sessions, share your expertise and shape the skills of the next generation.</p>
          <ul>
            <li>Create and manage sessions</li>
            <li>Upload learning resources</li>
            <li>Track participant attendance</li>
          </ul>
          <a href="<?= APP_URL ?>/auth/register.php?role=facilitator" class="btn btn-mental mt-2">Apply to Facilitate</a>
        </div>
      </div>
      <!-- Volunteer -->
      <div class="col-md-6 col-lg-4">
        <div class="pillar-card pillar-top financial">
          <div class="pillar-icon pillar-financial-bg"><i class="fa fa-hand-holding-heart"></i></div>
          <h4>Volunteer</h4>
          <p class="text-gray">Support sessions, mentor youth, help with events and contribute your time and talents.</p>
          <ul>
            <li>Community support roles</li>
            <li>Event &amp; session assistance</li>
            <li>Build your experience</li>
          </ul>
          <a href="<?= APP_URL ?>/auth/register.php?role=volunteer" class="btn btn-gold mt-2">Volunteer With Us</a>
        </div>
      </div>
      <!-- Mentor -->
      <div class="col-md-6 col-lg-4">
        <div class="pillar-card pillar-top">
          <div class="pillar-icon pillar-digital-bg"><i class="fa fa-people-roof"></i></div>
          <h4>Become a Mentor</h4>
          <p class="text-gray">Guide youth one-on-one, share your career journey and help young people set and achieve goals.</p>
          <ul>
            <li>1-on-1 youth mentorship</li>
            <li>Career guidance &amp; coaching</li>
            <li>Meaningful relationships</li>
          </ul>
          <a href="<?= APP_URL ?>/auth/register.php?role=mentor" class="btn btn-digital mt-2">Become a Mentor</a>
        </div>
      </div>
      <!-- Partner -->
      <div class="col-md-6 col-lg-4">
        <div class="pillar-card pillar-top mental">
          <div class="pillar-icon pillar-mental-bg"><i class="fa fa-handshake"></i></div>
          <h4>Partner With Us</h4>
          <p class="text-gray">Organizations, schools and businesses — collaborate to reach more youth and create lasting impact.</p>
          <ul>
            <li>Institutional partnerships</li>
            <li>Sponsorship opportunities</li>
            <li>Impact reporting</li>
          </ul>
          <a href="<?= APP_URL ?>/auth/register.php?role=partner" class="btn btn-mental mt-2">Become a Partner</a>
        </div>
      </div>
      <!-- Donate -->
      <div class="col-md-6 col-lg-4">
        <div class="pillar-card pillar-top financial">
          <div class="pillar-icon pillar-financial-bg"><i class="fa fa-gift"></i></div>
          <h4>Support a Youth</h4>
          <p class="text-gray">Your donation helps provide devices, data, learning materials and certificates for youth in need.</p>
          <ul>
            <li>Device &amp; connectivity support</li>
            <li>Learning materials</li>
            <li>Transparent reporting</li>
          </ul>
          <a href="<?= APP_URL ?>/pages/contact.php?subject=donation" class="btn btn-gold mt-2">Contact Us</a>
        </div>
      </div>
    </div>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>