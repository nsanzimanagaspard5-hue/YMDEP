<?php
/**
 * pages/terms.php - Terms of Use
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
$pageTitle       = 'Terms of Use';
$pageDescription = 'The terms and conditions governing your use of the YEI platform.';
$pagePillar      = '';
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="page-header">
  <div class="container">
    <nav aria-label="breadcrumb"><ol class="breadcrumb">
      <li class="breadcrumb-item"><a href="<?= APP_URL ?>/">Home</a></li>
      <li class="breadcrumb-item active">Terms of Use</li>
    </ol></nav>
    <h1>Terms of Use</h1>
  </div>
</section>

<section class="section pt-2">
  <div class="container">
    <div class="row justify-content-center">
      <div class="col-lg-9">
        <div class="form-card">
          <h4>1. Acceptance of Terms</h4>
          <p class="text-gray">By accessing or using the YEI platform, you agree to be bound by these Terms of Use. If you do not agree, please do not use the platform.</p>

          <h4 class="mt-4">2. Accounts</h4>
          <p class="text-gray">You are responsible for maintaining the confidentiality of your account credentials and for all activity under your account. You must provide accurate information during registration.</p>

          <h4 class="mt-4">3. Acceptable Use</h4>
          <ul class="text-gray">
            <li>Use the platform for lawful purposes only.</li>
            <li>Do not harass, abuse or harm other users.</li>
            <li>Respect intellectual property and do not distribute content without permission.</li>
            <li>Do not attempt to breach platform security.</li>
          </ul>

          <h4 class="mt-4">4. Content</h4>
          <p class="text-gray">Learning resources and materials are provided for personal, educational use. Redistribution for commercial purposes is not permitted without written consent.</p>

          <h4 class="mt-4">5. Termination</h4>
          <p class="text-gray">We reserve the right to suspend or terminate accounts that violate these terms or platform policies.</p>

          <h4 class="mt-4">6. Limitation of Liability</h4>
          <p class="text-gray">YEI provides the platform on an "as is" basis and is not liable for any indirect or consequential damages arising from your use of the platform.</p>

          <h4 class="mt-4">7. Contact</h4>
          <p class="text-gray">Questions about these terms? Email <a href="mailto:<?= e(CONTACT_EMAIL) ?>"><?= e(CONTACT_EMAIL) ?></a>.</p>
        </div>
      </div>
    </div>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>