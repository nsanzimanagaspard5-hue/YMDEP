<?php
/**
 * modules/courses/test_questions.php - Manage Test Questions
 * Supports: multiple_choice, multiple_answer, true_false, short_answer, long_answer
 */
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/tinmce.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Test Questions';

$testId = (int)($_GET['test_id'] ?? 0);
if (!$testId) redirect(APP_URL . '/modules/courses/index.php');

$stmt = db()->prepare('SELECT t.*, c.title AS course_title, c.id AS course_id FROM tests t JOIN courses c ON t.course_id = c.id WHERE t.id = ?');
$stmt->execute([$testId]);
$test = $stmt->fetch();
if (!$test) { flash('error', 'Test not found.'); redirect(APP_URL . '/modules/courses/index.php'); }

$stmt = db()->prepare('SELECT * FROM courses WHERE id = ?');
$stmt->execute([(int)$test['course_id']]);
$course = $stmt->fetch();

// An approved facilitator may only manage tests of their OWN department;
// admins manage everything. Mentors/participants may not.
if (!isAdmin() && !canManageCourse($course, $u)) {
    http_response_code(403); include __DIR__ . '/../../includes/403.php'; exit;
}

// Ensure Phase 3 schema exists
ensureAssessmentSchema();

$questions = [];
try {
    $stmt = db()->prepare('SELECT * FROM test_questions WHERE test_id = ? ORDER BY order_index, id');
    $stmt->execute([$testId]);
    $questions = $stmt->fetchAll();
} catch (Throwable $e) {}

// ── Assessment summary ──────────────────────────────────────────────────────
function assessmentSummary(int $testId, array $questions): array {
    $byType = ['multiple_choice'=>0,'multiple_answer'=>0,'true_false'=>0,'short_answer'=>0,'long_answer'=>0];
    $totalAllocated = 0.0;
    foreach ($questions as $q) {
        $t = $q['question_type'] ?? 'multiple_choice';
        $byType[$t] = ($byType[$t] ?? 0) + 1;
        $totalAllocated += (float)($q['points'] ?? 0);
    }
    return ['by_type' => $byType, 'total_allocated' => $totalAllocated, 'count' => count($questions)];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = sanitize($_POST['action'] ?? '');

    if ($action === 'add_question') {
        $questionText = ymdep_tinmce_sanitize($_POST['question_text'] ?? '');
        $questionType = sanitize($_POST['question_type'] ?? 'multiple_choice');
        $points       = round((float)($_POST['points'] ?? 1.0), 2);
        $orderIndex   = (int)($_POST['order_index'] ?? count($questions));
        $rubric       = sanitize($_POST['rubric'] ?? '');
        $scoringPolicy= in_array($_POST['scoring_policy'] ?? 'exact', ['exact','partial'], true)
                        ? $_POST['scoring_policy'] : 'exact';

        $validTypes = ['multiple_choice','multiple_answer','true_false','short_answer','long_answer'];
        if (!in_array($questionType, $validTypes, true)) $questionType = 'multiple_choice';
        if ($points <= 0) $points = 1.0;

        if (mb_strlen($questionText) < 3) {
            flash('error', 'Question text is required (at least 3 characters).');
        } else {
            try {
                $cols = tableColumns('test_questions');
                $hasRubric  = in_array('rubric', $cols, true);
                $hasPolicy  = in_array('scoring_policy', $cols, true);

                if ($hasRubric && $hasPolicy) {
                    $stmt = db()->prepare('INSERT INTO test_questions (test_id, question_text, question_type, points, scoring_policy, rubric, order_index) VALUES (?,?,?,?,?,?,?)');
                    $stmt->execute([$testId, $questionText, $questionType, $points, $scoringPolicy, $rubric ?: null, $orderIndex]);
                } else {
                    $stmt = db()->prepare('INSERT INTO test_questions (test_id, question_text, question_type, points, order_index) VALUES (?,?,?,?,?)');
                    $stmt->execute([$testId, $questionText, $questionType, $points, $orderIndex]);
                }
                $questionId = (int)db()->lastInsertId();

                if ($questionType === 'multiple_choice') {
                    $correctIdx = (int)($_POST['correct_option'] ?? -1);
                    foreach ($_POST['options'] ?? [] as $idx => $optText) {
                        $optText = sanitize($optText);
                        if ($optText === '') continue;
                        db()->prepare('INSERT INTO test_answer_options (question_id, option_text, is_correct, order_index) VALUES (?,?,?,?)')
                            ->execute([$questionId, $optText, ($correctIdx === (int)$idx) ? 1 : 0, (int)$idx]);
                    }
                } elseif ($questionType === 'multiple_answer') {
                    $correctIdxs = array_map('intval', (array)($_POST['correct_options'] ?? []));
                    foreach ($_POST['options'] ?? [] as $idx => $optText) {
                        $optText = sanitize($optText);
                        if ($optText === '') continue;
                        db()->prepare('INSERT INTO test_answer_options (question_id, option_text, is_correct, order_index) VALUES (?,?,?,?)')
                            ->execute([$questionId, $optText, in_array((int)$idx, $correctIdxs, true) ? 1 : 0, (int)$idx]);
                    }
                } elseif ($questionType === 'true_false') {
                    $tfCorrect = sanitize($_POST['tf_correct'] ?? 'true');
                    foreach ([['True', $tfCorrect === 'true'], ['False', $tfCorrect === 'false']] as $i => [$txt, $correct]) {
                        db()->prepare('INSERT INTO test_answer_options (question_id, option_text, is_correct, order_index) VALUES (?,?,?,?)')
                            ->execute([$questionId, $txt, $correct ? 1 : 0, $i]);
                    }
                }
                // short_answer and long_answer: no options needed

                flash('success', 'Question added successfully.');
                redirect(APP_URL . '/modules/courses/test_questions.php?test_id=' . $testId);
            } catch (PDOException $e) {
                error_log('Question creation error: ' . $e->getMessage());
                flash('error', 'Failed to add question. Please try again.');
            }
        }
    } elseif ($action === 'delete_question') {
        $questionId = (int)($_POST['question_id'] ?? 0);
        if ($questionId) {
            db()->prepare('DELETE FROM test_questions WHERE id = ? AND test_id = ?')->execute([$questionId, $testId]);
            flash('success', 'Question deleted.');
            redirect(APP_URL . '/modules/courses/test_questions.php?test_id=' . $testId);
        }
    }
}

$summary = assessmentSummary($testId, $questions);
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-question-circle me-2"></i>Test Questions</h6>
    <p class="text-gray mb-0 small">
      <?= e($test['title']) ?> &mdash;
      <?= $test['test_type'] === 'pre_test' ? 'Pre-test' : 'Post-test' ?> &mdash;
      <?= e($test['course_title']) ?>
    </p>
  </div>
  <a href="<?= APP_URL ?>/modules/courses/tests.php?id=<?= $test['course_id'] ?>" class="btn btn-outline-secondary btn-sm">
    <i class="fa fa-arrow-left me-1"></i>Back to Tests
  </a>
</div>

<?= flashHtml() ?>

<!-- Assessment summary -->
<div class="card card-shadow border-0 mb-4">
  <div class="card-body py-3">
    <div class="row g-3 text-center">
      <div class="col-6 col-md-2">
        <div class="fw-700 text-navy" style="font-size:1.4rem;"><?= $summary['count'] ?></div>
        <div class="small text-gray">Total Questions</div>
      </div>
      <div class="col-6 col-md-2">
        <div class="fw-700 text-digital" style="font-size:1.4rem;"><?= number_format($summary['total_allocated'], 1) ?></div>
        <div class="small text-gray">Marks Allocated</div>
      </div>
      <?php foreach ([
        ['multiple_choice','MC','primary'],['multiple_answer','Multi-A','info'],
        ['true_false','T/F','success'],['short_answer','Short','warning'],['long_answer','Long','danger']
      ] as [$type,$label,$color]): ?>
        <div class="col-4 col-md-1">
          <div class="fw-700 text-<?= $color ?>"><?= $summary['by_type'][$type] ?></div>
          <div class="small text-gray"><?= $label ?></div>
        </div>
      <?php endforeach; ?>
      <?php if ($test['passing_score']): ?>
        <div class="col-6 col-md-2">
          <div class="fw-700 text-navy"><?= $test['passing_score'] ?>%</div>
          <div class="small text-gray">Pass Threshold</div>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="row g-4">
  <!-- Add question form -->
  <div class="col-lg-5">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-plus me-2"></i>Add Question</h6>
      </div>
      <div class="card-body">
        <form method="post" action="<?= $_SERVER['PHP_SELF'] ?>?test_id=<?= $testId ?>" novalidate>
          <?= csrfField() ?>
          <input type="hidden" name="action" value="add_question">

          <div class="mb-3">
            <label class="form-label" for="question_type">Question Type *</label>
            <select class="form-select" id="question_type" name="question_type" required onchange="toggleQType()">
              <option value="multiple_choice">Single-answer Multiple Choice</option>
              <option value="multiple_answer">Multiple-answer (checkboxes)</option>
              <option value="true_false">True / False</option>
              <option value="short_answer">Short Answer (human-marked)</option>
              <option value="long_answer">Long Answer (human-marked)</option>
            </select>
          </div>

          <div class="mb-3">
            <label class="form-label" for="question_text">Question *</label>
            <textarea class="form-control tinmce" id="question_text" name="question_text" data-upload-subdir="courses" rows="4" required></textarea>
          </div>

          <div class="row g-2 mb-3">
            <div class="col-6">
              <label class="form-label" for="points">Marks *</label>
              <input class="form-control" type="number" id="points" name="points" value="1" min="0.1" step="0.1" required>
            </div>
            <div class="col-6">
              <label class="form-label" for="order_index">Order</label>
              <input class="form-control" type="number" id="order_index" name="order_index" value="<?= count($questions) ?>" min="0">
            </div>
          </div>

          <!-- Single-answer MC options -->
          <div id="mc_options">
            <label class="form-label">Answer Options * <small class="text-gray">(select correct)</small></label>
            <div id="mc_container">
              <?php for ($i = 0; $i < 4; $i++): ?>
                <div class="input-group mb-2">
                  <input class="form-control form-control-sm" type="text" name="options[]" placeholder="Option <?= $i+1 ?>">
                  <div class="input-group-text">
                    <input type="radio" name="correct_option" value="<?= $i ?>" title="Correct answer" <?= $i===0?'checked':'' ?>>
                  </div>
                </div>
              <?php endfor; ?>
            </div>
            <button type="button" class="btn btn-sm btn-outline-secondary mt-1" onclick="addMcOption()">
              <i class="fa fa-plus me-1"></i>Add Option
            </button>
          </div>

          <!-- Multiple-answer options -->
          <div id="ma_options" style="display:none;">
            <label class="form-label">Answer Options * <small class="text-gray">(check all correct)</small></label>
            <div id="ma_container">
              <?php for ($i = 0; $i < 4; $i++): ?>
                <div class="input-group mb-2">
                  <input class="form-control form-control-sm" type="text" name="options[]" placeholder="Option <?= $i+1 ?>">
                  <div class="input-group-text">
                    <input type="checkbox" name="correct_options[]" value="<?= $i ?>" title="Correct answer">
                  </div>
                </div>
              <?php endfor; ?>
            </div>
            <button type="button" class="btn btn-sm btn-outline-secondary mt-1" onclick="addMaOption()">
              <i class="fa fa-plus me-1"></i>Add Option
            </button>
            <div class="mt-2">
              <label class="form-label small">Scoring Policy</label>
              <select class="form-select form-select-sm" name="scoring_policy">
                <option value="exact">Exact match (all-or-nothing)</option>
                <option value="partial">Partial credit (per correct option)</option>
              </select>
            </div>
          </div>

          <!-- True/False -->
          <div id="tf_options" style="display:none;">
            <label class="form-label">Correct Answer *</label>
            <div class="form-check">
              <input class="form-check-input" type="radio" name="tf_correct" id="tf_true" value="true" checked>
              <label class="form-check-label" for="tf_true">True</label>
            </div>
            <div class="form-check">
              <input class="form-check-input" type="radio" name="tf_correct" id="tf_false" value="false">
              <label class="form-check-label" for="tf_false">False</label>
            </div>
          </div>

          <!-- Rubric for subjective -->
          <div id="rubric_field" style="display:none;" class="mt-3">
            <label class="form-label" for="rubric">Marking Rubric <small class="text-gray">(optional, shown to marker)</small></label>
            <textarea class="form-control form-control-sm" id="rubric" name="rubric" rows="3"
                      placeholder="Describe what a full-marks answer looks like..."></textarea>
          </div>

          <button class="btn btn-navy w-100 mt-3" type="submit">
            <i class="fa fa-plus me-2"></i>Add Question
          </button>
        </form>
      </div>
    </div>
  </div>

  <!-- Question list -->
  <div class="col-lg-7">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-list me-2"></i>Questions (<?= count($questions) ?>)</h6>
      </div>
      <div class="card-body pt-0">
        <?php if ($questions): ?>
          <div class="list-group list-group-flush">
            <?php foreach ($questions as $q):
              $options = [];
              if (in_array($q['question_type'], ['multiple_choice','multiple_answer','true_false'], true)) {
                  $s2 = db()->prepare('SELECT * FROM test_answer_options WHERE question_id = ? ORDER BY order_index');
                  $s2->execute([(int)$q['id']]);
                  $options = $s2->fetchAll();
              }
              $typeColors = [
                'multiple_choice'=>'primary','multiple_answer'=>'info',
                'true_false'=>'success','short_answer'=>'warning','long_answer'=>'danger'
              ];
              $typeLabels = [
                'multiple_choice'=>'Single MC','multiple_answer'=>'Multi-Answer',
                'true_false'=>'True/False','short_answer'=>'Short Answer','long_answer'=>'Long Answer'
              ];
            ?>
              <div class="list-group-item px-0">
                <div class="d-flex justify-content-between align-items-start">
                  <div class="flex-grow-1">
                    <div class="d-flex align-items-center gap-2 mb-1 flex-wrap">
                      <span class="badge bg-secondary">#<?= (int)$q['order_index'] + 1 ?></span>
                      <span class="badge bg-<?= $typeColors[$q['question_type']] ?? 'secondary' ?>">
                        <?= $typeLabels[$q['question_type']] ?? $q['question_type'] ?>
                      </span>
                      <span class="badge bg-success"><?= number_format((float)$q['points'], 1) ?> pts</span>
                      <?php if (!empty($q['scoring_policy']) && $q['question_type'] === 'multiple_answer'): ?>
                        <span class="badge bg-light text-dark border"><?= $q['scoring_policy'] ?></span>
                      <?php endif; ?>
                    </div>
                    <div class="fw-600 mb-1"><?= renderRichHtml((string)$q['question_text']) ?></div>
                    <?php if ($options): ?>
                      <div class="small text-gray ms-2">
                        <?php foreach ($options as $opt): ?>
                          <div class="<?= $opt['is_correct'] ? 'text-success fw-600' : '' ?>">
                            <?= $opt['is_correct'] ? '✓' : '○' ?> <?= e($opt['option_text']) ?>
                          </div>
                        <?php endforeach; ?>
                      </div>
                    <?php elseif (in_array($q['question_type'], ['short_answer','long_answer'], true)): ?>
                      <div class="small text-muted fst-italic">
                        <?= $q['question_type'] === 'long_answer' ? 'Long written response' : 'Short written response' ?> — human-marked
                        <?php if (!empty($q['rubric'])): ?>
                          <span class="badge bg-light text-dark border ms-1"><i class="fa fa-scroll me-1"></i>Rubric set</span>
                        <?php endif; ?>
                      </div>
                    <?php endif; ?>
                  </div>
                  <form method="post" class="ms-2 flex-shrink-0">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="delete_question">
                    <input type="hidden" name="question_id" value="<?= $q['id'] ?>">
                    <button class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this question?')">
                      <i class="fa fa-trash"></i>
                    </button>
                  </form>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <p class="text-gray mb-0 py-4 text-center">No questions yet. Add your first question.</p>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<script>
var mcOptionCount = 4;
var maOptionCount = 4;

function toggleQType() {
    var t = document.getElementById('question_type').value;
    document.getElementById('mc_options').style.display    = t === 'multiple_choice' ? '' : 'none';
    document.getElementById('ma_options').style.display    = t === 'multiple_answer' ? '' : 'none';
    document.getElementById('tf_options').style.display    = t === 'true_false'      ? '' : 'none';
    document.getElementById('rubric_field').style.display  = (t === 'short_answer' || t === 'long_answer') ? '' : 'none';
}

function addMcOption() {
    var c = document.getElementById('mc_container');
    var d = document.createElement('div');
    d.className = 'input-group mb-2';
    d.innerHTML = '<input class="form-control form-control-sm" type="text" name="options[]" placeholder="Option ' + (++mcOptionCount) + '">'
                + '<div class="input-group-text"><input type="radio" name="correct_option" value="' + (mcOptionCount-1) + '" title="Correct answer"></div>';
    c.appendChild(d);
}

function addMaOption() {
    var c = document.getElementById('ma_container');
    var d = document.createElement('div');
    d.className = 'input-group mb-2';
    d.innerHTML = '<input class="form-control form-control-sm" type="text" name="options[]" placeholder="Option ' + (++maOptionCount) + '">'
                + '<div class="input-group-text"><input type="checkbox" name="correct_options[]" value="' + (maOptionCount-1) + '" title="Correct answer"></div>';
    c.appendChild(d);
}

document.addEventListener('DOMContentLoaded', toggleQType);
</script>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>
