<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Database;
use PDO;

/**
 * Employee data layer (Phase 13).
 *
 * Handles employee CRUD (soft delete only — an employee with attendance or
 * payroll history must survive for payroll integrity), employee code
 * generation and the small dropdowns used by attendance & payroll modules.
 */
final class EmployeeService
{
    public const STATUSES = ['active', 'on_leave', 'terminated', 'resigned'];

    // ------------------------------------------------------------------ reads

    /**
     * Paginated employee list with search / department / status filters.
     *
     * @return array{items: array, total: int, page: int, per_page: int, pages: int}
     */
    public function list(array $filters = [], int $page = 1, int $perPage = 10): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $where = ['e.deleted_at IS NULL'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(e.name LIKE ? OR e.employee_code LIKE ? OR e.phone LIKE ? OR e.email LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like);
        }

        $department = trim((string) ($filters['department'] ?? ''));
        if ($department !== '') {
            $where[] = 'e.department = ?';
            $params[] = $department;
        }

        $status = (string) ($filters['status'] ?? '');
        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $where[] = 'e.employment_status = ?';
            $params[] = $status;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM employees e WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            "SELECT e.*,
                    COALESCE(a.attendance_days, 0)  AS attendance_days,
                    COALESCE(p.payroll_count, 0)     AS payroll_count,
                    COALESCE(p.last_paid, '')        AS last_paid
               FROM employees e
               LEFT JOIN (
                    SELECT employee_id,
                           COUNT(*) AS attendance_days
                      FROM attendance
                     GROUP BY employee_id
               ) a ON a.employee_id = e.id
               LEFT JOIN (
                    SELECT employee_id,
                           COUNT(*) AS payroll_count,
                           MAX(payment_date) AS last_paid
                      FROM payroll
                     WHERE status = 'paid'
                     GROUP BY employee_id
               ) p ON p.employee_id = e.id
              WHERE $whereSql
              ORDER BY e.employment_status ASC, e.name ASC
              LIMIT ? OFFSET ?"
        );
        $offset = ($page - 1) * $perPage;
        $stmt->execute(array_merge($params, [$perPage, $offset]));

        return [
            'items'    => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'pages'    => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /**
     * A single non-deleted employee.
     */
    public function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT * FROM employees WHERE id = ? AND deleted_at IS NULL LIMIT 1'
        );
        $stmt->execute([$id]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);
        return $employee === false ? null : $employee;
    }

    /**
     * Distinct non-empty departments (for the filter dropdown).
     */
    public function departments(): array
    {
        $rows = Database::connection()->query(
            "SELECT DISTINCT department AS name
               FROM employees
              WHERE deleted_at IS NULL AND department IS NOT NULL AND department <> ''
              ORDER BY department ASC"
        )->fetchAll(PDO::FETCH_COLUMN);
        return $rows;
    }

    /**
     * Active employees for attendance / payroll dropdowns.
     */
    public function activeOptions(): array
    {
        return Database::connection()->query(
            "SELECT id, employee_code, name, position, salary
               FROM employees
              WHERE deleted_at IS NULL AND employment_status = 'active'
              ORDER BY name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Recent attendance history for an employee (newest first).
     */
    public function attendanceHistory(int $id, int $limit = 50): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, date, clock_in, clock_out, hours_worked, status, notes
               FROM attendance
              WHERE employee_id = ?
              ORDER BY date DESC, id DESC
              LIMIT ' . max(1, min(200, $limit))
        );
        $stmt->execute([$id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Recent payroll history for an employee (newest first).
     */
    public function payrollHistory(int $id, int $limit = 50): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, pay_period_start, pay_period_end, basic_salary, allowances,
                    deductions, overtime_pay, net_salary, payment_date,
                    payment_method, status, notes
               FROM payroll
              WHERE employee_id = ?
              ORDER BY pay_period_start DESC, pay_period_end DESC, id DESC
              LIMIT ' . max(1, min(200, $limit))
        );
        $stmt->execute([$id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ----------------------------------------------------------------- writes

    /**
     * Create an employee. A blank employee_code is auto-generated (EMP-XXX).
     * Returns the new employee id.
     */
    public function create(array $data): int
    {
        $code = trim((string) ($data['employee_code'] ?? ''));
        if ($code === '') {
            $code = $this->nextCode();
        }

        $stmt = Database::connection()->prepare(
            "INSERT INTO employees
                (employee_code, name, phone, email, address, department, position,
                 salary, employment_status, date_joined)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $code,
            $data['name'],
            $this->nullable($data['phone'] ?? null),
            $this->nullable($data['email'] ?? null),
            $this->nullable($data['address'] ?? null),
            $this->nullable($data['department'] ?? null),
            $data['position'],
            number_format((float) ($data['salary'] ?? 0), 2, '.', ''),
            $data['employment_status'] ?? 'active',
            $data['date_joined'],
        ]);

        return (int) Database::connection()->lastInsertId();
    }

    public function update(int $id, array $data): void
    {
        $stmt = Database::connection()->prepare(
            "UPDATE employees SET
                employee_code = ?, name = ?, phone = ?, email = ?, address = ?,
                department = ?, position = ?, salary = ?, employment_status = ?,
                date_joined = ?
              WHERE id = ? AND deleted_at IS NULL"
        );
        $stmt->execute([
            $data['employee_code'],
            $data['name'],
            $this->nullable($data['phone'] ?? null),
            $this->nullable($data['email'] ?? null),
            $this->nullable($data['address'] ?? null),
            $this->nullable($data['department'] ?? null),
            $data['position'],
            number_format((float) ($data['salary'] ?? 0), 2, '.', ''),
            $data['employment_status'] ?? 'active',
            $data['date_joined'],
            $id,
        ]);
    }

    /**
     * Soft-delete an employee. Refused when attendance or payroll history exists.
     */
    public function delete(int $id): bool
    {
        $stmt = Database::connection()->prepare(
            'SELECT (SELECT COUNT(*) FROM attendance WHERE employee_id = ?)
                  + (SELECT COUNT(*) FROM payroll WHERE employee_id = ?) AS total'
        );
        $stmt->execute([$id, $id]);

        if ((int) $stmt->fetchColumn() > 0) {
            return false;
        }

        $stmt = Database::connection()->prepare(
            "UPDATE employees SET deleted_at = NOW(), employment_status = 'terminated' WHERE id = ?"
        );
        $stmt->execute([$id]);
        return true;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Next employee code in the EMP-XXX sequence (based on existing codes).
     */
    public function nextCode(): string
    {
        $rows = Database::connection()->query(
            "SELECT employee_code FROM employees WHERE employee_code LIKE 'EMP-%'"
        )->fetchAll(PDO::FETCH_COLUMN);

        $max = 0;
        foreach ($rows as $code) {
            if (preg_match('/^EMP-(\d+)$/', (string) $code, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return 'EMP-' . str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
    }

    private function nullable(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value !== '' ? $value : null;
    }
}