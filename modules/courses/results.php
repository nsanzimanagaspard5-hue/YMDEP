<?php
/**
 * modules/courses/results.php
 * Pre-test vs post-test results. Handles mixed objective/subjective assessments.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();

$u = currentUser();
$courseId = (int)($_GET['course_id'] ?? 0);
if (!$courseId) { flash('error', 'Invalid course.'); redirect(APP_URL . '/dashboard/'); }

$stmt = db()->prepare(
    'SELECT c.*, d.name AS department_name, u.first_name AS fac_first, u.last_name AS fac_last
     FROM courses c JOIN departments d ON c.department_id = d.id LEFT JOIN users u ON u.id = c.facilitator_id
     WHERE c.id = ?'
);
$stmt->execute([$courseId]);
$course = $stmt->fetch();
if (!$course) { flash('error', 'Course not found.'); redirect(APP_URL . '/dashboard/'); }

$isStaffView = isAdmin()
    || ($u && ($u['role_slug'] ?? '') === 'facilitator' && ($u['approval_status'] ?? '') === 'approved'
        && canManageCourse($course, $u))
    || ($u && ($u['role_slug'] ?? '') === 'mentor' && ($u['approval_status'] ?? '') === 'approved'
        && facilitatorDepartmentId($u) > 0
        && (int)$course['department_id'] === facilitatorDepartmentId($u));

// Mentors get the read-only staff view: they can see participation statistics
// but can never open the marking interface (mark_responses.php denies them too).
$isMentorView  = $u && ($u['role_slug'] ?? '') === 'mentor' && $isStaffView;
$canMarkAttempts = $isStaffView && !$isMentorView;

$isFacilitatorView = $isStaffView;

$isEnrolled = false;
if (!$isStaffView) {
    $stmt = db()->prepare('SELECT id FROM course_enrollments WHERE course_id = ? AND user_id = ?');
    $stmt->execute([$courseId, (int)$u['id']]);
    $isEnrolled = (bool)$stmt->fetch();
    if (!$isEnrolled) { http_response_code(403); include __DIR__ . '/../../includes/403.php'; exit; }
}

$preTest = null; $postTest = null;
try {
    $stmt = db()->prepare('SELECT * FROM tests WHERE course_id = ? ORDER BY test_type');
    $stmt->execute([$courseId]);
    foreach ($stmt->fetchAll() as $t) {
        if ($t['test_type'] === 'pre_test') $preTest = $t;
        elseif ($t['test_type'] === 'post_test') $postTest = $t;
    }
} catch (Throwable $e) {}

ensureResultsPublicationSchema();
ensureAssessmentSchema();

/**
 * Latest graded attempt with full response breakdown.
 */
function latestAttemptFull(?array $test, int $userId, bool $forParticipant = false): ?array {
    if (!$test) return null;
    $stmt = db()->prepare(
        'SELECT * FROM test_attempts WHERE test_id = ? AND user_id = ? AND status = "graded"
         ORDER BY submitted_at DESC LIMIT 1'
    );
    $stmt->execute([(int)$test['id'], $userId]);
    $attempt = $stmt->fetch() ?: null;
    if (!$attempt) return null;

    // Load response breakdown
    try {
        $s2 = db()->prepare(
            'SELECT tr.*, tq.question_text, tq.question_type, tq.points AS max_points, tq.rubric,
                    tr.feedback, tr.marked_at
             FROM test_responses tr JOIN test_questions tq ON tq.id = tr.question_id
             WHERE tr.attempt_id = ? ORDER BY tq.order_index, tq.id'
        );
        $s2->execute([(int)$attempt['id']]);
        $attempt['responses'] = $s2->fetchAll();
    } catch (Throwable $e) {
        $attempt['responses'] = [];
    }

    // Count pending subjective
    $attempt['pending_subjective'] = 0;
    $attempt['has_subjective']     = false;
    foreach ($attempt['responses'] as $r) {
        if (in_array($r['question_type'], ['short_answer','long_answer'], true)) {
            $attempt['has_subjective'] = true;
            if ($r['points_earned'] === null) $attempt['pending_subjective']++;
        }
    }
    $attempt['is_finalized'] = (int)($attempt['is_finalized'] ?? ($attempt['pending_subjective'] === 0 ? 1 : 0));
    $attempt['marker_name'] = null;
    $attempt['marked_at']   = null;
    try {
        $mkStmt = db()->prepare(
            'SELECT CONCAT(u.first_name, " ", u.last_name) AS marker_name, MAX(tr.marked_at) AS marked_at
             FROM test_responses tr JOIN users u ON u.id = tr.marker_id
             WHERE tr.attempt_id = ? AND tr.marker_id IS NOT NULL
             GROUP BY u.id ORDER BY marked_at DESC LIMIT 1'
        );
        $mkStmt->execute([(int)$attempt['id']]);
        if ($mkRow = $mkStmt->fetch()) {
            $attempt['marker_name'] = trim((string)$mkRow['marker_name']);
            $attempt['marked_at']   = $mkRow['marked_at'];
        }
    } catch (Throwable $e) {}

    // Human-readable submitted/correct answers for the objective questions so
    // the participant can review exactly what they chose (disclosure is gated
    // by attemptVisibleToParticipant() below — hidden attempts never get here
    // with responses attached).
    foreach ($attempt['responses'] as &$r) {
        $r['submitted_answer'] = null;
        $r['correct_answer']   = null;
        if (in_array($r['question_type'], ['short_answer','long_answer'], true)) continue;
        try {
            $s3 = db()->prepare('SELECT id, option_text, is_correct FROM test_answer_options WHERE question_id = ? ORDER BY order_index');
            $s3->execute([(int)$r['question_id']]);
            $opts = $s3->fetchAll();
            $correctTxt = [];
            foreach ($opts as $o) if ((int)$o['is_correct'] === 1) $correctTxt[] = $o['option_text'];
            $r['correct_answer'] = $correctTxt ? implode(', ', $correctTxt) : null;

            if ($r['question_type'] === 'multiple_answer') {
                $selIds = array_filter(array_map('intval', explode(',', (string)($r['text_answer'] ?? ''))));
                $selTxt = [];
                foreach ($opts as $o) if (in_array((int)$o['id'], $selIds, true)) $selTxt[] = $o['option_text'];
                $r['submitted_answer'] = $selTxt ? implode(', ', $selTxt) : '(no answer selected)';
            } elseif (!empty($r['selected_option_id'])) {
                foreach ($opts as $o) {
                    if ((int)$o['id'] === (int)$r['selected_option_id']) { $r['submitted_answer'] = $o['option_text']; break; }
                }
            } else {
                $r['submitted_answer'] = '(no answer selected)';
            }
        } catch (Throwable $e) {}
    }
    unset($r);

    if ($forParticipant && !attemptVisibleToParticipant($attempt, $test)) {
        $attempt['percentage']       = null;
        $attempt['score']            = null;
        $attempt['objective_score']  = null;
        $attempt['subjective_score'] = null;
        $attempt['marker_comment']   = null;
        $attempt['is_published']     = 0;
        // Submission answers and any answer keys stay hidden until the
        // facilitator publishes this result (answer-disclosure policy).
        $attempt['responses']            = [];
        $attempt['hidden_until_published'] = true;
    }
    return $attempt;
}

function improvementHtml(?float $delta): string {
    if ($delta === null) return '<span class="text-muted small">—</span>';
    $cls  = $delta > 0 ? 'text-success' : ($delta < 0 ? 'text-danger' : 'text-muted');
    $sign = $delta > 0 ? '+' : '';
    return '<span class="fw-700 ' . $cls . '">' . $sign . number_format($delta, 1) . ' pts</span>';
}

// Facilitator view: all enrolled participants
$participantRows = [];
if ($isFacilitatorView) {
    try {
        $stmt = db()->prepare(
            'SELECT u.id, u.first_name, u.last_name, u.email, se.enrolled_at
             FROM course_enrollments se JOIN users u ON u.id = se.user_id
             WHERE se.course_id = ? AND se.status = "active" ORDER BY se.enrolled_at DESC'
        );
        $stmt->execute([$courseId]);
        foreach ($stmt->fetchAll() as $r) {
            $pre  = latestAttemptFull($preTest,  (int)$r['id']);
            $post = latestAttemptFull($postTest, (int)$r['id']);
            $prePct  = ($pre  && $pre['percentage']  !== null) ? (float)$pre['percentage']  : null;
            $postPct = ($post && $post['percentage'] !== null) ? (float)$post['percentage'] : null;
            $participantRows[] = [
                'user'        => $r,
                'pre'         => $pre,
                'post'        => $post,
                'pre_pct'     => $prePct,
                'post_pct'    => $postPct,
                'improvement' => ($postPct !== null && $prePct !== null) ? $postPct - $prePct : null,
            ];
        }
    } catch (Throwable $e) {}
}

$myPre  = $isFacilitatorView ? null : latestAttemptFull($preTest,  (int)$u['id'], true);
$myPost = $isFacilitatorView ? null : latestAttemptFull($postTest, (int)$u['id'], true);
$myPrePct  = ($myPre  && $myPre['percentage']  !== null) ? (float)$myPre['percentage']  : null;
$myPostPct = ($myPost && $myPost['percentage'] !== null) ? (float)$myPost['percentage'] : null;
$myImprovement = ($myPrePct !== null && $myPostPct !== null) ? $myPostPct - $myPrePct : null;

$awaitingPre  = (bool)($myPre  && ($myPre['percentage']  === null || $myPre['pending_subjective']  > 0));
$awaitingPost = (bool)($myPost && ($myPost['percentage'] === null || $myPost['pending_subjective'] > 0));

$dashTitle = 'Course Results';
?>
<?php include __DIR__ . '/../../includes/header.php'; ?>

<div class="page-header">
  <div class="container">
    <nav aria-label="breadcrumb"><ol class="breadcrumb">
      <li class="breadcrumb-item"><a href="<?= APP_URL ?>/">Home</a></li>
      <li class="breadcrumb-item"><a href="<?= APP_URL ?>/modules/courses/view.php?id=<?= (int)$course['id'] ?>"><?= e($course['title']) ?></a></li>
      <li class="breadcrumb-item active">Results</li>
    </ol></nav>
    <h1>Results &amp; Progress — <?= e($course['title']) ?></h1>
    <p class="mb-0 text-white-50"><?= $isFacilitatorView ? 'Participant progress overview.' : 'Your assessment results.' ?></p>
  </div>
</div>

<div class="container py-4">
  <?= flashHtml() ?>

  <?php if ($isFacilitatorView): ?>
    <!-- ── Facilitator / Admin view ── -->
    <div class="card card-shadow border-0 mb-4">
      <div class="card-header bg-white border-0 pt-3 d-flex justify-content-between align-items-center">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-users me-2"></i>Participant Results</h6>
        <?php
        $pendingMarkCount = 0;
        foreach ($participantRows as $pr) {
            if ($pr['post'] && ($pr['post']['pending_subjective'] ?? 0) > 0) $pendingMarkCount++;
            if ($pr['pre']  && ($pr['pre']['pending_subjective']  ?? 0) > 0) $pendingMarkCount++;
        }
        if ($pendingMarkCount > 0): ?>
          <span class="badge bg-warning text-dark">
            <i class="fa fa-clock me-1"></i><?= $pendingMarkCount ?> attempt<?= $pendingMarkCount > 1 ? 's' : '' ?> awaiting marking
          </span>
        <?php endif; ?>
      </div>
      <div class="card-body pt-0">
        <?php if ($isMentorView): ?>
          <div class="alert alert-info py-2 small">
            <i class="fa fa-eye me-2"></i>
            You are viewing this department's results in <strong>read-only</strong> mode. Marking and
            publishing are reserved for the course facilitator and administrators.
          </div>
        <?php endif; ?>

        <?php /* ── Publication controls (facilitator / admin only) ── */ ?>
        <?php if ($canMarkAttempts && ($preTest || $postTest)): ?>
          <div class="border rounded-3 p-3 mb-4">
            <div class="fw-600 small text-navy mb-2">
              <i class="fa fa-paper-plane me-2"></i>Result publication
            </div>
            <div class="row g-3">
              <?php foreach ([['Pre-Test', $preTest], ['Post-Test', $postTest]] as [$label, $t]): ?>
                <?php if (!$t) continue; ?>
                <?php
                $mode      = testPublishMode($t);
                $published = (int)($t['results_published'] ?? 1) === 1;
                ?>
                <div class="col-md-6">
                  <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="fw-600 small"><?= e($label) ?>:</span>
                    <?php if ($mode === 'manual'): ?>
                      <span class="badge bg-<?= $published ? 'success' : 'secondary' ?>">
                        <?= $published ? 'Published' : 'Hidden' ?>
                      </span>
                    <?php else: ?>
                      <span class="badge bg-info">Automatic</span>
                    <?php endif; ?>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
            <div class="form-text mt-2">
              Publication settings for each test are managed on the
              <a href="<?= APP_URL ?>/modules/courses/tests.php?id=<?= (int)$courseId ?>">Course Tests</a> page.
            </div>
          </div>
        <?php endif; ?>

        <?php if ($participantRows): ?>
          <div class="table-responsive">
            <table class="table table-hover align-middle">
              <thead class="table-light">
                <tr>
                  <th>Participant</th>
                  <th>Pre-Test</th><th>Pre Level</th>
                  <th>Post-Test</th><th>Post Level</th>
                  <th>Improvement</th><th>Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($participantRows as $pr): ?>
                  <tr>
                    <td>
                      <div class="fw-600"><?= e($pr['user']['first_name'] . ' ' . $pr['user']['last_name']) ?></div>
                      <div class="small text-gray"><?= e($pr['user']['email']) ?></div>
                    </td>
                    <td>
                      <?php if ($pr['pre_pct'] !== null): ?>
                        <?= number_format($pr['pre_pct'], 1) ?>%
                        <?php if (($pr['pre']['pending_subjective'] ?? 0) > 0): ?>
                          <span class="badge bg-warning text-dark ms-1">Partial</span>
                        <?php endif; ?>
                      <?php elseif ($pr['pre']): ?>
                        <span class="badge bg-warning text-dark">Pending marking</span>
                      <?php else: ?>
                        <span class="text-muted small">Not taken</span>
                      <?php endif; ?>
                    </td>
                    <td><span class="badge badge-digital"><?= e(participantLevelName($pr['pre_pct'])) ?></span></td>
                    <td>
                      <?php if ($pr['post_pct'] !== null): ?>
                        <?= number_format($pr['post_pct'], 1) ?>%
                        <?php if (($pr['post']['pending_subjective'] ?? 0) > 0): ?>
                          <span class="badge bg-warning text-dark ms-1">Partial</span>
                        <?php endif; ?>
                      <?php elseif ($pr['post']): ?>
                        <span class="badge bg-warning text-dark">Pending marking</span>
                      <?php else: ?>
                        <span class="text-muted small">Not taken</span>
                      <?php endif; ?>
                    </td>
                    <td><span class="badge badge-digital"><?= e(participantLevelName($pr['post_pct'])) ?></span></td>
                    <td><?= improvementHtml($pr['improvement']) ?></td>
                    <td>
                      <?php
                      $markAttempt = null;
                      if ($canMarkAttempts) {
                          if ($pr['post'] && ($pr['post']['pending_subjective'] ?? 0) > 0) $markAttempt = $pr['post'];
                          elseif ($pr['pre'] && ($pr['pre']['pending_subjective'] ?? 0) > 0) $markAttempt = $pr['pre'];
                      }
                      if ($markAttempt): ?>
                        <a href="<?= APP_URL ?>/modules/courses/mark_responses.php?attempt_id=<?= (int)$markAttempt['id'] ?>"
                           class="btn btn-sm btn-warning">
                          <i class="fa fa-pen me-1"></i>Mark
                        </a>
                      <?php elseif ($canMarkAttempts && $pr['post']): ?>
                        <a href="<?= APP_URL ?>/modules/courses/mark_responses.php?attempt_id=<?= (int)$pr['post']['id'] ?>"
                           class="btn btn-sm btn-outline-secondary">
                          <i class="fa fa-eye me-1"></i>View
                        </a>
                      <?php elseif ($isMentorView): ?>
                        <span class="small text-muted"><i class="fa fa-eye me-1"></i>Read only</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php else: ?>
          <p class="text-gray mb-0 py-4 text-center">No active participants enrolled yet.</p>
        <?php endif; ?>
      </div>
    </div>
    <a href="<?= APP_URL ?>/modules/courses/index.php" class="btn btn-outline-secondary">
      <i class="fa fa-arrow-left me-1"></i>Back to Courses
    </a>

  <?php else: ?>
    <!-- ── Participant personal view ── -->

    <?php if ($awaitingPost || $awaitingPre): ?>
      <div class="alert alert-info d-flex align-items-start gap-2 mb-4">
        <i class="fa fa-clock mt-1"></i>
        <div>
          <strong>Your assessment has been submitted successfully.</strong>
          <div class="mt-1">
            Your automatically graded questions have been marked.
            <?php if (($myPost['pending_subjective'] ?? 0) > 0 || ($myPre['pending_subjective'] ?? 0) > 0): ?>
              Your short-answer and long-answer responses are awaiting review by an authorized facilitator or administrator.
              Your final marks, overall percentage, and pass/fail result will appear here after marking is complete.
            <?php else: ?>
              Your result is awaiting publication by your facilitator.
            <?php endif; ?>
          </div>
        </div>
      </div>
    <?php endif; ?>

    <div class="row g-4">
      <div class="col-lg-8">
        <!-- Score summary card -->
        <div class="card card-shadow border-0 mb-4">
          <div class="card-body">
            <h6 class="fw-600 text-navy mb-4"><i class="fa fa-chart-bar me-2"></i>Pre-Test vs Post-Test</h6>
            <div class="row text-center g-3">
              <div class="col-4">
                <div class="border rounded-3 p-3 h-100">
                  <div class="text-gray small text-uppercase mb-1">Pre-Test</div>
                  <div class="display-6 fw-700 text-digital">
                    <?= $myPrePct !== null ? number_format($myPrePct, 0) . '%' : '—' ?>
                  </div>
                  <div class="small text-gray">Level: <?= e(participantLevelName($myPrePct)) ?></div>
                  <?php if ($myPre && ($myPre['pending_subjective'] ?? 0) > 0): ?>
                    <div class="small text-warning mt-1"><i class="fa fa-clock me-1"></i>Partial result</div>
                  <?php endif; ?>
                </div>
              </div>
              <div class="col-4">
                <div class="border rounded-3 p-3 h-100">
                  <div class="text-gray small text-uppercase mb-1">Post-Test</div>
                  <div class="display-6 fw-700">
                    <?= $myPostPct !== null ? number_format($myPostPct, 0) . '%' : '—' ?>
                  </div>
                  <div class="small text-gray">Level: <?= e(participantLevelName($myPostPct)) ?></div>
                  <?php if ($myPost && ($myPost['pending_subjective'] ?? 0) > 0): ?>
                    <div class="small text-warning mt-1"><i class="fa fa-clock me-1"></i>Partial result</div>
                  <?php endif; ?>
                </div>
              </div>
              <div class="col-4">
                <div class="border rounded-3 p-3 h-100">
                  <div class="text-gray small text-uppercase mb-1">Improvement</div>
                  <div class="display-6 fw-700 <?= $myImprovement !== null && $myImprovement > 0 ? 'text-success' : '' ?>">
                    <?= $myImprovement !== null ? ($myImprovement > 0 ? '+' : '') . number_format($myImprovement, 0) . ' pts' : '—' ?>
                  </div>
                  <div class="small text-gray">Percentage points</div>
                </div>
              </div>
            </div>

            <?php
            // ── Result breakdown for the most recent attempt (spec §2.3/§6.3) ──
            $showAttempt = $myPost ?? $myPre;
            $showTest    = $myPost ? $postTest : $preTest;
            $bd = null;
            $pieCorrect = 0; $pieIncorrect = 0; $piePending = 0;
            $objTotalCount = 0; $objCorrectCount = 0;
            $shortCount = 0; $shortPending = 0;
            $longCount = 0;  $longPending = 0;
            if ($showAttempt && !empty($showAttempt['responses'])) {
                $bd = assessmentSectionBreakdown($showAttempt['responses']);
                foreach ($showAttempt['responses'] as $r) {
                    $qt = (string)$r['question_type'];
                    if ($qt === 'short_answer') {
                        $shortCount++;
                        if (($r['points_earned'] ?? null) === null) $shortPending++;
                        $piePending++;
                        continue;
                    }
                    if ($qt === 'long_answer') {
                        $longCount++;
                        if (($r['points_earned'] ?? null) === null) $longPending++;
                        $piePending++;
                        continue;
                    }
                    $objTotalCount++;
                    if (($r['points_earned'] ?? null) === null) {
                        $piePending++;
                    } elseif ((float)$r['points_earned'] >= (float)$r['max_points']) {
                        $pieCorrect++;
                        $objCorrectCount++;
                    } else {
                        $pieIncorrect++;
                    }
                }
            }
            $objPct = ($bd && $bd['objective_max'] > 0)
                ? round(($bd['objective_earned'] / $bd['objective_max']) * 100, 1)
                : null;
            $isProvisional = $showAttempt && (int)$showAttempt['is_finalized'] !== 1;
            $finalPct   = ($showAttempt && $showAttempt['percentage'] !== null) ? (float)$showAttempt['percentage'] : null;
            $passMark   = ($showTest && $showTest['passing_score'] !== null) ? (float)$showTest['passing_score'] : null;
            $isPassed   = ($finalPct !== null && $passMark !== null) ? ($finalPct >= $passMark) : null;

            // Chart payloads (built once, rendered by the script at the end).
            $chartLabels = []; $chartEarned = []; $chartMax = []; $chartPending = [];
            if ($bd) {
                foreach ($bd['sections'] as $sec) {
                    if ($sec['count'] === 0) continue;
                    $chartLabels[]  = $sec['label'];
                    $chartEarned[]  = (float)$sec['earned'];
                    $chartMax[]     = (float)$sec['max'];
                    $chartPending[] = ($sec['subjective'] && $sec['pending'] > 0) ? 1 : 0;
                }
            }
            ?>
            <?php if ($showAttempt && !empty($showAttempt['hidden_until_published'])): ?>
              <div class="alert alert-warning mb-0">
                <i class="fa fa-lock me-2"></i>
                This result has not been published yet. It will appear here automatically once your facilitator releases it.
              </div>
            <?php elseif ($bd): ?>
              <hr class="divider">
              <div class="d-flex flex-wrap justify-content-between align-items-center mb-2">
                <h6 class="fw-600 text-navy mb-0">
                  <i class="fa fa-list-check me-2"></i>Result Breakdown —
                  <?= $showAttempt === $myPost ? 'Post-Test' : 'Pre-Test' ?>
                </h6>
                <span class="small text-gray">
                  Submitted <?= formatDateTime((string)$showAttempt['submitted_at']) ?>
                </span>
              </div>

              <?php if ($isProvisional): ?>
                <div class="alert alert-warning py-2 small mb-3">
                  <i class="fa fa-clock me-1"></i>
                  <strong>Provisional result — Final review pending.</strong> Your objective questions have been marked
                  automatically; <?= (int)$showAttempt['pending_subjective'] ?> written response<?= (int)$showAttempt['pending_subjective'] === 1 ? ' is' : 's are' ?>
                  still awaiting marking. Your final score, overall percentage and pass/fail status will appear here
                  once marking is complete.
                </div>
              <?php endif; ?>

              <!-- Immediate Objective Summary & Written Marking Status (Section 9.2) -->
              <div class="border rounded-3 p-3 bg-light mb-3 small">
                <div class="row g-2">
                  <div class="col-sm-6 col-md-4">
                    <div class="text-gray">Participant</div>
                    <div class="fw-600 text-navy"><?= e($u['first_name'] . ' ' . $u['last_name']) ?></div>
                  </div>
                  <div class="col-sm-6 col-md-4">
                    <div class="text-gray">Assessment</div>
                    <div class="fw-600 text-navy"><?= e((string)($showTest['title'] ?? 'Assessment')) ?></div>
                  </div>
                  <div class="col-sm-6 col-md-4">
                    <div class="text-gray">Objective Questions</div>
                    <div class="fw-600">
                      <?= $objTotalCount ?> total &middot; <?= $objCorrectCount ?> correct
                    </div>
                  </div>
                  <div class="col-sm-6 col-md-4">
                    <div class="text-gray">Objective Marks &amp; %</div>
                    <div class="fw-600 text-digital">
                      <?= number_format($bd['objective_earned'], 1) ?> / <?= number_format($bd['objective_max'], 1) ?>
                      <?= $objPct !== null ? ' (' . number_format($objPct, 1) . '%)' : '' ?>
                    </div>
                  </div>
                  <div class="col-sm-6 col-md-4">
                    <div class="text-gray">Short-Answer Questions</div>
                    <div class="fw-600 <?= $shortPending > 0 ? 'text-warning' : 'text-success' ?>">
                      <?php if ($shortCount === 0): ?>None
                      <?php elseif ($shortPending > 0): ?><?= $shortPending ?> of <?= $shortCount ?> pending marking
                      <?php else: ?>All <?= $shortCount ?> marked
                      <?php endif; ?>
                    </div>
                  </div>
                  <div class="col-sm-6 col-md-4">
                    <div class="text-gray">Long-Answer Questions</div>
                    <div class="fw-600 <?= $longPending > 0 ? 'text-warning' : 'text-success' ?>">
                      <?php if ($longCount === 0): ?>None
                      <?php elseif ($longPending > 0): ?><?= $longPending ?> of <?= $longCount ?> pending marking
                      <?php else: ?>All <?= $longCount ?> marked
                      <?php endif; ?>
                    </div>
                  </div>
                </div>
              </div>

              <div class="table-responsive mb-3">
                <table class="table table-sm align-middle mb-0">
                  <thead class="table-light">
                    <tr>
                      <th>Question type</th>
                      <th class="text-end">Marks earned</th>
                      <th class="text-end">Max marks</th>
                      <th class="text-end">Section %</th>
                      <th class="text-end">Section weight</th>
                      <th class="text-end">Weighted contribution</th>
                      <th>Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($bd['sections'] as $sec): if ($sec['count'] === 0) continue; ?>
                      <tr>
                        <td class="fw-600"><?= e($sec['label']) ?></td>
                        <td class="text-end"><?= number_format($sec['earned'], 1) ?></td>
                        <td class="text-end"><?= number_format($sec['max'], 1) ?></td>
                        <td class="text-end">
                          <?= $sec['section_pct'] !== null ? number_format($sec['section_pct'], 1) . '%' : '—' ?>
                        </td>
                        <td class="text-end"><?= number_format($sec['weight_pct'], 1) ?>%</td>
                        <td class="text-end">
                          <?php if ($sec['weighted'] !== null): ?>
                            <?= number_format($sec['weighted'], 1) ?> of <?= number_format($sec['weight_pct'], 1) ?> pts
                          <?php else: ?>
                            <span class="text-warning">pending</span>
                          <?php endif; ?>
                        </td>
                        <td>
                          <?php if ($sec['subjective'] && $sec['pending'] > 0): ?>
                            <span class="badge bg-warning text-dark">Awaiting marking (<?= $sec['pending'] ?>)</span>
                          <?php elseif ($sec['subjective']): ?>
                            <span class="badge bg-success">Marked</span>
                          <?php else: ?>
                            <span class="badge bg-info">Auto-marked</span>
                          <?php endif; ?>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                    <tr class="table-light fw-700">
                      <td>Total</td>
                      <td class="text-end"><?= number_format($bd['raw_earned'], 1) ?></td>
                      <td class="text-end"><?= number_format($bd['raw_max'], 1) ?></td>
                      <td class="text-end" colspan="3">
                        <?= $bd['raw_max'] > 0 ? number_format($bd['raw_earned'] / $bd['raw_max'] * 100, 1) . '% raw' : '—' ?>
                        <?= $isProvisional ? '(provisional — written answers pending)' : '' ?>
                      </td>
                      <td></td>
                    </tr>
                  </tbody>
                </table>
              </div>


              <!-- Final / provisional totals -->
              <div class="row g-3 mb-1">
                <div class="col-md-4">
                  <div class="p-3 bg-light rounded text-center h-100">
                    <div class="fw-700 text-digital">
                      <?= number_format($bd['objective_earned'], 1) ?> / <?= number_format($bd['objective_max'], 1) ?>
                    </div>
                    <div class="small text-gray">Objective marks (auto-marked)</div>
                  </div>
                </div>
                <?php if ($bd['subjective_max'] > 0): ?>
                <div class="col-md-4">
                  <div class="p-3 bg-light rounded text-center h-100">
                    <?php if ($bd['subjective_pending'] > 0): ?>
                      <div class="fw-700 text-warning">Pending</div>
                      <div class="small text-gray">
                        <?= number_format($bd['subjective_earned'], 1) ?> of <?= number_format($bd['subjective_max'], 1) ?>
                        marks awarded so far — <?= $bd['subjective_pending'] ?> response<?= $bd['subjective_pending'] === 1 ? '' : 's' ?> awaiting marking
                      </div>
                    <?php else: ?>
                      <div class="fw-700 text-success">
                        <?= number_format($bd['subjective_earned'], 1) ?> / <?= number_format($bd['subjective_max'], 1) ?>
                      </div>
                      <div class="small text-gray">Written answer marks</div>
                    <?php endif; ?>
                  </div>
                </div>
                <?php endif; ?>
                <div class="col-md-4">
                  <div class="p-3 bg-light rounded text-center h-100">
                    <?php if ($finalPct !== null): ?>
                      <div class="fw-700 text-navy"><?= number_format($finalPct, 1) ?>%</div>
                      <div class="small text-gray">
                        Final result: <?= number_format((float)$showAttempt['score'], 1) ?> /
                        <?= number_format((float)$showAttempt['total_points'], 1) ?> marks
                      </div>
                      <?php if ($isPassed !== null): ?>
                        <div class="badge bg-<?= $isPassed ? 'success' : 'danger' ?> mt-1">
                          <?= $isPassed ? 'PASS' : 'FAIL' ?> (pass mark <?= number_format($passMark, 1) ?>%)
                        </div>
                      <?php endif; ?>
                    <?php else: ?>
                      <div class="fw-700 text-warning">Not final</div>
                      <div class="small text-gray">Overall percentage &amp; pass/fail appear after marking</div>
                    <?php endif; ?>
                  </div>
                </div>
              </div>

              <!-- Charts: marks by question type + objective correctness -->
              <div class="row g-3 mt-1">
                <div class="col-md-7">
                  <div class="border rounded-3 p-3 h-100">
                    <div class="fw-600 small text-navy mb-2">Marks by question type</div>
                    <canvas id="sectionMarksChart" height="200"></canvas>
                  </div>
                </div>
                <div class="col-md-5">
                  <div class="border rounded-3 p-3 h-100">
                    <div class="fw-600 small text-navy mb-2">Objective answers</div>
                    <canvas id="objectivePieChart" height="200"></canvas>
                  </div>
                </div>
              </div>

              <!-- Question-by-question review: submitted answers + correctness (spec §2.5) -->
              <hr class="divider">
              <h6 class="fw-600 text-navy mb-3">Question-by-question review</h6>
              <?php foreach ($showAttempt['responses'] as $i => $r): ?>
                <?php
                $qType = (string)$r['question_type'];
                $typeLabel = match ($qType) {
                    'multiple_choice'   => 'Multiple-choice',
                    'multiple_answer'   => 'Multiple-answer',
                    'true_false'        => 'True/False',
                    'short_answer'      => 'Short answer',
                    'long_answer'       => 'Long answer',
                    default             => 'Question',
                };
                $isSubjective = in_array($qType, ['short_answer','long_answer'], true);
                ?>
                <div class="border rounded-3 p-3 mb-3">
                  <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                    <div class="fw-600">Q<?= $i + 1 ?>. <?= renderRichHtml((string)$r['question_text']) ?></div>
                    <div>
                      <span class="badge bg-light text-dark border"><?= e($typeLabel) ?></span>
                      <?php if ($isSubjective): ?>
                        <?php if ($r['points_earned'] === null): ?>
                          <span class="badge bg-warning text-dark">Awaiting marking</span>
                        <?php else: ?>
                          <span class="badge bg-success">Marked</span>
                        <?php endif; ?>
                      <?php elseif ((int)($r['is_correct'] ?? 0) === 1): ?>
                        <span class="badge bg-success">Correct</span>
                      <?php else: ?>
                        <span class="badge bg-danger">Incorrect</span>
                      <?php endif; ?>
                      <span class="badge bg-secondary">
                        <?= $r['points_earned'] !== null ? number_format((float)$r['points_earned'], 1) : '—' ?> /
                        <?= number_format((float)$r['max_points'], 1) ?> marks
                      </span>
                    </div>
                  </div>

                  <?php if ($isSubjective): ?>
                    <div class="small text-gray fw-600 mb-1">Your response:</div>
                    <div class="p-2 border rounded small" style="background:#fafbff;min-height:44px;">
                      <?= nl2br(e((string)($r['text_answer'] ?? ''))) ?: '<span class="text-muted">(no response submitted)</span>' ?>
                    </div>
                    <?php if ($r['points_earned'] === null): ?>
                      <div class="small text-warning mt-2">
                        <i class="fa fa-clock me-1"></i>
                        Maximum available: <?= number_format((float)$r['max_points'], 1) ?> marks.
                        Final marks will be awarded after review by an authorized facilitator or administrator.
                      </div>
                    <?php endif; ?>
                  <?php else: ?>
                    <div class="row small">
                      <div class="col-md-6">
                        <span class="text-gray">Your answer:</span>
                        <span class="fw-600"><?= e((string)($r['submitted_answer'] ?? '(no answer selected)')) ?></span>
                      </div>
                      <?php if ($r['correct_answer'] !== null): ?>
                        <div class="col-md-6">
                          <span class="text-gray">Correct answer:</span>
                          <span class="fw-600 <?= (int)($r['is_correct'] ?? 0) === 1 ? 'text-success' : 'text-danger' ?>">
                            <?= e($r['correct_answer']) ?>
                          </span>
                        </div>
                      <?php endif; ?>
                    </div>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>

              <!-- Per-question feedback for participant -->
              <?php
              $feedbackRows = array_filter($showAttempt['responses'], fn($r) => !empty($r['feedback']));
              if ($feedbackRows):
              ?>
                <hr class="divider">
                <h6 class="fw-600 text-navy mb-3">Facilitator Feedback</h6>
                <?php foreach ($feedbackRows as $r): ?>
                  <div class="mb-3 p-3 border rounded">
                    <div class="fw-600 small mb-1"><?= renderRichHtml((string)$r['question_text']) ?></div>
                    <div class="small text-gray"><?= nl2br(e($r['feedback'])) ?></div>
                  </div>
                <?php endforeach; ?>
              <?php endif; ?>

              <?php if (!empty($showAttempt['marker_comment'])): ?>
                <hr class="divider">
                <div class="p-3 rounded-3 border bg-light">
                  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-comment-dots me-2"></i>Overall Assessment Comment</h6>
                    <?php if (!empty($showAttempt['marker_name']) || !empty($showAttempt['marked_at']) || !empty($showAttempt['published_at'])): ?>
                      <span class="small text-gray">
                        <?= !empty($showAttempt['marker_name']) ? 'Reviewed by ' . e($showAttempt['marker_name']) : '' ?>
                        <?php $mDate = $showAttempt['marked_at'] ?: ($showAttempt['published_at'] ?? ''); ?>
                        <?= $mDate ? ' on ' . formatDateTime((string)$mDate) : '' ?>
                      </span>
                    <?php endif; ?>
                  </div>
                  <div class="small"><?= nl2br(e((string)$showAttempt['marker_comment'])) ?></div>
                </div>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </div>

        <!-- Attempt history table -->
        <div class="card card-shadow border-0">
          <div class="card-body">
            <h6 class="fw-600 text-navy mb-3">Attempt History</h6>
            <div class="table-responsive">
              <table class="table table-sm align-middle mb-0">
                <thead class="table-light">
                  <tr><th>Test</th><th>Score</th><th>Level</th><th>Status</th><th>Submitted</th></tr>
                </thead>
                <tbody>
                  <?php if ($preTest): ?>
                    <tr>
                      <td><?= e($preTest['title']) ?> <span class="badge bg-info ms-1">Pre-test</span></td>
                      <td><?= $myPrePct !== null ? number_format($myPrePct, 1) . '%' : '<span class="text-muted">Not taken</span>' ?></td>
                      <td><?= e(participantLevelName($myPrePct)) ?></td>
                      <td>
                        <?php if (!$myPre): ?>
                          <span class="badge bg-secondary">Not taken</span>
                        <?php elseif (($myPre['pending_subjective'] ?? 0) > 0): ?>
                          <span class="badge bg-warning text-dark">Awaiting marking</span>
                        <?php elseif ($myPre['is_finalized'] ?? 0): ?>
                          <span class="badge bg-success">Finalized</span>
                        <?php else: ?>
                          <span class="badge bg-info">Submitted</span>
                        <?php endif; ?>
                      </td>
                      <td class="small text-gray"><?= $myPre ? formatDateTime($myPre['submitted_at']) : '—' ?></td>
                    </tr>
                  <?php endif; ?>
                  <?php if ($postTest): ?>
                    <tr>
                      <td><?= e($postTest['title']) ?> <span class="badge bg-success ms-1">Post-test</span></td>
                      <td><?= $myPostPct !== null ? number_format($myPostPct, 1) . '%' : '<span class="text-muted">Not taken</span>' ?></td>
                      <td><?= e(participantLevelName($myPostPct)) ?></td>
                      <td>
                        <?php if (!$myPost): ?>
                          <span class="badge bg-secondary">Not taken</span>
                        <?php elseif (($myPost['pending_subjective'] ?? 0) > 0): ?>
                          <span class="badge bg-warning text-dark">Awaiting marking</span>
                        <?php elseif ($myPost['is_finalized'] ?? 0): ?>
                          <span class="badge bg-success">Finalized</span>
                        <?php else: ?>
                          <span class="badge bg-info">Submitted</span>
                        <?php endif; ?>
                      </td>
                      <td class="small text-gray"><?= $myPost ? formatDateTime($myPost['submitted_at']) : '—' ?></td>
                    </tr>
                  <?php endif; ?>
                  <?php if (!$preTest && !$postTest): ?>
                    <tr><td colspan="5" class="text-gray">No tests configured for this course yet.</td></tr>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="card card-shadow border-0">
          <div class="card-body">
            <h6 class="fw-600 text-navy"><i class="fa fa-graduation-cap me-2"></i>Course</h6>
            <?php if (courseThumbnailUrl($course['thumbnail']) !== ''): ?>
              <img src="<?= e(courseThumbnailUrl($course['thumbnail'])) ?>" alt="<?= e($course['title']) ?>"
                   class="img-fluid rounded-3 mb-3">
            <?php endif; ?>
            <h5 class="fw-700"><?= e($course['title']) ?></h5>
            <div class="small text-gray mb-3"><?= e($course['department_name']) ?></div>
            <a href="<?= APP_URL ?>/modules/courses/view.php?id=<?= (int)$course['id'] ?>"
               class="btn btn-navy w-100">
              <i class="fa fa-arrow-left me-2"></i>Back to Course
            </a>
            <?php if ($postTest && $myPostPct === null && !$awaitingPost): ?>
              <a href="<?= APP_URL ?>/modules/courses/take_test.php?test_id=<?= (int)$postTest['id'] ?>"
                 class="btn btn-gold w-100 mt-2">
                <i class="fa fa-clipboard-check me-2"></i>Take Post-Test
              </a>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
  <?php endif; ?>
</div>

<?php /* Result charts — rendered with the Chart.js already loaded by the footer. */ ?>
<?php if ($isFacilitatorView === false && $bd): ?>
<script>
window.addEventListener('load', function () {
  if (typeof Chart === 'undefined') return;

  // 1) Marks by question type (earned vs maximum, per section)
  var marksEl = document.getElementById('sectionMarksChart');
  if (marksEl) {
    new Chart(marksEl, {
      type: 'bar',
      data: {
        labels: <?= json_encode($chartLabels) ?>,
        datasets: [
          { label: 'Marks earned',
            data: <?= json_encode($chartEarned) ?>,
            backgroundColor: '#2E75B6' },
          { label: 'Maximum marks',
            data: <?= json_encode($chartMax) ?>,
            backgroundColor: '#dfe6f0' }
        ]
      },
      options: {
        responsive: true,
        plugins: { legend: { position: 'bottom' } },
        scales: {
          x: { stacked: true, grid: { display: false } },
          y: { stacked: true, beginAtZero: true, ticks: { precision: 0 } }
        }
      }
    });
  }

  // 2) Objective answers: correct / incorrect / awaiting marking
  var pieEl = document.getElementById('objectivePieChart');
  if (pieEl) {
    new Chart(pieEl, {
      type: 'doughnut',
      data: {
        labels: ['Correct', 'Incorrect', 'Awaiting marking'],
        datasets: [{
          data: [<?= (int)$pieCorrect ?>, <?= (int)$pieIncorrect ?>, <?= (int)$piePending ?>],
          backgroundColor: ['#2E8B57', '#C0392B', '#C9971A'],
          borderWidth: 0
        }]
      },
      options: {
        responsive: true,
        cutout: '55%',
        plugins: { legend: { position: 'bottom' } }
      }
    });
  }
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
