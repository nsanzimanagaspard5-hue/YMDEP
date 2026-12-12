-- ═══════════════════════════════════════════════════════════════════════
-- YMDEP PHASE 1 MIGRATION — AUTOMATIC VERIFICATION OF EXISTING USERS
-- Safe, backward-compatible and idempotent: running it twice is harmless.
--
-- WHAT IT DOES
--   Satisfies the legacy "email verified" / "OTP verified" flags for every
--   existing account so that eligible users can log in without the
--   discontinued email-confirmation link and 6-digit code.
--
-- WHAT IT DOES **NOT** DO (deliberately)
--   • It never changes password_hash          (passwords stay exactly as they are)
--   • It never changes terms_accepted_at / media_consent (consents preserved)
--   • It never changes is_active             (suspended accounts stay suspended)
--   • It never changes approval_status       (staff approval stays mandatory)
--   • It never creates duplicate accounts
--   • It never touches enrollments, attempts, marks, certificates or posts
--
-- Apply with phpMyAdmin (Import) on InfinityFree, or:
--   php database/migrate.php      (CLI hosts — applies all pending files)
-- ═══════════════════════════════════════════════════════════════════════

UPDATE `users`
SET `email_verified`       = 1,
    `otp_verified_at`      = COALESCE(`otp_verified_at`, NOW()),
    `email_verify_token`   = NULL,
    `email_verify_expires` = NULL,
    `email_otp`            = NULL,
    `email_otp_expires`    = NULL
WHERE `email_verified` = 0
   OR `otp_verified_at` IS NULL;
