/*
 * PHARVIO — Medicines: delete confirmation + live search.
 */
'use strict';

(function () {
    document.addEventListener('DOMContentLoaded', function () {
        // Confirm destructive form submissions (delete medicine/category/unit).
        document.querySelectorAll('form.form-delete').forEach(function (form) {
            form.addEventListener('submit', function (e) {
                var btn = form.querySelector('button[data-confirm]');
                var message = btn ? btn.dataset.confirm : 'Are you sure? This action cannot be undone.';
                if (!window.confirm(message)) {
                    e.preventDefault();
                }
            });
        });
    });
})();