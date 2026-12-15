<?php
/** Income list with search, payment method and date filters. */
$items    = $items ?? [];
$filters  = $filters ?? ['q' => '', 'payment_method' => '', 'date_from' => '', 'date_to' => ''];
$canCreate = $canCreate ?? false;
?>
<div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
    <div>
        <span class="badge text-bg-pharvio"><?= (int)($pagination['total'] ?? 0) ?> income records</span>
    </div>
    <?php if ($canCreate): ?>
        <a class="btn btn-sm btn-pharvio" href="<?= e(route_url('accounting/income/create')) ?>">
            <i class="bi bi-plus-lg me-1"></i>Record Income
        </a>
    <?php endif; ?>
</div>

<div class="card mb-3">
    <div class="card-body py-3">
        <form method="get" action="<?= e(route_url('accounting/income')) ?>" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label small fw-semibold">Search</label>
                <input type="text" name="q" value="<?= e($filters['q']) ?>" class="form-control form-control-sm"
                       placeholder="Source, description or reference">
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold">Method</label>
                <select name="payment_method" class="form-select form-select-sm">
                    <option value="">All methods</option>
                    <?php foreach (['cash','mobile_money','card','bank_transfer','credit','other'] as $m): ?>
                        <option value="<?= e($m) ?>" <?= ($filters['payment_method'] ?? '') === $m ? 'selected' : '' ?>>
                            <?= e(ucwords(str_replace('_', ' ', $m))) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold">From</label>
                <input type="date" name="date_from" value="<?= e($filters['date_from']) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold">To</label>
                <input type="date" name="date_to" value="<?= e($filters['date_to']) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-pharvio w-100"><i class="bi bi-search me-1"></i>Search</button>
                <a href="<?= e(route_url('accounting/income')) ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Date</th>
                    <th>Source</th>
                    <th>Description</th>
                    <th>Account</th>
                    <th>Method</th>
                    <th class="text-end">Amount</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($items === []): ?>
                    <tr><td colspan="6" class="text-center text-muted py-4">No income recorded yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($items as $row): ?>
                    <?php $incomeDate = strtotime($row['income_date']); ?>
                    <tr>
                        <td class="small text-nowrap"><?= $incomeDate ? e(date('d M Y', $incomeDate)) : '—' ?></td>
                        <td class="fw-semibold"><?= e($row['source']) ?></td>
                        <td class="small text-muted"><?= e($row['description'] ?? '—') ?></td>
                        <td class="small"><?= e($row['account_name'] ?? '—') ?></td>
                        <td class="small text-muted"><?= e(ucwords(str_replace('_', ' ', $row['payment_method']))) ?></td>
                        <td class="text-end fw-semibold text-success text-nowrap"><?= money($row['amount']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php include VIEWS_PATH . '/partials/pagination.php'; ?>
</div>