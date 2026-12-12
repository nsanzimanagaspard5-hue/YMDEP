#!/usr/bin/env python3
import sys

with open(r'C:\Users\USER\Desktop\Ymdep-project1\htdocs\includes\attendance.php', 'r', encoding='utf-8') as f:
    content = f.read()

# New course progression functions to append at the end
new_functions = '''

// ══════════════════════════════════════════════════════════════
// COURSE PROGRESSION TRACKING (Phase 5)
// ══════════════════════════════════════════════════════════════

/** Track course progress for a user in a course.
 * Records completion of a lesson or test attempt.
 *
 * @param int $courseId Course ID
 * @param int $userId User ID
 * @param string $eventType 'lesson_completed' or 'test_completed'
 * @param string $eventKey Unique dedupe key
 * @param string $status 'completed' or 'failed'
 * @param int|null $score Score percentage (for tests)
 * @param string|null $completedAt ISO datetime (defaults to now)
 * @return bool true on success
 */
function recordCourseProgress(int $courseId, int $userId, string $eventType, string $eventKey, string $status, ?int $score = null, ?string $completedAt = null): bool {
    if ($courseId <= 0 || $userId <= 0) return false;
    if (!in_array($eventType, ['lesson_completed', 'test_completed'], true)) return false;
    if ($status !== 'completed' && $status !== 'failed') return false;
    
    $completedAt = $completedAt !== null ? $completedAt : ymdepKigaliNow();
    $scoreParam = $score !== null ? $score : 0;
    
    try {
        // Record the progress event
        $stmt = db()->prepare(
            'INSERT INTO attendance
                (session_id, user_id, course_id, source, event_key, status, score, notes, exit_time, duration_minutes, attendance_type)
            VALUES
                (NULL, ?, ?, \'COURSE_ENROLLMENT\', ?, ?, ?, \'Lesson progress recorded\', NULL, NULL, \'present\')'
        );
        $ok = $stmt->execute([$userId, $eventKey, $status, $scoreParam]);
        if (!$ok) return false;
        
        // Update or insert course progress record
        // Use INSERT ... ON DUPLICATE KEY UPDATE for idempotency
        $stmt2 = db()->prepare(
            'INSERT INTO course_progress (course_id, user_id, last_accessed, status, score, completed_at)
            VALUES (?, ?, NOW(), ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                last_accessed = NOW(),
                status = VALUES(status),
                score = VALUES(score),
                completed_at = VALUES(completed_at)'
        );
        $ok2 = $stmt2->execute([$courseId, $userId, $status, $scoreParam, $completedAt]);
        return $ok2 ? true : false;
    } catch (Throwable $e) {
        error_log('recordCourseProgress: ' . $e->getMessage());
        return false;
    }
}

/** Get course progress for a user in a specific course. */
function getCourseProgress(int $courseId, int $userId): array {
    $courseId = (int)$courseId;
    $userId = (int)$userId;
    
    try {
        $stmt = db()->prepare(
            'SELECT cp.*, u.first_name, u.last_name, r.slug AS role_slug
            FROM course_progress cp
            JOIN users u ON u.id = cp.user_id
            LEFT JOIN roles r ON r.id = u.role_id
            WHERE cp.course_id = ? AND cp.user_id = ?
            ORDER BY cp.completed_at DESC LIMIT 1'
        );
        $stmt->execute([$courseId, $userId]);
        $row = $stmt->fetch();
        
        if (!$row) return [
            'course_id' => $courseId,
            'user_id' => $userId,
            'progress_percentage' => 0,
            'lessons_completed' => 0,
            'lessons_total' => 0,
            'test_attempts' => 0,
            'tests_passed' => 0,
            'last_accessed' => null,
            'status' => 'not_started',
            'role_slug' => '',
            'user_name' => '',
        ];
        
        // Count lessons and tests from attendance events
        $attStmt = db()->prepare(
            'SELECT 
                SUM(CASE WHEN source = \'COURSE_ENROLLMENT\' AND status = \'completed\' THEN 1 ELSE 0 END) AS lessons_completed,
                COUNT(*) AS lessons_total
            FROM attendance
            WHERE course_id = ? AND user_id = ?'
        );
        $attStmt->execute([$courseId, $userId]);
        $attRow = $attStmt->fetch();
        
        $testStmt = db()->prepare(
            'SELECT 
                COUNT(*) AS test_attempts,
                SUM(CASE WHEN status = \'completed\' AND score >= 50 THEN 1 ELSE 0 END) AS tests_passed
            FROM attendance
            WHERE course_id = ? AND user_id = ? AND source = \'COURSE_ENROLLMENT\'
            AND event_key LIKE \'TEST_%\''
        );
        $testStmt->execute([$courseId, $userId]);
        $testRow = $testStmt->fetch();
        
        $totalLessons = (int)($attRow['lessons_total'] ?? 0);
        $completedLessons = (int)($attRow['lessons_completed'] ?? 0);
        $progressPct = $totalLessons > 0 ? round(($completedLessons / $totalLessons) * 100) : 0;
        
        return [
            'course_id' => $courseId,
            'user_id' => $userId,
            'progress_percentage' => min(100, max(0, $progressPct)),
            'lessons_completed' => $completedLessons,
            'lessons_total' => $totalLessons,
            'test_attempts' => (int)($testRow['test_attempts'] ?? 0),
            'tests_passed' => (int)($testRow['tests_passed'] ?? 0),
            'last_accessed' => $row['last_accessed'] ?? null,
            'status' => $row['status'] ?? 'not_started',
            'role_slug' => $row['role_slug'] ?? '',
            'user_name' => $row['first_name'] . ' ' . $row['last_name'],
        ];
    } catch (Throwable $e) {
        error_log('getCourseProgress: ' . $e->getMessage());
        return [
            'course_id' => $courseId,
            'user_id' => $userId,
            'progress_percentage' => 0,
            'lessons_completed' => 0,
            'lessons_total' => 0,
            'test_attempts' => 0,
            'tests_passed' => 0,
            'last_accessed' => null,
            'status' => 'not_started',
            'role_slug' => '',
            'user_name' => '',
        ];
    }
}

/** Mark a lesson as completed for a user in a course. */
function markLessonCompleted(int $courseId, int $userId, string $lessonKey): bool {
    return recordCourseProgress($courseId, $userId, 'lesson_completed', $lessonKey, 'completed');
}

/** Mark a test as completed for a user in a course. */
function markTestCompleted(int $courseId, int $userId, string $testKey, int $score): bool {
    return recordCourseProgress($courseId, $userId, 'test_completed', $testKey, 'completed', $score);
}

/** Get the overall progress of all courses for a user. */
function getUserCourseProgress(int $userId): array {
    $userId = (int)$userId;
    
    try {
        // Get all courses the user has progress on
        $stmt = db()->prepare(
            'SELECT DISTINCT course_id FROM course_progress WHERE user_id = ?'
        );
        $stmt->execute([$userId]);
        $courseIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        $progress = [];
        foreach ($courseIds as $courseId) {
            $progress[] = getCourseProgress((int)$courseId, $userId);
        }
        
        // Calculate overall statistics
        $totalCourses = count($progress);
        $totalProgress = array_sum(array_column($progress, 'progress_percentage'));
        $overallPct = $totalCourses > 0 ? round($totalProgress / $totalCourses) : 0;
        
        return [
            'user_id' => $userId,
            'total_courses' => $totalCourses,
            'overall_progress_percentage' => $overallPct,
            'course_progress' => $progress,
        ];
    } catch (Throwable $e) {
        error_log('getUserCourseProgress: ' . $e->getMessage());
        return [
            'user_id' => $userId,
            'total_courses' => 0,
            'overall_progress_percentage' => 0,
            'course_progress' => [],
        ];
    }
}
''';

# Append to the file
with open(r'C:\Users\USER\Desktop\Ymdep-project1\htdocs\includes\attendance.php', 'w', encoding='utf-8') as f:
    f.write(content + new_functions)
print('Course progression functions appended successfully')
sys.exit(0)
PYEOF