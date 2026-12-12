<?php
/**
 * dashboard/ymdep-ai.php — NEW YMDEP AI page inside the dashboard.
 * Available to every authenticated user (participant, volunteer,
 * facilitator, partner) and to admins with the same assistant.
 * Admins receive program/resource/planning-oriented help too.
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();

$dashTitle = 'YEI AI';
$isAdmin = isAdmin();

$aiContextType  = 'general';
$aiContextId    = '';
$aiContextLabel = '';
$aiTitle        = 'YEI AI';
$aiSubtitle     = 'Your intelligent learning & opportunity assistant';
$aiWelcome      = "Hello, " . htmlspecialchars($u['first_name'] ?? '') . "! I'm YEI AI 👋\n\n"
    . "I can help you:\n"
    . "• Explore YEI programs, pillars and departments\n"
    . "• Find learning resources and articles\n"
    . "• Create a personalized learning path\n"
    . "• Get study, career and skills advice\n"
    . ($isAdmin ? "• Plan programs and discover content for learners\n" : "")
    . "• Research current opportunities and information\n\n"
    . "What would you like to learn about?";
?>
<?php include __DIR__ . '/../includes/dash_header.php'; ?>

<div class="mb-4">
  <h6 class="fw-700 text-navy mb-1"><i class="fa fa-robot me-2"></i>YEI AI</h6>
  <p class="text-gray mb-0 small">Your intelligent learning and opportunity assistant — built for Programs and dashboards. Ask it anything about YEI learning, your next steps, or current opportunities.</p>
</div>

<?php if ($isAdmin): ?>
<div class="alert alert-info small mb-4">
  <i class="fa fa-shield-halved me-2"></i><strong>Admin mode:</strong> YEI AI can additionally help you plan programs, discover resources for pillars, understand learner needs and summarize collections of content.
</div>
<?php endif; ?>

<div class="row g-4">
  <div class="col-12">
    <?php include __DIR__ . '/../includes/ai/embed.php'; ?>
  </div>
</div>

<?php include __DIR__ . '/../includes/dash_footer.php'; ?>
