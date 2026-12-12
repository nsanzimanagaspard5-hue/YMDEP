<?php
/**
 * pages/privacy.php - Privacy Policy
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
$pageTitle       = 'Privacy Policy';
$pageDescription = 'How YEI collects, uses and protects your personal information.';
$pagePillar      = '';
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="page-header">
  <div class="container">
    <nav aria-label="breadcrumb"><ol class="breadcrumb">
      <li class="breadcrumb-item"><a href="<?= APP_URL ?>/">Home</a></li>
      <li class="breadcrumb-item active">Privacy Policy</li>
    </ol></nav>
    <h1>Privacy Policy</h1>
  </div>
</section>

<section class="section pt-2">
  <div class="container">
    <div class="row justify-content-center">
      <div class="col-lg-9">
        <div class="form-card">
          <h4>1. Information We Collect</h4>
          <p class="text-gray">We collect information you provide during registration — such as your name, email, phone number and demographic details — as well as data about your participation in sessions and your activity on the platform.</p>

          <h4 class="mt-4">2. How We Use Your Information</h4>
          <ul class="text-gray">
            <li>To provide and manage our programs and live sessions.</li>
            <li>To track attendance and issue certificates.</li>
            <li>To send you session reminders, announcements and notifications.</li>
            <li>To generate impact statistics (aggregated and anonymised).</li>
            <li>To improve our services and communicate with you.</li>
          </ul>

          <h4 class="mt-4">3. Data Protection</h4>
          <p class="text-gray">We use industry-standard security measures including encryption, secure sessions and access controls to protect your personal data. Passwords are stored using strong hashing.</p>

          <h4 class="mt-4">4. Sharing of Information</h4>
          <p class="text-gray">We do not sell your personal information. We may share aggregated, anonymised statistics with partners and donors, and may share limited data with our partners only as necessary to deliver our programs.</p>

          <h4 class="mt-4">5. Your Rights</h4>
          <p class="text-gray">You may request access to, correction of, or deletion of your personal data at any time by contacting us. You can also opt out of communications.</p>

          <h4 class="mt-4">6. Contact</h4>
          <p class="text-gray">For privacy questions, email <a href="mailto:<?= e(CONTACT_EMAIL) ?>"><?= e(CONTACT_EMAIL) ?></a>.</p>
        </div>
      </div>
    </div>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>