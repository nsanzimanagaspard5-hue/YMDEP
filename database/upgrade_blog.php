<?php
/**
 * database/upgrade_blog.php — one-time upgrade for existing YMDEP databases
 *
 * Adds the optional blog media columns and the blog_comments table WITHOUT
 * touching any existing row. Safe to run more than once.
 *
 * Usage (from the project root):
 *     php database/upgrade_blog.php
 *
 * It also runs automatically the first time the public blog or the blog manager
 * is opened, but running it once from the command line is the reliable way on
 * hosts where the web user cannot change the schema.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This upgrade script must be run from the command line.');
}

require_once __DIR__ . '/../includes/helpers.php';

echo "YMDEP blog upgrade\n";
echo "------------------\n";

try {
    ensureContentApprovalColumns();
    $cols = ['approval_status','department_id','approved_by','approved_at','media_path','media_type'];
    foreach ($cols as $c) {
        printf("blog_posts.%-16s %s\n", $c, tableHasColumn('blog_posts', $c) ? 'OK' : 'MISSING (host refused ALTER)');
    }
} catch (Throwable $e) {
    echo "blog_posts upgrade failed: " . $e->getMessage() . "\n";
}

try {
    $ok = ensureBlogCommentsSchema();
    echo "blog_comments           " . ($ok ? 'OK' : 'MISSING (host refused CREATE TABLE)') . "\n";
} catch (Throwable $e) {
    echo "blog_comments upgrade failed: " . $e->getMessage() . "\n";
}

echo "\nDone. The blog and its comments now use the columns/tables shown above.\n";
