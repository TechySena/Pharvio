<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;
use Pharvio\Services\AuditLogService;
use Pharvio\Services\PayrollService;

/**
 * Payroll management (Phase 13).
 *
 * Permissions:
 *   view-payroll    → list/detail (read-only amounts)
 *   process-payroll → generate runs, edit amounts, mark paid, cancel
 */
final class PayrollController extends BaseController
{
    private const PER_PAGE = 10;

    public function index(): void
    {
        requirePermission('view-payroll');

        $filters = [
            'q'      => trim((string) ($_GET['q'] ?? '')),
            'status' => (string) ($_GET['status'] ?? ''),
            'month'  => trim((string) ($_GET['month'] ?? '')),
        ];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = (new PayrollService())->list($filters, $page, self::PER_PAGE);

        $this->view('payroll.index', [
            'title'      => 'Payroll — ' . APP_NAME,
            'page'       => 'employees',
            'pageTitle'  => 'Payroll',
            'breadcrumb' => [['Employees', 'employees'], ['Payroll']],
            'records'    => $result['items'],
            'pagination' => $result,
            'summary'    => $result['summary'],
            'filters'    => $filters,
            'canProcess' => Auth::hasPermission('process-payroll'),
            'canViewAttendance' => Auth::hasPermission('view-attendance'),
            'canViewEmployees'  => Auth::hasPermission('view-employees'),
        ]);
    }

    public function create(): void
    {
        requirePermission('process-payroll');

        $defaults = (new PayrollService())->generateDefaults();
        $old = $_SESSION['_old'] ?? [];
        unset($_SESSION['_old']);

        $this->view('payroll.create', [
            'title'       => 'Generate Payroll — ' . APP_NAME,
            'page'        => 'employees',
            'pageTitle'   => 'Generate Payroll',
            'breadcrumb'  => [['Employees', 'employees'], ['Payroll', 'payroll'], ['Generate']],
            'employees'   => $defaults['employees'],
            'periodStart' => $old['pay_period_start'] ?? $defaults['period_start'],
            'periodEnd'   => $old['pay_period_end'] ?? $defaults['period_end'],
            'errors'      => flash_get('validation_errors', []),
            'canViewAttendance' => Auth::hasPermission('view-attendance'),
            'canViewEmployees'  => Auth::hasPermission('view-employees'),
        ]);
    }

    public function generate(): void
    {
        requirePermission('process-payroll');
        $this->requireCsrf();

        $start = trim((string) ($_POST['pay_period_start'] ?? ''));
        $end = trim((string) ($_POST['pay_period_end'] ?? ''));

        $errors = [];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
            $errors[] = 'Enter valid payroll period dates.';
        } elseif ($start > $end) {
            $errors[] = 'The pay period start date cannot be after the end date.';
        }

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = ['pay_period_start' => $start, 'pay_period_end' => $end];
            $this->redirect('payroll/create');
        }

        $result = (new PayrollService())->generate($start, $end);

        if (!$result['ok']) {
            flash_set('error', $result['message']);
            $this->redirect('payroll/create');
        }

        AuditLogService::log('generate', 'payroll', null, "Payroll run generated for period $start → $end", [], ['count' => $result['count']]);
        flash_set('success', $result['message']);
        $this->redirect('payroll');
    }

    public function show(int $id): void
    {
        requirePermission('view-payroll');

        $record = (new PayrollService())->find($id);
        if ($record === null) {
            abort(404, 'Payroll record not found.');
        }

        $this->view('payroll.show', [
            'title'      => 'Payroll #' . $id . ' — ' . APP_NAME,
            'page'       => 'employees',
            'pageTitle'  => 'Payroll — ' . $record['employee_name'],
            'breadcrumb' => [['Employees', 'employees'], ['Payroll', 'payroll'], [$record['employee_name']]],
            'record'     => $record,
            'canProcess' => Auth::hasPermission('process-payroll'),
            'errors'     => flash_get('validation_errors', []),
            'canViewAttendance' => Auth::hasPermission('view-attendance'),
            'canViewEmployees'  => Auth::hasPermission('view-employees'),
        ]);
    }

    public function update(int $id): void
    {
        requirePermission('process-payroll');
        $this->requireCsrf();

        $service = new PayrollService();
        $record = $service->find($id);
        if ($record === null) {
            abort(404, 'Payroll record not found.');
        }

        $data = [
            'allowances'   => (string) ($_POST['allowances'] ?? '0'),
            'deductions'   => (string) ($_POST['deductions'] ?? '0'),
            'overtime_pay' => (string) ($_POST['overtime_pay'] ?? '0'),
            'notes'        => trim((string) ($_POST['notes'] ?? '')),
        ];

        $errors = [];
        foreach (['allowances', 'deductions', 'overtime_pay'] as $field) {
            if (!is_numeric($data[$field]) || (float) $data[$field] < 0) {
                $errors[] = ucfirst(str_replace('_', ' ', $field)) . ' must be zero or a positive number.';
            }
        }

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $this->redirect('payroll/' . $id);
        }

        if (!$service->update($id, $data)) {
            flash_set('error', 'This payroll record cannot be edited in its current status.');
            $this->redirect('payroll/' . $id);
        }

        $updated = $service->find($id);
        AuditLogService::log('update', 'payroll', $id, 'Payroll amounts updated', $record, $updated);
        flash_set('success', 'Payroll amounts updated. Net salary: ' . money($updated['net_salary']) . '.');
        $this->redirect('payroll/' . $id);
    }

    public function pay(int $id): void
    {
        requirePermission('process-payroll');
        $this->requireCsrf();

        $service = new PayrollService();
        $record = $service->find($id);
        if ($record === null) {
            abort(404, 'Payroll record not found.');
        }

        $data = [
            'payment_date'   => trim((string) ($_POST['payment_date'] ?? date('Y-m-d'))),
            'payment_method' => (string) ($_POST['payment_method'] ?? 'cash'),
        ];

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['payment_date'])) {
            $data['payment_date'] = date('Y-m-d');
        }

        if (!$service->pay($id, $data)) {
            flash_set('error', 'This payroll record cannot be marked paid in its current status.');
            $this->redirect('payroll/' . $id);
        }

        AuditLogService::log('pay', 'payroll', $id, 'Payroll marked paid', $record, $data);
        flash_set('success', 'Payroll marked as paid.');
        $this->redirect('payroll/' . $id);
    }

    public function cancel(int $id): void
    {
        requirePermission('process-payroll');
        $this->requireCsrf();

        $service = new PayrollService();
        $record = $service->find($id);
        if ($record === null) {
            abort(404, 'Payroll record not found.');
        }

        if (!$service->cancel($id)) {
            flash_set('error', 'Paid payroll records cannot be cancelled.');
            $this->redirect('payroll/' . $id);
        }

        AuditLogService::log('cancel', 'payroll', $id, 'Payroll cancelled', $record, []);
        flash_set('success', 'Payroll record cancelled.');
        $this->redirect('payroll/' . $id);
    }

    // --------------------------------------------------------------- helpers

    private function requireCsrf(): void
    {
        $csrf = (string) ($_POST['_csrf'] ?? '');
        if (!hash_equals((string) ($_SESSION['_csrf'] ?? ''), $csrf)) {
            abort(403, 'Invalid or expired security token. Please go back and try again.');
        }
    }
}