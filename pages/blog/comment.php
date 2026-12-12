<?php
/**
 * pages/blog/comment.php — accept a visitor or member comment on a blog article
 *
 * Comments are shown immediately ("visible"). Staff can hide/delete them from
 * modules/blog/comments.php. Every write is CSRF-protected, rate-limited and
 * validated server-side; the article must be publicly visible.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();

$slug     = sanitize((string)($_POST['slug'] ?? $_GET['slug'] ?? ''));
$back     = APP_URL . '/pages/blog/index.php' . ($slug !== '' ? '?slug=' . rawurlencode($slug) : '') . '#comments';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($back);
}

// Friendly CSRF check (verifyCsrf() would show a bare 403 on an expired form).
$token = (string)($_POST['csrf_token'] ?? '');
if (!hash_equals((string)($_SESSION['csrf_token'] ?? ''), $token)) {
    flash('error', 'Your session expired. Please reload the page and post your comment again.');
    redirect($back);
}

// Honeypot: a real visitor never fills this hidden field.
if (trim((string)($_POST['website'] ?? '')) !== '') {
    flash('success', 'Thank you — your comment has been received.');
    redirect($back);
}

$parentId = (int)($_POST['parent_id'] ?? 0);
$body     = sanitize((string)($_POST['body'] ?? ''));
$name     = sanitize((string)($_POST['author_name'] ?? ''));
$email    = strtolower(trim((string)($_POST['author_email'] ?? '')));

if ($slug === '') {
    flash('error', 'That article could not be found.');
    redirect(APP_URL . '/pages/blog/index.php');
}

if (!ensureBlogCommentsSchema()) {
    flash('error', 'Comments are temporarily unavailable. Please try again later.');
    redirect($back);
}

// ── The article must be publicly visible ───────────────────
$post = null;
try {
    $where = "p.slug = ? AND p.status = 'published'";
    if (tableHasColumn('blog_posts', 'approval_status')) {
        $where .= " AND p.approval_status = 'approved'";
    }
    $stmt = db()->prepare("SELECT p.id, p.slug, p.title, p.author_id, p.department_id
                           FROM blog_posts p WHERE $where LIMIT 1");
    $stmt->execute([$slug]);
    $post = $stmt->fetch() ?: null;
} catch (Throwable $e) {
    error_log('blog comment post lookup: ' . $e->getMessage());
    $post = null;
}
if (!$post) {
    flash('error', 'That article is not available for comments.');
    redirect(APP_URL . '/pages/blog/index.php');
}

$back = APP_URL . '/pages/blog/index.php?slug=' . rawurlencode((string)$post['slug']) . '#comments';

// ── Validate the message ───────────────────────────────────
$bodyLen = mb_strlen($body);
if ($bodyLen < 2) {
    flash('error', 'Please write your comment before posting.');
    redirect($back);
}
if ($bodyLen > 3000) {
    flash('error', 'Your comment is too long (maximum 3000 characters).');
    redirect($back);
}

$user = isLoggedIn() ? currentUser() : null;
if ($user) {
    $name  = trim((string)$user['first_name'] . ' ' . (string)$user['last_name']);
    $email = ''; // never store a member's email on a public comment
} else {
    if (mb_strlen($name) < 2) {
        flash('error', 'Please tell us your name (at least 2 characters).');
        redirect($back);
    }
    if (mb_strlen($name) > 80) {
        $name = mb_substr($name, 0, 80);
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash('error', 'That email address does not look valid. You can also leave it empty.');
        redirect($back);
    }
    if (mb_strlen($email) > 190) {
        $email = mb_substr($email, 0, 190);
    }
}
if ($name === '') $name = 'Visitor';

// ── Rate limiting: one comment / 20 s per session, 6 / 10 min per network ──
$now = time();
if (!empty($_SESSION['blog_comment_last']) && ($now - (int)$_SESSION['blog_comment_last']) < 20) {
    flash('error', 'Please wait a few seconds before posting another comment.');
    redirect($back);
}
try {
    $stmt = db()->prepare('SELECT COUNT(*) FROM blog_comments
                           WHERE ip_hash = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)');
    $stmt->execute([blogCommentIpHash()]);
    if ((int)$stmt->fetchColumn() >= 6) {
        flash('error', 'You have posted several comments already. Please wait a little before trying again.');
        redirect($back);
    }
} catch (Throwable $e) {
    // never block a legitimate comment because the limiter failed
}

// ── The parent (if any) must belong to this article ────────
$parentRow = null;
if ($parentId > 0) {
    try {
        $stmt = db()->prepare("SELECT id FROM blog_comments
                               WHERE id = ? AND post_id = ? AND status = 'visible' LIMIT 1");
        $stmt->execute([$parentId, (int)$post['id']]);
        $parentRow = $stmt->fetch() ?: null;
    } catch (Throwable $e) {
        $parentRow = null;
    }
    if (!$parentRow) {
        flash('error', 'The comment you are replying to no longer exists.');
        redirect($back);
    }
}

// ── Save ──────────────────────────────────────────────────
$newId = 0;
try {
    db()->prepare('INSERT INTO blog_comments
                    (post_id, user_id, parent_id, author_name, author_email, body, status, ip_hash)
                   VALUES (?,?,?,?,?,?,?,?)')
        ->execute([
            (int)$post['id'],
            $user ? (int)$user['id'] : null,
            $parentRow ? (int)$parentRow['id'] : null,
            $name,
            $email !== '' ? $email : null,
            $body,
            'visible',
            blogCommentIpHash(),
        ]);
    $newId = (int)db()->lastInsertId();
} catch (Throwable $e) {
    error_log('blog comment insert: ' . $e->getMessage());
    flash('error', 'We could not save your comment just now. Please try again.');
    redirect($back);
}

$_SESSION['blog_comment_last'] = $now;

if ($user) {
    try { logActivity('blog_comment', 'Commented on article: ' . $post['title'], (int)$user['id']); } catch (Throwable $e) {}
}

flash('success', $parentRow ? 'Your reply has been posted.' : 'Your comment has been posted. Thank you!');
redirect(APP_URL . '/pages/blog/index.php?slug=' . rawurlencode((string)$post['slug'])
       . '#comment-' . $newId);
