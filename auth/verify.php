<?php
/**
 * auth/verify.php - Email confirmation link handler.
 * Marks email verified, generates OTP, emails it, redirects to OTP page.
 */
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mailer.php';
startSecureSession();

if (isset($_GET['token'])) {
    $token = sanitize($_GET['token']);
    $stmt  = db()->prepare('SELECT id, first_name, last_name, email, email_verified FROM users WHERE email_verify_token = ? AND email_verify_expires > NOW()');
    $stmt->execute([$token]);
    $row = $stmt->fetch();

    if ($row) {
        // Generate OTP
        $min     = (int)('1' . str_repeat('0', OTP_LENGTH - 1));
        $max     = (int)str_repeat('9', OTP_LENGTH);
        $otp     = (string)random_int($min, $max);
        $otpHash = hash('sha256', $otp);

        // email_otp_expires is computed by MySQL so it lines up with the
        // "email_otp_expires > NOW()" check in otp.php (PHP is UTC+2, MySQL UTC).
        db()->prepare('UPDATE users SET email_verified = 1, email_verify_token = NULL, email_verify_expires = NULL, email_otp = ?, email_otp_expires = ' . dbNowPlusExpression() . ' WHERE id = ?')
            ->execute([$otpHash, OTP_EXPIRY_MINUTES * 60, (int)$row['id']]);

        logActivity('verify_email', 'Email confirmed — OTP issued', (int)$row['id']);

        // Email is verified REGARDLESS of the mail result, so the admin
        // dashboard reflects "Verified" from this point on. Only the OTP
        // delivery is retried if SMTP hiccups.
        $otpSent = sendOtpEmail($row['email'], $row['first_name'] . ' ' . $row['last_name'], $otp, (int)$row['id']);
        logActivity('verify_email', $otpSent
            ? 'OTP email sent to ' . $row['email']
            : 'OTP email FAILED for ' . $row['email'] . ' — resend available', (int)$row['id']);

        // Store in session AND pass uid in URL so it works across browsers/tabs
        $_SESSION['pending_verify_uid'] = (int)$row['id'];
        redirect(APP_URL . '/auth/otp.php?uid=' . (int)$row['id'] . ($otpSent ? '' : '&resent=1'));
    }
}

// ── Invalid, expired, or already-used token ─────────────────
// A used token is NULLed in the database, so re-clicking the SAME link lands
// here. We deliberately do NOT try to guess which account a used token
// belonged to (that could send someone to another user's page). Instead the
// message below routes the user to the resend form, which safely detects an
// already-verified address and continues them to the code step.
$pageTitle = 'Invalid or Expired Link';
include __DIR__ . '/../includes/header.php';
?>
<section class="auth-page">
  <div class="auth-wrap">
    <div class="form-card text-center">
      <div style="font-size:3.4rem;color:#e67e22;"><i class="fa fa-envelope-open-text"></i></div>
      <h2 class="mt-3">This Link Is No Longer Valid</h2>
      <p class="text-gray">This confirmation link was already used, or it has expired (links stay valid for <?= TOKEN_EXPIRY_HOURS ?> hours). Your account is safe — request a fresh link below and we will continue from wherever you left off.</p>
      <a href="<?= APP_URL ?>/auth/resend-verification.php" class="btn btn-navy mt-2">Send Me a New Link</a>
      <p class="small mt-3 mb-0"><a href="<?= APP_URL ?>/auth/login.php">Back to login</a></p>
    </div>
  </div>
</section>
<?php include __DIR__ . '/../includes/footer.php'; ?>
