<?php
/**
 * modules/courses/tests.php - Manage Pre-test and Post-test for a Course
 */
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/tinmce.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Course Tests';

$courseId = (int)($_GET['id'] ?? $_GET['course_id'] ?? 0);

if (!$courseId) {
    redirect(APP_URL . '/modules/courses/index.php');
}

// Get course details
$stmt = db()->prepare('SELECT c.*, d.name AS department_name FROM courses c JOIN departments d ON c.department_id = d.id WHERE c.id = ?');
$stmt->execute([$courseId]);
$course = $stmt->fetch();

if (!$course) {
    flash('error', 'Course not found.');
    redirect(APP_URL . '/modules/courses/index.php');
}

// Check permissions — an approved facilitator may only manage courses of their
// OWN department; admins manage everything. Mentors/participants may not.
if (!isAdmin() && !canManageCourse($course, $u)) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

// Add assessment & result-publication columns on demand (non-destructive).
ensureAssessmentSchema();
ensureResultsPublicationSchema();

// Get existing tests
$tests = [];
try {
    $stmt = db()->prepare('SELECT * FROM tests WHERE course_id = ? ORDER BY test_type, created_at');
    $stmt->execute([$courseId]);
    $tests = $stmt->fetchAll();
} catch (Throwable $e) {}

// Handle test creation/update
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action = sanitize($_POST['action'] ?? '');

    /* ------------------------------------------------------------------
       YMDEP: result publication control (facilitator / admin only).
       Only the VISIBILITY of an existing mark changes here — grading itself
       is untouched. 'auto' keeps today's behaviour (marks appear immediately);
       'manual' hides them until someone presses Publish.
       ------------------------------------------------------------------ */
    if ($action === 'publish_mode' || $action === 'publish_results') {
        $targetTestId = (int)($_POST['test_id'] ?? 0);
        $belongs = false;
        foreach ($tests as $t) {
            if ((int)$t['id'] === $targetTestId) { $belongs = true; break; }
        }
        if (!$belongs) {
            flash('error', 'That test does not belong to this course.');
        } elseif ($action === 'publish_mode') {
            $mode = sanitize($_POST['publish_mode'] ?? 'auto');
            if (setTestPublishMode($targetTestId, $mode)) {
                if ($mode === 'manual') {
                    setTestResultsPublished($targetTestId, false, (int)$u['id']);
                }
                flash('success', 'Results for this test are now '
                    . ($mode === 'manual' ? 'hidden until you publish them.' : 'published automatically after submission.'));
                logActivity('test_publish_mode', 'Set publish mode ' . $mode . ' on test #' . $targetTestId, (int)$u['id']);
            } else {
                flash('error', 'Could not update the publication setting.');
            }
        } else {
            $publish = ($_POST['publish'] ?? '1') === '1';
            if (setTestResultsPublished($targetTestId, $publish, (int)$u['id'])) {
                flash('success', $publish
                    ? 'Results published. Participants can now see their marks.'
                    : 'Results hidden from participants.');
                logActivity('test_publish_results', ($publish ? 'Published' : 'Hid') . ' results for test #' . $targetTestId, (int)$u['id']);
            } else {
                flash('error', 'Could not update the results.');
            }
        }
        redirect(APP_URL . '/modules/courses/tests.php?id=' . $courseId);
    }

    if ($action === 'update_attempts') {
        $targetTestId = (int)($_POST['test_id'] ?? 0);
        $maxAttempts  = max(0, min(50, (int)($_POST['max_attempts'] ?? 1)));
        try {
            db()->prepare('UPDATE tests SET max_attempts = ? WHERE id = ? AND course_id = ?')
                ->execute([$maxAttempts, $targetTestId, $courseId]);
            flash('success', 'Attempt limit updated (' . ($maxAttempts === 0 ? 'Unlimited' : $maxAttempts . ' attempt(s)') . ').');
        } catch (Throwable $e) {
            error_log('Update test max_attempts error: ' . $e->getMessage());
            flash('error', 'Could not update attempt limit.');
        }
        redirect(APP_URL . '/modules/courses/tests.php?id=' . $courseId);
    }

    if ($action === 'create_test') {
        $testType     = sanitize($_POST['test_type'] ?? '');
        $title        = sanitize($_POST['title'] ?? '');
        $instructions = ymdep_tinmce_sanitize($_POST['instructions'] ?? '');
        $timeLimit    = (int)($_POST['time_limit'] ?? 0);
        $maxAttempts  = max(0, min(50, (int)($_POST['max_attempts'] ?? 1)));
        $passingScore = (float)($_POST['passing_score'] ?? 0);

        if (!in_array($testType, ['pre_test', 'post_test'], true)) {
            flash('error', 'Invalid test type.');
        } elseif (mb_strlen($title) < 3) {
            flash('error', 'Test title is required.');
        } else {
            try {
                $stmt = db()->prepare(
                    'INSERT INTO tests (course_id, title, test_type, instructions, time_limit_minutes, max_attempts, passing_score)
                     VALUES (?,?,?,?,?,?,?)'
                );
                $stmt->execute([$courseId, $title, $testType, $instructions ?: null, $timeLimit ?: null, $maxAttempts, $passingScore ?: null]);
                flash('success', ucfirst(str_replace('_', '-', $testType)) . ' created successfully.');
                redirect(APP_URL . '/modules/courses/tests.php?id=' . $courseId);
            } catch (PDOException $e) {
                error_log('Test creation error: ' . $e->getMessage());
                flash('error', 'Failed to create test. Please try again.');
            }
        }
    } elseif ($action === 'delete_test') {
        $testId = (int)($_POST['test_id'] ?? 0);
        if ($testId) {
            try {
                db()->prepare('DELETE FROM tests WHERE id = ? AND course_id = ?')->execute([$testId, $courseId]);
                flash('success', 'Test deleted successfully.');
                redirect(APP_URL . '/modules/courses/tests.php?id=' . $courseId);
            } catch (PDOException $e) {
                error_log('Test deletion error: ' . $e->getMessage());
                flash('error', 'Failed to delete test.');
            }
        }
    }
}
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-clipboard-list me-2"></i>Course Tests</h6>
    <p class="text-gray mb-0 small">Manage pre-test and post-test for: <?= e($course['title']) ?></p>
  </div>
  <div class="d-flex gap-2">
    <a href="<?= APP_URL ?>/modules/courses/edit.php?id=<?= $courseId ?>" class="btn btn-outline-secondary btn-sm">
      <i class="fa fa-arrow-left me-1"></i>Back to Course
    </a>
  </div>
</div>

<?= flashHtml() ?>

<div class="row g-4">
  <div class="col-lg-4">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-plus me-2"></i>Create New Test</h6>
      </div>
      <div class="card-body">
        <form method="post" action="<?= $_SERVER['PHP_SELF'] ?>?id=<?= $courseId ?>" novalidate>
          <?= csrfField() ?>
          <input type="hidden" name="action" value="create_test">
          
          <div class="mb-3">
            <label class="form-label" for="test_type">Test Type *</label>
            <select class="form-select" id="test_type" name="test_type" required>
              <option value="pre_test">Pre-test</option>
              <option value="post_test">Post-test</option>
            </select>
          </div>
          
          <div class="mb-3">
            <label class="form-label" for="title">Test Title *</label>
            <input class="form-control" type="text" id="title" name="title" required maxlength="200" placeholder="e.g., Digital Literacy Pre-test">
          </div>
          
          <div class="mb-3">
            <label class="form-label" for="instructions">Instructions</label>
            <textarea class="form-control tinmce" id="instructions" name="instructions" data-upload-subdir="courses" rows="4" placeholder="Instructions for participants..."></textarea>
          </div>
          
          <div class="row">
            <div class="col-6">
              <div class="mb-3">
                <label class="form-label" for="time_limit">Time Limit (minutes)</label>
                <input class="form-control" type="number" id="time_limit" name="time_limit" min="1" placeholder="Optional">
              </div>
            </div>
            <div class="col-6">
              <div class="mb-3">
                <label class="form-label" for="passing_score">Passing Score (%)</label>
                <input class="form-control" type="number" id="passing_score" name="passing_score" min="0" max="100" step="0.1" placeholder="Optional">
              </div>
            </div>
            <div class="col-12">
              <div class="mb-3">
                <label class="form-label" for="max_attempts">Attempt Limit (0 = Unlimited)</label>
                <input class="form-control" type="number" id="max_attempts" name="max_attempts" min="0" max="50" value="1">
                <div class="form-text">How many graded submissions a participant may make (default: 1).</div>
              </div>
            </div>
          </div>
          
          <button class="btn btn-navy w-100" type="submit"><i class="fa fa-plus me-2"></i>Create Test</button>
        </form>
      </div>
    </div>
  </div>
  
  <div class="col-lg-8">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-list me-2"></i>Existing Tests</h6>
      </div>
      <div class="card-body pt-0">
        <?php if ($tests): ?>
          <div class="table-responsive">
            <table class="table table-hover align-middle">
              <thead class="table-light">
                <tr>
                  <th>Type</th>
                  <th>Title</th>
                  <th>Questions</th>
                  <th>Time Limit</th>
                  <th>Attempts</th>
                  <th>Passing Score</th>
                  <th>Results Visibility</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($tests as $test): 
                  $questionCount = 0;
                  try {
                      $stmt = db()->prepare('SELECT COUNT(*) FROM test_questions WHERE test_id = ?');
                      $stmt->execute([(int)$test['id']]);
                      $questionCount = (int)$stmt->fetchColumn();
                  } catch (Throwable $e) {}
                  // Result publication state for this test.
                  $mode = testPublishMode($test);
                  $gradedCount = 0;
                  $publishedCount = 0;
                  try {
                      $stmt = db()->prepare('SELECT COUNT(*) AS total,
                                                    COALESCE(SUM(CASE WHEN is_published = 1 THEN 1 ELSE 0 END),0) AS pub
                                             FROM test_attempts WHERE test_id = ? AND status = "graded"');
                      $stmt->execute([(int)$test['id']]);
                      $agg = $stmt->fetch() ?: ['total' => 0, 'pub' => 0];
                      $gradedCount = (int)$agg['total'];
                      $publishedCount = (int)$agg['pub'];
                  } catch (Throwable $e) {}
                ?>
                  <tr>
                    <td>
                      <span class="badge bg-<?= $test['test_type'] === 'pre_test' ? 'info' : 'success' ?>">
                        <?= $test['test_type'] === 'pre_test' ? 'Pre-test' : 'Post-test' ?>
                      </span>
                    </td>
                    <td>
                      <div class="fw-600"><?= e($test['title']) ?></div>
                      <div class="small text-gray"><?= e(mb_strimwidth(trim(strip_tags((string)$test['instructions'])), 0, 50, '…')) ?></div>
                    </td>
                    <td><?= $questionCount ?></td>
                    <td><?= $test['time_limit_minutes'] ? $test['time_limit_minutes'] . ' min' : 'No limit' ?></td>
                    <td>
                      <?php $curMaxAttempts = isset($test['max_attempts']) ? (int)$test['max_attempts'] : 1; ?>
                      <form method="post" class="d-flex align-items-center gap-1 mb-0">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update_attempts">
                        <input type="hidden" name="test_id" value="<?= (int)$test['id'] ?>">
                        <input class="form-control form-control-sm" type="number" name="max_attempts"
                               value="<?= $curMaxAttempts ?>" min="0" max="50" style="width:68px;"
                               aria-label="Maximum attempts (0 for unlimited)" title="0 = unlimited">
                        <button class="btn btn-sm btn-outline-secondary" type="submit" title="Save attempt limit">
                          <i class="fa fa-check"></i>
                        </button>
                      </form>
                      <div class="small text-muted mt-1"><?= $curMaxAttempts === 0 ? 'Unlimited' : $curMaxAttempts . ' max' ?></div>
                    </td>
                    <td><?= $test['passing_score'] ? $test['passing_score'] . '%' : 'N/A' ?></td>
                    <td>
                      <form method="post" class="d-flex align-items-center gap-1 mb-0">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="publish_mode">
                        <input type="hidden" name="test_id" value="<?= (int)$test['id'] ?>">
                        <select class="form-select form-select-sm" name="publish_mode" style="width:104px;"
                                aria-label="Result publication mode">
                          <option value="auto"   <?= $mode === 'auto' ? 'selected' : '' ?>>Auto</option>
                          <option value="manual" <?= $mode === 'manual' ? 'selected' : '' ?>>Manual</option>
                        </select>
                        <button class="btn btn-sm btn-outline-navy" type="submit" title="Save publication mode">
                          <i class="fa fa-floppy-disk"></i>
                        </button>
                      </form>
                      <div class="small text-gray mt-1">
                        <?php if ($mode === 'auto'): ?>
                          <i class="fa fa-circle-check text-success me-1"></i>Visible after submission
                        <?php else: ?>
                          <i class="fa fa-lock me-1"></i>Hidden until published
                        <?php endif; ?>
                      </div>
                      <?php if ($gradedCount > 0): ?>
                        <form method="post" class="d-flex align-items-center gap-1 mt-1 mb-0">
                          <?= csrfField() ?>
                          <input type="hidden" name="action" value="publish_results">
                          <input type="hidden" name="test_id" value="<?= (int)$test['id'] ?>">
                          <input type="hidden" name="publish" value="<?= $publishedCount >= $gradedCount ? '0' : '1' ?>">
                          <span class="small text-gray"><?= $publishedCount ?>/<?= $gradedCount ?></span>
                          <button class="btn btn-sm btn-outline-<?= $publishedCount >= $gradedCount ? 'secondary' : 'success' ?>"
                                  type="submit"
                                  title="<?= $publishedCount >= $gradedCount ? 'Hide these results from participants' : 'Publish these results to participants' ?>">
                            <?= $publishedCount >= $gradedCount ? 'Unpublish' : 'Publish' ?>
                          </button>
                        </form>
                      <?php endif; ?>
                    </td>
                    <td>
                      <div class="btn-group">
                        <a href="<?= APP_URL ?>/modules/courses/test_questions.php?test_id=<?= $test['id'] ?>" class="btn btn-sm btn-outline-primary">
                          <i class="fa fa-question-circle"></i> Questions
                        </a>
                        <?php
                        // Show Mark Responses button if there are pending subjective responses
                        $pendingSubj = 0;
                        try {
                            $ps = db()->prepare(
                                'SELECT COUNT(*) FROM test_responses tr
                                 JOIN test_attempts ta ON ta.id = tr.attempt_id
                                 JOIN test_questions tq ON tq.id = tr.question_id
                                 WHERE ta.test_id = ? AND ta.status = "graded"
                                   AND tq.question_type IN ("short_answer","long_answer")
                                   AND tr.points_earned IS NULL'
                            );
                            $ps->execute([(int)$test['id']]);
                            $pendingSubj = (int)$ps->fetchColumn();
                        } catch (Throwable $e) {}
                        if ($pendingSubj > 0):
                        ?>
                          <?php
                          // Get first attempt needing marking
                          $firstPending = null;
                          try {
                              $fp = db()->prepare(
                                  'SELECT DISTINCT ta.id FROM test_attempts ta
                                   JOIN test_responses tr ON tr.attempt_id = ta.id
                                   JOIN test_questions tq ON tq.id = tr.question_id
                                   WHERE ta.test_id = ? AND ta.status = "graded"
                                     AND tq.question_type IN ("short_answer","long_answer")
                                     AND tr.points_earned IS NULL LIMIT 1'
                              );
                              $fp->execute([(int)$test['id']]);
                              $firstPending = $fp->fetchColumn();
                          } catch (Throwable $e) {}
                          ?>
                          <?php if ($firstPending): ?>
                            <a href="<?= APP_URL ?>/modules/courses/mark_responses.php?attempt_id=<?= (int)$firstPending ?>" class="btn btn-sm btn-warning">
                              <i class="fa fa-pen"></i> Mark <span class="badge bg-dark ms-1"><?= $pendingSubj ?></span>
                            </a>
                          <?php endif; ?>
                        <?php endif; ?>
                        <form method="post" class="d-inline">
                          <?= csrfField() ?>
                          <input type="hidden" name="action" value="delete_test">
                          <input type="hidden" name="test_id" value="<?= $test['id'] ?>">
                          <button class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this test? All questions will be deleted.')">
                            <i class="fa fa-trash"></i>
                          </button>
                        </form>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php else: ?>
          <p class="text-gray mb-0 py-4 text-center">No tests created yet. Create a pre-test and post-test for this course.</p>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>