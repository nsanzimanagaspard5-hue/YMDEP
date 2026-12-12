-- ═══════════════════════════════════════════════════════════════════════
-- YMDEP PHASE 4 MIGRATION — BLOG GALLERY IMAGE SUPPORT
-- Additive: creates a new table; does not alter existing rows or tables.
-- Safe to re-run: INSERT IGNORE skips already‑added rows.
-- Apply with php database/migrate.php   (CLI hosts) or phpMyAdmin Import.
-- ═══════════════════════════════════════════════════════════════════════

-- --------------------------------------------------------
-- New table: blog_gallery_images
-- Stores individual gallery images per blog article.
-- One-to-many: one blog post can have many gallery images.
-- Order column lets the public display show them in the uploaded order.
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS `blog_gallery_images` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `post_id` int(11) NOT NULL,
  `file_path` varchar(255) NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `mime_type` varchar(100) NOT NULL,
  `file_size` int(11) DEFAULT NULL,
  `uploaded_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `post_id` (`post_id`),
  KEY `sort_order` (`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed: allow the existing admin to have an empty gallery on existing posts.
-- The INSERT IGNORE ensures this runs idempotently.
INSERT IGNORE INTO `blog_gallery_images` (post_id, file_path, file_name, mime_type, file_size, sort_order)
SELECT p.id, NULL, 'cover_photo_placeholder', 'image/jpeg', 0, 0
FROM blog_posts p
WHERE NOT EXISTS (
    SELECT 1 FROM blog_gallery_images WHERE post_id = p.id LIMIT 1
);