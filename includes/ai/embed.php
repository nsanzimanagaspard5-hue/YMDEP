<?php
/**
 * includes/ai/embed.php — reusable YMDEP AI component (inline embed).
 *
 * Drop this into a Program page or a Dashboard area. Before including,
 * the page may set any of: $aiContextType, $aiContextId, $aiContextLabel,
 * $aiTitle, $aiSubtitle, $aiWelcome. All are optional and safe.
 *
 * It ONLY loads its own CSS/JS (assets/css/ymdep-ai.css,
 * assets/js/ymdep-ai.js) — it does NOT load the existing website-wide
 * AI/WhatsApp widgets and does not modify them.
 */
if (!defined('APP_URL')) { require_once __DIR__ . '/../../includes/helpers.php'; }
startSecureSession();

require_once __DIR__ . '/core.php';
$_yeiAiCfg = yeiAiGetSettings();

$aiContextType  = $aiContextType  ?? 'general';
$aiContextId    = $aiContextId    ?? '';
$aiContextLabel = $aiContextLabel ?? '';
$aiTitle        = $aiTitle        ?? 'YEI AI Assistant';
$aiSubtitle     = $aiSubtitle     ?? 'Young Empowerment Initiative — Powered by AI';
$aiWelcome      = $aiWelcome      ?? ($_yeiAiCfg['welcome_message'] ?? "Hello! I'm YEI AI 👋\n\nI can help you explore YEI programs, understand digital, mental health, or financial literacy topics, and answer educational questions. What would you like to learn about?");

$_aiLogoSrc = function_exists('getYeiLogoUrl') ? getYeiLogoUrl() : APP_URL . '/uploads/logo/yei-logo.jpg';

$aiQuick = [
    ['📚  Find learning resources', 'Help me find YEI learning resources'],
    ['🎯  Create my learning path', 'I want to learn Digital Literacy, create a learning path for me'],
    ['💡  Give me learning advice', 'What should I study first on YEI?'],
    ['🔎  Find opportunities', 'What opportunities are available?'],
    ['📖  Explain this program', 'Explain this program to me'],
    ['🧠  Ask a general question', 'Explain how personal budgeting works with an example'],
];
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/ymdep-ai.css">
<script>
  window.YMDEP_AI = {
    appUrl: '<?= APP_URL ?>',
    csrf: '<?= function_exists('csrfToken') ? csrfToken() : '' ?>',
    logo: '<?= e($_aiLogoSrc) ?>',
    context: { type: '<?= e($aiContextType) ?>', id: '<?= e($aiContextId) ?>', label: '<?= e($aiContextLabel) ?>' }
  };
</script>

<div class="ymdep-ai" <?= !empty($aiContextType) && $aiContextType !== 'general' ? 'data-ai-panel' : '' ?>>
  <!-- Header -->
  <div class="ymdep-ai__header">
    <img class="ymdep-ai__logo" src="<?= e($_aiLogoSrc) ?>" alt="YEI logo">
    <div>
      <div class="ymdep-ai__name"><?= e($aiTitle) ?></div>
      <div class="ymdep-ai__sub"><?= e($aiSubtitle) ?></div>
    </div>
    <div class="ymdep-ai__status"><span class="dot"></span><?= !empty($_yeiAiCfg['ai_enabled']) ? 'Online' : 'Offline' ?></div>
  </div>

  <?php if ($aiContextLabel !== ''): ?>
  <div class="ymdep-ai__ctx">🧭 <span data-ai-ctx-text>Assistant context: <?= e($aiContextLabel) ?></span></div>
  <?php endif; ?>

  <!-- Messages -->
  <div class="ymdep-ai__body" data-ai-body>
    <div class="ymdep-ai__msg ymdep-ai__msg--bot">
      <img class="ymdep-ai__avatar" src="<?= e($_aiLogoSrc) ?>" alt="YEI AI">
      <div class="ymdep-ai__bubble"><?= nl2br(e($aiWelcome)) ?></div>
    </div>
  </div>

  <!-- Quick actions (functional) -->
  <div class="ymdep-ai__quick">
    <?php foreach ($aiQuick as [$label, $prompt]): ?>
      <button type="button" class="ymdep-ai__qbtn" data-ai-quick="<?= e($prompt) ?>"><?= e($label) ?></button>
    <?php endforeach; ?>
  </div>

  <!-- Input -->
  <form class="ymdep-ai__footer" data-ai-form autocomplete="off">
    <input class="ymdep-ai__input" data-ai-input type="text"
           placeholder="Ask YEI AI anything…" maxlength="800" aria-label="Ask YEI AI">
    <button type="submit" class="ymdep-ai__send" data-ai-send aria-label="Send to YEI AI">
      <i class="fa fa-paper-plane"></i>
    </button>
  </form>
</div>

<script src="<?= APP_URL ?>/assets/js/ymdep-ai.js"></script>
