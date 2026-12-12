<?php
/**
 * modules/blog/comments.php — Blog comment moderation for staff
 *
 * Visible to the same roles that author blog content: super admin, director,
 * dept manager, facilitator and mentor. A facilitator only sees comments on
 * articles they wrote or on articles inside their own program; reviewers see
 * everything.
 *
 * Staff can:
 *   • read every comment (including hidden ones),
 *   • reply publicly (the reply carries the staff role badge),
 *   • hide a comment (it disappears from the public blog but is kept here),
 *   • show a hidden comment again,
 *   • delete a comment and its replies permanently.
 *
 * Authorization is enforced SERVER-SIDE on every POST, never by hiding buttons.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = contentRequireAuthor();
$dashTitle = 'Blog Comments';

if (!ensureBlogCommentsSchema()) {
    include __DIR__ . '/../../includes/dash_header.php';
    ?>
    <div class="alert alert-warning">
      <i class="fa fa-triangle-exclamation me-1"></i>
      The comments table could not be created on this hosting, so blog comments are unavailable.
      The blog itself keeps working normally.
    </div>
    <?php
    include __DIR__ . '/../../includes/dash_footer.php';
    exit;
}

$facDept = contentFacilitatorDepartment($u);

// ── Scope: a facilitator never sees comments outside their program ──
$scopeSql    = '';
$scopeParams = [];
if ($facDept !== null) {
    if (tableHasColumn('blog_posts', 'department_id')) {
        $scopeSql = ' AND (p.author_id = ? OR p.department_id = ?)';
        $scopeParams = [(int)$u['id'], $facDept];
    } else {
        $scopeSql = ' AND p.author_id = ?';
        $scopeParams = [(int)$u['id']];
    }
}

/** Load one comment + its article, respecting the facilitator scope. */
function blogCommentTarget(int $id, string $scopeSql, array $scopeParams): ?array {
    if ($id <= 0) return null;
    $approvalSelect = tableHasColumn('blog_posts', 'approval_status')
        ? ', p.approval_status AS post_approval' : ', NULL AS post_approval';
    try {
        $stmt = db()->prepare('SELECT c.*, p.title AS post_title, p.slug AS post_slug,
                                      p.author_id, p.department_id, p.status AS post_status'
                                      . $approvalSelect . '
                               FROM blog_comments c
                               JOIN blog_posts p ON p.id = c.post_id
                               WHERE c.id = ?' . $scopeSql . ' LIMIT 1');
        $stmt->execute(array_merge([$id], $scopeParams));
        return $stmt->fetch() ?: null;
    } catch (Throwable $e) {
        error_log('blog comment target: ' . $e->getMessage());
        return null;
    }
}

$statusFilter = (string)($_REQUEST['status_filter'] ?? 'all');
if (!in_array($statusFilter, ['all','visible','hidden'], true)) $statusFilter = 'all';
$postFilter = (int)($_REQUEST['post_id'] ?? 0);
$search     = trim((string)($_REQUEST['q'] ?? ''));

/** Build the current screen URL (used after every action). */
function blogCommentsUrl(int $postId, string $status, string $search): string {
    $qs = [];
    if ($postId > 0)       $qs['post_id'] = $postId;
    if ($status !== 'all') $qs['status_filter'] = $status;
    if ($search !== '')    $qs['q'] = $search;
    return APP_URL . '/modules/blog/comments.php' . ($qs ? '?' . http_build_query($qs) : '');
}
$returnUrl = blogCommentsUrl($postFilter, $statusFilter, $search);

// ── POST actions ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);
    $target = blogCommentTarget($id, $scopeSql, $scopeParams);

    if (!$target || !blogCommentCanModerate($u, $target)) {
        flash('error', 'You are not allowed to manage that comment.');
        redirect($returnUrl);
    }

    if ($action === 'moderate') {
        $verdict = (string)($_POST['verdict'] ?? '');
        try {
            if ($verdict === 'hide' || $verdict === 'show') {
                $status = $verdict === 'hide' ? 'hidden' : 'visible';
                db()->prepare('UPDATE blog_comments SET status = ? WHERE id = ?')->execute([$status, $id]);
                logActivity('blog_comment_moderate', ucfirst($verdict) . ' blog comment #' . $id, (int)$u['id']);
                flash('success', $verdict === 'hide'
                    ? 'Comment hidden. It no longer appears on the public blog.'
                    : 'Comment is visible on the public blog again.');
            } elseif ($verdict === 'delete') {
                db()->prepare('DELETE FROM blog_comments WHERE parent_id = ?')->execute([$id]);
                db()->prepare('DELETE FROM blog_comments WHERE id = ?')->execute([$id]);
                logActivity('blog_comment_delete', 'Deleted blog comment #' . $id, (int)$u['id']);
                flash('success', 'Comment deleted.');
            } else {
                flash('error', 'Unknown action.');
            }
        } catch (Throwable $e) {
            error_log('blog comment moderate: ' . $e->getMessage());
            flash('error', 'The comment could not be updated. Please try again.');
        }
        redirect($returnUrl);
    }

    if ($action === 'reply') {
        $body = sanitize((string)($_POST['body'] ?? ''));
        if (mb_strlen($body) < 2) {
            flash('error', 'Please write a reply before posting.');
            redirect($returnUrl);
        }
        if (mb_strlen($body) > 3000) {
            flash('error', 'The reply is too long (maximum 3000 characters).');
            redirect($returnUrl);
        }
        // Reply one level deep: replying to a reply attaches to the same thread.
        $parentId = (int)($target['parent_id'] ?? 0) > 0 ? (int)$target['parent_id'] : (int)$target['id'];
        $staffName = trim((string)$u['first_name'] . ' ' . (string)$u['last_name']);
        try {
            db()->prepare('INSERT INTO blog_comments
                            (post_id, user_id, parent_id, author_name, author_email, body, status, ip_hash)
                           VALUES (?,?,?,?,?,?,?,?)')
                ->execute([(int)$target['post_id'], (int)$u['id'], $parentId,
                           $staffName, null, $body, 'visible', blogCommentIpHash()]);
            logActivity('blog_comment_reply', 'Replied to blog comment #' . $id, (int)$u['id']);
            flash('success', 'Your reply is now visible on the article.');
        } catch (Throwable $e) {
            error_log('blog comment reply: ' . $e->getMessage());
            flash('error', 'Your reply could not be saved. Please try again.');
        }
        redirect($returnUrl);
    }

    flash('error', 'Unknown action.');
    redirect($returnUrl);
}

// ── Counts ─────────────────────────────────────────────────
$counts = ['all' => 0, 'visible' => 0, 'hidden' => 0];
try {
    $stmt = db()->prepare("SELECT c.status, COUNT(*) AS total
                           FROM blog_comments c JOIN blog_posts p ON p.id = c.post_id
                           WHERE 1=1 $scopeSql GROUP BY c.status");
    $stmt->execute($scopeParams);
    foreach ($stmt->fetchAll() as $r) {
        $n = (int)$r['total'];
        $counts['all'] += $n;
        if (($r['status'] ?? '') === 'hidden') $counts['hidden'] += $n;
        else $counts['visible'] += $n;
    }
} catch (Throwable $e) {}

// ── Filters + list ─────────────────────────────────────────
$where  = ['1=1'];
$params = $scopeParams;

if ($statusFilter !== 'all') {
    $where[] = 'c.status = ?';
    $params[] = $statusFilter;
}
if ($postFilter > 0) {
    $where[] = 'c.post_id = ?';
    $params[] = $postFilter;
}
if ($search !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
    $where[] = '(c.author_name LIKE ? OR c.body LIKE ? OR p.title LIKE ?)';
    $params[] = $like; $params[] = $like; $params[] = $like;
}

$comments = [];
$approvalSelect = tableHasColumn('blog_posts', 'approval_status')
    ? ', p.approval_status AS post_approval' : ', NULL AS post_approval';
try {
    $sql = "SELECT c.*, p.title AS post_title, p.slug AS post_slug, p.status AS post_status,
                   p.department_id"
                   . $approvalSelect . ",
                   u.first_name AS staff_first, u.last_name AS staff_last, r.slug AS staff_role
            FROM blog_comments c
            JOIN blog_posts p ON p.id = c.post_id
            LEFT JOIN users u ON u.id = c.user_id
            LEFT JOIN roles r ON r.id = u.role_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY c.created_at DESC, c.id DESC LIMIT 300";
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $comments = $stmt->fetchAll();
} catch (Throwable $e) {
    error_log('blog comments list: ' . $e->getMessage());
    $comments = [];
}

// Articles for the filter dropdown (within the facilitator's scope).
$postOptions = [];
try {
    $stmt = db()->prepare("SELECT p.id, p.title FROM blog_posts p
                           WHERE 1=1 " . str_replace('p.', 'p.', $scopeSql) . "
                           ORDER BY p.created_at DESC LIMIT 300");
    $stmt->execute($scopeParams);
    $postOptions = $stmt->fetchAll();
} catch (Throwable $e) {}

$staffRoles = ['super_admin','director','dept_manager','facilitator','mentor'];

include __DIR__ . '/../../includes/dash_header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-comments me-2"></i>Blog Comments</h6>
    <p class="text-gray mb-0 small">
      <?= $counts['all'] ?> comment<?= $counts['all'] === 1 ? '' : 's' ?> in total —
      <?= $counts['visible'] ?> visible, <?= $counts['hidden'] ?> hidden.
      <?= $facDept !== null ? 'Showing comments on your program’s articles only.' : 'You can moderate comments on every article.' ?>
    </p>
  </div>
  <div class="d-flex flex-wrap gap-2">
    <a href="<?= APP_URL ?>/modules/blog/index.php" class="btn btn-outline-secondary btn-sm"><i class="fa fa-newspaper me-1"></i>Manage Blog</a>
    <a href="<?= APP_URL ?>/pages/blog/index.php" class="btn btn-outline-navy btn-sm"><i class="fa fa-eye me-1"></i>Public Blog</a>
  </div>
</div>

<div class="card card-shadow border-0 mb-4">
  <div class="card-body">
    <form method="get" action="<?= APP_URL ?>/modules/blog/comments.php" class="row g-2 align-items-end">
      <div class="col-12 col-md-4">
        <label class="form-label small fw-600" for="f_post">Article</label>
        <select class="form-select form-select-sm" id="f_post" name="post_id">
          <option value="0">All articles</option>
          <?php foreach ($postOptions as $po): ?>
            <option value="<?= (int)$po['id'] ?>" <?= $postFilter === (int)$po['id'] ? 'selected' : '' ?>><?= e((string)$po['title']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-6 col-md-2">
        <label class="form-label small fw-600" for="f_status">Status</label>
        <select class="form-select form-select-sm" id="f_status" name="status_filter">
          <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All (<?= $counts['all'] ?>)</option>
          <option value="visible" <?= $statusFilter === 'visible' ? 'selected' : '' ?>>Visible (<?= $counts['visible'] ?>)</option>
          <option value="hidden" <?= $statusFilter === 'hidden' ? 'selected' : '' ?>>Hidden (<?= $counts['hidden'] ?>)</option>
        </select>
      </div>
      <div class="col-6 col-md-4">
        <label class="form-label small fw-600" for="f_q">Search</label>
        <input class="form-control form-control-sm" id="f_q" name="q" value="<?= e($search) ?>" placeholder="Name, comment or article…">
      </div>
      <div class="col-12 col-md-2 d-flex gap-2">
        <button class="btn btn-navy btn-sm w-100" type="submit"><i class="fa fa-filter me-1"></i>Filter</button>
        <a href="<?= APP_URL ?>/modules/blog/comments.php" class="btn btn-outline-secondary btn-sm" title="Clear filters"><i class="fa fa-rotate-left"></i></a>
      </div>
    </form>
  </div>
</div>

<?php if (!$comments): ?>
  <div class="alert alert-info"><i class="fa fa-circle-info me-1"></i>No comments match this filter yet.</div>
<?php else: ?>
  <?php foreach ($comments as $c):
      $cId        = (int)$c['id'];
      $isHidden   = ($c['status'] ?? 'visible') === 'hidden';
      $staffName  = trim((string)($c['staff_first'] ?? '') . ' ' . (string)($c['staff_last'] ?? ''));
      $display    = $staffName !== '' ? $staffName : (string)$c['author_name'];
      $role       = (string)($c['staff_role'] ?? '');
      $isStaff    = $role !== '' && in_array($role, $staffRoles, true);
      $isReply    = (int)($c['parent_id'] ?? 0) > 0;
      $articleUrl = APP_URL . '/pages/blog/index.php?slug=' . rawurlencode((string)$c['post_slug']) . '#comment-' . $cId;
  ?>
    <div class="card card-shadow border-0 mb-3 <?= $isHidden ? 'opacity-75' : '' ?>">
      <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between gap-2">
          <div class="small">
            <span class="fw-600 text-navy"><?= e($display) ?></span>
            <?php if ($isStaff): ?><span class="badge bg-navy text-capitalize ms-1"><?= e(str_replace('_', ' ', $role)) ?></span><?php endif; ?>
            <?php if ($isReply): ?><span class="badge bg-light text-dark border ms-1"><i class="fa fa-reply me-1"></i>Reply</span><?php endif; ?>
            <span class="text-gray">on</span>
            <a href="<?= e($articleUrl) ?>" class="fw-600 text-navy text-decoration-none"><?= e((string)$c['post_title']) ?></a>
          </div>
          <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="badge bg-<?= $isHidden ? 'secondary' : 'success' ?>"><?= $isHidden ? 'Hidden' : 'Visible' ?></span>
            <span class="small text-muted text-nowrap"><?= formatDateTime((string)$c['created_at']) ?></span>
          </div>
        </div>

        <?php if ((string)($c['post_status'] ?? '') !== 'published'): ?>
          <div class="small text-warning mt-1"><i class="fa fa-eye-slash me-1"></i>This article is not published, so the comment is not public.</div>
        <?php endif; ?>

        <div class="mt-2"><?= nl2br(e((string)$c['body'])) ?></div>
        <?php if (!empty($c['author_email'])): ?>
          <div class="small text-gray mt-1"><i class="fa fa-envelope me-1"></i><?= e((string)$c['author_email']) ?></div>
        <?php endif; ?>

        <div class="d-flex flex-wrap gap-2 mt-3">
          <form method="post" class="d-inline">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="moderate">
            <input type="hidden" name="id" value="<?= $cId ?>">
            <input type="hidden" name="verdict" value="<?= $isHidden ? 'show' : 'hide' ?>">
            <button class="btn btn-sm btn-outline-<?= $isHidden ? 'success' : 'secondary' ?>" type="submit">
              <i class="fa fa-<?= $isHidden ? 'eye' : 'eye-slash' ?> me-1"></i><?= $isHidden ? 'Show on blog' : 'Hide from blog' ?>
            </button>
          </form>
          <form method="post" class="d-inline"
                onsubmit="return confirm('Delete this comment and its replies permanently?');">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="moderate">
            <input type="hidden" name="id" value="<?= $cId ?>">
            <input type="hidden" name="verdict" value="delete">
            <button class="btn btn-sm btn-outline-danger" type="submit"><i class="fa fa-trash me-1"></i>Delete</button>
          </form>
          <a class="btn btn-sm btn-outline-navy" href="<?= e($articleUrl) ?>" target="_blank" rel="noopener">
            <i class="fa fa-arrow-up-right-from-square me-1"></i>View on article
          </a>
          <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse"
                  data-bs-target="#reply-<?= $cId ?>" aria-expanded="false" aria-controls="reply-<?= $cId ?>">
            <i class="fa fa-reply me-1"></i>Reply
          </button>
        </div>

        <div class="collapse mt-3" id="reply-<?= $cId ?>">
          <form method="post" action="<?= APP_URL ?>/modules/blog/comments.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="reply">
            <input type="hidden" name="id" value="<?= $cId ?>">
            <textarea class="form-control form-control-sm" name="body" rows="2" maxlength="3000" required
                      placeholder="Write a public reply as <?= e(trim((string)$u['first_name'] . ' ' . (string)$u['last_name'])) ?>…"></textarea>
            <button class="btn btn-navy btn-sm mt-2" type="submit"><i class="fa fa-paper-plane me-1"></i>Post reply</button>
          </form>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
  <p class="small text-gray">Showing the most recent <?= count($comments) ?> comment<?= count($comments) === 1 ? '' : 's' ?> (maximum 300). Use the filters to narrow the list.</p>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>
