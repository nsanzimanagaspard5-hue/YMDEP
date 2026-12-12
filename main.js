/* ============================================================
   YMDEP main.js
   ============================================================ */
(function () {
  'use strict';

  // ── Animated counters (intersection observer) ────────────
  function animateCounters() {
    const els = document.querySelectorAll('[data-counter]');
    if (!els.length) return;

    const prefersReduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    const easeOutCubic = (t) => 1 - Math.pow(1 - t, 3);

    function run(el) {
      const target = parseFloat(el.getAttribute('data-counter'));
      const decimals = parseInt(el.getAttribute('data-decimals') || '0', 10);
      const suffix = el.getAttribute('data-suffix') || '';
      const duration = 1600;
      const start = performance.now();

      function frame(now) {
        const progress = Math.min((now - start) / duration, 1);
        const value = target * easeOutCubic(progress);
        el.textContent = value.toFixed(decimals).replace(/\B(?=(\d{3})+(?!\d))/g, ',') + suffix;
        if (progress < 1) requestAnimationFrame(frame);
      }
      requestAnimationFrame(frame);
    }

    if (prefersReduced || !('IntersectionObserver' in window)) {
      els.forEach((el) => {
        el.textContent = el.getAttribute('data-counter') + (el.getAttribute('data-suffix') || '');
      });
      return;
    }

    const io = new IntersectionObserver((entries) => {
      entries.forEach((entry) => {
        if (entry.isIntersecting) {
          run(entry.target);
          io.unobserve(entry.target);
        }
      });
    }, { threshold: 0.25 });

    els.forEach((el) => io.observe(el));
  }

  // ── Password strength scoring (shared) ────────────────────
    // YMDEP 3-tier strength system:
  //   WEAK   → red   (#e74c3c)
  //   MEDIUM → green (#2E8B57)
  //   STRONG → blue  (#2E75B6)
  const PASSWORD_COLORS = ['#e74c3c', '#2E8B57', '#2E75B6']; // RED, GREEN, BLUE

  function passwordScore(value) {
    let score = 0;
    if (value.length >= 8) score++;
    if (value.length >= 12) score++;
    if (/[A-Z]/.test(value) && /[a-z]/.test(value)) score++;
    if (/\d/.test(value)) score++;
    if (/[^A-Za-z0-9]/.test(value)) score++;
    return Math.min(score, 4);
  }

  // ── Password strength meter ───────────────────────────────
  // Works on every page that renders a .password-meter block
  // (register, reset-password, dashboard profile).
  function initPasswordMeter() {
    const meters = document.querySelectorAll('.password-meter, #passwordMeter');
    if (!meters.length) return;

    meters.forEach(function (meter) {
      const bar = meter.querySelector('div');
      if (!bar) return;

      // The password input lives in the same wrapper as the meter.
      const scope = meter.parentElement || document;
      const input = scope.querySelector('input[type="password"], input[data-password-meter]');
      if (!input) return;
      const hint = scope.querySelector('#passwordHint, .password-hint');

            function update() {
        const v = input.value;
        const score = passwordScore(v);
        // Map the 5-point score onto YMDEP's 3 tiers:
        //   0–1 → WEAK (red)   2–3 → MEDIUM (green)   4 → STRONG (blue)
        let tier, pct, label;
        if (!v.length) {
          tier = 0; pct = 0; label = '';
        } else if (score <= 1) {
          tier = 0; pct = 33; label = 'WEAK';
        } else if (score <= 3) {
          tier = 1; pct = 66; label = 'MEDIUM';
        } else {
          tier = 2; pct = 100; label = 'STRONG';
        }
        bar.style.width = pct + '%';
        bar.style.background = PASSWORD_COLORS[tier];
        if (hint) {
          hint.textContent = label;
          hint.style.color = PASSWORD_COLORS[tier];
        }
      }

      input.addEventListener('input', update);
      update();
    });
  }

  // ── Show / hide password ──────────────────────────────────
  // Any button with data-toggle-password="<input-id>" flips the
  // password field between hidden and visible text.
  function initPasswordToggles() {
    document.querySelectorAll('[data-toggle-password]').forEach(function (btn) {
      const input = document.getElementById(btn.getAttribute('data-toggle-password'));
      if (!input) return;

      btn.addEventListener('click', function () {
        const showing = input.type === 'text';
        input.type = showing ? 'password' : 'text';
        btn.setAttribute('aria-pressed', showing ? 'false' : 'true');
        btn.setAttribute('aria-label', (showing ? 'Show' : 'Hide') + ' password');
        btn.setAttribute('title', (showing ? 'Show' : 'Hide') + ' password');
        const icon = btn.querySelector('i');
        if (icon) icon.className = showing ? 'fa-regular fa-eye' : 'fa-regular fa-eye-slash';
      });
    });
  }

  // ── Generate strong password ──────────────────────────────
  function initPasswordGenerator() {
    const btn = document.getElementById('genPasswordBtn');
    if (!btn) return;
    const input = document.getElementById('password') || document.getElementById('new_password');
    const confirmInput = document.getElementById('confirm_password');
    const copyBtn = document.getElementById('copyPasswordBtn');

    btn.addEventListener('click', function () {
      const upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
      const lower = 'abcdefghjkmnpqrstuvwxyz';
      const digits = '23456789';
      const specials = '@#$%!&*';
            // Cryptographically secure random integer in [0, max)
      function secureRand(max) {
        const buf = new Uint32Array(1);
        window.crypto.getRandomValues(buf);
        return buf[0] % max;
      }
      function pick(str, n) {
        let out = '';
        for (let i = 0; i < n; i++) out += str.charAt(secureRand(str.length));
        return out;
      }
      // Policy: 8–16 characters, uppercase, lowercase, digit, special character.
      // 3 upper + 4 lower + 3 digits + 2 specials = 12 characters (well within 8–16)
      const parts = [pick(upper, 3), pick(lower, 4), pick(digits, 3), pick(specials, 2)];
            // Fisher-Yates shuffle using cryptographically secure randomness
      var ch = parts.join('').split('');
      for (var i = ch.length - 1; i > 0; i--) {
        var j = secureRand(i + 1);
        var tmp = ch[i]; ch[i] = ch[j]; ch[j] = tmp;
      }
      var pass = ch.join('');
      
      if (input) {
        input.value = pass;
        input.type = 'text'; // Make it visible so the user sees what was generated
        const toggleBtn = document.querySelector('[data-toggle-password="' + input.id + '"]');
        if (toggleBtn) {
          toggleBtn.setAttribute('aria-pressed', 'true');
          const icon = toggleBtn.querySelector('i');
          if (icon) icon.className = 'fa-regular fa-eye-slash';
        }
        input.dispatchEvent(new Event('input'));
      }
      if (confirmInput) {
        confirmInput.value = pass;
        confirmInput.type = 'text';
        const toggleConfirm = document.querySelector('[data-toggle-password="' + confirmInput.id + '"]');
        if (toggleConfirm) {
          toggleConfirm.setAttribute('aria-pressed', 'true');
          const icon = toggleConfirm.querySelector('i');
          if (icon) icon.className = 'fa-regular fa-eye-slash';
        }
      }
      if (copyBtn) copyBtn.classList.remove('d-none');
      toast('Strong 12-character password generated!', 'success');
    });

    if (copyBtn && input) {
      copyBtn.addEventListener('click', function () {
        if (!input.value) {
          toast('No password to copy.', 'warning');
          return;
        }
        navigator.clipboard.writeText(input.value).then(function () {
          toast('Password copied to clipboard!', 'success');
        }).catch(function() {
          input.select();
          document.execCommand('copy');
          toast('Password copied to clipboard!', 'success');
        });
      });
    }
  }
// ── Toast helper ──────────────────────────────────────────
  window.toast = function (message, type) {
    type = type || 'success';
    let container = document.getElementById('toastContainer');
    if (!container) {
      container = document.createElement('div');
      container.id = 'toastContainer';
      container.style.cssText = 'position:fixed;top:20px;right:20px;z-index:3000;display:flex;flex-direction:column;gap:8px;';
      document.body.appendChild(container);
    }
    const el = document.createElement('div');
    const icons = { success: 'fa-circle-check', error: 'fa-circle-xmark', info: 'fa-circle-info', warning: 'fa-triangle-exclamation' };
    el.className = 'alert alert-' + (type === 'success' ? 'success' : type === 'error' ? 'danger' : type);
    el.style.cssText = 'border-radius:10px;box-shadow:0 8px 24px rgba(0,0,0,.14);min-width:240px;max-width:340px;';
    el.innerHTML = '<i class="fa-solid ' + (icons[type] || icons.info) + ' me-2"></i>' + message;
    container.appendChild(el);
    setTimeout(() => { el.style.opacity = '0'; el.style.transition = 'opacity .3s'; }, 3800);
    setTimeout(() => el.remove(), 4200);
  };

  // ── Navbar active link ────────────────────────────────────
  function setActiveNav() {
    const path = window.location.pathname;
    document.querySelectorAll('.ymdep-navbar .nav-link').forEach(function (link) {
      const href = link.getAttribute('href');
      if (href && href !== '#') {
        const parts = href.split('/');
        const name = parts[parts.length - 1].split('.')[0];
        if (name && path.indexOf(name) !== -1) link.classList.add('active');
      }
    });
  }

  // ── Resource bookmark toggle ──────────────────────────────
  function initBookmarks() {
    document.querySelectorAll('[data-bookmark]').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        const id = btn.getAttribute('data-bookmark');
        fetch(APP_URL + '/api/resource.php?action=bookmark&id=' + encodeURIComponent(id), {
          credentials: 'same-origin',
          headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
          .then((r) => r.json())
          .then((data) => {
            if (data.bookmarked) {
              btn.classList.add('text-warning');
              btn.setAttribute('aria-pressed', 'true');
            } else {
              btn.classList.remove('text-warning');
              btn.setAttribute('aria-pressed', 'false');
            }
          })
          .catch(() => toast('Please login to bookmark resources.', 'warning'));
      });
    });
  }

  // ── Init on DOM ready ─────────────────────────────────────
  document.addEventListener('DOMContentLoaded', function () {
    animateCounters();
    initPasswordMeter();
    initPasswordToggles();
    initPasswordGenerator();
    setActiveNav();
    initBookmarks();
  });
})();