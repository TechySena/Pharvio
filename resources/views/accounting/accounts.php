<?php
/** Financial accounts with balances; manager can deactivate unused non-default accounts. */
$accounts = $accounts ?? [];

$totalBalance = 0.0;
foreach ($accounts as $a) {
    $totalBalance += (float) $a['current_balance'];
}
?>
<div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
    <div>
        <span class="badge text-bg-pharvio"><?= count($accounts) ?> accounts</span>
        <span class="badge bg-warning-subtle text-warning-emphasis ms-1">Combined balance: <?= money($totalBalance) ?></span>
    </div>
    <a class="btn btn-sm btn-pharvio" href="<?= e(route_url('accounting/accounts/create')) ?>">
        <i class="bi bi-plus-lg me-1"></i>Add Account
    </a>
</div>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Account</th>
                    <th>Type</th>
                    <th class="text-end">Opening Balance</th>
                    <th class="text-end">Income</th>
                    <th class="text-end">Expenses</th>
                    <th class="text-end">Current Balance</th>
                    <th class="text-center">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($accounts === []): ?>
                    <tr><td colspan="7" class="text-center text-muted py-4">No financial accounts yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($accounts as $acc): ?>
                    <tr>
                        <td class="fw-semibold">
                            <?= e($acc['name']) ?>
                            <?php if ((int) $acc['is_default'] === 1): ?>
                                <span class="badge text-bg-pharvio ms-1">Default</span>
                            <?php endif; ?>
                            <?php if (!empty($acc['account_number'])): ?>
                                <div class="text-muted small"><?= e($acc['account_number']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="small"><?= e(ucwords(str_replace('_', ' ', $acc['type']))) ?></td>
                        <td class="text-end"><?= money($acc['opening_balance']) ?></td>
                        <td class="text-end text-success"><?= money($acc['income_total']) ?></td>
                        <td class="text-end text-danger"><?= money($acc['expense_total']) ?></td>
                        <td class="text-end fw-bold"><?= money($acc['current_balance']) ?></td>
                        <td class="text-center text-nowrap">
                            <?php if ((int) $acc['is_default'] === 1): ?>
                                <span class="text-muted small"><i class="bi bi-lock me-1"></i>Default</span>
                            <?php else: ?>
                                <form method="post" action="<?= e(route_url('accounting/accounts/' . $acc['id'] . '/delete')) ?>" class="d-inline form-delete">
                                    <input type="hidden" name="_csrf" value="<?= e($_SESSION['_csrf'] ?? '') ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Deactivate"
                                            data-confirm="Deactivate account &quot;<?= e($acc['name']) ?>&quot;? This hides it from future transactions.">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script src="<?= e(asset_url('js/customers.js')) ?>"></script>