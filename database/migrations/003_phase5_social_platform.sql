-- ═══════════════════════════════════════════════════════════════════════
-- YMDEP PHASE 5 MIGRATION — SOCIAL GROWTH PLATFORM
-- Safe, backward-compatible, idempotent.
-- ═══════════════════════════════════════════════════════════════════════

-- Social profiles: one per user, stores their public presence info
CREATE TABLE IF NOT EXISTS `social_profiles` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`         INT UNSIGNED NOT NULL,
  `display_name`    VARCHAR(150) NOT NULL,
  `introduction`    TEXT DEFAULT NULL,
  `expertise`       VARCHAR(200) DEFAULT NULL,
  `photo`           VARCHAR(255) DEFAULT NULL,
  `is_public`       TINYINT(1) NOT NULL DEFAULT 1,
  `consent_public`  TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'User consented to public display',
  `show_contact`    TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Show phone/email on public profile',
  `is_approved`     TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Admin can hide a profile',
  `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_social_user` (`user_id`),
  KEY `idx_social_public` (`is_public`, `is_approved`),
  CONSTRAINT `fk_social_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Social links: multiple per profile, one per platform entry
CREATE TABLE IF NOT EXISTS `social_links` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `profile_id`   INT UNSIGNED NOT NULL,
  `platform`     VARCHAR(50) NOT NULL COMMENT 'youtube, instagram, facebook, linkedin, x, tiktok, whatsapp, website, other',
  `url`          VARCHAR(500) NOT NULL,
  `content_title`       VARCHAR(255) DEFAULT NULL,
  `content_description` TEXT DEFAULT NULL,
  `thumbnail`    VARCHAR(255) DEFAULT NULL,
  `cta_label`    VARCHAR(80) DEFAULT NULL COMMENT 'e.g. Watch, Follow, Subscribe',
  `sort_order`   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `is_active`    TINYINT(1) NOT NULL DEFAULT 1,
  `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `profile_id` (`profile_id`),
  KEY `platform` (`platform`),
  CONSTRAINT `fk_sl_profile` FOREIGN KEY (`profile_id`) REFERENCES `social_profiles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Social testimonials: submitted by users, moderated before display
CREATE TABLE IF NOT EXISTS `social_testimonials` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`        INT UNSIGNED DEFAULT NULL,
  `profile_id`     INT UNSIGNED DEFAULT NULL COMMENT 'Optional link to a social profile',
  `display_name`   VARCHAR(150) NOT NULL,
  `content`        TEXT NOT NULL,
  `consent_public` TINYINT(1) NOT NULL DEFAULT 0,
  `status`         ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `moderated_by`   INT UNSIGNED DEFAULT NULL,
  `moderated_at`   DATETIME DEFAULT NULL,
  `created_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  KEY `status` (`status`),
  CONSTRAINT `fk_st_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_st_profile` FOREIGN KEY (`profile_id`) REFERENCES `social_profiles` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Audit log for admin moderation actions on social content
CREATE TABLE IF NOT EXISTS `social_moderation_log` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_id`   INT UNSIGNED NOT NULL,
  `target_type` ENUM('profile','link','testimonial') NOT NULL,
  `target_id`  INT UNSIGNED NOT NULL,
  `action`     VARCHAR(50) NOT NULL,
  `note`       VARCHAR(500) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `actor_id` (`actor_id`),
  KEY `target` (`target_type`, `target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Search rate limiting: track search requests per IP to prevent scraping
CREATE TABLE IF NOT EXISTS `social_search_log` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ip_hash`    CHAR(64) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ip_created` (`ip_hash`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
