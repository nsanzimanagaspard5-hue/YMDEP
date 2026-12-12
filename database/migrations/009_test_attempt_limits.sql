-- Migration 009: Configurable test attempt limits (max_attempts)
-- ============================================================================
-- Safe, idempotent, non-destructive. Adds tests.max_attempts when absent.
-- Default 1 preserves existing single-attempt behavior; 0 means unlimited.

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tests'
             AND COLUMN_NAME = 'max_attempts');
SET @s := IF(@c = 0,
  'ALTER TABLE `tests` ADD COLUMN `max_attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 1 AFTER `time_limit_minutes`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
