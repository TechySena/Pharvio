<?php
/**
 * Edit an existing batch (metadata only — quantity changes via inventory).
 * Expects: $batch, $medicines, $suppliers, $old, $errors, $canEdit
 */
$canEdit = $canEdit ?? false;
$old     = $old ?? [];
$errors  = $errors ?? [];
?>
<?php if (!$canEdit): ?>
    <div class="alert alert-danger"><i class="bi bi-shield-exclamation me-2"></i>You do not have permission to edit batches.</div>
    <?php return; ?>
<?php endif; ?>

<?php if ($errors !== []): ?>
    <div class="alert alert-danger">
        <ul class="mb-0">
            <?php foreach ($errors as $error): ?>
                <li><?= e($error) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<div class="card">
    <div class="card-header bg-transparent fw-semibold">
        <i class="bi bi-pencil me-1"></i>Edit Batch — <?= e($batch['batch_number']) ?>
    </div>
    <div class="card-body">
        <?php include VIEWS_PATH . '/batches/_form.php'; ?>
    </div>
</div>