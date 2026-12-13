/**
 * CM Relay
 * File: public/signup.js
 *
 * Externalized from public/signup.php's inline <script> (2026-12-13) - the
 * production vhost's Content-Security-Policy (script-src 'self'
 * 'unsafe-eval', no 'unsafe-inline') silently blocks inline <script>
 * blocks, same failure mode already fixed once for admin/review_queue.php
 * (see that file's own history). Here it meant form_loaded_at never got
 * set, so every submission looked instant to the server-side min-fill-time
 * check in api/v1/signup/request.php - the candidate always got
 * "submitted_too_fast" no matter how long they actually waited.
 */
document.addEventListener('DOMContentLoaded', function () {
  // Server-side min-fill-time check (api/v1/signup/request.php) compares
  // against this - set once, at load, not on submit.
  var loadedAtField = document.querySelector('input[name=form_loaded_at]');
  if (loadedAtField) {
    loadedAtField.value = Date.now();
  }

  // Live preview only - mirrors relay_calculate_connection_pricing() in
  // src/signup/signup_lib.php. The actual stored price is always
  // recomputed server-side from the submitted unit count in
  // api/v1/signup/request.php, never trusted from here.
  function calculatePricingPreview() {
    var rows = document.querySelectorAll('input[name^="unit_title"]');
    var unitCount = 0;
    rows.forEach(function (titleInput, i) {
      var rateInput = document.querySelector('input[name="unit_rate[' + i + ']"]');
      if (titleInput.value.trim() !== '' && rateInput && rateInput.value.trim() !== '') {
        unitCount++;
      }
    });

    var oneTime = unitCount > 0 ? 30 + Math.max(0, unitCount - 1) * 3 : 0;
    var tiers = [[3, 3.00], [3, 2.55], [4, 2.10], [Infinity, 1.65]];
    var remaining = unitCount;
    var monthly = 0;
    for (var t = 0; t < tiers.length && remaining > 0; t++) {
      var take = Math.min(remaining, tiers[t][0]);
      monthly += take * tiers[t][1];
      remaining -= take;
    }

    var oneTimeEl = document.getElementById('pricing_one_time');
    var monthlyEl = document.getElementById('pricing_monthly');
    if (oneTimeEl) oneTimeEl.textContent = '€' + oneTime.toFixed(2);
    if (monthlyEl) monthlyEl.textContent = '€' + monthly.toFixed(2);
  }

  document.querySelectorAll('input[name^="unit_title"], input[name^="unit_rate"]').forEach(function (el) {
    el.addEventListener('input', calculatePricingPreview);
  });
  calculatePricingPreview();
});
