/*
 * PHARVIO — Customers: destructive-form and payment confirmation.
 */
'use strict';

(function () {
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('form.form-delete, form.form-confirm').forEach(function (form) {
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