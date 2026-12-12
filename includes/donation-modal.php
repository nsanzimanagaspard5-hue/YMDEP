<?php
/**
 * includes/donation-modal.php — YMDEP Donation Modal.
 * Included once per page (in footer.php). Requires helpers.php already loaded.
 * The floating button that triggers this is in includes/donation-button.php.
 */
if (!defined('APP_URL')) return;
?>
<!-- YMDEP Donation Modal -->
<div class="modal fade" id="donationModal" tabindex="-1" aria-labelledby="donationModalLabel" aria-hidden="true" role="dialog">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" style="max-width:520px;">
    <div class="modal-content">

      <div class="modal-header">
        <div class="d-flex align-items-center gap-2">
          <?php
          $_dmLogo = is_file(__DIR__ . '/../uploads/logo/yei-logo.jpg')
            ? APP_URL . '/uploads/logo/yei-logo.jpg'
            : (is_file(__DIR__ . '/../uploads/logo/yei-logo.jpg')
              ? APP_URL . '/uploads/logo/yei-logo.jpg'
              : assetUrl('assets/images/logo.svg'));
          ?>
          <img src="<?= e($_dmLogo) ?>" alt="YEI" width="34" height="34" style="border-radius:8px;object-fit:contain;">
          <h5 class="modal-title mb-0" id="donationModalLabel">Support YEI</h5>
        </div>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body">
        <p class="text-gray small mb-3">
          Your contribution helps YEI empower young people through digital, mental, financial, educational and community development initiatives.
        </p>

        <div id="donateFormWrap">
          <form id="donationForm" novalidate autocomplete="off">
            <input type="hidden" id="donateCsrf" name="csrf_token" value="<?= e(function_exists('csrfToken') ? csrfToken() : '') ?>">

            <!-- Amount presets -->
            <div class="mb-3">
              <div class="donate-section-label">Choose an Amount</div>
              <div class="donate-amount-grid" id="donateAmountGrid"></div>
              <div class="input-group mt-2">
                <span class="input-group-text" style="font-size:.85rem;font-weight:600;">RWF</span>
                <input type="number" class="form-control" id="donateAmount" name="amount"
                       placeholder="Custom amount" min="100" max="1000000" step="1"
                       aria-label="Donation amount in RWF" required>
              </div>
              <div class="donate-trust mt-2">
                <i class="fa fa-shield-halved"></i>
                <span>Minimum 100 RWF · Secured by Paypack · MTN Mobile Money</span>
              </div>
            </div>

            <!-- Required fields -->
            <div class="mb-3">
              <label class="form-label" for="donateName">Full Name <span class="text-danger">*</span></label>
              <input type="text" class="form-control" id="donateName" name="donor_name"
                     placeholder="Your full name" maxlength="120" required autocomplete="name">
            </div>

            <div class="mb-3">
              <label class="form-label" for="donatePhone">Mobile Money Number <span class="text-danger">*</span></label>
              <div class="input-group">
                <span class="input-group-text" style="font-size:.85rem;">🇷🇼 +250</span>
                <input type="tel" class="form-control" id="donatePhone" name="donor_phone"
                       placeholder="078xxxxxxx" maxlength="15" required autocomplete="tel"
                       aria-describedby="donatePhoneHelp">
              </div>
              <div id="donatePhoneHelp" class="form-text">Enter your MTN Mobile Money number (e.g. 0781234567)</div>
            </div>

            <!-- Optional fields (collapsible) -->
            <div class="mb-2">
              <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none text-secondary"
                      data-bs-toggle="collapse" data-bs-target="#donateOptional" aria-expanded="false">
                <i class="fa fa-plus-circle me-1"></i>Add optional details
              </button>
            </div>
            <div class="collapse" id="donateOptional">
              <div class="row g-2 mb-2">
                <div class="col-12">
                  <label class="form-label" for="donateCountry">Country</label>
                  <input type="text" class="form-control form-control-sm" id="donateCountry" name="country"
                         placeholder="e.g. Rwanda" maxlength="80">
                </div>
                <div class="col-6">
                  <label class="form-label" for="donateProvince">Province / City</label>
                  <input type="text" class="form-control form-control-sm" id="donateProvince" name="province_city"
                         placeholder="e.g. Eastern Province" maxlength="120">
                </div>
                <div class="col-6">
                  <label class="form-label" for="donateDistrict">District</label>
                  <input type="text" class="form-control form-control-sm" id="donateDistrict" name="district"
                         placeholder="e.g. Kayonza" maxlength="120">
                </div>
              </div>
              <div class="mb-3">
                <label class="form-label" for="donateMessage">Message (optional)</label>
                <textarea class="form-control form-control-sm" id="donateMessage" name="message"
                          rows="2" maxlength="500" placeholder="Leave a message of support…"></textarea>
              </div>
            </div>

            <div class="d-grid mt-3">
              <button type="submit" class="btn btn-gold fw-700" id="donateSendBtn" style="font-size:1rem;padding:.75rem;">
                  <span class="donate-btn-text"><i class="fa fa-heart me-2"></i>Give My Support</span>
                <span class="donate-spinner spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>
                <span class="donate-spinner">Processing…</span>
              </button>
            </div>

            <p class="text-center text-muted small mt-2 mb-0">
              <i class="fa fa-lock me-1"></i>Your payment is processed securely by Paypack. YEI never stores your full payment details.
            </p>
          </form>
        </div><!-- /donateFormWrap -->

        <!-- Result panel (shown after submission) -->
        <div id="donateResult"></div>

      </div><!-- /modal-body -->
    </div>
  </div>
</div>
