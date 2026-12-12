<?php
/**
 * modules/blog/index.php — Manage Blog Articles (admin, mentor, facilitator)
 * ────────────────────────────────────────────────────────────────────────────
 * Reuses the EXISTING `blog_posts` table and the existing public blog page
 * (pages/blog/index.php). No second blog structure.
 *
 * WORKFLOW
 *   • Facilitator → writes only inside THEIR OWN program; may edit/delete only
 *     the articles they wrote themselves; can never touch an article written by
 *     an admin or a mentor.
 *   • Mentor / admin / director / dept manager → edit or delete ANY article and
 *     may approve, reject, publish or unpublish anything.
 *   • A facilitator's article is 'pending' and stays OFF the public blog until a
 *     reviewer approves it (which also sets status='published').
 *   • Reviewer articles are published immediately when "Publish" is chosen.
 *
 * MEDIA
 *   One cover photo (featured_image) plus one video OR one audio attachment
 *   (media_path / media_type). Photos, videos and audio are uploaded through
 *   uploadFileSecure(), which enforces type, MIME, size and a hard <1 GB cap.
 *
 * SECURITY — mutations are authorized on the SERVER from the session role
 * (contentRequireAuthor + contentCanEdit) plus a CSRF token.
 */
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/tinmce.php';
startSecureSession();
requireLogin();
$u = contentRequireAuthor();          // 403 unless an allowed author role
$dashTitle = 'Manage Blog';
ensureContentApprovalColumns();
ensureBlogCommentsSchema();
ensureBlogEventDateColumn();
ensureBlogGallerySchema();

$isReviewer = contentIsReviewer($u);
$facDept    = contentFacilitatorDepartment($u);

/**
 * Columns that REALLY exist on this installation. A shared host may refuse the
 * ALTER TABLE statements, so every write below is built from this list instead
 * of assuming a column that may be missing (which is what used to make every
 * article save fail with "Unknown column" / a 500).
 */
$caps = [
    'approval'   => tableHasColumn('blog_posts', 'approval_status'),
    'department' => tableHasColumn('blog_posts', 'department_id'),
    'approved_by'=> tableHasColumn('blog_posts', 'approved_by'),
    'approved_at'=> tableHasColumn('blog_posts', 'approved_at'),
    'review_note'=> tableHasColumn('blog_posts', 'review_note'),
    'published'  => tableHasColumn('blog_posts', 'published_at'),
    'event_date' => tableHasColumn('blog_posts', 'event_date'),
    'media'      => tableHasColumn('blog_posts', 'media_path')
                    && tableHasColumn('blog_posts', 'media_type'),
];
$supportsComments = ensureBlogCommentsSchema();
if (!defined('MAX_GALLERY_IMAGES')) {
    define('MAX_GALLERY_IMAGES', max(1, (int)ymdep_env('MAX_GALLERY_IMAGES', '10')));
}

$errors = [];
$editId = (int)($_GET['edit'] ?? 0);
$row    = null;

/** URL-safe unique slug, matching the existing blog_posts.slug column. */
function blogSlug(string $title, ?int $ignoreId = null): string {
    $base = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $title), '-'));
    if ($base === '') $base = 'article';
    $slug = substr($base, 0, 200);
    $try  = $slug; $i = 1;
    while (true) {
        $s = db()->prepare('SELECT id FROM blog_posts WHERE slug = ?' . ($ignoreId ? ' AND id <> ?' : '') . ' LIMIT 1');
        $s->execute($ignoreId ? [$try, $ignoreId] : [$try]);
        if (!$s->fetch()) return $try;
        $try = substr($slug, 0, 190) . '-' . (++$i);
    }
}

/** Fetch one article by id, or null. */
function blogPostRow(int $id): ?array {
    if ($id <= 0) return null;
    try {
        $s = db()->prepare('SELECT * FROM blog_posts WHERE id = ? LIMIT 1');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = (string)($_POST['action'] ?? '');

    // ── DELETE ────────────────────────────────────────────────
    if ($action === 'delete') {
        $id     = (int)($_POST['id'] ?? 0);
        $target = blogPostRow($id);
        if (!$target || !contentCanEdit($u, $target)) {
            flash('error', 'You are not allowed to delete that article.');
        } else {
            // Collect every file first; unlink only after the row is gone so a
            // failed database delete can never leave a live article with
            // missing media.
            $filePaths = [];
            if (!empty($target['featured_image'])) {
                $filePaths[] = (string)$target['featured_image'];
            }
            if (!empty($target['media_path'])) {
                $filePaths[] = (string)$target['media_path'];
            }

            $galleryPaths = [];
            try {
                $stmt = db()->prepare('SELECT file_path FROM blog_gallery_images WHERE post_id = ?');
                $stmt->execute([$id]);
                foreach ($stmt->fetchAll() as $g) {
                    if (!empty($g['file_path'])) $galleryPaths[] = (string)$g['file_path'];
                }
            } catch (Throwable $e) {
                // The gallery table may not exist on older installations.
            }

            try {
                db()->beginTransaction();
                try {
                    db()->prepare('DELETE FROM blog_gallery_images WHERE post_id = ?')->execute([$id]);
                } catch (Throwable $e) {
                    error_log('blog delete gallery rows: ' . $e->getMessage());
                }
                // Remove the discussion too; there is deliberately no FK cascade
                // because shared hosts often refuse foreign keys.
                if (tableHasColumn('blog_comments', 'id')) {
                    try { db()->prepare('DELETE FROM blog_comments WHERE post_id = ?')->execute([$id]); } catch (Throwable $e) {}
                }
                db()->prepare('DELETE FROM blog_posts WHERE id = ?')->execute([$id]);
                db()->commit();

                foreach ($filePaths as $fp) {
                    $p = uploadedMediaDiskPath($fp, 'blog');
                    if ($p) @unlink($p);
                }
                foreach ($galleryPaths as $gp) {
                    $p = uploadedMediaDiskPath($gp, 'blog');
                    if ($p) @unlink($p);
                }

                logActivity('blog_delete', 'Deleted article: ' . $target['title'], (int)$u['id']);
                flash('success', 'Article deleted.');
            } catch (Throwable $e) {
                if (db()->inTransaction()) {
                    try { db()->rollBack(); } catch (Throwable $e2) {}
                }
                error_log('blog delete: ' . $e->getMessage());
                flash('error', 'The article could not be deleted. Please try again.');
            }
        }
        redirect(APP_URL . '/modules/blog/index.php');
    }

    // ── PUBLISH / UNPUBLISH (one click from the list) ─────────
    if ($action === 'set_status') {
        $id     = (int)($_POST['id'] ?? 0);
        $target = blogPostRow($id);
        $want   = ($_POST['status'] ?? '') === 'published' ? 'published' : 'draft';

        if (!$target || !contentCanEdit($u, $target)) {
            flash('error', 'You are not allowed to change that article.');
        } elseif ($isReviewer) {
            $set    = ['status = ?'];
            $params = [$want];
            if ($caps['approval']) {
                $set[]  = 'approval_status = ?';
                $params[] = 'approved';          // public visibility is still gated by status
            }
            if ($caps['approved_by']) {
                $set[]  = 'approved_by = COALESCE(approved_by, ?)';
                $params[] = (int)$u['id'];
            }
            if ($caps['approved_at']) {
                $set[]  = 'approved_at = COALESCE(approved_at, NOW())';
            }
            if ($caps['published']) {
                $set[]  = 'published_at = IF(? = "published", COALESCE(published_at, NOW()), published_at)';
                $params[] = $want;
            }
            $params[] = $id;
            try {
                db()->prepare('UPDATE blog_posts SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($params);
                logActivity('blog_status', ucfirst($want) . ' article: ' . $target['title'], (int)$u['id']);
                flash('success', $want === 'published'
                    ? 'Article published. It now appears on the public blog.'
                    : 'Article moved to draft. It no longer appears on the public blog.');
            } catch (Throwable $e) {
                error_log('blog set_status: ' . $e->getMessage());
                flash('error', 'The status could not be changed. Please try again.');
            }
        } else {
            $set    = ['status = ?'];
            $params = ['draft'];
            if ($caps['approval']) { $set[] = 'approval_status = ?'; $params[] = 'pending'; }
            if ($caps['approved_by']) { $set[] = 'approved_by = NULL'; }
            if ($caps['approved_at']) { $set[] = 'approved_at = NULL'; }
            $params[] = $id;
            try {
                db()->prepare('UPDATE blog_posts SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($params);
                logActivity('blog_status', 'Submitted for review: ' . $target['title'], (int)$u['id']);
                flash('success', 'Saved as a draft and sent for review.');
            } catch (Throwable $e) {
                error_log('blog set_status: ' . $e->getMessage());
                flash('error', 'The article could not be sent for review. Please try again.');
            }
        }
        redirect(APP_URL . '/modules/blog/index.php');
    }

    // ── REMOVE THE ATTACHED VIDEO / AUDIO ────────────────────
    if ($action === 'delete_media') {
        $id     = (int)($_POST['id'] ?? 0);
        $target = blogPostRow($id);
        if (!$target || !contentCanEdit($u, $target)) {
            flash('error', 'You are not allowed to change that article.');
        } elseif ($caps['media']) {
            $old = (string)($target['media_path'] ?? '');
            try {
                db()->prepare('UPDATE blog_posts SET media_path = NULL, media_type = NULL WHERE id = ?')
                   ->execute([$id]);
                $p = uploadedMediaDiskPath($old, 'blog');
                if ($p) @unlink($p);
                logActivity('blog_media', 'Removed media from article: ' . $target['title'], (int)$u['id']);
                flash('success', 'The media was removed from this article.');
            } catch (Throwable $e) {
                error_log('blog delete_media: ' . $e->getMessage());
                flash('error', 'The media could not be removed. Please try again.');
            }
        } else {
            flash('error', 'Media uploads are not available on this installation.');
        }
        redirect(APP_URL . '/modules/blog/index.php?edit=' . $id);
    }

    // ── REMOVE ONE GALLERY IMAGE ─────────────────────────────
    if ($action === 'delete_gallery_image') {
        $id     = (int)($_POST['id'] ?? 0);
        $gid    = (int)($_POST['gallery_id'] ?? 0);
        $target = blogPostRow($id);
        if (!$target || !contentCanEdit($u, $target) || $gid <= 0) {
            flash('error', 'You are not allowed to change that article.');
        } else {
            try {
                $stmt = db()->prepare('SELECT file_path FROM blog_gallery_images WHERE id = ? AND post_id = ? LIMIT 1');
                $stmt->execute([$gid, $id]);
                $g = $stmt->fetch();
                if ($g) {
                    db()->prepare('DELETE FROM blog_gallery_images WHERE id = ? AND post_id = ?')->execute([$gid, $id]);
                    $p = uploadedMediaDiskPath($g['file_path'], 'blog');
                    if ($p) @unlink($p);
                    logActivity('blog_gallery', 'Removed a gallery image from: ' . $target['title'], (int)$u['id']);
                    flash('success', 'The image was removed from this article.');
                } else {
                    flash('error', 'That image was not found on this article.');
                }
            } catch (Throwable $e) {
                error_log('blog delete_gallery_image: ' . $e->getMessage());
                flash('error', 'The image could not be removed. Please try again.');
            }
        }
        redirect(APP_URL . '/modules/blog/index.php?edit=' . $id);
    }

    // ── APPROVE / REJECT ─────────────────────────────────────
    if ($action === 'review') {
        if (!$isReviewer) { flash('error', 'Only reviewers can approve or reject.'); redirect(APP_URL . '/modules/blog/index.php'); }
        $id      = (int)($_POST['id'] ?? 0);
        $verdict = ($_POST['verdict'] ?? '') === 'approved' ? 'approved' : 'rejected';
        $note    = sanitize((string)($_POST['review_note'] ?? ''));
        $status  = $verdict === 'approved' ? 'published' : 'draft';
        if (!$caps['approval']) {
            flash('error', 'Approval is not available on this installation. Use Publish instead.');
            redirect(APP_URL . '/modules/blog/index.php');
        }
        $set    = ['approval_status = ?', 'status = ?'];
        $params = [$verdict, $status];
        if ($caps['approved_by']) { $set[] = 'approved_by = ?'; $params[] = (int)$u['id']; }
        if ($caps['approved_at']) { $set[] = 'approved_at = NOW()'; }
        if ($caps['review_note']) { $set[] = 'review_note = ?'; $params[] = $note !== '' ? $note : null; }
        if ($caps['published']) {
            $set[] = 'published_at = IF(? = "published", COALESCE(published_at, NOW()), published_at)';
            $params[] = $status;
        }
        $params[] = $id;
        try {
            db()->prepare('UPDATE blog_posts SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($params);
            logActivity('blog_review', 'Article #' . $id . ' ' . $verdict, (int)$u['id']);
            flash('success', $verdict === 'approved' ? 'Article approved and published.' : 'Article rejected.');
        } catch (Throwable $e) {
            error_log('blog review: ' . $e->getMessage());
            flash('error', 'The review could not be saved. Please try again.');
        }
        redirect(APP_URL . '/modules/blog/index.php');
    }

    // ── SAVE (new or edit) ───────────────────────────────────
    if ($action === 'save') {
        $id      = (int)($_POST['id'] ?? 0);
        $title   = sanitize((string)($_POST['title'] ?? ''));
        $excerpt = ymdep_tinmce_sanitize((string)($_POST['excerpt'] ?? ''));
        $content = ymdep_tinmce_sanitize($_POST['content'] ?? '');
        $pillar  = sanitize((string)($_POST['pillar'] ?? 'general'));
        $metaT   = sanitize((string)($_POST['meta_title'] ?? ''));
        $metaD   = sanitize((string)($_POST['meta_description'] ?? ''));

        if (!in_array($pillar, ['digital_literacy','mental_health','financial_literacy','general'], true)) $pillar = 'general';
        if ($title === '')   $errors[] = 'A title is required.';
        if ($content === '') $errors[] = 'The article body is required.';
        if (mb_strlen($title) > 255) $title = mb_substr($title, 0, 255);
        if (mb_strlen($metaT) > 255) $metaT = mb_substr($metaT, 0, 255);
        if (mb_strlen($metaD) > 500) $metaD = mb_substr($metaD, 0, 500);

        // Optional event date (the day the reported activity took place).
        $eventDateRaw = trim((string)($_POST['event_date'] ?? ''));
        $eventDate    = null;
        if ($eventDateRaw !== '') {
            $parsed = DateTime::createFromFormat('Y-m-d', $eventDateRaw);
            if (!$parsed || $parsed->format('Y-m-d') !== $eventDateRaw) {
                $errors[] = 'The event date is not valid. Use the date picker (DD/MM/YYYY).';
            } else {
                $eventDate = $eventDateRaw;
            }
        }

        $deptId = $facDept;
        if ($deptId === null && $caps['department']) {
            $posted = (int)($_POST['department_id'] ?? 0);
            $deptId = $posted > 0 ? $posted : null;
        }
        if (!$caps['department']) $deptId = null;

        $existing = null;
        if ($id > 0) {
            $existing = blogPostRow($id);
            if (!$existing || !contentCanEdit($u, $existing)) {
                flash('error', 'You are not allowed to edit that article.');
                redirect(APP_URL . '/modules/blog/index.php');
            }
        }

        // ── Publish intent ────────────────────────────────────
        // Reviewers choose explicitly; a facilitator can only submit for review.
        // The default for a NEW article is "publish", for an existing one it is
        // whatever status the article already has, so an edit never silently
        // takes a live article offline.
        $fallbackStatus = $existing['status'] ?? 'published';
        $requested      = (string)($_POST['publish_status'] ?? '');
        if (!in_array($requested, ['published','draft'], true)) {
            $requested = $fallbackStatus === 'published' ? 'published' : 'draft';
        }
        if ($isReviewer) {
            $pubStatus = $requested;
            $approval  = $pubStatus === 'published' ? 'approved' : 'draft';
        } else {
            $pubStatus = 'draft';
            $approval  = 'pending';
        }
        $now = date('Y-m-d H:i:s');

        // ── Uploads ───────────────────────────────────────────
        $image = null;
        if (isset($_FILES['featured_image']) && ($_FILES['featured_image']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $image = uploadFileSecure($_FILES['featured_image'], 'blog', ['jpg','jpeg','png','webp','gif','avif']);
            if (!$image) {
                $errors[] = 'The cover photo could not be uploaded. ' . uploadErrorReason();
            }
        }

        $video = null;
        $audio = null;
        $hasVideoUpload = isset($_FILES['featured_video'])  && ($_FILES['featured_video']['error']  ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK;
        $hasAudioUpload = isset($_FILES['featured_audio'])  && ($_FILES['featured_audio']['error']  ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK;

        if (($hasVideoUpload || $hasAudioUpload) && !$caps['media']) {
            $errors[] = 'This installation cannot store video or audio yet (the database columns are missing). The article text can still be saved.';
        } elseif ($hasVideoUpload && $hasAudioUpload) {
            $errors[] = 'Please choose EITHER a video OR an audio file, not both.';
        } else {
            if ($hasVideoUpload) {
                $video = uploadFileSecure($_FILES['featured_video'], 'blog', ['mp4','webm','mov','m4v','ogv','ogg']);
                if (!$video) {
                    $errors[] = 'The video could not be uploaded. ' . uploadErrorReason();
                }
            }
            if ($hasAudioUpload) {
                $audio = uploadFileSecure($_FILES['featured_audio'], 'blog', ['mp3','m4a','wav','ogg','aac','flac']);
                if (!$audio) {
                    $errors[] = 'The audio could not be uploaded. ' . uploadErrorReason();
                }
            }
        }

        $media     = $video ?? $audio;
        $mediaType = $media ? blogMediaMime($media) : null;

        // ── Gallery images (one or more photos) ──────────────────────────────
        // Each file is uploaded as its own array (the previous code passed a
        // single tmp_name string to uploadFileSecure(), which raised a TypeError
        // and surfaced as HTTP 500 as soon as a gallery photo was selected).
        // Rows are inserted AFTER the article exists, so a new article gets the
        // correct post_id instead of 0.
        $newGallery = [];
        $galleryError = null;
        $galleryCaptions = [];
        $galleryRemovals = [];

        if ($id > 0) {
            foreach ((array)($_POST['gallery_caption'] ?? []) as $gid => $cap) {
                $gid = (int)$gid;
                if ($gid > 0) $galleryCaptions[$gid] = mb_substr(sanitize((string)$cap), 0, 255);
            }
            foreach ((array)($_POST['gallery_remove'] ?? []) as $gid => $on) {
                $gid = (int)$gid;
                if ($gid > 0 && $on) $galleryRemovals[$gid] = true;
            }
        }

        if (isset($_FILES['gallery_image']) && is_array($_FILES['gallery_image']['name'])) {
            $count = count($_FILES['gallery_image']['name']);
            if ($count > MAX_GALLERY_IMAGES) {
                $galleryError = 'You may upload up to ' . MAX_GALLERY_IMAGES . ' gallery images per submission. ' .
                    'Please remove some selections and try again.';
                $errors[] = $galleryError;
            } else {
                for ($i = 0; $i < $count; $i++) {
                    if (($_FILES['gallery_image']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                        continue;
                    }
                    $one = [
                        'name'     => (string)($_FILES['gallery_image']['name'][$i] ?? ''),
                        'type'     => (string)($_FILES['gallery_image']['type'][$i] ?? ''),
                        'tmp_name' => (string)($_FILES['gallery_image']['tmp_name'][$i] ?? ''),
                        'error'    => (int)($_FILES['gallery_image']['error'][$i] ?? UPLOAD_ERR_NO_FILE),
                        'size'     => (int)($_FILES['gallery_image']['size'][$i] ?? 0),
                    ];
                    $path = uploadFileSecure($one, 'blog', ['jpg','jpeg','png','webp','gif','avif']);
                    if (!$path) {
                        $errors[] = 'Gallery image "' . basename($one['name']) . '" could not be uploaded. ' . uploadErrorReason();
                        continue;
                    }
                    $newGallery[] = [
                        'path' => $path,
                        'name' => mb_substr(basename($one['name']), 0, 255),
                        'mime' => (string)(@mime_content_type($one['tmp_name']) ?: 'image/jpeg'),
                        'size' => $one['size'],
                    ];
                }
            }
        }

        if (!$errors) {
            $newFilesOnDisk = [];
            if ($image) $newFilesOnDisk[] = $image;
            if ($media) $newFilesOnDisk[] = $media;
            foreach ($newGallery as $g) $newFilesOnDisk[] = $g['path'];

            $galleryReady = ensureBlogGallerySchema();
            if ($newGallery && !$galleryReady) {
                $errors[] = 'Gallery images could not be stored because the gallery table is unavailable on this hosting. The article itself can still be saved without them.';
                foreach ($newGallery as $g) {
                    $p = uploadedMediaDiskPath($g['path'], 'blog');
                    if ($p) @unlink($p);
                }
                $newGallery = [];
            }
        }

        if (!$errors) {
            $removedGalleryPaths = [];
            try {
                db()->beginTransaction();

                if ($id > 0) {
                    $slug = blogSlug($title, $id);

                    // COALESCE keeps the existing photo/media when no new file
                    // was chosen, so editing text never wipes an attachment.
                    $set    = ['title = ?', 'slug = ?', 'excerpt = ?', 'content = ?', 'pillar = ?',
                               'meta_title = ?', 'meta_description = ?',
                               'featured_image = COALESCE(?, featured_image)'];
                    $params = [$title, $slug, $excerpt, $content, $pillar,
                               $metaT !== '' ? $metaT : null, $metaD !== '' ? $metaD : null, $image];

                    if ($caps['department']) {
                        $set[] = 'department_id = ?';
                        $params[] = $deptId;
                    }
                    if ($caps['media']) {
                        $set[] = 'media_path = COALESCE(?, media_path)';
                        $set[] = 'media_type = COALESCE(?, media_type)';
                        $params[] = $media;
                        $params[] = $mediaType;
                    }
                    if ($caps['event_date']) {
                        $set[] = 'event_date = ?';
                        $params[] = $eventDate;
                    }

                    $set[] = 'status = ?';
                    $params[] = $pubStatus;

                    if ($caps['approval']) {
                        $set[] = 'approval_status = ?';
                        $params[] = $approval;
                    }
                    if ($caps['approved_by']) {
                        if ($isReviewer && $pubStatus === 'published') {
                            $set[] = 'approved_by = COALESCE(approved_by, ?)';
                            $params[] = (int)$u['id'];
                        } elseif (!$isReviewer) {
                            $set[] = 'approved_by = NULL';
                        }
                    }
                    if ($caps['approved_at']) {
                        if ($isReviewer && $pubStatus === 'published') {
                            $set[] = 'approved_at = COALESCE(approved_at, NOW())';
                        } elseif (!$isReviewer) {
                            $set[] = 'approved_at = NULL';
                        }
                    }
                    if ($caps['published']) {
                        $set[] = 'published_at = IF(? = "published", COALESCE(published_at, NOW()), published_at)';
                        $params[] = $pubStatus;
                    }

                    $params[] = $id;
                    db()->prepare('UPDATE blog_posts SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($params);
                    $savedPostId = $id;

                    // Remove gallery images the editor explicitly ticked.
                    if ($galleryRemovals && $galleryReady) {
                        $ids = array_keys($galleryRemovals);
                        $in  = implode(',', array_fill(0, count($ids), '?'));
                        $sel = db()->prepare("SELECT id, file_path FROM blog_gallery_images WHERE post_id = ? AND id IN ($in)");
                        $sel->execute(array_merge([$id], $ids));
                        foreach ($sel->fetchAll() as $g) {
                            $removedGalleryPaths[] = (string)$g['file_path'];
                        }
                        $delParams = array_merge([$id], $ids);
                        db()->prepare("DELETE FROM blog_gallery_images WHERE post_id = ? AND id IN ($in)")->execute($delParams);
                    }

                    // Update captions + display order for retained images.
                    if ($galleryReady) {
                        $upd = db()->prepare('UPDATE blog_gallery_images SET caption = ?, sort_order = ? WHERE id = ? AND post_id = ?');
                        foreach ($galleryCaptions as $gid => $cap) {
                            if (isset($galleryRemovals[$gid])) continue;
                            $order = (int)($_POST['gallery_order'][$gid] ?? 0);
                            $upd->execute([$cap !== '' ? $cap : null, $order, $gid, $id]);
                        }
                    }

                    // Remove replaced cover/media files only after the row commits.
                    logActivity('blog_edit', 'Updated article: ' . $title, (int)$u['id']);
                    $flashMessage = $isReviewer
                        ? ($pubStatus === 'published' ? 'Article updated and published.' : 'Article updated and saved as a draft.')
                        : 'Article updated and sent for review.';
                } else {
                    $slug = blogSlug($title);

                    $cols = ['author_id','pillar','title','slug','excerpt','content',
                             'featured_image','meta_title','meta_description','status'];
                    $vals = [(int)$u['id'], $pillar, $title, $slug, $excerpt, $content,
                             $image, $metaT !== '' ? $metaT : null, $metaD !== '' ? $metaD : null, $pubStatus];

                    if ($caps['department']) { $cols[] = 'department_id'; $vals[] = $deptId; }
                    if ($caps['approval'])   { $cols[] = 'approval_status'; $vals[] = $approval; }
                    if ($caps['approved_by']) {
                        $cols[] = 'approved_by';
                        $vals[] = ($isReviewer && $pubStatus === 'published') ? (int)$u['id'] : null;
                    }
                    if ($caps['approved_at']) {
                        $cols[] = 'approved_at';
                        $vals[] = ($isReviewer && $pubStatus === 'published') ? $now : null;
                    }
                    if ($caps['published']) {
                        $cols[] = 'published_at';
                        $vals[] = $pubStatus === 'published' ? $now : null;
                    }
                    if ($caps['event_date']) {
                        $cols[] = 'event_date';
                        $vals[] = $eventDate;
                    }
                    if ($caps['media']) {
                        $cols[] = 'media_path';
                        $vals[] = $media;
                        $cols[] = 'media_type';
                        $vals[] = $mediaType;
                    }

                    $sql = 'INSERT INTO `blog_posts` (`' . implode('`,`', $cols) . '`) VALUES ('
                         . rtrim(str_repeat('?,', count($cols)), ',') . ')';
                    db()->prepare($sql)->execute($vals);
                    $savedPostId = (int)db()->lastInsertId();

                    logActivity('blog_add', 'Added article: ' . $title, (int)$u['id']);
                    $flashMessage = $isReviewer
                        ? ($pubStatus === 'published' ? 'Article published. It now appears on the public blog.' : 'Article saved as a draft.')
                        : 'Article submitted for review.';
                }

                // Insert all newly uploaded gallery images against the real post id.
                if ($newGallery && $galleryReady && $savedPostId > 0) {
                    $maxStmt = db()->prepare('SELECT COALESCE(MAX(sort_order), -1) FROM blog_gallery_images WHERE post_id = ?');
                    $maxStmt->execute([$savedPostId]);
                    $nextOrder = (int)$maxStmt->fetchColumn() + 1;
                    $ins = db()->prepare(
                        'INSERT INTO blog_gallery_images (post_id, file_path, file_name, mime_type, file_size, caption, sort_order)
                         VALUES (?, ?, ?, ?, ?, ?, ?)'
                    );
                    foreach ($newGallery as $g) {
                        $ins->execute([$savedPostId, $g['path'], $g['name'], $g['mime'], $g['size'], null, $nextOrder++]);
                    }
                }

                db()->commit();

                // Clean up files that are no longer referenced, after commit.
                if ($image && !empty($existing['featured_image']) && $existing['featured_image'] !== $image) {
                    $p = uploadedMediaDiskPath($existing['featured_image'], 'blog');
                    if ($p) @unlink($p);
                }
                if ($media && !empty($existing['media_path']) && $existing['media_path'] !== $media) {
                    $p = uploadedMediaDiskPath($existing['media_path'], 'blog');
                    if ($p) @unlink($p);
                }
                foreach ($removedGalleryPaths as $rp) {
                    $p = uploadedMediaDiskPath($rp, 'blog');
                    if ($p) @unlink($p);
                }

                flash('success', $flashMessage);
                redirect(APP_URL . '/modules/blog/index.php?edit=' . (int)$savedPostId);
            } catch (Throwable $e) {
                if (db()->inTransaction()) {
                    try { db()->rollBack(); } catch (Throwable $e2) {}
                }
                error_log('blog save: ' . $e->getMessage());
                $errors[] = 'Could not save the article. Please try again; if it keeps happening, the database schema needs updating.';
                // Never leave orphaned files behind when the row could not be written.
                if ($image) { $p = uploadedMediaDiskPath($image, 'blog'); if ($p) @unlink($p); }
                if ($media) { $p = uploadedMediaDiskPath($media, 'blog'); if ($p) @unlink($p); }
                foreach ($newGallery as $g) {
                    $p = uploadedMediaDiskPath($g['path'], 'blog');
                    if ($p) @unlink($p);
                }
            }
        } elseif ($image || $media || $newGallery) {
            // Validation failed after files were uploaded — clean them up.
            if ($image) { $p = uploadedMediaDiskPath($image, 'blog'); if ($p) @unlink($p); }
            if ($media) { $p = uploadedMediaDiskPath($media, 'blog'); if ($p) @unlink($p); }
            foreach ($newGallery as $g) {
                $p = uploadedMediaDiskPath($g['path'], 'blog');
                if ($p) @unlink($p);
            }
        }
    }
}

// ══ LOAD LIST ══════════════════════════════════════════════════════════════
$where = []; $params = [];
if ($facDept !== null && $caps['department']) {
    $where[] = 'p.department_id = ?';
    $params[] = $facDept;
} elseif ($facDept !== null) {
    // No department column: a facilitator still only sees their OWN articles.
    $where[] = 'p.author_id = ?';
    $params[] = (int)$u['id'];
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$items = [];
try {
    $stmt = db()->prepare(
        "SELECT p.*, u.first_name, u.last_name, d.name AS department_name
         FROM blog_posts p
         JOIN users u ON u.id = p.author_id
         LEFT JOIN departments d ON d.id = p.department_id
         $whereSql ORDER BY p.created_at DESC LIMIT 200"
    );
    $stmt->execute($params);
    $items = $stmt->fetchAll();
} catch (Throwable $e) {
    // Older/foreign schema without a departments table: the list must still work.
    try {
        $stmt = db()->prepare(
            "SELECT p.*, u.first_name, u.last_name
             FROM blog_posts p JOIN users u ON u.id = p.author_id
             $whereSql ORDER BY p.created_at DESC LIMIT 200"
        );
        $stmt->execute($params);
        $items = $stmt->fetchAll();
    } catch (Throwable $e2) {
        error_log('blog list: ' . $e2->getMessage());
        $items = [];
    }
}

if ($editId > 0) {
    foreach ($items as $it) if ((int)$it['id'] === $editId) { $row = $it; break; }
    if ($row && !contentCanEdit($u, $row)) { http_response_code(403); include __DIR__ . '/../../includes/403.php'; exit; }
}

$departments = [];
if ($caps['department']) {
    try { $departments = db()->query('SELECT id, name FROM departments ORDER BY name')->fetchAll(); } catch (Throwable $e) {}
}

// Comment counts per article (shown in the list and used by the "Comments" link).
$commentCounts = [];
$totalComments = 0;
if ($supportsComments) {
    try {
        $cs = db()->query("SELECT post_id, COUNT(*) AS total FROM blog_comments GROUP BY post_id");
        foreach ($cs->fetchAll() as $c) {
            $commentCounts[(int)$c['post_id']] = (int)$c['total'];
            $totalComments += (int)$c['total'];
        }
    } catch (Throwable $e) {
        $commentCounts = [];
    }
}

$uploadLimitMb  = blogUploadLimitMb();
$defaultPublish = ($row['status'] ?? 'published') === 'published' ? 'published' : 'draft';

// Existing gallery images for the article being edited.
$editGallery = [];
if ($row) {
    try {
        $gs = db()->prepare('SELECT * FROM blog_gallery_images WHERE post_id = ? AND file_path IS NOT NULL AND file_path <> "" ORDER BY sort_order ASC, id ASC');
        $gs->execute([(int)$row['id']]);
        $editGallery = $gs->fetchAll();
    } catch (Throwable $e) {
        $editGallery = [];
    }
}

include __DIR__ . '/../../includes/dash_header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-newspaper me-2"></i>Manage Blog</h6>
    <p class="text-gray mb-0 small">
      <?= $facDept !== null ? 'You can write articles for your own program only.'
                           : 'You can manage every YEI article.' ?>
    </p>
  </div>
  <div class="d-flex flex-wrap gap-2">
    <?php if ($supportsComments): ?>
      <a href="<?= APP_URL ?>/modules/blog/comments.php" class="btn btn-outline-navy btn-sm">
        <i class="fa fa-comments me-1"></i>Comments
        <?php if ($totalComments > 0): ?><span class="badge bg-navy ms-1"><?= $totalComments ?></span><?php endif; ?>
      </a>
    <?php endif; ?>
    <a href="<?= APP_URL ?>/pages/blog/index.php" class="btn btn-outline-secondary btn-sm"><i class="fa fa-eye me-1"></i>Public Blog</a>
  </div>
</div>

<?php if (!$isReviewer): ?>
  <div class="alert alert-info small"><i class="fa fa-clock me-1"></i>
    Your article stays <strong>pending</strong> and is hidden from the public blog until an
    administrator, mentor or director approves it.</div>
<?php endif; ?>

<?php if (!$caps['media']): ?>
  <div class="alert alert-warning small"><i class="fa fa-triangle-exclamation me-1"></i>
    Video/audio attachments are unavailable because the optional database columns are missing on this hosting.
    You can still write and publish text articles with a cover photo.</div>
<?php endif; ?>

<?php foreach ($errors as $err): ?>
  <div class="alert alert-danger py-2 small"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="card card-shadow border-0 mb-4">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0">
      <i class="fa <?= $row ? 'fa-pen' : 'fa-plus' ?> me-2"></i><?= $row ? 'Edit Article #' . (int)$row['id'] : 'Write a New Article' ?>
    </h6>
  </div>
  <div class="card-body pt-0">
    <form method="post" enctype="multipart/form-data" action="<?= APP_URL ?>/modules/blog/index.php">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= $row ? (int)$row['id'] : 0 ?>">
      <div class="row g-3">
        <div class="col-12 col-md-8">
          <label class="form-label small fw-600" for="b_title">Title *</label>
          <input class="form-control form-control-sm" id="b_title" name="title" required maxlength="255"
                 value="<?= e($row['title'] ?? '') ?>">
        </div>
        <div class="col-6 col-md-2">
          <label class="form-label small fw-600" for="b_pillar">Pillar</label>
          <select class="form-select form-select-sm" id="b_pillar" name="pillar">
            <?php foreach (['general','digital_literacy','mental_health','financial_literacy'] as $p): ?>
              <option value="<?= $p ?>" <?= ($row['pillar'] ?? 'general') === $p ? 'selected' : '' ?>><?= pillarLabel($p) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-6 col-md-2">
          <?php if ($facDept !== null): ?>
            <label class="form-label small fw-600">Program</label>
            <input class="form-control form-control-sm" value="Your own" disabled>
          <?php elseif ($caps['department']): ?>
            <label class="form-label small fw-600" for="b_dept">Program</label>
            <select class="form-select form-select-sm" id="b_dept" name="department_id">
              <option value="">— none —</option>
              <?php foreach ($departments as $d): ?>
                <option value="<?= (int)$d['id'] ?>" <?= (int)($row['department_id'] ?? 0) === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option>
              <?php endforeach; ?>
            </select>
          <?php endif; ?>
        </div>
        <?php if ($caps['event_date']): ?>
        <div class="col-12 col-md-4">
          <label class="form-label small fw-600" for="b_event_date">Event Date (optional)</label>
          <input class="form-control form-control-sm" type="date" id="b_event_date" name="event_date"
                 value="<?= e((string)($row['event_date'] ?? '')) ?>" placeholder="DD/MM/YYYY">
          <div class="form-text">The day the reported activity took place (DD/MM/YYYY). Publication date is recorded automatically.</div>
        </div>
        <?php endif; ?>
        <div class="col-12">
          <label class="form-label small fw-600" for="b_excerpt">Short summary</label>
          <textarea class="form-control form-control-sm tinmce" id="b_excerpt" name="excerpt" data-upload-subdir="blog" rows="2"><?= e($row['excerpt'] ?? '') ?></textarea>
        </div>
        <div class="col-12">
          <label class="form-label small fw-600" for="b_content">Article body *</label>
          <textarea class="form-control form-control-sm tinmce" id="b_content" name="content" data-upload-subdir="blog" rows="10" required><?= e($row['content'] ?? '') ?></textarea>
        </div>

        <div class="col-12 col-md-4">
          <label class="form-label small fw-600" for="b_img">Cover photo</label>
          <input class="form-control form-control-sm" type="file" id="b_img" name="featured_image"
                 accept="image/jpeg,image/png,image/webp,image/gif,image/avif">
          <div class="form-text">JPG, PNG, WEBP, GIF or AVIF · up to <?= e((string)$uploadLimitMb) ?> MB.</div>
          <?php $editImgUrl = uploadedMediaUrl($row['featured_image'] ?? null, 'blog'); ?>
          <?php if ($editImgUrl !== ''): ?>
            <div class="mt-2">
              <img src="<?= e($editImgUrl) ?>" alt="Current cover"
                   class="img-fluid rounded" style="max-height:110px;object-fit:cover;" loading="lazy">
              <div class="form-text">Leave empty to keep the current photo.</div>
            </div>
          <?php endif; ?>
        </div>

        <div class="col-12">
          <label class="form-label small fw-600">Gallery images (optional)</label>
          <p class="text-gray small mb-2">Select one or more photos (JPG, PNG, WebP, GIF, AVIF). They are displayed together in the article in the order below.</p>
          <input class="form-control form-control-sm" type="file" name="gallery_image[]"
                 multiple accept="image/jpeg,image/png,image/webp,image/gif,image/avif">
          <?php if ($galleryError): ?>
            <div class="alert alert-danger mt-2" role="alert">
              <?= e($galleryError) ?>
            </div>
          <?php endif; ?>
          <div class="form-text small">Maximum <?= (int)MAX_GALLERY_IMAGES ?> new images per submission. Existing gallery images are preserved when editing. Newly uploaded images can be captioned after saving.</div>

          <?php if ($editGallery): ?>
            <div class="mt-3">
              <div class="small fw-600 text-navy mb-2">Current gallery (<?= count($editGallery) ?>)</div>
              <div class="row g-2">
                <?php foreach ($editGallery as $g):
                  $gUrl = uploadedMediaUrl($g['file_path'] ?? null, 'blog');
                  if ($gUrl === '') continue;
                ?>
                  <div class="col-12 col-sm-6">
                    <div class="border rounded p-2 h-100" style="background:#fafbfd;">
                      <div class="d-flex gap-2">
                        <img src="<?= e($gUrl) ?>" alt="<?= e((string)($g['caption'] ?: $g['file_name'])) ?>"
                             style="width:76px;height:60px;object-fit:cover;border-radius:6px;flex:0 0 76px;">
                        <div class="flex-grow-1 min-w-0">
                          <label class="form-label small mb-1" for="gcap<?= (int)$g['id'] ?>">Caption</label>
                          <input class="form-control form-control-sm" id="gcap<?= (int)$g['id'] ?>"
                                 name="gallery_caption[<?= (int)$g['id'] ?>]" maxlength="255"
                                 value="<?= e((string)($g['caption'] ?? '')) ?>" placeholder="Optional caption">
                          <div class="d-flex align-items-center gap-2 mt-1">
                            <label class="small text-gray mb-0" for="gord<?= (int)$g['id'] ?>">Order</label>
                            <input class="form-control form-control-sm" id="gord<?= (int)$g['id'] ?>" type="number"
                                   name="gallery_order[<?= (int)$g['id'] ?>]" value="<?= (int)$g['sort_order'] ?>" style="width:82px;">
                          </div>
                        </div>
                      </div>
                      <div class="form-check mt-2">
                        <input class="form-check-input" type="checkbox" id="grem<?= (int)$g['id'] ?>"
                               name="gallery_remove[<?= (int)$g['id'] ?>]" value="1">
                        <label class="form-check-label small text-danger" for="grem<?= (int)$g['id'] ?>">Remove this image when saving</label>
                      </div>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>
        </div>

        <?php if ($caps['media']): ?>
          <div class="col-12 col-md-4">
            <label class="form-label small fw-600" for="b_vid">Video (optional)</label>
            <input class="form-control form-control-sm" type="file" id="b_vid" name="featured_video"
                   accept="video/mp4,video/webm,video/quicktime,video/x-m4v,video/ogg">
            <div class="form-text">MP4, WebM, MOV, M4V, OGV · up to <?= e((string)$uploadLimitMb) ?> MB.</div>

            <label class="form-label small fw-600 mt-2" for="b_aud">Audio (optional)</label>
            <input class="form-control form-control-sm" type="file" id="b_aud" name="featured_audio"
                   accept="audio/mpeg,audio/mp4,audio/aac,audio/ogg,audio/wav,audio/flac">
            <div class="form-text">MP3, M4A, AAC, OGG, WAV, FLAC · up to <?= e((string)$uploadLimitMb) ?> MB.</div>

            <?php
            $editMediaUrl  = uploadedMediaUrl($row['media_path'] ?? null, 'blog');
            $editMediaType = !empty($row['media_path']) ? blogMediaMime((string)$row['media_path']) : '';
            if ($editMediaType === '' && !empty($row['media_type'])) $editMediaType = (string)$row['media_type'];
            $mediaIsAudio  = blogMediaIsAudio($editMediaType);
            ?>
            <?php if ($editMediaUrl !== ''): ?>
              <?php if ($mediaIsAudio): ?>
                <audio controls class="w-100 rounded mt-2" style="max-height:80px;" preload="metadata">
                  <source src="<?= e($editMediaUrl) ?>" type="<?= e($editMediaType) ?>">
                  Your browser does not support this audio format.
                </audio>
              <?php else: ?>
                <video src="<?= e($editMediaUrl) ?>" controls
                       class="w-100 rounded mt-2" style="max-height:150px;background:#0f172a;" preload="metadata"></video>
              <?php endif; ?>
              <div class="form-text">Leave empty to keep the current <?= $mediaIsAudio ? 'audio' : 'video' ?>.</div>
              <?php if ($row): ?>
                <button class="btn btn-outline-danger btn-sm mt-1" type="submit"
                        form="b_delete_media"
                        onclick="return confirm('Remove this <?= $mediaIsAudio ? 'audio' : 'video' ?> from the article?');">
                  <i class="fa fa-trash me-1"></i>Remove <?= $mediaIsAudio ? 'audio' : 'video' ?>
                </button>
              <?php endif; ?>
            <?php else: ?>
              <div class="form-text">Choose one video OR one audio file for this article.</div>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <div class="col-12 col-md-4">
          <label class="form-label small fw-600" for="b_mt">Meta title (optional)</label>
          <input class="form-control form-control-sm" id="b_mt" name="meta_title" maxlength="255"
                 value="<?= e($row['meta_title'] ?? '') ?>">
          <label class="form-label small fw-600 mt-2" for="b_md">Meta description (optional)</label>
          <input class="form-control form-control-sm" id="b_md" name="meta_description" maxlength="500"
                 value="<?= e($row['meta_description'] ?? '') ?>">
        </div>

        <div class="col-12 col-md-6">
          <?php if ($isReviewer): ?>
            <label class="form-label small fw-600" for="b_publish">Visibility</label>
            <select class="form-select form-select-sm" id="b_publish" name="publish_status">
              <option value="published" <?= $defaultPublish === 'published' ? 'selected' : '' ?>>Publish on the public blog</option>
              <option value="draft" <?= $defaultPublish === 'draft' ? 'selected' : '' ?>>Save as draft (hidden)</option>
            </select>
            <div class="form-text">Publishing sets the article live immediately.</div>
          <?php else: ?>
            <label class="form-label small fw-600">Visibility</label>
            <input class="form-control form-control-sm" value="Submit for review" disabled>
            <div class="form-text">A reviewer publishes it after checking.</div>
          <?php endif; ?>
        </div>
      </div>
      <div class="d-flex flex-wrap gap-2 mt-3">
        <button class="btn btn-navy btn-sm" type="submit">
          <i class="fa fa-save me-1"></i><?= $row ? 'Save Changes' : ($isReviewer ? 'Publish Article' : 'Submit Article') ?>
        </button>
        <?php if ($row): ?><a href="<?= APP_URL ?>/modules/blog/index.php" class="btn btn-outline-secondary btn-sm">Cancel</a><?php endif; ?>
      </div>
    </form>

    <?php if ($row && $caps['media'] && !empty($row['media_path'])): ?>
      <form method="post" id="b_delete_media" action="<?= APP_URL ?>/modules/blog/index.php" class="d-none">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="delete_media">
        <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
      </form>
    <?php endif; ?>
  </div>
</div>

<div class="card card-shadow border-0">
  <div class="card-body p-0">
    <?php if (!$items): ?>
      <p class="text-gray text-center py-5 mb-0">No articles yet. Write your first one above.</p>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light"><tr>
            <th>Article</th><th>Program</th><th>Author</th>
            <th>Status</th><th style="width:250px;">Actions</th>
          </tr></thead>
          <tbody>
          <?php foreach ($items as $it):
            $st      = $it['approval_status'] ?? 'approved';
            $live    = ($it['status'] ?? '') === 'published';
            $map     = ['approved'=>'success','pending'=>'warning','rejected'=>'danger','draft'=>'secondary'];
            $mayEdit = contentCanEdit($u, $it);
            $itId    = (int)$it['id'];
            $itComments = $commentCounts[$itId] ?? 0;
          ?>
            <tr>
              <td>
                <div class="fw-600"><?= e($it['title']) ?></div>
                <div class="small text-gray"><?= e(mb_strimwidth((string)($it['excerpt'] ?? ''), 0, 80, '…')) ?></div>
                <div class="small mt-1">
                  <?php if (!empty($it['featured_image'])): ?>
                    <span class="badge bg-light text-dark border"><i class="fa fa-image me-1"></i>Photo</span>
                  <?php endif; ?>
                  <?php if (!empty($it['media_path'])): ?>
                    <?php $itMediaType = blogMediaMime((string)$it['media_path']) ?: (string)($it['media_type'] ?? ''); ?>
                    <span class="badge bg-light text-dark border"><i class="fa fa-<?= blogMediaIsAudio($itMediaType) ? 'file-audio' : 'video' ?> me-1"></i><?= blogMediaIsAudio($itMediaType) ? 'Audio' : 'Video' ?></span>
                  <?php endif; ?>
                  <span class="badge bg-<?= $live ? 'success' : 'secondary' ?>">
                    <?= $live ? 'Live on blog' : 'Draft' ?>
                  </span>
                  <?php if ($supportsComments && $itComments > 0): ?>
                    <a href="<?= APP_URL ?>/modules/blog/comments.php?post_id=<?= $itId ?>"
                       class="badge bg-light text-dark border text-decoration-none">
                      <i class="fa fa-comments me-1"></i><?= $itComments ?> comment<?= $itComments === 1 ? '' : 's' ?>
                    </a>
                  <?php endif; ?>
                </div>
              </td>
              <td class="small"><?= e($it['department_name'] ?? '—') ?></td>
              <td class="small"><?= e($it['first_name'] . ' ' . $it['last_name']) ?></td>
              <td><span class="badge bg-<?= $map[$st] ?? 'secondary' ?>"><?= e(ucfirst($st)) ?></span></td>
              <td>
                <div class="btn-group btn-group-sm">
                  <?php if ($mayEdit): ?>
                    <a href="?edit=<?= $itId ?>" class="btn btn-outline-primary" title="Edit"><i class="fa fa-pen"></i></a>
                    <form method="post" class="d-inline"
                          onsubmit="return confirm('<?= $live ? 'Move this article to draft? It will disappear from the public blog.' : 'Publish this article on the public blog?' ?>');">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="set_status">
                      <input type="hidden" name="id" value="<?= $itId ?>">
                      <input type="hidden" name="status" value="<?= $live ? 'draft' : 'published' ?>">
                      <button class="btn <?= $live ? 'btn-outline-secondary' : 'btn-success' ?>" type="submit"
                              title="<?= $live ? 'Move to draft (remove from public blog)' : 'Publish now' ?>">
                        <i class="fa <?= $live ? 'fa-eye-slash' : 'fa-paper-plane' ?>"></i>
                      </button>
                    </form>
                    <?php if (!empty($it['media_path']) && $caps['media']): ?>
                      <?php $itMediaType2 = blogMediaMime((string)$it['media_path']) ?: (string)($it['media_type'] ?? ''); ?>
                      <form method="post" class="d-inline"
                            onsubmit="return confirm('Remove the <?= blogMediaIsAudio($itMediaType2) ? 'audio' : 'media' ?> from this article?');">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete_media">
                        <input type="hidden" name="id" value="<?= $itId ?>">
                        <button class="btn btn-outline-danger" type="submit"
                                title="Remove <?= blogMediaIsAudio($itMediaType2) ? 'audio' : 'media' ?>"><i class="fa fa-<?= blogMediaIsAudio($itMediaType2) ? 'file-audio' : 'video-slash' ?>"></i></button>
                      </form>
                    <?php endif; ?>
                    <form method="post" class="d-inline"
                          onsubmit="return confirm('Permanently delete &quot;<?= e(addslashes($it['title'])) ?>&quot;? This cannot be undone.');">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?= $itId ?>">
                      <button class="btn btn-outline-danger" type="submit" title="Delete permanently"><i class="fa fa-trash"></i></button>
                    </form>
                  <?php endif; ?>
                  <?php if ($isReviewer && $caps['approval'] && $st !== 'approved'): ?>
                    <form method="post" class="d-inline">
                      <?= csrfField() ?><input type="hidden" name="action" value="review"><input type="hidden" name="id" value="<?= $itId ?>"><input type="hidden" name="verdict" value="approved">
                      <button class="btn btn-outline-success" type="submit" title="Approve and publish"><i class="fa fa-check"></i></button>
                    </form>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>
