/*
 * PHARVIO (Phase 8) — Purchase behaviour:
 *   1. create page: dynamic medicine line items with line/grand totals.
 *   2. any purchase page: confirm dialog for receive / pay / cancel forms.
 */
'use strict';

(function () {
    document.addEventListener('DOMContentLoaded', function () {
        initLineEditor();
        initConfirmForms();
    });

    /* ------------------------------------------------------------------
     * Create-form line editor
     * ------------------------------------------------------------------ */
    function initLineEditor() {
        var table = document.getElementById('poLinesTable');
        if (!table) return;

        var body = document.getElementById('poLinesBody');
        var addBtn = document.getElementById('poAddLine');
        if (!body || !addBtn) return;

        var medicines = window.PHARVIO_MEDICINES || [];

        function medicineOptions() {
            var html = '<option value="">— Choose medicine —</option>';
            medicines.forEach(function (m) {
                html += '<option value="' + m.id + '"' +
                    ' data-selling="' + m.selling_price + '"' +
                    ' data-cost="' + m.cost_price + '">' +
                    Pharvio.escapeHtml(m.label) + '</option>';
            });
            return html;
        }

        // Rebuild the index counters for existing rows (keep POST array sane).
        function reindex() {
            Array.prototype.forEach.call(body.querySelectorAll('tr.po-row'), function (row, idx) {
                row.querySelectorAll('select, input').forEach(function (input) {
                    var name = input.getAttribute('name');
                    if (!name) return;
                    input.setAttribute('name', name.replace(/^items\[\d+\]/, 'items[' + idx + ']'));
                });
            });
        }

        function rowMarkup() {
            return '<tr class="po-row">' +
                '<td><select name="items[__IDX__][medicine_id]" class="form-select form-select-sm po-medicine" required>' +
                medicineOptions() + '</select></td>' +
                '<td><input type="text" name="items[__IDX__][batch_number]" class="form-control form-control-sm" placeholder="e.g. LOT-77"></td>' +
                '<td><input type="date" name="items[__IDX__][expiry_date]" class="form-control form-control-sm po-expiry"></td>' +
                '<td><input type="number" name="items[__IDX__][quantity]" min="1" class="form-control form-control-sm po-qty" value="1"></td>' +
                '<td><input type="number" name="items[__IDX__][cost_price]" step="0.01" min="0" class="form-control form-control-sm po-cost"></td>' +
                '<td><input type="number" name="items[__IDX__][selling_price]" step="0.01" min="0" class="form-control form-control-sm po-selling"></td>' +
                '<td class="text-end po-line-total fw-semibold small">¢0.00</td>' +
                '<td><button type="button" class="btn btn-sm btn-outline-danger po-remove" title="Remove line"><i class="bi bi-x-lg"></i></button></td>' +
                '</tr>';
        }

        var rowCounter = 0;

        function addRow() {
            var tmp = document.createElement('tbody');
            tmp.innerHTML = rowMarkup().replace('__IDX__', rowCounter++ + 1);
            var row = tmp.querySelector('tr');
            body.appendChild(row);
            reindex();
            bindRow(row);
            recomputeTotals();
        }

        function bindRow(row) {
            var med = row.querySelector('.po-medicine');
            var qty = row.querySelector('.po-qty');
            var cost = row.querySelector('.po-cost');
            var removeBtn = row.querySelector('.po-remove');

            if (med) {
                med.addEventListener('change', function () {
                    var opt = med.selectedOptions ? med.selectedOptions[0] : null;
                    if (opt && opt.dataset.cost !== undefined) {
                        if (cost && cost.value === '') cost.value = opt.dataset.cost;
                        var selling = row.querySelector('.po-selling');
                        if (selling && selling.value === '') selling.value = opt.dataset.selling;
                    }
                    recomputeTotals();
                });
            }
            if (qty) qty.addEventListener('input', recomputeTotals);
            if (cost) cost.addEventListener('input', recomputeTotals);
            if (removeBtn) {
                removeBtn.addEventListener('click', function () {
                    row.remove();
                    reindex();
                    recomputeTotals();
                });
            }
        }

        function money(n) {
            return parseFloat(n || 0);
        }

        function recomputeTotals() {
            var subtotal = 0;

            Array.prototype.forEach.call(body.querySelectorAll('tr.po-row'), function (row) {
                var qty = money(row.querySelector('.po-qty').value);
                var cost = money(row.querySelector('.po-cost').value);
                var line = qty * cost;

                var totalEl = row.querySelector('.po-line-total');
                if (totalEl) totalEl.textContent = '¢' + line.toFixed(2);

                subtotal += line;
            });

            var discountEl = document.getElementById('poDiscount');
            var taxEl = document.getElementById('poTax');
            var discount = money(discountEl ? discountEl.value : 0);
            var tax = money(taxEl ? taxEl.value : 0);

            var grand = subtotal - discount + tax;
            if (grand < 0) grand = 0;

            var subEl = document.getElementById('poSubtotal');
            var grandEl = document.getElementById('poGrandTotal');
            if (subEl) subEl.textContent = '¢' + subtotal.toFixed(2);
            if (grandEl) grandEl.textContent = '¢' + grand.toFixed(2);
        }

        var discountEl = document.getElementById('poDiscount');
        var taxEl = document.getElementById('poTax');
        var amountPaidEl = document.getElementById('poAmountPaid');
        var paymentMethodEl = document.getElementById('poPaymentMethod');

        if (discountEl) discountEl.addEventListener('input', recomputeTotals);
        if (taxEl) taxEl.addEventListener('input', recomputeTotals);
        if (paymentMethodEl && amountPaidEl) {
            paymentMethodEl.addEventListener('change', function () {
                // Credit orders default to $0 paid; cash/tender defaults to full.
                if (paymentMethodEl.value === 'credit') {
                    if (amountPaidEl.value === '' || parseFloat(amountPaidEl.value) > 0) amountPaidEl.value = '0';
                } else {
                    var grandEl = document.getElementById('poGrandTotal');
                    if (amountPaidEl.value === '' || parseFloat(amountPaidEl.value) === 0) {
                        amountPaidEl.value = grandEl ? grandEl.textContent.replace('¢', '') : '0';
                    }
                }
            });
        }

        // Submit guard: at least one valid line.
        var form = document.getElementById('purchaseForm');
        if (form) {
            form.addEventListener('submit', function (e) {
                var rows = body.querySelectorAll('tr.po-row');
                if (rows.length === 0) {
                    e.preventDefault();
                    Pharvio.toast('Add at least one medicine line before submitting.', 'warning');
                    return;
                }
                // Remove empty templates / rows without a medicine selected.
                var hasValid = false;
                Array.prototype.forEach.call(rows, function (row) {
                    var med = row.querySelector('.po-medicine');
                    if (med && med.value !== '') hasValid = true;
                });
                if (!hasValid) {
                    e.preventDefault();
                    Pharvio.toast('Choose a medicine for at least one line.', 'warning');
                }
            });
        }

        addBtn.addEventListener('click', addRow);

        // Repopulated rows (after a validation error) already exist in the DOM.
        Array.prototype.forEach.call(body.querySelectorAll('tr.po-row'), function (row) {
            bindRow(row);
        });
        if (body.querySelectorAll('tr.po-row').length === 0) {
            addRow();
        }
        recomputeTotals();
    }

    /* ------------------------------------------------------------------
     * Confirm dialog for receive / pay / cancel forms
     * ------------------------------------------------------------------ */
    function initConfirmForms() {
        document.querySelectorAll('form.form-confirm').forEach(function (form) {
            form.addEventListener('submit', function (e) {
                var btn = form.querySelector('button[data-confirm]');
                var message = btn ? btn.dataset.confirm : 'Are you sure? This action cannot be undone.';
                if (!window.confirm(message)) {
                    e.preventDefault();
                }
            });
        });
    }
})();