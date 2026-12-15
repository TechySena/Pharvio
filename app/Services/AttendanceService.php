<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Database;
use PDO;

/**
 * Attendance data layer (Phase 13).
 *
 * One attendance row per employee per day (unique employee_id + date).
 * Clock in/out timestamps drive the working-hours calculation; the status
 * (present / late / half_day / absent / on_leave) can be managed manually.
 */
final class AttendanceService
{
    public const STATUSES = ['present', 'absent', 'late', 'half_day', 'on_leave'];

    // ------------------------------------------------------------------ reads

    /**
     * Every active employee with their record for the given date (if any).
     * Used by the day view — today shows the live clock in/out grid.
     */
    public function day(string $date): array
    {
        $stmt = Database::connection()->prepare(
            "SELECT e.id, e.employee_code, e.name, e.position, e.department,
                    a.id         AS attendance_id,
                    a.date,
                    a.clock_in,
                    a.clock_out,
                    a.hours_worked,
                    a.status,
                    a.notes
               FROM employees e
               LEFT JOIN attendance a
                      ON a.employee_id = e.id AND a.date = ?
              WHERE e.deleted_at IS NULL
                AND e.employment_status IN ('active', 'on_leave')
              ORDER BY e.name ASC"
        );
        $stmt->execute([$date]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Attendance records (newest first) with search / employee / date / status
     * filters.
     *
     * @return array{items: array, total: int, page: int, per_page: int, pages: int}
     */
    public function list(array $filters = [], int $page = 1, int $perPage = 10): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $where = ['1 = 1'];
        $params = [];

        $from = trim((string) ($filters['date_from'] ?? ''));
        if ($this->validDate($from)) {
            $where[] = 'a.date >= ?';
            $params[] = $from;
        }

        $to = trim((string) ($filters['date_to'] ?? ''));
        if ($this->validDate($to)) {
            $where[] = 'a.date <= ?';
            $params[] = $to;
        }

        $employeeId = (int) ($filters['employee_id'] ?? 0);
        if ($employeeId > 0) {
            $where[] = 'a.employee_id = ?';
            $params[] = $employeeId;
        }

        $status = (string) ($filters['status'] ?? '');
        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $where[] = 'a.status = ?';
            $params[] = $status;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM attendance a WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            "SELECT a.*, e.employee_code, e.name AS employee_name, e.position,
                    e.department
               FROM attendance a
               JOIN employees e ON e.id = a.employee_id
              WHERE $whereSql
              ORDER BY a.date DESC, a.id DESC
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

    public function activeEmployees(): array
    {
        return (new EmployeeService())->activeOptions();
    }

    // ------------------------------------------------------------------ writes

    /**
     * Clock an employee in for today. Creates the day's row if absent;
     * no-op with a message if already checked in or already completed.
     *
     * @return array{ok: bool, message: string}
     */
    public function clockIn(int $employeeId, ?string $at = null): array
    {
        if (!$this->employeeExists($employeeId)) {
            return ['ok' => false, 'message' => 'Employee not found.'];
        }

        $date = $this->dateOf($at);
        $now = $at ?? date('Y-m-d H:i:s');
        $row = $this->rowFor($employeeId, $date);

        if ($row === null) {
            $stmt = Database::connection()->prepare(
                "INSERT INTO attendance
                    (employee_id, date, clock_in, hours_worked, status)
                 VALUES (?, ?, ?, NULL, 'present')"
            );
            $stmt->execute([$employeeId, $date, $now]);
            return ['ok' => true, 'message' => 'Clock-in recorded.'];
        }

        $clockIn = $row['clock_in'] ?? null;
        $clockOut = $row['clock_out'] ?? null;

        if ($clockIn !== null && $clockOut === null) {
            return ['ok' => false, 'message' => 'Employee is already clocked in for this day.'];
        }

        return ['ok' => false, 'message' => 'Attendance for this day is already complete.'];
    }

    /**
     * Clock an employee out for today. Computes working hours and downgrades
     * the status to half_day when fewer than 4 hours were worked.
     *
     * @return array{ok: bool, message: string}
     */
    public function clockOut(int $employeeId, ?string $at = null): array
    {
        if (!$this->employeeExists($employeeId)) {
            return ['ok' => false, 'message' => 'Employee not found.'];
        }

        $date = $this->dateOf($at);
        $row = $this->rowFor($employeeId, $date);

        if ($row === null || ($row['clock_in'] ?? null) === null) {
            return ['ok' => false, 'message' => 'Employee has not clocked in for this day.'];
        }

        if (($row['clock_out'] ?? null) !== null) {
            return ['ok' => false, 'message' => 'Employee is already clocked out for this day.'];
        }

        $clockOut = $at ?? date('Y-m-d H:i:s');
        $minutes = $this->minutesBetween((string) $row['clock_in'], $clockOut);
        $hours = (float) round($minutes / 60, 2);

        $stmt = Database::connection()->prepare(
            "UPDATE attendance
                SET clock_out = ?, hours_worked = ?,
                    status = CASE WHEN ? < 4 THEN 'half_day' ELSE status END
              WHERE id = ?"
        );
        $stmt->execute([$clockOut, number_format($hours, 2, '.', ''), number_format($hours, 2, '.', ''), $row['id']]);

        return ['ok' => true, 'message' => 'Clock-out recorded. Hours worked: ' . number_format($hours, 2) . '.'];
    }

    /**
     * Create or update the status / notes for an employee's attendance on a
     * date (used to record late, half-day, absent or leave without clock data).
     *
     * @return array{ok: bool, message: string}
     */
    public function manage(int $employeeId, string $date, string $status, ?string $notes = null): array
    {
        if (!$this->employeeExists($employeeId)) {
            return ['ok' => false, 'message' => 'Employee not found.'];
        }
        if (!$this->validDate($date)) {
            return ['ok' => false, 'message' => 'Enter a valid date.'];
        }
        if (!in_array($status, self::STATUSES, true)) {
            return ['ok' => false, 'message' => 'Invalid attendance status.'];
        }

        $row = $this->rowFor($employeeId, $date);
        $notes = trim((string) ($notes ?? ''));
        $notes = $notes !== '' ? $notes : null;

        if ($row === null) {
            $stmt = Database::connection()->prepare(
                "INSERT INTO attendance
                    (employee_id, date, clock_in, clock_out, hours_worked, status, notes)
                 VALUES (?, ?, NULL, NULL, NULL, ?, ?)"
            );
            $stmt->execute([$employeeId, $date, $status, $notes]);
            return ['ok' => true, 'message' => 'Attendance status recorded.'];
        }

        $stmt = Database::connection()->prepare(
            'UPDATE attendance SET status = ?, notes = ? WHERE id = ?'
        );
        $stmt->execute([$status, $notes, $row['id']]);
        return ['ok' => true, 'message' => 'Attendance status updated.'];
    }

    /**
     * Per-employee attendance summary for a period (for reports).
     * Rows include present/late/half_day/absent/on_leave counts + hours.
     */
    public function report(array $filters = []): array
    {
        $from = trim((string) ($filters['date_from'] ?? ''));
        $to = trim((string) ($filters['date_to'] ?? ''));
        if (!$this->validDate($from)) {
            $from = date('Y-m-01');
        }
        if (!$this->validDate($to)) {
            $to = date('Y-m-t');
        }
        if ($from > $to) {
            $from = $to;
        }

        $params = [$from, $to];
        $employeeWhere = '';
        $employeeId = (int) ($filters['employee_id'] ?? 0);
        if ($employeeId > 0) {
            $employeeWhere = ' AND a.employee_id = ?';
            $params[] = $employeeId;
        }

        $stmt = Database::connection()->prepare(
            "SELECT e.id, e.employee_code, e.name, e.position, e.department,
                    SUM(CASE WHEN a.status = 'present'   THEN 1 ELSE 0 END) AS present_days,
                    SUM(CASE WHEN a.status = 'late'      THEN 1 ELSE 0 END) AS late_days,
                    SUM(CASE WHEN a.status = 'half_day'  THEN 1 ELSE 0 END) AS half_days,
                    SUM(CASE WHEN a.status = 'absent'    THEN 1 ELSE 0 END) AS absent_days,
                    SUM(CASE WHEN a.status = 'on_leave'  THEN 1 ELSE 0 END) AS leave_days,
                    COALESCE(SUM(a.hours_worked), 0)                         AS total_hours
               FROM employees e
               LEFT JOIN attendance a
                      ON a.employee_id = e.id
                     AND a.date BETWEEN ? AND ?
              WHERE e.deleted_at IS NULL
                AND e.employment_status IN ('active', 'on_leave')
                    $employeeWhere
              GROUP BY e.id, e.employee_code, e.name, e.position, e.department
              ORDER BY e.name ASC"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $totals = [
            'employees' => count($rows),
            'present'   => 0,
            'late'      => 0,
            'half_day'  => 0,
            'absent'    => 0,
            'on_leave'  => 0,
            'hours'     => 0.0,
        ];
        foreach ($rows as $r) {
            $totals['present'] += (int) $r['present_days'];
            $totals['late'] += (int) $r['late_days'];
            $totals['half_day'] += (int) $r['half_days'];
            $totals['absent'] += (int) $r['absent_days'];
            $totals['on_leave'] += (int) $r['leave_days'];
            $totals['hours'] += (float) $r['total_hours'];
        }

        return ['rows' => $rows, 'totals' => $totals, 'from' => $from, 'to' => $to];
    }

    // ---------------------------------------------------------------- helpers

    private function employeeExists(int $id): bool
    {
        $stmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM employees WHERE id = ? AND deleted_at IS NULL"
        );
        $stmt->execute([$id]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private function rowFor(int $employeeId, string $date): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, clock_in, clock_out FROM attendance WHERE employee_id = ? AND date = ? LIMIT 1'
        );
        $stmt->execute([$employeeId, $date]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function dateOf(?string $at): string
    {
        $at = $at ?? date('Y-m-d H:i:s');
        return substr((string) $at, 0, 10);
    }

    private function validDate(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1;
    }

    private function minutesBetween(string $start, string $end): int
    {
        $s = new \DateTimeImmutable($start);
        $e = new \DateTimeImmutable($end);
        $diff = $e->getTimestamp() - $s->getTimestamp();
        return max(0, (int) round($diff / 60));
    }
}