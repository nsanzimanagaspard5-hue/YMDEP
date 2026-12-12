<?php
/**
 * auth/register.php - User registration with email verification
 * Refined: role-specific fields shown dynamically.
 * - Participant/Youth: UR Registration Number required; no department.
 * - Facilitator: UR Registration Number + Department required.
 * - Mentor: Phone + Academic Level + Experience + Department required.
 * - Partner: redirected to auth/partner-request.php (separate flow).
 */
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mailer.php';
startSecureSession();

if (isLoggedIn()) redirect(APP_URL . '/dashboard/');

// If someone lands here with role=partner, send them to the partner request form
$presetRole = sanitize($_GET['role'] ?? 'participant');
if ($presetRole === 'partner') {
    redirect(APP_URL . '/auth/partner-request.php');
}

$errors = [];
// Resolve role IDs dynamically from DB
$roleOptions = [];
try {
    $roleRows = db()->query("SELECT id, slug, name FROM roles WHERE slug IN ('participant','facilitator','mentor','volunteer') ORDER BY id")->fetchAll();
    $slugMap  = ['participant' => 'Youth / Participant', 'facilitator' => 'Facilitator', 'mentor' => 'Mentor', 'volunteer' => 'Volunteer'];
    foreach ($roleRows as $rr) {
        if (isset($slugMap[$rr['slug']])) $roleOptions[$rr['slug']] = [$slugMap[$rr['slug']], (int)$rr['id']];
    }
    if (empty($roleOptions)) throw new RuntimeException('empty');
} catch (Throwable $e) {
    // Hard-coded fallback — IDs match the default ymdep.sql seed
    $roleOptions = [
        'participant' => ['Youth / Participant', 5],
        'facilitator' => ['Facilitator', 4],
        'volunteer'   => ['Volunteer', 6],
    ];
}

if (!isset($roleOptions[$presetRole])) $presetRole = 'participant';

$old = [
    'first_name'          => '',
    'last_name'           => '',
    'email'               => '',
    'phone'               => '',
    'province'            => '',
    'role'                => $presetRole,
    'facilitator_field'   => '',
        'ur_registration_number' => '',
    'academic_level'      => '',
    'experience'          => '',
    'year_of_study'       => '',
    'combination'         => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $old['first_name']             = sanitize($_POST['first_name'] ?? '');
    $old['last_name']              = sanitize($_POST['last_name'] ?? '');
    $old['email']                  = strtolower(trim($_POST['email'] ?? ''));
    $old['phone']                  = sanitize($_POST['phone'] ?? '');
    $old['province']               = sanitize($_POST['province'] ?? '');
    $old['role']                   = sanitize($_POST['role'] ?? 'participant');
    $old['facilitator_field']      = sanitize($_POST['facilitator_field'] ?? '');
        $old['ur_registration_number'] = sanitize($_POST['ur_registration_number'] ?? '');
    $old['academic_level']         = sanitize($_POST['academic_level'] ?? '');
    $old['experience']             = sanitize($_POST['experience'] ?? '');
    $old['year_of_study']          = sanitize($_POST['year_of_study'] ?? '');
    $old['combination']            = sanitize($_POST['combination'] ?? '');
    $password                      = $_POST['password'] ?? '';
    $confirm                       = $_POST['confirm_password'] ?? '';

    // Partner must use the partner request form
    if ($old['role'] === 'partner') {
        redirect(APP_URL . '/auth/partner-request.php');
    }

    if (!isset($roleOptions[$old['role']])) $old['role'] = 'participant';

    // ── Common validation ──
    if (mb_strlen($old['first_name']) < 2 || mb_strlen($old['last_name']) < 2) {
        $errors[] = 'Please enter your full name.';
    }
    if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    } elseif (mb_strlen($old['email']) > 191) {
        $errors[] = 'Email address is too long.';
    }
        // ── Password policy (8–16 chars, mixed character classes) ──
    if (function_exists('passwordPolicyErrors')) {
        foreach (passwordPolicyErrors($password) as $pe) $errors[] = $pe;
    } else {
        if (mb_strlen($password) < 8) $errors[] = 'Password must be at least 8 characters.';
    }
    if ($password !== $confirm) {
        $errors[] = 'Passwords do not match.';
    }

    // ── UR Registration Number: required for participant and facilitator ──
    if (in_array($old['role'], ['participant', 'facilitator'], true)) {
        if (mb_strlen(trim($old['ur_registration_number'])) < 2) {
            $errors[] = 'Please enter your UR Registration Number.';
        }
    }

    // ── Year of Study + Combination: required for participant and facilitator ──
    if (in_array($old['role'], ['participant', 'facilitator'], true)) {
        if (mb_strlen(trim($old['year_of_study'])) < 2) {
            $errors[] = 'Please select your Year of Study.';
        }
        if (mb_strlen(trim($old['combination'])) < 2) {
            $errors[] = 'Please enter your Combination / Field of study.';
        }
    }

    // ── Facilitator: must select department ──
    if ($old['role'] === 'facilitator') {
        if (empty($old['facilitator_field']) || !ctype_digit($old['facilitator_field'])) {
            $errors[] = 'Please select the field/department you want to facilitate.';
        } else {
            try {
                $stmt = db()->prepare('SELECT id FROM departments WHERE id = ? AND pillar != "general"');
                $stmt->execute([(int)$old['facilitator_field']]);
                if (!$stmt->fetch()) {
                    $errors[] = 'Please select a valid facilitation field.';
                }
            } catch (Throwable $e) {
                $errors[] = 'Unable to validate facilitation field. Please try again.';
            }
        }
    }

    // ── Mentor: phone, academic level, experience, department ──
    if ($old['role'] === 'mentor') {
        if (mb_strlen(trim($old['phone'])) < 7) {
            $errors[] = 'Please enter your phone number.';
        }
        if (mb_strlen(trim($old['academic_level'])) < 2) {
            $errors[] = 'Please enter your academic level.';
        }
        if (mb_strlen(trim($old['experience'])) < 10) {
            $errors[] = 'Please describe your experience (at least 10 characters).';
        }
        if (empty($old['facilitator_field']) || !ctype_digit($old['facilitator_field'])) {
            $errors[] = 'Please select the department/field you want to mentor.';
        } else {
            try {
                $stmt = db()->prepare('SELECT id FROM departments WHERE id = ? AND pillar != "general"');
                $stmt->execute([(int)$old['facilitator_field']]);
                if (!$stmt->fetch()) {
                    $errors[] = 'Please select a valid department/field.';
                }
            } catch (Throwable $e) {
                $errors[] = 'Unable to validate department. Please try again.';
            }
        }
    }

    // ── Duplicate email check ──
    if (!$errors) {
        $stmt = db()->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$old['email']]);
        if ($stmt->fetch()) {
            $errors[] = 'An account with this email already exists. Try logging in instead.';
        }
    }

    if (!$errors) {
        // PHASE 1: no verification token is generated any more — new accounts
        // are created already verified (email_verified = 1, see the INSERT).

        $approvalStatus     = 'approved';
        $facilitatorFieldId = null;

        if (in_array($old['role'], ['facilitator', 'mentor'], true)) {
            $approvalStatus = 'pending';
        }
        if (in_array($old['role'], ['facilitator', 'mentor'], true) && !empty($old['facilitator_field'])) {
            $facilitatorFieldId = (int)$old['facilitator_field'];
        }

        try {
            // Detect which optional columns exist (graceful for older DBs)
            $cols        = db()->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
            $hasApproval = in_array('approval_status', $cols);
            $hasFacField = in_array('facilitator_field_id', $cols);
            $hasApprReq  = in_array('approval_requested_at', $cols);
            $hasUrReg    = in_array('ur_registration_number', $cols);
            $hasAcademic = in_array('academic_level', $cols);
            $hasExp      = in_array('experience', $cols);

            // NOTE: $sql builds the COLUMN list, $values the matching VALUES
            // list, and $params the bound values. $col() appends a column name
            // and $add() appends the matching value, so the two lists can never
            // drift out of alignment — which matters because
            // email_verify_expires is a MySQL expression rather than a plain
            // placeholder.
            $sql    = 'INSERT INTO users (role_id, department_id, first_name, last_name, email, phone, province, password_hash, email_verified, otp_verified_at';
            $params = [];
            $values = [];
            $first  = true;
            $add    = function (string $valueSql, $bound = null) use (&$params, &$values, &$first): void {
                $first    = false;
                $values[] = $valueSql;
                // A value whose SQL carries no "?" (e.g. NOW()) binds nothing.
                // Binding one anyway would shift every later parameter and make
                // PDO reject the statement.
                if (str_contains($valueSql, '?')) {
                    $params[] = $bound;
                }
            };
            $col = function (string $name) use (&$sql): void { $sql .= ',' . $name; };

            $add('?', $roleOptions[$old['role']][1]);
            $add('?', $facilitatorFieldId);
            $add('?', $old['first_name']);
            $add('?', $old['last_name']);
            $add('?', $old['email']);
            $add('?', $old['phone'] ?: null);
            $add('?', $old['province'] ?: null);
            $add('?', hashPassword($password));
            // PHASE 1 — automatic verification status at registration:
            // no OTP, no confirmation link, no verification email.
            $add('1');   // email_verified    = 1
            $add('NOW()'); // otp_verified_at = NOW() (satisfied immediately)

            if ($hasApproval) { $col('approval_status');       $add('?', $approvalStatus); }
            if ($hasFacField) { $col('facilitator_field_id');  $add('?', $facilitatorFieldId); }
            if ($hasApprReq)  { $col('approval_requested_at'); $add('NOW()'); }
            if ($hasUrReg && in_array($old['role'], ['participant', 'facilitator'], true)) {
                $col('ur_registration_number');
                $add('?', $old['ur_registration_number'] ?: null);
                if (in_array('year_of_study', $cols, true)) {
                    $col('year_of_study');
                    $add('?', $old['year_of_study'] ?: null);
                }
                if (in_array('combination', $cols, true)) {
                    $col('combination');
                    $add('?', $old['combination'] ?: null);
                }
            }
            if ($hasAcademic && $old['role'] === 'mentor') {
                $col('academic_level');
                $add('?', $old['academic_level'] ?: null);
            }
            if ($hasExp && $old['role'] === 'mentor') {
                $col('experience');
                $add('?', $old['experience'] ?: null);
            }

            $sql .= ') VALUES (' . implode(',', $values) . ')';

            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            $userId = (int)db()->lastInsertId();

            logActivity('register', 'New account registered: ' . $old['email'] . ' (Role: ' . $old['role'] . ')', $userId);

            // ════════════════════════════════════════════════════════════
            // PHASE 1 — NO VERIFICATION EMAIL IS SENT ANY MORE.
            // The INSERT above stored email_verified = 1 and
            // otp_verified_at = NOW(), so registration no longer depends on
            // SMTP delivery: a mail-server failure can never lose a
            // registration or block a participant from logging in, and it can
            // never grant staff approval — facilitators / mentors / partners
            // are still created 'pending' and still need an administrator's
            // approval (unchanged, enforced server-side at login).
            //
            // The new user goes straight to the REQUIRED CONSENT step, which
            // remains enforced before any dashboard access.
            // ════════════════════════════════════════════════════════════
            logActivity('register', 'Email verification satisfied automatically at registration for ' . $old['email'] . ' (Role: ' . $old['role'] . ')', $userId);
            $_SESSION['pending_consent_uid'] = $userId;
            redirect(APP_URL . '/auth/consent.php?uid=' . $userId);
        } catch (PDOException $e) {
            error_log('Registration error: ' . $e->getMessage());
            $errors[] = 'Registration failed. Please try again.';
        }
    }
}

// Load departments for facilitator/mentor field selection
$departments = [];
try {
    $stmt = db()->query('SELECT id, name FROM departments WHERE pillar != "general" ORDER BY name');
    $departments = $stmt->fetchAll();
} catch (Throwable $e) {}

$pageTitle       = 'Create Account';
$pageDescription = 'Register for free to join YEI programs and community — Think well, Learn well, Earn well.';
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<section class="auth-page">
  <div class="auth-wrap wide">
    <div class="auth-logo">
      <?php $_authLogo = function_exists('getYeiLogoUrl') ? getYeiLogoUrl() : APP_URL . '/uploads/logo/yei-logo.jpg'; ?>
      <img src="<?= e($_authLogo) ?>" alt="YEI Logo" style="height:68px;width:auto;max-width:120px;object-fit:contain;border-radius:12px;margin-bottom:.75rem;background:#fff;padding:4px;box-shadow:0 4px 12px rgba(0,0,0,.08);">
      <h2>Create Your Account</h2>
      <p class="text-gray">Join YEI and start your journey today.</p>
    </div>
    <div class="form-card">
      <?php foreach ($errors as $err): ?>
        <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($err) ?></div>
      <?php endforeach; ?>

      <!-- Partner shortcut banner -->
      <div class="alert alert-info small mb-3">
        <i class="fa fa-handshake me-1"></i>
        Are you an <strong>organization</strong> looking to partner with YEI?
        <a href="<?= APP_URL ?>/auth/partner-request.php" class="fw-600">Submit a Partnership Request →</a>
      </div>

      <form method="post" action="<?= $_SERVER['PHP_SELF'] ?>" novalidate>
        <?= csrfField() ?>
        <div class="row g-3">

          <!-- Role selection (always visible) -->
          <div class="col-12">
            <label class="form-label" for="role">I want to join as *</label>
            <select class="form-select" id="role" name="role">
              <?php foreach ($roleOptions as $key => [$label]): ?>
                <option value="<?= $key ?>" <?= $old['role'] === $key ? 'selected' : '' ?>><?= $label ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <!-- Common fields -->
          <div class="col-md-6">
            <label class="form-label" for="first_name">First Name *</label>
            <input class="form-control" type="text" id="first_name" name="first_name" value="<?= e($old['first_name']) ?>" required maxlength="80">
          </div>
          <div class="col-md-6">
            <label class="form-label" for="last_name">Last Name *</label>
            <input class="form-control" type="text" id="last_name" name="last_name" value="<?= e($old['last_name']) ?>" required maxlength="80">
          </div>
          <div class="col-md-6">
            <label class="form-label" for="email">Email *</label>
            <input class="form-control" type="email" id="email" name="email" value="<?= e($old['email']) ?>" required maxlength="191" autocomplete="email">
          </div>

          <!-- Phone: always shown but required only for mentor -->
          <div class="col-md-6">
            <label class="form-label" for="phone">
              Phone (WhatsApp) <span id="phoneRequired" style="display:none;" class="text-danger">*</span>
            </label>
            <input class="form-control" type="tel" id="phone" name="phone" value="<?= e($old['phone']) ?>" maxlength="20" placeholder="+2507...">
          </div>

          <div class="col-md-6">
            <label class="form-label" for="province">Province</label>
            <select class="form-select" id="province" name="province">
              <option value="">Select province</option>
              <?php foreach (['Kigali City','Northern','Southern','Eastern','Western'] as $p): ?>
                <option <?= $old['province'] === $p ? 'selected' : '' ?>><?= $p ?></option>
              <?php endforeach; ?>
            </select>
          </div>

                <!-- UR Registration Number: participant + facilitator only -->
          <div class="col-md-6 field-ur" style="display:none;">
            <label class="form-label" for="ur_registration_number">UR Registration Number *</label>
            <input class="form-control" type="text" id="ur_registration_number" name="ur_registration_number"
                   value="<?= e($old['ur_registration_number']) ?>" maxlength="50" placeholder="e.g. 220012345">
            <small class="text-gray">Your University of Rwanda registration number</small>
          </div>

          <!-- Year of Study + Combination: participant + facilitator only -->
          <div class="col-md-6 field-ur" style="display:none;">
            <label class="form-label" for="year_of_study">Year of Study *</label>
            <select class="form-select" id="year_of_study" name="year_of_study">
              <option value="">Select year</option>
              <?php foreach (['1st Year','2nd Year','3rd Year','4th Year','5th Year','Graduate','Other'] as $y): ?>
                <option value="<?= $y ?>" <?= ($old['year_of_study'] ?? '') === $y ? 'selected' : '' ?>><?= $y ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-6 field-ur" style="display:none;">
            <label class="form-label" for="combination">Combination / Field *</label>
            <input class="form-control" type="text" id="combination" name="combination"
                   value="<?= e($old['combination'] ?? '') ?>" maxlength="100" placeholder="e.g. PCM, PCB, HEC, etc.">
            <small class="text-gray">Your academic combination or field of study</small>
          </div>

          <!-- Department/Field: facilitator + mentor only -->
          <div class="col-md-6 field-dept" style="display:none;">
            <label class="form-label" for="facilitator_field">
              <span class="dept-label">Department / Field *</span>
            </label>
            <select class="form-select" id="facilitator_field" name="facilitator_field">
              <option value="">Select department/field</option>
              <?php foreach ($departments as $dept): ?>
                <option value="<?= $dept['id'] ?>" <?= $old['facilitator_field'] == $dept['id'] ? 'selected' : '' ?>><?= e($dept['name']) ?></option>
              <?php endforeach; ?>
            </select>
            <small class="text-gray dept-hint"></small>
          </div>

          <!-- Academic Level: mentor only -->
          <div class="col-md-6 field-mentor" style="display:none;">
            <label class="form-label" for="academic_level">Academic Level *</label>
            <select class="form-select" id="academic_level" name="academic_level">
              <option value="">Select level</option>
              <?php foreach (['High School','Diploma','Bachelor\'s Degree','Master\'s Degree','PhD','Other'] as $lvl): ?>
                <option value="<?= $lvl ?>" <?= $old['academic_level'] === $lvl ? 'selected' : '' ?>><?= $lvl ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <!-- Experience: mentor only -->
          <div class="col-12 field-mentor" style="display:none;">
            <label class="form-label" for="experience">Experience *</label>
            <textarea class="form-control" id="experience" name="experience" rows="3"
                      maxlength="1000" placeholder="Describe your relevant experience, qualifications and what you can offer as a mentor..."><?= e($old['experience']) ?></textarea>
          </div>

          <!-- Password -->
          <div class="col-12">
            <label class="form-label" for="password">Password *</label>
            <div class="input-group">
              <input class="form-control" type="password" id="password" name="password" required minlength="8" autocomplete="new-password">
              <button class="btn btn-outline-secondary" type="button" data-toggle-password="password"
                      title="Show password" aria-label="Show password" aria-pressed="false"><i class="fa-regular fa-eye"></i></button>
              <button class="btn btn-outline-secondary" type="button" id="copyPasswordBtn" aria-label="Copy password" title="Copy password"><i class="fa-regular fa-copy"></i></button>
            </div>
            <div class="password-meter"><div></div></div>
            <div id="passwordHint" class="small text-gray mt-1" aria-live="polite"></div>
            <div class="form-text">8–16 characters with upper case, lower case, a number and a special character.</div>
            <button type="button" id="genPasswordBtn" class="btn btn-sm btn-outline-secondary mt-2"><i class="fa fa-shuffle me-1"></i>Generate Strong Password</button>
          </div>
          <div class="col-12">
            <label class="form-label" for="confirm_password">Confirm Password *</label>
            <div class="input-group">
              <input class="form-control" type="password" id="confirm_password" name="confirm_password" required minlength="8" autocomplete="new-password">
              <button class="btn btn-outline-secondary" type="button" data-toggle-password="confirm_password"
                      title="Show password" aria-label="Show password" aria-pressed="false"><i class="fa-regular fa-eye"></i></button>
            </div>
          </div>

          <div class="col-12">
            <button class="btn btn-navy btn-lg w-100" type="submit"><i class="fa fa-user-plus me-2"></i>Create Account</button>
          </div>
          <div class="col-12 text-center">
            <span class="text-gray">Already have an account? <a href="<?= APP_URL ?>/auth/login.php">Log in</a></span>
            &bull; <a href="<?= APP_URL ?>/auth/partner-request.php" class="small">Partnership Request</a>
          </div>
        </div>
      </form>
    </div>
  </div>
</section>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var roleSelect   = document.getElementById('role');
    var phoneReq     = document.getElementById('phoneRequired');
    var phoneInput   = document.getElementById('phone');
    var deptHint     = document.querySelector('.dept-hint');
    var deptLabel    = document.querySelector('.dept-label');
    var deptField    = document.getElementById('facilitator_field');
    var urField      = document.getElementById('ur_registration_number');

    function applyRole() {
        var role = roleSelect.value;

        // UR Registration Number: participant + facilitator
        var showUr = (role === 'participant' || role === 'facilitator');
        document.querySelectorAll('.field-ur').forEach(function (el) {
            el.style.display = showUr ? '' : 'none';
        });
        if (urField) urField.required = showUr;

        // Department: facilitator + mentor
        var showDept = (role === 'facilitator' || role === 'mentor');
        document.querySelectorAll('.field-dept').forEach(function (el) {
            el.style.display = showDept ? '' : 'none';
        });
        if (deptField) deptField.required = showDept;
        if (deptLabel) deptLabel.textContent = role === 'mentor' ? 'Department / Field to Mentor *' : 'Department / Field to Facilitate *';
        if (deptHint)  deptHint.textContent  = role === 'mentor' ? 'Select the department/field you want to mentor' : 'Select the department/field you want to facilitate';

        // Mentor-only fields
        var showMentor = (role === 'mentor');
        document.querySelectorAll('.field-mentor').forEach(function (el) {
            el.style.display = showMentor ? '' : 'none';
        });
        document.getElementById('academic_level').required = showMentor;
        document.getElementById('experience').required     = showMentor;

        // Phone required for mentor
        if (phoneReq) phoneReq.style.display = showMentor ? '' : 'none';
        if (phoneInput) phoneInput.required = showMentor;
    }

    roleSelect.addEventListener('change', applyRole);
    applyRole();
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
