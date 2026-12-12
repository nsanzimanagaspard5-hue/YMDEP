<?php
/**
 * dashboard/index.php - Role-based dashboard overview
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Dashboard';
$uid = (int)$u['id'];

function _count(string $sql, array $params = []): int {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

// ── Stats per role ──
$stats = ['upcoming' => 0, 'attended' => 0, 'resources' => 0, 'certificates' => 0];

if (in_array($u['role_slug'], ['participant','volunteer'], true)) {
    $stats['upcoming']    = _count("SELECT COUNT(*) FROM sessions s JOIN session_enrollments se ON se.session_id = s.id WHERE se.user_id = ? AND s.status = 'scheduled' AND s.session_date >= CURDATE()", [$uid]);
    $stats['attended']    = _count("SELECT COUNT(*) FROM attendance WHERE user_id = ? AND status IN ('present','late','partial')", [$uid]);
    $stats['certificates']= _count("SELECT COUNT(*) FROM certificates WHERE user_id = ?", [$uid]);
    $stats['donations']   = _count("SELECT COUNT(*) FROM donations WHERE user_id = ?", [$uid]);
} elseif (in_array($u['role_slug'], ['facilitator','super_admin','director','dept_manager'], true)) {
    $stats['upcoming'] = _count("SELECT COUNT(*) FROM sessions WHERE facilitator_id = ? AND status = 'scheduled' AND session_date >= CURDATE()", [$uid]);
    $stats['attended'] = _count("SELECT COUNT(*) FROM attendance WHERE status IN ('present','late','partial')");
    $stats['resources']= _count("SELECT COUNT(*) FROM resources WHERE uploader_id = ?", [$uid]);
} elseif ($u['role_slug'] === 'partner') {
    $stats['certificates'] = _count('SELECT COUNT(*) FROM certificates');
    $stats['attended']     = _count('SELECT COUNT(*) FROM attendance');
    $stats['upcoming']     = _count("SELECT COUNT(*) FROM sessions WHERE status = 'scheduled'");
}

// ── Upcoming sessions ──
$upcoming = [];
$base = "SELECT s.*, u.first_name AS fac_first, u.last_name AS fac_last
         FROM sessions s JOIN users u ON u.id = s.facilitator_id WHERE ";
$tail = " AND s.status = 'scheduled' AND s.session_date >= CURDATE() ORDER BY s.session_date, s.start_time LIMIT 5";

if (in_array($u['role_slug'], ['participant','volunteer'], true)) {
    $stmt = db()->prepare($base . "EXISTS(SELECT 1 FROM session_enrollments se WHERE se.session_id = s.id AND se.user_id = ?)" . $tail);
    $stmt->execute([$uid]);
    $upcoming = $stmt->fetchAll();
} elseif (in_array($u['role_slug'], ['facilitator','super_admin','director','dept_manager'], true)) {
    $stmt = db()->prepare($base . "s.facilitator_id = ?" . $tail);
    $stmt->execute([$uid]);
    $upcoming = $stmt->fetchAll();
}

// ── Recent notifications ──
$notifs = [];
try {
    $stmt = db()->prepare('SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 5');
    $stmt->execute([$uid]);
    $notifs = $stmt->fetchAll();
} catch (Throwable $e) {}

// ── Course data per role ──
$myEnrollments = [];      // participant/volunteer enrollments
$facCourseCount = 0;
$facFieldName = '';

if (in_array($u['role_slug'], ['participant','volunteer'], true)) {
    try {
        $stmt = db()->prepare(
            'SELECT ce.id AS enrollment_id, ce.status AS enrollment_status, ce.enrolled_at,
                    c.id AS course_id, c.title, c.thumbnail, c.pillar,
                    t.pre_test_id, t.post_test_id
             FROM course_enrollments ce
             JOIN courses c ON c.id = ce.course_id
             LEFT JOIN (
                SELECT course_id,
                       MAX(CASE WHEN test_type = "pre_test" THEN id END) AS pre_test_id,
                       MAX(CASE WHEN test_type = "post_test" THEN id END) AS post_test_id
                FROM tests WHERE is_active = 1 GROUP BY course_id
             ) t ON t.course_id = c.id
             WHERE ce.user_id = ? AND ce.status = \'active\'
             ORDER BY ce.enrolled_at DESC LIMIT 10'
        );
        $stmt->execute([$uid]);
        $myEnrollments = $stmt->fetchAll();
        foreach ($myEnrollments as &$en) {
            $cid = (int)$en['course_id'];
            $cState = courseCompletionState($cid, $uid);
            $en['has_pre']      = (bool)$cState['has_pre'];
            $en['has_post']     = (bool)$cState['has_post'];
            $en['pre_done']     = (bool)$cState['pre_submitted'];
            $en['post_done']    = (bool)$cState['post_submitted'];
            $en['post_pending'] = (int)$cState['post_pending_marking'];
            $en['lessons_total']= (int)$cState['lessons_total'];
            $en['lessons_done'] = (int)$cState['lessons_done'];
            $en['post_eligible']= (!$en['has_pre'] || $en['pre_done'])
                && ($en['lessons_total'] === 0 || $en['lessons_done'] >= $en['lessons_total']);
            $en['attempts_count'] = 0;
            try {
                $acStmt = db()->prepare('SELECT COUNT(*) FROM test_attempts WHERE course_id = ? AND user_id = ? AND status = "graded"');
                $acStmt->execute([$cid, $uid]);
                $en['attempts_count'] = (int)$acStmt->fetchColumn();
            } catch (Throwable $e) {}
            $en['progress_pct'] = courseProgressPercent($cid, $uid)['percent'];
            $en['status_key']   = courseProgressStatus($cid, $uid)['key'];
        }
        unset($en);
    } catch (Throwable $e) {}
} elseif ($u['role_slug'] === 'facilitator' && $u['approval_status'] === 'approved') {
    try {
        $stmt = db()->prepare('SELECT COUNT(*) FROM courses WHERE facilitator_id = ?');
        $stmt->execute([$uid]);
        $facCourseCount = (int)$stmt->fetchColumn();
    } catch (Throwable $e) {}
    try {
        $stmt = db()->prepare('SELECT d.name FROM departments d JOIN users u ON u.facilitator_field_id = d.id WHERE u.id = ?');
        $stmt->execute([$uid]);
        $facFieldName = $stmt->fetchColumn();
        $facFieldName = $facFieldName ?: '';
    } catch (Throwable $e) { $facFieldName = ''; }
}

// Mentorship overview for approved mentors
$mentorCourseCount = 0;
if ($u['role_slug'] === 'mentor' && $u['approval_status'] === 'approved') {
    try {
        $stmt = db()->prepare('SELECT COUNT(*) FROM courses WHERE is_published = 1');
        $stmt->execute();
        $mentorCourseCount = (int)$stmt->fetchColumn();
    } catch (Throwable $e) {}
}

// Inbox summary for mentors / all users
$msgCount = 0;
try {
    $stmt = db()->prepare('SELECT COUNT(*) FROM messages WHERE recipient_id = ? AND is_read = 0');
    $stmt->execute([$uid]);
    $msgCount = (int)$stmt->fetchColumn();
} catch (Throwable $e) {}
?>
<?php include __DIR__ . '/../includes/dash_header.php'; ?>

<?php if (in_array($u['role_slug'], ['facilitator','mentor'], true) && $u['approval_status'] === 'pending'): ?>
  <div class="alert alert-warning d-flex align-items-center gap-2" role="alert">
    <i class="fa fa-hourglass-half fa-lg"></i>
    <div>
      <strong>Pending Admin Approval.</strong> Your <?= $u['role_slug'] === 'facilitator' ? 'facilitator' : 'mentor' ?> application has been submitted and is awaiting administrator review. You will receive <?= $u['role_slug'] === 'facilitator' ? 'facilitator' : 'mentor' ?> access once an administrator approves your request.
    </div>
  </div>
<?php elseif (in_array($u['role_slug'], ['facilitator','mentor'], true) && $u['approval_status'] === 'rejected'): ?>
  <div class="alert alert-danger d-flex align-items-center gap-2" role="alert">
    <i class="fa fa-circle-xmark fa-lg"></i>
    <div>
      <strong><?= ucfirst($u['role_slug']) ?> Application Rejected.</strong> Please contact the YEI administration for more information.
    </div>
  </div>
<?php endif; ?>

<?php if ($u['role_slug'] === 'mentor' && $u['approval_status'] === 'approved'): ?>
  <div class="card card-shadow border-0 mb-4">
    <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
      <div>
        <h6 class="fw-700 text-navy mb-1"><i class="fa fa-hands-holding-child me-2"></i>Mentor Dashboard</h6>
        <p class="text-gray mb-0 small">
          Welcome, <?= e($u['first_name']) ?>. As a mentor you can manage your profile and communicate with YEI administrators, approved facilitators and participants. Mentors do not modify YEI content.
        </p>
      </div>
      <div class="d-flex gap-2">
        <a href="<?= APP_URL ?>/modules/messages/index.php?view=compose" class="btn btn-navy btn-sm"><i class="fa fa-pen me-1"></i>New Message</a>
        <a href="<?= APP_URL ?>/modules/messages/index.php" class="btn btn-outline-secondary btn-sm"><i class="fa fa-envelope me-1"></i>Inbox <?= $msgCount ? '<span class="badge bg-danger ms-1">' . $msgCount . '</span>' : '' ?></a>
        <a href="<?= APP_URL ?>/dashboard/profile.php" class="btn btn-outline-secondary btn-sm"><i class="fa fa-user me-1"></i>My Profile</a>
      </div>
    </div>
  </div>
<?php endif; ?>

<?php if ($u['role_slug'] === 'facilitator' && $u['approval_status'] === 'approved'): ?>
  <div class="card card-shadow border-0 mb-4">
    <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
      <div>
        <h6 class="fw-700 text-navy mb-1"><i class="fa fa-chalkboard-user me-2"></i>Facilitator Dashboard</h6>
        <p class="text-gray mb-0 small">
          <?php if ($facFieldName): ?>
            Facilitation field: <strong><?= e($facFieldName) ?></strong> &middot;
          <?php endif; ?>
          You currently have <strong><?= (int)$facCourseCount ?></strong> course<?= $facCourseCount === 1 ? '' : 's' ?>. Create and manage your own courses, pre-tests and post-tests.
        </p>
      </div>
      <div class="d-flex gap-2">
        <a href="<?= APP_URL ?>/modules/courses/index.php" class="btn btn-navy btn-sm"><i class="fa fa-graduation-cap me-1"></i>Manage Courses</a>
        <a href="<?= APP_URL ?>/modules/courses/create.php" class="btn btn-gold btn-sm"><i class="fa fa-plus me-1"></i>New Course</a>
      </div>
    </div>
  </div>
<?php endif; ?>

<div class="row g-3 mb-4">
  <?php
  $cards = [
      ['upcoming',    'fa-calendar-plus',  'Upcoming Sessions', 'digital'],
      ['attended',    'fa-user-check',     'Attendance Recorded', 'mental'],
      ['resources',   'fa-folder-open',    'My Resources', 'financial'],
      ['certificates','fa-award',          'Certificates', 'navy'],
  ];
  if (in_array($u['role_slug'], ['participant','volunteer'], true)) {
      $cards[] = ['donations', 'fa-hand-holding-heart', 'My Donations', 'financial'];
  }
  foreach ($cards as [$key, $icon, $label, $color]):
      $bg = $color === 'mental' ? 'pillar-mental-bg' : ($color === 'financial' ? 'pillar-financial-bg' : 'pillar-digital-bg'); ?>
    <div class="col-6 col-lg-3">
      <div class="stat-card d-flex align-items-center gap-3">
        <div class="stat-icon <?= $bg ?>"><i class="fa <?= $icon ?>"></i></div>
        <div>
          <div class="stat-value"><?= number_format($stats[$key] ?? 0) ?></div>
          <div class="stat-label"><?= $label ?></div>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<div class="row g-4">
  <div class="col-lg-8">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white fw-600 text-navy border-0 pt-3"><i class="fa fa-calendar-check me-2"></i>Upcoming Sessions</div>
      <div class="card-body pt-0">
        <?php if ($upcoming): ?>
          <div class="list-group list-group-flush">
            <?php foreach ($upcoming as $s): ?>
              <div class="list-group-item px-0 d-flex justify-content-between align-items-center">
                <div>
                  <div class="fw-600"><?= e($s['title']) ?></div>
                  <div class="small text-gray">
                    <i class="fa fa-calendar-day me-1"></i><?= formatDate($s['session_date']) ?>
                    &nbsp;<i class="fa fa-clock me-1"></i><?= substr($s['start_time'],0,5) ?> – <?= substr($s['end_time'],0,5) ?>
                    &nbsp;<span class="badge <?= pillarBadgeClass($s['pillar']) ?>"><?= pillarLabel($s['pillar']) ?></span>
                  </div>
                </div>
                <a href="<?= APP_URL ?>/modules/sessions/join.php?id=<?= (int)$s['id'] ?>"
                   class="btn btn-sm btn-navy flex-shrink-0 ms-2"
                   title="Join this session — your attendance is recorded automatically">
                  <i class="fa fa-video me-1"></i>Join
                </a>
                <span class="badge bg-light text-dark"><?= e($s['session_code']) ?></span>
              </div>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <p class="text-gray mb-0 py-3">No upcoming sessions.</p>
        <?php endif; ?>
      </div>
    </div>

    <?php if (in_array($u['role_slug'], ['participant','volunteer'], true) && $myEnrollments): ?>
      <div class="card card-shadow border-0 mt-4">
        <div class="card-header bg-white fw-600 text-navy border-0 pt-3"><i class="fa fa-graduation-cap me-2"></i>My Courses</div>
        <div class="card-body pt-0">
          <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
              <thead class="table-light">
                <tr>
                  <th>Course</th>
                  <th>Pre-Test</th>
                  <th>Topics</th>
                  <th>Post-Test</th>
                  <th>Progress</th>
                  <th>Result / Level</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($myEnrollments as $en):
                  $tRem = max(0, (int)$en['lessons_total'] - (int)$en['lessons_done']);
                ?>
                  <tr>
                    <td>
                      <div class="fw-600"><?= e($en['title']) ?></div>
                      <div class="small text-gray">
                        <?= pillarLabel($en['pillar']) ?>
                        &middot; <?= (int)$en['attempts_count'] ?> attempt<?= (int)$en['attempts_count'] === 1 ? '' : 's' ?>
                      </div>
                    </td>
                    <td>
                      <?php if (!$en['has_pre']): ?>
                        <span class="badge bg-light text-dark border">None</span>
                      <?php elseif ($en['pre_done']): ?>
                        <span class="badge bg-success"><i class="fa fa-check me-1"></i>Done</span>
                      <?php else: ?>
                        <a href="<?= APP_URL ?>/modules/courses/take_test.php?test_id=<?= (int)$en['pre_test_id'] ?>" class="badge bg-warning text-dark text-decoration-none">Required</a>
                      <?php endif; ?>
                    </td>
                    <td class="small">
                      <?php if ($en['lessons_total'] > 0): ?>
                        <span class="fw-600"><?= (int)$en['lessons_done'] ?> / <?= (int)$en['lessons_total'] ?></span>
                        <div class="text-muted"><?= $tRem === 0 ? 'All completed' : $tRem . ' remaining' ?></div>
                      <?php else: ?>
                        <span class="text-muted">—</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <?php if (!$en['has_post']): ?>
                        <span class="badge bg-light text-dark border">None</span>
                      <?php elseif ($en['post_done']): ?>
                        <?php if ($en['post_pending'] > 0): ?>
                          <span class="badge bg-warning text-dark" title="Written answers are still awaiting marking">
                            <i class="fa fa-clock me-1"></i>Awaiting marking
                          </span>
                        <?php else: ?>
                          <span class="badge bg-success"><i class="fa fa-check me-1"></i>Done</span>
                        <?php endif; ?>
                      <?php elseif ($en['post_eligible']): ?>
                        <a href="<?= APP_URL ?>/modules/courses/take_test.php?test_id=<?= (int)$en['post_test_id'] ?>" class="badge bg-primary text-decoration-none">Unlocked</a>
                      <?php else: ?>
                        <span class="badge bg-secondary" title="Complete pre-test and all topics first">Locked</span>
                      <?php endif; ?>
                    </td>
                    <td class="small">
                      <div class="d-flex align-items-center gap-2">
                        <div class="progress flex-grow-1" style="height:6px;min-width:60px;">
                          <div class="progress-bar" role="progressbar"
                               style="width:<?= (int)$en['progress_pct'] ?>%;background:<?= $en['status_key'] === 'completed' ? '#2E75B6' : '#2E8B57' ?>;"
                               aria-valuenow="<?= (int)$en['progress_pct'] ?>" aria-valuemin="0" aria-valuemax="100"></div>
                        </div>
                        <span class="fw-600"><?= (int)$en['progress_pct'] ?>%</span>
                      </div>
                    </td>
                    <td class="small">
                      <?php
                      if ($en['post_test_id']) {
                          $s2 = db()->prepare('SELECT ta.percentage, ta.is_published, t.publish_mode FROM test_attempts ta JOIN tests t ON t.id = ta.test_id WHERE ta.test_id = ? AND ta.user_id = ? AND ta.status = "graded" ORDER BY ta.submitted_at DESC LIMIT 1');
                          $s2->execute([(int)$en['post_test_id'], $uid]);
                          $postRow = $s2->fetch();
                          if ($postRow && attemptVisibleToParticipant($postRow, ['publish_mode' => $postRow['publish_mode'] ?? 'auto'])) {
                              $pct = $postRow['percentage'];
                              echo $pct !== null ? e(number_format((float)$pct, 0) . '% · ' . participantLevelName((float)$pct)) : 'Pending marking';
                          } elseif ($postRow) {
                              echo 'Hidden until published';
                          } else {
                              echo '—';
                          }
                      } else {
                          echo '—';
                      }
                      ?>
                    </td>
                    <td><a href="<?= APP_URL ?>/modules/courses/view.php?id=<?= (int)$en['course_id'] ?>" class="btn btn-sm btn-outline-primary"><i class="fa fa-arrow-right"></i></a></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <div class="col-lg-4">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white fw-600 text-navy border-0 pt-3"><i class="fa fa-bell me-2"></i>Notifications</div>
      <div class="card-body pt-0">
        <?php if ($notifs): ?>
          <div class="list-group list-group-flush">
            <?php foreach ($notifs as $n): ?>
              <div class="list-group-item px-0 py-2">
                <div class="small fw-600"><?= e($n['title']) ?></div>
                <div class="small text-gray"><?= e(mb_strimwidth($n['message'],0,80,'…')) ?></div>
                <div class="small text-muted"><?= timeAgo($n['created_at']) ?></div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <p class="text-gray mb-0 py-3">No notifications yet.</p>
        <?php endif; ?>
      </div>
    </div>

    <div class="card card-shadow border-0 mt-4">
      <div class="card-body">
        <h6 class="fw-600 text-navy"><i class="fa fa-bolt me-2"></i>Quick Actions</h6>
        <div class="d-grid gap-2 mt-3">
          <a href="<?= APP_URL ?>/dashboard/ymdep-ai.php" class="btn btn-sm" style="background:var(--navy);color:#fff;"><i class="fa fa-robot me-1"></i>Ask YEI AI</a>
          <a href="<?= APP_URL ?>/pages/resources.php" class="btn btn-outline-secondary btn-sm">Browse Resources</a>
          <?php if (in_array($u['role_slug'], ['participant','volunteer'], true)): ?>
            <a href="<?= APP_URL ?>/dashboard/donations.php" class="btn btn-outline-secondary btn-sm"><i class="fa fa-hand-holding-heart me-1"></i>My Donations</a>
          <?php endif; ?>
          <?php if (isAdmin()): ?>
            <a href="<?= APP_URL ?>/modules/opportunities/index.php" class="btn btn-outline-secondary btn-sm"><i class="fa fa-star me-1"></i>Manage Opportunities</a>
          <?php endif; ?>
          <a href="<?= APP_URL ?>/pages/impact.php" class="btn btn-outline-secondary btn-sm">View Impact</a>
          <a href="<?= APP_URL ?>/dashboard/profile.php" class="btn btn-outline-secondary btn-sm">Edit Profile</a>
        </div>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../includes/dash_footer.php'; ?>