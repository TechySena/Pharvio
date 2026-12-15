<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;
use Pharvio\Core\Router;
use Pharvio\Services\AuditLogService;
use Pharvio\Services\MedicineService;
use PDOException;

/**
 * Medicine catalogue — list, create, edit, show and soft-delete medicines
 * plus management of categories and units (Phase 5).
 *
 * Permissions:
 *   view-medicines    → list/show    (every logged-in pharmacy role)
 *   create-medicine   → create form/store
 *   edit-medicine     → edit form/update
 *   delete-medicine   → delete
 *   manage-categories → category CRUD
 *   manage-units      → unit CRUD
 */
final class MedicineController extends BaseController
{
    private const PER_PAGE = 10;

    public function index(): void
    {
        requirePermission('view-medicines');

        $service = new MedicineService();
        $filters = [
            'q'           => trim((string) ($_GET['q'] ?? '')),
            'category_id' => (int) ($_GET['category_id'] ?? 0),
            'status'      => (string) ($_GET['status'] ?? ''),
        ];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->list($filters, $page, self::PER_PAGE);

        $this->view('medicines.index', [
            'title'      => 'Medicines — ' . APP_NAME,
            'page'       => 'medicines',
            'pageTitle'  => 'Medicines',
            'medicines'  => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
            'categories' => $service->categories(),
            'canCreate'  => Auth::hasPermission('create-medicine'),
            'canEdit'    => Auth::hasPermission('edit-medicine'),
            'canDelete'  => Auth::hasPermission('delete-medicine'),
            'canManageCategories' => Auth::hasPermission('manage-categories'),
            'canManageUnits'      => Auth::hasPermission('manage-units'),
            'success'    => flash_get('success'),
            'extraJs'    => '<script src="' . e(asset_url('js/medicines.js')) . '"></script>',
        ]);
    }

    public function create(): void
    {
        requirePermission('create-medicine');

        $old = $_SESSION['_old'] ?? [];
        unset($_SESSION['_old']);

        $service = new MedicineService();
        $this->view('medicines.create', [
            'title'      => 'Add Medicine — ' . APP_NAME,
            'page'       => 'medicines',
            'pageTitle'  => 'Add Medicine',
            'breadcrumb' => [['Medicines', 'medicines'], ['Add Medicine']],
            'categories' => $service->categories(),
            'units'      => $service->units(),
            'old'        => $old,
            'errors'     => flash_get('validation_errors', []),
        ]);
    }

    public function store(): void
    {
        requirePermission('create-medicine');
        $this->requireCsrf();

        $data = $this->collectData();
        $errors = $this->validate($data);

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = $data;
            $this->redirect('medicines/create');
        }

        $service = new MedicineService();
        try {
            $id = $service->create($data);
        } catch (PDOException $e) {
            $this->handleSqlError($e, 'create');
            return;
        }

        AuditLogService::log('create', 'medicines', $id, 'Medicine created: ' . $data['name'], [], $data);
        flash_set('success', 'Medicine "' . $data['name'] . '" created successfully.');
        $this->redirect('medicines/' . $id . '/edit');
    }

    public function show(int $id): void
    {
        requirePermission('view-medicines');

        $service = new MedicineService();
        $medicine = $service->find($id);
        if ($medicine === null) {
            abort(404, 'Medicine not found.');
        }

        $this->view('medicines.show', [
            'title'      => $medicine['name'] . ' — ' . APP_NAME,
            'page'       => 'medicines',
            'pageTitle'  => $medicine['name'],
            'breadcrumb' => [['Medicines', 'medicines'], [$medicine['name']]],
            'medicine'   => $medicine,
            'canEdit'    => Auth::hasPermission('edit-medicine'),
            'canDelete'  => Auth::hasPermission('delete-medicine'),
        ]);
    }

    public function edit(int $id): void
    {
        requirePermission('edit-medicine');

        $service = new MedicineService();
        $medicine = $service->find($id);
        if ($medicine === null) {
            abort(404, 'Medicine not found.');
        }

        $old = $_SESSION['_old'] ?? [];
        unset($_SESSION['_old']);

        $this->view('medicines.edit', [
            'title'      => 'Edit ' . $medicine['name'] . ' — ' . APP_NAME,
            'page'       => 'medicines',
            'pageTitle'  => 'Edit Medicine',
            'breadcrumb' => [['Medicines', 'medicines'], [$medicine['name'], 'medicines/' . $id], ['Edit']],
            'medicine'   => $medicine,
            'categories' => $service->categories(),
            'units'      => $service->units(),
            'old'        => $old,
            'errors'     => flash_get('validation_errors', []),
        ]);
    }

    public function update(int $id): void
    {
        requirePermission('edit-medicine');
        $this->requireCsrf();

        $service = new MedicineService();
        $medicine = $service->find($id);
        if ($medicine === null) {
            abort(404, 'Medicine not found.');
        }

        $data = $this->collectData();
        $errors = $this->validate($data);

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = $data;
            $this->redirect('medicines/' . $id . '/edit');
        }

        try {
            $service->update($id, $data);
        } catch (PDOException $e) {
            $this->handleSqlError($e, 'update', $id);
            return;
        }

        AuditLogService::log('update', 'medicines', $id, 'Medicine updated: ' . $data['name'], $medicine, $data);
        flash_set('success', 'Medicine "' . $data['name'] . '" updated.');
        $this->redirect('medicines/' . $id . '/edit');
    }

    public function delete(int $id): void
    {
        requirePermission('delete-medicine');
        $this->requireCsrf();

        $service = new MedicineService();
        $medicine = $service->find($id);
        if ($medicine === null) {
            abort(404, 'Medicine not found.');
        }

        if (!$service->delete($id)) {
            flash_set('error', 'Medicine "' . $medicine['name'] . '" cannot be deleted because it has sales, purchases or batch history.');
            $this->redirect('medicines/' . $id . '/edit');
        }

        AuditLogService::log('delete', 'medicines', $id, 'Medicine soft-deleted: ' . $medicine['name'], $medicine, []);
        flash_set('success', 'Medicine "' . $medicine['name'] . '" deleted.');
        $this->redirect('medicines');
    }

    // ------------------------------------------------------------- categories

    public function categories(): void
    {
        requirePermission('manage-categories');

        $service = new MedicineService();
        $this->view('medicines.categories', [
            'title'      => 'Medicine Categories — ' . APP_NAME,
            'page'       => 'medicines',
            'pageTitle'  => 'Medicine Categories',
            'breadcrumb' => [['Medicines', 'medicines'], ['Categories']],
            'categories' => $service->categories(),
            'old'        => $_SESSION['_old'] ?? [],
            'errors'     => flash_get('validation_errors', []),
            'extraJs'    => '<script src="' . e(asset_url('js/medicines.js')) . '"></script>',
        ]);
        unset($_SESSION['_old']);
    }

    public function storeCategory(): void
    {
        requirePermission('manage-categories');
        $this->requireCsrf();

        $name = trim((string) ($_POST['name'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));

        $errors = [];
        if ($name === '') {
            $errors[] = 'Category name is required.';
        } elseif (mb_strlen($name) > 100) {
            $errors[] = 'Category name must be 100 characters or fewer.';
        }

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = ['name' => $name, 'description' => $description];
            $this->redirect('medicines/categories');
        }

        $service = new MedicineService();
        try {
            $id = $service->createCategory($name, $description);
        } catch (PDOException $e) {
            $errors = ['A category with this name already exists.'];
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = ['name' => $name, 'description' => $description];
            $this->redirect('medicines/categories');
            return;
        }

        AuditLogService::log('create', 'medicine_categories', $id, 'Category created: ' . $name, [], ['name' => $name]);
        flash_set('success', 'Category "' . $name . '" added.');
        $this->redirect('medicines/categories');
    }

    public function updateCategory(int $id): void
    {
        requirePermission('manage-categories');
        $this->requireCsrf();

        $name = trim((string) ($_POST['name'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));

        $errors = [];
        if ($name === '') {
            $errors[] = 'Category name is required.';
        }

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $this->redirect('medicines/categories');
        }

        $service = new MedicineService();
        try {
            $service->updateCategory($id, $name, $description);
        } catch (PDOException $e) {
            flash_set('error', 'A category with this name already exists.');
            $this->redirect('medicines/categories');
            return;
        }

        AuditLogService::log('update', 'medicine_categories', $id, 'Category updated: ' . $name);
        flash_set('success', 'Category updated.');
        $this->redirect('medicines/categories');
    }

    public function deleteCategory(int $id): void
    {
        requirePermission('manage-categories');
        $this->requireCsrf();

        $service = new MedicineService();
        if (!$service->deleteCategory($id)) {
            flash_set('error', 'This category is still used by one or more medicines.');
            $this->redirect('medicines/categories');
            return;
        }

        AuditLogService::log('delete', 'medicine_categories', $id, 'Category deleted');
        flash_set('success', 'Category deleted.');
        $this->redirect('medicines/categories');
    }

    // ------------------------------------------------------------------ units

    public function units(): void
    {
        requirePermission('manage-units');

        $service = new MedicineService();
        $this->view('medicines.units', [
            'title'      => 'Medicine Units — ' . APP_NAME,
            'page'       => 'medicines',
            'pageTitle'  => 'Medicine Units',
            'breadcrumb' => [['Medicines', 'medicines'], ['Units']],
            'units'      => $service->units(),
            'old'        => $_SESSION['_old'] ?? [],
            'errors'     => flash_get('validation_errors', []),
            'extraJs'    => '<script src="' . e(asset_url('js/medicines.js')) . '"></script>',
        ]);
        unset($_SESSION['_old']);
    }

    public function storeUnit(): void
    {
        requirePermission('manage-units');
        $this->requireCsrf();

        $name = trim((string) ($_POST['name'] ?? ''));
        $abbreviation = trim((string) ($_POST['abbreviation'] ?? ''));

        $errors = [];
        if ($name === '') {
            $errors[] = 'Unit name is required.';
        }
        if ($abbreviation === '') {
            $errors[] = 'Abbreviation is required.';
        }

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = ['name' => $name, 'abbreviation' => $abbreviation];
            $this->redirect('medicines/units');
        }

        $service = new MedicineService();
        try {
            $id = $service->createUnit($name, $abbreviation);
        } catch (PDOException $e) {
            flash_set('error', 'A unit with this name or abbreviation already exists.');
            $_SESSION['_old'] = ['name' => $name, 'abbreviation' => $abbreviation];
            $this->redirect('medicines/units');
            return;
        }

        AuditLogService::log('create', 'medicine_units', $id, 'Unit created: ' . $name, [], ['name' => $name, 'abbreviation' => $abbreviation]);
        flash_set('success', 'Unit "' . $name . '" added.');
        $this->redirect('medicines/units');
    }

    public function updateUnit(int $id): void
    {
        requirePermission('manage-units');
        $this->requireCsrf();

        $name = trim((string) ($_POST['name'] ?? ''));
        $abbreviation = trim((string) ($_POST['abbreviation'] ?? ''));

        $errors = [];
        if ($name === '') {
            $errors[] = 'Unit name is required.';
        }
        if ($abbreviation === '') {
            $errors[] = 'Abbreviation is required.';
        }

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $this->redirect('medicines/units');
        }

        $service = new MedicineService();
        try {
            $service->updateUnit($id, $name, $abbreviation);
        } catch (PDOException $e) {
            flash_set('error', 'A unit with this name or abbreviation already exists.');
            $this->redirect('medicines/units');
            return;
        }

        AuditLogService::log('update', 'medicine_units', $id, 'Unit updated: ' . $name);
        flash_set('success', 'Unit updated.');
        $this->redirect('medicines/units');
    }

    public function deleteUnit(int $id): void
    {
        requirePermission('manage-units');
        $this->requireCsrf();

        $service = new MedicineService();
        if (!$service->deleteUnit($id)) {
            flash_set('error', 'This unit is still used by one or more medicines.');
            $this->redirect('medicines/units');
            return;
        }

        AuditLogService::log('delete', 'medicine_units', $id, 'Unit deleted');
        flash_set('success', 'Unit deleted.');
        $this->redirect('medicines/units');
    }

    // --------------------------------------------------------------- helpers

    private function collectData(): array
    {
        return [
            'name'            => trim((string) ($_POST['name'] ?? '')),
            'generic_name'    => trim((string) ($_POST['generic_name'] ?? '')),
            'brand'           => trim((string) ($_POST['brand'] ?? '')),
            'category_id'     => (int) ($_POST['category_id'] ?? 0),
            'unit_id'         => (int) ($_POST['unit_id'] ?? 0),
            'dosage_form'     => trim((string) ($_POST['dosage_form'] ?? '')),
            'strength'        => trim((string) ($_POST['strength'] ?? '')),
            'barcode'         => trim((string) ($_POST['barcode'] ?? '')),
            'sku'             => trim((string) ($_POST['sku'] ?? '')),
            'description'     => trim((string) ($_POST['description'] ?? '')),
            'is_prescription' => isset($_POST['is_prescription']) ? 1 : 0,
            'reorder_level'   => (int) ($_POST['reorder_level'] ?? 10),
            'cost_price'      => $this->decimal($_POST['cost_price'] ?? 0),
            'selling_price'   => $this->decimal($_POST['selling_price'] ?? 0),
            'status'          => in_array($_POST['status'] ?? '', ['active', 'inactive', 'discontinued'], true) ? $_POST['status'] : 'active',
        ];
    }

    private function validate(array $d): array
    {
        $errors = [];

        if ($d['name'] === '') {
            $errors[] = 'Medicine name is required.';
        } elseif (mb_strlen($d['name']) > 150) {
            $errors[] = 'Medicine name must be 150 characters or fewer.';
        }

        if (mb_strlen($d['generic_name']) > 150) {
            $errors[] = 'Generic name must be 150 characters or fewer.';
        }
        if (mb_strlen($d['brand']) > 120) {
            $errors[] = 'Brand must be 120 characters or fewer.';
        }
        if (mb_strlen($d['strength']) > 60) {
            $errors[] = 'Strength must be 60 characters or fewer.';
        }
        if (mb_strlen($d['barcode']) > 100) {
            $errors[] = 'Barcode must be 100 characters or fewer.';
        }
        if (mb_strlen($d['sku']) > 80) {
            $errors[] = 'SKU must be 80 characters or fewer.';
        }

        if ($d['cost_price'] === null || $d['cost_price'] < 0) {
            $errors[] = 'Cost price must be a valid non-negative number.';
        }
        if ($d['selling_price'] === null || $d['selling_price'] < 0) {
            $errors[] = 'Selling price must be a valid non-negative number.';
        }
        if ($d['reorder_level'] < 0) {
            $errors[] = 'Reorder level must be a valid non-negative number.';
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

    private function handleSqlError(PDOException $e, string $action, ?int $id = null): void
    {
        $code = (string) $e->getCode();
        $message = 'Unexpected error saving the medicine.';

        if ($code === '23000') {
            if (str_contains($e->getMessage(), 'sku')) {
                $message = 'This SKU is already in use by another medicine.';
            } elseif (str_contains($e->getMessage(), 'barcode')) {
                $message = 'This barcode is already in use by another medicine.';
            } else {
                $message = 'A medicine with these identifiers already exists.';
            }
        } else {
            error_log('Medicine ' . $action . ' failed: ' . $e->getMessage());
        }

        flash_set('error', $message);
        $_SESSION['_old'] = $this->collectData();
        $this->redirect($id !== null ? 'medicines/' . $id . '/edit' : 'medicines/create');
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