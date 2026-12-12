<?php
/**
 * modules/notifications/index.php - Notification center
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$uid = (int)currentUser()['id'];
$dashTitle = 'Notifications';

// Mark all read
if (($_GET['action'] ?? '') === 'read_all') {
    db()->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')->execute([$uid]);
    redirect(APP_URL . '/modules/notifications/index.php');
}

// Fetch notifications
$page = max(1, (int)($_GET['page'] ?? 1));
$cntStmt = db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ?');
$cntStmt->execute([$uid]);
$total = (int)$cntStmt->fetchColumn();
$stmt = db()->prepare('SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 20 OFFSET ?');
$stmt->bindValue(1, $uid, PDO::PARAM_INT);
$stmt->bindValue(2, ($page-1)*20, PDO::PARAM_INT);
$stmt->execute();
$notifs = $stmt->fetchAll();
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="card card-shadow border-0">
  <div class="card-header bg-white border-0 pt-3 d-flex justify-content-between align-items-center">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-bell me-2"></i>Notifications</h6>
    <a href="?action=read_all" class="btn btn-sm btn-outline-secondary">Mark all as read</a>
  </div>
  <div class="card-body">
    <?php if ($notifs): ?>
      <div class="list-group list-group-flush">
        <?php foreach ($notifs as $n): ?>
          <div class="list-group-item px-0 py-3 <?= $n['is_read'] ? '' : 'bg-light' ?>">
            <div class="d-flex align-items-start gap-2">
              <i class="fa fa-circle-info text-digital mt-1"></i>
              <div class="flex-grow-1">
                <div class="fw-600"><?= e($n['title']) ?></div>
                <div class="small text-gray"><?= e($n['message']) ?></div>
                <div class="small text-muted"><?= timeAgo($n['created_at']) ?></div>
              </div>
              <?php if ($n['link']): ?>
                <a href="<?= APP_URL . e($n['link']) ?>" class="btn btn-sm btn-digital">View</a>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <p class="text-gray mb-0 py-4 text-center">You have no notifications.</p>
    <?php endif; ?>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>