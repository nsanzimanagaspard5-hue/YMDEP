<?php
/**
 * auth/resend-verification.php - Resend email verification link
 */
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/../includes/email_queue.php';
startSecureSession();

$email = strtolower(trim($_GET['email'] ?? ''));
$sent = false;
$failed = false;
$alreadyVerified = false;
$errors = [];
$kickUid = 0;
$waitSeconds = 0;   // seconds this address must still wait (0 = send now)

if ($email) {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    } else {
        $stmt = db()->prepare('SELECT id, first_name, last_name, email, email_verified FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && !$user['email_verified']) {
            $userId = (int)$user['id'];

            // Per-ACCOUNT cooldown (stored in the database, not the session), so
            // the server remembers who already asked even after cookies are
            // cleared or a different device/browser is used. Someone who has
            // never requested gets the link on their very first click.
            $waitSeconds = ymdepVerifyResendWaitSeconds($userId);

            // Second layer: an hourly ceiling per account. The cooldown stops
            // rapid clicking; this stops a script that spaces its requests out
            // over an hour, which is what ultimately gets the YMDEP sender
            // throttled or blocked by Gmail.
            $hourlyWait = ymdepVerifyResendHourlyWaitSeconds($userId);
            if ($hourlyWait > $waitSeconds) $waitSeconds = $hourlyWait;

            if ($waitSeconds > 0) {
                $errors[] = 'A verification email was already sent to this address. '
                          . 'You can request another one in ' . $waitSeconds . ' second'
                          . ($waitSeconds === 1 ? '' : 's') . '.';
            } else {
                $token = generateToken();
                // Expiry is computed by MySQL so it matches the "… > NOW()" check
                // in verify.php (PHP runs UTC+2, InfinityFree's MySQL runs UTC).
                db()->prepare('UPDATE users SET email_verify_token = ?, email_verify_expires = ' . dbNowPlusExpression() . ' WHERE id = ?')
                    ->execute([$token, TOKEN_EXPIRY_HOURS * 3600, $userId]);

                // Record the send time BEFORE mailing, so a slow/failed SMTP
                // attempt still cannot be used to hammer the mailbox.
                ymdepMarkVerifyEmailSent($userId);

                // Issue a brand-new link, then attempt real delivery inline. The
                // queue is kept as a retry safety net for the background worker.
                $ok = sendVerificationEmail($user['email'], $user['first_name'] . ' ' . $user['last_name'], $token, $userId);
                $kickUid = $userId;
                ymdepEmailQueueAfterResponse($kickUid, 2);

                logActivity('resend_verification', ($ok ? 'Verification email resent to ' : 'Verification email FAILED for ') . $email, $kickUid);

                if ($ok) {
                    $sent = true;
                    $waitSeconds = ymdepVerifyResendWaitSeconds($userId);
                } else {
                    $failed = true;
                    // The send did not reach the participant, so the short
                    // cooldown is released. Without this the visitor is told to
                    // wait for an email that is not coming, and — because the
                    // hourly ceiling used to count FAILED attempts — could even
                    // be locked out entirely. The hourly ceiling still protects
                    // the mailbox from a real attacker, because it only counts
                    // messages the mail server actually accepted.
                    ymdepClearVerifyEmailSent($userId);
                    $waitSeconds = 0;
                    $errors[] = 'We could not send the email just now. Nothing was delivered, '
                              . 'so you can try again immediately using the button below. '
                              . 'If it keeps failing, please contact YEI Support at ' . CONTACT_EMAIL . '.';
                }
            }
        } elseif ($user && $user['email_verified']) {
            // Already verified — guide them to the correct next step instead of
            // showing a confusing "no unverified account" error.
            $alreadyVerified = true;
            $_SESSION['pending_verify_uid'] = (int)$user['id'];
        } else {
            $errors[] = 'No unverified account found for that email.';
        }
    }
}

$pageTitle = 'Resend Verification';
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="auth-page">
  <div class="auth-wrap">
    <div class="auth-logo"><h2>Resend Verification Email</h2></div>
    <div class="form-card">
      <?php foreach ($errors as $err): ?>
        <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
      <?php endforeach; ?>
      <?php if ($alreadyVerified): ?>
        <div class="alert alert-success"><i class="fa fa-check-circle me-1"></i>This email address is already verified.</div>
        <p class="text-gray">Continue with the next step to finish activating your account.</p>
        <a href="<?= APP_URL ?>/auth/otp.php?uid=<?= (int)($_SESSION['pending_verify_uid'] ?? 0) ?>" class="btn btn-navy w-100">Enter Verification Code</a>
        <a href="<?= APP_URL ?>/auth/login.php" class="btn btn-link w-100 mt-1">Go to Login</a>
      <?php elseif ($sent): ?>
        <div class="alert alert-success"><i class="fa fa-paper-plane me-1"></i>Confirmation email sent to <strong><?= e($email) ?></strong>. Please check your inbox (and spam folder), then click the link to continue.</div>
        <?php if ($waitSeconds > 0): ?>
          <div class="alert alert-info small">Did not arrive yet? You can request another email in <strong><?= (int)$waitSeconds ?></strong> second(s).</div>
        <?php endif; ?>
        <a href="<?= APP_URL ?>/auth/login.php" class="btn btn-navy w-100">Back to Login</a>
        <?php
        // 1x1 beacon → background retry of this user's queued email.
        echo ymdepEmailKickTag($kickUid, 2);
        ?>
      <?php else: ?>
        <?php if ($failed): ?>
          <div class="alert alert-warning"><i class="fa fa-triangle-exclamation me-1"></i>The last attempt did not go through and no email was sent. You can safely try again below — nothing will be lost.</div>
        <?php endif; ?>
        <p class="text-gray">Enter the email you used to register and we will send you a new confirmation link.</p>
        <?php if ($waitSeconds > 0): ?>
          <div class="alert alert-info small">
            <i class="fa fa-envelope me-1"></i>A confirmation email <strong>was</strong> sent to this address.
            If it has not arrived after a few minutes, you can request another one below.
          </div>
        <?php endif; ?>
        <form method="get" action="<?= e($_SERVER['PHP_SELF']) ?>">
          <div class="mb-3">
            <label class="form-label" for="email">Email Address</label>
            <input class="form-control" type="email" id="email" name="email" value="<?= e($email) ?>" required maxlength="191" autocomplete="email">
          </div>
          <button class="btn btn-navy btn-lg w-100" type="submit" id="sendBtn">Send Link</button>
        </form>
        <script>
        // Guard against an accidental double-click producing two identical
        // requests. A short anti-double-submit lock is safe on its own: the real
        // anti-abuse protection is the server-side hourly ceiling in
        // ymdepVerifyResendHourlyWaitSeconds(), which only ever counts emails the
        // mail server actually accepted — so a genuine delivery failure can no
        // longer lock a participant out of finishing their registration.
        (function () {
          var btn = document.getElementById('sendBtn');
          if (!btn) return;
          btn.addEventListener('click', function () {
            btn.disabled = true;
            btn.style.opacity = '.6';
            btn.textContent = 'Sending…';
            // Re-enable if the browser restores this page from cache.
            window.setTimeout(function () {
              btn.disabled = false;
              btn.style.opacity = '1';
              btn.textContent = 'Send Link';
            }, 15000);
          });
        })();
        </script>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>