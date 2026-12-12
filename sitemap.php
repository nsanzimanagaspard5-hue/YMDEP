<?php
/**
 * sitemap.php - dynamically generated XML sitemap
 * (Renamed from sitemap.xml so PHP executes on all hosts)
 */
require_once __DIR__ . '/config/config.php';

header('Content-Type: application/xml; charset=utf-8');
$base = APP_URL;

$urls = [
    '/' => '0.9',
    '/pages/about.php' => '0.7',
    '/pages/impact.php' => '0.8',
    '/pages/get-involved.php' => '0.7',
    '/pages/resources.php' => '0.8',
    '/pages/contact.php' => '0.6',
    '/pages/programs/digital-literacy.php' => '0.8',
    '/pages/programs/mental-health.php' => '0.8',
    '/pages/programs/financial-literacy.php' => '0.8',
    '/pages/programs/youth-in-action.php' => '0.6',
    '/pages/opportunities.php' => '0.7',
    '/pages/blog/index.php' => '0.6',
    '/auth/register.php' => '0.7',
];

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

foreach ($urls as $path => $priority) {
    echo "  <url>\n";
    echo "    <loc>" . htmlspecialchars($base . $path) . "</loc>\n";
    echo "    <changefreq>weekly</changefreq>\n";
    echo "    <priority>{$priority}</priority>\n";
    echo "  </url>\n";
}

// Dynamic blog posts
try {
    $pdo = db();
    $posts = $pdo->query("SELECT slug, updated_at FROM blog_posts WHERE status = 'published'")->fetchAll();
    foreach ($posts as $p) {
        echo "  <url>\n";
        echo "    <loc>" . htmlspecialchars($base . '/pages/blog/index.php?slug=' . $p['slug']) . "</loc>\n";
        echo "    <changefreq>monthly</changefreq>\n";
        echo "    <priority>0.5</priority>\n";
        echo "  </url>\n";
    }
} catch (Throwable $e) {}

echo '</urlset>' . "\n";