/**
 * assets/js/course-protect.js
 * ────────────────────────────────────────────────────────────────────────────
 * Browser-level protection for YEI course content and assessments.
 *
 * SCOPE AND HONEST LIMITATION — read before relying on this file:
 *   This script raises the effort required to copy, save or print protected
 *   learning material through ordinary browser controls. It CANNOT, and does
 *   not claim to, provide absolute protection:
 *     • a screenshot taken with an operating-system tool or a camera,
 *     • a second device photographing the screen,
 *     • browser extensions, developer tools or modified clients,
 *     • anything the participant types into another application.
 *   No web page can prevent those. The real guarantee for protected files is
 *   the server-side authorisation in api/resource.php, which is what actually
 *   decides who may read a file. This script is a UI deterrent on top of it.
 *
 * IT DELIBERATELY DOES NOT BREAK normal participation:
 *   • typing and editing inside <input>, <textarea> and [contenteditable]
 *   • scrolling, zooming, screen-reader use
 *   • keyboard navigation, Tab, Enter, Escape and browser Back/Forward
 *   • resizing the window, browser zoom, reader mode
 *   • right-clicking outside protected areas (navigation still works)
 *
 * Enabled per page by body[data-ymdep-protect]; it protects every element
 * carrying [data-ymdep-protected].
 */
(function () {
  'use strict';

  var root = document.body;
  if (!root || root.getAttribute('data-ymdep-protect') === null) return;

  var PROTECTED = '[data-ymdep-protected]';
  var NOTICE_ID = 'ymdep-protect-notice';
  var noticeShown = false;

  /* -------------------------------------------------------------- helpers */
  function inEditable(target) {
    if (!target || !target.closest) return false;
    if (target.isContentEditable) return true;
    var tag = (target.tagName || '').toLowerCase();
    return tag === 'input' || tag === 'textarea' || tag === 'select' || tag === 'option';
  }

  function isProtected(target) {
    if (!target || !target.closest) return false;
    if (inEditable(target)) return false;              // never fight form input
    return !!target.closest(PROTECTED);
  }

  /* Friendly one-time explanation. Informative, not modal, auto-dismissing. */
  function showNotice() {
    if (noticeShown || document.getElementById(NOTICE_ID)) return;
    noticeShown = true;
    var box = document.createElement('div');
    box.id = NOTICE_ID;
    box.setAttribute('role', 'status');
    box.style.cssText = [
      'position:fixed', 'left:50%', 'top:18px', 'transform:translateX(-50%)',
      'z-index:2147483000', 'max-width:min(92vw,460px)', 'padding:14px 18px',
      'border-radius:12px', 'background:#1F3864', 'color:#fff',
      'font:600 14px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif',
      'box-shadow:0 12px 34px rgba(0,0,0,.28)', 'text-align:center'
    ].join(';');
    box.innerHTML =
      '<strong>Protected course material</strong><br>' +
      '<span style="font-weight:400;opacity:.92">Copying, downloading and printing are disabled for this content. ' +
      'You can still read, scroll, type answers and submit your test normally.</span>';

    var close = document.createElement('button');
    close.type = 'button';
    close.setAttribute('aria-label', 'Dismiss notice');
    close.textContent = '\u00d7';
    close.style.cssText = 'background:transparent;border:0;color:#fff;font-size:20px;line-height:1;cursor:pointer;margin-left:10px;opacity:.85';
    close.addEventListener('click', function () { box.remove(); });
    box.appendChild(close);
    document.body.appendChild(box);
    setTimeout(function () { if (box.parentNode) box.remove(); }, 6000);
  }

  /* ------------------------------------------------- copy / cut / drag */
  ['copy', 'cut', 'dragstart'].forEach(function (evt) {
    document.addEventListener(evt, function (e) {
      if (isProtected(e.target)) {
        e.preventDefault();
        e.stopPropagation();
        showNotice();
      }
    }, true);
  });

  /* ------------------------------------------------- text selection
     Blocks a mouse-drag selection inside protected text only. Selections that
     start in a form field (typing, editing an answer) are always allowed. */
  document.addEventListener('selectstart', function (e) {
    if (isProtected(e.target)) { e.preventDefault(); showNotice(); }
  }, true);

  /* ------------------------------------------------- context menu
     Suppressed on protected content; everywhere else it is untouched so
     ordinary links and browser affordances keep working. */
  document.addEventListener('contextmenu', function (e) {
    if (isProtected(e.target)) { e.preventDefault(); showNotice(); }
  }, true);

  /* ------------------------------------------------- keyboard shortcuts */
  document.addEventListener('keydown', function (e) {
    if (inEditable(e.target)) return;                  // answers stay editable
    var meta = e.ctrlKey || e.metaKey;
    var key = (e.key || '').toLowerCase();

    // Ctrl/Cmd + P -> print, + S -> save page, + U -> view source
    // Shift + Insert -> print dialog in several browsers
    if ((meta && (key === 'p' || key === 's' || key === 'u')) ||
        (e.shiftKey && (e.key === 'Insert' || key === 'insert'))) {
      e.preventDefault();
      showNotice();
      return;
    }
    // Developer-tool shortcuts, where the browser does not already consume them.
    if (e.shiftKey && (key === 'i' || key === 'j' || key === 'c')) {
      e.preventDefault();
      showNotice();
      return;
    }
    if (key === 'f12') { e.preventDefault(); showNotice(); }
  }, true);

  /* ------------------------------------------------- printing
     ymdep-protect.css blanks the page under @media print; these events also
     cover "Save as PDF", which some browsers treat separately from Ctrl+P. */
  window.addEventListener('beforeprint', showNotice, true);

  /* ------------------------------------------------- download links
     An <a download> inside protected content is neutralised. Server-side
     authorisation (api/resource.php) remains the actual control. */
  document.addEventListener('click', function (e) {
    var a = e.target && e.target.closest ? e.target.closest('a[download]') : null;
    if (a && isProtected(a)) { e.preventDefault(); e.stopPropagation(); showNotice(); }
  }, true);

  /* Reveal state for debugging without exposing anything sensitive. */
  window.YmdepProtect = { version: '1.0', enabled: true };
})();