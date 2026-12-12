-- Migration 008: YMDEP Phase 2 Live Session Lifecycle
-- ============================================================================
-- Idempotent, non-destructive. Adds the `started_at` column and bumps the
-- schema marker to `live_session_schema_v3`. Safe to run repeatedly.
--
-- What this migration does:
--   1. Adds `started_at` DATETIME DEFAULT NULL to the `sessions` table
--      (additive only — existing rows keep their original values, which are NULL)
--   2. Sets the schema marker to `live_session_schema_v3` so that
--      `ensureLiveSessionSchema()` knows v3 columns are installed.
--   3. Back-fills `started_at` for existing rows that have a valid schedule:
--      started_at = CONCAT(session_date, ' ', start_time) when the session
--      is already in the past (i.e. the session began before this migration ran).
--      This ensures that a session created before the migration still has an
--      actual start time, so it won't immediately appear "ended" after upgrade.
--   4. Does NOT drop, TRUNCATE, or modify any existing column or data.
--   5. Is safe to run on InfinityFree (no DROP, no ALTER that would break
--      the existing sessions table structure for rows that don't need it).
--
-- Known limitation: on hosts that refuse ALTER TABLE, this migration will
-- fail silently (the column simply won't be added), and the application
-- will degrade gracefully to the legacy `status` column only. This is the
-- same degradation pattern already used by all other live-session column
-- additions.

-- ── Step 1: Add the `started_at` column ──────────────────────────────────
-- Only add if the column does not already exist (idempotent).
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sessions'
              AND COLUMN_NAME = 'started_at' AND IS_NULLABLE = 'YES');
SET @s := IF(@c = 0,
  'ALTER TABLE `sessions` ADD COLUMN `started_at` DATETIME DEFAULT NULL AFTER `ended_at`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ── Step 2: Back-fill started_at for pre-existing rows ────────────────────
-- If the session's scheduled start is in the past (relative to now), stamp
-- the actual start time so that a session doesn't instantly appear "ended"
-- after upgrade. We only set it when it's currently NULL and the session
-- date+time is before the current Africa/Kigali time.
UPDATE `sessions`
SET `started_at` = CONCAT(`session_date`, ' ', `start_time`)
WHERE `started_at` IS NULL
  AND CONCAT(`session_date`, ' ', `start_time`) < UTC_TIMESTAMP()
  AND `publication_status` = 'published';

-- ── Step 3: Bump the schema marker to v3 ─────────────────────────────────
-- Record that we have installed the Phase 2 lifecycle columns.
-- This uses INSERT ... ON DUPLICATE KEY UPDATE so it is idempotent.
INSERT INTO `settings` (`key`, `value`) VALUES ('live_session_schema_marker', 'live_session_schema_v3')
  ON DUPLICATE KEY UPDATE `value` = 'live_session_schema_v3';

-- Note: the actual marker version is read by liveSessionSchemaMarker() which
-- returns 'live_session_schema_v3'. The ensureLiveSessionSchema() function
-- uses this marker to know that started_at and the other v3 columns exist.
