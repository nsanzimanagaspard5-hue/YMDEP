<?php
/**
 * pages/contact.php - Contact YMDEP
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
$pageTitle       = 'Contact Us';
$pageDescription = 'Get in touch with YEI — send us a message, reach us on WhatsApp, or visit us at UR-CE, Rukara Campus, Kayonza, Rwanda.';
$pagePillar      = '';

$sent = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $name    = sanitize($_POST['name'] ?? '');
    $email   = filter_var($_POST['email'] ?? '', FILTER_VALIDATE_EMAIL);
    $phone   = sanitize($_POST['phone'] ?? '');
    $subject = sanitize($_POST['subject'] ?? '');
    $message = sanitize($_POST['message'] ?? '');

    if ($name && $email && $subject && $message) {
        $stmt = db()->prepare('INSERT INTO contact_messages (name,email,phone,subject,message) VALUES (?,?,?,?,?)');
        $stmt->execute([$name, $email, $phone, $subject, $message]);
        logActivity('contact_message', 'Contact form submitted by ' . $email);
        $sent = true;
    } else {
        flash('error', 'Please complete all required fields.');
    }
}
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="page-header">
  <div class="container">
    <nav aria-label="breadcrumb"><ol class="breadcrumb">
      <li class="breadcrumb-item"><a href="<?= APP_URL ?>/">Home</a></li>
      <li class="breadcrumb-item active">Contact</li>
    </ol></nav>
    <h1>Contact Us</h1>
    <p class="mb-0" style="color:rgba(255,255,255,.85);">We would love to hear from you.</p>
  </div>
</section>

<section class="section pt-2">
  <div class="container">
    <div class="row g-5">
      <div class="col-lg-5">
        <span class="kicker">Get In Touch</span>
        <h2 class="section-title">Let's Talk</h2>
        <p class="text-gray">Have a question about our programs, partnerships, donations or volunteering? Reach out any time.</p>

        <div class="d-flex gap-3 mt-4">
          <a class="d-flex align-items-center gap-3 text-decoration-none contact-card p-3 rounded-3" style="border:1px solid var(--border);width:100%;" href="mailto:<?= e(CONTACT_EMAIL) ?>?subject=<?= rawurlencode('Message to YEI') ?>">
            <div class="f-icon navy-bg flex-shrink-0"><i class="fa fa-envelope"></i></div>
            <div>
              <div class="fw-700 text-navy">Email Us</div>
              <div class="text-gray small">Write to the YEI team</div>
            </div>
          </a>
        </div>
        <div class="d-flex gap-3 mt-3">
          <a class="d-flex align-items-center gap-3 text-decoration-none contact-card p-3 rounded-3" style="border:1px solid var(--border);width:100%;" href="https://wa.me/<?= preg_replace('/\D/','',WHATSAPP_NUMBER) ?>?text=<?= rawurlencode('Hello YEI, I have a question about your programs.') ?>" target="_blank" rel="noopener">
            <div class="f-icon mental-bg flex-shrink-0"><i class="fab fa-whatsapp"></i></div>
            <div>
              <div class="fw-700 text-navy">WhatsApp</div>
              <div class="text-gray small">Chat with us now</div>
            </div>
          </a>
        </div>
        <div class="d-flex gap-3 mt-3">
          <div class="f-icon financial-bg"><i class="fa fa-location-dot"></i></div>
          <div>
            <div class="fw-700 text-navy">Our Office</div>
            <div class="text-gray"><?= e(CONTACT_LOCATION) ?></div>
          </div>
        </div>
        <div class="d-flex gap-3 mt-3">
          <div class="f-icon navy-bg"><i class="fa fa-clock"></i></div>
          <div>
            <div class="fw-700 text-navy">Working Hours</div>
            <div class="text-gray"><?= e(CONTACT_HOURS) ?> — we are always available for you.</div>
          </div>
        </div>

        <div class="card card-shadow mt-4 p-0" style="overflow:hidden;">
          <iframe title="YEI location map — UR-CE, Rukara Campus, Kayonza" src="https://www.openstreetmap.org/export/embed.html?bbox=30.55%2C-1.80%2C30.65%2C-1.74&amp;layer=mapnik&amp;marker=-1.7729%2C30.5973" width="100%" height="240" style="border:0;" loading="lazy"></iframe>
        </div>
      </div>

      <div class="col-lg-7">
        <div class="form-card">
          <?php if ($sent): ?>
            <div class="alert alert-success"><i class="fa fa-circle-check me-2"></i>Thank you! Your message has been sent. We will get back to you soon.</div>
          <?php endif; ?>
          <form method="post" action="<?= $_SERVER['PHP_SELF'] ?>">
            <?= csrfField() ?>
            <div class="row g-3">
              <div class="col-md-6">
                <label class="form-label" for="name">Full Name *</label>
                <input class="form-control" type="text" id="name" name="name" required maxlength="150">
              </div>
              <div class="col-md-6">
                <label class="form-label" for="email">Email *</label>
                <input class="form-control" type="email" id="email" name="email" required maxlength="191">
              </div>
              <div class="col-md-6">
                <label class="form-label" for="phone">Phone</label>
                <input class="form-control" type="tel" id="phone" name="phone" maxlength="20">
              </div>
              <div class="col-md-6">
                <label class="form-label" for="subject">Subject *</label>
                <input class="form-control" type="text" id="subject" name="subject" required list="subjects"
                       value="<?= isset($_GET['subject']) ? e($_GET['subject']) : '' ?>">
                <datalist id="subjects">
                  <option value="General Inquiry"><option value="Programs"><option value="Partnership">
                  <option value="Volunteering"><option value="Donation"><option value="Media">
                </datalist>
              </div>
              <div class="col-12">
                <label class="form-label" for="message">Message *</label>
                <textarea class="form-control" id="message" name="message" rows="5" required maxlength="5000"></textarea>
              </div>
              <div class="col-12">
                <button type="submit" class="btn btn-navy btn-lg"><i class="fa fa-paper-plane me-2"></i>Send Message</button>
              </div>
            </div>
          </form>
        </div>
      </div>
    </div>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>