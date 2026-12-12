<?php
/**
 * dashboard/admin/partners.php - Partner Registration and Management
 */
require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();
$u = currentUser();
$dashTitle = 'Partner Management';

if (!isAdmin()) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$errors = [];
$success = false;

// Which partner list is shown (from the filter tabs)
$view = sanitize($_GET['view'] ?? 'pending');
if (!in_array($view, ['all', 'pending', 'approved', 'rejected'], true)) $view = 'pending';

// Handle direct partner registration by admin (form_action = register only,
// so the approve/deny/toggle actions never re-run the registration logic).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') === 'register') {
    verifyCsrf();
    
    $name = sanitize($_POST['name'] ?? '');
    $website = sanitize($_POST['website'] ?? '');
    $partnershipType = sanitize($_POST['partnership_type'] ?? '');
    
    if (mb_strlen($name) < 2) {
        $errors[] = 'Organization name is required.';
    }
    
    if ($website) {
        $parts = parse_url($website);
        $schemeOk = is_array($parts) && isset($parts['scheme'], $parts['host']) && in_array(strtolower($parts['scheme']), ['http', 'https'], true);
        if (!filter_var($website, FILTER_VALIDATE_URL) || !$schemeOk) {
            $errors[] = 'Please enter a valid website URL beginning with http:// or https://';
        }
    }
    
    // Handle logo upload
    $logoPath = null;
    if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
        $logoPath = uploadFile($_FILES['logo'], 'partners');
        if (!$logoPath) {
            $errors[] = 'Failed to upload logo. Please check file format and size.';
        }
    }
    
    if (!$errors) {
        try {
            $stmt = db()->prepare('INSERT INTO partners (name, logo, website, partnership_type, is_active) VALUES (?,?,?,?,1)');
            $stmt->execute([$name, $logoPath, $website ?: null, $partnershipType ?: null]);
            logActivity('partner_added', 'Partner registered: ' . $name);
            $success = true;
            flash('success', 'Partner "' . e($name) . '" has been registered successfully.');
            redirect(APP_URL . '/dashboard/admin/partners.php');
        } catch (PDOException $e) {
            error_log('Partner registration error: ' . $e->getMessage());
            $errors[] = 'Failed to register partner. Please try again.';
        }
    }
}

// Handle public partnership-request review: APPROVE or REJECT
// Approve -> appears publicly (is_active = 1, request_status = approved)
// Reject  -> stays hidden (is_active = 0, request_status = rejected)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['request_action'] ?? '') !== ''
    && ($_POST['request_action'] === 'approve' || $_POST['request_action'] === 'reject')) {
    verifyCsrf();
    $partnerId = (int)($_POST['partner_id'] ?? 0);
    $newStatus = $_POST['request_action'] === 'approve' ? 'approved' : 'rejected';
    $isActive  = $_POST['request_action'] === 'approve' ? 1 : 0;

    if ($partnerId > 0) {
        try {
            db()->prepare(
                'UPDATE partners SET request_status = ?, is_active = ?, approved_at = NOW(), approved_by = ? WHERE id = ?'
            )->execute([$newStatus, $isActive, (int)$u['id'], $partnerId]);
            logActivity('partnership_' . $newStatus, 'Partnership request ' . $newStatus . ' (partner #' . $partnerId . ')', $partnerId);
            flash('success', 'Partnership request ' . $newStatus . '.');
            redirect(APP_URL . '/dashboard/admin/partners.php?view=pending');
        } catch (PDOException $e) {
            error_log('Partnership review error: ' . $e->getMessage());
            flash('error', 'Failed to update partnership request.');
        }
    }
}

// Get existing partners (admin-registered + all requests)
$partners = [];
try {
    $stmt = db()->query('SELECT * FROM partners ORDER BY sort_order ASC, created_at DESC');
    $partners = $stmt->fetchAll();
} catch (Throwable $e) {}

// Partnership requests (submitted through the public form). Filtered per tab.
$requests = [];
try {
    $sql = "SELECT p.*, u.first_name AS admin_first, u.last_name AS admin_last
            FROM partners p
            LEFT JOIN users u ON u.id = p.approved_by";
    $params = [];
    if ($view === 'pending') { $sql .= ' WHERE p.request_status = ?'; $params[] = 'pending'; }
    elseif ($view === 'approved') { $sql .= ' WHERE p.request_status = ?'; $params[] = 'approved'; }
    elseif ($view === 'rejected') { $sql .= ' WHERE p.request_status = ?'; $params[] = 'rejected'; }
    // 'all' -> show everything (admin-created partners default to approved)
    $sql .= ' ORDER BY p.submitted_at DESC, p.id DESC LIMIT 200';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $requests = $stmt->fetchAll();
} catch (Throwable $e) { $requests = []; }

// Handle partner status toggle (POST + CSRF protected)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle']) && isset($_POST['id'])) {
    verifyCsrf();
    $partnerId = (int)$_POST['id'];
    $newStatus = $_POST['toggle'] === 'activate' ? 1 : 0;
    
    try {
        db()->prepare('UPDATE partners SET is_active = ? WHERE id = ?')->execute([$newStatus, $partnerId]);
        logActivity('partner_status', 'Partner status changed to ' . ($newStatus ? 'active' : 'inactive'), $partnerId);
        flash('success', 'Partner status updated.');
        redirect(APP_URL . '/dashboard/admin/partners.php');
    } catch (PDOException $e) {
        flash('error', 'Failed to update partner status.');
    }
}
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h6 class="fw-700 text-navy mb-1"><i class="fa fa-handshake me-2"></i>Partner Management</h6>
    <p class="text-gray mb-0 small">Register and manage YEI partner organizations.</p>
  </div>
</div>

<?= flashHtml() ?>

<!-- ── Public Partnership Requests (review + approve/deny) ── -->
<div class="card card-shadow border-0 mb-4">
  <div class="card-header bg-white border-0 pt-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
    <h6 class="fw-600 text-navy mb-0"><i class="fa fa-envelope-open-text me-2"></i>Partnership Requests</h6>
    <div class="btn-group btn-group-sm" role="group" aria-label="Filter partnership requests">
      <a href="?view=pending" class="btn <?= $view === 'pending' ? 'btn-navy' : 'btn-outline-secondary' ?>">Pending</a>
      <a href="?view=approved" class="btn <?= $view === 'approved' ? 'btn-navy' : 'btn-outline-secondary' ?>">Approved</a>
      <a href="?view=rejected" class="btn <?= $view === 'rejected' ? 'btn-navy' : 'btn-outline-secondary' ?>">Rejected</a>
      <a href="?view=all" class="btn <?= $view === 'all' ? 'btn-navy' : 'btn-outline-secondary' ?>">All</a>
    </div>
  </div>
  <div class="card-body pt-0">
    <p class="text-gray small mb-3">Organizations that apply through the public partnership form stay <strong>pending</strong> and are <strong>not</strong> shown on the website until you approve them.</p>
    <?php if ($requests): ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead class="table-light">
            <tr>
              <th>Logo</th>
              <th>Organization</th>
              <th>Details</th>
              <th>Website</th>
              <th>Submitted</th>
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($requests as $req): ?>
              <tr>
                <td>
                  <?php if (!empty($req['logo'])): ?>
                    <img src="<?= APP_URL ?>/uploads/partners/<?= e($req['logo']) ?>" alt="<?= e($req['name']) ?>" width="60" height="40" style="object-fit:contain;border-radius:4px;">
                  <?php else: ?>
                    <div class="bg-light d-flex align-items-center justify-content-center" style="width:60px;height:40px;border-radius:4px;"><i class="fa fa-building text-gray"></i></div>
                  <?php endif; ?>
                </td>
                <td>
                  <div class="fw-600"><?= e($req['name']) ?></div>
                  <?php if (!empty($req['address'])): ?><div class="small text-gray"><i class="fa fa-location-dot me-1"></i><?= e($req['address']) ?></div><?php endif; ?>
                </td>
                <td style="max-width:260px;">
                  <?php if (!empty($req['description'])): ?><div class="small text-gray"><?= e(mb_strimwidth($req['description'], 0, 120, '…')) ?></div><?php endif; ?>
                  <?php if (!empty($req['request_message'])): ?><div class="small text-muted mt-1"><i class="fa fa-comment me-1"></i><?= e(mb_strimwidth($req['request_message'], 0, 90, '…')) ?></div><?php endif; ?>
                </td>
                <td>
                  <?php $reqSite = safeExternalUrl($req['website'] ?? ''); ?>
                  <?php if ($reqSite): ?>
                    <a href="<?= e($reqSite) ?>" target="_blank" rel="noopener" class="small"><i class="fa fa-external-link me-1"></i><?= e(parse_url($reqSite, PHP_URL_HOST)) ?></a>
                  <?php else: ?>
                    <span class="text-gray small">N/A</span>
                  <?php endif; ?>
                </td>
                <td class="small text-gray">
                  <?= $req['submitted_at'] ? formatDateTime($req['submitted_at']) : (isset($req['created_at']) ? formatDateTime($req['created_at']) : '—') ?>
                </td>
                <td>
                  <span class="badge bg-<?= ($req['request_status'] ?? '') === 'approved' ? 'success' : (($req['request_status'] ?? '') === 'rejected' ? 'danger' : 'warning') ?>">
                    <?= ucfirst($req['request_status'] ?? 'pending') ?>
                  </span>
                  <?php if (($req['request_status'] ?? '') !== 'pending' && !empty($req['approved_at'])): ?>
                    <div class="small text-muted"><?= formatDateTime($req['approved_at']) ?><?= !empty($req['admin_first']) ? ' · ' . e($req['admin_first'] . ' ' . $req['admin_last']) : '' ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if (($req['request_status'] ?? '') === 'pending'): ?>
                    <div class="btn-group">
                      <form method="post" class="d-inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="request_action" value="approve">
                        <input type="hidden" name="partner_id" value="<?= (int)$req['id'] ?>">
                        <button class="btn btn-sm btn-success" onclick="return confirm('Approve this partnership request? The organization will appear publicly in the Partners section.')"><i class="fa fa-check"></i></button>
                      </form>
                      <form method="post" class="d-inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="request_action" value="reject">
                        <input type="hidden" name="partner_id" value="<?= (int)$req['id'] ?>">
                        <button class="btn btn-sm btn-danger" onclick="return confirm('Reject this partnership request?')"><i class="fa fa-times"></i></button>
                      </form>
                    </div>
                  <?php else: ?>
                    <span class="text-gray small">Processed</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <p class="text-gray mb-0 py-3 text-center">No <?= $view === 'all' ? '' : $view ?> partnership requests found.</p>
    <?php endif; ?>
  </div>
</div>

<div class="row g-4">
  <div class="col-lg-4">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-plus me-2"></i>Register New Partner</h6>
      </div>
      <div class="card-body">
        <?php foreach ($errors as $err): ?>
          <div class="alert alert-danger py-2 small"><i class="fa fa-circle-exclamation me-1"></i><?= e($err) ?></div>
        <?php endforeach; ?>
        
        <form method="post" action="<?= $_SERVER['PHP_SELF'] ?>" enctype="multipart/form-data" novalidate>
          <?= csrfField() ?>
          
          <div class="mb-3">
            <label class="form-label" for="name">Organization Name *</label>
            <input class="form-control" type="text" id="name" name="name" required maxlength="150">
          </div>
          
          <div class="mb-3">
            <label class="form-label" for="website">Website URL</label>
            <input class="form-control" type="url" id="website" name="website" placeholder="https://example.com" maxlength="255">
            <small class="text-gray">Partner website will open in new tab when logo is clicked</small>
          </div>
          
          <div class="mb-3">
            <label class="form-label" for="partnership_type">Partnership Type</label>
            <input class="form-control" type="text" id="partnership_type" name="partnership_type" placeholder="e.g., Sponsor, Educational Partner" maxlength="100">
          </div>
          
          <div class="mb-3">
            <label class="form-label" for="logo">Organization Logo</label>
            <input class="form-control" type="file" id="logo" name="logo" accept="image/*">
            <small class="text-gray">Recommended: PNG, JPG, WEBP (max 50MB)</small>
          </div>
          
          <button class="btn btn-navy w-100" type="submit" name="form_action" value="register"><i class="fa fa-plus me-2"></i>Register Partner</button>
        </form>
      </div>
    </div>
  </div>
  
  <div class="col-lg-8">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-600 text-navy mb-0"><i class="fa fa-list me-2"></i>Registered Partners</h6>
      </div>
      <div class="card-body pt-0">
        <?php if ($partners): ?>
          <div class="table-responsive">
            <table class="table table-hover align-middle">
              <thead class="table-light">
                <tr>
                  <th>Logo</th>
                  <th>Organization</th>
                  <th>Website</th>
                  <th>Type</th>
                  <th>Status</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($partners as $partner): ?>
                  <tr>
                    <td>
                      <?php if ($partner['logo']): ?>
                        <img src="<?= APP_URL ?>/uploads/partners/<?= e($partner['logo']) ?>" alt="<?= e($partner['name']) ?>" width="60" height="40" style="object-fit:contain;border-radius:4px;">
                      <?php else: ?>
                        <div class="bg-light d-flex align-items-center justify-content-center" style="width:60px;height:40px;border-radius:4px;">
                          <i class="fa fa-building text-gray"></i>
                        </div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <div class="fw-600"><?= e($partner['name']) ?></div>
                    </td>
                    <td>
                      <?php $safeSite = safeExternalUrl($partner['website'] ?? ''); ?>
                      <?php if ($safeSite): ?>
                        <a href="<?= e($safeSite) ?>" target="_blank" rel="noopener" class="small">
                          <i class="fa fa-external-link me-1"></i><?= e(parse_url($safeSite, PHP_URL_HOST)) ?>
                        </a>
                      <?php else: ?>
                        <span class="text-gray small">N/A</span>
                      <?php endif; ?>
                    </td>
                    <td><?= e($partner['partnership_type'] ?? 'N/A') ?></td>
                    <td>
                      <span class="badge bg-<?= $partner['is_active'] ? 'success' : 'secondary' ?>">
                        <?= $partner['is_active'] ? 'Active' : 'Inactive' ?>
                      </span>
                    </td>
                    <td>
                      <div class="btn-group">
                        <?php if ($partner['is_active']): ?>
                          <form method="post" class="d-inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="id" value="<?= (int)$partner['id'] ?>">
                            <input type="hidden" name="toggle" value="deactivate">
                            <button class="btn btn-sm btn-outline-warning" type="submit" onclick="return confirm('Deactivate this partner?')">
                              <i class="fa fa-pause"></i>
                            </button>
                          </form>
                        <?php else: ?>
                          <form method="post" class="d-inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="id" value="<?= (int)$partner['id'] ?>">
                            <input type="hidden" name="toggle" value="activate">
                            <button class="btn btn-sm btn-outline-success" type="submit" onclick="return confirm('Activate this partner?')">
                              <i class="fa fa-play"></i>
                            </button>
                          </form>
                        <?php endif; ?>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php else: ?>
          <p class="text-gray mb-0 py-4 text-center">No partners registered yet.</p>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>