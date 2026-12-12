<?php
/**
 * pages/blog/index.php - YMDEP Blog
 *
 * Public blog: article list, single article (photo / video / audio) and the
 * visitor comment thread. Comments are stored in `blog_comments` and are shown
 * immediately; admin / mentor / facilitator staff can hide or delete them from
 * modules/blog/comments.php.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
$pageTitle       = 'Blog';
$pageDescription = 'Insights, stories and tips from the YEI community on digital, mental health and financial literacy.';
$pagePillar      = '';

$slug    = sanitize($_GET['slug'] ?? '');
$cat     = sanitize($_GET['category'] ?? '');
// Set only when the database could not be reached, so the page can explain
// itself instead of showing a misleading "no articles yet".
$blogError = false;

// Add the approval/media columns if this installation predates the content
// review + media workflow, so the public blog can never break before a manual
// import. The function is a no-op after the first successful run.
ensureContentApprovalColumns();
ensureBlogEventDateColumn();
$commentsEnabled = ensureBlogCommentsSchema();

$hasApproval = tableHasColumn('blog_posts', 'approval_status');
$hasViews    = tableHasColumn('blog_posts', 'views');
$hasPublished= tableHasColumn('blog_posts', 'published_at');

$baseWhere = "p.status = 'published'";
if ($hasApproval) $baseWhere .= " AND p.approval_status = 'approved'";

$post           = null;
$posts          = [];
$postComments   = [];
$commentCount   = 0;

if ($slug) {
    // Only APPROVED articles are reachable on the public blog.
    // Wrapped so a database hiccup can never surface as a bare HTTP 500.
    try {
        $sql = "SELECT p.*, u.first_name, u.last_name, r.slug AS author_role
                FROM blog_posts p
                JOIN users u ON u.id = p.author_id
                LEFT JOIN roles r ON r.id = u.role_id
                WHERE p.slug = ? AND $baseWhere LIMIT 1";
        $stmt = db()->prepare($sql);
        $stmt->execute([$slug]);
        $post = $stmt->fetch() ?: null;
        if ($post) {
            if ($hasViews) {
                try { db()->prepare('UPDATE blog_posts SET views = views + 1 WHERE id = ?')->execute([$post['id']]); }
                catch (Throwable $e) { /* view counter must never break the article */ }
                $post['views'] = (int)($post['views'] ?? 0) + 1;
            }
            $pageTitle = (string)($post['meta_title'] ?: $post['title']);
            $desc = (string)($post['meta_description'] ?: ($post['excerpt'] ?? ''));
            $pageDescription = $desc !== '' ? $desc : $pageDescription;

            if ($commentsEnabled) {
                try {
                    $cs = db()->prepare("SELECT c.*, u.first_name, u.last_name, r.slug AS author_role
                                         FROM blog_comments c
                                         LEFT JOIN users u ON u.id = c.user_id
                                         LEFT JOIN roles r ON r.id = u.role_id
                                         WHERE c.post_id = ? AND c.status = 'visible'
                                         ORDER BY c.created_at ASC, c.id ASC LIMIT 500");
                    $cs->execute([(int)$post['id']]);
                    $postComments = $cs->fetchAll();
                    $commentCount = count($postComments);
                } catch (Throwable $e) {
                    error_log('YMDEP blog comments load: ' . $e->getMessage());
                    $postComments = [];
                    $commentCount = 0;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('YMDEP blog single-post error: ' . $e->getMessage());
        $post = null;
        $blogError = true;
    }
} else {
    $where  = $baseWhere;
    $params = [];
    if (in_array($cat, ['digital_literacy','mental_health','financial_literacy','general'], true)) {
        $where .= ' AND p.pillar = ?'; $params[] = $cat;
    }
    $order = $hasPublished ? 'p.published_at IS NULL, p.published_at DESC, p.id DESC' : 'p.id DESC';
    try {
        $stmt = db()->prepare("SELECT p.*, u.first_name, u.last_name FROM blog_posts p JOIN users u ON u.id = p.author_id WHERE $where ORDER BY $order LIMIT 12");
        $stmt->execute($params);
        $posts = $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log('YMDEP blog list error: ' . $e->getMessage());
        $posts = [];
        $blogError = true;
    }
}

/** Split visible comments into top-level threads and replies. */
$commentTree    = [];
$commentReplies = [];
foreach ($postComments as $c) {
    $parent = (int)($c['parent_id'] ?? 0);
    if ($parent > 0) {
        $commentReplies[$parent][] = $c;
    } else {
        $commentTree[] = $c;
    }
}

/** Display name for a comment (registered users win over the stored name). */
function blogCommentName(array $c): string {
    $name = trim((string)($c['first_name'] ?? '') . ' ' . (string)($c['last_name'] ?? ''));
    if ($name === '') $name = trim((string)($c['author_name'] ?? ''));
    return $name !== '' ? $name : 'Visitor';
}

function blogCommentInitial(array $c): string {
    return mb_strtoupper(mb_substr(blogCommentName($c), 0, 1));
}

$staffRoles = ['super_admin','director','dept_manager','facilitator','mentor'];
?>
<?php include __DIR__ . '/../../includes/header.php'; ?>

<section class="page-header">
  <div class="container">
    <nav aria-label="breadcrumb"><ol class="breadcrumb">
      <li class="breadcrumb-item"><a href="<?= APP_URL ?>/">Home</a></li>
      <li class="breadcrumb-item active">Blog</li>
    </ol></nav>
    <h1><?= $post ? 'Latest Article' : 'YEI Blog' ?></h1>
    <p class="mb-0" style="color:rgba(255,255,255,.85);"><?= $post ? '' : 'Insights, stories and resources from our community.' ?></p>
  </div>
</section>

<style>
/* Blog article + comments — scoped classes so nothing else on the site changes. */
.blog-content { font-size: 1.03rem; line-height: 1.85; color: #26344d; overflow-wrap: break-word; }
.blog-content p { margin-bottom: 1rem; }
.blog-content img { max-width: 100%; height: auto; border-radius: .5rem; }
.blog-content h2, .blog-content h3 { color: var(--navy, #1F3864); margin: 1.6rem 0 .75rem; }
.blog-lead { font-size: 1.12rem; line-height: 1.7; color: #44506a; border-left: 4px solid var(--gold, #C9971A);
  background: #fbf7ec; padding: .9rem 1.1rem; border-radius: .5rem; margin-bottom: 1.5rem; }
.blog-media-wrap { background:#0f172a; border-radius:.75rem; overflow:hidden; }
.blog-media-wrap video, .blog-media-wrap audio { display:block; width:100%; }
.blog-gallery-grid { display:grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: .9rem; }
.blog-gallery-item { margin:0; background:#fff; border:1px solid var(--border, #e5e7eb); border-radius:.6rem;
  overflow:hidden; height:100%; }
.blog-gallery-item a { display:block; background:#eef1f6; }
.blog-gallery-item img { width:100%; height:180px; object-fit:cover; display:block; transition:transform .25s; }
.blog-gallery-item a:hover img { transform:scale(1.03); }
.blog-gallery-item figcaption { padding:.55rem .7rem; font-size:.82rem; color:#5b6577; }
.blog-card .card-body { display:flex; flex-direction:column; }
.blog-card-img { height:200px; object-fit:cover; }
.blog-card-title { font-size:1.02rem; line-height:1.4; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; min-height:2.8em; }
.blog-card-excerpt { font-size:.875rem; color:#5b6577; display:-webkit-box; -webkit-line-clamp:3; -webkit-box-orient:vertical; overflow:hidden; min-height:4.1em; }
.blog-card-foot { margin-top:auto; }
@media (max-width:575.98px){ .blog-gallery-item img{ height:210px; } }
.blog-comment { display:flex; gap:.85rem; padding:1rem 0; border-bottom:1px solid var(--border, #e5e7eb); }
.blog-comment:last-child { border-bottom:0; }
.blog-comment-avatar { width:42px; height:42px; border-radius:50%; background:var(--navy,#1F3864); color:#fff;
  display:flex; align-items:center; justify-content:center; font-weight:700; flex:0 0 42px; }
.blog-comment-body { min-width:0; flex:1; }
.blog-comment-meta { font-size:.83rem; color:#6b7280; }
.blog-comment-reply { margin-left:3.2rem; }
.comment-role-badge { font-size:.68rem; text-transform:capitalize; }
@media (max-width:575.98px){ .blog-comment-reply{ margin-left:1.2rem; } }
</style>

<section class="section pt-2">
  <div class="container">
    <?php if ($post): ?>
      <!-- Single post -->
      <div class="row justify-content-center">
        <div class="col-lg-9">
          <div class="form-card">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
              <span class="badge <?= pillarBadgeClass($post['pillar']) ?>"><?= pillarLabel($post['pillar']) ?></span>
              <?php $eventDateLong = formatEventDate((string)($post['event_date'] ?? '')); ?>
              <?php if ($eventDateLong !== ''): ?>
                <span class="badge" style="background:var(--gold,#C9971A);color:var(--navy,#1F3864);">
                  <i class="fa fa-calendar-check me-1"></i>Event: <?= e($eventDateLong) ?>
                </span>
              <?php endif; ?>
            </div>
            <h1 class="section-title"><?= e((string)$post['title']) ?></h1>
            <div class="small text-gray mb-4">
              <i class="fa fa-user me-1"></i><?= e(trim((string)($post['first_name'] ?? '') . ' ' . (string)($post['last_name'] ?? ''))) ?>
              <?php if (!empty($post['author_role']) && in_array($post['author_role'], $staffRoles, true)): ?>
                <span class="badge bg-light text-dark border comment-role-badge ms-1"><?= e(str_replace('_', ' ', (string)$post['author_role'])) ?></span>
              <?php endif; ?>
              <span class="mx-2">•</span><i class="fa fa-calendar me-1"></i>Published <?= formatDate((string)($post['published_at'] ?? $post['created_at'] ?? 'now')) ?>
              <?php if ($hasViews): ?>
                <span class="mx-2">•</span><?= (int)($post['views'] ?? 0) ?> view<?= (int)($post['views'] ?? 0) === 1 ? '' : 's' ?>
              <?php endif; ?>
              <?php if ($commentsEnabled): ?>
                <span class="mx-2">•</span><a href="#comments" class="text-gray text-decoration-none"><i class="fa fa-comments me-1"></i><?= (int)$commentCount ?> comment<?= $commentCount === 1 ? '' : 's' ?></a>
              <?php endif; ?>
            </div>

            <?php $postImgUrl = uploadedMediaUrl($post['featured_image'] ?? null, 'blog'); ?>
            <?php if ($postImgUrl !== ''): ?>
              <img src="<?= e($postImgUrl) ?>" alt="<?= e((string)$post['title']) ?>" class="img-fluid rounded-3 mb-4 w-100" style="max-height:380px;object-fit:cover;" loading="lazy">
            <?php endif; ?>

            <?php if (trim((string)($post['excerpt'] ?? '')) !== ''): ?>
              <p class="blog-lead"><?= e(trim(strip_tags((string)$post['excerpt']))) ?></p>
            <?php endif; ?>

            <?php
            /* An attached video or audio appears on the article. */
            $postMediaUrl  = '';
            $postMediaType = '';
            if (!empty($post['media_path'])) {
                $postMediaUrl  = uploadedMediaUrl($post['media_path'], 'blog');
                $postMediaType = blogMediaMime((string)$post['media_path']);
                if ($postMediaType === '' && !empty($post['media_type'])) {
                    $postMediaType = (string)$post['media_type'];
                }
            }
            $postMediaIsAudio = blogMediaIsAudio($postMediaType);
            ?>
            <?php if ($postMediaUrl !== ''): ?>
              <div class="blog-media-wrap mb-4">
                <?php if ($postMediaIsAudio): ?>
                  <audio controls preload="metadata" playsinline style="max-height:80px;">
                    <source src="<?= e($postMediaUrl) ?>" type="<?= e($postMediaType) ?>">
                    Your browser does not support this audio format.
                    <a href="<?= e($postMediaUrl) ?>" download>Download the audio</a>
                  </audio>
                <?php else: ?>
                  <video controls preload="metadata" playsinline
                         <?= $postImgUrl !== '' ? 'poster="' . e($postImgUrl) . '"' : '' ?>
                         style="max-height:460px;background:#0f172a;">
                    <source src="<?= e($postMediaUrl) ?>" type="<?= e($postMediaType) ?>">
                    Your browser does not support this video format.
                    <a href="<?= e($postMediaUrl) ?>" download>Download the video</a>
                  </video>
                <?php endif; ?>
              </div>
            <?php endif; ?>

            <div class="blog-content"><?= renderRichHtml((string)$post['content']) ?></div>

            <?php
            /* Attached gallery images. Query with the real sort_order column and
               resolve every stored path shape through uploadedMediaUrl(). */
            $postGallery = [];
            try {
                $gStmt = db()->prepare('SELECT file_path, file_name, caption FROM blog_gallery_images
                                        WHERE post_id = ? AND file_path IS NOT NULL AND file_path <> ""
                                        ORDER BY sort_order ASC, id ASC');
                $gStmt->execute([(int)$post['id']]);
                $postGallery = $gStmt->fetchAll();
            } catch (Throwable $e) {
                $postGallery = []; // gallery table may be absent on older installations
            }
            ?>
            <?php if ($postGallery): ?>
              <section class="blog-gallery mt-4" aria-label="Article photo gallery">
                <h2 class="h5 fw-700 mb-3" style="color:var(--navy);"><i class="fa fa-images me-2"></i>Photo Gallery</h2>
                <div class="blog-gallery-grid">
                  <?php foreach ($postGallery as $img):
                    $gUrl = uploadedMediaUrl($img['file_path'] ?? null, 'blog');
                    if ($gUrl === '') continue;
                    $gCaption = trim((string)($img['caption'] ?? ''));
                    $gAlt     = $gCaption !== '' ? $gCaption : (string)($img['file_name'] ?? $post['title']);
                  ?>
                    <figure class="blog-gallery-item">
                      <a href="<?= e($gUrl) ?>" target="_blank" rel="noopener">
                        <img src="<?= e($gUrl) ?>" alt="<?= e($gAlt) ?>" loading="lazy">
                      </a>
                      <?php if ($gCaption !== ''): ?>
                        <figcaption><?= e($gCaption) ?></figcaption>
                      <?php endif; ?>
                    </figure>
                  <?php endforeach; ?>
                </div>
              </section>
            <?php endif; ?>

            <a href="<?= APP_URL ?>/pages/blog/index.php" class="btn btn-navy mt-4"><i class="fa fa-arrow-left me-2"></i>Back to Blog</a>
          </div>

          <!-- ══ COMMENTS ══════════════════════════════════════════ -->
          <div class="form-card mt-4" id="comments">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
              <h3 class="h5 mb-0" style="font-family:var(--font-head);color:var(--navy);">
                <i class="fa fa-comments me-2"></i><?= (int)$commentCount ?> Comment<?= $commentCount === 1 ? '' : 's' ?>
              </h3>
              <?php if (isLoggedIn()): $currentCommenter = currentUser(); ?>
                <span class="small text-gray">Commenting as <strong><?= e(trim((string)$currentCommenter['first_name'] . ' ' . (string)$currentCommenter['last_name'])) ?></strong></span>
              <?php endif; ?>
            </div>

            <?php if (!$commentsEnabled): ?>
              <div class="alert alert-info small mb-0">
                <i class="fa fa-circle-info me-1"></i>Comments are temporarily unavailable. Please check back later.
              </div>
            <?php else: ?>
              <?php if (!$commentTree): ?>
                <p class="text-gray small">No comments yet — be the first to share your thoughts.</p>
              <?php else: ?>
                <div class="mb-2">
                  <?php foreach ($commentTree as $c):
                      $cRole   = (string)($c['author_role'] ?? '');
                      $cStaff  = $cRole !== '' && in_array($cRole, $staffRoles, true);
                      $cIsMine = isLoggedIn() && (int)($c['user_id'] ?? 0) === (int)($_SESSION['user_id'] ?? 0);
                  ?>
                    <div class="blog-comment" id="comment-<?= (int)$c['id'] ?>">
                      <div class="blog-comment-avatar" aria-hidden="true"><?= e(blogCommentInitial($c)) ?></div>
                      <div class="blog-comment-body">
                        <div class="blog-comment-meta">
                          <strong class="text-navy"><?= e(blogCommentName($c)) ?></strong>
                          <?php if ($cStaff): ?><span class="badge bg-navy comment-role-badge ms-1"><?= e(str_replace('_', ' ', $cRole)) ?></span><?php endif; ?>
                          <span class="mx-1">•</span><?= timeAgo((string)$c['created_at']) ?>
                          <?php if ($cIsMine): ?><span class="badge bg-light text-dark border ms-1">You</span><?php endif; ?>
                        </div>
                        <div class="mt-1"><?= nl2br(e((string)$c['body'])) ?></div>
                        <button type="button" class="btn btn-link btn-sm p-0 mt-1 text-decoration-none"
                                data-reply-to="<?= (int)$c['id'] ?>"
                                data-reply-name="<?= e(blogCommentName($c)) ?>">
                          <i class="fa fa-reply me-1"></i>Reply
                        </button>

                        <?php foreach (($commentReplies[(int)$c['id']] ?? []) as $r):
                            $rRole  = (string)($r['author_role'] ?? '');
                            $rStaff = $rRole !== '' && in_array($rRole, $staffRoles, true);
                        ?>
                          <div class="blog-comment blog-comment-reply" id="comment-<?= (int)$r['id'] ?>">
                            <div class="blog-comment-avatar" style="width:34px;height:34px;flex-basis:34px;font-size:.85rem;" aria-hidden="true"><?= e(blogCommentInitial($r)) ?></div>
                            <div class="blog-comment-body">
                              <div class="blog-comment-meta">
                                <strong class="text-navy"><?= e(blogCommentName($r)) ?></strong>
                                <?php if ($rStaff): ?><span class="badge bg-navy comment-role-badge ms-1"><?= e(str_replace('_', ' ', $rRole)) ?></span><?php endif; ?>
                                <span class="mx-1">•</span><?= timeAgo((string)$r['created_at']) ?>
                              </div>
                              <div class="mt-1"><?= nl2br(e((string)$r['body'])) ?></div>
                            </div>
                          </div>
                        <?php endforeach; ?>
                      </div>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>

              <hr class="my-4">
              <h4 class="h6 fw-700 text-navy" id="comment-form-title"><i class="fa fa-pen me-2"></i>Leave a comment</h4>
              <p class="small text-gray">Your comment appears immediately. YEI staff may hide comments that break our community rules.</p>

              <?php if (!isLoggedIn()): ?>
                <div class="alert alert-light border small">
                  <i class="fa fa-circle-info me-1"></i>You are commenting as a visitor.
                  <a href="<?= APP_URL ?>/auth/login.php">Log in</a> to comment with your YEI profile.
                </div>
              <?php endif; ?>

              <form method="post" action="<?= APP_URL ?>/pages/blog/comment.php" id="blogCommentForm">
                <?= csrfField() ?>
                <input type="hidden" name="slug" value="<?= e((string)$post['slug']) ?>">
                <input type="hidden" name="parent_id" id="comment_parent_id" value="0">
                <div class="row g-2">
                  <?php if (!isLoggedIn()): ?>
                    <div class="col-12 col-md-6">
                      <label class="form-label small fw-600" for="c_name">Your name *</label>
                      <input class="form-control form-control-sm" id="c_name" name="author_name" maxlength="80" required
                             autocomplete="name" placeholder="e.g. Aline Uwase">
                    </div>
                    <div class="col-12 col-md-6">
                      <label class="form-label small fw-600" for="c_email">Email (optional, never shown)</label>
                      <input class="form-control form-control-sm" id="c_email" name="author_email" type="email"
                             maxlength="190" autocomplete="email" placeholder="you@example.com">
                    </div>
                  <?php endif; ?>
                  <div class="col-12">
                    <label class="form-label small fw-600" for="c_body">Your comment *</label>
                    <textarea class="form-control form-control-sm" id="c_body" name="body" rows="4"
                              maxlength="3000" minlength="2" required
                              placeholder="Share your thoughts, a question or encouragement…"></textarea>
                  </div>
                  <div class="col-12 d-none" aria-hidden="true">
                    <label for="c_website">Website</label>
                    <input id="c_website" name="website" type="text" tabindex="-1" autocomplete="off">
                  </div>
                </div>
                <button class="btn btn-navy btn-sm mt-3" type="submit"><i class="fa fa-paper-plane me-1"></i>Post Comment</button>
              </form>

              <script>
                (function () {
                  var parentInput = document.getElementById('comment_parent_id');
                  var title = document.getElementById('comment-form-title');
                  var body  = document.getElementById('c_body');
                  document.querySelectorAll('[data-reply-to]').forEach(function (btn) {
                    btn.addEventListener('click', function () {
                      parentInput.value = btn.getAttribute('data-reply-to');
                      title.innerHTML = '<i class="fa fa-reply me-2"></i>Replying to ' + btn.getAttribute('data-reply-name')
                        + ' <button type="button" class="btn btn-link btn-sm p-0 ms-2" id="cancelReply">Cancel</button>';
                      body.focus();
                      document.getElementById('cancelReply').addEventListener('click', function () {
                        parentInput.value = '0';
                        title.innerHTML = '<i class="fa fa-pen me-2"></i>Leave a comment';
                      });
                    });
                  });
                })();
              </script>
            <?php endif; ?>
          </div>
        </div>
      </div>
    <?php else: ?>
      <!-- Category filter -->
      <div class="d-flex flex-wrap gap-2 mb-4">
        <a href="<?= APP_URL ?>/pages/blog/index.php" class="btn btn-sm <?= $cat === '' ? 'btn-navy' : 'btn-outline-secondary' ?>">All</a>
        <?php foreach (['digital_literacy'=>'Digital','mental_health'=>'Mental Health','financial_literacy'=>'Financial','general'=>'General'] as $k=>$l): ?>
          <a href="<?= APP_URL ?>/pages/blog/index.php?category=<?= $k ?>" class="btn btn-sm <?= $cat === $k ? 'btn-navy' : 'btn-outline-secondary' ?>"><?= $l ?></a>
        <?php endforeach; ?>
      </div>

      <?php if (!empty($posts)): ?>
        <div class="row g-4">
          <?php foreach ($posts as $p): ?>
            <div class="col-md-6 col-lg-4">
              <div class="blog-card">
                <a href="<?= APP_URL ?>/pages/blog/index.php?slug=<?= e((string)$p['slug']) ?>">
                  <?php $cardImgUrl = uploadedMediaUrl($p['featured_image'] ?? null, 'blog'); ?>
                  <?php if ($cardImgUrl !== ''): ?>
                    <img src="<?= e($cardImgUrl) ?>" alt="<?= e((string)$p['title']) ?>" class="w-100 blog-card-img" loading="lazy">
                  <?php else: ?>
                    <div class="d-flex align-items-center justify-content-center" style="height:200px;background:var(--gray-bg);"><i class="fa fa-pen-nib text-navy" style="font-size:3rem;"></i></div>
                  <?php endif; ?>
                </a>
                <div class="card-body">
                  <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                    <span class="badge <?= pillarBadgeClass($p['pillar']) ?>"><?= pillarLabel($p['pillar']) ?></span>
                    <span class="small text-gray"><i class="fa fa-calendar me-1"></i><?= formatDate((string)($p['published_at'] ?? $p['created_at'] ?? '')) ?></span>
                  </div>
                  <h5 class="card-title blog-card-title"><a href="<?= APP_URL ?>/pages/blog/index.php?slug=<?= e((string)$p['slug']) ?>" style="color:var(--navy);"><?= e((string)$p['title']) ?></a></h5>
                  <?php
                  $cardExcerpt = trim(strip_tags((string)($p['excerpt'] ?? '')));
                  if ($cardExcerpt === '') $cardExcerpt = trim(strip_tags((string)($p['content'] ?? '')));
                  ?>
                  <p class="blog-card-excerpt mb-3"><?= e(mb_strimwidth($cardExcerpt, 0, 150, '…')) ?></p>
                  <div class="small text-gray mb-3">
                    <i class="fa fa-user me-1"></i><?= e(trim((string)($p['first_name'] ?? '') . ' ' . (string)($p['last_name'] ?? ''))) ?>
                    <?php $cardEvent = formatEventDate((string)($p['event_date'] ?? '')); ?>
                    <?php if ($cardEvent !== ''): ?>
                      <span class="d-block mt-1"><i class="fa fa-calendar-check me-1"></i>Event: <?= e($cardEvent) ?></span>
                    <?php endif; ?>
                  </div>
                  <div class="blog-card-foot d-flex align-items-center justify-content-between gap-2 flex-wrap">
                    <div class="small d-flex flex-wrap gap-1">
                      <?php if (!empty($p['featured_image'])): ?><span class="badge bg-light text-dark border"><i class="fa fa-image me-1"></i>Photo</span><?php endif; ?>
                      <?php if (!empty($p['media_path'])): ?>
                        <?php $cardMediaType = blogMediaMime((string)$p['media_path']) ?: (string)($p['media_type'] ?? ''); ?>
                        <span class="badge bg-light text-dark border"><i class="fa fa-<?= blogMediaIsAudio($cardMediaType) ? 'file-audio' : 'video' ?> me-1"></i><?= blogMediaIsAudio($cardMediaType) ? 'Audio' : 'Video' ?></span>
                      <?php endif; ?>
                    </div>
                    <a href="<?= APP_URL ?>/pages/blog/index.php?slug=<?= e((string)$p['slug']) ?>" class="btn btn-sm btn-navy">
                      Read More <i class="fa fa-arrow-right ms-1"></i>
                    </a>
                  </div>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <div class="text-center py-5">
          <?php if ($blogError): ?>
            <i class="fa fa-triangle-exclamation text-warning" style="font-size:3rem;"></i>
            <h4 class="mt-3">The blog is temporarily unavailable</h4>
            <p class="text-gray">We could not load the articles just now. Please refresh the page in a moment.</p>
          <?php else: ?>
            <i class="fa fa-newspaper text-muted" style="font-size:3rem;"></i>
            <h4 class="mt-3">No articles yet</h4>
            <p class="text-gray">Blog posts will be published here soon.</p>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
