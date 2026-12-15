<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;
use Pharvio\Services\AuditLogService;
use Pharvio\Services\BatchService;
use PDOException;

/**
 * Medicine batch management (Phase 6).
 *
 * Batches group stock by lot/expiry so the system can apply
 * First-Expiry-First-Out (FEFO) when stock leaves inventory.
 *
 * Permissions:
 *   view-batches  → index/show
 *   create-batch  → create/store
 *   edit-batch    → edit/update
 */
final class BatchController extends BaseController
{
    private const PER_PAGE = 15;

    public function index(): void
    {
        requirePermission('view-batches');

        $service = new BatchService();
        $filters = [
            'q'           => trim((string) ($_GET['q'] ?? '')),
            'medicine_id' => (int) ($_GET['medicine_id'] ?? 0),
            'status'      => (string) ($_GET['status'] ?? ''),
            'expiry'      => (string) ($_GET['expiry'] ?? ''),
        ];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->list($filters, $page, self::PER_PAGE);

        $this->view('batches.index', [
            'title'      => 'Medicine Batches — ' . APP_NAME,
            'page'       => 'batches',
            'pageTitle'  => 'Medicine Batches',
            'batches'    => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
            'medicines'  => $service->activeMedicines(),
            'canCreate'  => Auth::hasPermission('create-batch'),
            'canEdit'    => Auth::hasPermission('edit-batch'),
            'success'    => flash_get('success'),
            'extraJs'    => '<script src="' . e(asset_url('js/inventory.js')) . '"></script>',
        ]);
    }

    public function create(): void
    {
        requirePermission('create-batch');

        $old = $_SESSION['_old'] ?? [];
        unset($_SESSION['_old']);

        $service = new BatchService();
        $this->view('batches.create', [
            'title'      => 'Add Batch — ' . APP_NAME,
            'page'       => 'batches',
            'pageTitle'  => 'Add Batch',
            'breadcrumb' => [['Batches', 'batches'], ['Add Batch']],
            'medicines'  => $service->activeMedicines(),
            'suppliers'  => $service->suppliers(),
            'old'        => $old,
            'errors'     => flash_get('validation_errors', []),
            'canCreate'  => Auth::hasPermission('create-batch'),
            'extraJs'    => '<script src="' . e(asset_url('js/inventory.js')) . '"></script>',
        ]);
    }

    public function store(): void
    {
        requirePermission('create-batch');
        $this->requireCsrf();

        $data = $this->collectData();
        $errors = $this->validate($data, true);

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = $data;
            $this->redirect('batches/create');
        }

        $service = new BatchService();
        try {
            $id = $service->create($data);
        } catch (PDOException $e) {
            flash_set('error', 'A batch with this number already exists for the selected medicine.');
            $_SESSION['_old'] = $data;
            $this->redirect('batches/create');
            return;
        }

        AuditLogService::log('create', 'medicine_batches', $id, 'Batch created: ' . $data['batch_number'], [], $data);
        flash_set('success', 'Batch "' . $data['batch_number'] . '" created and stock recorded.');
        $this->redirect('batches/' . $id);
    }

    public function show(int $id): void
    {
        requirePermission('view-batches');

        $service = new BatchService();
        $batch = $service->find($id);
        if ($batch === null) {
            abort(404, 'Batch not found.');
        }

        $this->view('batches.show', [
            'title'      => 'Batch ' . $batch['batch_number'] . ' — ' . APP_NAME,
            'page'       => 'batches',
            'pageTitle'  => 'Batch ' . $batch['batch_number'],
            'breadcrumb' => [['Batches', 'batches'], [$batch['medicine_name']], ['Batch ' . $batch['batch_number']]],
            'batch'      => $batch,
            'movements'  => $service->movements($id),
            'canEdit'    => Auth::hasPermission('edit-batch'),
        ]);
    }

    public function edit(int $id): void
    {
        requirePermission('edit-batch');

        $service = new BatchService();
        $batch = $service->find($id);
        if ($batch === null) {
            abort(404, 'Batch not found.');
        }

        $old = $_SESSION['_old'] ?? [];
        unset($_SESSION['_old']);

        $this->view('batches.edit', [
            'title'      => 'Edit Batch ' . $batch['batch_number'] . ' — ' . APP_NAME,
            'page'       => 'batches',
            'pageTitle'  => 'Edit Batch',
            'breadcrumb' => [['Batches', 'batches'], [$batch['medicine_name']], ['Batch ' . $batch['batch_number'], 'batches/' . $id], ['Edit']],
            'batch'      => $batch,
            'suppliers'  => $service->suppliers(),
            'old'        => $old,
            'errors'     => flash_get('validation_errors', []),
            'canEdit'    => Auth::hasPermission('edit-batch'),
        ]);
    }

    public function update(int $id): void
    {
        requirePermission('edit-batch');
        $this->requireCsrf();

        $service = new BatchService();
        $batch = $service->find($id);
        if ($batch === null) {
            abort(404, 'Batch not found.');
        }

        $data = $this->collectData();
        unset($data['quantity']); // quantity is only writable via stock adjustments.

        $errors = $this->validate($data, false, $batch);

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = $data;
            $this->redirect('batches/' . $id . '/edit');
        }

        try {
            $service->update($id, $data);
        } catch (PDOException $e) {
            flash_set('error', 'A batch with this number already exists for the selected medicine.');
            $_SESSION['_old'] = $data;
            $this->redirect('batches/' . $id . '/edit');
            return;
        }

        AuditLogService::log('update', 'medicine_batches', $id, 'Batch updated: ' . $data['batch_number'], $batch, $data);
        flash_set('success', 'Batch "' . $data['batch_number'] . '" updated.');
        $this->redirect('batches/' . $id . '/edit');
    }

    // --------------------------------------------------------------- helpers

    private function collectData(): array
    {
        return [
            'medicine_id'        => (int) ($_POST['medicine_id'] ?? 0),
            'supplier_id'        => (int) ($_POST['supplier_id'] ?? 0),
            'batch_number'       => trim((string) ($_POST['batch_number'] ?? '')),
            'manufacturing_date' => trim((string) ($_POST['manufacturing_date'] ?? '')),
            'expiry_date'        => trim((string) ($_POST['expiry_date'] ?? '')),
            'quantity'           => (int) ($_POST['quantity'] ?? 0),
            'cost_price'         => $this->decimal($_POST['cost_price'] ?? 0),
            'selling_price'      => $this->decimal($_POST['selling_price'] ?? 0),
            'notes'              => trim((string) ($_POST['notes'] ?? '')),
        ];
    }

    private function validate(array $d, bool $isCreate, ?array $batch = null): array
    {
        $errors = [];

        if ($d['medicine_id'] <= 0) {
            $errors[] = 'Select a medicine.';
        }

        if ($d['batch_number'] === '') {
            $errors[] = 'Batch number is required.';
        } elseif (mb_strlen($d['batch_number']) > 100) {
            $errors[] = 'Batch number must be 100 characters or fewer.';
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d['expiry_date']) || strtotime((string) $d['expiry_date']) === false) {
            $errors[] = 'A valid expiry date is required.';
        }

        if ($isCreate && (int) $d['quantity'] < 0) {
            $errors[] = 'Quantity must be zero or more.';
        }

        if (!empty($d['manufacturing_date'])
            && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d['manufacturing_date']) || strtotime((string) $d['manufacturing_date']) === false)) {
            $errors[] = 'Manufacturing date is not a valid date.';
        }

        if (!empty($d['manufacturing_date']) && !empty($d['expiry_date'])
            && strtotime((string) $d['manufacturing_date']) > strtotime((string) $d['expiry_date'])) {
            $errors[] = 'Manufacturing date cannot be after the expiry date.';
        }

        if ($isCreate && strtotime((string) $d['expiry_date']) < strtotime(date('Y-m-d'))) {
            $errors[] = 'Expiry date must not be in the past. Record already-expired stock with a stock adjustment instead.';
        }

        if ($d['cost_price'] === null || $d['cost_price'] < 0) {
            $errors[] = 'Cost price must be a valid non-negative number.';
        }
        if ($d['selling_price'] === null || $d['selling_price'] < 0) {
            $errors[] = 'Selling price must be a valid non-negative number.';
        }

        return $errors;
    }

    private function requireCsrf(): void
    {
        $csrf = (string) ($_POST['_csrf'] ?? '');
        if (!hash_equals((string) ($_SESSION['_csrf'] ?? ''), $csrf)) {
            abort(403, 'Invalid or expired security token. Please go back and try again.');
        }
    }

    private function decimal(mixed $value): ?string
    {
        if ($value === '' || $value === null) {
            return null;
        }
        $number = (float) $value;
        return number_format($number, 2, '.', '');
    }
}