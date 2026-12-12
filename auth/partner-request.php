<?php
/**
 * auth/partner-request.php - Public partnership request form.
 *
 * A dedicated flow, separate from youth/facilitator/mentor registration.
 * The organization submits its details here; the request is saved with
 * status PENDING ADMIN APPROVAL (is_active = 0 so it NEVER appears in the
 * public Partners section yet) and a notification is emailed to the YMDEP
 * administrator. Only after an administrator approves the request does the
 * organization appear on the home page Partners section.
 */
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mailer.php';
startSecureSession();

$done   = isset($_GET['done']) && $_GET['done'] === '1';
$errors = [];
$old = [
    'name'        => '',
    'address'     => '',
    'description' => '',
    'message'     => '',
    'website'     => '',
];

// Defensive column check: the extended partner columns come from
// database/refinement_migration.sql / partner_request_flow_migration.sql.
// If they have not been applied yet we still save the core request safely.
$hasExtendedColumns = false;
try {
    $stmt = db()->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partners' AND COLUMN_NAME = 'request_status'"
    );
    $stmt->execute();
    $hasExtendedColumns = ((int)$stmt->fetchColumn()) === 1;
} catch (Throwable $e) { $hasExtendedColumns = false; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $old['name']        = sanitize($_POST['name'] ?? '');
    $old['address']     = sanitize($_POST['address'] ?? '');
    $old['description'] = sanitize($_POST['description'] ?? '');
    $old['message']     = sanitize($_POST['message'] ?? '');
    $old['website']     = trim($_POST['website'] ?? '');

    // ── Required fields ──
    if (mb_strlen($old['name']) < 2) {
        $errors[] = 'Organization name is required.';
    }
    if (mb_strlen($old['address']) < 5) {
        $errors[] = 'Organization address is required.';
    }
    if (mb_strlen($old['description']) < 10) {
        $errors[] = 'Please describe what the organization does (at least 10 characters).';
    }

    // ── Optional website URL — validated securely, http/https only ──
    if ($old['website'] !== '') {
        $safeSite = safeExternalUrl($old['website']);
        $valid    = filter_var($old['website'], FILTER_VALIDATE_URL) !== false && $safeSite !== '';
        if (!$valid) {
            $errors[] = 'The website URL is optional, but if provided it must be a valid link beginning with http:// or https://.';
        } else {
            $old['website'] = $safeSite;
        }
    }

    // ── Organization logo upload (required) — validated by uploadFile() ──
    $logoPath = null;
    if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
        $logoPath = uploadFile($_FILES['logo'], 'partners');
        if (!$logoPath) {
            $errors[] = 'The logo upload failed. Please use a JPG, PNG or WEBP image under ' . MAX_UPLOAD_MB . ' MB.';
        }
    } else {
        $errors[] = 'Please upload your organization logo.';
    }

    if (!$errors) {
        try {
            if ($hasExtendedColumns) {
                $stmt = db()->prepare(
                    "INSERT INTO partners (name, address, description, request_message, website, logo, partnership_type, is_active, request_status, submitted_at)
                     VALUES (?,?,?,?,?,?,?,0,'pending',NOW())"
                );
                $stmt->execute([$old['name'], $old['address'], $old['description'], $old['message'] ?: null, $old['website'] ?: null, $logoPath, null]);
            } else {
                // Minimal fallback (keeps the site working if migrations are not yet run).
                $stmt = db()->prepare('INSERT INTO partners (name, logo, website, is_active) VALUES (?,?,?,0)');
                $stmt->execute([$old['name'], $logoPath, $old['website'] ?: null]);
            }

            $partnerId = (int)db()->lastInsertId();
            logActivity('partnership_request', 'Partnership request submitted: ' . $old['name'], $partnerId);

            // Notify the YMDEP administrator's official email with the full submission.
            sendPartnershipRequestEmail([
                'name'        => $old['name'],
                'address'     => $old['address'],
                'description' => $old['description'],
                'message'     => $old['message'],
                'website'     => $old['website'],
                'logo'        => $logoPath,
                'submitted_at'=> date('Y-m-d H:i:s'),
            ], 'pending');

            redirect(APP_URL . '/auth/partner-request.php?done=1');
        } catch (Throwable $e) {
            error_log('Partnership request error: ' . $e->getMessage());
            $errors[] = 'We could not save your partnership request. Please try again.';
        }
    }
}

$pageTitle = 'Partnership Request';
$pageDescription = 'Request a partnership with YEI. Tell us about your organization and how you would like to work with us.';
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="auth-page">
  <div class="auth-wrap wide">
    <div class="auth-logo">
      <?php $_authLogo = function_exists('getYeiLogoUrl') ? getYeiLogoUrl() : APP_URL . '/uploads/logo/yei-logo.jpg'; ?>
      <img src="<?= e($_authLogo) ?>" alt="YEI Logo" style="height:68px;width:auto;max-width:120px;object-fit:contain;border-radius:12px;margin-bottom:.75rem;background:#fff;padding:4px;box-shadow:0 4px 12px rgba(0,0,0,.08);">
      <h2>Partner With YEI</h2>
      <p class="text-gray">Share your organization details and our team will review your partnership request. Your organization will appear in the public Partners section only after approval.</p>
    </div>

    <?php if ($done): ?>
      <div class="form-card text-center">
        <div style="font-size:3.2rem;color:#2E8B57;"><i class="fa fa-circle-check"></i></div>
        <h3 class="mt-3 fw-700 text-navy">Request Received</h3>
        <p class="text-gray">Thank you! Your partnership request has been submitted and is now <strong>pending administrator approval</strong>. We have emailed the YEI team and will review your organization shortly. You do not need to do anything else.</p>
        <a href="<?= APP_URL ?>/" class="btn btn-navy mt-2">Back to Home</a>
      </div>
    <?php else: ?>
      <div class="form-card">
        <?php foreach ($errors as $err): ?>
          <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($err) ?></div>
        <?php endforeach; ?>

        <form method="post" action="<?= $_SERVER['PHP_SELF'] ?>" enctype="multipart/form-data" novalidate>
          <?= csrfField() ?>

          <div class="mb-3">
            <label class="form-label" for="name">Organization Name *</label>
            <input class="form-control" type="text" id="name" name="name" value="<?= e($old['name']) ?>" required maxlength="150" placeholder="e.g. Kigali Innovation Hub">
          </div>

          <div class="mb-3">
            <label class="form-label" for="address">Organization Address *</label>
            <input class="form-control" type="text" id="address" name="address" value="<?= e($old['address']) ?>" required maxlength="255" placeholder="Physical address / district / city, Rwanda">
          </div>

          <div class="mb-3">
            <label class="form-label" for="description">What Your Organization Does *</label>
            <textarea class="form-control" id="description" name="description" rows="4" required maxlength="2000" placeholder="Describe your organization's mission, activities and the community you serve."><?= e($old['description']) ?></textarea>
          </div>

          <div class="mb-3">
            <label class="form-label" for="message">Message to YEI <span class="text-gray small">(optional)</span></label>
            <textarea class="form-control" id="message" name="message" rows="3" maxlength="2000" placeholder="Any message you would like YEI to know about this partnership."><?= e($old['message']) ?></textarea>
          </div>

          <div class="mb-3">
            <label class="form-label" for="website">Organization Website URL <span class="text-gray small">(optional)</span></label>
            <input class="form-control" type="url" id="website" name="website" value="<?= e($old['website']) ?>" maxlength="255" placeholder="https://www.example.org">
            <small class="text-gray">Optional — some organizations do not have a website yet.</small>
          </div>

          <div class="mb-4">
            <label class="form-label" for="logo">Organization Logo *</label>
            <input class="form-control" type="file" id="logo" name="logo" accept="image/jpeg,image/png,image/webp" required>
            <small class="text-gray">JPG, PNG or WEBP — maximum <?= MAX_UPLOAD_MB ?> MB.</small>
          </div>

          <button class="btn btn-navy btn-lg w-100" type="submit"><i class="fa fa-handshake me-2"></i>Submit Partnership Request</button>
          <div class="text-center mt-3">
            <span class="text-gray">Want to join as an individual instead? <a href="<?= APP_URL ?>/auth/register.php">Register here</a>.</span>
          </div>
        </form>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>
