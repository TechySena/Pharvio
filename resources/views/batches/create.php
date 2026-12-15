<?php
/**
 * Create a new batch (stock-in movement).
 * Expects: $medicines, $suppliers, $old, $errors, $canCreate
 */
$canCreate = $canCreate ?? false;
$old       = $old ?? [];
$errors    = $errors ?? [];
?>
<?php if (!$canCreate): ?>
    <div class="alert alert-danger"><i class="bi bi-shield-exclamation me-2"></i>You do not have permission to create batches.</div>
    <?php return; ?>
<?php endif; ?>

<div class="card">
    <div class="card-body">
        <?php include VIEWS_PATH . '/batches/_form.php'; ?>
    </div>
</div>