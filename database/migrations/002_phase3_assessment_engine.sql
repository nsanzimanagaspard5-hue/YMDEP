-- ═══════════════════════════════════════════════════════════════════════
-- YMDEP PHASE 3 MIGRATION — ASSESSMENT ENGINE ENHANCEMENTS
-- Safe, backward-compatible, idempotent (running twice is harmless).
--
-- WHAT IT ADDS
--   1. test_questions.question_type  → adds 'multiple_answer' and 'long_answer'
--   2. test_questions.scoring_policy → 'exact' (default) for multi-answer
--   3. test_questions.rubric         → optional marking rubric text
--   4. test_responses.marker_id      → who marked a subjective response
--   5. test_responses.marked_at      → when it was marked
--   6. test_responses.marker_notes   → private marker notes
--   7. test_responses.feedback       → feedback shown to participant
--   8. test_attempts.objective_score → auto-graded portion
--   9. test_attempts.subjective_score→ human-marked portion
--  10. test_attempts.is_finalized    → all subjective questions marked
--  11. tests.total_marks             → configured assessment total
--  12. test_answer_options.is_correct stays as-is; multi-answer uses
--      multiple rows with is_correct=1 for the same question
--
-- WHAT IT DOES NOT CHANGE
--   • No existing rows are deleted or modified
--   • Existing single-answer MC and T/F questions keep working unchanged
--   • Existing test_attempts and test_responses are preserved
-- ═══════════════════════════════════════════════════════════════════════

-- 1) Widen question_type ENUM to include new types
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'test_questions'
             AND COLUMN_NAME = 'question_type'
             AND COLUMN_TYPE LIKE '%multiple_answer%');
SET @s := IF(@c = 0,
  "ALTER TABLE `test_questions` MODIFY COLUMN `question_type`
   ENUM('multiple_choice','multiple_answer','true_false','short_answer','long_answer')
   NOT NULL DEFAULT 'multiple_choice'",
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 2) scoring_policy for multiple_answer questions
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'test_questions'
             AND COLUMN_NAME = 'scoring_policy');
SET @s := IF(@c = 0,
  "ALTER TABLE `test_questions`
   ADD COLUMN `scoring_policy` ENUM('exact','partial') NOT NULL DEFAULT 'exact'
   COMMENT 'exact=all-or-nothing for multi-answer; partial=per-correct-option'
   AFTER `points`",
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 3) Optional marking rubric
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'test_questions'
             AND COLUMN_NAME = 'rubric');
SET @s := IF(@c = 0,
  "ALTER TABLE `test_questions`
   ADD COLUMN `rubric` TEXT DEFAULT NULL
   COMMENT 'Marking rubric shown to the marker for subjective questions'
   AFTER `scoring_policy`",
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 4-7) Subjective marking columns on test_responses
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'test_responses'
             AND COLUMN_NAME = 'marker_id');
SET @s := IF(@c = 0,
  "ALTER TABLE `test_responses`
   ADD COLUMN `marker_id`    INT UNSIGNED DEFAULT NULL AFTER `points_earned`,
   ADD COLUMN `marked_at`    DATETIME DEFAULT NULL     AFTER `marker_id`,
   ADD COLUMN `marker_notes` TEXT DEFAULT NULL         AFTER `marked_at`,
   ADD COLUMN `feedback`     TEXT DEFAULT NULL         AFTER `marker_notes`",
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 8-10) Objective/subjective split + finalization flag on test_attempts
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'test_attempts'
             AND COLUMN_NAME = 'objective_score');
SET @s := IF(@c = 0,
  "ALTER TABLE `test_attempts`
   ADD COLUMN `objective_score`  DECIMAL(7,2) DEFAULT NULL AFTER `percentage`,
   ADD COLUMN `subjective_score` DECIMAL(7,2) DEFAULT NULL AFTER `objective_score`,
   ADD COLUMN `is_finalized`     TINYINT(1) NOT NULL DEFAULT 0
     COMMENT '1 when all subjective questions have been marked'
     AFTER `subjective_score`",
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 11) Configured total marks on tests
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tests'
             AND COLUMN_NAME = 'total_marks');
SET @s := IF(@c = 0,
  "ALTER TABLE `tests`
   ADD COLUMN `total_marks` DECIMAL(7,2) DEFAULT NULL
   COMMENT 'Configured total; NULL = sum of question points'
   AFTER `passing_score`",
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 12) Index for marker lookups
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'test_responses'
             AND INDEX_NAME = 'idx_response_marker');
SET @s := IF(@c = 0,
  'ALTER TABLE `test_responses` ADD KEY `idx_response_marker` (`marker_id`,`marked_at`)',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 13) Index for finalized attempts
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'test_attempts'
             AND INDEX_NAME = 'idx_attempt_finalized');
SET @s := IF(@c = 0,
  'ALTER TABLE `test_attempts` ADD KEY `idx_attempt_finalized` (`test_id`,`is_finalized`)',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 14) Back-fill is_finalized=1 for existing graded attempts that have no
--     subjective questions (they were already fully auto-graded).
UPDATE `test_attempts` ta
SET ta.`is_finalized` = 1,
    ta.`objective_score` = COALESCE(ta.`objective_score`, ta.`score`)
WHERE ta.`status` = 'graded'
  AND ta.`is_finalized` = 0
  AND NOT EXISTS (
    SELECT 1 FROM `test_questions` tq
    WHERE tq.`test_id` = ta.`test_id`
      AND tq.`question_type` IN ('short_answer','long_answer')
  );
