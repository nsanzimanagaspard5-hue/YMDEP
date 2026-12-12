<?php
/**
 * modules/social/manage.php — Manage Socials (all authenticated roles)
 */
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/social.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Manage My Socials';

ensureSocialSchema();

$profile = getOrCreateSocialProfile((int)$u['id']);
if (!$profile) { flash('error', 'Could not load your social profile.'); redirect(APP_URL . '/dashboard/'); }

$profileId = (int)$profile['id'];

// Load existing links
$links = [];
try {
    $stmt = db()->prepare('SELECT * FROM social_links WHERE profile_id = ? ORDER BY sort_order, id');
    $stmt->execute([$profileId]);
    $links = $stmt->fetchAll();
} catch (Throwable $e) {}

// Load existing testimonial
$myTestimonial = null;
try {
    $stmt = db()->prepare('SELECT * FROM social_testimonials WHERE user_id = ? ORDER BY created_at DESC LIMIT 1');
    $stmt->execute([(int)$u['id']]);
    $myTestimonial = $stmt->fetch() ?: null;
} catch (Throwable $e) {}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = sanitize($_POST['action'] ?? '');

    // ── Save profile ──────────────────────────────────────────────────────
    if ($action === 'save_profile') {
        $displayName   = mb_substr(sanitize($_POST['display_name'] ?? ''), 0, 150);
        $introduction  = mb_substr(sanitize($_POST['introduction'] ?? ''), 0, 1000);
        $expertise     = mb_substr(sanitize($_POST['expertise'] ?? ''), 0, 200);
        $isPublic      = isset($_POST['is_public']) ? 1 : 0;
        $consentPublic = isset($_POST['consent_public']) ? 1 : 0;
        $showContact   = isset($_POST['show_contact']) ? 1 : 0;

        if (mb_strlen($displayName) < 2) $errors[] = 'Display name must be at least 2 characters.';

        $photo = null;
        if (isset($_FILES['photo']) && ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $photo = uploadFileSecure($_FILES['photo'], 'social', ['jpg','jpeg','png','webp']);
            if (!$photo) $errors[] = 'Photo upload failed: ' . uploadErrorReason();
        }

        if (!$errors) {
            $photoSet = $photo ? ', photo = ?' : '';
            $params   = [$displayName, $introduction ?: null, $expertise ?: null, $isPublic, $consentPublic, $showContact];
            if ($photo) $params[] = $photo;
            $params[] = $profileId;
            db()->prepare(
                "UPDATE social_profiles SET display_name=?, introduction=?, expertise=?,
                 is_public=?, consent_public=?, show_contact=? $photoSet WHERE id=?"
            )->execute($params);
            logActivity('social_profile_save', 'Updated social profile', (int)$u['id']);
            flash('success', 'Profile saved.');
            redirect(APP_URL . '/modules/social/manage.php');
        }
    }

    // ── Add social link ───────────────────────────────────────────────────
    if ($action === 'add_link') {
        $platform    = sanitize($_POST['platform'] ?? '');
        $url         = trim($_POST['url'] ?? '');
        $title       = mb_substr(sanitize($_POST['content_title'] ?? ''), 0, 255);
        $description = mb_substr(sanitize($_POST['content_description'] ?? ''), 0, 1000);
        $ctaLabel    = mb_substr(sanitize($_POST['cta_label'] ?? ''), 0, 80);

        if (!array_key_exists($platform, socialPlatforms())) $errors[] = 'Please select a valid platform.';
        if (!validateSocialUrl($url)) $errors[] = 'Please enter a valid https:// URL.';

        $thumb = null;
        if (isset($_FILES['thumbnail']) && ($_FILES['thumbnail']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $thumb = uploadFileSecure($_FILES['thumbnail'], 'social', ['jpg','jpeg','png','webp']);
            if (!$thumb) $errors[] = 'Thumbnail upload failed: ' . uploadErrorReason();
        }

        if (!$errors) {
            try {
                $sortOrder = count($links);
                db()->prepare(
                    'INSERT INTO social_links (profile_id, platform, url, content_title, content_description, thumbnail, cta_label, sort_order)
                     VALUES (?,?,?,?,?,?,?,?)'
                )->execute([$profileId, $platform, $url, $title ?: null, $description ?: null, $thumb, $ctaLabel ?: null, $sortOrder]);
                logActivity('social_link_add', 'Added ' . $platform . ' link', (int)$u['id']);
                flash('success', 'Social link added.');
                redirect(APP_URL . '/modules/social/manage.php');
            } catch (Throwable $e) {
                error_log('social add link: ' . $e->getMessage());
                $errors[] = 'The link could not be saved. Please try again.';
            }
        }

        if ($errors && $thumb) {
            // Nothing references the uploaded thumbnail — remove it.
            $p = uploadedMediaDiskPath($thumb, 'social');
            if ($p) @unlink($p);
            $thumb = null;
        }
    }

    // ── Delete link ───────────────────────────────────────────────────────
    if ($action === 'delete_link') {
        $linkId = (int)($_POST['link_id'] ?? 0);
        // Ownership: only delete links belonging to this user's profile
        $stmt = db()->prepare('SELECT id, thumbnail FROM social_links WHERE id = ? AND profile_id = ?');
        $stmt->execute([$linkId, $profileId]);
        $linkRow = $stmt->fetch();
        if ($linkRow) {
            db()->prepare('DELETE FROM social_links WHERE id = ?')->execute([$linkId]);
            $p = uploadedMediaDiskPath($linkRow['thumbnail'] ?? null, 'social');
            if ($p) @unlink($p);
            logActivity('social_link_delete', 'Deleted social link #' . $linkId, (int)$u['id']);
            flash('success', 'Link removed.');
        }
        redirect(APP_URL . '/modules/social/manage.php');
    }

    // ── Save testimonial ──────────────────────────────────────────────────
    if ($action === 'save_testimonial') {
        $content     = mb_substr(sanitize($_POST['testimonial_content'] ?? ''), 0, 1000);
        $displayName = mb_substr(sanitize($_POST['testimonial_name'] ?? ''), 0, 150);
        $consent     = isset($_POST['testimonial_consent']) ? 1 : 0;

        if (mb_strlen($content) < 20) $errors[] = 'Testimonial must be at least 20 characters.';
        if (mb_strlen($displayName) < 2) $errors[] = 'Please enter a display name for your testimonial.';
        if (!$consent) $errors[] = 'Please consent to public display of your testimonial.';

        if (!$errors) {
            if ($myTestimonial) {
                db()->prepare(
                    'UPDATE social_testimonials SET content=?, display_name=?, consent_public=?,
                     status="pending", moderated_by=NULL, moderated_at=NULL WHERE id=?'
                )->execute([$content, $displayName, $consent, (int)$myTestimonial['id']]);
            } else {
                db()->prepare(
                    'INSERT INTO social_testimonials (user_id, profile_id, display_name, content, consent_public)
                     VALUES (?,?,?,?,?)'
                )->execute([(int)$u['id'], $profileId, $displayName, $content, $consent]);
            }
            logActivity('social_testimonial_save', 'Saved testimonial', (int)$u['id']);
            flash('success', 'Testimonial submitted for review. It will appear on the Social page once approved.');
            redirect(APP_URL . '/modules/social/manage.php');
        }
    }
}

// Reload profile after saves
$profile = getOrCreateSocialProfile((int)$u['id']);
$stmt = db()->prepare('SELECT * FROM social_links WHERE profile_id = ? ORDER BY sort_order, id');
$stmt->execute([$profileId]);
$links = $stmt->fetchAll();

$platforms = socialPlatforms();
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-share-nodes me-2"></i>Manage My Socials</h6>
    <p class="text-gray mb-0 small">Add your social media links and grow your digital presence in the YEI community.</p>
  </div>
  <a href="<?= APP_URL ?>/pages/social.php" class="btn btn-outline-secondary btn-sm" target="_blank">
    <i class="fa fa-eye me-1"></i>View Public Page
  </a>
</div>

<?= flashHtml() ?>
<?php foreach ($errors as $err): ?>
  <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="row g-4">
  <!-- Profile form -->
  <div class="col-lg-5">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-user me-2"></i>My Public Profile</h6>
      </div>
      <div class="card-body">
        <form method="post" enctype="multipart/form-data" novalidate>
          <?= csrfField() ?>
          <input type="hidden" name="action" value="save_profile">

          <div class="mb-3">
            <label class="form-label" for="display_name">Public Name *</label>
            <input class="form-control" type="text" id="display_name" name="display_name"
                   value="<?= e($profile['display_name']) ?>" required maxlength="150">
          </div>
          <div class="mb-3">
            <label class="form-label" for="expertise">Area of Expertise / Interest</label>
            <input class="form-control" type="text" id="expertise" name="expertise"
                   value="<?= e($profile['expertise'] ?? '') ?>" maxlength="200"
                   placeholder="e.g. Digital Marketing, Mental Health, Finance">
          </div>
          <div class="mb-3">
            <label class="form-label" for="introduction">Short Introduction</label>
            <textarea class="form-control" id="introduction" name="introduction"
                      rows="3" maxlength="1000"><?= e($profile['introduction'] ?? '') ?></textarea>
          </div>
          <div class="mb-3">
            <label class="form-label" for="photo">Profile Photo</label>
            <input class="form-control" type="file" id="photo" name="photo" accept="image/*">
            <?php if ($profile['photo']): ?>
              <?php $profilePhotoUrl = uploadedMediaUrl($profile['photo'], 'social'); ?>
              <?php if ($profilePhotoUrl !== ''): ?>
                <div class="mt-2">
                  <img src="<?= e($profilePhotoUrl) ?>"
                       class="rounded-circle" style="width:60px;height:60px;object-fit:cover;" alt="Current photo">
                  <div class="form-text">Leave empty to keep current photo.</div>
                </div>
              <?php endif; ?>
            <?php endif; ?>
          </div>

          <div class="mb-3">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" id="is_public" name="is_public" value="1"
                     <?= $profile['is_public'] ? 'checked' : '' ?>>
              <label class="form-check-label" for="is_public">Show my profile on the public Social page</label>
            </div>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" id="consent_public" name="consent_public" value="1"
                     <?= $profile['consent_public'] ? 'checked' : '' ?>>
              <label class="form-check-label" for="consent_public">
                I consent to my profile and links being displayed publicly on YEI
              </label>
            </div>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" id="show_contact" name="show_contact" value="1"
                     <?= $profile['show_contact'] ? 'checked' : '' ?>>
              <label class="form-check-label" for="show_contact">
                Show my phone/email on my public profile (only if consented above)
              </label>
            </div>
          </div>

          <button class="btn btn-navy w-100" type="submit">
            <i class="fa fa-save me-2"></i>Save Profile
          </button>
        </form>
      </div>
    </div>

    <!-- Testimonial -->
    <div class="card card-shadow border-0 mt-4">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-comment-dots me-2"></i>My Testimonial</h6>
      </div>
      <div class="card-body">
        <?php if ($myTestimonial): ?>
          <div class="alert alert-<?= $myTestimonial['status'] === 'approved' ? 'success' : ($myTestimonial['status'] === 'rejected' ? 'danger' : 'warning') ?> small mb-3">
            Status: <strong><?= ucfirst($myTestimonial['status']) ?></strong>
            <?= $myTestimonial['status'] === 'pending' ? ' — awaiting admin review.' : '' ?>
          </div>
        <?php endif; ?>
        <form method="post" novalidate>
          <?= csrfField() ?>
          <input type="hidden" name="action" value="save_testimonial">
          <div class="mb-3">
            <label class="form-label" for="testimonial_name">Display Name *</label>
            <input class="form-control form-control-sm" type="text" id="testimonial_name" name="testimonial_name"
                   value="<?= e($myTestimonial['display_name'] ?? $profile['display_name']) ?>" maxlength="150" required>
          </div>
          <div class="mb-3">
            <label class="form-label" for="testimonial_content">Your YEI Experience *</label>
            <textarea class="form-control form-control-sm" id="testimonial_content" name="testimonial_content"
                      rows="4" maxlength="1000" required
                      placeholder="Share how YEI has helped you..."><?= e($myTestimonial['content'] ?? '') ?></textarea>
          </div>
          <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" id="testimonial_consent" name="testimonial_consent" value="1"
                   <?= ($myTestimonial['consent_public'] ?? 0) ? 'checked' : '' ?> required>
            <label class="form-check-label small" for="testimonial_consent">
              I consent to this testimonial being displayed publicly on YEI after review.
            </label>
          </div>
          <button class="btn btn-outline-navy btn-sm w-100" type="submit">
            <i class="fa fa-paper-plane me-1"></i><?= $myTestimonial ? 'Update Testimonial' : 'Submit Testimonial' ?>
          </button>
        </form>
      </div>
    </div>
  </div>

  <!-- Links -->
  <div class="col-lg-7">
    <!-- Add link form -->
    <div class="card card-shadow border-0 mb-4">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-plus me-2"></i>Add Social Link</h6>
      </div>
      <div class="card-body">
        <form method="post" enctype="multipart/form-data" novalidate>
          <?= csrfField() ?>
          <input type="hidden" name="action" value="add_link">
          <div class="row g-3">
            <div class="col-md-4">
              <label class="form-label">Platform *</label>
              <select class="form-select form-select-sm" name="platform" required>
                <option value="">Select platform</option>
                <?php foreach ($platforms as $key => [$name,$icon,$color]): ?>
                  <option value="<?= $key ?>">
                    <?= e($name) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-8">
              <label class="form-label">Profile / Content URL *</label>
              <input class="form-control form-control-sm" type="url" name="url"
                     placeholder="https://..." required maxlength="500">
            </div>
            <div class="col-md-6">
              <label class="form-label">Content Title</label>
              <input class="form-control form-control-sm" type="text" name="content_title"
                     placeholder="e.g. My YouTube Channel" maxlength="255">
            </div>
            <div class="col-md-3">
              <label class="form-label">Button Label</label>
              <input class="form-control form-control-sm" type="text" name="cta_label"
                     placeholder="e.g. Watch" maxlength="80">
            </div>
            <div class="col-md-3">
              <label class="form-label">Thumbnail</label>
              <input class="form-control form-control-sm" type="file" name="thumbnail" accept="image/*">
            </div>
            <div class="col-12">
              <label class="form-label">Short Description</label>
              <textarea class="form-control form-control-sm" name="content_description"
                        rows="2" maxlength="1000" placeholder="What will visitors find here?"></textarea>
            </div>
          </div>
          <button class="btn btn-navy btn-sm mt-3" type="submit">
            <i class="fa fa-plus me-1"></i>Add Link
          </button>
        </form>
      </div>
    </div>

    <!-- Existing links -->
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-list me-2"></i>My Links (<?= count($links) ?>)</h6>
      </div>
      <div class="card-body pt-0">
        <?php if ($links): ?>
          <div class="list-group list-group-flush">
            <?php foreach ($links as $link):
              [$pName,$pIcon,$pColor,$pCta] = socialPlatformMeta($link['platform']);
            ?>
              <div class="list-group-item px-0 d-flex align-items-center gap-3">
                <?php $linkThumbUrl = uploadedMediaUrl($link['thumbnail'] ?? null, 'social'); ?>
                <?php if ($linkThumbUrl !== ''): ?>
                  <img src="<?= e($linkThumbUrl) ?>" alt=""
                       class="rounded flex-shrink-0" style="width:48px;height:48px;object-fit:cover;">
                <?php else: ?>
                  <div class="rounded-circle d-flex align-items-center justify-content-center flex-shrink-0"
                       style="width:40px;height:40px;background:<?= $pColor ?>20;color:<?= $pColor ?>;">
                    <i class="fab <?= $pIcon ?>"></i>
                  </div>
                <?php endif; ?>
                <div class="flex-grow-1 min-w-0">
                  <div class="fw-600 small"><?= e($link['content_title'] ?: $pName) ?></div>
                  <?php if (!empty($link['content_description'])): ?>
                    <div class="small text-muted text-truncate"><?= e((string)$link['content_description']) ?></div>
                  <?php endif; ?>
                  <div class="small text-muted text-truncate"><?= e($link['url']) ?></div>
                </div>
                <form method="post" class="flex-shrink-0">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="delete_link">
                  <input type="hidden" name="link_id" value="<?= (int)$link['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger"
                          onclick="return confirm('Remove this link?')">
                    <i class="fa fa-trash"></i>
                  </button>
                </form>
              </div>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <p class="text-gray text-center py-4 mb-0">No links added yet. Add your first social link above.</p>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>
