<?php
/** Batch list with search, filters and pagination. */
$batches   = $batches ?? [];
$medicines = $medicines ?? [];
$filters   = $filters ?? ['q' => '', 'medicine_id' => 0, 'status' => '', 'expiry' => ''];
$canCreate = $canCreate ?? false;
$canEdit   = $canEdit ?? false;

function batchBadge(string $status): string
{
    return match ($status) {
        'available'   => 'bg-success',
        'low'         => 'bg-warning text-dark',
        'depleted'    => 'bg-secondary',
        'expired'     => 'bg-danger',
        'disposed'    => 'bg-dark',
        'quarantined' => 'bg-info text-dark',
        default       => 'bg-light text-dark',
    };
}
?>
<div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
    <div>
        <span class="badge text-bg-pharvio"><?= (int) ($pagination['total'] ?? 0) ?> batches</span>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-sm btn-outline-secondary" href="<?= e(route_url('inventory')) ?>">
            <i class="bi bi-boxes me-1"></i>Inventory
        </a>
        <a class="btn btn-sm btn-outline-secondary" href="<?= e(route_url('inventory/expiring')) ?>">
            <i class="bi bi-alarm me-1"></i>Expiring
        </a>
        <?php if ($canCreate): ?>
            <a class="btn btn-sm btn-pharvio" href="<?= e(route_url('batches/create')) ?>">
                <i class="bi bi-plus-lg me-1"></i>Add Batch
            </a>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-3">
    <div class="card-body py-3">
        <form method="get" action="<?= e(route_url('batches')) ?>" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label small fw-semibold">Search</label>
                <input type="text" name="q" value="<?= e($filters['q']) ?>" class="form-control form-control-sm"
                       placeholder="Batch number or medicine name">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold">Medicine</label>
                <select name="medicine_id" class="form-select form-select-sm">
                    <option value="0">All medicines</option>
                    <?php foreach ($medicines as $m): ?>
                        <option value="<?= (int) $m['id'] ?>" <?= (int) $m['id'] === (int) $filters['medicine_id'] ? 'selected' : '' ?>>
                            <?= e($m['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold">Status</label>
                <select name="status" class="form-select form-select-sm">
                    <option value="">All statuses</option>
                    <?php foreach (['available', 'low', 'depleted', 'expired', 'disposed', 'quarantined'] as $s): ?>
                        <option value="<?= e($s) ?>" <?= $filters['status'] === $s ? 'selected' : '' ?>><?= e(ucfirst($s)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-semibold">Expiry</label>
                <select name="expiry" class="form-select form-select-sm">
                    <option value="">Any expiry</option>
                    <option value="expired" <?= $filters['expiry'] === 'expired' ? 'selected' : '' ?>>Expired</option>
                    <option value="7"  <?= $filters['expiry'] === '7' ? 'selected' : '' ?>>Within 7 days</option>
                    <option value="30" <?= $filters['expiry'] === '30' ? 'selected' : '' ?>>Within 30 days</option>
                    <option value="60" <?= $filters['expiry'] === '60' ? 'selected' : '' ?>>Within 60 days</option>
                    <option value="90" <?= $filters['expiry'] === '90' ? 'selected' : '' ?>>Within 90 days</option>
                </select>
            </div>
            <div class="col-md-1 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-pharvio w-100">
                    <i class="bi bi-search"></i>
                </button>
                <a href="<?= e(route_url('batches')) ?>" class="btn btn-sm btn-outline-secondary" title="Reset">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Batch / Medicine</th>
                    <th>Supplier</th>
                    <th class="text-center">Expiry</th>
                    <th class="text-center">Days left</th>
                    <th class="text-end">Qty</th>
                    <th class="text-end">Cost</th>
                    <th class="text-end">Selling</th>
                    <th class="text-center">Status</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($batches === []): ?>
                    <tr>
                        <td colspan="9" class="text-center text-muted py-4">No batches found.</td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($batches as $b): ?>
                    <?php $days = (int) $b['days_left']; ?>
                    <tr>
                        <td>
                            <a href="<?= e(route_url('batches/' . $b['id'])) ?>" class="fw-semibold text-decoration-none">
                                <?= e($b['batch_number']) ?>
                            </a>
                            <div class="text-muted small"><?= e($b['medicine_name']) ?><?= !empty($b['strength']) ? ' — ' . e($b['strength']) : '' ?></div>
                        </td>
                        <td class="small"><?= $b['supplier_name'] ? e($b['supplier_name']) : '<span class="text-muted">—</span>' ?></td>
                        <td class="text-center small text-nowrap"><?= e($b['expiry_date']) ?></td>
                        <td class="text-center">
                            <?php if ($days < 0): ?>
                                <span class="badge bg-danger">expired</span>
                            <?php elseif ($days <= 30): ?>
                                <span class="badge bg-warning text-dark"><?= $days ?> days</span>
                            <?php else: ?>
                                <span class="text-muted small"><?= $days ?> days</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end fw-semibold"><?= (int) $b['quantity'] ?></td>
                        <td class="text-end small text-muted"><?= money($b['cost_price']) ?></td>
                        <td class="text-end small"><?= money($b['selling_price']) ?></td>
                        <td class="text-center">
                            <span class="badge <?= e(batchBadge($b['status'])) ?>"><?= e(ucfirst($b['status'])) ?></span>
                        </td>
                        <td class="text-end text-nowrap">
                            <a href="<?= e(route_url('batches/' . $b['id'])) ?>" class="btn btn-sm btn-outline-secondary" title="View">
                                <i class="bi bi-eye"></i>
                            </a>
                            <?php if ($canEdit): ?>
                                <a href="<?= e(route_url('batches/' . $b['id'] . '/edit')) ?>" class="btn btn-sm btn-outline-primary" title="Edit">
                                    <i class="bi bi-pencil"></i>
                                </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php include VIEWS_PATH . '/partials/pagination.php'; ?>
</div>