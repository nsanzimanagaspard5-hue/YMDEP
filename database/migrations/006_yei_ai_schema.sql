-- Migration 006: YEI AI Assistant Conversations, Messages, Usage & Settings
-- Safe, idempotent, non-destructive.

CREATE TABLE IF NOT EXISTS `ai_settings` (
    `id` INT PRIMARY KEY DEFAULT 1,
    `ai_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `model` VARCHAR(80) NOT NULL DEFAULT '@cf/zai-org/glm-4.7-flash',
    `max_output_tokens` INT NOT NULL DEFAULT 900,
    `max_history_turns` INT NOT NULL DEFAULT 8,
    `rate_limit_per_hour` INT NOT NULL DEFAULT 25,
    `max_input_chars` INT NOT NULL DEFAULT 800,
    `welcome_message` TEXT NULL,
    `updated_by` INT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_conversations` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL DEFAULT 0,
    `session_key` VARCHAR(128) NULL,
    `title` VARCHAR(190) NOT NULL,
    `context_type` VARCHAR(40) NOT NULL DEFAULT 'general',
    `context_id` VARCHAR(80) NOT NULL DEFAULT '',
    `context_label` VARCHAR(190) NOT NULL DEFAULT '',
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_ai_conv_user` (`user_id`, `is_active`, `updated_at`),
    INDEX `idx_ai_conv_session` (`session_key`, `is_active`, `updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_messages` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `conversation_id` INT NOT NULL,
    `role` VARCHAR(20) NOT NULL,
    `content` MEDIUMTEXT NOT NULL,
    `response_mode` VARCHAR(30) NOT NULL DEFAULT 'cloudflare_ai',
    `sources` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_ai_msg_conv` (`conversation_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_usage` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL DEFAULT 0,
    `session_key` VARCHAR(128) NULL,
    `request_type` VARCHAR(30) NOT NULL DEFAULT 'chat',
    `model` VARCHAR(80) NOT NULL DEFAULT '',
    `input_tokens` INT NOT NULL DEFAULT 0,
    `output_tokens` INT NOT NULL DEFAULT 0,
    `tokens_estimate` INT NOT NULL DEFAULT 0,
    `status` VARCHAR(20) NOT NULL DEFAULT 'ok',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_ai_usage_user_time` (`user_id`, `created_at`),
    INDEX `idx_ai_usage_sess_time` (`session_key`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
