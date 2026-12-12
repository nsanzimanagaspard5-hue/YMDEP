<?php
/**
 * dashboard/donations.php — User donation history
 * 
 * Shows the logged-in user's donation history with status tracking.
 * Only accessible to authenticated users; they can only see their own donations.
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'My Donations';
$uid = (int)$u['id'];

// Get pagination parameters
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 15;
$offset = ($page - 1) * $perPage;

// Get user's donation statistics
$stats = [];
try {
    $stats['total'] = (int)db()->prepare('SELECT COUNT(*) FROM donations WHERE user_id = ?')->execute([$uid]) ? db()->query('SELECT FOUND_ROWS()')->fetchColumn() : 0;
    $stats['successful'] = (int)db()->prepare('SELECT COUNT(*) FROM donations WHERE user_id = ? AND status = "SUCCESSFUL"')->execute([$uid]) ? db()->query('SELECT FOUND_ROWS()')->fetchColumn() : 0;
    $stats['pending'] = (int)db()->prepare('SELECT COUNT(*) FROM donations WHERE user_id = ? AND status = "PENDING"')->execute([$uid]) ? db()->query('SELECT FOUND_ROWS()')->fetchColumn() : 0;
    $stats['total_amount'] = (float)db()->prepare('SELECT SUM(amount) FROM donations WHERE user_id = ? AND status = "SUCCESSFUL"')->execute([$uid]) ? db()->query('SELECT FOUND_ROWS()')->fetchColumn() : 0;
} catch (Throwable $e) {
    $stats = ['total' => 0, 'successful' => 0, 'pending' => 0, 'total_amount' => 0];
}

// Get user's donations with pagination
$donations = [];
$totalDonations = 0;
try {
    $countStmt = db()->prepare('SELECT COUNT(*) FROM donations WHERE user_id = ?');
    $countStmt->execute([$uid]);
    $totalDonations = (int)$countStmt->fetchColumn();
    
    $stmt = db()->prepare('SELECT id, donation_reference, donor_name, donor_phone, amount, currency, provider, 
            paypack_reference, status, fee, net_amount, country, province_city, district, message, 
            created_at, completed_at 
            FROM donations WHERE user_id = ? 
            ORDER BY created_at DESC LIMIT ' . $perPage . ' OFFSET ' . $offset);
    $stmt->execute([$uid]);
    $donations = $stmt->fetchAll();
} catch (Throwable $e) {
    $donations = [];
}

$totalPages = max(1, ceil($totalDonations / $perPage));
?>
<?php include __DIR__ . '/../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-hand-holding-heart me-2"></i>My Donations</h6>
    <p class="text-gray mb-0 small">View your donation history and track payment status.</p>
  </div>
  <button type="button" class="btn btn-gold btn-sm" data-bs-toggle="modal" data-bs-target="#donationModal">
    <i class="fa fa-plus me-1"></i>Make New Donation
  </button>
</div>

<!-- Statistics Cards -->
<div class="row g-3 mb-4">
  <div class="col-6 col-lg-3">
    <div class="stat-card d-flex align-items-center gap-2">
      <div class="stat-icon pillar-digital-bg"><i class="fa fa-coins"></i></div>
      <div>
        <div class="stat-value"><?= number_format($stats['total_amount']) ?> RWF</div>
        <div class="stat-label">Total Donated</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card d-flex align-items-center gap-2">
      <div class="stat-icon pillar-mental-bg"><i class="fa fa-check-circle"></i></div>
      <div>
        <div class="stat-value"><?= number_format($stats['successful']) ?></div>
        <div class="stat-label">Successful</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card d-flex align-items-center gap-2">
      <div class="stat-icon pillar-financial-bg"><i class="fa fa-clock"></i></div>
      <div>
        <div class="stat-value"><?= number_format($stats['pending']) ?></div>
        <div class="stat-label">Pending</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="stat-card d-flex align-items-center gap-2">
      <div class="stat-icon bg-light"><i class="fa fa-list"></i></div>
      <div>
        <div class="stat-value"><?= number_format($totalDonations) ?></div>
        <div class="stat-label">Total Donations</div>
      </div>
    </div>
  </div>
</div>

<!-- Donations Table -->
<div class="card card-shadow border-0">
  <div class="card-header bg-white border-0 pt-3 d-flex justify-content-between align-items-center">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-list me-2"></i>Donation History (<?= number_format($totalDonations) ?>)</h6>
    <?php if ($totalDonations > 0): ?>
      <div class="small text-gray">Page <?= $page ?> of <?= $totalPages ?></div>
    <?php endif; ?>
  </div>
  <div class="card-body pt-0">
    <?php if ($donations): ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead>
            <tr>
              <th>Reference</th>
              <th>Amount</th>
              <th>Provider</th>
              <th>Status</th>
              <th>Date</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($donations as $d): 
              $statusClass = match($d['status']) {
                'SUCCESSFUL' => 'bg-success',
                'PENDING', 'PROCESSING' => 'bg-warning text-dark',
                'FAILED' => 'bg-danger',
                'CANCELLED', 'EXPIRED' => 'bg-secondary',
                default => 'bg-secondary'
              };
            ?>
            <tr>
              <td>
                <div class="fw-600 small"><?= e($d['donation_reference']) ?></div>
                <?php if ($d['paypack_reference']): ?>
                  <div class="text-muted small"><?= e(substr($d['paypack_reference'], 0, 12)) ?>...</div>
                <?php endif; ?>
              </td>
              <td>
                <div class="fw-700 small"><?= number_format((float)$d['amount']) ?> <?= e($d['currency']) ?></div>
                <?php if ($d['fee'] !== null): ?>
                  <div class="text-muted small">Fee: <?= number_format((float)$d['fee'], 2) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <div class="small"><?= e($d['provider']) ?></div>
              </td>
              <td>
                <span class="badge <?= $statusClass ?>"><?= e($d['status']) ?></span>
              </td>
              <td>
                <div class="small"><?= formatDateTime($d['created_at']) ?></div>
                <?php if ($d['completed_at']): ?>
                  <div class="text-muted small">Completed: <?= formatDate($d['completed_at']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <a href="<?= APP_URL ?>/donations/receipt.php?ref=<?= e($d['donation_reference']) ?>" 
                   class="btn btn-sm btn-outline-secondary" target="_blank">
                  <i class="fa fa-receipt"></i> Receipt
                </a>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <!-- Pagination -->
      <?php if ($totalPages > 1): ?>
        <nav class="mt-3">
          <ul class="pagination pagination-sm justify-content-center mb-0">
            <?php if ($page > 1): ?>
              <li class="page-item">
                <a class="page-link" href="?page=<?= $page - 1 ?>">Previous</a>
              </li>
            <?php endif; ?>
            
            <?php for ($i = max(1, $page - 2); $i <= min($totalPages, $page + 2); $i++): ?>
              <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                <a class="page-link" href="?page=<?= $i ?>"><?= $i ?></a>
              </li>
            <?php endfor; ?>
            
            <?php if ($page < $totalPages): ?>
              <li class="page-item">
                <a class="page-link" href="?page=<?= $page + 1 ?>">Next</a>
              </li>
            <?php endif; ?>
          </ul>
        </nav>
      <?php endif; ?>
    <?php else: ?>
      <div class="text-center py-5">
        <i class="fa fa-heart fa-2x text-gray mb-3"></i>
        <p class="text-gray mb-3">You haven't made any donations yet.</p>
        <button type="button" class="btn btn-gold btn-sm" data-bs-toggle="modal" data-bs-target="#donationModal">
          <i class="fa fa-plus me-1"></i>Make Your First Donation
        </button>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php 
// Include donation modal for the "Make New Donation" button
require_once __DIR__ . '/../includes/donation-modal.php'; 
?>

<?php include __DIR__ . '/../includes/dash_footer.php'; ?>
