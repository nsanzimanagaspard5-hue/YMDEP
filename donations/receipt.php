<?php
/**
 * donations/receipt.php — public donation result/receipt page.
 * Shows the donor the reference, amount, provider, status, dates and fee (if any).
 * No secrets; phone masked; no Paypack polling; occasional DB-driven refresh only
 * while PENDING (bounded, then stops).
 */
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();

$pageTitle = 'Donation Receipt';
$ref       = trim((string)($_GET['ref'] ?? ''));
$donation  = null;
$error     = '';

if (preg_match('/^[A-Za-z0-9\-]{8,}$/', $ref)) {
    try {
        $stmt = db()->prepare(
            "SELECT donation_reference, donor_name, amount, currency, provider, status, fee,
                    net_amount, country, province_city, district, created_at, completed_at
             FROM donations WHERE donation_reference = ? LIMIT 1"
        );
        $stmt->execute([$ref]);
        $donation = $stmt->fetch();
        if (!$donation) $error = 'We could not find a donation with that reference.';
    } catch (Throwable $e) {
        error_log('YMDEP receipt error: ' . $e->getMessage());
        $error = 'The receipt service is temporarily unavailable. Please try again shortly.';
    }
} else {
    $error = 'Please use the link from your donation to view the receipt.';
}

$statusCopy = [
    'PENDING'    => [
        'Your payment request is being processed.',
        'Please complete the authorization on your phone if prompted. Your donation will be confirmed automatically once Paypack verifies it.',
    ],
    'PROCESSING' => [
        'Your payment request is being processed.',
        'Paypack is confirming your transaction. This page will refresh automatically — no action needed on your part.',
    ],
    'SUCCESSFUL' => [
        'Donation received successfully.',
        'Thank you for supporting YEI. Your contribution helps empower young people through digital, mental, financial, educational and community development initiatives.',
    ],
    'FAILED'     => [
        'We could not complete your donation.',
        'Please try again. If the amount was deducted, contact us and we will help you resolve it.',
    ],
    'CANCELLED'  => [
        'Your donation was cancelled.',
        'No payment was completed. You can make a new donation anytime.',
    ],
    'EXPIRED'    => [
        'Your payment request expired.',
        'The authorization was not completed in time. You can make a new donation anytime.',
    ],
];
$statusBadge = [
    'PENDING'    => 'bg-warning text-dark',
    'PROCESSING' => 'bg-info text-dark',
    'SUCCESSFUL' => 'bg-success',
    'FAILED'     => 'bg-danger',
    'CANCELLED'  => 'bg-secondary',
    'EXPIRED'    => 'bg-secondary',
];

include __DIR__ . '/../includes/header.php';
?>
<style>
:root { --ymdep-gold: #C9971A; }
.donation-receipt-card {
    max-width: 720px; margin: 3rem auto; border-radius: 18px; overflow: hidden;
    box-shadow: 0 10px 36px rgba(31,56,100,.12); border: 1px solid var(--border); background: #fff;
}
.donation-receipt-head {
    background: linear-gradient(135deg,#1F3864 0%,#2c4a80 100%); color: #fff; padding: 1.6rem 2rem;
}
.donation-receipt-head h1 { color: #fff; font-weight: 800; }
.donation-receipt-row {
    display: flex; justify-content: space-between; gap: 1rem;
    padding: .9rem 2rem; border-bottom: 1px solid var(--border);
}
.donation-receipt-row:last-child { border-bottom: 0; }
.donation-receipt-label { color: var(--text-gray); font-size: .88rem; }
.donation-receipt-value { font-weight: 600; color: var(--text-dark); }
.donation-status-pill {
    display: inline-block; padding: .35rem .9rem; border-radius: 30px;
    font-weight: 700; font-size: .78rem; text-transform: uppercase; letter-spacing: .5px;
}
.donation-receipt-note {
    padding: 1.2rem 2rem; background: var(--gray-bg); border-top: 1px solid var(--border);
}
@media (max-width: 575.98px) {
    .donation-receipt-card { margin-top: 1rem; }
    .donation-receipt-row { padding-inline: 1.2rem; }
}
</style>

<div class="container py-4 py-lg-5">
  <?php if (!$donation): ?>
    <div class="card card-shadow border-0 mx-auto" style="max-width:560px;">
      <div class="card-body p-4 text-center py-5">
        <i class="fa fa-circle-exclamation fa-2x text-warning mb-3"></i>
        <h5 class="fw-700 text-navy mb-2">Donation Receipt</h5>
        <p class="text-gray mb-4"><?= e($error ?: 'Donation not found.') ?></p>
        <a href="<?= APP_URL ?>/" class="btn btn-navy btn-sm">Back to Home</a>
      </div>
    </div>
  <?php else: $s = $donation['status']; ?>
    <div class="donation-receipt-card">
      <div class="donation-receipt-head d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
          <div class="text-uppercase small" style="color:rgba(255,255,255,.7);letter-spacing:1px;">YEI · Donation Receipt</div>
          <h1 class="mt-1 mb-0" style="font-size:1.4rem;"><?= e($statusCopy[$s][0] ?? 'Thank you') ?></h1>
        </div>
        <span class="donation-status-pill <?= $statusBadge[$s] ?? 'bg-secondary' ?>"><?= e($s) ?></span>
      </div>

      <div class="donation-receipt-row">
        <span class="donation-receipt-label">Donation Reference</span>
        <span class="donation-receipt-value"><?= e($donation['donation_reference']) ?></span>
      </div>
      <div class="donation-receipt-row">
        <span class="donation-receipt-label">Amount</span>
        <span class="donation-receipt-value"><?= number_format((float)$donation['amount']) ?> <?= e($donation['currency'] ?? 'RWF') ?></span>
      </div>
      <div class="donation-receipt-row">
        <span class="donation-receipt-label">Payment Provider</span>
        <span class="donation-receipt-value">MTN Mobile Money <span class="text-muted small">(via Paypack)</span></span>
      </div>
      <?php if ($donation['fee'] !== null): ?>
        <div class="donation-receipt-row">
          <span class="donation-receipt-label">Provider Fee</span>
          <span class="donation-receipt-value"><?= number_format((float)$donation['fee'], 2) ?> <?= e($donation['currency']) ?></span>
        </div>
      <?php endif; ?>
      <?php if ($donation['net_amount'] !== null): ?>
        <div class="donation-receipt-row">
          <span class="donation-receipt-label">Net Amount</span>
          <span class="donation-receipt-value"><?= number_format((float)$donation['net_amount'], 2) ?> <?= e($donation['currency']) ?></span>
        </div>
      <?php endif; ?>
      <div class="donation-receipt-row">
        <span class="donation-receipt-label">Date</span>
        <span class="donation-receipt-value"><?= e(formatDateTime($donation['created_at'])) ?></span>
      </div>
      <?php if ($donation['completed_at']): ?>
        <div class="donation-receipt-row">
          <span class="donation-receipt-label">Completed</span>
          <span class="donation-receipt-value"><?= e(formatDateTime($donation['completed_at'])) ?></span>
        </div>
      <?php endif; ?>

      <div class="donation-receipt-note">
        <p class="mb-2 fw-600"><?= e($statusCopy[$s][0] ?? '') ?></p>
        <p class="mb-3 text-gray"><?= e($statusCopy[$s][1] ?? '') ?></p>
        <?php if ($s === 'PENDING' || $s === 'PROCESSING'): ?>
          <div class="d-flex flex-wrap align-items-center gap-2" id="receiptPollArea">
            <span class="small text-muted"><i class="fa fa-circle-notch fa-spin me-1"></i>Checking status…</span>
          </div>
        <?php endif; ?>
        <div class="d-flex flex-wrap gap-2 mt-3">
          <a href="<?= APP_URL ?>/" class="btn btn-sm btn-outline-secondary">Back to Home</a>
          <a href="<?= APP_URL ?>/pages/get-involved.php" class="btn btn-sm btn-navy">Support YEI Again</a>
        </div>
      </div>
    </div>
    <?php if ($s === 'PENDING' || $s === 'PROCESSING'): ?>
      <p class="text-center text-muted small mt-3 mb-0">
        <i class="fa fa-lock me-1"></i>Secured by Paypack · MTN Mobile Money
      </p>
    <?php endif; ?>
  <?php endif; ?>
</div>

<?php if ($donation && in_array($donation['status'], ['PENDING', 'PROCESSING'], true)): ?>
<script>
(function () {
  var ref    = <?= json_encode($ref) ?>;
  var area   = document.getElementById('receiptPollArea');
  if (!ref || !area) return;
  var attempts = 0;
  var poll = setInterval(function () {
    attempts++;
    fetch(<?= json_encode(APP_URL) ?> + '/api/donations/status.php?ref=' + encodeURIComponent(ref), {
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin'
    })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      if (d && d.status && d.status !== 'PENDING' && d.status !== 'PROCESSING') {
        clearInterval(poll);
        window.location.reload();
      } else if (attempts >= 10) {
        clearInterval(poll);
        if (area) area.innerHTML = '<span class="small text-muted"><i class="fa fa-clock me-1"></i>Still waiting? Your donation remains pending. You can check back later — this page always shows the latest verified status.</span>';
      }
    })
    .catch(function () {
      if (attempts >= 10) clearInterval(poll);
    });
  }, 12000);
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
