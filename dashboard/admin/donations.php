<?php
/**
 * dashboard/admin/donations.php — Admin donation management
 * 
 * Allows admins to view, filter, and manage all donations in the system.
 * Only accessible to users with admin roles (super_admin, director, dept_manager).
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Donation Management';

if (!isAdmin()) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

// Get filter parameters
$statusFilter = $_GET['status'] ?? '';
$providerFilter = $_GET['provider'] ?? '';
$dateFrom = $_GET['date_from'] ?? '';
$dateTo = $_GET['date_to'] ?? '';
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;
$offset = ($page - 1) * $perPage;

// Build query conditions
$where = ['1=1'];
$params = [];

if ($statusFilter !== '' && in_array($statusFilter, ['PENDING','PROCESSING','SUCCESSFUL','FAILED','CANCELLED','EXPIRED'], true)) {
    $where[] = 'status = ?';
    $params[] = $statusFilter;
}

if ($providerFilter !== '') {
    $where[] = 'provider = ?';
    $params[] = $providerFilter;
}

if ($dateFrom !== '') {
    $where[] = 'created_at >= ?';
    $params[] = $dateFrom . ' 00:00:00';
}

if ($dateTo !== '') {
    $where[] = 'created_at <= ?';
    $params[] = $dateTo . ' 23:59:59';
}

$whereClause = implode(' AND ', $where);

// Get donation statistics
$stats = [];
try {
    $stats['total'] = (int)db()->query('SELECT COUNT(*) FROM donations')->fetchColumn();
    $stats['successful'] = (int)db()->query('SELECT COUNT(*) FROM donations WHERE status = "SUCCESSFUL"')->fetchColumn();
    $stats['pending'] = (int)db()->query('SELECT COUNT(*) FROM donations WHERE status = "PENDING"')->fetchColumn();
    $stats['failed'] = (int)db()->query('SELECT COUNT(*) FROM donations WHERE status IN ("FAILED","CANCELLED","EXPIRED")')->fetchColumn();
    
    // Calculate totals
    $stats['total_amount'] = (float)db()->query('SELECT SUM(amount) FROM donations WHERE status = "SUCCESSFUL"')->fetchColumn() ?: 0;
    $stats['total_fees'] = (float)db()->query('SELECT SUM(fee) FROM donations WHERE status = "SUCCESSFUL" AND fee IS NOT NULL')->fetchColumn() ?: 0;
    $stats['net_amount'] = (float)db()->query('SELECT SUM(net_amount) FROM donations WHERE status = "SUCCESSFUL" AND net_amount IS NOT NULL')->fetchColumn() ?: 0;
    $stats['donors'] = (int)db()->query('SELECT COUNT(DISTINCT donor_phone) FROM donations')->fetchColumn();
} catch (Throwable $e) {
    $stats = [
        'total' => 0, 'successful' => 0, 'pending' => 0, 'failed' => 0,
        'total_amount' => 0, 'total_fees' => 0, 'net_amount' => 0, 'donors' => 0,
    ];
}

// Get filtered donations count
$totalFiltered = 0;
try {
    $countStmt = db()->prepare('SELECT COUNT(*) FROM donations WHERE ' . $whereClause);
    $countStmt->execute($params);
    $totalFiltered = (int)$countStmt->fetchColumn();
} catch (Throwable $e) {
    $totalFiltered = 0;
}

// Get donations with pagination
$donations = [];
try {
    $sql = 'SELECT id, donation_reference, user_id, donor_name, donor_phone, amount, currency, provider, 
            paypack_reference, status, fee, net_amount, country, province_city, district, message, 
            created_at, completed_at 
            FROM donations WHERE ' . $whereClause . ' 
            ORDER BY created_at DESC LIMIT ' . $perPage . ' OFFSET ' . $offset;
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $donations = $stmt->fetchAll();
} catch (Throwable $e) {
    $donations = [];
}

$totalPages = max(1, ceil($totalFiltered / $perPage));
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-hand-holding-heart me-2"></i>Donation Management</h6>
    <p class="text-gray mb-0 small">View and manage all donations received through the YEI donation system.</p>
  </div>
</div>

<!-- Statistics Cards -->
<div class="row g-3 mb-4">
  <div class="col-6 col-lg-3">
    <div class="stat-card d-flex align-items-center gap-2">
      <div class="stat-icon pillar-digital-bg"><i class="fa fa-coins"></i></div>
      <div>
        <div class="stat-value"><?= number_format($stats['total_amount']) ?> RWF</div>
        <div class="stat-label">Total Received</div>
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
      <div class="stat-icon bg-light"><i class="fa fa-users"></i></div>
      <div>
        <div class="stat-value"><?= number_format($stats['donors']) ?></div>
        <div class="stat-label">Donors</div>
      </div>
    </div>
  </div>
</div>

<!-- Filters -->
<div class="card card-shadow border-0 mb-4">
  <div class="card-header bg-white border-0 pt-3">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-filter me-2"></i>Filter Donations</h6>
  </div>
  <div class="card-body pt-0">
    <form method="GET" class="row g-3">
      <div class="col-md-3">
        <label class="form-label small">Status</label>
        <select name="status" class="form-select form-select-sm">
          <option value="">All Statuses</option>
          <option value="PENDING" <?= $statusFilter === 'PENDING' ? 'selected' : '' ?>>PENDING</option>
          <option value="PROCESSING" <?= $statusFilter === 'PROCESSING' ? 'selected' : '' ?>>PROCESSING</option>
          <option value="SUCCESSFUL" <?= $statusFilter === 'SUCCESSFUL' ? 'selected' : '' ?>>SUCCESSFUL</option>
          <option value="FAILED" <?= $statusFilter === 'FAILED' ? 'selected' : '' ?>>FAILED</option>
          <option value="CANCELLED" <?= $statusFilter === 'CANCELLED' ? 'selected' : '' ?>>CANCELLED</option>
          <option value="EXPIRED" <?= $statusFilter === 'EXPIRED' ? 'selected' : '' ?>>EXPIRED</option>
        </select>
      </div>
      <div class="col-md-3">
        <label class="form-label small">Provider</label>
        <select name="provider" class="form-select form-select-sm">
          <option value="">All Providers</option>
          <option value="PAYPACK_MTN" <?= $providerFilter === 'PAYPACK_MTN' ? 'selected' : '' ?>>Paypack MTN</option>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label small">From Date</label>
        <input type="date" name="date_from" class="form-control form-control-sm" value="<?= e($dateFrom) ?>">
      </div>
      <div class="col-md-2">
        <label class="form-label small">To Date</label>
        <input type="date" name="date_to" class="form-control form-control-sm" value="<?= e($dateTo) ?>">
      </div>
      <div class="col-md-2 d-flex align-items-end">
        <button type="submit" class="btn btn-navy btn-sm w-100"><i class="fa fa-search me-1"></i>Filter</button>
      </div>
    </form>
  </div>
</div>

<!-- Donations Table -->
<div class="card card-shadow border-0">
  <div class="card-header bg-white border-0 pt-3 d-flex justify-content-between align-items-center">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-list me-2"></i>Donations (<?= number_format($totalFiltered) ?>)</h6>
    <?php if ($totalFiltered > 0): ?>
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
              <th>Donor</th>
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
                <div class="fw-600 small"><?= e($d['donor_name']) ?></div>
                <div class="text-muted small"><?= e(function_exists('pp_mask_phone') ? pp_mask_phone($d['donor_phone']) : substr($d['donor_phone'], 0, 3) . '****' . substr($d['donor_phone'], -3)) ?></div>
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
                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $page - 1])) ?>">Previous</a>
              </li>
            <?php endif; ?>
            
            <?php for ($i = max(1, $page - 2); $i <= min($totalPages, $page + 2); $i++): ?>
              <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $i])) ?>"><?= $i ?></a>
              </li>
            <?php endfor; ?>
            
            <?php if ($page < $totalPages): ?>
              <li class="page-item">
                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $page + 1])) ?>">Next</a>
              </li>
            <?php endif; ?>
          </ul>
        </nav>
      <?php endif; ?>
    <?php else: ?>
      <div class="text-center py-5">
        <i class="fa fa-inbox fa-2x text-gray mb-3"></i>
        <p class="text-gray mb-0">No donations found matching your filters.</p>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>
