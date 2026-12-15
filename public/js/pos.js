/*
 * PHARVIO (Phase 10) — Point of Sale behaviour:
 *   - product grid filtered by live search / barcode
 *   - cart management (add, quantity, remove, clear)
 *   - totals (subtotal, discount, change) computed live
 *   - JSON checkout via Pharvio.fetch with CSRF header
 */
'use strict';

(function () {
    document.addEventListener('DOMContentLoaded', function () {
        var grid       = document.getElementById('posGrid');
        var searchInput = document.getElementById('posSearch');
        var barcodeInput = document.getElementById('posBarcode');
        var cartBody   = document.getElementById('posCartBody');
        var form       = document.getElementById('posForm');
        var countEl    = document.getElementById('posResultCount');

        if (!grid || !cartBody || !form) return;

        var catalogue = window.PHARVIO_CATALOGUE || [];
        var cart = []; // {id, name, label, price, qty}

        /* ------------------------------------------------------------ search */

        function renderGrid() {
            var q = (searchInput.value || '').trim().toLowerCase();
            var filtered = catalogue.filter(function (m) {
                if (q === '') return true;
                return (m.name || '').toLowerCase().indexOf(q) !== -1 ||
                       (m.generic_name || '').toLowerCase().indexOf(q) !== -1 ||
                       (m.brand || '').toLowerCase().indexOf(q) !== -1 ||
                       (m.sku || '').toLowerCase().indexOf(q) !== -1 ||
                       String(m.id) === q;
            });

            countEl.textContent = String(filtered.length);

            var html = '';
            filtered.forEach(function (m) {
                var stock = m.stock_qty;
                var disabled = stock <= 0 ? 'disabled' : '';
                var stockBadge = stock <= 0
                    ? '<span class="badge text-bg-danger">Out of stock</span>'
                    : '<span class="badge text-bg-' + (stock <= 10 ? 'warning' : 'success') + '">' + stock + ' left</span>';
                html += '<div class="col-6 col-md-4 col-xl-3">' +
                    '<button type="button" class="btn btn-outline-secondary w-100 text-start h-100 pos-item" ' +
                    'data-id="' + m.id + '" data-name="' + Pharvio.escapeHtml(m.name) + '" ' +
                    'data-price="' + m.selling_price + '" ' + disabled + '>' +
                    '<div class="fw-semibold small">' + Pharvio.escapeHtml(m.name) + '</div>' +
                    '<div class="text-muted small">' + Pharvio.escapeHtml(m.strength || '') + ' ' +
                    Pharvio.escapeHtml(m.brand ? '· ' + m.brand : '') + '</div>' +
                    '<div class="mt-1 d-flex justify-content-between align-items-center">' +
                    '<span class="fw-bold text-primary">' + money(m.selling_price) + '</span> ' + stockBadge +
                    '</div></button></div>';
            });

            grid.innerHTML = html || '<div class="col-12 text-muted text-center py-4">No products match your search.</div>';
            bindGrid();
        }

        function bindGrid() {
            Array.prototype.forEach.call(grid.querySelectorAll('.pos-item'), function (btn) {
                btn.addEventListener('click', function () {
                    addToCart(parseInt(btn.dataset.id, 10), parseFloat(btn.dataset.price), btn.dataset.name, 1);
                });
            });
        }

        /* ------------------------------------------------------------- barcode */

        if (barcodeInput) {
            barcodeInput.addEventListener('keydown', function (e) {
                if (e.key !== 'Enter') return;
                e.preventDefault();
                var code = barcodeInput.value.trim().toLowerCase();
                if (code === '') return;

                // Try exact barcode match on catalogue first; else search id.
                var match = null;
                for (var i = 0; i < catalogue.length; i++) {
                    if (catalogue[i].id && String(catalogue[i].id) === code) { match = catalogue[i]; break; }
                }
                // No barcode field on the catalogue rows — fall back to the
                // current filtered grid's first item if unique enough.
                if (!match) {
                    var q = code;
                    var candidates = catalogue.filter(function (m) {
                        return (m.sku || '').toLowerCase() === code ||
                               String(m.id) === code;
                    });
                    if (candidates.length === 1) match = candidates[0];
                    else if (candidates.length === 0) {
                        searchInput.value = code;
                        renderGrid();
                        // Highlight error silently.
                        Pharvio.toast('Barcode not found: ' + e.target.value, 'warning');
                    }
                }

                if (match) {
                    addToCart(parseInt(match.id, 10), parseFloat(match.selling_price), match.name, 1);
                    Pharvio.toast(match.name + ' added to cart.', 'success');
                }
                e.target.value = '';
            });
        }

        /* ----------------------------------------------------------------- cart */

        function addToCart(id, price, name, qty) {
            var found = null;
            for (var i = 0; i < cart.length; i++) {
                if (cart[i].id === id) { found = cart[i]; break; }
            }
            if (found) {
                found.qty += qty;
            } else {
                cart.push({ id: id, name: name, price: price, qty: qty });
            }
            renderCart();
        }

        function renderCart() {
            var html = '';
            if (cart.length === 0) {
                html = '<tr><td colspan="5" class="text-muted text-center py-4">Cart is empty.<br><span class="small">Click a product or scan a barcode to add.</span></td></tr>';
            }
            cart.forEach(function (item, idx) {
                html += '<tr>' +
                    '<td><span class="small fw-semibold">' + Pharvio.escapeHtml(item.name) + '</span>' +
                    '<div class="small text-muted">' + money(item.price) + ' ea</div></td>' +
                    '<td><input type="number" class="form-control form-control-sm pos-qty" data-idx="' + idx + '" min="1" value="' + item.qty + '"></td>' +
                    '<td class="text-end fw-semibold">' + money(item.qty * item.price) + '</td>' +
                    '<td class="text-end text-muted">' + money(item.qty * item.price) + '</td>' +
                    '<td class="text-end"><button type="button" class="btn btn-sm btn-outline-danger pos-remove" data-idx="' + idx + '"><i class="bi bi-x-lg"></i></button></td>' +
                    '</tr>';
            });
            cartBody.innerHTML = html;

            Array.prototype.forEach.call(cartBody.querySelectorAll('.pos-qty'), function (input) {
                input.addEventListener('input', function () {
                    var idx = parseInt(input.dataset.idx, 10);
                    cart[idx].qty = Math.max(1, parseInt(input.value, 10) || 1);
                    renderCart();
                });
            });
            Array.prototype.forEach.call(cartBody.querySelectorAll('.pos-remove'), function (btn) {
                btn.addEventListener('click', function () {
                    cart.splice(parseInt(btn.dataset.idx, 10), 1);
                    renderCart();
                });
            });

            recomputeTotals();
        }

        /* ------------------------------------------------------------- totals */

        function recomputeTotals() {
            var subtotal = 0;
            cart.forEach(function (item) { subtotal += item.qty * item.price; });

            var discount = parseFloat(document.getElementById('posDiscount').value || 0);
            var total = Math.max(0, subtotal - (discount || 0));

            var paid = parseFloat(document.getElementById('posPaid').value || 0);
            var change = Math.max(0, paid - total);

            document.getElementById('posSubtotal').textContent = money(subtotal);
            document.getElementById('posTotal').textContent = money(total);
            document.getElementById('posChange').textContent = money(change);

            var btn = document.getElementById('posCheckoutBtn');
            if (btn) btn.disabled = cart.length === 0;
        }

        var discountInput = document.getElementById('posDiscount');
        var paidInput = document.getElementById('posPaid');
        var methodInput = document.getElementById('posMethod');
        var clearBtn = document.getElementById('posClear');

        if (discountInput) discountInput.addEventListener('input', recomputeTotals);
        if (paidInput) paidInput.addEventListener('input', recomputeTotals);
        if (methodInput) {
            methodInput.addEventListener('change', function () {
                // Credit defaults to zero paid; cash/tender defaults to full.
                if (methodInput.value === 'credit') {
                    paidInput.value = '0';
                } else {
                    paidInput.value = document.getElementById('posTotal').textContent.replace('¢', '');
                }
                recomputeTotals();
            });
        }
        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                cart = [];
                renderCart();
                Pharvio.toast('Cart cleared.', 'info');
            });
        }

        /* ----------------------------------------------------------- checkout */

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (cart.length === 0) {
                Pharvio.toast('Add at least one item before completing the sale.', 'warning');
                return;
            }

            var subtotal = 0;
            cart.forEach(function (item) { subtotal += item.qty * item.price; });
            var discount = parseFloat(discountInput.value || 0);
            var total = Math.max(0, subtotal - discount);
            var paid = parseFloat(paidInput.value || 0);
            var method = methodInput.value;

            if (method === 'credit' && !document.getElementById('posCustomer').value) {
                Pharvio.toast('Select a customer for a credit sale.', 'warning');
                return;
            }
            if (method !== 'credit' && paid < total) {
                if (!window.confirm('Amount paid (' + money(paid) + ') is less than the total (' + money(total) + '). This will create a partial sale. Continue?')) {
                    return;
                }
            }

            var items = cart.map(function (item) {
                return { medicine_id: item.id, quantity: item.qty, unit_price: String(item.price) };
            });

            var payload = {
                items: items,
                customer_id: parseInt(document.getElementById('posCustomer').value || 0, 10),
                payment_method: method,
                amount_paid: String(paid),
                discount: String(discount),
                tax: '0.00',
                notes: ''
            };

            var btn = document.getElementById('posCheckoutBtn');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Processing…';

            Pharvio.fetch(Pharvio.baseUrl + '/pos/checkout', {
                method: 'POST',
                body: payload
            }).then(function (data) {
                if (data && data.ok) {
                    Pharvio.toast(data.message, 'success');
                    setTimeout(function () { window.location.href = data.receipt || (Pharvio.baseUrl + '/sales'); }, 600);
                } else {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-bag-check me-1"></i>Complete Sale';
                    Pharvio.toast((data && data.message) || 'Sale could not be processed.', 'danger');
                }
            }).catch(function () {
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-bag-check me-1"></i>Complete Sale';
                Pharvio.toast('Network error — please try again.', 'danger');
            });
        });

        /* ------------------------------------------------------------- helpers */

        function money(n) {
            return '¢' + parseFloat(n || 0).toFixed(2);
        }

        searchInput.addEventListener('input', renderGrid);

        renderGrid();
        renderCart();
    });
})();