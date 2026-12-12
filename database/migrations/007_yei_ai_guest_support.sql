-- Migration 007: YEI AI guest conversations & legacy schema normalisation
-- ============================================================================
-- Safe, idempotent, non-destructive. No DROP / TRUNCATE / DELETE / UPDATE.
-- Every ALTER is guarded by INFORMATION_SCHEMA, so this file can be run on the
-- live database repeatedly without touching existing conversation, message or
-- usage records.
--
-- Why this migration exists:
--   * database/ymdep.sql originally created ai_conversations.user_id and
--     ai_usage.user_id as NOT NULL foreign keys to users(id). Anonymous guests
--     do not have a users row, so conversation/usage inserts failed with
--     MySQL error 1452 and follow-up history could not be stored.
--   * ai_messages.response_mode was an ENUM that did not include the value
--     'cloudflare_ai' written by the application, so message inserts failed.
--   * older installs may lack the guest session key and usage-detail columns.
--
-- After this migration:
--   * anonymous conversations and usage rows store user_id = NULL;
--   * logged-in users keep their real users.id value;
--   * existing rows (including any legacy user_id = 0 guest rows) are kept;
--   * all response_mode values are preserved in a VARCHAR column.
-- ============================================================================

-- 1) Anonymous conversations need a nullable owner.
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_conversations'
             AND COLUMN_NAME = 'user_id' AND IS_NULLABLE = 'NO');
SET @s := IF(@c > 0,
  'ALTER TABLE `ai_conversations` MODIFY COLUMN `user_id` INT UNSIGNED NULL DEFAULT NULL',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 2) Anonymous usage rows need a nullable owner.
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_usage'
             AND COLUMN_NAME = 'user_id' AND IS_NULLABLE = 'NO');
SET @s := IF(@c > 0,
  'ALTER TABLE `ai_usage` MODIFY COLUMN `user_id` INT UNSIGNED NULL DEFAULT NULL',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 3) response_mode was an ENUM that rejected 'cloudflare_ai'.
--    VARCHAR keeps every existing value and allows future modes.
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_messages'
             AND COLUMN_NAME = 'response_mode' AND DATA_TYPE = 'enum');
SET @s := IF(@c > 0,
  'ALTER TABLE `ai_messages` MODIFY COLUMN `response_mode` VARCHAR(30) NOT NULL DEFAULT ''cloudflare_ai''',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 4) The base schema also used an ENUM for request_type. The application
--    writes 'chat' today, but VARCHAR matches migration 006 and avoids a
--    future failure when a new request type is introduced.
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_usage'
             AND COLUMN_NAME = 'request_type' AND DATA_TYPE = 'enum');
SET @s := IF(@c > 0,
  'ALTER TABLE `ai_usage` MODIFY COLUMN `request_type` VARCHAR(30) NOT NULL DEFAULT ''chat''',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 5) Guest session keys on legacy tables.
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_conversations'
             AND COLUMN_NAME = 'session_key');
SET @s := IF(@c = 0,
  'ALTER TABLE `ai_conversations` ADD COLUMN `session_key` VARCHAR(128) NULL AFTER `user_id`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_usage'
             AND COLUMN_NAME = 'session_key');
SET @s := IF(@c = 0,
  'ALTER TABLE `ai_usage` ADD COLUMN `session_key` VARCHAR(128) NULL AFTER `user_id`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 6) Usage detail columns written by includes/ai/core.php.
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_usage'
             AND COLUMN_NAME = 'input_tokens');
SET @s := IF(@c = 0,
  'ALTER TABLE `ai_usage` ADD COLUMN `input_tokens` INT NOT NULL DEFAULT 0 AFTER `model`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_usage'
             AND COLUMN_NAME = 'output_tokens');
SET @s := IF(@c = 0,
  'ALTER TABLE `ai_usage` ADD COLUMN `output_tokens` INT NOT NULL DEFAULT 0 AFTER `input_tokens`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_usage'
             AND COLUMN_NAME = 'status');
SET @s := IF(@c = 0,
  'ALTER TABLE `ai_usage` ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT ''ok'' AFTER `tokens_estimate`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 7) Guest lookup indexes (only added when absent).
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_conversations'
             AND INDEX_NAME = 'idx_ai_conv_session');
SET @s := IF(@c = 0,
  'ALTER TABLE `ai_conversations` ADD INDEX `idx_ai_conv_session` (`session_key`, `is_active`, `updated_at`)',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_usage'
             AND INDEX_NAME = 'idx_ai_usage_sess_time');
SET @s := IF(@c = 0,
  'ALTER TABLE `ai_usage` ADD INDEX `idx_ai_usage_sess_time` (`session_key`, `created_at`)',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
