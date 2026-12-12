-- ============================================================
-- Migration 010: Groq AI + public website/document knowledge index
-- ============================================================
-- Safe and idempotent. Run through phpMyAdmin on the YEI database.
-- The application also creates these tables automatically at runtime;
-- this file exists for administrators who prefer explicit SQL control.
--
-- Only PUBLIC content is ever indexed. The indexer excludes private
-- drafts, pending approvals, protected course material and user data.
-- ============================================================

-- ── Indexed public sources ───────────────────────────────────
CREATE TABLE IF NOT EXISTS `ai_index_sources` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `source_key` CHAR(64) NOT NULL,
    `source_type` VARCHAR(30) NOT NULL DEFAULT 'page',
    `title` VARCHAR(255) NOT NULL DEFAULT '',
    `url` VARCHAR(1000) NOT NULL DEFAULT '',
    `file_path` VARCHAR(1000) NOT NULL DEFAULT '',
    `content_type` VARCHAR(80) NOT NULL DEFAULT 'text/plain',
    `content_hash` CHAR(64) NOT NULL DEFAULT '',
    `content_version` VARCHAR(64) NOT NULL DEFAULT '',
    `content_length` INT UNSIGNED NOT NULL DEFAULT 0,
    `chunk_count` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `is_public` TINYINT(1) NOT NULL DEFAULT 1,
    `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
    `error_message` VARCHAR(500) NOT NULL DEFAULT '',
    `last_indexed_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_ai_index_source_key` (`source_key`),
    KEY `idx_ai_index_type_status` (`source_type`, `status`),
    KEY `idx_ai_index_last` (`last_indexed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Searchable text chunks ────────────────────────────────────
CREATE TABLE IF NOT EXISTS `ai_index_chunks` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `source_id` INT UNSIGNED NOT NULL,
    `chunk_index` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `content` MEDIUMTEXT NOT NULL,
    `char_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `content_hash` CHAR(64) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ai_chunk_source` (`source_id`, `chunk_index`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Indexing runs (administrator audit trail) ─────────────────
CREATE TABLE IF NOT EXISTS `ai_index_runs` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `run_type` VARCHAR(60) NOT NULL DEFAULT 'all',
    `status` VARCHAR(30) NOT NULL DEFAULT 'running',
    `sources_total` INT UNSIGNED NOT NULL DEFAULT 0,
    `indexed_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `skipped_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `failed_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `message` VARCHAR(500) NOT NULL DEFAULT '',
    `created_by` INT UNSIGNED NULL DEFAULT NULL,
    `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `finished_at` DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ai_run_started` (`started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Widen existing installations that used VARCHAR(20) and could not store
-- the "completed_with_errors" run status.
ALTER TABLE `ai_index_runs` MODIFY `status` VARCHAR(30) NOT NULL DEFAULT 'running';

-- ── Add temperature to ai_settings when missing ───────────────
SET @has_temperature := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'ai_settings'
      AND COLUMN_NAME = 'temperature'
);
SET @sql_temperature := IF(
    @has_temperature = 0,
    'ALTER TABLE `ai_settings` ADD COLUMN `temperature` DECIMAL(3,2) NOT NULL DEFAULT 0.30 AFTER `max_output_tokens`',
    'SELECT 1'
);
PREPARE stmt_temperature FROM @sql_temperature;
EXECUTE stmt_temperature;
DEALLOCATE PREPARE stmt_temperature;

-- ── Point any legacy Cloudflare/OpenAI model setting at Groq ──
SET @has_ai_settings := (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_settings'
);
SET @sql_model := IF(
    @has_ai_settings = 1,
    'UPDATE `ai_settings` SET `model` = ''openai/gpt-oss-20b'' WHERE `model` LIKE ''@cf/%'' OR `model` IN (''gpt-4o'', ''gpt-4o-mini'', ''gpt-4-turbo'', ''gpt-3.5-turbo'')',
    'SELECT 1'
);
PREPARE stmt_model FROM @sql_model;
EXECUTE stmt_model;
DEALLOCATE PREPARE stmt_model;

-- ── Default response mode for new assistant messages ─────────
SET @has_ai_messages := (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_messages'
);
SET @sql_response_mode := IF(
    @has_ai_messages = 1,
    'ALTER TABLE `ai_messages` ALTER COLUMN `response_mode` SET DEFAULT ''groq''',
    'SELECT 1'
);
PREPARE stmt_response_mode FROM @sql_response_mode;
EXECUTE stmt_response_mode;
DEALLOCATE PREPARE stmt_response_mode;
