-- Migration 005: YEI Board of Directors, Leadership & Shared Responsibilities Schema
-- Safe, idempotent, non-destructive.

CREATE TABLE IF NOT EXISTS `yei_board_members` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `parent_id` INT NULL,
    `name` VARCHAR(150) NOT NULL,
    `position` VARCHAR(150) NOT NULL,
    `biography` TEXT NULL,
    `portrait` VARCHAR(255) NULL,
    `hierarchy_level` INT NOT NULL DEFAULT 1,
    `display_order` INT NOT NULL DEFAULT 0,
    `is_vacant` TINYINT(1) NOT NULL DEFAULT 0,
    `show_homepage` TINYINT(1) NOT NULL DEFAULT 1,
    `show_about` TINYINT(1) NOT NULL DEFAULT 1,
    `is_published` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_parent` (`parent_id`),
    INDEX `idx_hierarchy` (`hierarchy_level`, `display_order`),
    INDEX `idx_visibility` (`is_published`, `show_homepage`, `show_about`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `yei_board_responsibilities` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `member_id` INT NOT NULL,
    `responsibility_text` TEXT NOT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_member` (`member_id`),
    INDEX `idx_sort` (`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `yei_shared_responsibilities` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `responsibility_text` TEXT NOT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_published` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_sort` (`sort_order`, `is_published`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `yei_shared_responsibilities_meta` (
    `id` INT PRIMARY KEY DEFAULT 1,
    `title` VARCHAR(255) NOT NULL DEFAULT 'Shared Responsibilities of All YEI Committee Members',
    `intro_text` TEXT NOT NULL,
    `is_published` TINYINT(1) NOT NULL DEFAULT 1,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
