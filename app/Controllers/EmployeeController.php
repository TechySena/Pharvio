<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;
use Pharvio\Services\AuditLogService;
use Pharvio\Services\EmployeeService;
use PDOException;

/**
 * Employee management (Phase 13).
 *
 * Permissions:
 *   view-employees    → list/show
 *   create-employee   → create form/store
 *   edit-employee     → edit form/update
 *   delete-employee   → delete (soft; refused while attendance/payroll history exists)
 */
final class EmployeeController extends BaseController
{
    private const PER_PAGE = 10;

    public function index(): void
    {
        requirePermission('view-employees');

        $service = new EmployeeService();
        $filters = [
            'q'          => trim((string) ($_GET['q'] ?? '')),
            'department' => trim((string) ($_GET['department'] ?? '')),
            'status'     => (string) ($_GET['status'] ?? ''),
        ];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->list($filters, $page, self::PER_PAGE);

        $this->view('employees.index', [
            'title'      => 'Employees — ' . APP_NAME,
            'page'       => 'employees',
            'pageTitle'  => 'Employees',
            'employees'  => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
            'departments'=> $service->departments(),
            'canCreate'  => Auth::hasPermission('create-employee'),
            'canEdit'    => Auth::hasPermission('edit-employee'),
            'canDelete'  => Auth::hasPermission('delete-employee'),
            'canViewAttendance' => Auth::hasPermission('view-attendance'),
            'canViewPayroll'    => Auth::hasPermission('view-payroll'),
        ]);
    }

    public function create(): void
    {
        requirePermission('create-employee');

        $old = $_SESSION['_old'] ?? [];
        unset($_SESSION['_old']);

        $this->view('employees.create', [
            'title'      => 'Add Employee — ' . APP_NAME,
            'page'       => 'employees',
            'pageTitle'  => 'Add Employee',
            'breadcrumb' => [['Employees', 'employees'], ['Add Employee']],
            'old'        => $old,
            'nextCode'   => (new EmployeeService())->nextCode(),
            'errors'     => flash_get('validation_errors', []),
            'canViewAttendance' => Auth::hasPermission('view-attendance'),
            'canViewPayroll'    => Auth::hasPermission('view-payroll'),
        ]);
    }

    public function store(): void
    {
        requirePermission('create-employee');
        $this->requireCsrf();

        $data = $this->collectData();
        $errors = $this->validate($data);

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = $data;
            $this->redirect('employees/create');
        }

        $service = new EmployeeService();
        try {
            $id = $service->create($data);
        } catch (PDOException $e) {
            error_log('Employee create failed: ' . $e->getMessage());
            flash_set('error', 'The employee could not be created (duplicate employee code?).');
            $_SESSION['_old'] = $data;
            $this->redirect('employees/create');
        }

        $employee = $service->find($id);
        AuditLogService::log('create', 'employees', $id, 'Employee created: ' . $employee['name'], [], $data);
        flash_set('success', 'Employee "' . $employee['name'] . '" added.');
        $this->redirect('employees/' . $id);
    }

    public function show(int $id): void
    {
        requirePermission('view-employees');

        $service = new EmployeeService();
        $employee = $service->find($id);
        if ($employee === null) {
            abort(404, 'Employee not found.');
        }

        $this->view('employees.show', [
            'title'      => $employee['name'] . ' — ' . APP_NAME,
            'page'       => 'employees',
            'pageTitle'  => $employee['name'],
            'breadcrumb' => [['Employees', 'employees'], [$employee['name']]],
            'employee'   => $employee,
            'attendance' => $service->attendanceHistory($id),
            'payroll'    => $service->payrollHistory($id),
            'canEdit'    => Auth::hasPermission('edit-employee'),
            'canDelete'  => Auth::hasPermission('delete-employee'),
            'canViewAttendance' => Auth::hasPermission('view-attendance'),
            'canViewPayroll'    => Auth::hasPermission('view-payroll'),
        ]);
    }

    public function edit(int $id): void
    {
        requirePermission('edit-employee');

        $service = new EmployeeService();
        $employee = $service->find($id);
        if ($employee === null) {
            abort(404, 'Employee not found.');
        }

        $old = $_SESSION['_old'] ?? [];
        unset($_SESSION['_old']);

        $this->view('employees.edit', [
            'title'      => 'Edit ' . $employee['name'] . ' — ' . APP_NAME,
            'page'       => 'employees',
            'pageTitle'  => 'Edit Employee',
            'breadcrumb' => [['Employees', 'employees'], [$employee['name'], 'employees/' . $id], ['Edit']],
            'employee'   => $employee,
            'old'        => $old,
            'errors'     => flash_get('validation_errors', []),
            'canViewAttendance' => Auth::hasPermission('view-attendance'),
            'canViewPayroll'    => Auth::hasPermission('view-payroll'),
        ]);
    }

    public function update(int $id): void
    {
        requirePermission('edit-employee');
        $this->requireCsrf();

        $service = new EmployeeService();
        $employee = $service->find($id);
        if ($employee === null) {
            abort(404, 'Employee not found.');
        }

        $data = $this->collectData();
        $errors = $this->validate($data);

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = $data;
            $this->redirect('employees/' . $id . '/edit');
        }

        try {
            $service->update($id, $data);
        } catch (PDOException $e) {
            error_log('Employee update failed: ' . $e->getMessage());
            flash_set('error', 'The employee could not be updated (duplicate employee code?).');
            $_SESSION['_old'] = $data;
            $this->redirect('employees/' . $id . '/edit');
        }

        AuditLogService::log('update', 'employees', $id, 'Employee updated: ' . $data['name'], $employee, $data);
        flash_set('success', 'Employee "' . $data['name'] . '" updated.');
        $this->redirect('employees/' . $id);
    }

    public function delete(int $id): void
    {
        requirePermission('delete-employee');
        $this->requireCsrf();

        $service = new EmployeeService();
        $employee = $service->find($id);
        if ($employee === null) {
            abort(404, 'Employee not found.');
        }

        if (!$service->delete($id)) {
            flash_set('error', 'Employee "' . $employee['name'] . '" cannot be deleted because attendance or payroll records exist.');
            $this->redirect('employees/' . $id);
        }

        AuditLogService::log('delete', 'employees', $id, 'Employee soft-deleted: ' . $employee['name'], $employee, []);
        flash_set('success', 'Employee "' . $employee['name'] . '" deleted.');
        $this->redirect('employees');
    }

    // --------------------------------------------------------------- helpers

    private function collectData(): array
    {
        $code = trim((string) ($_POST['employee_code'] ?? ''));
        return [
            'employee_code'     => $code,
            'name'              => trim((string) ($_POST['name'] ?? '')),
            'phone'             => trim((string) ($_POST['phone'] ?? '')),
            'email'             => trim((string) ($_POST['email'] ?? '')),
            'address'           => trim((string) ($_POST['address'] ?? '')),
            'department'        => trim((string) ($_POST['department'] ?? '')),
            'position'          => trim((string) ($_POST['position'] ?? '')),
            'salary'            => (string) ($_POST['salary'] ?? '0'),
            'employment_status' => in_array($_POST['employment_status'] ?? '', \Pharvio\Services\EmployeeService::STATUSES, true)
                ? $_POST['employment_status']
                : 'active',
            'date_joined'       => trim((string) ($_POST['date_joined'] ?? '')),
        ];
    }

    private function validate(array $d): array
    {
        $errors = [];

        if ($d['name'] === '') {
            $errors[] = 'Employee name is required.';
        } elseif (mb_strlen($d['name']) > 150) {
            $errors[] = 'Employee name must be 150 characters or fewer.';
        }

        if ($d['employee_code'] !== '') {
            if (mb_strlen($d['employee_code']) > 30) {
                $errors[] = 'Employee code must be 30 characters or fewer.';
            } elseif (!preg_match('/^[A-Za-z0-9\-_]+$/', $d['employee_code'])) {
                $errors[] = 'Employee code may only contain letters, numbers, dashes and underscores.';
            }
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

        if (mb_strlen($d['department']) > 100) {
            $errors[] = 'Department must be 100 characters or fewer.';
        }

        if ($d['position'] === '') {
            $errors[] = 'Position is required.';
        } elseif (mb_strlen($d['position']) > 100) {
            $errors[] = 'Position must be 100 characters or fewer.';
        }

        if (!is_numeric($d['salary']) || (float) $d['salary'] < 0) {
            $errors[] = 'Salary must be zero or a positive number.';
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d['date_joined'])) {
            $errors[] = 'Enter a valid date joined.';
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