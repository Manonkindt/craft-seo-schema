/* SEO & Schema.org – redirects & 404 pages */
(function () {
  'use strict';

  // Select all + enable bulk buttons
  document.querySelectorAll('form').forEach(function (form) {
    var all = form.querySelector('[data-seos-select-all]');
    var boxes = form.querySelectorAll('input[name="ids[]"]');
    var bulk = form.querySelectorAll('[data-seos-bulk]');
    if (!boxes.length) return;
    var refresh = function () {
      var any = Array.prototype.some.call(boxes, function (b) { return b.checked; });
      bulk.forEach(function (btn) { btn.disabled = !any; });
      if (all) all.checked = Array.prototype.every.call(boxes, function (b) { return b.checked; });
    };
    boxes.forEach(function (b) { b.addEventListener('change', refresh); });
    if (all) {
      all.addEventListener('change', function () {
        boxes.forEach(function (b) { b.checked = all.checked; });
        refresh();
      });
    }
    if (form.hasAttribute('data-confirm-delete')) {
      form.addEventListener('submit', function (e) {
        if (!window.confirm(Craft.t('seo-schema', 'Delete the selected redirects?'))) e.preventDefault();
      });
    }
  });

  // Confirm buttons
  document.querySelectorAll('[data-seos-confirm]').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      if (!window.confirm(btn.getAttribute('data-seos-confirm'))) e.preventDefault();
    });
  });

  // Toggle panels (import form)
  document.querySelectorAll('[data-seos-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var target = document.getElementById(btn.getAttribute('data-seos-toggle'));
      if (target) target.classList.toggle('hidden');
    });
  });
})();
