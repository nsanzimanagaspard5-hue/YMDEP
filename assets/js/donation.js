/* ============================================================
   YEI Donation System — donation.js
   Handles: amount presets, form validation, AJAX submission,
   CSRF, status display, receipt link. No secrets in JS.
   ============================================================ */
(function () {
  'use strict';

  var AMOUNTS = [1000, 2000, 5000, 10000, 20000];

  function ready(fn) {
    if (document.readyState !== 'loading') fn();
    else document.addEventListener('DOMContentLoaded', fn);
  }

  ready(function () {
    var modal      = document.getElementById('donationModal');
    var form       = document.getElementById('donationForm');
    var amountGrid = document.getElementById('donateAmountGrid');
    var amountInput= document.getElementById('donateAmount');
    var resultDiv  = document.getElementById('donateResult');
    var submitBtn  = document.getElementById('donateSendBtn');
    var formWrap   = document.getElementById('donateFormWrap');

    if (!modal || !form) return;

    // ── Build preset amount buttons ──
    if (amountGrid && amountInput) {
      AMOUNTS.forEach(function (amt) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'donate-amount-btn';
        btn.textContent = amt.toLocaleString() + ' RWF';
        btn.setAttribute('data-amount', amt);
        btn.addEventListener('click', function () {
          document.querySelectorAll('.donate-amount-btn').forEach(function (b) { b.classList.remove('active'); });
          btn.classList.add('active');
          amountInput.value = amt;
        });
        amountGrid.appendChild(btn);
      });

      // Custom amount clears preset selection
      amountInput.addEventListener('input', function () {
        document.querySelectorAll('.donate-amount-btn').forEach(function (b) { b.classList.remove('active'); });
      });
    }

    // ── Reset modal when closed ──
    modal.addEventListener('hidden.bs.modal', function () {
      form.reset();
      if (resultDiv) { resultDiv.classList.remove('show'); resultDiv.innerHTML = ''; }
      if (formWrap)  { formWrap.style.display = ''; }
      if (submitBtn) { submitBtn.disabled = false; submitBtn.classList.remove('donate-submitting'); }
      document.querySelectorAll('.donate-amount-btn').forEach(function (b) { b.classList.remove('active'); });
      document.querySelectorAll('.donate-field-error').forEach(function (el) { el.remove(); });
    });

    // ── Form submission ──
    form.addEventListener('submit', function (e) {
      e.preventDefault();

      // Clear previous field errors
      document.querySelectorAll('.donate-field-error').forEach(function (el) { el.remove(); });

      var donorName  = (document.getElementById('donateName')    || {}).value || '';
      var donorPhone = (document.getElementById('donatePhone')   || {}).value || '';
      var amount     = (document.getElementById('donateAmount')  || {}).value || '';
      var country    = (document.getElementById('donateCountry') || {}).value || '';
      var province   = (document.getElementById('donateProvince')|| {}).value || '';
      var district   = (document.getElementById('donateDistrict')|| {}).value || '';
      var message    = (document.getElementById('donateMessage') || {}).value || '';
      var csrf       = (document.getElementById('donateCsrf')    || {}).value || window.CSRF || '';

      // Client-side pre-validation (server always re-validates)
      var errors = [];
      if (!donorName.trim() || donorName.trim().length < 2) errors.push(['donateName', 'Please enter your full name.']);
      if (!donorPhone.trim()) errors.push(['donatePhone', 'Please enter your mobile money number.']);
      if (!amount || isNaN(parseFloat(amount)) || parseFloat(amount) < 100) errors.push(['donateAmount', 'Please enter a valid amount (minimum 100 RWF).']);

      if (errors.length) {
        errors.forEach(function (pair) {
          var field = document.getElementById(pair[0]);
          if (field) {
            var err = document.createElement('div');
            err.className = 'donate-field-error text-danger small mt-1';
            err.textContent = pair[1];
            field.parentNode.appendChild(err);
          }
        });
        return;
      }

      // Disable button + show spinner
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.classList.add('donate-submitting');
      }

      var body = new URLSearchParams();
      body.set('donor_name',    donorName.trim());
      body.set('donor_phone',   donorPhone.trim());
      body.set('amount',        amount.toString().replace(/[,\s]/g, ''));
      body.set('country',       country.trim());
      body.set('province_city', province.trim());
      body.set('district',      district.trim());
      body.set('message',       message.trim());
      body.set('csrf_token',    csrf);

      var apiUrl = (window.APP_URL || '') + '/api/donations/create.php';

      fetch(apiUrl, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded',
          'X-Requested-With': 'XMLHttpRequest',
          'X-CSRF-Token': csrf
        },
        credentials: 'same-origin',
        body: body.toString()
      })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (submitBtn) { submitBtn.disabled = false; submitBtn.classList.remove('donate-submitting'); }
        showResult(data);
      })
      .catch(function () {
        if (submitBtn) { submitBtn.disabled = false; submitBtn.classList.remove('donate-submitting'); }
        showResult({ success: false, error: 'A network error occurred. Please check your connection and try again.' });
      });
    });

    function showResult(data) {
      if (!resultDiv || !formWrap) return;
      formWrap.style.display = 'none';
      resultDiv.innerHTML = '';
      resultDiv.classList.add('show');

      var icon, title, body, extra = '';

      if (data.success) {
        icon  = '<i class="fa fa-circle-check fa-3x text-success"></i>';
        title = 'Payment Request Sent!';
        body  = 'Please check your phone and complete the payment authorization if prompted. Your donation will be confirmed automatically once Paypack verifies it.';
        if (data.donation_reference) {
          extra = '<div class="mt-3"><span class="donate-section-label">Your Reference</span><div class="result-ref mt-1">' + escHtml(data.donation_reference) + '</div></div>';
        }
        if (data.receipt_url) {
          extra += '<div class="mt-3"><a href="' + escHtml(data.receipt_url) + '" class="btn btn-sm btn-navy" target="_blank"><i class="fa fa-receipt me-1"></i>View Receipt</a></div>';
        }
      } else if (data.pending) {
        icon  = '<i class="fa fa-clock fa-3x text-warning"></i>';
        title = 'Request Submitted';
        body  = 'We could not confirm the payment right now. Please try again. If you were charged, contact us with your reference.';
        if (data.donation_reference) {
          extra = '<div class="mt-2 result-ref">' + escHtml(data.donation_reference) + '</div>';
        }
      } else {
        icon  = '<i class="fa fa-circle-xmark fa-3x text-danger"></i>';
        title = 'Donation Failed';
        body  = data.error || 'We could not complete your donation. Please try again.';
        if (data.errors && Array.isArray(data.errors)) {
          body = data.errors.join(' ');
        }
      }

      resultDiv.innerHTML =
        '<div class="result-icon">' + icon + '</div>' +
        '<h5 class="fw-700 text-navy mb-2">' + escHtml(title) + '</h5>' +
        '<p class="text-gray mb-0">' + escHtml(body) + '</p>' +
        extra +
        '<div class="mt-4 d-flex gap-2 justify-content-center flex-wrap">' +
          '<button type="button" class="btn btn-sm btn-outline-secondary" id="donateTryAgain">Try Again</button>' +
          '<button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Close</button>' +
        '</div>';

      var tryAgain = document.getElementById('donateTryAgain');
      if (tryAgain) {
        tryAgain.addEventListener('click', function () {
          resultDiv.classList.remove('show');
          resultDiv.innerHTML = '';
          formWrap.style.display = '';
          form.reset();
          document.querySelectorAll('.donate-amount-btn').forEach(function (b) { b.classList.remove('active'); });
        });
      }
    }

    function escHtml(s) {
      return String(s || '').replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
      });
    }
  });
})();
