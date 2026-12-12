<?php
/**
 * modules/messages/index.php - Minimal in-site messaging.
 * Enables mentors (and admins/approved facilitators/participants they
 * communicate with) to send and receive messages. Recipients are
 * strictly filtered server-side per role; only fully verified,
 * consented and approved accounts can participate.
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();

$u = currentUser();
$dashTitle = 'Messages';

// Account access check
if (!isAdmin()) {
    if (($u['approval_status'] ?? 'approved') !== 'approved') {
        flash('error', 'Your account is pending approval. Messaging is available after approval.');
        redirect(APP_URL . '/dashboard/');
    }
    if (empty($u['is_active'])) {
        flash('error', 'Your account is deactivated.');
        redirect(APP_URL . '/dashboard/');
    }
}

/* ── Role-based recipient policy (server-side) ────────────────── */
function messagingAllowedRecipients(array $sender): array {
    $sql = 'SELECT u.id, u.first_name, u.last_name, u.email, r.slug AS role_slug, r.name AS role_name
            FROM users u JOIN roles r ON u.role_id = r.id
            WHERE u.id <> ? AND u.is_active = 1
              AND (u.approval_status = "approved" OR r.slug IN ("super_admin","director","dept_manager"))';
    $params = [(int)$sender['id']];
    $role = $sender['role_slug'] ?? '';

    if (in_array($role, ['super_admin', 'director', 'dept_manager'], true)) {
        // Admins may message any active account
    } elseif ($role === 'mentor') {
        $sql .= ' AND (r.slug IN ("super_admin","director","dept_manager","facilitator","participant","volunteer","mentor"))';
    } elseif ($role === 'facilitator') {
        $sql .= ' AND (r.slug IN ("super_admin","director","dept_manager","mentor","participant","volunteer","facilitator"))';
    } elseif ($role === 'partner') {
        $sql .= ' AND (r.slug IN ("super_admin","director","dept_manager","facilitator"))';
    } elseif (in_array($role, ['participant', 'volunteer'], true)) {
        $sql .= ' AND (r.slug IN ("super_admin","director","dept_manager","mentor","facilitator"))';
    } else {
        $sql .= ' AND (r.slug IN ("super_admin","director","dept_manager","facilitator","mentor"))';
    }
    $sql .= ' ORDER BY r.id, u.first_name, u.last_name';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * True when $recipientId is a legitimate recipient for $sender (server-side).
 */
function isMessagingRecipientOk(array $sender, int $recipientId): bool {
    foreach (messagingAllowedRecipients($sender) as $r) {
        if ((int)$r['id'] === $recipientId) return true;
    }
    return false;
}

$view = sanitize($_GET['view'] ?? 'inbox');
if (!in_array($view, ['inbox', 'sent', 'compose', 'read'], true)) $view = 'inbox';

$errors = [];

/* Compose / send */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $subject = sanitize($_POST['subject'] ?? '');
    $body    = sanitize($_POST['body'] ?? '');
    $recipientId = (int)($_POST['recipient_id'] ?? 0);

    if (mb_strlen($subject) < 2) {
        $errors[] = 'Please enter a subject.';
    }
    if (mb_strlen($body) < 2) {
        $errors[] = 'Please enter a message.';
    }
    if ($recipientId <= 0 || $recipientId === (int)$u['id']) {
        $errors[] = 'Please choose a valid recipient.';
    } elseif (!isMessagingRecipientOk($u, $recipientId)) {
        $errors[] = 'That recipient is not available for your role.';
    }

    if (!$errors) {
        try {
            db()->prepare('INSERT INTO messages (sender_id, recipient_id, subject, body) VALUES (?,?,?,?)')
                ->execute([(int)$u['id'], $recipientId, $subject, $body]);
            createNotification($recipientId, 'message', 'New message from ' . $u['first_name'] . ' ' . $u['last_name'], mb_strimwidth($body, 0, 120, '…'), '/modules/messages/index.php?view=inbox');
            logActivity('message_sent', 'Message sent to user #' . $recipientId);
            redirect(APP_URL . '/modules/messages/index.php?view=sent&sent=1');
        } catch (PDOException $e) {
            error_log('Message send error: ' . $e->getMessage());
            $errors[] = 'Failed to send your message. Please try again.';
        }
    }
}

/* Mark message as read when the recipient opens it */
if ($view === 'read') {
    $messageId = (int)($_GET['id'] ?? 0);
    if ($messageId) {
        db()->prepare('UPDATE messages SET is_read = 1 WHERE id = ? AND recipient_id = ?')
            ->execute([$messageId, (int)$u['id']]);
    }
}

/* Data for views */
$inbox = [];
$sent = [];
$readMsg = null;

if ($view === 'inbox') {
    $stmt = db()->prepare(
        'SELECT m.*, u.first_name, u.last_name, r.slug AS sender_role
         FROM messages m
         JOIN users u ON u.id = m.sender_id
         JOIN roles r ON r.id = u.role_id
         WHERE m.recipient_id = ?
         ORDER BY m.created_at DESC LIMIT 100'
    );
    $stmt->execute([(int)$u['id']]);
    $inbox = $stmt->fetchAll();
} elseif ($view === 'sent') {
    $stmt = db()->prepare(
        'SELECT m.*, u.first_name, u.last_name, r.slug AS recipient_role
         FROM messages m
         JOIN users u ON u.id = m.recipient_id
         JOIN roles r ON r.id = u.role_id
         WHERE m.sender_id = ?
         ORDER BY m.created_at DESC LIMIT 100'
    );
    $stmt->execute([(int)$u['id']]);
    $sent = $stmt->fetchAll();
} elseif ($view === 'read') {
    $messageId = (int)($_GET['id'] ?? 0);
    if ($messageId) {
        $stmt = db()->prepare(
            'SELECT m.*,
                    s.first_name AS sender_first, s.last_name AS sender_last, s.email AS sender_email,
                    r.first_name AS recip_first, r.last_name AS recip_last
             FROM messages m
             JOIN users s ON s.id = m.sender_id
             JOIN users r ON r.id = m.recipient_id
             WHERE m.id = ? AND (m.recipient_id = ? OR m.sender_id = ?)'
        );
        $stmt->execute([$messageId, (int)$u['id'], (int)$u['id']]);
        $readMsg = $stmt->fetch();
        if (!$readMsg) $view = 'inbox';
    } else {
        $view = 'inbox';
    }
}

$recipients = messagingAllowedRecipients($u);
$sentOk = isset($_GET['sent']);
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-envelope me-2"></i>Messages</h6>
    <p class="text-gray mb-0 small">Communicate with YEI administrators, approved facilitators, mentors and participants.</p>
  </div>
  <div class="d-flex gap-2">
    <a href="?view=inbox" class="btn btn-sm <?= $view === 'inbox' ? 'btn-navy' : 'btn-outline-secondary' ?>"><i class="fa fa-inbox me-1"></i>Inbox</a>
    <a href="?view=sent" class="btn btn-sm <?= $view === 'sent' ? 'btn-navy' : 'btn-outline-secondary' ?>"><i class="fa fa-paper-plane me-1"></i>Sent</a>
    <a href="?view=compose" class="btn btn-sm btn-gold"><i class="fa fa-plus me-1"></i>Compose</a>
  </div>
</div>

<?= flashHtml() ?>
<?php if ($sentOk): ?>
  <div class="alert alert-success small"><i class="fa fa-check-circle me-1"></i>Your message has been sent.</div>
<?php endif; ?>
<?php foreach ($errors as $err): ?>
  <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($err) ?></div>
<?php endforeach; ?>

<?php if ($view === 'read' && $readMsg): ?>
  <div class="card card-shadow border-0">
    <div class="card-body">
      <div class="d-flex justify-content-between align-items-start mb-2">
        <h5 class="fw-700 mb-1"><?= e($readMsg['subject']) ?></h5>
        <span class="small text-gray"><?= formatDateTime($readMsg['created_at']) ?></span>
      </div>
      <div class="small text-gray mb-3">
        <i class="fa fa-arrow-right me-1"></i>From: <strong><?= e($readMsg['sender_first'] . ' ' . $readMsg['sender_last']) ?></strong> (<?= e($readMsg['sender_email']) ?>)
        <?php if ((int)$readMsg['recipient_id'] === (int)$u['id']): ?>
          &middot; To: <strong>You</strong>
        <?php else: ?>
          &middot; To: <strong><?= e($readMsg['recip_first'] . ' ' . $readMsg['recip_last']) ?></strong>
        <?php endif; ?>
      </div>
      <div class="bg-light rounded-3 p-3" style="white-space:pre-wrap;"><?= e($readMsg['body']) ?></div>
      <a href="<?= APP_URL ?>/modules/messages/index.php?view=compose" class="btn btn-navy mt-3"><i class="fa fa-reply me-1"></i>Reply</a>
      <a href="?view=<?= (int)$readMsg['recipient_id'] === (int)$u['id'] ? 'inbox' : 'sent' ?>" class="btn btn-outline-secondary mt-3">Back</a>
    </div>
  </div>

<?php elseif ($view === 'compose'): ?>
  <div class="card card-shadow border-0" style="max-width:760px;">
    <div class="card-header bg-white border-0 pt-3">
      <h6 class="fw-600 text-navy mb-0"><i class="fa fa-pen me-2"></i>New Message</h6>
    </div>
    <div class="card-body">
      <form method="post" action="<?= $_SERVER['PHP_SELF'] ?>?view=compose" novalidate>
        <?= csrfField() ?>
        <div class="mb-3">
          <label class="form-label" for="recipient_id">Recipient *</label>
          <?php if ($recipients): ?>
            <select class="form-select" id="recipient_id" name="recipient_id" required>
              <option value="">Select recipient</option>
              <?php foreach ($recipients as $r): ?>
                <option value="<?= (int)$r['id'] ?>" <?= ((int)($_GET['to'] ?? 0) === (int)$r['id']) ? 'selected' : '' ?>>
                  <?= e($r['first_name'] . ' ' . $r['last_name']) ?> — <?= e(ucwords(str_replace('_', ' ', $r['role_slug']))) ?>
                </option>
              <?php endforeach; ?>
            </select>
          <?php else: ?>
            <input class="form-control" value="No recipients available for your role" disabled>
          <?php endif; ?>
        </div>
        <div class="mb-3">
          <label class="form-label" for="subject">Subject *</label>
          <input class="form-control" id="subject" name="subject" required maxlength="200">
        </div>
        <div class="mb-3">
          <label class="form-label" for="body">Message *</label>
          <textarea class="form-control" id="body" name="body" rows="6" required maxlength="5000"></textarea>
        </div>
        <button class="btn btn-navy" type="submit"><i class="fa fa-paper-plane me-1"></i>Send Message</button>
        <a href="?view=inbox" class="btn btn-outline-secondary">Cancel</a>
      </form>
    </div>
  </div>

<?php elseif ($view === 'sent'): ?>
  <div class="card card-shadow border-0">
    <div class="card-header bg-white border-0 pt-3">
      <h6 class="fw-600 text-navy mb-0"><i class="fa fa-paper-plane me-2"></i>Sent Messages</h6>
    </div>
    <div class="card-body pt-0">
      <?php if ($sent): ?>
        <div class="table-responsive">
          <table class="table table-hover align-middle">
            <thead class="table-light">
              <tr><th>To</th><th>Subject</th><th>Sent</th></tr>
            </thead>
            <tbody>
              <?php foreach ($sent as $m): ?>
                <tr>
                  <td>
                    <div class="fw-600"><?= e($m['first_name'] . ' ' . $m['last_name']) ?></div>
                    <div class="small text-gray text-capitalize"><?= e(str_replace('_', ' ', $m['recipient_role'])) ?></div>
                  </td>
                  <td><a href="?view=read&id=<?= (int)$m['id'] ?>"><?= e($m['subject']) ?></a></td>
                  <td class="small text-gray"><?= formatDateTime($m['created_at']) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php else: ?>
        <p class="text-gray mb-0 py-4 text-center">You have not sent any messages yet.</p>
      <?php endif; ?>
    </div>
  </div>

<?php else: ?>
  <div class="card card-shadow border-0">
    <div class="card-header bg-white border-0 pt-3">
      <h6 class="fw-600 text-navy mb-0"><i class="fa fa-inbox me-2"></i>Inbox</h6>
    </div>
    <div class="card-body pt-0">
      <?php if ($inbox): ?>
        <div class="table-responsive">
          <table class="table table-hover align-middle">
            <thead class="table-light">
              <tr><th>From</th><th>Subject</th><th>Received</th><th>Status</th></tr>
            </thead>
            <tbody>
              <?php foreach ($inbox as $m): ?>
                <tr class="<?= $m['is_read'] ? '' : 'fw-600' ?>">
                  <td>
                    <div><?= e($m['first_name'] . ' ' . $m['last_name']) ?></div>
                    <div class="small text-gray text-capitalize"><?= e(str_replace('_', ' ', $m['sender_role'])) ?></div>
                  </td>
                  <td>
                    <a href="?view=read&id=<?= (int)$m['id'] ?>"><?= e($m['subject']) ?></a>
                    <div class="small text-gray"><?= e(mb_strimwidth($m['body'], 0, 70, '…')) ?></div>
                  </td>
                  <td class="small text-gray"><?= formatDateTime($m['created_at']) ?></td>
                  <td>
                    <?php if ($m['is_read']): ?>
                      <span class="badge bg-light text-dark">Read</span>
                    <?php else: ?>
                      <span class="badge bg-info">New</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php else: ?>
        <p class="text-gray mb-0 py-4 text-center">No messages in your inbox.</p>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>