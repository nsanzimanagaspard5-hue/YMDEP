<?php
/**
 * includes/protection.php — browser content protection for course pages
 * ────────────────────────────────────────────────────────────────────────────
 * Emits the small CSS + JS bundle that discourages copying, downloading and
 * printing protected course material and assessments.
 *
 * HOW TO USE
 *   1. include this file near the top of <head> (header.php already ran):
 *        <?php include __DIR__ . '/../../includes/protection.php'; ?>
 *   2. put data-ymdep-protected="1" on the element wrapping the content.
 *
 * WHAT IT IS, AND WHAT IT IS NOT
 *   It raises the effort needed to use normal browser controls (right-click,
 *   Ctrl+C / Ctrl+S / Ctrl+P / Ctrl+U, drag-and-drop, "Save as PDF") against
 *   protected learning content.
 *
 *   It CANNOT prevent an operating-system screenshot, a camera, a second
 *   device, developer tools, a browser extension or a modified client, and it
 *   makes no such promise. The authoritative control over protected FILES is
 *   server-side authorisation (api/resource.php), which decides whether a
 *   request is allowed to read a resource at all.
 *
 *   It intentionally does NOT interfere with reading, scrolling, zooming,
 *   navigation, accessibility tools, or typing answers in a form.
 *
 * Printing yields a short explanatory notice rather than a silently blank page.
 */
if (!defined('APP_URL')) {
    require_once __DIR__ . '/helpers.php';
}
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/ymdep-protect.css">
<style>
  /* Only present on pages that include this file. */
  .ymdep-protected-note {
    display: none;
    font: 500 14px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
    padding: 24px;
    text-align: center;
    color: #333;
  }
  @media print {
    .ymdep-protected-note { display: block; }
  }
</style>
<script src="<?= APP_URL ?>/assets/js/course-protect.js" defer></script>