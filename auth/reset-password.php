<?php
/**
 * auth/reset-password.php - Set a new password using a valid token
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();

$errors = [];
$token = sanitize($_GET['token'] ?? ($_POST['token'] ?? ''));
$valid = false;
$userId = null;

if ($token !== '') {
    // Look the token up by exact equality, and require it to be inside its
    // expiry window. "Unknown token" and "expired token" are refused here and
    // are deliberately indistinguishable below, so the page cannot be used to
    // discover whether a given token ever existed.
    //
    // NOTE: the token is only LOOKED UP on a GET. It is not consumed here — the
    // form is rendered after this point and POSTs the token back, so claiming
    // it at this stage would invalidate the link before the user ever typed a
    // new password. It is claimed in the POST branch below instead, atomically,
    // at the moment the password actually changes.
    $stmt = db()->prepare('SELECT id FROM users WHERE reset_token = ? AND reset_token_expires > NOW()');
    $stmt->execute([$token]);
    $row = $stmt->fetch();
    if ($row) {
        $valid = true;
        $userId = (int)$row['id'];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['confirm_password'] ?? '';

    // Same policy as registration: 8–16 chars with upper, lower, number, special.
    foreach (passwordPolicyErrors($password) as $policyError) {
        $errors[] = $policyError;
    }
    if ($password !== $confirm) {
        $errors[] = 'Passwords do not match.';
    }
    if ($valid && !$errors) {
        // ── SINGLE-USE, ATOMIC TOKEN CONSUMPTION ──────────────────────────
        // The token is claimed with a conditional UPDATE in the SAME statement
        // that stores the new password. The WHERE clause still requires the
        // token to be present, so of two simultaneous submissions only the
        // first matches a row; the second matches nothing, changes nothing, and
        // is refused below. That is what makes one issued link capable of
        // producing at most ONE password change, no matter how many times it is
        // opened, reloaded, replayed, or opened in two browsers at once.
        $applied = db()->prepare(
            'UPDATE users
                SET password_hash = ?,
                    reset_token = NULL,
                    reset_token_expires = NULL,
                    email_verified = 1
              WHERE id = ? AND reset_token = ?'
        );
        $applied->execute([hashPassword($password), $userId, $token]);

        if ($applied->rowCount() !== 1) {
            // The link was already used, or expired between the check and here.
            $valid = false;
            $errors[] = 'This reset link has already been used or has expired. '
                      . 'Please request a new password reset link.';
        } else {
            // The reset link proved ownership of the mailbox, so the account is
            // ready to use: mark the code step complete when that column exists
            // and clear any login lockout counters for this user's email.
            try {
                db()->prepare('UPDATE users SET email_otp = NULL, email_otp_expires = NULL, otp_verified_at = NOW() WHERE id = ?')
                    ->execute([$userId]);
            } catch (Throwable $e) {
                try { db()->prepare('UPDATE users SET email_otp = NULL, email_otp_expires = NULL WHERE id = ?')->execute([$userId]); } catch (Throwable $e2) {}
            }

            db()->prepare('DELETE FROM remember_tokens WHERE user_id = ?')->execute([$userId]);
            logActivity('reset_password', 'Password reset completed', $userId);
            flash('success', 'Your password has been updated. You can now log in with your new password.');
            redirect(APP_URL . '/auth/login.php');
        }
    }
}

$pageTitle = 'Reset Password';
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="auth-page">
  <div class="auth-wrap">
    <div class="auth-logo">
      <?php $_authLogo = function_exists('getYeiLogoUrl') ? getYeiLogoUrl() : APP_URL . '/uploads/logo/yei-logo.jpg'; ?>
      <img src="<?= e($_authLogo) ?>" alt="YEI Logo" style="height:68px;width:auto;max-width:120px;object-fit:contain;border-radius:12px;margin-bottom:.75rem;background:#fff;padding:4px;box-shadow:0 4px 12px rgba(0,0,0,.08);">
      <h2>Set a New Password</h2>
    </div>
    <div class="form-card">
      <?php if (!$valid): ?>
        <div class="alert alert-danger"><i class="fa fa-circle-exclamation me-1"></i>This reset link is invalid or has expired. Please request a new one.</div>
        <a href="<?= APP_URL ?>/auth/forgot-password.php" class="btn btn-navy w-100">Request New Link</a>
      <?php else: ?>
        <?php foreach ($errors as $err): ?>
          <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($err) ?></div>
        <?php endforeach; ?>
        <form method="post" action="<?= $_SERVER['PHP_SELF'] ?>?token=<?= e($token) ?>">
          <?= csrfField() ?>
          <input type="hidden" name="token" value="<?= e($token) ?>">
          <div class="mb-3">
            <label class="form-label" for="new_password">New Password</label>
            <div class="input-group">
              <input class="form-control" type="password" id="new_password" name="password" required minlength="8" maxlength="16" autocomplete="new-password">
              <button class="btn btn-outline-secondary" type="button" data-toggle-password="new_password"
                      title="Show password" aria-label="Show password" aria-pressed="false"><i class="fa-regular fa-eye"></i></button>
              <button class="btn btn-outline-secondary" type="button" id="copyPasswordBtn" aria-label="Copy password" title="Copy password"><i class="fa-regular fa-copy"></i></button>
            </div>
            <div class="password-meter"><div></div></div>
            <div id="passwordHint" class="small text-gray mt-1" aria-live="polite"></div>
            <div class="form-text">8–16 characters with upper case, lower case, a number and a special character.</div>
            <button type="button" id="genPasswordBtn" class="btn btn-sm btn-outline-secondary mt-2"><i class="fa fa-shuffle me-1"></i>Generate Strong Password</button>
          </div>
          <div class="mb-3">
            <label class="form-label" for="confirm_password">Confirm Password</label>
            <div class="input-group">
              <input class="form-control" type="password" id="confirm_password" name="confirm_password" required minlength="8" maxlength="16" autocomplete="new-password">
              <button class="btn btn-outline-secondary" type="button" data-toggle-password="confirm_password"
                      title="Show password" aria-label="Show password" aria-pressed="false"><i class="fa-regular fa-eye"></i></button>
            </div>
          </div>
          <button class="btn btn-navy btn-lg w-100" type="submit"><i class="fa fa-lock me-2"></i>Update Password</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>