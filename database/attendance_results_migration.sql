-- ============================================================================
-- YMDEP — ATTENDANCE + RESULT PUBLICATION MIGRATION
-- ============================================================================
-- Safe, NON-DESTRUCTIVE and IDEMPOTENT. It may be run on the live database as
-- often as you like:
--   * no table is dropped, truncated or emptied
--   * no existing column is removed or renamed
--   * `attendance` is EXTENDED (not replaced) so the existing session
--     attendance page and the cron job keep working unchanged
--   * every statement is guarded by an INFORMATION_SCHEMA check
--
--   mysql -u <user> -p <database> < database/attendance_results_migration.sql
-- ============================================================================

-- ---------------------------------------------------------------------------
-- 1) attendance.session_id must become NULLABLE so a COURSE ENROLLMENT event
--    (which has no session) can live in the SAME table as session attendance.
--    Existing session rows are untouched — the foreign key stays in place.
-- ---------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance'
             AND COLUMN_NAME = 'session_id' AND IS_NULLABLE = 'NO');
SET @s := IF(@c > 0,
  'ALTER TABLE `attendance` MODIFY COLUMN `session_id` INT UNSIGNED DEFAULT NULL',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------------------------------------------------------------------------
-- 2) attendance.course_id — the course an enrollment event belongs to
-- ---------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance'
             AND COLUMN_NAME = 'course_id');
SET @s := IF(@c = 0,
  'ALTER TABLE `attendance` ADD COLUMN `course_id` INT UNSIGNED DEFAULT NULL AFTER `session_id`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------------------------------------------------------------------------
-- 3) attendance.source — HOW the attendance was produced
--    SESSION_MANUAL    = recorded by a facilitator/admin (existing behaviour)
--    SESSION_JOIN      = participant clicked "Join Session"
--    SESSION_CRON      = auto-created by cron/process-sessions.php
--    COURSE_ENROLLMENT = created automatically when the participant enrolled
-- ---------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance'
             AND COLUMN_NAME = 'source');
SET @s := IF(@c = 0,
  'ALTER TABLE `attendance` ADD COLUMN `source` VARCHAR(32) NOT NULL DEFAULT ''SESSION_MANUAL'' AFTER `status`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
-- ---------------------------------------------------------------------------
-- 4) attendance.event_key — deterministic dedupe key
--    e.g. 'COURSE_ENROLLMENT:12:34' / 'SESSION_JOIN:5:34'
--    The UNIQUE index below guarantees a double click / double submit can never
--    create a second attendance row for the same real-world event.
--    NULL stays allowed so the pre-existing rows remain valid.
-- ---------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance'
             AND COLUMN_NAME = 'event_key');
SET @s := IF(@c = 0,
  'ALTER TABLE `attendance` ADD COLUMN `event_key` VARCHAR(191) DEFAULT NULL AFTER `source`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 5) attendance.notes — optional facilitator remark on the event
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance'
             AND COLUMN_NAME = 'notes');
SET @s := IF(@c = 0,
  'ALTER TABLE `attendance` ADD COLUMN `notes` VARCHAR(255) DEFAULT NULL AFTER `event_key`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------------------------------------------------------------------------
-- 6) Indexes used by the attendance report queries
-- ---------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance'
             AND COLUMN_NAME = 'course_id');
SET @s := IF(@c = 0, 'ALTER TABLE `attendance` ADD KEY `course_id` (`course_id`)', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance'
             AND COLUMN_NAME = 'user_id');
SET @s := IF(@c = 0, 'ALTER TABLE `attendance` ADD KEY `user_id` (`user_id`)', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance'
             AND COLUMN_NAME = 'join_time');
SET @s := IF(@c = 0, 'ALTER TABLE `attendance` ADD KEY `join_time` (`join_time`)', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance'
             AND INDEX_NAME = 'uq_attendance_event');
SET @s := IF(@c = 0, 'ALTER TABLE `attendance` ADD UNIQUE KEY `uq_attendance_event` (`event_key`)', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
-- ---------------------------------------------------------------------------
-- 7) RESULT PUBLICATION
--    tests.publish_mode  : 'auto'   = marks visible straight after submission
--                          'manual' = hidden until the facilitator publishes
--    tests.results_published : master switch for the manual mode
--    test_attempts.is_published / published_at / published_by : per attempt
--    Existing rows default to published so NO current result disappears.
-- ---------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tests'
             AND COLUMN_NAME = 'publish_mode');
SET @s := IF(@c = 0,
  'ALTER TABLE `tests` ADD COLUMN `publish_mode` ENUM(''auto'',''manual'') NOT NULL DEFAULT ''auto'' AFTER `is_active`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tests'
             AND COLUMN_NAME = 'results_published');
SET @s := IF(@c = 0,
  'ALTER TABLE `tests` ADD COLUMN `results_published` TINYINT(1) NOT NULL DEFAULT 1 AFTER `publish_mode`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'test_attempts'
             AND COLUMN_NAME = 'is_published');
SET @s := IF(@c = 0,
  'ALTER TABLE `test_attempts` ADD COLUMN `is_published` TINYINT(1) NOT NULL DEFAULT 1 AFTER `status`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'test_attempts'
             AND COLUMN_NAME = 'published_at');
SET @s := IF(@c = 0,
  'ALTER TABLE `test_attempts` ADD COLUMN `published_at` DATETIME DEFAULT NULL AFTER `is_published`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'test_attempts'
             AND COLUMN_NAME = 'published_by');
SET @s := IF(@c = 0,
  'ALTER TABLE `test_attempts` ADD COLUMN `published_by` INT UNSIGNED DEFAULT NULL AFTER `published_at`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'test_attempts'
             AND INDEX_NAME = 'idx_attempt_published');
SET @s := IF(@c = 0,
  'ALTER TABLE `test_attempts` ADD KEY `idx_attempt_published` (`test_id`,`is_published`)', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------------------------------------------------------------------------
-- 8) YMDEP setting: default publication behaviour for newly created tests.
--    'auto' keeps today's behaviour (participant sees the mark immediately).
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `settings` (`key`, `value`) VALUES
('results_default_publish_mode', 'auto');

-- ---------------------------------------------------------------------------
-- 9) PROTECTED COURSE MATERIAL (opt-in, so nothing public changes behaviour)
--    resources.is_protected defaults to 0. Only when a facilitator/admin sets
--    it to 1 does api/resource.php require an enrolment/role check. Existing
--    PUBLIC resources therefore keep working exactly as they do today.
-- ---------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resources'
             AND COLUMN_NAME = 'is_protected');
SET @s := IF(@c = 0,
  'ALTER TABLE `resources` ADD COLUMN `is_protected` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_public`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;