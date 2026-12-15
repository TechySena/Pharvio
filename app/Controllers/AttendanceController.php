<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;
use Pharvio\Services\AttendanceService;
use Pharvio\Services\AuditLogService;

/**
 * Attendance management (Phase 13).
 *
 * Permissions:
 *   view-attendance    → day view + report
 *   manage-attendance  → clock in / clock out / set status
 */
final class AttendanceController extends BaseController
{
    private const PER_PAGE = 20;

    public function index(): void
    {
        requirePermission('view-attendance');

        $service = new AttendanceService();

        $date = trim((string) ($_GET['date'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d');
        }

        $filters = [
            'date'       => $date,
            'date_from'  => $date,
            'date_to'    => $date,
            'employee_id'=> (int) ($_GET['employee_id'] ?? 0),
            'status'     => (string) ($_GET['status'] ?? ''),
        ];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->list($filters, $page, self::PER_PAGE);
        $isToday = $date === date('Y-m-d');

        $this->view('attendance.index', [
            'title'      => 'Attendance — ' . APP_NAME,
            'page'       => 'employees',
            'pageTitle'  => 'Attendance',
            'breadcrumb' => [['Employees', 'employees'], ['Attendance']],
            'date'       => $date,
            'isToday'    => $isToday,
            'rows'       => $service->day($date),
            'records'    => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
            'canManage'  => Auth::hasPermission('manage-attendance'),
            'canViewPayroll' => Auth::hasPermission('view-payroll'),
            'canViewEmployees' => Auth::hasPermission('view-employees'),
        ]);
    }

    public function clockIn(): void
    {
        requirePermission('manage-attendance');
        $this->requireCsrf();

        $employeeId = (int) ($_POST['employee_id'] ?? 0);
        $result = (new AttendanceService())->clockIn($employeeId);

        AuditLogService::log('clock_in', 'attendance', $employeeId, 'Clock in: ' . $this->employeeName($employeeId));

        if ($result['ok']) {
            flash_set('success', $result['message']);
        } else {
            flash_set('error', $result['message']);
        }
        $this->redirect('attendance');
    }

    public function clockOut(): void
    {
        requirePermission('manage-attendance');
        $this->requireCsrf();

        $employeeId = (int) ($_POST['employee_id'] ?? 0);
        $result = (new AttendanceService())->clockOut($employeeId);

        AuditLogService::log('clock_out', 'attendance', $employeeId, 'Clock out: ' . $this->employeeName($employeeId));

        if ($result['ok']) {
            flash_set('success', $result['message']);
        } else {
            flash_set('error', $result['message']);
        }
        $this->redirect('attendance');
    }

    public function manage(): void
    {
        requirePermission('manage-attendance');
        $this->requireCsrf();

        $attendance = new AttendanceService();
        $employeeId = (int) ($_POST['employee_id'] ?? 0);
        $date = trim((string) ($_POST['date'] ?? date('Y-m-d')));
        $status = (string) ($_POST['status'] ?? 'present');
        $notes = trim((string) ($_POST['notes'] ?? ''));

        $result = $attendance->manage($employeeId, $date, $status, $notes);

        AuditLogService::log('manage', 'attendance', $employeeId, 'Attendance set to ' . $status . ' on ' . $date . ' for ' . $this->employeeName($employeeId), [], ['status' => $status, 'notes' => $notes, 'date' => $date]);

        if ($result['ok']) {
            flash_set('success', $result['message']);
        } else {
            flash_set('error', $result['message']);
        }
        $this->redirect('attendance?date=' . urlencode($date));
    }

    public function report(): void
    {
        requirePermission('view-attendance');

        $attendance = new AttendanceService();
        $from = trim((string) ($_GET['from'] ?? ''));
        $to = trim((string) ($_GET['to'] ?? ''));
        $employeeId = (int) ($_GET['employee_id'] ?? 0);

        $report = $attendance->report([
            'date_from'   => $from,
            'date_to'     => $to,
            'employee_id' => $employeeId,
        ]);

        $this->view('attendance.report', [
            'title'      => 'Attendance Report — ' . APP_NAME,
            'page'       => 'employees',
            'pageTitle'  => 'Attendance Report',
            'breadcrumb' => [['Employees', 'employees'], ['Attendance', 'attendance'], ['Report']],
            'report'     => $report,
            'employees'  => $attendance->activeEmployees(),
            'filters'    => ['from' => $report['from'], 'to' => $report['to'], 'employee_id' => $employeeId],
            'canViewPayroll' => Auth::hasPermission('view-payroll'),
            'canViewEmployees' => Auth::hasPermission('view-employees'),
        ]);
    }

    // --------------------------------------------------------------- helpers

    private function requireCsrf(): void
    {
        $csrf = (string) ($_POST['_csrf'] ?? '');
        if (!hash_equals((string) ($_SESSION['_csrf'] ?? ''), $csrf)) {
            abort(403, 'Invalid or expired security token. Please go back and try again.');
        }
    }

    private function employeeName(int $employeeId): string
    {
        $stmt = \Pharvio\Core\Database::connection()->prepare(
            'SELECT name FROM employees WHERE id = ?'
        );
        $stmt->execute([$employeeId]);
        return (string) $stmt->fetchColumn();
    }
}