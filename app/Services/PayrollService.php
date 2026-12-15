<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Database;
use PDO;

/**
 * Payroll data layer (Phase 13).
 *
 * Covers payroll generation (one row per active employee for a chosen period),
 * allowance / deduction / overtime editing, status transitions (pending → paid /
 * cancelled) and the decimal-safe net-salary computation.
 *
 * All arithmetic is performed in integer cents to avoid floating-point drift.
 */
final class PayrollService
{
    public const STATUSES = ['pending', 'processing', 'paid', 'cancelled'];
    public const METHODS  = ['cash', 'mobile_money', 'card', 'bank_transfer', 'other'];

    // ------------------------------------------------------------------ reads

    /**
     * Paginated payroll list with employee/status/period filters.
     *
     * @return array{items: array, total: int, page: int, per_page: int, pages: int, summary: array}
     */
    public function list(array $filters = [], int $page = 1, int $perPage = 10): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $where = ['1 = 1'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(e.name LIKE ? OR e.employee_code LIKE ? OR e.position LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like);
        }

        $status = (string) ($filters['status'] ?? '');
        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $where[] = 'p.status = ?';
            $params[] = $status;
        }

        $month = trim((string) ($filters['month'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}$/', $month)) {
            $where[] = 'p.pay_period_start <= ? AND p.pay_period_end >= ?';
            $params[] = $month . '-31';
            $params[] = $month . '-01';
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM payroll p
              JOIN employees e ON e.id = p.employee_id
             WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            "SELECT p.*, e.employee_code, e.name AS employee_name, e.position,
                    e.department
               FROM payroll p
               JOIN employees e ON e.id = p.employee_id
              WHERE $whereSql
              ORDER BY p.pay_period_start DESC, e.name ASC
              LIMIT ? OFFSET ?"
        );
        $offset = ($page - 1) * $perPage;
        $stmt->execute(array_merge($params, [$perPage, $offset]));
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Summary (all matching rows, not just the current page).
        $sumStmt = Database::connection()->prepare(
"SELECT COUNT(*)                          AS total_rows,
                    COALESCE(SUM(p.basic_salary), 0)   AS total_basic,
                    COALESCE(SUM(p.allowances), 0)      AS total_allowances,
                    COALESCE(SUM(p.overtime_pay), 0)    AS total_overtime,
                    COALESCE(SUM(p.deductions), 0)      AS total_deductions,
                    COALESCE(SUM(p.net_salary), 0)      AS total_net
               FROM payroll p
               JOIN employees e ON e.id = p.employee_id
              WHERE $whereSql"
        );
        $sumStmt->execute($params);
        $summary = $sumStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'items'    => $items,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'pages'    => max(1, (int) ceil($total / $perPage)),
            'summary'  => $summary,
        ];
    }

    /**
     * A single payroll row with employee data.
     */
    public function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            "SELECT p.*, e.employee_code, e.name AS employee_name, e.position,
                    e.department, e.salary AS base_salary
               FROM payroll p
               JOIN employees e ON e.id = p.employee_id
              WHERE p.id = ?
              LIMIT 1"
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Overlapping period check for any existing payroll (simplified — global).
     * Returns true when at least one row overlaps [start, end].
     */
    public function periodExists(string $start, string $end): bool
    {
        $stmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM payroll
              WHERE status IN ('pending','processing','paid')
                AND pay_period_start <= ? AND pay_period_end >= ?"
        );
        $stmt->execute([$end, $start]);
        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * Suggested next period (current month / current week) and active employees.
     * Returns an array suitable for pre-filling the generate form.
     */
    public function generateDefaults(): array
    {
        return [
            'period_start' => date('Y-m-01'),
            'period_end'   => date('Y-m-t'),
            'employees'    => (new EmployeeService())->activeOptions(),
        ];
    }

    // ----------------------------------------------------------------- writes

    /**
     * Generate a payroll run for the given period and active employees.
     * Refused when the period overlaps an existing run.
     *
     * @return array{ok: bool, message: string, count: int}
     */
    public function generate(string $start, string $end): array
    {
        if ($start === '' || $end === '' || $start > $end) {
            return ['ok' => false, 'message' => 'Enter a valid period range.', 'count' => 0];
        }

        if ($this->periodExists($start, $end)) {
            return ['ok' => false, 'message' => 'A payroll run already exists for a period that overlaps this range.', 'count' => 0];
        }

        $employees = (new EmployeeService())->activeOptions();
        if ($employees === []) {
            return ['ok' => false, 'message' => 'No active employees to generate payroll for.', 'count' => 0];
        }

        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            "INSERT INTO payroll
                (employee_id, pay_period_start, pay_period_end,
                 basic_salary, allowances, deductions, overtime_pay,
                 net_salary, status)
             VALUES (?, ?, ?, ?, 0.00, 0.00, 0.00, ?, 'pending')"
        );

        $created = 0;
        foreach ($employees as $emp) {
            $net = number_format((float) $emp['salary'], 2, '.', '');
            $stmt->execute([$emp['id'], $start, $end, $emp['salary'], $net]);
            $created++;
        }

        return ['ok' => true, 'message' => "Payroll run created for $created employee(s).", 'count' => $created];
    }

    /**
     * Update allowances, deductions, overtime and notes for a payroll row.
     * Recomputes net_salary using decimal-safe cent arithmetic.
     */
    public function update(int $id, array $data): bool
    {
        $row = $this->find($id);
        if ($row === null) {
            return false;
        }
        if (!in_array($row['status'], ['pending', 'processing'], true)) {
            return false;
        }

        $allow = (float) ($data['allowances'] ?? $row['allowances']);
        $deduct = (float) ($data['deductions'] ?? $row['deductions']);
        $ot = (float) ($data['overtime_pay'] ?? $row['overtime_pay']);
        $basic = (float) $row['basic_salary'];
        $notes = trim((string) ($data['notes'] ?? $row['notes']));
        $notes = $notes !== '' ? $notes : null;

        $netCents = $this->cents($basic) + $this->cents($allow) + $this->cents($ot) - $this->cents($deduct);
        $netCents = max(0, $netCents);
        $net = number_format($netCents / 100, 2, '.', '');

        $stmt = Database::connection()->prepare(
            "UPDATE payroll
                SET allowances = ?, deductions = ?, overtime_pay = ?, net_salary = ?, notes = ?
              WHERE id = ?"
        );
        $stmt->execute([
            number_format($allow, 2, '.', ''),
            number_format($deduct, 2, '.', ''),
            number_format($ot, 2, '.', ''),
            $net,
            $notes,
            $id,
        ]);
        return true;
    }

    /**
     * Mark a payroll row as paid.
     */
    public function pay(int $id, array $data): bool
    {
        $row = $this->find($id);
        if ($row === null) {
            return false;
        }
        if (!in_array($row['status'], ['pending', 'processing'], true)) {
            return false;
        }

        $method = (string) ($data['payment_method'] ?? 'cash');
        if (!in_array($method, self::METHODS, true)) {
            $method = 'cash';
        }
        $paymentDate = trim((string) ($data['payment_date'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate)) {
            $paymentDate = date('Y-m-d');
        }

        $stmt = Database::connection()->prepare(
            "UPDATE payroll
                SET status = 'paid', payment_date = ?, payment_method = ?
              WHERE id = ?"
        );
        $stmt->execute([$paymentDate, $method, $id]);
        return true;
    }

    /**
     * Cancel a payroll row (pending or processing only).
     */
    public function cancel(int $id): bool
    {
        $row = $this->find($id);
        if ($row === null) {
            return false;
        }
        if (!in_array($row['status'], ['pending', 'processing'], true)) {
            return false;
        }

        $stmt = Database::connection()->prepare(
            "UPDATE payroll SET status = 'cancelled', payment_date = NULL, payment_method = NULL WHERE id = ?"
        );
        $stmt->execute([$id]);
        return true;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Integer cents for a DECIMAL(12,2) float — no floating-point drift.
     */
    private function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }
}