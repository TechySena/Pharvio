<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;
use Pharvio\Services\AuditLogService;
use Pharvio\Services\CustomerService;
use PDOException;

/**
 * Customer management (Phase 9).
 *
 * Permissions:
 *   view-customers    → list/show
 *   create-customer   → create form/store
 *   edit-customer     → edit form/update, record payments
 *   delete-customer   → delete (soft; refused while sales/payment history exists)
 */
final class CustomerController extends BaseController
{
    private const PER_PAGE = 10;

    public function index(): void
    {
        requirePermission('view-customers');

        $service = new CustomerService();
        $filters = [
            'q'      => trim((string) ($_GET['q'] ?? '')),
            'status' => (string) ($_GET['status'] ?? ''),
        ];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->list($filters, $page, self::PER_PAGE);

        $this->view('customers.index', [
            'title'      => 'Customers — ' . APP_NAME,
            'page'       => 'customers',
            'pageTitle'  => 'Customers',
            'customers'  => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
            'canCreate'  => Auth::hasPermission('create-customer'),
            'canEdit'    => Auth::hasPermission('edit-customer'),
            'canDelete'  => Auth::hasPermission('delete-customer'),
        ]);
    }

    public function create(): void
    {
        requirePermission('create-customer');

        $old = $_SESSION['_old'] ?? [];
        unset($_SESSION['_old']);

        $this->view('customers.create', [
            'title'      => 'Add Customer — ' . APP_NAME,
            'page'       => 'customers',
            'pageTitle'  => 'Add Customer',
            'breadcrumb' => [['Customers', 'customers'], ['Add Customer']],
            'old'        => $old,
            'errors'     => flash_get('validation_errors', []),
        ]);
    }

    public function store(): void
    {
        requirePermission('create-customer');
        $this->requireCsrf();

        $data = $this->collectData();
        $errors = $this->validate($data);

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = $data;
            $this->redirect('customers/create');
        }

        $service = new CustomerService();
        $id = $service->create($data);

        AuditLogService::log('create', 'customers', $id, 'Customer created: ' . $data['name'], [], $data);
        flash_set('success', 'Customer "' . $data['name'] . '" added.');
        $this->redirect('customers/' . $id);
    }

    public function show(int $id): void
    {
        requirePermission('view-customers');

        $service = new CustomerService();
        $customer = $service->find($id);
        if ($customer === null) {
            abort(404, 'Customer not found.');
        }

        $this->view('customers.show', [
            'title'      => $customer['name'] . ' — ' . APP_NAME,
            'page'       => 'customers',
            'pageTitle'  => $customer['name'],
            'breadcrumb' => [['Customers', 'customers'], [$customer['name']]],
            'customer'   => $customer,
            'sales'      => $service->sales($id),
            'payments'   => $service->payments($id),
            'canEdit'    => Auth::hasPermission('edit-customer'),
            'canDelete'  => Auth::hasPermission('delete-customer'),
        ]);
    }

    public function edit(int $id): void
    {
        requirePermission('edit-customer');

        $service = new CustomerService();
        $customer = $service->find($id);
        if ($customer === null) {
            abort(404, 'Customer not found.');
        }

        $old = $_SESSION['_old'] ?? [];
        unset($_SESSION['_old']);

        $this->view('customers.edit', [
            'title'      => 'Edit ' . $customer['name'] . ' — ' . APP_NAME,
            'page'       => 'customers',
            'pageTitle'  => 'Edit Customer',
            'breadcrumb' => [['Customers', 'customers'], [$customer['name'], 'customers/' . $id], ['Edit']],
            'customer'   => $customer,
            'old'        => $old,
            'errors'     => flash_get('validation_errors', []),
        ]);
    }

    public function update(int $id): void
    {
        requirePermission('edit-customer');
        $this->requireCsrf();

        $service = new CustomerService();
        $customer = $service->find($id);
        if ($customer === null) {
            abort(404, 'Customer not found.');
        }

        $data = $this->collectData();
        $errors = $this->validate($data);

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = $data;
            $this->redirect('customers/' . $id . '/edit');
        }

        try {
            $service->update($id, $data);
        } catch (PDOException $e) {
            error_log('Customer update failed: ' . $e->getMessage());
            flash_set('error', 'The customer could not be updated. Please try again.');
            $_SESSION['_old'] = $data;
            $this->redirect('customers/' . $id . '/edit');
        }

        AuditLogService::log('update', 'customers', $id, 'Customer updated: ' . $data['name'], $customer, $data);
        flash_set('success', 'Customer "' . $data['name'] . '" updated.');
        $this->redirect('customers/' . $id);
    }

    public function delete(int $id): void
    {
        requirePermission('delete-customer');
        $this->requireCsrf();

        $service = new CustomerService();
        $customer = $service->find($id);
        if ($customer === null) {
            abort(404, 'Customer not found.');
        }

        if (!$service->delete($id)) {
            flash_set('error', 'Customer "' . $customer['name'] . '" cannot be deleted because it has sales or payment history.');
            $this->redirect('customers/' . $id);
        }

        AuditLogService::log('delete', 'customers', $id, 'Customer soft-deleted: ' . $customer['name'], $customer, []);
        flash_set('success', 'Customer "' . $customer['name'] . '" deleted.');
        $this->redirect('customers');
    }

    public function pay(int $id): void
    {
        requirePermission('edit-customer');
        $this->requireCsrf();

        $service = new CustomerService();
        $customer = $service->find($id);
        if ($customer === null) {
            abort(404, 'Customer not found.');
        }

        $data = [
            'amount'         => (string) ($_POST['amount'] ?? '0'),
            'payment_method' => (string) ($_POST['payment_method'] ?? 'cash'),
            'reference'      => trim((string) ($_POST['reference'] ?? '')),
            'payment_date'   => trim((string) ($_POST['payment_date'] ?? date('Y-m-d'))),
            'notes'          => trim((string) ($_POST['notes'] ?? '')),
        ];

        $result = $service->recordPayment($id, $data);
        if ($result['ok']) {
            AuditLogService::log(
                'payment',
                'customers',
                $id,
                'Customer payment recorded',
                ['balance' => $customer['balance']],
                ['amount' => $data['amount'], 'method' => $data['payment_method'], 'balance' => $result['balance']]
            );
            flash_set('success', $result['message']);
        } else {
            flash_set('error', $result['message']);
        }
        $this->redirect('customers/' . $id);
    }

    // --------------------------------------------------------------- helpers

    private function collectData(): array
    {
        return [
            'name'          => trim((string) ($_POST['name'] ?? '')),
            'phone'         => trim((string) ($_POST['phone'] ?? '')),
            'email'         => trim((string) ($_POST['email'] ?? '')),
            'address'       => trim((string) ($_POST['address'] ?? '')),
            'date_of_birth' => trim((string) ($_POST['date_of_birth'] ?? '')),
            'customer_type' => in_array($_POST['customer_type'] ?? '', ['retail', 'wholesale', 'institutional', 'walk_in'], true)
                ? $_POST['customer_type']
                : 'walk_in',
            'credit_limit'  => (string) ($_POST['credit_limit'] ?? '0'),
            'status'        => in_array($_POST['status'] ?? '', ['active', 'inactive'], true) ? $_POST['status'] : 'active',
            'notes'         => trim((string) ($_POST['notes'] ?? '')),
        ];
    }

    private function validate(array $d): array
    {
        $errors = [];

        if ($d['name'] === '') {
            $errors[] = 'Customer name is required.';
        } elseif (mb_strlen($d['name']) > 150) {
            $errors[] = 'Customer name must be 150 characters or fewer.';
        }

        if ($d['phone'] !== '' && mb_strlen($d['phone']) > 30) {
            $errors[] = 'Phone must be 30 characters or fewer.';
        }

        if ($d['email'] !== '') {
            if (mb_strlen($d['email']) > 150) {
                $errors[] = 'Email must be 150 characters or fewer.';
            } elseif (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Enter a valid email address.';
            }
        }

        if (mb_strlen($d['address']) > 255) {
            $errors[] = 'Address must be 255 characters or fewer.';
        }

        if ($d['date_of_birth'] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d['date_of_birth'])) {
            $errors[] = 'Enter a valid date of birth.';
        }

        if (!is_numeric($d['credit_limit']) || (float) $d['credit_limit'] < 0) {
            $errors[] = 'Credit limit must be zero or a positive number.';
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