<?php
/** Batch detail with stock movement history. */
$batch     = $batch ?? [];
$movements = $movements ?? [];
$canEdit   = $canEdit ?? false;
$days      = (int) ($batch['days_left'] ?? 999);

$statusBadge = [
    'available'   => 'bg-success',
    'low'         => 'bg-warning text-dark',
    'depleted'    => 'bg-secondary',
    'expired'     => 'bg-danger',
    'disposed'    => 'bg-dark',
    'quarantined' => 'bg-info text-dark',
];

$typeLabel = [
    'opening_stock'  => ['Opening stock', 'bg-secondary'],
    'purchase'       => ['Purchase', 'bg-success'],
    'sale'           => ['Sale', 'bg-primary'],
    'sale_return'    => ['Sale return', 'bg-info text-dark'],
    'purchase_return'=> ['Purchase return', 'bg-warning text-dark'],
    'adjustment_in'  => ['Adjustment in', 'bg-success'],
    'adjustment_out' => ['Adjustment out', 'bg-danger'],
    'damaged'        => ['Damaged', 'bg-dark'],
    'expired'        => ['Expired', 'bg-danger'],
    'transfer_in'    => ['Transfer in', 'bg-info text-dark'],
    'transfer_out'   => ['Transfer out', 'bg-warning text-dark'],
];
?>
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <div class="d-flex align-items-center gap-2">
        <span class="badge <?= e($statusBadge[$batch['status']] ?? 'bg-secondary') ?>"><?= e(ucfirst($batch['status'])) ?></span>
        <?php if ($days < 0): ?>
            <span class="badge bg-danger">Expired <?= e(abs($days)) ?> day(s) ago</span>
        <?php elseif ($days <= 30): ?>
            <span class="badge bg-warning text-dark">Expires in <?= e($days) ?> day(s)</span>
        <?php else: ?>
            <span class="badge bg-success">Valid <?= e($days) ?> day(s)</span>
        <?php endif; ?>
    </div>
    <div class="d-flex gap-2">
        <?php if ($canEdit): ?>
            <a href="<?= e(route_url('batches/' . $batch['id'] . '/edit')) ?>" class="btn btn-sm btn-pharvio">
                <i class="bi bi-pencil me-1"></i>Edit
            </a>
        <?php endif; ?>
        <a href="<?= e(route_url('batches')) ?>" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Back to list
        </a>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card mb-3">
            <div class="card-header bg-transparent fw-semibold">
                <i class="bi bi-box-seam me-1"></i><?= e($batch['batch_number']) ?>
            </div>
            <div class="card-body table-responsive">
                <table class="table table-sm mb-0">
                    <tbody>
                        <tr><th class="text-muted fw-normal small" style="width:40%">Medicine</th>
                            <td>
                                <a href="<?= e(route_url('medicines/' . $batch['medicine_id'])) ?>" class="text-decoration-none">
                                    <?= e($batch['medicine_name']) ?>
                                </a>
                            </td></tr>
                        <tr><th class="text-muted fw-normal small">SKU</th><td><?= e($batch['sku']) ?: '—' ?></td></tr>
                        <tr><th class="text-muted fw-normal small">Supplier</th><td><?= e($batch['supplier_name']) ?: '—' ?></td></tr>
                        <tr><th class="text-muted fw-normal small">Expiry date</th><td><?= e($batch['expiry_date']) ?></td></tr>
                        <tr><th class="text-muted fw-normal small">Manufacturing date</th><td><?= e($batch['manufacturing_date']) ?: '—' ?></td></tr>
                        <tr><th class="text-muted fw-normal small">Quantity</th>
                            <td class="fw-semibold"><?= (int) $batch['quantity'] ?> (initial: <?= (int) $batch['initial_quantity'] ?>)</td></tr>
                        <tr><th class="text-muted fw-normal small">Cost price</th><td><?= money($batch['cost_price']) ?></td></tr>
                        <tr><th class="text-muted fw-normal small">Selling price</th><td><?= money($batch['selling_price']) ?></td></tr>
                        <?php if (!empty($batch['notes'])): ?>
                            <tr><th class="text-muted fw-normal small">Notes</th><td><?= e($batch['notes']) ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card">
            <div class="card-header bg-transparent fw-semibold">
                <i class="bi bi-arrow-left-right me-1"></i>Stock Movements
            </div>
            <?php if ($movements === []): ?>
                <div class="card-body text-muted small">No stock movements recorded for this batch.</div>
            <?php else: ?>
                <ul class="list-group list-group-flush">
                    <?php foreach ($movements as $mv): ?>
                        <?php $label = $typeLabel[$mv['movement_type']] ?? [$mv['movement_type'], 'bg-secondary']; ?>
                        <li class="list-group-item d-flex justify-content-between align-items-start gap-2">
                            <div>
                                <span class="badge <?= e($label[1]) ?>"><?= e($label[0]) ?></span>
                                <?php if ($mv['quantity'] < 0): ?>
                                    <span class="text-danger fw-semibold ms-1"><?= (int) $mv['quantity'] ?></span>
                                <?php else: ?>
                                    <span class="fw-semibold ms-1">+<?= (int) $mv['quantity'] ?></span>
                                <?php endif; ?>
                                <div class="text-muted small mt-1">
                                    <?= e($mv['created_at']) ?><?= $mv['user_name'] ? ' · ' . e($mv['user_name']) : '' ?>
                                </div>
                                <?php if ($mv['notes']): ?>
                                    <div class="small text-muted"><?= e($mv['notes']) ?></div>
                                <?php endif; ?>
                            </div>
                            <div class="text-end small text-muted text-nowrap">
                                <?= (int) $mv['previous_quantity'] ?> → <?= (int) $mv['new_quantity'] ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>
</div>