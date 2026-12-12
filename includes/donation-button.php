<?php
/**
 * includes/donation-button.php — Floating Donate button (left side).
 *
 * Shown on all public pages and non-admin authenticated pages.
 * NEVER shown in the admin dashboard (super_admin, director, dept_manager).
 * Included by footer.php automatically.
 */
if (!defined('APP_URL')) return;

// Hide for admin roles — use the existing role system, never create a new one.
if (function_exists('isLoggedIn') && isLoggedIn() && function_exists('currentUser')) {
    $_btnUser = currentUser();
    if ($_btnUser && in_array($_btnUser['role_slug'] ?? '', ['super_admin', 'director', 'dept_manager'], true)) {
        return; // Admin — do not render the button
    }
}
?>
<button type="button"
        class="donate-float"
        data-bs-toggle="modal"
        data-bs-target="#donationModal"
        aria-label="Support YEI — Donate"
        title="Support YEI">
  <i class="fa fa-hand-holding-heart" aria-hidden="true"></i>
  <span class="donate-tooltip">Support YEI</span>
</button>
