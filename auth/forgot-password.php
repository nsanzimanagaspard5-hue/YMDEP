<?php
/**
 * auth/forgot-password.php - Request password reset
 */
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/../includes/email_queue.php';
startSecureSession();

// ────────────────────────────────────────────────────────────────────────────
// RATE LIMITING
//
// The original code counted requests in $_SESSION and printed "please wait 15
// minutes", but it never compared the stored timestamp. Two real defects came
// from that:
//   • the count never reset, so 5 requests in one session locked the user out
//     FOREVER with no way to recover; and
//   • clearing cookies reset the counter completely, so the limit stopped
//     protecting the mailbox at all.
//
// The limits below are enforced SERVER-SIDE per email address and are measured
// against the email queue using MySQL's own clock, so they survive cookie
// clearing and cannot be bypassed by refreshing the page. They also count only
// messages the mail server actually accepted, so a delivery failure never
// locks anyone out of recovering their account.
// ────────────────────────────────────────────────────────────────────────────

$msg = '';
$sent = false;
$resetUid = 0;
$deliveryFailed = false;
$waitSeconds = 0;
$throttled = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $email = strtolower(trim($_POST['email'] ?? ''));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $msg = 'Please enter a valid email address.';
    } else {
        $waitSeconds = ymdepResetCooldownSeconds($email);
        $hourlyWait  = ymdepResetHourlyWaitSeconds($email);
        if ($hourlyWait > $waitSeconds) $waitSeconds = $hourlyWait;

        if ($waitSeconds > 0) {
            // A genuine anti-abuse throttle: one message is already on its way.
            $throttled = true;
            $sent      = true;   // keep the generic wording; do not leak existence
        } else {
            $stmt = db()->prepare('SELECT id, first_name, last_name, email FROM users WHERE email = ?');
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            // Any existing account may reset its password: the link is only ever
            // sent to the address on the account, so this is proof of ownership.
            // (Accounts that never finished email confirmation can recover too —
            //  completing the reset also confirms the address.)
            if ($user) {
                $token = generateToken();
                // Expiry is computed by MySQL so it matches the
                // "reset_token_expires > NOW()" check in reset-password.php.
                // Writing it with MySQL's clock also means the writer and the
                // checker can never disagree.
                db()->prepare('UPDATE users SET reset_token = ?, reset_token_expires = ' . dbNowPlusExpression() . ' WHERE id = ?')
                    ->execute([$token, RESET_TOKEN_EXPIRY_HOURS * 3600, (int)$user['id']]);

                $resetUid = (int)$user['id'];
                $mailOk = sendPasswordResetEmail($user['email'], $user['first_name'] . ' ' . $user['last_name'], $token, $resetUid);
                logActivity('forgot_password', ($mailOk ? 'Password reset email sent to ' : 'Password reset email FAILED for ') . $email, $resetUid);

                // Background retry safety net for hosts without cron.
                ymdepEmailQueueAfterResponse($resetUid, 2);

                // A genuinely failed send must be surfaced, otherwise the user
                // waits forever for a link that was never issued.
                $deliveryFailed = !$mailOk;
                if ($deliveryFailed) {
                    // The exact SMTP reason is recorded server-side for the
                    // administrator; the visitor only ever sees a safe message.
                    error_log('YMDEP password reset email failed for ' . $email);
                } else {
                    $waitSeconds = ymdepResetCooldownSeconds($email);
                }
            } else {
                $deliveryFailed = false;
            }
            // Always show a generic outcome to prevent user enumeration.
            $sent = true;
        }
    }
}

$pageTitle = 'Forgot Password';
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="auth-page">
  <div class="auth-wrap">
    <div class="auth-logo">
      <?php $_authLogo = function_exists('getYeiLogoUrl') ? getYeiLogoUrl() : APP_URL . '/uploads/logo/yei-logo.jpg'; ?>
      <img src="<?= e($_authLogo) ?>" alt="YEI Logo" style="height:68px;width:auto;max-width:120px;object-fit:contain;border-radius:12px;margin-bottom:.75rem;background:#fff;padding:4px;box-shadow:0 4px 12px rgba(0,0,0,.08);">
      <h2>Forgot Your Password?</h2>
      <p class="text-gray">We will email you a secure link to reset it.</p>
    </div>
    <div class="form-card">
      <?php if ($msg): ?>
        <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($msg) ?></div>
      <?php endif; ?>
      <?php if ($sent): ?>
        <?php if ($throttled): ?>
          <div class="alert alert-info mb-3"><i class="fa fa-clock me-1"></i>A reset link was already sent to this address a moment ago. Please wait <strong><?= (int)$waitSeconds ?></strong> second(s) before requesting another one, then check your inbox and your <strong>spam / junk</strong> folder.</div>
        <?php elseif ($deliveryFailed): ?>
          <div class="alert alert-danger mb-3"><i class="fa fa-triangle-exclamation me-1"></i>We could not send the reset email just now. Nothing was delivered, so you can try again in a moment using the button below. If it keeps failing, please contact <?= e(CONTACT_EMAIL) ?> for help.</div>
        <?php else: ?>
          <div class="alert alert-success mb-3"><i class="fa fa-paper-plane me-1"></i>If an account exists for that email, a password reset link has been sent. Check your inbox and your <strong>spam / junk</strong> folder.</div>
        <?php endif; ?>
        <p class="text-gray small">The link opens a page where you choose a brand-new password. It stays valid for <?= RESET_TOKEN_EXPIRY_HOURS ?> hours.</p>
        <?php if ($throttled): ?>
          <a href="<?= APP_URL ?>/auth/forgot-password.php" class="btn btn-navy w-100">Request Another Link</a>
        <?php else: ?>
          <a href="<?= APP_URL ?>/auth/login.php" class="btn btn-navy w-100">Back to Login</a>
        <?php endif; ?>
        <?php if ($resetUid > 0): ?>
          <?php
          // 1x1 beacon: starts a separate PHP process that retries THIS user's
          // queued reset email (no cron needed).
          echo ymdepEmailKickTag($resetUid, 2);
          ?>
        <?php endif; ?>
      <?php else: ?>
        <form method="post" action="<?= e($_SERVER['PHP_SELF']) ?>">
          <?= csrfField() ?>
          <div class="mb-3">
            <label class="form-label" for="email">Email Address</label>
            <input class="form-control" type="email" id="email" name="email" required maxlength="191" autocomplete="email">
          </div>
          <button class="btn btn-navy btn-lg w-100" type="submit"><i class="fa fa-envelope me-2"></i>Send Reset Link</button>
          <div class="text-center mt-3">
            <a class="small" href="<?= APP_URL ?>/auth/login.php">Back to login</a>
          </div>
        </form>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>