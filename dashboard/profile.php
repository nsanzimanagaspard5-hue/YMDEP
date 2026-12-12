<?php
/**
 * dashboard/profile.php - View & edit profile
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'My Profile';
$uid = (int)$u['id'];

$errors = [];
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['form_action'] ?? '';

    if ($action === 'profile') {
        $first = sanitize($_POST['first_name'] ?? '');
        $last  = sanitize($_POST['last_name'] ?? '');
        $phone = sanitize($_POST['phone'] ?? '');
        $province = sanitize($_POST['province'] ?? '');
        $school = sanitize($_POST['school_organization'] ?? '');
        $bio    = sanitize($_POST['bio'] ?? '');
        // Mentor-specific profile fields (only mentors may update them)
        $academic   = $u['role_slug'] === 'mentor' ? sanitize($_POST['academic_level'] ?? '') : ($u['academic_level'] ?? null);
        $experience = $u['role_slug'] === 'mentor' ? sanitize($_POST['experience'] ?? '') : ($u['experience'] ?? null);

        if (mb_strlen($first) < 2 || mb_strlen($last) < 2) {
            $errors[] = 'Please enter your full name.';
        } else {
            $stmt = db()->prepare('UPDATE users SET first_name = ?, last_name = ?, phone = ?, province = ?, school_organization = ?, bio = ?, academic_level = ?, experience = ? WHERE id = ?');
            $stmt->execute([$first, $last, $phone ?: null, $province ?: null, $school ?: null, $bio ?: null, $academic ?: null, $experience ?: null, $uid]);

            /* ── PROFILE PHOTO ──────────────────────────────────────────────
               Every YMDEP role uses this ONE code path — there is no separate
               photo system per role. It goes through saveProfilePhoto(), which:
                 • validates the extension allow-list;
                 • rejects dangerous dotted segments (x.php.jpg, .phtml, ...);
                 • sniffs the REAL MIME type with finfo;
                 • confirms the bytes decode as an image with getimagesize();
                 • enforces a size ceiling (app AND host limit);
                 • generates a server-side filename, ignoring the client's;
                 • writes the new file BEFORE touching the database;
                 • deletes the previous photo ONLY after the new one is saved,
                   so a failed upload can never destroy the existing picture.
               The response is merged into the errors list on failure. */
            if (!empty($_FILES['avatar']['name'])) {
                $photo = saveProfilePhoto($_FILES['avatar'], $uid, (string)($u['avatar'] ?? ''));
                if ($photo['ok']) {
                    $u['avatar'] = $photo['avatar'];
                    $success = ($success !== '' ? $success . ' ' : '') . 'Profile photo updated.';
                } else {
                    $errors[] = $photo['error'];
                }
            }

            logActivity('profile_update', 'Profile updated', $uid);
            // Update cached user information directly (currentUser() uses static cache)
            $u['first_name'] = $first; $u['last_name'] = $last; $u['phone'] = $phone;
            $u['province'] = $province; $u['school_organization'] = $school; $u['bio'] = $bio;
            $u['academic_level'] = $academic; $u['experience'] = $experience;
            $success = 'Profile updated successfully.';
        }
    } elseif ($action === 'password') {
        $current = $_POST['current_password'] ?? '';
        $new     = $_POST['new_password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        if (!verifyPassword($current, $u['password_hash'])) {
            $errors[] = 'Current password is incorrect.';
        } elseif (mb_strlen($new) < 8) {
            $errors[] = 'New password must be at least 8 characters.';
        } elseif ($new !== $confirm) {
            $errors[] = 'New passwords do not match.';
        } else {
            db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([hashPassword($new), $uid]);
            createNotification($uid, 'security', 'Password Changed', 'Your password was changed successfully.');
            logActivity('password_change', 'Password changed', $uid);
            $success = 'Password updated successfully.';
        }
    }
}

?>
<?php include __DIR__ . '/../includes/dash_header.php'; ?>

<div class="row g-4">
  <!-- Profile form -->
  <div class="col-lg-7">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white fw-600 text-navy border-0 pt-3"><i class="fa fa-user me-2"></i>Profile Information</div>
      <div class="card-body">
        <form method="post" enctype="multipart/form-data">
          <?= csrfField() ?>
          <input type="hidden" name="form_action" value="profile">
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label">First Name</label>
              <input class="form-control" name="first_name" value="<?= e($u['first_name']) ?>" required>
            </div>
            <div class="col-md-6">
              <label class="form-label">Last Name</label>
              <input class="form-control" name="last_name" value="<?= e($u['last_name']) ?>" required>
            </div>
            <div class="col-md-6">
              <label class="form-label">Email (cannot be changed)</label>
              <input class="form-control" value="<?= e($u['email']) ?>" disabled>
            </div>
            <div class="col-md-6">
              <label class="form-label">Phone</label>
              <input class="form-control" name="phone" value="<?= e($u['phone'] ?? '') ?>" maxlength="20">
            </div>
            <div class="col-md-6">
              <label class="form-label">Province</label>
              <select class="form-select" name="province">
                <option value="">Select</option>
                <?php foreach (['Kigali City','Northern','Southern','Eastern','Western'] as $p): ?>
                  <option <?= ($u['province'] ?? '') === $p ? 'selected' : '' ?>><?= $p ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-6">
              <label class="form-label">School / Organization</label>
              <input class="form-control" name="school_organization" value="<?= e($u['school_organization'] ?? '') ?>" maxlength="150">
            </div>
            <?php if ($u['role_slug'] === 'mentor'): ?>
              <div class="col-md-6">
                <label class="form-label">Academic Level</label>
                <select class="form-select" name="academic_level">
                  <option value="">Select level</option>
                  <?php foreach (['High School','Diploma',"Bachelor's Degree","Master's Degree",'PhD','Other'] as $lvl): ?>
                    <option value="<?= $lvl ?>" <?= ($u['academic_level'] ?? '') === $lvl ? 'selected' : '' ?>><?= $lvl ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-12">
                <label class="form-label">Experience</label>
                <textarea class="form-control" name="experience" rows="3" maxlength="1000" placeholder="Describe your relevant experience and what you can offer as a mentor."><?= e($u['experience'] ?? '') ?></textarea>
              </div>
            <?php endif; ?>
            <div class="col-12">
              <label class="form-label">Bio</label>
              <textarea class="form-control" name="bio" rows="3" maxlength="1000"><?= e($u['bio'] ?? '') ?></textarea>
            </div>
            <div class="col-12">
              <label class="form-label">Profile Photo</label>
              <div class="d-flex flex-wrap align-items-center gap-3 mb-2">
                <?php /* Canonical resolver — shows the current photo, or the
                         clean generated default avatar when there is none. */ ?>
                <?= profilePhotoImgTag($u, 'rounded-circle', 72, 'Your profile photo') ?>
                <div class="small text-gray" style="max-width:420px;">
                  Your photo appears on every YEI page that shows you &mdash; dashboards,
                  attendance lists, the live classroom, comments and user management.
                  Uploading a new one safely replaces the previous photo.
                </div>
              </div>
              <input class="form-control" type="file" name="avatar"
                     accept="image/jpeg,image/png,image/webp,image/gif">
              <div class="form-text">
                JPG, PNG, WebP or GIF. Maximum <?= formatFileSize(function_exists('profilePhotoMaxBytes') ? profilePhotoMaxBytes() : 2097152) ?>.
                The file is checked for both its type and its real content before it is saved.
              </div>
            </div>
            <div class="col-12">
              <button class="btn btn-navy" type="submit"><i class="fa fa-save me-1"></i>Save Changes</button>
            </div>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Password form -->
  <div class="col-lg-5">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white fw-600 text-navy border-0 pt-3"><i class="fa fa-lock me-2"></i>Change Password</div>
      <div class="card-body">
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="form_action" value="password">
          <div class="mb-3">
            <label class="form-label">Current Password</label>
            <div class="input-group">
              <input class="form-control" type="password" id="current_password" name="current_password" required autocomplete="current-password">
              <button class="btn btn-outline-secondary" type="button" data-toggle-password="current_password"
                      title="Show password" aria-label="Show password" aria-pressed="false"><i class="fa-regular fa-eye"></i></button>
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label">New Password</label>
            <div class="input-group">
              <input class="form-control" type="password" id="new_password" name="new_password" required minlength="8" autocomplete="new-password">
              <button class="btn btn-outline-secondary" type="button" data-toggle-password="new_password"
                      title="Show password" aria-label="Show password" aria-pressed="false"><i class="fa-regular fa-eye"></i></button>
              <button class="btn btn-outline-secondary" type="button" id="copyPasswordBtn" aria-label="Copy password" title="Copy password"><i class="fa-regular fa-copy"></i></button>
            </div>
            <div class="password-meter mt-1"><div></div></div>
            <div id="passwordHint" class="small text-gray" aria-live="polite"></div>
            <div class="form-text">8–16 characters with upper case, lower case, a number and a special character.</div>
            <button type="button" id="genPasswordBtn" class="btn btn-sm btn-outline-secondary mt-2"><i class="fa fa-shuffle me-1"></i>Generate Strong Password</button>
          </div>
          <div class="mb-3">
            <label class="form-label">Confirm New Password</label>
            <div class="input-group">
              <input class="form-control" type="password" id="confirm_password" name="confirm_password" required minlength="8" autocomplete="new-password">
              <button class="btn btn-outline-secondary" type="button" data-toggle-password="confirm_password"
                      title="Show password" aria-label="Show password" aria-pressed="false"><i class="fa-regular fa-eye"></i></button>
            </div>
          </div>
          <button class="btn btn-navy" type="submit"><i class="fa fa-key me-1"></i>Update Password</button>
        </form>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../includes/dash_footer.php'; ?>
<?php if ($success): ?>
  <div class="alert alert-success"><i class="fa fa-circle-check me-1"></i><?= e($success) ?></div>
<?php endif; ?>
<?php foreach ($errors as $err): ?>
  <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($err) ?></div>
<?php endforeach; ?>