<?php
/** Audit log viewer — read-only list of security & business events. */
$logs       = $logs ?? [];
$modules    = $modules ?? [];
$filters    = $filters ?? ['module' => '', 'action' => '', 'q' => '', 'user_id' => 0, 'date_from' => '', 'date_to' => ''];

$moduleIcons = [
    'auth' => 'bi-shield-lock', 'users' => 'bi-people', 'settings' => 'bi-gear',
    'sales' => 'bi-receipt', 'returns' => 'bi-arrow-return-left',
    'medicines' => 'bi-capsule-pill', 'medicine_categories' => 'bi-tags', 'medicine_units' => 'bi-rulers',
    'medicine_batches' => 'bi-box-seam', 'inventory' => 'bi-boxes',
    'suppliers' => 'bi-person-lines-fill', 'customers' => 'bi-people',
    'purchases' => 'bi-truck', 'employees' => 'bi-person-badge',
    'attendance' => 'bi-clock-history', 'payroll' => 'bi-cash-coin',
    'reports' => 'bi-bar-chart-line', 'accounts' => 'bi-wallet2', 'ai' => 'bi-stars',
];
?>
<div class="card mb-3">
    <div class="card-body py-3">
        <form method="get" action="<?= e(route_url('audit')) ?>" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small fw-semibold">Search</label>
                <input type="text" name="q" value="<?= e($filters['q']) ?>" class="form-control form-control-sm"
                       placeholder="Description, user or IP">
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold">Module</label>
                <select name="module" class="form-select form-select-sm">
                    <option value="">All modules</option>
                    <?php foreach ($modules as $mod): ?>
                        <option value="<?= e($mod) ?>" <?= $filters['module'] === $mod ? 'selected' : '' ?>><?= e($mod) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold">Action</label>
                <input type="text" name="action" value="<?= e($filters['action']) ?>" class="form-control form-control-sm"
                       placeholder="e.g. login, create">
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold">From</label>
                <input type="date" name="date_from" value="<?= e($filters['date_from']) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold">To</label>
                <input type="date" name="date_to" value="<?= e($filters['date_to']) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-md-1 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-pharvio w-100"><i class="bi bi-search"></i></button>
                <a href="<?= e(route_url('audit')) ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0">Activity trail</h5>
        <span class="badge text-bg-pharvio"><?= (int) ($pagination['total'] ?? 0) ?> entries</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th class="text-nowrap">When</th>
                    <th>User</th>
                    <th>Module</th>
                    <th>Action</th>
                    <th>Description</th>
                    <th class="text-center">IP</th>
                    <th class="text-end"></th>
                </tr>
            </thead>
            <tbody>
                <?php if ($logs === []): ?>
                    <tr><td colspan="7" class="text-center text-muted py-4">No audit entries match your filters.</td></tr>
                <?php endif; ?>
                <?php foreach ($logs as $log): ?>
                    <tr>
                        <td class="small text-nowrap"><?= e(date('d M Y H:i:s', strtotime((string) $log['created_at']))) ?></td>
                        <td class="small">
                            <?php if ($log['username']): ?>
                                <span class="fw-semibold"><?= e($log['username']) ?></span>
                                <div class="text-muted"><?= e($log['user_name'] ?? '') ?></div>
                            <?php else: ?>
                                <span class="text-muted">system</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <i class="bi <?= e($moduleIcons[$log['module']] ?? 'bi-journal-check') ?> me-1 text-muted"></i>
                            <?= e($log['module']) ?>
                        </td>
                        <td><span class="badge text-bg-light border text-uppercase"><?= e($log['action']) ?></span></td>
                        <td class="small"><?= e($log['description'] ?? '') ?></td>
                        <td class="small text-center text-muted"><?= e($log['ip_address'] ?? '—') ?></td>
                        <td class="text-end">
                            <a href="<?= e(route_url('audit/' . (int) $log['id'])) ?>" class="btn btn-sm btn-outline-secondary" title="Details">
                                <i class="bi bi-eye"></i>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php include VIEWS_PATH . '/partials/pagination.php'; ?>
    </div>
</div>