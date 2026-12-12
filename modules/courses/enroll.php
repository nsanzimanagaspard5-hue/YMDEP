<?php
/**
 * modules/courses/enroll.php - Course Enrollment with Security Checks
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();

$u = currentUser();
$courseId = (int)($_GET['id'] ?? 0);

if (!$courseId) {
    flash('error', 'Invalid course.');
    redirect(APP_URL . '/pages/programs/digital-literacy.php');
}

// Get course details
$stmt = db()->prepare('SELECT c.*, d.name AS department_name FROM courses c JOIN departments d ON c.department_id = d.id WHERE c.id = ? AND c.is_published = 1');
$stmt->execute([$courseId]);
$course = $stmt->fetch();

if (!$course) {
    flash('error', 'Course not found or not available for enrollment.');
    redirect(APP_URL . '/pages/programs/digital-literacy.php');
}

// Security checks - server-side verification.
// PHASE 1: email verification / OTP are no longer required anywhere
// (verification status is satisfied automatically at registration and
// login). The required CONSENTS and the account activation status remain
// mandatory and are enforced right here before any enrollment write.
if (!$u['terms_accepted_at'] || !$u['media_consent']) {
    flash('error', 'Please complete your account activation (accept Terms & Media Consent) before enrolling.');
    redirect(APP_URL . '/auth/consent.php?uid=' . (int)$u['id']);
}

if ($u['approval_status'] !== 'approved') {
    flash('error', 'Your account is pending approval. You cannot enroll in courses yet.');
    redirect(APP_URL . '/dashboard/');
}

// ROLE RESTRICTION — SERVER-SIDE, not a hidden button.
// Administrators, facilitators, mentors (and partners) must NEVER be able to
// create a participant enrollment. This check runs before any database write,
// so a hand-crafted POST to this URL is rejected exactly like a normal visit.
// Participants and volunteers continue to enrol normally.
if (!ymdepCanEnrollInCourses($u)) {
    $blockedRoles = ['Administrator', 'Director', 'Department Manager', 'Facilitator', 'Mentor', 'Partner'];
    $flashType = in_array($u['role_slug'], YMDEP_NON_ENROLLING_ROLES, true) ? 'error' : 'info';
    flash($flashType, 'Course enrollment is for participants only. '
        . ucfirst((string)$u['role_slug']) . ' accounts cannot enroll in participant courses.');
    logActivity('course_enroll_denied', 'Blocked course enrollment attempt (role: ' . $u['role_slug'] . ')', (int)$u['id']);
    redirect(APP_URL . '/modules/courses/view.php?id=' . $courseId);
}

// Check if already enrolled
$stmt = db()->prepare('SELECT id FROM course_enrollments WHERE course_id = ? AND user_id = ?');
$stmt->execute([$courseId, (int)$u['id']]);
if ($stmt->fetch()) {
    flash('info', 'You are already enrolled in this course.');
    redirect(APP_URL . '/modules/courses/view.php?id=' . $courseId);
}

// Check enrollment limit
if ($course['enrollment_limit']) {
    $stmt = db()->prepare('SELECT COUNT(*) FROM course_enrollments WHERE course_id = ? AND status = "active"');
    $stmt->execute([$courseId]);
    $currentEnrollments = (int)$stmt->fetchColumn();
    
    if ($currentEnrollments >= $course['enrollment_limit']) {
        flash('error', 'This course has reached its enrollment limit.');
        redirect(APP_URL . '/modules/courses/view.php?id=' . $courseId);
    }
}

// Handle enrollment
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    
    try {
        db()->prepare('INSERT INTO course_enrollments (course_id, user_id, status) VALUES (?,?,?)')
            ->execute([$courseId, (int)$u['id'], 'active']);

        // AUTOMATIC ATTENDANCE — the enrollment itself is an attendance event.
        // Recorded in Africa/Kigali with source COURSE_ENROLLMENT and keyed
        // 'COURSE_ENROLLMENT:<course>:<user>' under a UNIQUE index, so a double
        // click or a retried POST can never create a second attendance row.
        $attendanceRecorded = recordCourseEnrollmentAttendance($courseId, (int)$u['id']);

        logActivity('course_enrolled', 'Enrolled in course: ' . $course['title'], $courseId);
        flash('success', 'Successfully enrolled in "' . e($course['title']) . '"! You can now start the course.');
        redirect(APP_URL . '/modules/courses/view.php?id=' . $courseId);
    } catch (PDOException $e) {
        error_log('Course enrollment error: ' . $e->getMessage());
        flash('error', 'Failed to enroll. Please try again.');
    }
}

$pageTitle = 'Enroll in Course';
?>
<?php include __DIR__ . '/../../includes/header.php'; ?>

<div class="container py-5">
  <div class="row justify-content-center">
    <div class="col-md-8">
      <div class="card card-shadow border-0">
        <div class="card-body p-4">
          <div class="text-center mb-4">
            <div style="font-size:3rem;color:#2E75B6;"><i class="fa fa-graduation-cap"></i></div>
            <h2 class="fw-700 text-navy mt-3">Enroll in Course</h2>
          </div>
          
          <div class="bg-light p-3 rounded-3 mb-4">
            <div class="d-flex align-items-center gap-3">
              <?php if (courseThumbnailUrl($course['thumbnail']) !== ''): ?>
                <img src="<?= e(courseThumbnailUrl($course['thumbnail'])) ?>" alt="<?= e($course['title']) ?>" width="80" height="60" style="object-fit:cover;border-radius:6px;">
              <?php else: ?>
                <div class="bg-white d-flex align-items-center justify-content-center" style="width:80px;height:60px;border-radius:6px;">
                  <i class="fa fa-book text-navy" style="font-size:1.5rem;"></i>
                </div>
              <?php endif; ?>
              <div>
                <h5 class="fw-700 mb-1"><?= e($course['title']) ?></h5>
                <div class="small text-gray">
                  <span class="badge <?= pillarBadgeClass($course['pillar']) ?>"><?= pillarLabel($course['pillar']) ?></span>
                  <span class="ms-2"><?= e($course['department_name']) ?></span>
                </div>
              </div>
            </div>
          </div>
          
          <div class="mb-4">
            <h6 class="fw-600">Course Description</h6>
            <p class="text-gray"><?= e($course['description']) ?></p>
          </div>
          
          <?php if ($course['enrollment_limit']): ?>
            <div class="alert alert-info small">
              <i class="fa fa-info-circle me-1"></i>
              This course has a limited enrollment capacity of <?= $course['enrollment_limit'] ?> participants.
            </div>
          <?php endif; ?>
          
          <form method="post" action="<?= $_SERVER['PHP_SELF'] ?>?id=<?= $courseId ?>" novalidate>
            <?= csrfField() ?>
            <div class="d-flex gap-2">
              <button class="btn btn-navy btn-lg flex-grow-1" type="submit">
                <i class="fa fa-check-circle me-2"></i>Enroll Now
              </button>
              <a href="<?= APP_URL ?>/modules/courses/view.php?id=<?= $courseId ?>" class="btn btn-outline-secondary btn-lg">
                Cancel
              </a>
            </div>
          </form>
          
          <div class="text-center mt-3">
            <small class="text-gray">
              By enrolling, you agree to complete the course requirements including pre-test, learning materials, and post-test.
            </small>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>