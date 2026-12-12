<?php
/**
 * dashboard/admin/board.php - YEI Board of Directors & Leadership Management
 *
 * Full administrative control:
 * - Create, edit, delete board members
 * - Reorder hierarchy & configure parent-child tree relationships
 * - Upload/replace portrait photos with validation
 * - Manage individual member responsibilities
 * - Manage the 11 shared committee responsibilities
 * - Independent visibility toggles (Show on Homepage, Show on About page)
 * - Vacant position handling
 * - Live interactive organizational tree preview
 */

require_once __DIR__ . '/../../includes/helpers.php';
startSecureSession();
requireLogin();

if (!isAdmin()) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$u = currentUser();
$dashTitle = 'YEI Board of Directors';
ensureYeiBoardSchema();

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$error = '';
$success = '';

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    try {
        if ($action === 'save_member') {
            $memberId = (int)($_POST['id'] ?? 0);
            $name = trim($_POST['name'] ?? '');
            $position = trim($_POST['position'] ?? '');
            $isVacant = !empty($_POST['is_vacant']) ? 1 : 0;

            if (!$isVacant && $name === '') {
                throw new InvalidArgumentException('Full name is required unless position is marked as vacant.');
            }
            if ($position === '') {
                throw new InvalidArgumentException('Official position or title is required.');
            }

            $data = [
                'id'              => $memberId,
                'parent_id'       => !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null,
                'name'            => $name,
                'position'        => $position,
                'biography'       => trim($_POST['biography'] ?? ''),
                'hierarchy_level' => max(1, min(6, (int)($_POST['hierarchy_level'] ?? 1))),
                'display_order'   => (int)($_POST['display_order'] ?? 0),
                'is_vacant'       => $isVacant,
                'show_homepage'   => isset($_POST['show_homepage']) ? 1 : 0,
                'show_about'      => isset($_POST['show_about']) ? 1 : 0,
                'is_published'    => isset($_POST['is_published']) ? 1 : 0,
            ];

            $portraitFile = $_FILES['portrait'] ?? null;
            $savedId = saveYeiBoardMember($data, $portraitFile);

            logActivity('board_member_saved', "Saved board member ID {$savedId}: {$position}", (int)$u['id']);
            flash('success', 'Board member profile saved successfully.');
            redirect(APP_URL . '/dashboard/admin/board.php');

        } elseif ($action === 'delete_member') {
            $memberId = (int)($_POST['id'] ?? 0);
            if ($memberId <= 0) {
                throw new InvalidArgumentException('Invalid member selected for deletion.');
            }

            if (deleteYeiBoardMember($memberId)) {
                logActivity('board_member_deleted', "Deleted board member ID {$memberId}", (int)$u['id']);
                flash('success', 'Board member deleted. Any direct subordinates have been safely reassigned.');
            } else {
                flash('error', 'Could not delete member.');
            }
            redirect(APP_URL . '/dashboard/admin/board.php');

        } elseif ($action === 'add_responsibility') {
            $memberId = (int)($_POST['member_id'] ?? 0);
            $text = trim($_POST['responsibility_text'] ?? '');
            $sort = (int)($_POST['sort_order'] ?? 0);

            if ($memberId <= 0 || $text === '') {
                throw new InvalidArgumentException('Responsibility text is required.');
            }

            saveYeiMemberResponsibility($memberId, $text, $sort);
            flash('success', 'Responsibility added successfully.');
            redirect(APP_URL . '/dashboard/admin/board.php?tab=members&edit_resp=' . $memberId);

        } elseif ($action === 'update_responsibility') {
            $respId = (int)($_POST['resp_id'] ?? 0);
            $memberId = (int)($_POST['member_id'] ?? 0);
            $text = trim($_POST['responsibility_text'] ?? '');
            $sort = (int)($_POST['sort_order'] ?? 0);

            if ($respId <= 0 || $text === '') {
                throw new InvalidArgumentException('Responsibility text cannot be empty.');
            }

            updateYeiMemberResponsibility($respId, $text, $sort);
            flash('success', 'Responsibility updated.');
            redirect(APP_URL . '/dashboard/admin/board.php?tab=members&edit_resp=' . $memberId);

        } elseif ($action === 'delete_responsibility') {
            $respId = (int)($_POST['resp_id'] ?? 0);
            $memberId = (int)($_POST['member_id'] ?? 0);

            if ($respId > 0) {
                deleteYeiMemberResponsibility($respId);
                flash('success', 'Responsibility removed.');
            }
            redirect(APP_URL . '/dashboard/admin/board.php?tab=members&edit_resp=' . $memberId);

        } elseif ($action === 'save_shared_meta') {
            $title = trim($_POST['title'] ?? '');
            $intro = trim($_POST['intro_text'] ?? '');
            $isPublished = isset($_POST['is_published']) ? 1 : 0;

            if ($title === '' || $intro === '') {
                throw new InvalidArgumentException('Title and introduction text are required.');
            }

            saveYeiSharedMeta($title, $intro, $isPublished);
            logActivity('board_shared_meta_updated', 'Updated shared responsibilities introduction', (int)$u['id']);
            flash('success', 'Shared responsibilities introduction updated.');
            redirect(APP_URL . '/dashboard/admin/board.php?tab=shared');

        } elseif ($action === 'save_shared_resp') {
            $sharedId = (int)($_POST['id'] ?? 0);
            $text = trim($_POST['responsibility_text'] ?? '');
            $sort = (int)($_POST['sort_order'] ?? 0);
            $isPublished = isset($_POST['is_published']) ? 1 : 0;

            if ($text === '') {
                throw new InvalidArgumentException('Responsibility text cannot be empty.');
            }

            saveYeiSharedResponsibility($sharedId, $text, $sort, $isPublished);
            flash('success', 'Shared responsibility saved.');
            redirect(APP_URL . '/dashboard/admin/board.php?tab=shared');

        } elseif ($action === 'delete_shared_resp') {
            $sharedId = (int)($_POST['id'] ?? 0);
            if ($sharedId > 0) {
                deleteYeiSharedResponsibility($sharedId);
                flash('success', 'Shared responsibility removed.');
            }
            redirect(APP_URL . '/dashboard/admin/board.php?tab=shared');
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
        redirect(APP_URL . '/dashboard/admin/board.php');
    }
}

// Fetch all members (both published & unpublished for administration)
$allMembers = getYeiBoardMembers(null, null, false);
$sharedMeta = getYeiSharedResponsibilitiesMeta();
$sharedList = getYeiSharedResponsibilities(false);

$activeTab = $_GET['tab'] ?? 'members';
$editRespMemberId = (int)($_GET['edit_resp'] ?? 0);
$editRespMember = $editRespMemberId > 0 ? getYeiBoardMemberById($editRespMemberId) : null;

$levelLabels = [
    1 => 'Executive Directorate',
    2 => 'Presidency & Vice Presidency',
    3 => 'Operations, Administration & Finance',
    4 => 'Programme & Departmental Leadership',
    5 => 'Communication, Protocol & External Relations',
    6 => 'Advisory Board',
];
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
  <div>
    <h4 class="fw-bold text-navy mb-1">
      <i class="fa fa-sitemap me-2 text-primary"></i>YEI Board of Directors &amp; Hierarchy
    </h4>
    <p class="text-muted mb-0 small">
      Manage executive leadership, committee hierarchy, individual duties, and the 11 shared committee principles.
    </p>
  </div>
  <div class="d-flex gap-2">
    <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#modalMemberForm" onclick="openCreateMemberModal()">
      <i class="fa fa-plus me-1"></i> Add Board Member
    </button>
    <a href="<?= APP_URL ?>/#yei-board" target="_blank" class="btn btn-outline-secondary btn-sm">
      <i class="fa fa-external-link me-1"></i> View Live Board
    </a>
  </div>
</div>

<!-- Navigation Tabs -->
<ul class="nav nav-pills mb-4 gap-2 border-bottom pb-3" id="boardTabs" role="tablist">
  <li class="nav-item">
    <a class="nav-link <?= $activeTab === 'members' ? 'active' : '' ?>" href="?tab=members">
      <i class="fa fa-users me-1"></i> Board Members (<?= count($allMembers) ?>)
    </a>
  </li>
  <li class="nav-item">
    <a class="nav-link <?= $activeTab === 'shared' ? 'active' : '' ?>" href="?tab=shared">
      <i class="fa fa-handshake-angle me-1"></i> Shared Principles (<?= count($sharedList) ?>)
    </a>
  </li>
  <li class="nav-item">
    <a class="nav-link <?= $activeTab === 'preview' ? 'active' : '' ?>" href="?tab=preview">
      <i class="fa fa-eye me-1"></i> Tree Diagram Preview
    </a>
  </li>
  <li class="nav-item">
    <a class="nav-link <?= $activeTab === 'discrepancies' ? 'active' : '' ?>" href="?tab=discrepancies">
      <i class="fa fa-circle-question me-1"></i> Governance Notes (2)
    </a>
  </li>
</ul>

<?php if ($activeTab === 'members'): ?>

  <?php if ($editRespMember): ?>
    <!-- Modal/Card: Manage Specific Member Responsibilities -->
    <div class="card card-shadow border-0 mb-4" style="border-radius:14px;border-left:5px solid var(--primary, #2E75B6) !important;">
      <div class="card-body p-4">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 class="fw-bold mb-0 text-navy">
            <i class="fa fa-clipboard-list me-2 text-primary"></i>Responsibilities: <?= e($editRespMember['name']) ?> (<?= e($editRespMember['position']) ?>)
          </h5>
          <a href="?tab=members" class="btn btn-sm btn-outline-secondary">&times; Done Editing</a>
        </div>

        <p class="text-muted small">
          Add or edit specific operational duties assigned to this leadership position. These appear in the member's profile modal.
        </p>

        <!-- Responsibilities List -->
        <div class="list-group mb-4">
          <?php if (!empty($editRespMember['responsibilities'])): ?>
            <?php foreach ($editRespMember['responsibilities'] as $rIndex => $r): ?>
              <div class="list-group-item d-flex justify-content-between align-items-center py-3">
                <div class="d-flex align-items-start gap-3">
                  <span class="badge rounded-circle bg-navy text-white d-flex align-items-center justify-content-center" style="width:24px;height:24px;font-size:.78rem;background:#1F3864;">
                    <?= $rIndex + 1 ?>
                  </span>
                  <div>
                    <span class="text-dark fw-500"><?= e($r['responsibility_text']) ?></span>
                    <span class="text-muted small ms-2">(Order: <?= (int)$r['sort_order'] ?>)</span>
                  </div>
                </div>
                <div class="d-flex gap-2">
                  <button type="button" class="btn btn-outline-secondary btn-sm" onclick='openEditRespModal(<?= json_encode($r) ?>, <?= $editRespMember['id'] ?>)'>
                    <i class="fa fa-pen"></i>
                  </button>
                  <form method="POST" onsubmit="return confirm('Remove this duty?');" class="d-inline">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="delete_responsibility">
                    <input type="hidden" name="resp_id" value="<?= (int)$r['id'] ?>">
                    <input type="hidden" name="member_id" value="<?= (int)$editRespMember['id'] ?>">
                    <button type="submit" class="btn btn-outline-danger btn-sm"><i class="fa fa-trash"></i></button>
                  </form>
                </div>
              </div>
            <?php endforeach; ?>
          <?php else: ?>
            <div class="list-group-item text-muted fst-italic py-3">No specific duties recorded yet.</div>
          <?php endif; ?>
        </div>

        <!-- Add Duty Form -->
        <form method="POST" class="p-3 bg-light rounded-3 border">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="add_responsibility">
          <input type="hidden" name="member_id" value="<?= (int)$editRespMember['id'] ?>">
          <div class="row g-2 align-items-end">
            <div class="col-md-9">
              <label class="form-label small fw-bold">New Duty / Responsibility Description</label>
              <input type="text" name="responsibility_text" class="form-control form-control-sm" required placeholder="e.g. Lead the committee, chair meetings, and manage programme activities...">
            </div>
            <div class="col-md-2">
              <label class="form-label small fw-bold">Sort Order</label>
              <input type="number" name="sort_order" class="form-control form-control-sm" value="<?= count($editRespMember['responsibilities'] ?? []) + 1 ?>">
            </div>
            <div class="col-md-1">
              <button type="submit" class="btn btn-primary btn-sm w-100">Add</button>
            </div>
          </div>
        </form>

      </div>
    </div>
  <?php endif; ?>

  <!-- Members Table -->
  <div class="card card-shadow border-0" style="border-radius:14px;overflow:hidden;">
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead class="bg-light text-uppercase small text-muted" style="font-size:.78rem;letter-spacing:1px;">
          <tr>
            <th class="ps-4">Member / Position</th>
            <th>Hierarchy Level</th>
            <th>Reports To</th>
            <th>Visibility Controls</th>
            <th>Status</th>
            <th class="text-end pe-4">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!empty($allMembers)): ?>
            <?php foreach ($allMembers as $m):
              $isVacant = !empty($m['is_vacant']);
              $portraitUrl = !empty($m['portrait']) ? APP_URL . '/' . ltrim($m['portrait'], '/') : '';
              $dutiesCount = count($m['responsibilities'] ?? []);
            ?>
              <tr>
                <td class="ps-4">
                  <div class="d-flex align-items-center gap-3 py-1">
                    <div style="width:44px;height:44px;border-radius:50%;overflow:hidden;background:#e9ecef;display:flex;align-items:center;justify-content:center;flex-shrink:0;border:2px solid #1F3864;">
                      <?php if ($isVacant): ?>
                        <i class="fa fa-user-slash text-danger" style="font-size:1.1rem;"></i>
                      <?php elseif ($portraitUrl): ?>
                        <img src="<?= e($portraitUrl) ?>" alt="<?= e($m['name']) ?>" style="width:100%;height:100%;object-fit:cover;">
                      <?php else: ?>
                        <i class="fa fa-user-tie text-secondary"></i>
                      <?php endif; ?>
                    </div>
                    <div>
                      <div class="fw-bold text-navy">
                        <?= $isVacant ? '<span class="text-danger"><i class="fa fa-circle-exclamation me-1"></i>Position Vacant</span>' : e($m['name']) ?>
                      </div>
                      <div class="small text-muted"><?= e($m['position']) ?></div>
                    </div>
                  </div>
                </td>
                <td>
                  <span class="badge bg-light text-dark border">
                    Level <?= (int)$m['hierarchy_level'] ?>: <?= $levelLabels[(int)$m['hierarchy_level']] ?? 'Leadership' ?>
                  </span>
                </td>
                <td>
                  <?php if (!empty($m['parent_name'])): ?>
                    <span class="small text-dark fw-500">
                      <i class="fa fa-arrow-turn-up text-secondary me-1"></i><?= e($m['parent_name']) ?>
                    </span>
                  <?php else: ?>
                    <span class="text-muted small fst-italic">Top of Structure</span>
                  <?php endif; ?>
                </td>
                <td>
                  <div class="d-flex flex-column gap-1">
                    <div>
                      <span class="badge <?= $m['show_homepage'] ? 'bg-success' : 'bg-secondary' ?>" style="font-size:.72rem;">
                        <i class="fa <?= $m['show_homepage'] ? 'fa-check' : 'fa-xmark' ?> me-1"></i> Homepage
                      </span>
                      <span class="badge <?= $m['show_about'] ? 'bg-success' : 'bg-secondary' ?>" style="font-size:.72rem;">
                        <i class="fa <?= $m['show_about'] ? 'fa-check' : 'fa-xmark' ?> me-1"></i> About
                      </span>
                    </div>
                  </div>
                </td>
                <td>
                  <span class="badge <?= $m['is_published'] ? 'bg-primary' : 'bg-warning text-dark' ?>">
                    <?= $m['is_published'] ? 'Published' : 'Draft' ?>
                  </span>
                </td>
                <td class="text-end pe-4">
                  <div class="d-flex justify-content-end gap-1">
                    <a href="?tab=members&edit_resp=<?= (int)$m['id'] ?>" class="btn btn-outline-primary btn-sm" title="Manage Specific Duties (<?= $dutiesCount ?>)">
                      <i class="fa fa-list-check me-1"></i> <?= $dutiesCount ?> Duties
                    </a>
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick='openEditMemberModal(<?= json_encode($m) ?>)' title="Edit Profile &amp; Settings">
                      <i class="fa fa-pen"></i>
                    </button>
                    <form method="POST" onsubmit="return confirm('Are you sure you want to delete this board member? Subordinate positions will be safely reassigned.');" class="d-inline">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="delete_member">
                      <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                      <button type="submit" class="btn btn-outline-danger btn-sm" title="Delete Member">
                        <i class="fa fa-trash"></i>
                      </button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php else: ?>
            <tr>
              <td colspan="6" class="text-center py-4 text-muted">No board members recorded.</td>
            </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

<?php elseif ($activeTab === 'shared'): ?>

  <!-- Shared Principles Tab -->
  <div class="row g-4">
    <div class="col-lg-5">
      <div class="card card-shadow border-0" style="border-radius:14px;">
        <div class="card-header bg-white border-0 pt-3">
          <h5 class="fw-bold text-navy mb-0">Shared Principles Overview</h5>
        </div>
        <div class="card-body">
          <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_shared_meta">
            
            <div class="mb-3">
              <label class="form-label fw-bold small">Section Title</label>
              <input type="text" name="title" class="form-control" value="<?= e($sharedMeta['title']) ?>" required>
            </div>

            <div class="mb-3">
              <label class="form-label fw-bold small">Introduction Text</label>
              <textarea name="intro_text" class="form-control" rows="5" required><?= e($sharedMeta['intro_text']) ?></textarea>
              <div class="form-text small">This introductory text appears immediately above the 11 shared committee responsibilities.</div>
            </div>

            <div class="form-check form-switch mb-3">
              <input class="form-check-input" type="checkbox" name="is_published" id="metaPublished" value="1" <?= $sharedMeta['is_published'] ? 'checked' : '' ?>>
              <label class="form-check-label fw-bold small" for="metaPublished">Publish Shared Principles on Website</label>
            </div>

            <button type="submit" class="btn btn-primary btn-sm px-3">
              <i class="fa fa-save me-1"></i> Update Introduction
            </button>
          </form>
        </div>
      </div>
    </div>

    <div class="col-lg-7">
      <div class="card card-shadow border-0" style="border-radius:14px;">
        <div class="card-header bg-white border-0 pt-3 d-flex justify-content-between align-items-center">
          <h5 class="fw-bold text-navy mb-0">11 Shared Responsibilities</h5>
          <button type="button" class="btn btn-primary btn-sm" onclick="openCreateSharedModal()">
            <i class="fa fa-plus me-1"></i> Add Principle
          </button>
        </div>
        <div class="card-body pt-0">
          <p class="text-muted small">These principles apply equally to every member of the YEI leadership committee.</p>
          <div class="list-group list-group-flush">
            <?php foreach ($sharedList as $sIdx => $sr): ?>
              <div class="list-group-item d-flex justify-content-between align-items-center px-0 py-3">
                <div class="d-flex align-items-start gap-3">
                  <span class="badge rounded-circle bg-navy text-white d-flex align-items-center justify-content-center" style="width:26px;height:26px;font-size:.78rem;background:#1F3864;">
                    <?= $sIdx + 1 ?>
                  </span>
                  <div>
                    <div class="text-dark fw-500"><?= e($sr['responsibility_text']) ?></div>
                    <div class="text-muted small">Sort: <?= (int)$sr['sort_order'] ?> &bull; <?= $sr['is_published'] ? '<span class="text-success">Published</span>' : '<span class="text-warning">Hidden</span>' ?></div>
                  </div>
                </div>
                <div class="d-flex gap-2">
                  <button type="button" class="btn btn-outline-secondary btn-sm" onclick='openEditSharedModal(<?= json_encode($sr) ?>)'>
                    <i class="fa fa-pen"></i>
                  </button>
                  <form method="POST" onsubmit="return confirm('Remove this shared principle?');" class="d-inline">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="delete_shared_resp">
                    <input type="hidden" name="id" value="<?= (int)$sr['id'] ?>">
                    <button type="submit" class="btn btn-outline-danger btn-sm"><i class="fa fa-trash"></i></button>
                  </form>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    </div>
  </div>

<?php elseif ($activeTab === 'preview'): ?>

  <!-- Interactive Tree Diagram Preview -->
  <div class="card card-shadow border-0 mb-4" style="border-radius:14px;">
    <div class="card-header bg-white border-0 pt-3 d-flex justify-content-between align-items-center">
      <div>
        <h5 class="fw-bold text-navy mb-0"><i class="fa fa-sitemap me-2 text-primary"></i>Live Public Tree Diagram Preview</h5>
        <p class="text-muted small mb-0">This view reflects the exact current database arrangement as rendered on the homepage and About page.</p>
      </div>
    </div>
    <div class="card-body p-4 bg-light rounded-bottom">
      <div class="p-3 bg-white rounded-3 shadow-xs">
        <?= renderYeiBoardHierarchyTree($allMembers) ?>
      </div>
    </div>
  </div>

  <!-- Member Modals for Preview -->
  <?php foreach ($allMembers as $m): ?>
    <?= renderYeiMemberModal($m) ?>
  <?php endforeach; ?>

<?php elseif ($activeTab === 'discrepancies'): ?>

  <!-- Governance & Discrepancy Documentation Tab -->
  <div class="card card-shadow border-0" style="border-radius:14px;border-left:5px solid #C9971A !important;">
    <div class="card-body p-4 p-md-5">
      <div class="d-flex align-items-center gap-3 mb-3">
        <div style="width:48px;height:48px;border-radius:12px;background:#C9971A;color:#fff;display:flex;align-items:center;justify-content:center;font-size:1.4rem;">
          <i class="fa fa-scale-balanced"></i>
        </div>
        <div>
          <h4 class="fw-bold text-navy mb-1">Official Governance Discrepancies &amp; Audit Reference</h4>
          <span class="badge bg-warning text-dark px-3 py-1 rounded-pill">Institutional Records Note</span>
        </div>
      </div>

      <p class="text-secondary" style="font-size:1.02rem;line-height:1.75;">
        The system preserves the committee document as the authoritative source for all official titles, full biographies, and specialized responsibilities, while referencing the visual structure from the tree diagram. The following two documented differences exist:
      </p>

      <div class="row g-4 mt-2">
        <div class="col-md-6">
          <div class="p-3 rounded-3 border bg-white h-100 shadow-xs">
            <h6 class="fw-bold text-primary mb-2"><i class="fa fa-circle-exclamation me-1"></i> Discrepancy 1: Financial Admin Officer</h6>
            <ul class="small text-secondary mb-0">
              <li class="mb-2"><strong>Tree Diagram Representation:</strong> Visual tree shows Financial Admin Officer as vacant.</li>
              <li class="mb-2"><strong>Committee Authority Document:</strong> Specifically designates <strong>Ihimbazwe M. Claire</strong> as Financial Admin Officer with 10 detailed responsibilities.</li>
              <li><strong>Current Implementation:</strong> Claire is active as Financial Admin Officer. An administrator may toggle the vacancy status at any time via the Member Edit form if organizational policy dictates.</li>
            </ul>
          </div>
        </div>

        <div class="col-md-6">
          <div class="p-3 rounded-3 border bg-white h-100 shadow-xs">
            <h6 class="fw-bold text-primary mb-2"><i class="fa fa-circle-exclamation me-1"></i> Discrepancy 2: Noel Ndayishimiye</h6>
            <ul class="small text-secondary mb-0">
              <li class="mb-2"><strong>Tree Diagram Representation:</strong> Places Noel Ndayishimiye under the Advisory Board node.</li>
              <li class="mb-2"><strong>Committee Authority Document:</strong> Clearly designates <strong>Noel Ndayishimiye</strong> as <strong>Financial Literacy Department Lead</strong> with 10 financial training responsibilities, and designates <strong>Iradukunda Patience</strong> as Advisory Board Member.</li>
              <li><strong>Current Implementation:</strong> Noel is positioned as Financial Literacy Department Lead, and Patience serves as Advisory Board Member. Parent and level relationships remain fully configurable.</li>
            </ul>
          </div>
        </div>
      </div>

    </div>
  </div>

<?php endif; ?>

<!-- MODAL: Add / Edit Member -->
<div class="modal fade" id="modalMemberForm" tabindex="-1" aria-labelledby="modalMemberFormLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content border-0 shadow-lg" style="border-radius:18px;">
      <form method="POST" enctype="multipart/form-data">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_member">
        <input type="hidden" name="id" id="formMemberId" value="0">

        <div class="modal-header bg-navy text-white" style="background:#1F3864;padding:1.2rem 1.6rem;">
          <h5 class="modal-title fw-bold" id="modalMemberFormLabel">Add Board Member</h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>

        <div class="modal-body p-4">
          <div class="row g-3">
            <div class="col-md-7">
              <label class="form-label fw-bold small">Full Name</label>
              <input type="text" name="name" id="formMemberName" class="form-control" placeholder="e.g. Elie Ufashijwenimana">
              <div class="form-text small">Can be left empty if marked as Position Vacant.</div>
            </div>

            <div class="col-md-5">
              <label class="form-label fw-bold small">Official Position / Title *</label>
              <input type="text" name="position" id="formMemberPosition" class="form-control" required placeholder="e.g. Founder, President, Dept Lead">
            </div>

            <div class="col-md-6">
              <label class="form-label fw-bold small">Reports To (Parent Node in Tree)</label>
              <select name="parent_id" id="formMemberParent" class="form-select">
                <option value="">-- None (Top of Tree / Founder) --</option>
                <?php foreach ($allMembers as $pm): ?>
                  <option value="<?= (int)$pm['id'] ?>">
                    <?= e($pm['position']) ?> &mdash; <?= e($pm['name']) ?> (Level <?= (int)$pm['hierarchy_level'] ?>)
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-md-3">
              <label class="form-label fw-bold small">Hierarchy Level</label>
              <select name="hierarchy_level" id="formMemberLevel" class="form-select">
                <?php foreach ($levelLabels as $num => $lbl): ?>
                  <option value="<?= $num ?>">L<?= $num ?>: <?= $lbl ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-md-3">
              <label class="form-label fw-bold small">Display Order</label>
              <input type="number" name="display_order" id="formMemberOrder" class="form-control" value="0">
            </div>

            <div class="col-12">
              <label class="form-label fw-bold small">Portrait Photograph</label>
              <input type="file" name="portrait" class="form-control" accept="image/jpeg,image/png,image/webp">
              <div class="form-text small">Max 5MB (JPG, PNG, WebP). Leave blank to keep existing portrait.</div>
            </div>

            <div class="col-12">
              <label class="form-label fw-bold small">Leadership Biography</label>
              <textarea name="biography" id="formMemberBio" class="form-control" rows="3" placeholder="Overview of role, leadership, and background..."></textarea>
            </div>

            <div class="col-12">
              <div class="p-3 bg-light rounded-3 border">
                <h6 class="fw-bold small mb-3">Independent Visibility &amp; Status Controls</h6>
                <div class="row g-3">
                  <div class="col-md-4">
                    <div class="form-check form-switch">
                      <input class="form-check-input" type="checkbox" name="show_homepage" id="formMemberShowHome" value="1" checked>
                      <label class="form-check-label small fw-bold" for="formMemberShowHome">Show on Homepage</label>
                    </div>
                  </div>
                  <div class="col-md-4">
                    <div class="form-check form-switch">
                      <input class="form-check-input" type="checkbox" name="show_about" id="formMemberShowAbout" value="1" checked>
                      <label class="form-check-label small fw-bold" for="formMemberShowAbout">Show on About Page</label>
                    </div>
                  </div>
                  <div class="col-md-4">
                    <div class="form-check form-switch">
                      <input class="form-check-input" type="checkbox" name="is_published" id="formMemberPublished" value="1" checked>
                      <label class="form-check-label small fw-bold" for="formMemberPublished">Published</label>
                    </div>
                  </div>
                  <div class="col-12 pt-2 border-top">
                    <div class="form-check">
                      <input class="form-check-input" type="checkbox" name="is_vacant" id="formMemberVacant" value="1">
                      <label class="form-check-label small text-danger fw-bold" for="formMemberVacant">
                        Mark Position as Vacant (Displays "Position Vacant" badge without requiring person portrait)
                      </label>
                    </div>
                  </div>
                </div>
              </div>
            </div>

          </div>
        </div>

        <div class="modal-footer bg-light border-top p-3 px-4">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary btn-sm px-4">Save Member Profile</button>
        </div>

      </form>
    </div>
  </div>
</div>

<!-- MODAL: Add / Edit Shared Principle -->
<div class="modal fade" id="modalSharedForm" tabindex="-1" aria-labelledby="modalSharedFormLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content border-0 shadow-lg" style="border-radius:18px;">
      <form method="POST">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_shared_resp">
        <input type="hidden" name="id" id="formSharedId" value="0">

        <div class="modal-header bg-navy text-white" style="background:#1F3864;padding:1.2rem 1.6rem;">
          <h5 class="modal-title fw-bold" id="modalSharedFormLabel">Add Shared Principle</h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>

        <div class="modal-body p-4">
          <div class="mb-3">
            <label class="form-label fw-bold small">Responsibility Description *</label>
            <textarea name="responsibility_text" id="formSharedText" class="form-control" rows="3" required placeholder="e.g. Follow the YEI constitution, values, and code of conduct..."></textarea>
          </div>

          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label fw-bold small">Sort Order</label>
              <input type="number" name="sort_order" id="formSharedOrder" class="form-control" value="0">
            </div>
            <div class="col-md-6 d-flex align-items-center pt-4">
              <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" name="is_published" id="formSharedPub" value="1" checked>
                <label class="form-check-label small fw-bold" for="formSharedPub">Published</label>
              </div>
            </div>
          </div>
        </div>

        <div class="modal-footer bg-light border-top p-3 px-4">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary btn-sm px-4">Save Principle</button>
        </div>

      </form>
    </div>
  </div>
</div>

<!-- MODAL: Edit Member Duty -->
<div class="modal fade" id="modalEditResp" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content border-0 shadow-lg" style="border-radius:18px;">
      <form method="POST">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="update_responsibility">
        <input type="hidden" name="resp_id" id="formRespId" value="0">
        <input type="hidden" name="member_id" id="formRespMemberId" value="0">

        <div class="modal-header bg-navy text-white" style="background:#1F3864;padding:1.2rem 1.6rem;">
          <h5 class="modal-title fw-bold">Edit Member Duty</h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>

        <div class="modal-body p-4">
          <div class="mb-3">
            <label class="form-label fw-bold small">Duty Description *</label>
            <textarea name="responsibility_text" id="formRespText" class="form-control" rows="3" required></textarea>
          </div>
          <div class="mb-3">
            <label class="form-label fw-bold small">Sort Order</label>
            <input type="number" name="sort_order" id="formRespOrder" class="form-control" value="0">
          </div>
        </div>

        <div class="modal-footer bg-light border-top p-3 px-4">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary btn-sm px-4">Save Changes</button>
        </div>

      </form>
    </div>
  </div>
</div>

<script>
function openCreateMemberModal() {
  document.getElementById('modalMemberFormLabel').textContent = 'Add Board Member';
  document.getElementById('formMemberId').value = '0';
  document.getElementById('formMemberName').value = '';
  document.getElementById('formMemberPosition').value = '';
  document.getElementById('formMemberBio').value = '';
  document.getElementById('formMemberParent').value = '';
  document.getElementById('formMemberLevel').value = '1';
  document.getElementById('formMemberOrder').value = '0';
  document.getElementById('formMemberShowHome').checked = true;
  document.getElementById('formMemberShowAbout').checked = true;
  document.getElementById('formMemberPublished').checked = true;
  document.getElementById('formMemberVacant').checked = false;
}

function openEditMemberModal(m) {
  document.getElementById('modalMemberFormLabel').textContent = 'Edit Board Member: ' + (m.position || '');
  document.getElementById('formMemberId').value = m.id;
  document.getElementById('formMemberName').value = m.name || '';
  document.getElementById('formMemberPosition').value = m.position || '';
  document.getElementById('formMemberBio').value = m.biography || '';
  document.getElementById('formMemberParent').value = m.parent_id || '';
  document.getElementById('formMemberLevel').value = m.hierarchy_level || '1';
  document.getElementById('formMemberOrder').value = m.display_order || '0';
  document.getElementById('formMemberShowHome').checked = (m.show_homepage == 1);
  document.getElementById('formMemberShowAbout').checked = (m.show_about == 1);
  document.getElementById('formMemberPublished').checked = (m.is_published == 1);
  document.getElementById('formMemberVacant').checked = (m.is_vacant == 1);

  var modal = new bootstrap.Modal(document.getElementById('modalMemberForm'));
  modal.show();
}

function openCreateSharedModal() {
  document.getElementById('modalSharedFormLabel').textContent = 'Add Shared Principle';
  document.getElementById('formSharedId').value = '0';
  document.getElementById('formSharedText').value = '';
  document.getElementById('formSharedOrder').value = '<?= count($sharedList) + 1 ?>';
  document.getElementById('formSharedPub').checked = true;
  var modal = new bootstrap.Modal(document.getElementById('modalSharedForm'));
  modal.show();
}

function openEditSharedModal(s) {
  document.getElementById('modalSharedFormLabel').textContent = 'Edit Shared Principle #' + s.sort_order;
  document.getElementById('formSharedId').value = s.id;
  document.getElementById('formSharedText').value = s.responsibility_text || '';
  document.getElementById('formSharedOrder').value = s.sort_order || '0';
  document.getElementById('formSharedPub').checked = (s.is_published == 1);
  var modal = new bootstrap.Modal(document.getElementById('modalSharedForm'));
  modal.show();
}

function openEditRespModal(r, memberId) {
  document.getElementById('formRespId').value = r.id;
  document.getElementById('formRespMemberId').value = memberId;
  document.getElementById('formRespText').value = r.responsibility_text || '';
  document.getElementById('formRespOrder').value = r.sort_order || '0';
  var modal = new bootstrap.Modal(document.getElementById('modalEditResp'));
  modal.show();
}
</script>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>
