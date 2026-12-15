<?php
/** Customer list with search, status filter and outstanding balance. */
$customers = $customers ?? [];
$filters   = $filters ?? ['q' => '', 'status' => ''];
$canCreate = $canCreate ?? false;
$canEdit   = $canEdit ?? false;
$canDelete = $canDelete ?? false;

$typeLabels = [
    'retail'       => 'Retail',
    'wholesale'    => 'Wholesale',
    'institutional'=> 'Institutional',
    'walk_in'      => 'Walk-in',
];
?>
<div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
    <div>
        <span class="badge text-bg-pharvio"><?= (int)($pagination['total'] ?? 0) ?> customers</span>
    </div>
    <?php if ($canCreate): ?>
        <a class="btn btn-sm btn-pharvio" href="<?= e(route_url('customers/create')) ?>">
            <i class="bi bi-plus-lg me-1"></i>Add Customer
        </a>
    <?php endif; ?>
</div>

<div class="card mb-3">
    <div class="card-body py-3">
        <form method="get" action="<?= e(route_url('customers')) ?>" class="row g-2 align-items-end">
            <div class="col-md-5">
                <label class="form-label small fw-semibold">Search</label>
                <input type="text" name="q" value="<?= e($filters['q']) ?>" class="form-control form-control-sm"
                       placeholder="Name, phone or email">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold">Status</label>
                <select name="status" class="form-select form-select-sm">
                    <option value="">All statuses</option>
                    <option value="active" <?= $filters['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $filters['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                </select>
            </div>
            <div class="col-md-4 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-pharvio w-100">
                    <i class="bi bi-search me-1"></i>Search
                </button>
                <a href="<?= e(route_url('customers')) ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Customer</th>
                    <th>Contact</th>
                    <th class="text-center">Type</th>
                    <th class="text-end">Credit Limit</th>
                    <th class="text-end">Balance</th>
                    <th class="text-center">Status</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($customers === []): ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">No customers found.</td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($customers as $c): ?>
                    <?php $balance = (float) $c['balance']; ?>
                    <tr>
                        <td>
                            <a href="<?= e(route_url('customers/' . $c['id'])) ?>" class="fw-semibold text-decoration-none">
                                <?= e($c['name']) ?>
                            </a>
                            <?php if (!empty($c['address'])): ?>
                                <div class="text-muted small"><?= e($c['address']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="small">
                            <?php if (!empty($c['phone'])): ?>
                                <div><i class="bi bi-telephone me-1 text-muted"></i><?= e($c['phone']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($c['email'])): ?>
                                <div class="text-muted"><?= e($c['email']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="text-center small"><?= e($typeLabels[$c['customer_type']] ?? ucfirst($c['customer_type'])) ?></td>
                        <td class="text-end"><?= money($c['credit_limit']) ?></td>
                        <td class="text-end">
                            <span class="badge <?= $balance > 0 ? 'bg-warning text-dark' : 'bg-success' ?>"><?= money($balance) ?></span>
                        </td>
                        <td class="text-center">
                            <span class="badge <?= $c['status'] === 'active' ? 'bg-success' : 'bg-secondary' ?>">
                                <?= e(ucfirst($c['status'])) ?>
                            </span>
                        </td>
                        <td class="text-end text-nowrap">
                            <a href="<?= e(route_url('customers/' . $c['id'])) ?>" class="btn btn-sm btn-outline-secondary" title="View">
                                <i class="bi bi-eye"></i>
                            </a>
                            <?php if ($canEdit): ?>
                                <a href="<?= e(route_url('customers/' . $c['id'] . '/edit')) ?>" class="btn btn-sm btn-outline-primary" title="Edit">
                                    <i class="bi bi-pencil"></i>
                                </a>
                            <?php endif; ?>
                            <?php if ($canDelete): ?>
                                <form method="post" action="<?= e(route_url('customers/' . $c['id'] . '/delete')) ?>" class="d-inline form-delete">
                                    <input type="hidden" name="_csrf" value="<?= e($_SESSION['_csrf'] ?? '') ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete"
                                            data-confirm="Delete customer &quot;<?= e($c['name']) ?>&quot;? This cannot be undone.">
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
    <?php include VIEWS_PATH . '/partials/pagination.php'; ?>
</div>

<!-- Customer delete confirmation (reused by the form-delete handler). -->
<script src="<?= e(asset_url('js/customers.js')) ?>"></script>