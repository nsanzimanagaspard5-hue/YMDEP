<?php // includes/footer.php — all URLs via APP_URL / assetUrl() from config/config.php ?>
</main>

<!-- FOOTER -->
<footer class="ymdep-footer" role="contentinfo">
  <div class="container">
    <div class="row g-4 py-5">

      <!-- Brand -->
      <div class="col-lg-4">
        <div class="d-flex align-items-center gap-2 mb-3">
          <?php
          $_fLogoSrc = function_exists('getYeiLogoUrl') ? getYeiLogoUrl() : APP_URL . '/uploads/logo/yei-logo.jpg';
          ?>
          <img src="<?= e($_fLogoSrc) ?>" alt="YEI Logo" width="48" height="48" loading="lazy" style="height:48px;width:auto;max-width:130px;object-fit:contain;border-radius:8px;background:#fff;padding:3px;">
          <div>
            <div class="footer-brand-name">YEI</div>
            <div class="footer-brand-sub">Young Empowerment Initiative</div>
          </div>
        </div>
        <p class="footer-desc">Empowering Rwandan youth through Digital Literacy, Mental Health Literacy, and Financial Literacy — Think well, Learn well, Earn well.</p>
        <div class="social-links d-flex gap-3 mt-3">
          <?php foreach (['facebook'=>'fa-facebook-f','twitter'=>'fa-x-twitter','instagram'=>'fa-instagram','linkedin'=>'fa-linkedin-in','youtube'=>'fa-youtube'] as $key => $icon):
            $sUrl = getSetting($key . '_url'); if (!$sUrl) continue; ?>
            <a href="<?= e($sUrl) ?>" target="_blank" rel="noopener" class="social-link" aria-label="<?= ucfirst($key) ?>">
              <i class="fab <?= $icon ?>"></i>
            </a>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- Programs -->
      <div class="col-lg-2 col-md-4">
        <h6 class="footer-heading">Programs</h6>
        <ul class="footer-links">
          <li><a href="<?= APP_URL ?>/pages/programs/digital-literacy.php"><i class="fa fa-laptop-code me-1"></i>Digital Literacy</a></li>
          <li><a href="<?= APP_URL ?>/pages/programs/mental-health.php"><i class="fa fa-brain me-1"></i>Mental Health</a></li>
          <li><a href="<?= APP_URL ?>/pages/programs/financial-literacy.php"><i class="fa fa-coins me-1"></i>Financial Literacy</a></li>
          <li><a href="<?= APP_URL ?>/pages/programs/youth-in-action.php"><i class="fa fa-hands-holding-circle me-1"></i>Youth In Action</a></li>
          <li><a href="<?= APP_URL ?>/pages/opportunities.php"><i class="fa fa-star me-1"></i>Opportunities</a></li>
          <li><a href="<?= APP_URL ?>/pages/resources.php"><i class="fa fa-folder-open me-1"></i>Resources</a></li>
        </ul>
      </div>

      <!-- Quick Links -->
      <div class="col-lg-2 col-md-4">
        <h6 class="footer-heading">Quick Links</h6>
        <ul class="footer-links">
          <li><a href="<?= APP_URL ?>/pages/about.php">About Us</a></li>
          <li><a href="<?= APP_URL ?>/pages/impact.php">Our Impact</a></li>
          <li><a href="<?= APP_URL ?>/pages/get-involved.php">Get Involved</a></li>
          <li><a href="<?= APP_URL ?>/pages/blog/index.php">Blog</a></li>
          <li><a href="<?= APP_URL ?>/pages/social.php">Social</a></li>
          <li><a href="<?= APP_URL ?>/pages/contact.php">Contact</a></li>
        </ul>
      </div>

      <!-- Get Involved -->
      <div class="col-lg-2 col-md-4">
        <h6 class="footer-heading">Get Involved</h6>
        <ul class="footer-links">
          <li><a href="<?= APP_URL ?>/auth/register.php?role=participant">Join as Youth</a></li>
          <li><a href="<?= APP_URL ?>/auth/register.php?role=facilitator">Become Facilitator</a></li>
          <li><a href="<?= APP_URL ?>/auth/register.php?role=volunteer">Volunteer</a></li>
          <li><a href="<?= APP_URL ?>/auth/register.php?role=partner">Partner With Us</a></li>
        </ul>
      </div>

      <!-- Contact -->
      <div class="col-lg-2">
        <h6 class="footer-heading">Contact</h6>
        <ul class="footer-links">
          <li><a href="mailto:<?= e(CONTACT_EMAIL) ?>?subject=Message%20to%20YEI" aria-label="Email YEI"><i class="fa fa-envelope me-1"></i>Email Us</a></li>
          <li><a href="https://wa.me/<?= preg_replace('/\D/', '', WHATSAPP_NUMBER) ?>?text=<?= rawurlencode('Hello YEI, I have a question about your programs.') ?>" target="_blank" rel="noopener" aria-label="Message YEI on WhatsApp"><i class="fab fa-whatsapp me-1"></i>WhatsApp</a></li>
          <li><a href="<?= APP_URL ?>/pages/contact.php"><i class="fa fa-map-marker-alt me-1"></i>Visit Us</a></li>
          <li><a href="<?= APP_URL ?>/pages/contact.php"><i class="fa fa-clock me-1"></i>Open <?= e(CONTACT_HOURS) ?></a></li>
        </ul>
      </div>
    </div>

    <div class="footer-bottom d-flex flex-column flex-md-row justify-content-between align-items-center py-3 gap-2">
      <p class="mb-0 small">&copy; <?= date('Y') ?> YEI Rwanda. All rights reserved.</p>
      <div class="d-flex gap-3 small">
        <a href="<?= APP_URL ?>/pages/privacy.php">Privacy Policy</a>
        <a href="<?= APP_URL ?>/pages/terms.php">Terms of Use</a>
        <a href="<?= APP_URL ?>/sitemap.php">Sitemap</a>
      </div>
    </div>
  </div>
</footer>

<!-- WhatsApp Floating Button -->
<a href="https://wa.me/<?= preg_replace('/\D/', '', WHATSAPP_NUMBER) ?>?text=<?= rawurlencode('Hello YEI, I have a question about your programs.') ?>"
   class="whatsapp-float" target="_blank" rel="noopener" aria-label="Chat on WhatsApp">
  <i class="fab fa-whatsapp"></i>
  <span class="whatsapp-tooltip">Chat with us</span>
</a>

<!-- Donation Floating Button -->
<?php require_once __DIR__ . '/donation-button.php'; ?>

<!-- AI Assistant Floating Button -->
<button class="ai-float" id="aiToggle" aria-label="Open AI Assistant" aria-expanded="false">
  <i class="fa fa-robot"></i>
  <span class="ai-tooltip">AI Assistant</span>
</button>

<!-- AI Chat Widget -->
<?php
$_footerAiWelcome = "Hello! I'm the YEI AI Assistant. Ask me about YEI programmes, courses, digital skills, financial literacy, wellbeing education, or general learning questions.";
if (is_file(__DIR__ . '/ai/core.php')) {
    try {
        require_once __DIR__ . '/ai/core.php';
        if (function_exists('yeiAiGetSettings')) {
            $_footerAiCfg = yeiAiGetSettings();
            if (!empty($_footerAiCfg['welcome_message'])) {
                $_footerAiWelcome = (string)$_footerAiCfg['welcome_message'];
            }
        }
    } catch (Throwable $e) {}
}
?>
<div class="ai-chat-widget" id="aiChatWidget" role="dialog" aria-label="YEI AI Assistant" aria-hidden="true">
  <div class="ai-chat-header">
    <div class="d-flex align-items-center gap-2">
      <div class="ai-avatar"><i class="fa fa-robot"></i></div>
      <div>
        <div class="fw-600">YEI AI Assistant</div>
        <div class="ai-status"><span class="status-dot"></span> Online</div>
      </div>
    </div>
    <button class="btn-close btn-close-white" id="aiClose" aria-label="Close AI Assistant"></button>
  </div>
  <div class="ai-chat-body" id="aiChatBody">
    <div class="ai-message bot">
      <div class="ai-bubble"><?= nl2br(e($_footerAiWelcome)) ?></div>
    </div>
  </div>
  <div class="ai-chat-footer">
    <div class="ai-quick-btns mb-2">
      <button class="ai-quick-btn" data-q="What programs does YEI offer?">Programs</button>
      <button class="ai-quick-btn" data-q="How do I register?">Register</button>
      <button class="ai-quick-btn" data-q="How do I join a session?">Sessions</button>
      <button class="ai-quick-btn" data-q="How can I volunteer?">Volunteer</button>
    </div>
    <form id="aiForm" class="d-flex gap-2">
      <input type="text" id="aiInput" class="form-control form-control-sm"
             placeholder="Ask me anything..." autocomplete="off" maxlength="500"
             aria-label="Ask the AI assistant a question">
      <button type="submit" class="btn btn-primary btn-sm px-3" aria-label="Send question">
        <i class="fa fa-paper-plane"></i>
      </button>
    </form>
  </div>
</div>

<!-- Donation Modal -->
<?php require_once __DIR__ . '/donation-modal.php'; ?>

<?php
// ── EMAIL SAFETY NET (no cron jobs required) ────────────────────────────────
// If any email is still waiting in the queue (for example because a visitor's
// browser blocked the 1x1 "kick" image, or the request that queued it ended
// early), deliver a few jobs right AFTER this page has been sent to the
// browser. Throttled internally to once a minute per visitor and skipped
// entirely when the queue is empty, so it costs ~nothing.
if (is_file(__DIR__ . '/email_queue.php')) {
    require_once __DIR__ . '/email_queue.php';
    if (function_exists('ymdepEmailQueueFooterDrain')) {
        ymdepEmailQueueFooterDrain(3);
    }
}
?>

<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<!-- jQuery -->
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<!-- Chart.js -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<!-- Main JS — path resolved from APP_URL in config/config.php -->
<script src="<?= assetUrl('assets/js/main.js') ?>"></script>
<script src="<?= assetUrl('assets/js/donation.js') ?>"></script>
<script src="<?= assetUrl('assets/js/ai-assistant.js') ?>"></script>
</body>
</html>
