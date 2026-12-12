<?php
/**
 * modules/courses/mark_responses.php
 * Facilitator/admin assessment marking interface.
 * Shows every question in the assessment, submitted answers, auto-awarded marks,
 * and allows authorized facilitators/admins to award marks for written answers,
 * give question feedback, and add overall assessment comments.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Mark Responses';

$attemptId = (int)($_GET['attempt_id'] ?? 0);
if (!$attemptId) {
    flash('error', 'Invalid assessment attempt.');
    redirect(APP_URL . '/modules/courses/index.php');
}

ensureAssessmentSchema();
ensureResultsPublicationSchema();

// Fetch attempt details with department, course, test, and participant info
$stmt = db()->prepare(
    'SELECT ta.*, t.title AS test_title, t.test_type, t.course_id, t.passing_score,
            t.publish_mode, t.results_published,
            c.title AS course_title, c.facilitator_id, c.department_id,
            d.name AS department_name,
            u.id AS participant_id, u.first_name, u.last_name, u.email
     FROM test_attempts ta
     JOIN tests t ON t.id = ta.test_id
     JOIN courses c ON c.id = t.course_id
     LEFT JOIN departments d ON d.id = c.department_id
     JOIN users u ON u.id = ta.user_id
     WHERE ta.id = ?'
);
$stmt->execute([$attemptId]);
$attempt = $stmt->fetch();

if (!$attempt) {
    flash('error', 'Assessment attempt not found.');
    redirect(APP_URL . '/modules/courses/index.php');
}

// Authorization check:
// Admins retain cross-department access.
// Facilitators can ONLY manage & mark within their authorized department.
// Mentors have read-only view access if within their department, but cannot award marks.
// Participants are denied completely.
$isAdm = isAdmin();
$role = (string)($u['role_slug'] ?? '');
$isFac = ($role === 'facilitator' && ($u['approval_status'] ?? '') === 'approved' && canManageCourse($attempt, $u));
$isMentor = ($role === 'mentor' && ($u['approval_status'] ?? '') === 'approved'
             && facilitatorDepartmentId($u) > 0
             && (int)$attempt['department_id'] === facilitatorDepartmentId($u));

if (!$isAdm && !$isFac && !$isMentor) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$canMark = ($isAdm || $isFac);

// Fetch EVERY question in the assessment along with the participant's submitted response
$stmt = db()->prepare(
    'SELECT tq.id AS question_id, tq.question_text, tq.question_type, tq.points AS max_points,
            tq.rubric, tq.scoring_policy, tq.order_index,
            tr.id AS response_id, tr.selected_option_id, tr.text_answer, tr.is_correct,
            tr.points_earned, tr.marker_id, tr.marked_at, tr.marker_notes, tr.feedback,
            mk.first_name AS marker_first, mk.last_name AS marker_last
     FROM test_questions tq
     LEFT JOIN test_responses tr ON tr.question_id = tq.id AND tr.attempt_id = ?
     LEFT JOIN users mk ON mk.id = tr.marker_id
     WHERE tq.test_id = ?
     ORDER BY tq.order_index, tq.id'
);
$stmt->execute([$attemptId, (int)$attempt['test_id']]);
$questions = $stmt->fetchAll();

// For objective questions, fetch answer options so we can display the submitted answer text and correct answer
foreach ($questions as &$q) {
    $q['options'] = [];
    $q['submitted_text'] = '';
    $q['correct_text']   = '';

    if (in_array($q['question_type'], ['multiple_choice', 'multiple_answer', 'true_false'], true)) {
        try {
            $sOpts = db()->prepare('SELECT id, option_text, is_correct FROM test_answer_options WHERE question_id = ? ORDER BY order_index, id');
            $sOpts->execute([(int)$q['question_id']]);
            $opts = $sOpts->fetchAll();
            $q['options'] = $opts;

            $corr = [];
            foreach ($opts as $o) {
                if ((int)$o['is_correct'] === 1) $corr[] = $o['option_text'];
            }
            $q['correct_text'] = implode(', ', $corr);

            if ($q['question_type'] === 'multiple_answer') {
                $selIds = array_filter(array_map('intval', explode(',', (string)($q['text_answer'] ?? ''))));
                $selTexts = [];
                foreach ($opts as $o) {
                    if (in_array((int)$o['id'], $selIds, true)) $selTexts[] = $o['option_text'];
                }
                $q['submitted_text'] = $selTexts ? implode(', ', $selTexts) : '(no answer selected)';
            } elseif (!empty($q['selected_option_id'])) {
                foreach ($opts as $o) {
                    if ((int)$o['id'] === (int)$q['selected_option_id']) {
                        $q['submitted_text'] = $o['option_text'];
                        break;
                    }
                }
            } else {
                $q['submitted_text'] = '(no answer selected)';
            }
        } catch (Throwable $e) {}
    } else {
        $q['submitted_text'] = (string)($q['text_answer'] ?? '');
    }
}
unset($q);

$errors = [];

// Handle marking form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    if (!$canMark) {
        http_response_code(403);
        include __DIR__ . '/../../includes/403.php';
        exit;
    }

    $updates = [];
    $overallComment = trim(sanitize((string)($_POST['marker_comment'] ?? '')));

    foreach ($questions as $q) {
        if (!in_array($q['question_type'], ['short_answer', 'long_answer'], true)) {
            continue;
        }

        $qid     = (int)$q['question_id'];
        $respId  = (int)($q['response_id'] ?? 0);
        $maxPts  = (float)$q['max_points'];
        $rawMark = trim((string)($_POST['mark_' . $qid] ?? ''));
        $notes   = mb_substr(sanitize((string)($_POST['notes_' . $qid] ?? '')), 0, 1000);
        $feedback= mb_substr(sanitize((string)($_POST['feedback_' . $qid] ?? '')), 0, 2000);

        if ($rawMark === '') {
            // Left unmarked / pending
            $updates[$qid] = [
                'response_id' => $respId,
                'awarded'     => null,
                'notes'       => $notes ?: null,
                'feedback'    => $feedback ?: null,
            ];
            continue;
        }

        if (!is_numeric($rawMark)) {
            $errors[] = 'Mark for question "' . mb_strimwidth($q['question_text'], 0, 40, '…') . '" must be a valid number.';
            continue;
        }

        $awarded = round((float)$rawMark, 2);
        if ($awarded < 0) {
            $errors[] = 'Mark for question "' . mb_strimwidth($q['question_text'], 0, 40, '…') . '" cannot be negative.';
            continue;
        }
        if ($awarded > $maxPts) {
            $errors[] = 'Mark ' . $awarded . ' exceeds maximum available (' . $maxPts . ') for question "' . mb_strimwidth($q['question_text'], 0, 40, '…') . '".';
            continue;
        }

        $updates[$qid] = [
            'response_id' => $respId,
            'awarded'     => $awarded,
            'notes'       => $notes ?: null,
            'feedback'    => $feedback ?: null,
        ];
    }

    if (!$errors) {
        try {
            foreach ($updates as $qid => $data) {
                $respId = $data['response_id'];
                if ($respId > 0) {
                    db()->prepare(
                        'UPDATE test_responses
                         SET points_earned = ?, marker_id = ?, marked_at = NOW(),
                             marker_notes = ?, feedback = ?
                         WHERE id = ? AND attempt_id = ?'
                    )->execute([
                        $data['awarded'],
                        (int)$u['id'],
                        $data['notes'],
                        $data['feedback'],
                        $respId,
                        $attemptId
                    ]);
                } else {
                    // Create response row if none existed yet
                    db()->prepare(
                        'INSERT INTO test_responses (attempt_id, question_id, text_answer, points_earned, marker_id, marked_at, marker_notes, feedback)
                         VALUES (?, ?, "", ?, ?, NOW(), ?, ?)'
                    )->execute([
                        $attemptId,
                        $qid,
                        $data['awarded'],
                        (int)$u['id'],
                        $data['notes'],
                        $data['feedback']
                    ]);
                }
            }

            // Save overall marker comment on test_attempts
            db()->prepare('UPDATE test_attempts SET marker_comment = ? WHERE id = ?')
                ->execute([$overallComment ?: null, $attemptId]);

            // Server-side recalculation of the attempt totals (idempotent, canonical)
            $fresh = recalculateAttemptScores($attemptId);
            $isFinalized = (int)($fresh['is_finalized'] ?? 0) === 1;
            $pendingCount = (int)($fresh['pending_subjective'] ?? 0);

            // Reconcile real course completion
            try {
                syncCourseCompletion((int)$attempt['course_id'], (int)$attempt['user_id']);
            } catch (Throwable $e) {}

            // Handle publication & participant notification: never notify as final while
            // subjective questions remain unmarked.
            $publishNow = isset($_POST['publish_results']) && ($_POST['publish_results'] === '1');
            $alreadyPub = (int)($attempt['is_published'] ?? 0) === 1;
            $shouldPublish = $isFinalized && ($publishNow || $alreadyPub || testPublishMode($attempt) === 'auto');
            $emailQueued = false;
            $notifSent = false;

            if ($shouldPublish) {
                try {
                    db()->prepare(
                        'UPDATE test_attempts
                         SET is_published = 1, published_at = COALESCE(published_at, NOW()), published_by = COALESCE(published_by, ?)
                         WHERE id = ?'
                    )->execute([(int)$u['id'], $attemptId]);
                    $notifSent = notifyResultPublished($attemptId, (int)$u['id'], $emailQueued);
                } catch (Throwable $e) {}
            } elseif (!$isFinalized && !$alreadyPub) {
                try {
                    db()->prepare('UPDATE test_attempts SET is_published = 0 WHERE id = ? AND is_published = 0')
                        ->execute([$attemptId]);
                } catch (Throwable $e) {}
            }

            logActivity('assessment_marked', 'Marked attempt #' . $attemptId . ' (Finalized: ' . ($isFinalized ? 'yes' : 'no') . ')', (int)$u['id']);

            if ($isFinalized) {
                $pubNote = $shouldPublish
                    ? ($notifSent
                        ? ' Result published; dashboard notification sent' . ($emailQueued ? ' and email queued.' : ' (email queue unavailable on this server).')
                        : ' Result published.')
                    : ' Saved as unpublished — tick "Publish results" when ready to release.';
                flash('success', 'All questions marked! Final result calculated: '
                    . number_format((float)($fresh['score'] ?? 0), 1) . ' / '
                    . number_format((float)($fresh['total_points'] ?? 0), 1) . ' ('
                    . number_format((float)($fresh['percentage'] ?? 0), 1) . '%).' . $pubNote);
            } else {
                flash('success', 'Marks saved. ' . $pendingCount . ' written response(s) still awaiting marks, so final publication notification was not sent yet.');
            }

            redirect(APP_URL . '/modules/courses/mark_responses.php?attempt_id=' . $attemptId);
        } catch (Throwable $e) {
            error_log('Error saving marks: ' . $e->getMessage());
            $errors[] = 'An error occurred while saving marks: ' . $e->getMessage();
        }
    }
}

// Reload attempt details and questions after potential POST or initial GET
$stmt = db()->prepare(
    'SELECT ta.*, t.title AS test_title, t.test_type, t.course_id, t.passing_score,
            t.publish_mode, t.results_published,
            c.title AS course_title, c.facilitator_id, c.department_id,
            d.name AS department_name,
            u.id AS participant_id, u.first_name, u.last_name, u.email
     FROM test_attempts ta
     JOIN tests t ON t.id = ta.test_id
     JOIN courses c ON c.id = t.course_id
     LEFT JOIN departments d ON d.id = c.department_id
     JOIN users u ON u.id = ta.user_id
     WHERE ta.id = ?'
);
$stmt->execute([$attemptId]);
$attempt = $stmt->fetch();

$pendingSubjective = 0;
$subjectiveCount   = 0;
foreach ($questions as $q) {
    if (in_array($q['question_type'], ['short_answer', 'long_answer'], true)) {
        $subjectiveCount++;
        if ($q['points_earned'] === null) {
            $pendingSubjective++;
        }
    }
}
$isFinalized = (int)($attempt['is_finalized'] ?? ($pendingSubjective === 0 ? 1 : 0)) === 1;

// Sibling attempts on this test for quick participant switching
$peerAttempts = [];
try {
    $paStmt = db()->prepare(
        'SELECT ta.id, ta.is_finalized, ta.submitted_at, u.first_name, u.last_name
         FROM test_attempts ta JOIN users u ON u.id = ta.user_id
         WHERE ta.test_id = ? AND ta.status = "graded"
         ORDER BY ta.is_finalized ASC, ta.submitted_at DESC LIMIT 60'
    );
    $paStmt->execute([(int)$attempt['test_id']]);
    $peerAttempts = $paStmt->fetchAll();
} catch (Throwable $e) {}

include __DIR__ . '/../../includes/dash_header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h5 class="fw-700 text-navy mb-1"><i class="fa fa-pen-to-square me-2"></i>Assessment Marking &amp; Answer Review</h5>
    <p class="text-gray mb-0 small">
      Review participant answers, enter marks for subjective questions, and publish final assessment results.
    </p>
  </div>
  <div class="d-flex flex-wrap align-items-center gap-2">
    <?php if (count($peerAttempts) > 1): ?>
      <select class="form-select form-select-sm" style="width:auto;min-width:220px;"
              aria-label="Switch participant attempt"
              onchange="if(this.value) location.href='<?= APP_URL ?>/modules/courses/mark_responses.php?attempt_id=' + this.value;">
        <?php foreach ($peerAttempts as $pa): ?>
          <option value="<?= (int)$pa['id'] ?>" <?= (int)$pa['id'] === $attemptId ? 'selected' : '' ?>>
            <?= e($pa['first_name'] . ' ' . $pa['last_name']) ?>
            (<?= (int)$pa['is_finalized'] === 1 ? 'Final' : 'Pending' ?>)
          </option>
        <?php endforeach; ?>
      </select>
    <?php endif; ?>
    <a href="<?= APP_URL ?>/modules/courses/results.php?course_id=<?= (int)$attempt['course_id'] ?>"
       class="btn btn-outline-secondary btn-sm">
      <i class="fa fa-arrow-left me-1"></i>Back to Results
    </a>
  </div>
</div>

<?= flashHtml() ?>

<?php if (!empty($errors)): ?>
  <?php foreach ($errors as $err): ?>
    <div class="alert alert-danger py-2 small mb-3"><?= e($err) ?></div>
  <?php endforeach; ?>
<?php endif; ?>

<?php if ($isMentor): ?>
  <div class="alert alert-info py-2 small mb-4">
    <i class="fa fa-eye me-2"></i>
    <strong>Mentor Read-Only Mode:</strong> You are viewing this assessment attempt in read-only mode for your department. Only authorized facilitators and administrators may award marks or publish results.
  </div>
<?php endif; ?>

<!-- Participant & Assessment Header Summary Card -->
<div class="card card-shadow border-0 mb-4">
  <div class="card-body">
    <div class="row g-3">
      <div class="col-md-3">
        <div class="small text-gray text-uppercase fw-600 mb-1">Participant</div>
        <div class="fw-700 text-navy fs-6"><?= e($attempt['first_name'] . ' ' . $attempt['last_name']) ?></div>
        <div class="small text-gray">ID #<?= (int)$attempt['participant_id'] ?> &middot; <?= e($attempt['email']) ?></div>
      </div>
      <div class="col-md-3">
        <div class="small text-gray text-uppercase fw-600 mb-1">Course &amp; Department</div>
        <div class="fw-700 text-navy"><?= e($attempt['course_title']) ?></div>
        <div class="small text-muted"><i class="fa fa-building me-1"></i><?= e($attempt['department_name'] ?: 'General') ?></div>
      </div>
      <div class="col-md-3">
        <div class="small text-gray text-uppercase fw-600 mb-1">Assessment</div>
        <div class="fw-700 text-navy"><?= e($attempt['test_title']) ?></div>
        <div class="small">
          <span class="badge bg-<?= $attempt['test_type'] === 'post_test' ? 'success' : 'info' ?>">
            <?= $attempt['test_type'] === 'post_test' ? 'Post-Test' : 'Pre-Test' ?>
          </span>
          <span class="text-gray ms-1"><?= formatDateTime((string)($attempt['submitted_at'] ?? $attempt['started_at'])) ?></span>
        </div>
      </div>
      <div class="col-md-3">
        <div class="small text-gray text-uppercase fw-600 mb-1">Marking Status</div>
        <?php if ($isFinalized): ?>
          <span class="badge bg-success fs-6"><i class="fa fa-check-circle me-1"></i>Finalized</span>
          <div class="small text-gray mt-1">
            Score: <strong><?= number_format((float)($attempt['score'] ?? 0), 1) ?> / <?= number_format((float)($attempt['total_points'] ?? 0), 1) ?></strong>
            (<?= number_format((float)($attempt['percentage'] ?? 0), 1) ?>%)
          </div>
        <?php else: ?>
          <span class="badge bg-warning text-dark fs-6"><i class="fa fa-clock me-1"></i>Pending Review</span>
          <div class="small text-warning mt-1">
            <?= $pendingSubjective ?> written response<?= $pendingSubjective === 1 ? '' : 's' ?> awaiting marks
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<form method="post" novalidate>
  <?= csrfField() ?>

  <!-- Question List Card -->
  <div class="card card-shadow border-0 mb-4">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
      <h6 class="fw-700 text-navy mb-0">
        <i class="fa fa-list-check me-2"></i>Assessment Questions &amp; Participant Answers (<?= count($questions) ?> total)
      </h6>
      <div>
        <span class="badge bg-light text-dark border">
          Obj: <?= number_format((float)($attempt['objective_score'] ?? 0), 1) ?> pts
        </span>
        <span class="badge bg-light text-dark border ms-1">
          Subj: <?= number_format((float)($attempt['subjective_score'] ?? 0), 1) ?> pts
        </span>
      </div>
    </div>
    <div class="card-body pt-0">
      <?php foreach ($questions as $i => $q):
          $qType = (string)$q['question_type'];
          $isSubjective = in_array($qType, ['short_answer', 'long_answer'], true);
          $typeLabel = match ($qType) {
              'multiple_choice'   => 'Multiple-Choice (Single)',
              'multiple_answer'   => 'Multiple-Answer (Checkboxes)',
              'true_false'        => 'True/False',
              'short_answer'      => 'Short Answer',
              'long_answer'       => 'Long Answer',
              default             => 'Question',
          };
      ?>
        <div class="border rounded-3 p-3 mb-4 <?= $isSubjective ? 'border-warning-subtle' : '' ?>">
          <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2 pb-2 border-bottom">
            <div>
              <span class="fw-700 text-navy me-2">Q<?= $i + 1 ?>.</span>
              <span class="badge bg-secondary me-2"><?= e($typeLabel) ?></span>
              <?php if ($isSubjective): ?>
                <?php if ($q['points_earned'] === null): ?>
                  <span class="badge bg-warning text-dark"><i class="fa fa-clock me-1"></i>Awaiting Marks</span>
                <?php else: ?>
                  <span class="badge bg-success"><i class="fa fa-check me-1"></i>Marked: <?= number_format((float)$q['points_earned'], 1) ?> pts</span>
                <?php endif; ?>
              <?php else: ?>
                <?php if ((int)($q['is_correct'] ?? 0) === 1): ?>
                  <span class="badge bg-success"><i class="fa fa-check me-1"></i>Auto-Marked: Correct</span>
                <?php else: ?>
                  <span class="badge bg-danger"><i class="fa fa-xmark me-1"></i>Auto-Marked: Incorrect</span>
                <?php endif; ?>
              <?php endif; ?>
            </div>
            <div class="fw-600 text-muted small">
              Max available: <span class="text-navy fw-700"><?= number_format((float)$q['max_points'], 1) ?> marks</span>
            </div>
          </div>

          <!-- Question prompt -->
          <div class="mb-3">
            <div class="fw-600 text-dark mb-1"><?= renderRichHtml((string)$q['question_text']) ?></div>
            <?php if (!empty($q['rubric'])): ?>
              <div class="p-2 mt-2 bg-light border rounded small text-muted">
                <i class="fa fa-scroll me-1 text-gold"></i><strong>Marking Rubric:</strong> <?= nl2br(e($q['rubric'])) ?>
              </div>
            <?php endif; ?>
          </div>

          <!-- Answer & Marking details -->
          <?php if (!$isSubjective): ?>
            <!-- Objective Question Review -->
            <div class="row g-2 p-2 bg-light rounded small">
              <div class="col-md-6">
                <span class="text-muted">Participant's Answer:</span>
                <div class="fw-600 <?= (int)($q['is_correct'] ?? 0) === 1 ? 'text-success' : 'text-danger' ?>">
                  <?= e($q['submitted_text']) ?>
                </div>
              </div>
              <div class="col-md-6">
                <span class="text-muted">Stored Correct Answer:</span>
                <div class="fw-600 text-success"><?= e($q['correct_text']) ?></div>
              </div>
            </div>
            <div class="mt-2 small text-muted">
              Auto-awarded: <strong><?= number_format((float)($q['points_earned'] ?? 0), 1) ?> / <?= number_format((float)$q['max_points'], 1) ?> marks</strong>
            </div>

          <?php else: ?>
            <!-- Subjective Written Question Review & Inputs -->
            <div class="mb-3">
              <label class="form-label small fw-600 text-muted mb-1">Participant's Submitted Response:</label>
              <div class="p-3 border rounded bg-white" style="min-height:70px;white-space:pre-wrap;"><?= e($q['submitted_text'] ?: '(No response submitted)') ?></div>
            </div>

            <?php if ($canMark): ?>
              <div class="row g-3">
                <div class="col-md-3">
                  <label class="form-label small fw-600 text-navy mb-1" for="mark_<?= (int)$q['question_id'] ?>">
                    Marks Awarded (0 &ndash; <?= number_format((float)$q['max_points'], 1) ?>) *
                  </label>
                  <input class="form-control" type="number" id="mark_<?= (int)$q['question_id'] ?>"
                         name="mark_<?= (int)$q['question_id'] ?>"
                         value="<?= $q['points_earned'] !== null ? number_format((float)$q['points_earned'], 1) : '' ?>"
                         min="0" max="<?= (float)$q['max_points'] ?>" step="0.1"
                         placeholder="e.g. 3.5">
                  <?php if (!empty($q['marked_at'])): ?>
                    <div class="small text-muted mt-1">
                      <i class="fa fa-user-check text-success me-1"></i>
                      By <?= e($q['marker_first'] ? $q['marker_first'] . ' ' . $q['marker_last'] : 'Marker') ?>
                      on <?= formatDate((string)$q['marked_at']) ?>
                    </div>
                  <?php endif; ?>
                </div>
                <div class="col-md-4">
                  <label class="form-label small fw-600 text-muted mb-1" for="notes_<?= (int)$q['question_id'] ?>">
                    Private Marker Notes (internal)
                  </label>
                  <textarea class="form-control form-control-sm" id="notes_<?= (int)$q['question_id'] ?>"
                            name="notes_<?= (int)$q['question_id'] ?>" rows="2" maxlength="1000"
                            placeholder="Internal marking notes..."><?= e($q['marker_notes'] ?? '') ?></textarea>
                </div>
                <div class="col-md-5">
                  <label class="form-label small fw-600 text-muted mb-1" for="feedback_<?= (int)$q['question_id'] ?>">
                    Feedback for Participant (visible to learner)
                  </label>
                  <textarea class="form-control form-control-sm" id="feedback_<?= (int)$q['question_id'] ?>"
                            name="feedback_<?= (int)$q['question_id'] ?>" rows="2" maxlength="2000"
                            placeholder="Constructive feedback for the learner..."><?= e($q['feedback'] ?? '') ?></textarea>
                </div>
              </div>
            <?php else: ?>
              <!-- Read-only view for mentor -->
              <div class="p-2 bg-light rounded small">
                Marks awarded: <strong><?= $q['points_earned'] !== null ? number_format((float)$q['points_earned'], 1) : 'Pending review' ?></strong>
                / <?= number_format((float)$q['max_points'], 1) ?> marks
                <?php if (!empty($q['feedback'])): ?>
                  <div class="mt-2"><strong>Feedback:</strong> <?= nl2br(e($q['feedback'])) ?></div>
                <?php endif; ?>
              </div>
            <?php endif; ?>

          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Overall Assessment Comments and Publication -->
  <div class="card card-shadow border-0 mb-4">
    <div class="card-header bg-white border-0 pt-3">
      <h6 class="fw-700 text-navy mb-0">
        <i class="fa fa-message me-2"></i>Overall Assessment Comment &amp; Publication Settings
      </h6>
    </div>
    <div class="card-body pt-0">
      <div class="mb-3">
        <label class="form-label small fw-600" for="marker_comment">
          Overall Assessment Comment (optional &ndash; displayed on the participant's final report)
        </label>
        <textarea class="form-control" id="marker_comment" name="marker_comment" rows="3"
                  maxlength="2000" <?= !$canMark ? 'disabled' : '' ?>
                  placeholder="General feedback, encouragement or recommendations for the participant..."><?= e($attempt['marker_comment'] ?? '') ?></textarea>
      </div>

      <?php if ($canMark): ?>
        <div class="form-check form-switch mb-3">
          <input class="form-check-input" type="checkbox" id="publish_results" name="publish_results" value="1"
                 <?= ((int)($attempt['is_published'] ?? 1) === 1 || testPublishMode($attempt) === 'auto') ? 'checked' : '' ?>>
          <label class="form-check-label small fw-600" for="publish_results">
            Publish results &amp; notify participant immediately upon saving
          </label>
          <div class="form-text small">
            When checked, the participant will receive a dashboard notification and email update directing them to their finalized report.
          </div>
        </div>

        <div class="d-flex gap-2">
          <button class="btn btn-navy" type="submit">
            <i class="fa fa-save me-2"></i>Save &amp; Finalize Marks
          </button>
          <a href="<?= APP_URL ?>/modules/courses/results.php?course_id=<?= (int)$attempt['course_id'] ?>"
             class="btn btn-outline-secondary">
            Cancel
          </a>
        </div>
      <?php else: ?>
        <a href="<?= APP_URL ?>/modules/courses/results.php?course_id=<?= (int)$attempt['course_id'] ?>"
           class="btn btn-outline-secondary">
          <i class="fa fa-arrow-left me-1"></i>Back
        </a>
      <?php endif; ?>
    </div>
  </div>
</form>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>
