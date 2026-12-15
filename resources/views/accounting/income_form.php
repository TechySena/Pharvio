<?php
/** Record income form. */
$accounts = $accounts ?? [];
$old      = $old ?? [];
$errors   = $errors ?? [];
$vals     = $old;

$incomeDate = new DateTimeImmutable('today', new DateTimeZone('UTC'));
?>
<?php if ($errors !== []): ?>
    <div class="alert alert-danger">
        <i class="bi bi-exclamation-circle me-1"></i>
        <strong>Please fix the following:</strong>
        <ul class="mb-0 mt-1">
            <?php foreach ($errors as $err): ?>
                <li><?= e($err) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<form method="post" action="<?= e(route_url('accounting/income/store')) ?>" novalidate>
    <input type="hidden" name="_csrf" value="<?= e($_SESSION['_csrf'] ?? '') ?>">

    <div class="row g-3">
        <div class="col-md-8">
            <div class="card mb-3">
                <div class="card-header bg-transparent fw-semibold small"><i class="bi bi-receipt me-1"></i> Income Details</div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label">Source <span class="text-danger">*</span></label>
                        <input type="text" name="source" class="form-control" required maxlength="150"
                               value="<?= e((string)($vals['source'] ?? '')) ?>"
                               placeholder="e.g. Government supply, private donation, interest">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Description</label>
                        <textarea name="description" class="form-control" rows="3" maxlength="500"
                                  placeholder="Optional note about this income"><?= e((string)($vals['description'] ?? '')) ?></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Reference</label>
                        <input type="text" name="reference" class="form-control" maxlength="100"
                               value="<?= e((string)($vals['reference'] ?? '')) ?>" placeholder="Receipt / document number">
                    </div>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card mb-3">
                <div class="card-header bg-transparent fw-semibold small"><i class="bi bi-wallet2 me-1"></i> Amount</div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label">Income Date <span class="text-danger">*</span></label>
                        <input type="date" name="income_date" class="form-control" required
                               value="<?= e((string)($vals['income_date'] ?? $incomeDate->format('Y-m-d'))) ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Payment Method</label>
                        <select name="payment_method" class="form-select">
                            <?php foreach (['cash','mobile_money','card','bank_transfer','credit','other'] as $m): ?>
                                <option value="<?= e($m) ?>" <?= ($vals['payment_method'] ?? 'cash') === $m ? 'selected' : '' ?>>
                                    <?= e(ucwords(str_replace('_', ' ', $m))) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Account</label>
                        <select name="account_id" class="form-select">
                            <option value="">— Unassigned —</option>
                            <?php foreach ($accounts as $acc): ?>
                                <option value="<?= (int) $acc['id'] ?>" <?= (isset($vals['account_id']) && $vals['account_id'] !== '' && (int) $vals['account_id'] === (int) $acc['id']) ? 'selected' : '' ?>>
                                    <?= e($acc['name']) ?> (<?= e(ucfirst($acc['type'])) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-0">
                        <label class="form-label">Amount <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <span class="input-group-text">¢</span>
                            <input type="number" name="amount" class="form-control" step="0.01" min="0.01" required
                                   value="<?= e((string)($vals['amount'] ?? '')) ?>" placeholder="0.00">
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="d-flex gap-2">
        <button type="submit" class="btn btn-pharvio"><i class="bi bi-check-lg me-1"></i>Save Income</button>
        <a href="<?= e(route_url('accounting/income')) ?>" class="btn btn-outline-secondary">Cancel</a>
    </div>
</form>