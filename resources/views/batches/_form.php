<?php
/**
 * Batch create/edit form partial.
 * Expects $medicines, $suppliers, $old, $errors, $batch (edit), $isEdit.
 */
$medicines = $medicines ?? [];
$suppliers = $suppliers ?? [];
$old       = $old ?? [];
$errors    = $errors ?? [];
$batch     = $batch ?? null;
$isEdit    = $batch !== null;

$v = function (string $key, mixed $default = '') use ($old, $batch): string {
    if (isset($old[$key])) {
        return (string) $old[$key];
    }
    if ($batch !== null && isset($batch[$key]) && $batch[$key] !== null) {
        return (string) $batch[$key];
    }
    return (string) $default;
};
?>
<?php if ($errors !== []): ?>
    <div class="alert alert-danger">
        <ul class="mb-0">
            <?php foreach ($errors as $error): ?>
                <li><?= e($error) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<form method="post"
      action="<?= e($isEdit ? route_url('batches/' . $batch['id'] . '/update') : route_url('batches/store')) ?>">
    <input type="hidden" name="_csrf" value="<?= e($_SESSION['_csrf'] ?? '') ?>">

    <div class="row g-3">
        <div class="col-md-4">
            <label class="form-label fw-semibold">Medicine <span class="text-danger">*</span></label>
            <?php if ($isEdit): ?>
                <input type="hidden" name="medicine_id" value="<?= (int) $batch['medicine_id'] ?>">
                <input type="text" class="form-control" value="<?= e($batch['medicine_name']) ?>" readonly>
            <?php else: ?>
                <select name="medicine_id" id="batchMedicine" class="form-select" required>
                    <option value="">— Select medicine —</option>
                    <?php foreach ($medicines as $m): ?>
                        <option value="<?= (int) $m['id'] ?>" <?= (int) $m['id'] === (int) $v('medicine_id') ? 'selected' : '' ?>>
                            <?= e($m['name']) ?><?= $m['strength'] !== '' ? ' (' . e($m['strength']) . ')' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
        </div>

        <div class="col-md-4">
            <label class="form-label fw-semibold">Batch number <span class="text-danger">*</span></label>
            <input type="text" name="batch_number" value="<?= e($v('batch_number')) ?>" maxlength="100"
                   class="form-control" placeholder="e.g. PAR-2026-A" required>
        </div>

        <div class="col-md-4">
            <label class="form-label fw-semibold">Supplier</label>
            <select name="supplier_id" class="form-select">
                <option value="0">— No supplier —</option>
                <?php foreach ($suppliers as $s): ?>
                    <option value="<?= (int) $s['id'] ?>" <?= (int) $s['id'] === (int) $v('supplier_id') ? 'selected' : '' ?>>
                        <?= e($s['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="col-md-3">
            <label class="form-label fw-semibold">Expiry date <span class="text-danger">*</span></label>
            <input type="date" name="expiry_date" value="<?= e($v('expiry_date')) ?>" class="form-control" required>
        </div>

        <div class="col-md-3">
            <label class="form-label fw-semibold">Manufacturing date</label>
            <input type="date" name="manufacturing_date" value="<?= e($v('manufacturing_date')) ?>" class="form-control">
        </div>

        <?php if (!$isEdit): ?>
            <div class="col-md-3">
                <label class="form-label fw-semibold">Initial quantity <span class="text-danger">*</span></label>
                <input type="number" name="quantity" value="<?= e($v('quantity', '0')) ?>" min="0" max="999999"
                       class="form-control" required>
                <div class="form-text">Recorded as an opening-stock movement.</div>
            </div>
        <?php else: ?>
            <div class="col-md-3">
                <label class="form-label fw-semibold">Current quantity</label>
                <input type="text" class="form-control" value="<?= (int) $batch['quantity'] ?>" readonly>
                <div class="form-text">Change quantities through inventory adjustments.</div>
            </div>
        <?php endif; ?>

        <div class="col-md-3">
            <label class="form-label fw-semibold">Cost price (GHS)</label>
            <input type="number" name="cost_price" value="<?= e($v('cost_price', '0')) ?>" min="0" step="0.01"
                   class="form-control">
        </div>

        <div class="col-md-3">
            <label class="form-label fw-semibold">Selling price (GHS)</label>
            <input type="number" name="selling_price" value="<?= e($v('selling_price', '0')) ?>" min="0" step="0.01"
                   class="form-control">
        </div>

        <div class="col-12">
            <label class="form-label fw-semibold">Notes</label>
            <textarea name="notes" class="form-control" rows="2" maxlength="255"
                      placeholder="Optional batch notes…"><?= e($v('notes')) ?></textarea>
        </div>
    </div>

    <div class="mt-4 d-flex gap-2">
        <button type="submit" class="btn btn-pharvio">
            <i class="bi bi-check-lg me-1"></i><?= $isEdit ? 'Update Batch' : 'Create Batch' ?>
        </button>
        <a href="<?= e(route_url($isEdit ? 'batches/' . $batch['id'] : 'batches')) ?>" class="btn btn-outline-secondary">Cancel</a>
    </div>
</form> 