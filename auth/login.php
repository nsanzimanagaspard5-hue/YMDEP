<?php
/**
 * auth/login.php - Login
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();

// ── SAFE RETURN URL ───────────────────────────────────────────────────────
// A session invitation link sends anonymous visitors here with ?next=… so they
// come back to the SAME invitation after signing in. Only a local application
// path is accepted: no scheme, no host, no protocol-relative URL, no CR/LF.
$next    = '';
$nextRaw = (string)($_POST['next'] ?? $_GET['next'] ?? $_GET['redirect'] ?? '');
if ($nextRaw !== ''
    && $nextRaw[0] === '/'
    && !str_starts_with($nextRaw, '//')
    && !str_contains($nextRaw, '\\')
    && !preg_match('/[\r\n]/', $nextRaw)
    && strlen($nextRaw) <= 2048
    && !str_starts_with($nextRaw, '/auth/login.php')) {
    $next = $nextRaw;
}
$afterLoginUrl = $next !== '' ? APP_URL . $next : '';

if (isLoggedIn()) {
    // Already logged in → return to the invitation when one was supplied,
    // otherwise send the user to THEIR dashboard, not a generic page.
    if ($afterLoginUrl !== '') redirect($afterLoginUrl);
    $existing = currentUser();
    redirect(roleHomeUrl($existing['role_slug'] ?? null));
}

$errors = [];
$oldEmail = '';

// Rate limiting: max 5 attempts per 15 minutes per IP
$rateKey = 'login_rate_' . md5($_SERVER['REMOTE_ADDR'] ?? '');
$attempts = (int)($_SESSION[$rateKey]['count'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $oldEmail = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';
    $remember = isset($_POST['remember']);

    // A database outage must never surface as a raw HTTP 500 on the login
    // form: every db() call below can throw, so the whole attempt is guarded
    // and reported honestly instead of crashing the page.
    try {
    if ($attempts >= 5) {
        $errors[] = 'Too many failed attempts. Please wait 15 minutes and try again.';
    } elseif ($oldEmail && $password) {
        $stmt = db()->prepare("SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ON u.role_id = r.id WHERE u.email = ?");
        $stmt->execute([$oldEmail]);
        $user = $stmt->fetch();

        if ($user && verifyPassword($password, $user['password_hash'])) {
            $_SESSION['login_rate_' . md5($_SERVER['REMOTE_ADDR'])] = ['count' => 0, 'time' => time()];

            /* ══════════════════════════════════════════════════════════════
               PHASE 1 — AUTOMATIC VERIFICATION (YMDEP policy change)
               Email delivery is unreliable, so email verification and the
               emailed OTP code are NO LONGER a prerequisite for logging in.
               When an account with a correct password still carries the old
               "unverified" flags, they are satisfied automatically here —
               BEFORE any other check — so legacy participants can sign in.
               This only ever touches verification columns. It never changes
               password hashes, consents, is_active or approval_status, so
               deactivated/rejected accounts stay blocked and staff approval
               is never bypassed (the checks below still run).
               ══════════════════════════════════════════════════════════════ */
            if (empty($user['email_verified']) || (empty($user['otp_verified_at']) && array_key_exists('otp_verified_at', $user))) {
                try {
                    db()->prepare(
                        'UPDATE users SET email_verified = 1,
                                otp_verified_at = COALESCE(otp_verified_at, NOW()),
                                email_verify_token = NULL, email_verify_expires = NULL,
                                email_otp = NULL, email_otp_expires = NULL
                         WHERE id = ?'
                    )->execute([(int)$user['id']]);
                    logActivity('auto_verified', 'Legacy email verification satisfied automatically at login', (int)$user['id']);
                } catch (Throwable $e) {
                    error_log('auto verify at login failed: ' . $e->getMessage());
                }
            }

            if (!$user['terms_accepted_at'] || !$user['media_consent']) {
                // Consent remains mandatory — the user is sent to the consent step.
                $errors[] = 'Please complete the final activation step (accept the two consents) before logging in. <a href="' . APP_URL . '/auth/consent.php?uid=' . (int)$user['id'] . '">Finish now</a>';
            } elseif (!$user['is_active']) {
                $errors[] = 'This account has been deactivated. Please contact YEI support.';
            } elseif (($user['approval_status'] ?? 'approved') === 'pending'
                      && in_array($user['role_slug'], ['facilitator','mentor','partner'], true)) {
                // CRITICAL: Facilitator / Mentor / Partner accounts cannot log in
                // before an administrator approves them. Enforced server-side —
                // hiding dashboard buttons alone is never enough.
                $errors[] = 'Your account is pending YEI administrator approval. You will be able to log in after your request has been approved.';
            } elseif (($user['approval_status'] ?? 'approved') === 'rejected'
                      && in_array($user['role_slug'], ['facilitator','mentor','partner'], true)) {
                $errors[] = 'Your YEI application was not approved. Please contact ' . CONTACT_EMAIL . ' if you believe this is a mistake.';
            } else {
                // Re-assign session id to prevent fixation
                session_regenerate_id(true);
                session_unset();
                $_SESSION['user_id'] = (int)$user['id'];
                $_SESSION['logged_in_at'] = time();

                if ($remember) {
                    try {
                        $token = generateToken();
                        $selector = bin2hex(random_bytes(8));
                        setcookie('ymdep_remember_' . (int)$user['id'], $selector . ':' . $token, time() + 60*60*24*30, '/', '', false, true);
                        db()->prepare('INSERT INTO remember_tokens (user_id, selector, token_hash, expires_at) VALUES (?,?,?,?)')
                            ->execute([(int)$user['id'], $selector, hash('sha256', $token), date('Y-m-d H:i:s', time() + 60*60*24*30)]);
                    } catch (Throwable $e) {
                        error_log('login remember_tokens: ' . $e->getMessage());
                    }
                }

                try {
                    db()->prepare('UPDATE users SET last_login = NOW() WHERE id = ?')->execute([(int)$user['id']]);
                } catch (Throwable $e) {
                    error_log('login last_login: ' . $e->getMessage());
                }
                logActivity('login', 'User logged in', (int)$user['id']);
                // ROLE ROUTING: admin → Admin Dashboard, approved facilitator →
                // Facilitator Dashboard, approved mentor → Mentor Dashboard,
                // approved partner → Partner Dashboard, participant → Participant
                // Dashboard. Approval + verification were enforced above, so an
                // unapproved account can never reach this line.
                redirect($afterLoginUrl !== '' ? $afterLoginUrl : roleHomeUrl($user['role_slug'] ?? null));
            }
        } else {
            $attempts++;
            $_SESSION[$rateKey] = ['count' => $attempts, 'time' => time()];
            $errors[] = 'Invalid email or password.';
        }
    } else {
        $errors[] = 'Please enter your email and password.';
    }
    } catch (Throwable $e) {
        error_log('login.php: ' . $e->getMessage());
        $errors[] = 'We could not reach the YEI services just now. Please try again in a moment.';
    }
}

$pageTitle = 'Login';
$pageDescription = 'Log in to your YEI account.';
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="auth-page">
  <div class="auth-wrap">
    <div class="auth-logo">
      <?php $_authLogo = function_exists('getYeiLogoUrl') ? getYeiLogoUrl() : APP_URL . '/uploads/logo/yei-logo.jpg'; ?>
      <img src="<?= e($_authLogo) ?>" alt="YEI Logo" style="height:68px;width:auto;max-width:120px;object-fit:contain;border-radius:12px;margin-bottom:.75rem;background:#fff;padding:4px;box-shadow:0 4px 12px rgba(0,0,0,.08);">
      <h2>Welcome Back</h2>
      <p class="text-gray">Log in to continue your YEI journey.</p>
    </div>
    <div class="form-card">
      <?= function_exists('flashHtml') ? flashHtml() : '' ?>
      <?php foreach ($errors as $err): ?>
        <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= $err ?></div>
      <?php endforeach; ?>
      <form method="post" action="<?= $_SERVER['PHP_SELF'] ?>" novalidate>
        <?= csrfField() ?>
        <?php if ($next !== ''): ?>
          <input type="hidden" name="next" value="<?= e($next) ?>">
        <?php endif; ?>
        <div class="mb-3">
          <label class="form-label" for="email">Email</label>
          <input class="form-control" type="email" id="email" name="email" value="<?= e($oldEmail) ?>" required maxlength="191" autocomplete="email">
        </div>
        <div class="mb-3">
          <label class="form-label" for="password">Password</label>
          <div class="input-group">
            <input class="form-control" type="password" id="password" name="password" required autocomplete="current-password">
            <button class="btn btn-outline-secondary" type="button" data-toggle-password="password"
                    title="Show password" aria-label="Show password" aria-pressed="false"><i class="fa-regular fa-eye"></i></button>
          </div>
        </div>
        <div class="d-flex justify-content-between align-items-center mb-3">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="remember" id="remember" value="1">
            <label class="form-check-label small" for="remember">Remember me</label>
          </div>
          <a class="small" href="<?= APP_URL ?>/auth/forgot-password.php">Forgot password?</a>
        </div>
        <button class="btn btn-navy btn-lg w-100" type="submit"><i class="fa fa-right-to-bracket me-2"></i>Login</button>
      </form>
      <hr class="divider">
      <div class="text-center">
        <span class="text-gray">Don't have an account? <a href="<?= APP_URL ?>/auth/register.php">Create one free</a></span>
      </div>
    </div>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>