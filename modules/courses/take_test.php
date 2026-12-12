<?php
/**
 * modules/courses/take_test.php
 * Handles all 5 question types. All scoring is server-side only.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();

$u = currentUser();

if (!$u['terms_accepted_at'] || !$u['media_consent']) {
    flash('error', 'Please complete your account activation before taking tests.');
    redirect(APP_URL . '/dashboard/');
}
if ($u['approval_status'] !== 'approved') {
    flash('error', 'Your account is pending approval.');
    redirect(APP_URL . '/dashboard/');
}
if (!in_array($u['role_slug'], ['participant', 'volunteer'], true)) {
    flash('error', 'Only participants can take tests.');
    redirect(APP_URL . '/dashboard/');
}

$testId = (int)($_GET['test_id'] ?? 0);
if (!$testId) { flash('error', 'Invalid test.'); redirect(APP_URL . '/dashboard/'); }

// Ensure Phase 3 + attempt-limit schema before reading test row
ensureAssessmentSchema();

$stmt = db()->prepare(
    'SELECT t.*, c.title AS course_title, c.id AS course_id, c.is_published
     FROM tests t JOIN courses c ON t.course_id = c.id
     WHERE t.id = ? AND t.is_active = 1'
);
$stmt->execute([$testId]);
$test = $stmt->fetch();

if (!$test || !$test['is_published']) {
    flash('error', 'Test not found or not available.');
    redirect(APP_URL . '/dashboard/');
}

$courseId = (int)$test['course_id'];

$stmt = db()->prepare('SELECT id FROM course_enrollments WHERE course_id = ? AND user_id = ? AND status = "active"');
$stmt->execute([$courseId, (int)$u['id']]);
if (!$stmt->fetch()) {
    flash('error', 'You must be enrolled in this course to take the test.');
    redirect(APP_URL . '/modules/courses/view.php?id=' . $courseId);
}

if ($test['test_type'] === 'post_test') {
    $ptChk = db()->prepare('SELECT id FROM tests WHERE course_id = ? AND test_type = "pre_test" AND is_active = 1 LIMIT 1');
    $ptChk->execute([$courseId]);
    if ($ptChk->fetchColumn()) {
        $stmt = db()->prepare(
            'SELECT ta.id FROM test_attempts ta JOIN tests t ON ta.test_id = t.id
             WHERE t.course_id = ? AND t.test_type = "pre_test" AND ta.user_id = ? AND ta.status = "graded" LIMIT 1'
        );
        $stmt->execute([$courseId, (int)$u['id']]);
        if (!$stmt->fetch()) {
            flash('error', 'Please complete the pre-test before taking the post-test.');
            redirect(APP_URL . '/modules/courses/view.php?id=' . $courseId);
        }
    }

    $cState = courseCompletionState($courseId, (int)$u['id']);
    if ((int)$cState['lessons_total'] > 0 && (int)$cState['lessons_done'] < (int)$cState['lessons_total']) {
        $rem = (int)$cState['lessons_total'] - (int)$cState['lessons_done'];
        flash('warning', 'Please complete all learning topics (' . $rem . ' remaining) before taking the post-test.');
        redirect(APP_URL . '/modules/courses/learn.php?course_id=' . $courseId);
    }
}

$maxAttempts = isset($test['max_attempts']) ? (int)$test['max_attempts'] : 1;
$attCountStmt = db()->prepare('SELECT COUNT(*) FROM test_attempts WHERE test_id = ? AND user_id = ? AND status = "graded"');
$attCountStmt->execute([$testId, (int)$u['id']]);
$gradedAttemptCount = (int)$attCountStmt->fetchColumn();
if ($maxAttempts > 0 && $gradedAttemptCount >= $maxAttempts) {
    flash('info', 'You have used all ' . $maxAttempts . ' allowed attempt' . ($maxAttempts === 1 ? '' : 's') . ' for this test.');
    redirect(APP_URL . '/modules/courses/results.php?course_id=' . $courseId);
}

$questions = [];
try {
    $stmt = db()->prepare('SELECT * FROM test_questions WHERE test_id = ? ORDER BY order_index, id');
    $stmt->execute([$testId]);
    $questions = $stmt->fetchAll();
    foreach ($questions as &$q) {
        $q['options'] = [];
        if (in_array($q['question_type'], ['multiple_choice','multiple_answer','true_false'], true)) {
            $s2 = db()->prepare('SELECT * FROM test_answer_options WHERE question_id = ? ORDER BY order_index');
            $s2->execute([(int)$q['id']]);
            $q['options'] = $s2->fetchAll();
        }
    }
    unset($q);
} catch (Throwable $e) {
    flash('error', 'Could not load test questions. Please try again.');
    redirect(APP_URL . '/modules/courses/view.php?id=' . $courseId);
}

if (!$questions) {
    flash('error', 'This test has no questions yet.');
    redirect(APP_URL . '/modules/courses/view.php?id=' . $courseId);
}

// Classify question types present
$hasSubjective = false;
$hasObjective  = false;
foreach ($questions as $q) {
    if (in_array($q['question_type'], ['short_answer','long_answer'], true)) $hasSubjective = true;
    else $hasObjective = true;
}

// ── Handle submission ──────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $attemptId = (int)($_POST['attempt_id'] ?? 0);
    $stmt = db()->prepare('SELECT * FROM test_attempts WHERE id = ? AND test_id = ? AND user_id = ? AND status = "in_progress"');
    $stmt->execute([$attemptId, $testId, (int)$u['id']]);
    $attempt = $stmt->fetch();

    if (!$attempt) {
        flash('error', 'Invalid test session. Please start the test again.');
        redirect(APP_URL . '/modules/courses/take_test.php?test_id=' . $testId);
    }

    // ── Idempotency: lock the attempt row so a racing double-submit can
    //    never grade or insert the same responses twice. ──
    try { db()->beginTransaction(); } catch (Throwable $e) {}
    try {
        $lock = db()->prepare('SELECT id, status FROM test_attempts WHERE id = ? FOR UPDATE');
        $lock->execute([$attemptId]);
        $locked = $lock->fetch();
        if (!$locked || $locked['status'] !== 'in_progress') {
            try { if (db()->inTransaction()) db()->rollBack(); } catch (Throwable $e) {}
            flash('info', 'Your answers for this test have already been submitted.');
            redirect(APP_URL . '/modules/courses/results.php?course_id=' . $courseId);
        }
    } catch (Throwable $e) {
        // Engine without row locks — continue (the unique response key below
        // still prevents duplicated marks).
    }

    $totalPoints     = 0.0;
    $objectiveEarned = 0.0;
    $subjectivePending = 0;

    foreach ($questions as $q) {
        $qId    = (int)$q['id'];
        $points = (float)$q['points'];
        $totalPoints += $points;
        $isCorrect       = null;
        $pointsEarned    = null;
        $selectedOptId   = null;
        $textAnswer      = null;

        $qType = $q['question_type'];

        if ($qType === 'multiple_choice') {
            $selectedOptId = (int)($_POST['q_' . $qId] ?? 0);
            if ($selectedOptId) {
                $s2 = db()->prepare('SELECT is_correct FROM test_answer_options WHERE id = ? AND question_id = ?');
                $s2->execute([$selectedOptId, $qId]);
                $opt = $s2->fetch();
                if ($opt) {
                    $isCorrect    = (bool)$opt['is_correct'];
                    $pointsEarned = $isCorrect ? $points : 0.0;
                    $objectiveEarned += $pointsEarned;
                }
            } else {
                $isCorrect    = false;
                $pointsEarned = 0.0;
            }

        } elseif ($qType === 'multiple_answer') {
            // Server-side: fetch all correct option IDs for this question
            $s2 = db()->prepare('SELECT id, is_correct FROM test_answer_options WHERE question_id = ? ORDER BY order_index');
            $s2->execute([$qId]);
            $allOpts = $s2->fetchAll();
            $correctIds  = array_map('intval', array_column(array_filter($allOpts, fn($o) => $o['is_correct']), 'id'));
            $submittedIds = array_map('intval', (array)($_POST['q_' . $qId] ?? []));
            sort($correctIds); sort($submittedIds);

            $policy = $q['scoring_policy'] ?? 'exact';
            if ($policy === 'partial' && count($correctIds) > 0) {
                $correctSelected = count(array_intersect($submittedIds, $correctIds));
                $wrongSelected   = count(array_diff($submittedIds, $correctIds));
                $net = max(0, $correctSelected - $wrongSelected);
                $pointsEarned = round($points * ($net / count($correctIds)), 2);
                $isCorrect    = ($pointsEarned >= $points);
            } else {
                // exact: all-or-nothing
                $isCorrect    = ($submittedIds === $correctIds);
                $pointsEarned = $isCorrect ? $points : 0.0;
            }
            $objectiveEarned += (float)$pointsEarned;
            // Store as comma-separated option IDs in text_answer for multi-answer
            $textAnswer    = implode(',', $submittedIds);
            $selectedOptId = null;

        } elseif ($qType === 'true_false') {
            $selectedOptId = (int)($_POST['q_' . $qId] ?? 0);
            if ($selectedOptId) {
                $s2 = db()->prepare('SELECT is_correct FROM test_answer_options WHERE id = ? AND question_id = ?');
                $s2->execute([$selectedOptId, $qId]);
                $opt = $s2->fetch();
                if ($opt) {
                    $isCorrect    = (bool)$opt['is_correct'];
                    $pointsEarned = $isCorrect ? $points : 0.0;
                    $objectiveEarned += $pointsEarned;
                }
            } else {
                $isCorrect    = false;
                $pointsEarned = 0.0;
            }

        } elseif ($qType === 'short_answer') {
            $textAnswer  = mb_substr(sanitize($_POST['q_' . $qId] ?? ''), 0, 1000);
            $isCorrect   = null;
            $pointsEarned = null; // pending human marking
            $subjectivePending++;

        } elseif ($qType === 'long_answer') {
            $textAnswer  = mb_substr(sanitize($_POST['q_' . $qId] ?? ''), 0, 5000);
            $isCorrect   = null;
            $pointsEarned = null; // pending human marking
            $subjectivePending++;
        }

        try {
            // INSERT IGNORE + UNIQUE(attempt_id, question_id): a repeat of the
            // same submission can never duplicate a response or its marks.
            db()->prepare(
                'INSERT IGNORE INTO test_responses (attempt_id, question_id, selected_option_id, text_answer, is_correct, points_earned)
                 VALUES (?,?,?,?,?,?)'
            )->execute([$attemptId, $qId, $selectedOptId ?: null, $textAnswer, $isCorrect, $pointsEarned]);
        } catch (Throwable $e) {
            error_log('Test response save error: ' . $e->getMessage());
        }
    }

    // ── Mark the attempt submitted, then recalculate EVERY stored score
    //    from the saved responses (server-side, canonical, idempotent). ──
    try {
        db()->prepare('UPDATE test_attempts SET status = "graded", submitted_at = NOW() WHERE id = ?')
            ->execute([$attemptId]);
    } catch (Throwable $e) {
        error_log('Test attempt update error: ' . $e->getMessage());
    }

    ensureResultsPublicationSchema();
    $autoPublish = (testPublishMode($test) === 'auto');
    if (!$autoPublish) {
        try {
            db()->prepare('UPDATE test_attempts SET is_published = 0, published_at = NULL WHERE id = ?')
                ->execute([$attemptId]);
        } catch (Throwable $e) {}
    }

    $fresh = recalculateAttemptScores($attemptId);
    $isFinalized = (int)($fresh['is_finalized'] ?? ($subjectivePending === 0 ? 1 : 0)) === 1;

    try { if (db()->inTransaction()) db()->commit(); } catch (Throwable $e) {}

    logActivity('test_submitted', 'Submitted ' . $test['test_type'] . ' for course ' . $courseId
        . ' — obj: ' . round($objectiveEarned, 1) . '/' . round($totalPoints, 1)
        . ($subjectivePending ? ' — ' . $subjectivePending . ' subjective pending' : ''), (int)$u['id']);

    // Course progress is NEVER forced by a submission alone: the sync applies
    // the real rules (chapters complete + post-test submitted AND finalized)
    // and also corrects any wrongly stored "completed" status.
    try { syncCourseCompletion((int)$courseId, (int)$u['id']); } catch (Throwable $e) {}

    // Immediate post-submission message (spec §2.4)
    if ($subjectivePending > 0) {
        flash('success', 'Your test has been submitted successfully. '
            . 'Your multiple-choice and true/false questions have been marked automatically. '
            . 'Your short-answer and long-answer questions are waiting for review by an authorized facilitator or administrator. '
            . 'Your final score, overall percentage, and pass/fail status will be updated when marking is complete.');
    } else {
        flash('success', 'Your test has been submitted successfully. '
            . 'All questions were marked automatically and your result is ready below.');
    }

    // BOTH test types go straight to the results page so the participant sees
    // marks, the question-type breakdown and pending-marking status at once.
    redirect(APP_URL . '/modules/courses/results.php?course_id=' . $courseId . '&submitted=1');
}

// ── Create/reuse attempt on GET (with server-side timer enforcement) ─────────
$timeLimitMinutes = (int)($test['time_limit_minutes'] ?? 0);
$limitSeconds     = $timeLimitMinutes > 0 ? $timeLimitMinutes * 60 : 0;
$remainingSeconds = $limitSeconds;

$stmt = db()->prepare(
    'SELECT id, TIMESTAMPDIFF(SECOND, started_at, NOW()) AS elapsed_sec
     FROM test_attempts
     WHERE test_id = ? AND user_id = ? AND status = "in_progress"
     ORDER BY started_at DESC LIMIT 1'
);
$stmt->execute([$testId, (int)$u['id']]);
$inProgressRow = $stmt->fetch();

if ($inProgressRow) {
    $attemptId = (int)$inProgressRow['id'];
    if ($limitSeconds > 0) {
        $elapsedSec = max(0, (int)($inProgressRow['elapsed_sec'] ?? 0));
        if ($elapsedSec >= $limitSeconds) {
            try {
                db()->prepare('UPDATE test_attempts SET status = "graded", submitted_at = NOW() WHERE id = ? AND status = "in_progress"')
                    ->execute([$attemptId]);
                recalculateAttemptScores($attemptId);
                syncCourseCompletion((int)$courseId, (int)$u['id']);
            } catch (Throwable $e) {
                error_log('Auto-close expired attempt error: ' . $e->getMessage());
            }
            flash('warning', 'Your previous test attempt exceeded the time limit and was closed automatically.');
            redirect(APP_URL . '/modules/courses/take_test.php?test_id=' . $testId);
        }
        $remainingSeconds = max(1, $limitSeconds - $elapsedSec);
    }
} else {
    $stmt = db()->prepare('INSERT INTO test_attempts (test_id, user_id, course_id, status) VALUES (?,?,?,"in_progress")');
    $stmt->execute([$testId, (int)$u['id'], $courseId]);
    $attemptId = (int)db()->lastInsertId();
}
$currentAttemptNumber = $gradedAttemptCount + 1;

$pageTitle = e($test['title']);
$ymdepProtectPage = true;
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/protection.php';
?>

<div class="page-header">
  <div class="container">
    <h1><?= e($test['title']) ?></h1>
    <p class="mb-0 text-white-50">
      <?= $test['test_type'] === 'pre_test' ? 'Pre-Test' : 'Post-Test' ?> &mdash;
      <?= e($test['course_title']) ?>
    </p>
  </div>
</div>

<div class="container py-4">
  <div class="row justify-content-center">
    <div class="col-lg-8">

      <div class="alert alert-light border d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div class="small">
          <span class="badge bg-primary me-2">Attempt #<?= (int)$currentAttemptNumber ?><?= $maxAttempts > 0 ? ' of ' . (int)$maxAttempts : ' (Unlimited)' ?></span>
          <?php if ($timeLimitMinutes > 0): ?>
            <span class="badge bg-warning text-dark"><i class="fa fa-stopwatch me-1"></i>Time remaining: <span id="timerDisplay"><?= gmdate('i:s', max(0, $remainingSeconds)) ?></span></span>
          <?php endif; ?>
        </div>
        <div class="d-flex align-items-center gap-2">
          <button type="button" class="btn btn-sm btn-outline-navy" id="btnTestFullscreen">
            <i class="fa fa-expand me-1"></i>Enter Fullscreen
          </button>
        </div>
      </div>

      <div class="alert alert-danger d-none mb-3" id="fsWarningBanner" role="alert">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
          <div>
            <i class="fa fa-triangle-exclamation me-2"></i>
            <strong>Fullscreen Exited:</strong> Please remain in fullscreen mode during this assessment. Leaving fullscreen or copying content may be flagged.
          </div>
          <button type="button" class="btn btn-sm btn-danger" id="btnResumeFullscreen">Return to Fullscreen</button>
        </div>
      </div>

      <div class="alert alert-warning py-2 small d-none mb-3" id="copyBlockToast">
        <i class="fa fa-shield-halved me-1"></i>Copying, cutting, and pasting are disabled during this assessment.
      </div>

      <?php if ($test['instructions']): ?>
        <div class="alert alert-info mb-4">
          <i class="fa fa-info-circle me-2"></i>
          <strong>Instructions:</strong> <?= renderRichHtml((string)$test['instructions']) ?>
        </div>
      <?php endif; ?>

      <?php if ($hasSubjective): ?>
        <div class="alert alert-warning mb-4">
          <i class="fa fa-clock me-2"></i>
          This assessment includes <strong>written questions</strong> that will be reviewed by a facilitator.
          Your final result will be available after marking is complete.
        </div>
      <?php endif; ?>

      <form method="post" action="<?= $_SERVER['PHP_SELF'] ?>?test_id=<?= $testId ?>" id="testForm" novalidate>
        <?= csrfField() ?>
        <input type="hidden" name="attempt_id" value="<?= $attemptId ?>">

        <?php foreach ($questions as $i => $q): ?>
          <div class="card card-shadow border-0 mb-4" data-ymdep-protected="1">
            <div class="card-body">
              <div class="d-flex align-items-start gap-3 mb-3">
                <span class="badge bg-navy" style="background:var(--navy)!important;min-width:32px;text-align:center;"><?= $i + 1 ?></span>
                <div class="flex-grow-1">
                  <div class="fw-600 mb-1"><?= renderRichHtml((string)$q['question_text']) ?></div>
                  <div class="small text-gray">
                    <?= number_format((float)$q['points'], 1) ?> mark<?= $q['points'] != 1 ? 's' : '' ?>
                    <?php
                    $typeLabel = match($q['question_type']) {
                        'multiple_choice' => '',
                        'multiple_answer' => ' &mdash; select all that apply',
                        'true_false'      => '',
                        'short_answer'    => ' &mdash; written answer (human-marked)',
                        'long_answer'     => ' &mdash; extended written answer (human-marked)',
                        default           => '',
                    };
                    echo $typeLabel;
                    ?>
                  </div>
                </div>
              </div>

              <?php if ($q['question_type'] === 'multiple_choice' && $q['options']): ?>
                <div class="ms-4">
                  <?php foreach ($q['options'] as $opt): ?>
                    <div class="form-check mb-2">
                      <input class="form-check-input" type="radio"
                             name="q_<?= $q['id'] ?>" id="opt_<?= $opt['id'] ?>" value="<?= $opt['id'] ?>">
                      <label class="form-check-label" for="opt_<?= $opt['id'] ?>"><?= e($opt['option_text']) ?></label>
                    </div>
                  <?php endforeach; ?>
                </div>

              <?php elseif ($q['question_type'] === 'multiple_answer' && $q['options']): ?>
                <div class="ms-4">
                  <div class="small text-muted mb-2"><i class="fa fa-info-circle me-1"></i>Select all correct answers.</div>
                  <?php foreach ($q['options'] as $opt): ?>
                    <div class="form-check mb-2">
                      <input class="form-check-input" type="checkbox"
                             name="q_<?= $q['id'] ?>[]" id="opt_<?= $opt['id'] ?>" value="<?= $opt['id'] ?>">
                      <label class="form-check-label" for="opt_<?= $opt['id'] ?>"><?= e($opt['option_text']) ?></label>
                    </div>
                  <?php endforeach; ?>
                </div>

              <?php elseif ($q['question_type'] === 'true_false' && $q['options']): ?>
                <div class="ms-4">
                  <?php foreach ($q['options'] as $opt): ?>
                    <div class="form-check mb-2">
                      <input class="form-check-input" type="radio"
                             name="q_<?= $q['id'] ?>" id="opt_<?= $opt['id'] ?>" value="<?= $opt['id'] ?>">
                      <label class="form-check-label" for="opt_<?= $opt['id'] ?>"><?= e($opt['option_text']) ?></label>
                    </div>
                  <?php endforeach; ?>
                </div>

              <?php elseif ($q['question_type'] === 'short_answer'): ?>
                <div class="ms-4">
                  <textarea class="form-control" name="q_<?= $q['id'] ?>"
                            rows="3" maxlength="1000"
                            placeholder="Write your answer here (max 1000 characters)..."></textarea>
                  <div class="small text-muted mt-1"><i class="fa fa-clock me-1"></i>This answer will be reviewed by your facilitator.</div>
                </div>

              <?php elseif ($q['question_type'] === 'long_answer'): ?>
                <div class="ms-4">
                  <textarea class="form-control" name="q_<?= $q['id'] ?>"
                            rows="6" maxlength="5000"
                            placeholder="Write your detailed answer here (max 5000 characters)..."></textarea>
                  <div class="small text-muted mt-1"><i class="fa fa-clock me-1"></i>This answer will be reviewed by your facilitator.</div>
                </div>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>

        <div class="card card-shadow border-0">
          <div class="card-body text-center">
            <p class="text-gray mb-3">
              <i class="fa fa-info-circle me-1"></i>
              Once submitted, you cannot change your answers.
              <?php if ($hasSubjective): ?>
                Written answers will be reviewed by a facilitator before your final result is available.
              <?php endif; ?>
            </p>
            <button type="submit" class="btn btn-navy btn-lg px-5"
                    onclick="return confirm('Submit your answers? You cannot change them after submission.')">
              <i class="fa fa-paper-plane me-2"></i>Submit Test
            </button>
            <a href="<?= APP_URL ?>/modules/courses/view.php?id=<?= $courseId ?>"
               class="btn btn-outline-secondary btn-lg ms-2">Cancel</a>
          </div>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
(function() {
    var form = document.getElementById('testForm');
    var submitting = false;
    if (form) {
        form.addEventListener('submit', function() { submitting = true; });
        var toast = document.getElementById('copyBlockToast');
        var showCopyToast = function() {
            if (!toast) return;
            toast.classList.remove('d-none');
            clearTimeout(toast._t);
            toast._t = setTimeout(function() { toast.classList.add('d-none'); }, 3500);
        };
        ['copy', 'cut', 'paste', 'contextmenu'].forEach(function(ev) {
            form.addEventListener(ev, function(e) {
                e.preventDefault();
                showCopyToast();
            });
        });
    }

    var fsEntered = false;
    var fsWarn = document.getElementById('fsWarningBanner');
    var btnFs = document.getElementById('btnTestFullscreen');
    var btnResumeFs = document.getElementById('btnResumeFullscreen');
    function requestFs() {
        var el = document.documentElement;
        if (!el.requestFullscreen) return;
        Promise.resolve(el.requestFullscreen()).then(function() {
            fsEntered = true;
            if (fsWarn) fsWarn.classList.add('d-none');
        }).catch(function() {});
    }
    if (btnFs) btnFs.addEventListener('click', requestFs);
    if (btnResumeFs) btnResumeFs.addEventListener('click', requestFs);
    document.addEventListener('fullscreenchange', function() {
        if (!submitting && fsEntered && !document.fullscreenElement && fsWarn) {
            fsWarn.classList.remove('d-none');
        } else if (document.fullscreenElement && fsWarn) {
            fsWarn.classList.add('d-none');
        }
    });

    <?php if ($timeLimitMinutes > 0): ?>
    var seconds = <?= (int)$remainingSeconds ?>;
    var display = document.getElementById('timerDisplay');
    function renderTimer() {
        if (!display) return;
        var h = Math.floor(seconds / 3600);
        var m = Math.floor((seconds % 3600) / 60);
        var s = Math.max(0, seconds % 60);
        display.textContent = (h > 0 ? h + ':' : '') + (h > 0 && m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
        if (seconds <= 60) display.classList.add('text-danger');
    }
    renderTimer();
    var interval = setInterval(function() {
        seconds--;
        renderTimer();
        if (seconds <= 0) {
            clearInterval(interval);
            submitting = true;
            if (form) form.submit();
        }
    }, 1000);
    <?php endif; ?>
})();
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
