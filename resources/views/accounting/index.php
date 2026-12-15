<?php
/** Accounting overview — P&L, balances and recent movements. */
$kpis       = $kpis ?? [];
$permissions = $permissions ?? ['income' => false, 'expenses' => false, 'accounts' => false];
$dateFrom   = $dateFrom ?? '';
$dateTo     = $dateTo ?? '';

$summaryRows = [
    'sales_revenue' => ['Sales revenue', $kpis['sales_revenue'] ?? 0, 'in'],
    'returns_total' => ['Returns / refunds', $kpis['returns_total'] ?? 0, 'out'],
    'net_sales'     => ['Net sales', $kpis['net_sales'] ?? 0, 'in'],
    'other_income'  => ['Other income', $kpis['other_income'] ?? 0, 'in'],
    'total_income'  => ['Total income', $kpis['total_income'] ?? 0, 'in'],
    'cogs'          => ['Cost of goods sold', $kpis['cogs'] ?? 0, 'out'],
    'gross_profit'  => ['Gross profit', $kpis['gross_profit'] ?? 0, 'neutral'],
    'op_expenses'   => ['Operating expenses', $kpis['op_expenses'] ?? 0, 'out'],
    'net_profit'    => ['Net profit (loss)', $kpis['net_profit'] ?? 0, 'neutral'],
];

$kpiCards = [
    ['Total income', $kpis['total_income'] ?? 0, 'text-success'],
    ['Net profit', $kpis['net_profit'] ?? 0, (float)($kpis['net_profit'] ?? 0) >= 0 ? 'text-success' : 'text-danger'],
    ['Accounts receivable', $kpis['ar'] ?? 0, 'text-warning'],
    ['Inventory value', $kpis['inventory'] ?? 0, 'text-primary'],
];
?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
    <div>
        <h4 class="mb-1">Financial Overview</h4>
        <span class="text-muted small">Income, expenses and balances at a glance.</span>
    </div>
    <div class="d-flex gap-2">
        <?php if ($permissions['income']): ?>
            <a class="btn btn-sm btn-outline-success" href="<?= e(route_url('accounting/income')) ?>"><i class="bi bi-receipt me-1"></i>Income</a>
        <?php endif; ?>
        <?php if ($permissions['expenses']): ?>
            <a class="btn btn-sm btn-outline-danger" href="<?= e(route_url('accounting/expenses')) ?>"><i class="bi bi-cart-x me-1"></i>Expenses</a>
        <?php endif; ?>
        <?php if ($permissions['accounts']): ?>
            <a class="btn btn-sm btn-pharvio" href="<?= e(route_url('accounting/accounts')) ?>"><i class="bi bi-wallet2 me-1"></i>Accounts</a>
        <?php endif; ?>
    </div>
</div>

<form method="get" action="<?= e(route_url('accounting')) ?>" class="card mb-4">
    <div class="card-body py-3">
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small fw-semibold">From</label>
                <input type="date" name="date_from" value="<?= e($dateFrom) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold">To</label>
                <input type="date" name="date_to" value="<?= e($dateTo) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-md-4 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-pharvio w-100"><i class="bi bi-funnel me-1"></i>Apply range</button>
                <a href="<?= e(route_url('accounting')) ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
            </div>
            <?php if ($dateFrom !== '' || $dateTo !== ''): ?>
                <div class="col-md-2 text-md-end"><span class="badge text-bg-pharvio">Filtered</span></div>
            <?php endif; ?>
        </div>
    </div>
</form>

<div class="row g-3 mb-4">
    <?php foreach ($kpiCards as [$label, $value, $class]): ?>
        <div class="col-6 col-md-3">
            <div class="card h-100">
                <div class="card-body py-3">
                    <div class="text-muted small fw-semibold"><?= e($label) ?></div>
                    <div class="fs-4 fw-bold <?= e($class) ?>"><?= money($value) ?></div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header bg-transparent fw-semibold"><i class="bi bi-bar-chart me-2"></i>Profit &amp; Loss</div>
            <div class="card-body py-2">
                <?php foreach ($summaryRows as $key => [$label, $value, $style]): ?>
                    <?php if ($key === 'gross_profit' || $key === 'net_profit'): ?>
                        <div class="row py-2 border-top fw-bold <?= $key === 'net_profit' ? 'fs-5' : '' ?>">
                            <div class="col-7"><?= e($label) ?></div>
                            <div class="col-5 text-end <?= (float) $value < 0 ? 'text-danger' : 'text-success' ?>"><?= money($value) ?></div>
                        </div>
                    <?php else: ?>
                        <div class="row py-1">
                            <div class="col-7 text-muted"><?= e($label) ?></div>
                            <div class="col-5 text-end"><?= money($value) ?></div>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header bg-transparent fw-semibold d-flex justify-content-between align-items-center">
                <span><i class="bi bi-safe me-2"></i>Account Balances</span>
                <?php if ($permissions['accounts']): ?>
                    <a href="<?= e(route_url('accounting/accounts')) ?>" class="btn btn-sm btn-outline-secondary">Manage</a>
                <?php endif; ?>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Account</th>
                            <th>Type</th>
                            <th class="text-end">Opening</th>
                            <th class="text-end">Current Balance</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($accounts === []): ?>
                            <tr><td colspan="4" class="text-center text-muted py-4">No financial accounts.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($accounts as $acc): ?>
                            <tr>
                                <td class="fw-semibold">
                                    <?= e($acc['name']) ?>
                                    <?php if ((int) $acc['is_default'] === 1): ?>
                                        <span class="badge text-bg-pharvio ms-1">Default</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small"><?= e(ucwords(str_replace('_', ' ', $acc['type']))) ?></td>
                                <td class="text-end"><?= money($acc['opening_balance']) ?></td>
                                <td class="text-end"><strong><?= money($acc['current_balance']) ?></strong></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="card mt-4">
    <div class="card-header bg-transparent fw-semibold"><i class="bi bi-arrow-left-right me-2"></i>Recent Movements</div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Reference</th>
                    <th>Method</th>
                    <th class="text-end">Amount</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($ledger === []): ?>
                    <tr><td colspan="5" class="text-center text-muted py-4">No movements recorded.</td></tr>
                <?php endif; ?>
                <?php foreach ($ledger as $mv): ?>
                    <tr>
                        <td class="small text-nowrap"><?= e(date('d M Y H:i', strtotime($mv['date']))) ?></td>
                        <td>
                            <span class="badge <?= $mv['direction'] === 'in' ? 'bg-success-subtle text-success-emphasis' : 'bg-danger-subtle text-danger-emphasis' ?>">
                                <?= e($mv['category']) ?>
                            </span>
                        </td>
                        <td class="small"><?= e($mv['reference'] ?? '—') ?></td>
                        <td class="small text-muted"><?= e(ucwords(str_replace('_', ' ', $mv['method']))) ?></td>
                        <td class="text-end fw-semibold text-nowrap <?= $mv['direction'] === 'in' ? 'text-success' : 'text-danger' ?>">
                            <?= $mv['direction'] === 'in' ? '+' : '−' ?><?= money(abs((float) $mv['amount'])) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>