<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;
use Pharvio\Services\AuditLogService;
use Pharvio\Services\PurchaseService;
use Pharvio\Services\SupplierService;
use PDOException;

/**
 * Supplier management (Phase 8).
 *
 * Permissions:
 *   view-suppliers   → list/show
 *   create-supplier  → create form/store
 *   edit-supplier    → edit form/update
 *   delete-supplier  → delete (soft; refused while purchase/batch history exists)
 */
final class SupplierController extends BaseController
{
    private const PER_PAGE = 10;

    public function index(): void
    {
        requirePermission('view-suppliers');

        $service = new SupplierService();
        $filters = [
            'q'      => trim((string) ($_GET['q'] ?? '')),
            'status' => (string) ($_GET['status'] ?? ''),
        ];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->list($filters, $page, self::PER_PAGE);

        $this->view('suppliers.index', [
            'title'      => 'Suppliers — ' . APP_NAME,
            'page'       => 'suppliers',
            'pageTitle'  => 'Suppliers',
            'suppliers'  => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
            'canCreate'  => Auth::hasPermission('create-supplier'),
            'canEdit'    => Auth::hasPermission('edit-supplier'),
            'canDelete'  => Auth::hasPermission('delete-supplier'),
        ]);
    }

    public function create(): void
    {
        requirePermission('create-supplier');

        $old = $_SESSION['_old'] ?? [];
        unset($_SESSION['_old']);

        $this->view('suppliers.create', [
            'title'      => 'Add Supplier — ' . APP_NAME,
            'page'       => 'suppliers',
            'pageTitle'  => 'Add Supplier',
            'breadcrumb' => [['Suppliers', 'suppliers'], ['Add Supplier']],
            'old'        => $old,
            'errors'     => flash_get('validation_errors', []),
        ]);
    }

    public function store(): void
    {
        requirePermission('create-supplier');
        $this->requireCsrf();

        $data = $this->collectData();
        $errors = $this->validate($data);

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = $data;
            $this->redirect('suppliers/create');
        }

        $service = new SupplierService();
        $id = $service->create($data);

        AuditLogService::log('create', 'suppliers', $id, 'Supplier created: ' . $data['name'], [], $data);
        flash_set('success', 'Supplier "' . $data['name'] . '" added.');
        $this->redirect('suppliers/' . $id);
    }

    public function show(int $id): void
    {
        requirePermission('view-suppliers');

        $service = new SupplierService();
        $supplier = $service->find($id);
        if ($supplier === null) {
            abort(404, 'Supplier not found.');
        }

        $purchaseService = new PurchaseService();
        $purchases = $purchaseService->list(['supplier_id' => $id], 1, 20);

        $this->view('suppliers.show', [
            'title'      => $supplier['name'] . ' — ' . APP_NAME,
            'page'       => 'suppliers',
            'pageTitle'  => $supplier['name'],
            'breadcrumb' => [['Suppliers', 'suppliers'], [$supplier['name']]],
            'supplier'   => $supplier,
            'purchases'  => $purchases['items'],
            'canEdit'    => Auth::hasPermission('edit-supplier'),
            'canDelete'  => Auth::hasPermission('delete-supplier'),
        ]);
    }

    public function edit(int $id): void
    {
        requirePermission('edit-supplier');

        $service = new SupplierService();
        $supplier = $service->find($id);
        if ($supplier === null) {
            abort(404, 'Supplier not found.');
        }

        $old = $_SESSION['_old'] ?? [];
        unset($_SESSION['_old']);

        $this->view('suppliers.edit', [
            'title'      => 'Edit ' . $supplier['name'] . ' — ' . APP_NAME,
            'page'       => 'suppliers',
            'pageTitle'  => 'Edit Supplier',
            'breadcrumb' => [['Suppliers', 'suppliers'], [$supplier['name'], 'suppliers/' . $id], ['Edit']],
            'supplier'   => $supplier,
            'old'        => $old,
            'errors'     => flash_get('validation_errors', []),
        ]);
    }

    public function update(int $id): void
    {
        requirePermission('edit-supplier');
        $this->requireCsrf();

        $service = new SupplierService();
        $supplier = $service->find($id);
        if ($supplier === null) {
            abort(404, 'Supplier not found.');
        }

        $data = $this->collectData();
        $errors = $this->validate($data);

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = $data;
            $this->redirect('suppliers/' . $id . '/edit');
        }

        try {
            $service->update($id, $data);
        } catch (PDOException $e) {
            error_log('Supplier update failed: ' . $e->getMessage());
            flash_set('error', 'The supplier could not be updated. Please try again.');
            $_SESSION['_old'] = $data;
            $this->redirect('suppliers/' . $id . '/edit');
        }

        AuditLogService::log('update', 'suppliers', $id, 'Supplier updated: ' . $data['name'], $supplier, $data);
        flash_set('success', 'Supplier "' . $data['name'] . '" updated.');
        $this->redirect('suppliers/' . $id);
    }

    public function delete(int $id): void
    {
        requirePermission('delete-supplier');
        $this->requireCsrf();

        $service = new SupplierService();
        $supplier = $service->find($id);
        if ($supplier === null) {
            abort(404, 'Supplier not found.');
        }

        if (!$service->delete($id)) {
            flash_set('error', 'Supplier "' . $supplier['name'] . '" cannot be deleted because it has purchase or batch history.');
            $this->redirect('suppliers/' . $id);
        }

        AuditLogService::log('delete', 'suppliers', $id, 'Supplier soft-deleted: ' . $supplier['name'], $supplier, []);
        flash_set('success', 'Supplier "' . $supplier['name'] . '" deleted.');
        $this->redirect('suppliers');
    }

    // --------------------------------------------------------------- helpers

    private function collectData(): array
    {
        return [
            'name'           => trim((string) ($_POST['name'] ?? '')),
            'contact_person' => trim((string) ($_POST['contact_person'] ?? '')),
            'email'          => trim((string) ($_POST['email'] ?? '')),
            'phone'          => trim((string) ($_POST['phone'] ?? '')),
            'address'        => trim((string) ($_POST['address'] ?? '')),
            'city'           => trim((string) ($_POST['city'] ?? '')),
            'region'         => trim((string) ($_POST['region'] ?? '')),
            'tax_id'         => trim((string) ($_POST['tax_id'] ?? '')),
            'notes'          => trim((string) ($_POST['notes'] ?? '')),
            'status'         => in_array($_POST['status'] ?? '', ['active', 'inactive'], true) ? $_POST['status'] : 'active',
        ];
    }

    private function validate(array $d): array
    {
        $errors = [];

        if ($d['name'] === '') {
            $errors[] = 'Supplier name is required.';
        } elseif (mb_strlen($d['name']) > 150) {
            $errors[] = 'Supplier name must be 150 characters or fewer.';
        }

        if (mb_strlen($d['contact_person']) > 120) {
            $errors[] = 'Contact person must be 120 characters or fewer.';
        }

        if ($d['email'] !== '') {
            if (mb_strlen($d['email']) > 150) {
                $errors[] = 'Email must be 150 characters or fewer.';
            } elseif (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Enter a valid email address.';
            }
        }

        if ($d['phone'] !== '' && mb_strlen($d['phone']) > 30) {
            $errors[] = 'Phone must be 30 characters or fewer.';
        }
        if (mb_strlen($d['address']) > 255) {
            $errors[] = 'Address must be 255 characters or fewer.';
        }
        if (mb_strlen($d['city']) > 100) {
            $errors[] = 'City must be 100 characters or fewer.';
        }
        if (mb_strlen($d['region']) > 100) {
            $errors[] = 'Region must be 100 characters or fewer.';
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
}