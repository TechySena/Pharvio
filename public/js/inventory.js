/*
 * PHARVIO (Phase 6) — Inventory adjust form behaviour:
 *   1. Medicine  → batch dependent dropdown (FEFO-ordered via /api/medicines/{id}/batches).
 *   2. Contextual warning box.
 *   3. Confirm dialog for deductions (stock out / damaged / expired).
 */
'use strict';

(function () {
    document.addEventListener('DOMContentLoaded', function () {
        const medicineEl  = document.getElementById('adjustMedicine');
        const batchEl     = document.getElementById('adjustBatch');
        const typeEl      = document.getElementById('adjustType');
        const quantityEl  = document.getElementById('adjustQuantity');
        const warningEl   = document.getElementById('adjustWarning');
        const warningText = document.getElementById('adjustWarningText');

        const csrf = function () {
            const meta = document.querySelector('meta[name="csrf-token"]');
            return meta ? meta.getAttribute('content') : '';
        };

        const setWarning = function (html) {
            if (!warningEl || !warningText) return;
            if (html) {
                warningText.innerHTML = html;
                warningEl.classList.remove('d-none');
            } else {
                warningEl.classList.add('d-none');
                warningText.textContent = '';
            }
        };

        const incomingTypes = ['adjustment_in'];

        const isIncoming = function () {
            return typeEl && incomingTypes.indexOf(typeEl.value) !== -1;
        };

        const resetBatches = function () {
            if (!batchEl) return;
            batchEl.innerHTML = '<option value="">' + (isIncoming()
                ? '— Auto (create new batch) —' : '— Auto (FEFO deduction) —') + '</option>';
            batchEl.disabled = false;
        };

        /* Loads in-stock, non-expired batches for the chosen medicine. */
        const loadBatches = function (medicineId) {
            setWarning('');
            if (!batchEl) return;
            batchEl.innerHTML = '';
            const empty = document.createElement('option');
            empty.value = '';
            empty.textContent = 'Loading…';
            batchEl.appendChild(empty);
            batchEl.disabled = true;

            if (!medicineId) {
                batchEl.innerHTML = '';
                const opt = document.createElement('option');
                opt.value = '';
                opt.textContent = '— Auto (FEFO deduction) —';
                batchEl.appendChild(opt);
                return;
            }

            fetch(Pharvio.baseUrl + '/api/medicines/' + encodeURIComponent(medicineId) + '/batches', {
                method: 'GET',
                headers: { 'Accept': 'application/json', 'X-CSRF-Token': csrf() },
                credentials: 'same-origin'
            })
                .then(function (r) {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    return r.json();
                })
                .then(function (payload) {
                    batchEl.innerHTML = '';
                    const opt = document.createElement('option');
                    opt.value = '';
                    opt.textContent = isIncoming() ? '— Auto (create new batch) —' : '— Auto (FEFO deduction) —';
                    batchEl.appendChild(opt);

                    (payload.data || []).forEach(function (b) {
                        const o = document.createElement('option');
                        o.value = b.id;
                        o.textContent = '#' + b.batch_number +
                            (b.expiry_date ? ' · exp ' + b.expiry_date : '') +
                            ' · ' + b.quantity + ' in stock';
                        batchEl.appendChild(o);
                    });
                    batchEl.disabled = false;
                })
                .catch(function () {
                    batchEl.innerHTML = '';
                    const opt = document.createElement('option');
                    opt.value = '';
                    opt.textContent = '— Auto (FEFO deduction) —';
                    batchEl.appendChild(opt);
                    batchEl.disabled = false;
                    setWarning('Could not load batches from the server. Still works using FEFO / auto.');
                });
        };

        const updateSideText = function () {
            if (!typeEl || !warningEl) return;
            const t = typeEl.value;
            if (!t) {
                setWarning('');
                return;
            }
            const label = typeEl.options[typeEl.selectedIndex]
                ? typeEl.options[typeEl.selectedIndex].text.trim() : t;

            if (isIncoming()) {
                setWarning('<i class="bi bi-plus-circle me-1"></i><strong>' + label +
                    '</strong> — select an existing batch to top up, or leave "Auto" to open a new batch.');
            } else {
                setWarning('<i class="bi bi-exclamation-triangle me-1"></i><strong>' + label +
                    '</strong> — quantities are deducted oldest-expiry-first (FEFO). Pick a specific batch to override.');
            }
        };

        const submitHandler = function (e) {
            if (isIncoming()) return;
            const qty = quantityEl ? parseInt(quantityEl.value || '0', 10) : 0;
            const label = typeEl && typeEl.options[typeEl.selectedIndex]
                ? typeEl.options[typeEl.selectedIndex].text.trim() : 'Stock deduction';
            if (!qty || qty < 1) {
                e.preventDefault();
                setWarning('Please enter a quantity greater than zero.');
                return;
            }
            if (!window.confirm(label + ' — remove ' + qty + ' unit(s) from stock. Continue?')) {
                e.preventDefault();
            }
        };

        if (medicineEl) medicineEl.addEventListener('change', function () {
            loadBatches(medicineEl.value);
        });
        if (typeEl) typeEl.addEventListener('change', function () {
            resetBatches();
            loadBatches(medicineEl ? medicineEl.value : '');
            updateSideText();
        });
        if (quantityEl) quantityEl.addEventListener('input', function () { setWarning(''); });

        const form = medicineEl ? medicineEl.form : null;
        if (form) form.addEventListener('submit', submitHandler);

        if (medicineEl && medicineEl.value) {
            loadBatches(medicineEl.value);
            updateSideText();
        } else {
            resetBatches();
        }
    });
})();