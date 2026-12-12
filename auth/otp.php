<?php
/**
 * auth/otp.php - Enter the one-time verification code.
 * Accepts uid from session OR from GET param (for cross-browser email links).
 */
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/../includes/email_queue.php';
startSecureSession();

// Accept uid from session or URL (verify.php passes it in the redirect)
$uid = (int)($_SESSION['pending_verify_uid'] ?? ($_GET['uid'] ?? 0));
$user = null;
if ($uid > 0) {
    $stmt = db()->prepare('SELECT id, first_name, last_name, email, email_verified, email_otp_expires FROM users WHERE id = ?');
    $stmt->execute([$uid]);
    $user = $stmt->fetch();
}

// Sync session so subsequent POSTs work
if ($uid > 0) $_SESSION['pending_verify_uid'] = $uid;

if (!$user || !$user['email_verified']) {
    unset($_SESSION['pending_verify_uid']);
    $pageTitle = 'Verification Required';
    include __DIR__ . '/../includes/header.php';
    ?>
    <section class="auth-page"><div class="auth-wrap"><div class="form-card text-center">
      <div style="font-size:3.2rem;color:#e74c3c;"><i class="fa fa-shield-halved"></i></div>
      <h2 class="mt-3">Email Not Verified</h2>
      <p class="text-gray">Please confirm your email first using the link we sent you, then come back here.</p>
      <a href="<?= APP_URL ?>/auth/resend-verification.php" class="btn btn-navy mt-2">Resend Confirmation Email</a>
    </div></div></section>
    <?php
    include __DIR__ . '/../includes/footer.php';
    exit;
}

$errors = [];
$resend = false;
$resendFailed = false;
// verify.php redirects here with resent=1 when the OTP could not be sent.
$otpDeliveryProblem = isset($_GET['resent']);

$otpAttemptKey     = 'otp_attempts_' . $uid;
$otpResendKey      = 'otp_last_resend_' . $uid;
$otpResendCountKey = 'otp_resend_count_' . $uid;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    if (isset($_POST['resend'])) {
        $now               = time();
        $lastResend        = (int)($_SESSION[$otpResendKey] ?? 0);
        $resendWindowStart = (int)($_SESSION[$otpResendKey . '_start'] ?? $now);
        if ($now - $resendWindowStart > 900) {
            $_SESSION[$otpResendCountKey]       = 0;
            $resendWindowStart                  = $now;
        }
        $_SESSION[$otpResendKey . '_start'] = $resendWindowStart;

        if ($now - $lastResend < 60) {
            $wait     = 60 - ($now - $lastResend);
            $errors[] = 'Please wait ' . $wait . ' second' . ($wait === 1 ? '' : 's') . ' before requesting another code.';
        } elseif ((int)($_SESSION[$otpResendCountKey] ?? 0) >= 3) {
            $errors[] = 'Too many resend requests. Please wait 15 minutes before requesting another code.';
        } else {
            $otp     = (string)random_int((int)('1' . str_repeat('0', OTP_LENGTH - 1)), (int)str_repeat('9', OTP_LENGTH));
            $otpHash = hash('sha256', $otp);
            db()->prepare('UPDATE users SET email_otp = ?, email_otp_expires = ' . dbNowPlusExpression() . ' WHERE id = ?')
                ->execute([$otpHash, OTP_EXPIRY_MINUTES * 60, $uid]);

            // A new code always replaces the old one, so a failed send can
            // never leave the user entering a stale code.
            $sentOk = sendOtpEmail($user['email'], $user['first_name'] . ' ' . $user['last_name'], $otp, $uid);
            $_SESSION[$otpResendKey]      = time();
            $_SESSION[$otpResendCountKey] = (int)($_SESSION[$otpResendCountKey] ?? 0) + 1;
            logActivity('otp_resend', ($sentOk ? 'New OTP sent to ' : 'New OTP FAILED for ') . $user['email'], $uid);

            // Background retry safety net.
            if (function_exists('ymdepEmailQueueAfterResponse')) {
                ymdepEmailQueueAfterResponse($uid, 2);
            }
            $resend  = $sentOk;
            $resendFailed = !$sentOk;
            if (!$sentOk) {
                $errors[] = 'We could not send the new code just now. Please wait a minute and try again.';
            }
        }
    } else {
        $code = sanitize($_POST['otp'] ?? '');
        if (!preg_match('/^\d{' . OTP_LENGTH . '}$/', $code)) {
            $errors[] = 'Please enter the ' . OTP_LENGTH . '-digit code from your email.';
        } elseif ((int)($_SESSION[$otpAttemptKey] ?? 0) >= 5) {
            $errors[] = 'Too many invalid attempts. Please request a new code.';
        } else {
            $stmt = db()->prepare('SELECT id FROM users WHERE id = ? AND email_otp = ? AND email_otp_expires > NOW()');
            $stmt->execute([$uid, hash('sha256', $code)]);
            if ($stmt->fetch()) {
                // Check if otp_verified_at column exists (added by migration)
                try {
                    db()->prepare('UPDATE users SET email_otp = NULL, email_otp_expires = NULL, otp_verified_at = NOW() WHERE id = ?')->execute([$uid]);
                } catch (Throwable $e) {
                    db()->prepare('UPDATE users SET email_otp = NULL, email_otp_expires = NULL WHERE id = ?')->execute([$uid]);
                }
                unset($_SESSION['pending_verify_uid'], $_SESSION[$otpAttemptKey]);
                $_SESSION['pending_consent_uid'] = $uid;
                logActivity('otp_verified', 'OTP verified — moving to consent', $uid);
                redirect(APP_URL . '/auth/consent.php?uid=' . $uid);
            } else {
                $_SESSION[$otpAttemptKey] = (int)($_SESSION[$otpAttemptKey] ?? 0) + 1;
                $errors[] = 'That code is invalid or has expired. Please try again or request a new one.';
            }
        }
    }
}

$pageTitle = 'Enter Verification Code';
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="auth-page">
  <div class="auth-wrap">
    <div class="auth-logo">
      <h2>Enter Your Verification Code</h2>
      <p class="text-gray">We emailed a <?= OTP_LENGTH ?>-digit code to <strong><?= e($user['email']) ?></strong>.</p>
    </div>
    <div class="form-card">
      <?php if ($resend): ?>
        <div class="alert alert-success small"><i class="fa fa-paper-plane me-1"></i>A new code has been sent to <strong><?= e($user['email']) ?></strong>. It expires in <?= OTP_EXPIRY_MINUTES ?> minutes.</div>
        <?php echo ymdepEmailKickTag($uid, 2); ?>
      <?php elseif ($otpDeliveryProblem): ?>
        <div class="alert alert-warning small">
          <i class="fa fa-triangle-exclamation me-1"></i>
          Your email address is confirmed, but we could not send the <?= OTP_LENGTH ?>-digit code just now.
          Use <strong>&ldquo;Resend code&rdquo;</strong> below and we will send it again right away.
        </div>
      <?php endif; ?>
      <?php if ($resendFailed): ?>
        <div class="alert alert-danger small"><i class="fa fa-circle-exclamation me-1"></i>The resend did not go through. Wait about a minute and try again.</div>
      <?php endif; ?>
      <?php foreach ($errors as $err): ?>
        <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($err) ?></div>
      <?php endforeach; ?>

      <p class="text-gray small mb-3">
        Check your inbox (and spam folder) for an email from YEI with your <?= OTP_LENGTH ?>-digit code.
        It expires in <strong><?= OTP_EXPIRY_MINUTES ?> minutes</strong>.
      </p>

      <form method="post" action="<?= APP_URL ?>/auth/otp.php?uid=<?= $uid ?>" novalidate>
        <?= csrfField() ?>
        <div class="mb-3">
          <label class="form-label" for="otp"><?= OTP_LENGTH ?>-Digit Code</label>
          <input class="form-control form-control-lg text-center fw-700"
                 type="text" id="otp" name="otp"
                 inputmode="numeric" autocomplete="one-time-code"
                 maxlength="<?= OTP_LENGTH ?>" pattern="\d{<?= OTP_LENGTH ?>}"
                 placeholder="• • • • • •" required
                 style="font-size:1.6rem;letter-spacing:.4rem;">
        </div>
        <button class="btn btn-navy btn-lg w-100" type="submit">
          <i class="fa fa-shield-halved me-2"></i>Verify Code
        </button>
      </form>

      <hr class="divider">
      <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
        <form method="post" action="<?= APP_URL ?>/auth/otp.php?uid=<?= $uid ?>">
          <?= csrfField() ?>
          <input type="hidden" name="resend" value="1">
          <button class="btn btn-link btn-sm p-0 text-digital" type="submit">
            <i class="fa fa-rotate-right me-1"></i>Resend code
          </button>
        </form>
        <a class="small text-gray" href="<?= APP_URL ?>/auth/login.php">Back to login</a>
      </div>
    </div>
  </div>
</section>
<?php include __DIR__ . '/../includes/footer.php'; ?>
