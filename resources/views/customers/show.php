<?php
/** Customer detail — contact info, balance, sales & payment history. */
$customer  = $customer ?? [];
$sales     = $sales ?? [];
$payments  = $payments ?? [];
$canEdit   = $canEdit ?? false;
$canDelete = $canDelete ?? false;

$typeLabels = [
    'retail'       => 'Retail',
    'wholesale'    => 'Wholesale',
    'institutional'=> 'Institutional',
    'walk_in'      => 'Walk-in',
];

$paymentMethodLabels = [
    'cash'         => 'Cash',
    'mobile_money' => 'Mobile Money',
    'card'         => 'Card',
    'bank_transfer'=> 'Bank Transfer',
];

$balance = (float) $customer['balance'];
?>
<div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
    <div>
        <span class="badge <?= $customer['status'] === 'active' ? 'bg-success' : 'bg-secondary' ?>">
            <?= e(ucfirst($customer['status'])) ?>
        </span>
        <span class="badge text-bg-light border ms-1"><?= e($typeLabels[$customer['customer_type']] ?? ucfirst($customer['customer_type'])) ?></span>
    </div>
    <div class="d-flex gap-2">
        <?php if ($canDelete): ?>
            <form method="post" action="<?= e(route_url('customers/' . $customer['id'] . '/delete')) ?>" class="d-inline form-delete">
                <input type="hidden" name="_csrf" value="<?= e($_SESSION['_csrf'] ?? '') ?>">
                <button type="submit" class="btn btn-sm btn-outline-danger"
                        data-confirm="Delete customer &quot;<?= e($customer['name']) ?>&quot;? This cannot be undone.">
                    <i class="bi bi-trash me-1"></i>Delete
                </button>
            </form>
        <?php endif; ?>
        <?php if ($canEdit): ?>
            <a class="btn btn-sm btn-pharvio" href="<?= e(route_url('customers/' . $customer['id'] . '/edit')) ?>">
                <i class="bi bi-pencil me-1"></i>Edit
            </a>
        <?php endif; ?>
        <a class="btn btn-sm btn-outline-secondary" href="<?= e(route_url('customers')) ?>">
            <i class="bi bi-arrow-left me-1"></i>Back
        </a>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card h-100">
            <div class="card-body">
                <h6 class="fw-semibold mb-3"><i class="bi bi-person me-1"></i><?= e($customer['name']) ?></h6>
                <ul class="list-unstyled small mb-0">
                    <?php if (!empty($customer['phone'])): ?>
                        <li class="mb-2"><i class="bi bi-telephone me-2 text-muted"></i><?= e($customer['phone']) ?></li>
                    <?php endif; ?>
                    <?php if (!empty($customer['email'])): ?>
                        <li class="mb-2"><i class="bi bi-envelope me-2 text-muted"></i><?= e($customer['email']) ?></li>
                    <?php endif; ?>
                    <?php if (!empty($customer['address'])): ?>
                        <li class="mb-2"><i class="bi bi-geo-alt me-2 text-muted"></i><?= e($customer['address']) ?></li>
                    <?php endif; ?>
                    <?php if (!empty($customer['date_of_birth'])): ?>
                        <li class="mb-2"><i class="bi bi-balloon me-2 text-muted"></i><?= e(date('d/m/Y', strtotime($customer['date_of_birth']))) ?></li>
                    <?php endif; ?>
                    <?php if (!empty($customer['created_at'])): ?>
                        <li class="text-muted"><i class="bi bi-calendar-plus me-2"></i>Since <?= e(date('d/m/Y', strtotime($customer['created_at']))) ?></li>
                    <?php endif; ?>
                </ul>
            </div>
        </div>
    </div>
    <div class="col-md-8">
        <div class="row g-3">
            <div class="col-sm-6 col-lg-3">
                <div class="card border-0 shadow-sm stat-card h-100">
                    <div class="card-body">
                        <div class="text-muted small">Outstanding Balance</div>
                        <div class="fs-4 fw-bold <?= $balance > 0 ? 'text-warning' : 'text-success' ?>"><?= money($balance) ?></div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <div class="card border-0 shadow-sm stat-card h-100">
                    <div class="card-body">
                        <div class="text-muted small">Credit Limit</div>
                        <div class="fs-4 fw-bold"><?= money($customer['credit_limit']) ?></div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <div class="card border-0 shadow-sm stat-card h-100">
                    <div class="card-body">
                        <div class="text-muted small">Credit Used</div>
                        <?php $limit = (float) $customer['credit_limit']; ?>
                        <div class="fs-4 fw-bold"><?= money(min($balance, max(0.0, $limit))) ?></div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <div class="card border-0 shadow-sm stat-card h-100">
                    <div class="card-body">
                        <div class="text-muted small">Payments Received</div>
                        <div class="fs-4 fw-bold text-success"><?= money($customer['payments_total']) ?></div>
                        <div class="small text-muted"><?= (int) $customer['payments_count'] ?> payments</div>
                    </div>
                </div>
            </div>
        </div>

        <?php if (!empty($customer['notes'])): ?>
            <div class="alert alert-light border mt-3 mb-0 small">
                <i class="bi bi-sticky me-1 text-muted"></i><?= e($customer['notes']) ?>
            </div>
        <?php endif; ?>

        <?php if ($canEdit && $balance > 0): ?>
            <div class="card mt-3">
                <div class="card-body">
                    <form method="post" action="<?= e(route_url('customers/' . $customer['id'] . '/pay')) ?>" class="row g-2 align-items-end form-confirm">
                        <input type="hidden" name="_csrf" value="<?= e($_SESSION['_csrf'] ?? '') ?>">
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Amount</label>
                            <div class="input-group input-group-sm">
                                <span class="input-group-text">¢</span>
                                <input type="number" name="amount" class="form-control" step="0.01" min="0.01"
                                       max="<?= e((string) $balance) ?>" value="<?= e((string) $balance) ?>" required>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Method</label>
                            <select name="payment_method" class="form-select form-select-sm">
                                <?php foreach ($paymentMethodLabels as $value => $label): ?>
                                    <option value="<?= e($value) ?>"><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Reference</label>
                            <input type="text" name="reference" class="form-control form-control-sm" maxlength="100"
                                   placeholder="e.g. MOMO receipt no.">
                        </div>
                        <div class="col-md-3 d-flex gap-2">
                            <button type="submit" class="btn btn-sm btn-pharvio w-100"
                                    data-confirm="Record a customer payment of the entered amount?">
                                <i class="bi bi-cash-coin me-1"></i>Record Payment
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header bg-transparent py-3">
        <div class="d-flex align-items-center justify-content-between">
            <span class="fw-semibold small"><i class="bi bi-receipt me-1"></i>Transaction History</span>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Details</th>
                    <th class="text-end">Amount</th>
                    <th class="text-end">Payment</th>
                    <th class="text-end">Balance</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $history = [];
                foreach ($sales as $s) {
                    $history[] = [
                        'date'    => $s['sale_date'],
                        'type'    => 'sale',
                        'label'   => 'Sale ' . $s['receipt_number'],
                        'detail'  => 'Payment: ' . ($s['payment_status'] ?? '') . ' · ' . $s['payment_method'],
                        'total'   => (float) $s['total'],
                        'paid'    => (float) $s['amount_paid'],
                    ];
                }
                foreach ($payments as $p) {
                    $history[] = [
                        'date'    => $p['payment_date'] . ' ' . substr((string) $p['created_at'], 11, 8),
                        'type'    => 'payment',
                        'label'   => 'Customer Payment',
                        'detail'  => $p['payment_method'] . (!empty($p['reference']) ? ' · Ref: ' . $p['reference'] : '') . (!empty($p['user_username']) ? ' · By ' . $p['user_username'] : ''),
                        'total'   => 0.0,
                        'paid'    => (float) $p['amount'],
                    ];
                }
                usort($history, static fn ($a, $b) => strcmp($b['date'], $a['date']));

                // Running balance as read top-down (newest first): each payment
                // shows the balance that existed before it was recorded; sales do
                // not move the running figure because their outstanding is already
                // part of the balance being walked backwards.
                $running = $balance;
                if ($history !== []):
                    foreach ($history as $row):
                        if ($row['type'] === 'payment') {
                            $running += $row['paid'];
                        }
                        ?>
                        <tr>
                            <td class="small text-nowrap"><?= e(date('d/m/Y H:i', strtotime($row['date']))) ?></td>
                            <td>
                                <?php if ($row['type'] === 'sale'): ?>
                                    <span class="badge bg-info text-dark">Sale</span>
                                <?php else: ?>
                                    <span class="badge bg-success">Payment</span>
                                <?php endif; ?>
                            </td>
                            <td class="small">
                                <span class="fw-semibold"><?= e($row['label']) ?></span>
                                <div class="text-muted"><?= e($row['detail']) ?></div>
                            </td>
                            <td class="text-end"><?= $row['total'] > 0 ? money((string) $row['total']) : '—' ?></td>
                            <td class="text-end text-success"><?= $row['paid'] > 0 ? money((string) $row['paid']) : '—' ?></td>
                            <td class="text-end fw-semibold"><?= money((string) $running) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="text-center text-muted py-4">No transactions for this customer yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script src="<?= e(asset_url('js/customers.js')) ?>"></script>