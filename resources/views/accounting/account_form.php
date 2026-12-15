<?php
/** Add financial account form. */
$old    = $old ?? [];
$errors = $errors ?? [];
$vals   = $old;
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

<form method="post" action="<?= e(route_url('accounting/accounts/store')) ?>" novalidate>
    <input type="hidden" name="_csrf" value="<?= e($_SESSION['_csrf'] ?? '') ?>">

    <div class="row g-3">
        <div class="col-md-8">
            <div class="card mb-3">
                <div class="card-header bg-transparent fw-semibold small"><i class="bi bi-wallet2 me-1"></i> Account Details</div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label">Account Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control" required maxlength="100"
                               value="<?= e((string)($vals['name'] ?? '')) ?>" placeholder="e.g. Savings Account">
                    </div>
                    <div class="row g-2">
                        <div class="col-md-6">
                            <label class="form-label">Type</label>
                            <select name="type" class="form-select">
                                <?php foreach (['cash','mobile_money','bank','other'] as $t): ?>
                                    <option value="<?= e($t) ?>" <?= ($vals['type'] ?? 'cash') === $t ? 'selected' : '' ?>>
                                        <?= e(ucwords(str_replace('_', ' ', $t))) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Account Number</label>
                            <input type="text" name="account_number" class="form-control" maxlength="60"
                                   value="<?= e((string)($vals['account_number'] ?? '')) ?>">
                        </div>
                    </div>
                    <div class="mb-0 mt-3">
                        <label class="form-label">Description</label>
                        <textarea name="description" class="form-control" rows="2" maxlength="255"
                                  placeholder="Optional note about this account"><?= e((string)($vals['description'] ?? '')) ?></textarea>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card mb-3">
                <div class="card-header bg-transparent fw-semibold small"><i class="bi bi-calculator me-1"></i> Opening Balance</div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label">Balance</label>
                        <div class="input-group">
                            <span class="input-group-text">¢</span>
                            <input type="number" name="opening_balance" class="form-control" step="0.01" min="0"
                                   value="<?= e((string)($vals['opening_balance'] ?? '0.00')) ?>">
                        </div>
                    </div>
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input" name="is_default" value="1" id="isDefault"
                               <?= !empty($vals['is_default']) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="isDefault">Set as default account</label>
                        <div class="form-text small">The default account is used by default when recording transactions.</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="d-flex gap-2">
        <button type="submit" class="btn btn-pharvio"><i class="bi bi-check-lg me-1"></i>Save Account</button>
        <a href="<?= e(route_url('accounting/accounts')) ?>" class="btn btn-outline-secondary">Cancel</a>
    </div>
</form>