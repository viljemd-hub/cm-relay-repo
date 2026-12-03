/**
 * CM Relay
 * File: admin/review_queue.js
 * Author: Viljem Dvojmoč
 * Assistant: Claude
 *
 * Externalized from review_queue.php's inline <script> + onclick/oninput/
 * onsubmit attributes (2026-12-04) - this vhost's Content-Security-Policy
 * (script-src 'self' 'unsafe-eval', no 'unsafe-inline') silently blocks
 * inline script, so the "Forget" button's reveal/cancel/check handlers and
 * every form's confirm-before-submit dialog never ran at all. Wired here
 * via data-* attributes instead, which CSP has no opinion about.
 */
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('[data-forget-reveal]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var panel = document.getElementById('forget-panel-' + btn.dataset.forgetReveal);
      if (panel) panel.classList.add('open');
    });
  });

  document.querySelectorAll('[data-forget-cancel]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var rowId = btn.dataset.forgetCancel;
      var panel = document.getElementById('forget-panel-' + rowId);
      var input = document.getElementById('forget-input-' + rowId);
      var submit = document.getElementById('forget-submit-' + rowId);
      if (panel) panel.classList.remove('open');
      if (input) input.value = '';
      if (submit) submit.disabled = true;
    });
  });

  document.querySelectorAll('[data-forget-check]').forEach(function (input) {
    input.addEventListener('input', function () {
      var rowId = input.dataset.forgetCheck;
      var expected = input.dataset.expected;
      var submit = document.getElementById('forget-submit-' + rowId);
      if (submit) submit.disabled = input.value.trim().toLowerCase() !== expected;
    });
  });

  document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      if (!window.confirm(form.dataset.confirm)) {
        e.preventDefault();
      }
    });
  });
});
