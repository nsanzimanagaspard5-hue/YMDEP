<?php
/**
 * auth/consent.php - Accept consents to finish account activation.
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();

// Accept uid from session OR URL (otp.php passes it in the redirect)
$uid = (int)($_SESSION['pending_consent_uid'] ?? ($_GET['uid'] ?? 0));
$user = null;
if ($uid > 0) {
    // Try with otp_verified_at (exists after migration); fall back if column missing
    try {
        $stmt = db()->prepare('SELECT u.*, r.slug AS role_slug FROM users u JOIN roles r ON u.role_id = r.id WHERE u.id = ?');
        $stmt->execute([$uid]);
        $user = $stmt->fetch();
    } catch (Throwable $e) { $user = null; }
}

// Sync session
if ($uid > 0) $_SESSION['pending_consent_uid'] = $uid;

// Guard: the user row must exist.
if (!$user) {
    unset($_SESSION['pending_consent_uid'], $_SESSION['pending_verify_uid']);
    $pageTitle = 'Step Unavailable';
    include __DIR__ . '/../includes/header.php';
    ?>
    <section class="auth-page"><div class="auth-wrap"><div class="form-card text-center">
      <div style="font-size:3.2rem;color:#e74c3c;"><i class="fa fa-circle-exclamation"></i></div>
      <h2 class="mt-3">Consent Step Unavailable</h2>
      <p class="text-gray">We could not find this registration step. Please log in to continue.</p>
      <a href="<?= APP_URL ?>/auth/login.php" class="btn btn-navy mt-2">Go to Login</a>
    </div></div></section>
    <?php
    include __DIR__ . '/../includes/footer.php';
    exit;
}

/* ════════════════════════════════════════════════════════════════════
   PHASE 1 — AUTOMATIC VERIFICATION.
   The consent step used to be reachable only after an email confirmation
   link AND a 6-digit emailed code. Email delivery is unreliable, so both
   are no longer required: any legacy "unverified" flags on this account
   are satisfied automatically here. Only verification columns are
   touched — consents, is_active and approval_status are never changed,
   so staff approval still happens exclusively in the admin dashboard.
   ════════════════════════════════════════════════════════════════════ */
if (empty($user['email_verified']) || empty($user['otp_verified_at'])) {
    try {
        db()->prepare(
            'UPDATE users SET email_verified = 1,
                    otp_verified_at = COALESCE(otp_verified_at, NOW()),
                    email_verify_token = NULL, email_verify_expires = NULL,
                    email_otp = NULL, email_otp_expires = NULL
             WHERE id = ?'
        )->execute([$uid]);
        logActivity('auto_verified', 'Legacy email verification satisfied automatically at consent step', $uid);
    } catch (Throwable $e) {
        error_log('auto verify at consent failed: ' . $e->getMessage());
    }
}

// Already completed consent
if ($user['terms_accepted_at'] && $user['media_consent']) {
    unset($_SESSION['pending_consent_uid'], $_SESSION['pending_verify_uid']);
    $approvalStatus = $user['approval_status'] ?? 'approved';
    if ($approvalStatus === 'pending') {
        flash('success', 'Your ' . ucfirst($user['role_slug']) . ' application is pending admin approval. You will receive an email once approved.');
    } else {
        flash('success', 'Your YEI account is active. Welcome!');
    }
    redirect(APP_URL . '/auth/login.php');
}

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $dataOk  = isset($_POST['data_consent']);
    $mediaOk = isset($_POST['media_consent']);
    if (!$dataOk)  $errors[] = 'Please give your consent for Data Sharing and Processing to continue.';
    if (!$mediaOk) $errors[] = 'Please give your consent for Photography and Videography to continue.';

    if (!$errors) {
        // Build UPDATE dynamically in case media_consent_at column doesn't exist
        try {
            $cols = array_column(db()->query("SHOW COLUMNS FROM users")->fetchAll(), 'Field');
            $sql  = 'UPDATE users SET terms_accepted_at = NOW(), media_consent = 1, email_otp = NULL, email_otp_expires = NULL';
            if (in_array('media_consent_at', $cols)) $sql .= ', media_consent_at = NOW()';
            $sql .= ' WHERE id = ?';
            db()->prepare($sql)->execute([$uid]);
        } catch (Throwable $e) {
            db()->prepare('UPDATE users SET terms_accepted_at = NOW(), media_consent = 1, email_otp = NULL, email_otp_expires = NULL WHERE id = ?')->execute([$uid]);
        }

        logActivity('consent_accepted', 'Data & media consent accepted', $uid);
        unset($_SESSION['pending_consent_uid'], $_SESSION['pending_verify_uid']);

        $approvalStatus = $user['approval_status'] ?? 'approved';
        $roleLabel      = ucfirst(str_replace('_', ' ', $user['role_slug'] ?? 'user'));

        if ($approvalStatus === 'pending') {
            // Staff roles still require administrator approval — automatic
            // email verification NEVER bypasses it.
            flash('success', 'Registration complete! Your ' . $roleLabel . ' application is pending admin approval. You will be able to log in once an administrator approves it.');
            redirect(APP_URL . '/auth/login.php');
        }
        if ($approvalStatus === 'rejected') {
            flash('warning', 'Your ' . $roleLabel . ' registration was not approved. Please contact ' . CONTACT_EMAIL . ' if you believe this is a mistake.');
            redirect(APP_URL . '/auth/login.php');
        }

        /* PHASE 1 workflow: registration → automatic verification → required
           consent → PARTICIPANT DASHBOARD. The account is verified, consented,
           active and (if a staff role) approved at this point, so the session
           is started here exactly like login.php does. */
        session_regenerate_id(true);
        session_unset();
        $_SESSION['user_id']      = (int)$user['id'];
        $_SESSION['logged_in_at'] = time();
        $_SESSION['flash']        = ['type' => 'success', 'message' => 'Welcome to YEI! Your account is fully activated.'];
        try {
            db()->prepare('UPDATE users SET last_login = NOW() WHERE id = ?')->execute([(int)$user['id']]);
        } catch (Throwable $e) {}
        logActivity('login', 'Signed in automatically after completing the consent step', (int)$user['id']);
        redirect(roleHomeUrl($user['role_slug'] ?? null));
    }
}

$pageTitle = 'Complete Your Registration';
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="auth-page">
  <div class="auth-wrap wide">
    <div class="auth-logo">
      <?php $_authLogo = function_exists('getYeiLogoUrl') ? getYeiLogoUrl() : APP_URL . '/uploads/logo/yei-logo.jpg'; ?>
      <img src="<?= e($_authLogo) ?>" alt="YEI Logo" style="height:68px;width:auto;max-width:120px;object-fit:contain;border-radius:12px;margin-bottom:.75rem;background:#fff;padding:4px;box-shadow:0 4px 12px rgba(0,0,0,.08);">
      <h2>Almost Done, <?= e($user['first_name']) ?>!</h2>
      <p class="text-gray">Please read and accept the two consents below to activate your YEI account.</p>
    </div>
    <div class="form-card">
      <?php foreach ($errors as $err): ?>
        <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($err) ?></div>
      <?php endforeach; ?>

      <form method="post" action="<?= APP_URL ?>/auth/consent.php?uid=<?= (int)$uid ?>" novalidate>
        <?= csrfField() ?>

        <!-- Consent 1: Data Sharing and Processing -->
        <div class="card border-0 mb-4" style="background:#f8faff;border-radius:12px;">
          <div class="card-body p-4">
            <div class="fw-700 text-navy mb-2" style="font-size:1rem;">
              <i class="fa fa-database me-2"></i>Consent: Data Sharing and Processing
            </div>
            <p class="text-gray small mb-3">
              I consent to the collection, processing, and storage of the personal information I provide in this application
              for purposes related to YEI Cohort 1, including participant selection, communication, training coordination,
              monitoring, evaluation, and programme follow-up.
            </p>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" id="data_consent" name="data_consent" value="1"
                     <?= isset($_POST['data_consent']) ? 'checked' : '' ?> required>
              <label class="form-check-label small fw-600" for="data_consent">
                <i class="fa fa-square-check me-1 text-navy"></i>I consent
              </label>
            </div>
          </div>
        </div>

        <!-- Consent 2: Photography and Videography -->
        <div class="card border-0 mb-4" style="background:#f8faff;border-radius:12px;">
          <div class="card-body p-4">
            <div class="fw-700 text-navy mb-2" style="font-size:1rem;">
              <i class="fa fa-camera me-2"></i>Consent: Photography and Videography
            </div>
            <p class="text-gray small mb-3">
              I understand and consent to photographs, videos, and audio recordings being taken during YEI Cohort 1 activities.
              I give YEI permission to use my image, voice, or recordings for documentation, communication, education, reporting,
              and promotion of YEI activities through its official communication channels, including social media and websites.
            </p>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" id="media_consent" name="media_consent" value="1"
                     <?= isset($_POST['media_consent']) ? 'checked' : '' ?> required>
              <label class="form-check-label small fw-600" for="media_consent">
                <i class="fa fa-square-check me-1 text-navy"></i>I consent
              </label>
            </div>
          </div>
        </div>

        <button class="btn btn-navy btn-lg w-100" type="submit">
          <i class="fa fa-circle-check me-2"></i>Finish &amp; Activate My Account
        </button>

        <?php $approvalStatus = $user['approval_status'] ?? 'approved'; ?>
        <?php if ($approvalStatus === 'pending'): ?>
          <div class="alert alert-info small mt-3 mb-0">
            <i class="fa fa-clock me-1"></i>
            After completing this step, your <strong><?= e(ucfirst(str_replace('_', ' ', $user['role_slug'] ?? ''))) ?></strong>
            account will be reviewed by the YEI admin. You will receive an email once approved.
          </div>
        <?php endif; ?>

        <div class="text-center mt-3">
          <span class="text-gray small">After this you will be ready to <a href="<?= APP_URL ?>/auth/login.php">log in</a>.</span>
        </div>
      </form>
    </div>
  </div>
</section>
<?php include __DIR__ . '/../includes/footer.php'; ?>
