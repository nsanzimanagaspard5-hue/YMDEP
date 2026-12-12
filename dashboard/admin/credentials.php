<?php
/**
 * dashboard/admin/credentials.php - Change admin login credentials
 * Lets the admin update their own login email and/or password. The change is
 * saved directly into the `users` table (password is hashed) so the new
 * credentials work immediately on login — also on InfinityFree.
 * Admin accounts are never created through the public registration flow.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Change Admin Credentials';

if (!isAdmin()) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$errors  = [];
$success = '';
$oldEmail = $u['email'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $current  = $_POST['current_password'] ?? '';
    $newEmail = strtolower(trim(sanitize($_POST['new_email'] ?? '')));
    $newPass  = $_POST['new_password'] ?? '';
    $confirm  = $_POST['confirm_password'] ?? '';

    if (mb_strlen($current) < 1) {
        $errors[] = 'Please enter your current admin password to confirm the change.';
    } elseif (!verifyPassword($current, $u['password_hash'])) {
        $errors[] = 'Current password is incorrect.';
    }

    // Optional email change
    $emailChanged = false;
    if ($newEmail !== '' && $newEmail !== $oldEmail) {
        if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please enter a valid email address.';
        } else {
            $chk = db()->prepare('SELECT id FROM users WHERE email = ? AND id <> ?');
            $chk->execute([$newEmail, (int)$u['id']]);
            if ($chk->fetch()) {
                $errors[] = 'That email is already in use by another account.';
            } else {
                $emailChanged = true;
            }
        }
    }

    // Optional password change
    $passChanged = false;
    if ($newPass !== '' || $confirm !== '') {
        if (mb_strlen($newPass) < 8) {
            $errors[] = 'New password must be at least 8 characters.';
        } elseif ($newPass !== $confirm) {
            $errors[] = 'New passwords do not match.';
        } else {
            $passChanged = true;
        }
    }

    if (!$errors) {
        try {
            if ($emailChanged) {
                db()->prepare('UPDATE users SET email = ? WHERE id = ?')->execute([$newEmail, (int)$u['id']]);
            }
            if ($passChanged) {
                db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([hashPassword($newPass), (int)$u['id']]);
            }
            if ($emailChanged || $passChanged) {
                createNotification((int)$u['id'], 'security', 'Admin Credentials Updated', 'Your admin login credentials were changed successfully.');
                logActivity('admin_credentials_change', 'Admin credentials changed', (int)$u['id']);
                flash('success', 'Admin credentials updated successfully. Use your new credentials next time you log in.');
                redirect(APP_URL . '/dashboard/admin/');
            }
            $errors[] = 'Nothing to change — enter a new email or a new password.';
        } catch (Throwable $e) {
            error_log('Admin credentials update error: ' . $e->getMessage());
            $errors[] = 'Could not update credentials. Please try again.';
        }
    }
}
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>
<div class="row justify-content-center">
  <div class="col-lg-8">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-key me-2"></i>Admin Login Credentials</h6>
      </div>
      <div class="card-body pt-0">
        <div class="alert alert-info py-2 small">
          <i class="fa fa-circle-info me-1"></i>
          You are signed in as <strong><?= e($u['first_name'] . ' ' . $u['last_name']) ?></strong> (<?= e(strtoupper($u['role_slug'])) ?>).
          Current login email: <strong><?= e($oldEmail) ?></strong>. Update the email or password below —
          the change is saved to the database immediately, so your new credentials work on your next login.
          Admin accounts are never created through user registration.
        </div>

        <?php if ($success): ?>
          <div class="alert alert-success"><i class="fa fa-circle-check me-1"></i><?= e($success) ?></div>
        <?php endif; ?>
        <?php foreach ($errors as $err): ?>
          <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($err) ?></div>
        <?php endforeach; ?>

        <form method="post" novalidate>
          <?= csrfField() ?>
          <div class="mb-3">
            <label class="form-label">Current Password *</label>
            <input class="form-control" type="password" name="current_password" required autocomplete="current-password"
                   placeholder="Enter your current admin password">
          </div>
          <hr>
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label">New Login Email <span class="text-muted small">(optional)</span></label>
              <input class="form-control" type="email" name="new_email" maxlength="191" autocomplete="email"
                     placeholder="<?= e($oldEmail) ?>">
            </div>
            <div class="col-md-6">
              <label class="form-label">New Password <span class="text-muted small">(optional)</span></label>
              <input class="form-control" type="password" name="new_password" minlength="8" autocomplete="new-password"
                     placeholder="Min. 8 characters">
            </div>
            <div class="col-12">
              <label class="form-label">Confirm New Password</label>
              <input class="form-control" type="password" name="confirm_password" minlength="8" autocomplete="new-password"
                     placeholder="Repeat the new password">
            </div>
          </div>
          <div class="d-flex gap-2 mt-4">
            <button class="btn btn-navy" type="submit"><i class="fa fa-floppy-disk me-1"></i>Save Credentials</button>
            <a href="<?= APP_URL ?>/dashboard/admin/" class="btn btn-outline-secondary">Back to Admin Panel</a>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>