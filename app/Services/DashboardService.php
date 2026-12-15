<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Database;

/**
 * Computes all dashboard statistics from real database data.
 *
 * Every number shown on the dashboard comes from this service —
 * no values are hard-coded or fabricated.
 */
final class DashboardService
{
    public function getStats(): array
    {
        $year = (int) date('Y');
        $month = (int) date('m');

        return [
            // Medicine counts
            'total_medicines'      => $this->scalar('SELECT COUNT(*) FROM medicines WHERE deleted_at IS NULL'),

            // Inventory value (cost) and expired stock quantity
            'stock_value'          => $this->scalar(
                "SELECT COALESCE(SUM(CASE WHEN b.status IN ('available','low') THEN b.quantity * b.cost_price ELSE 0 END), 0)
                   FROM medicine_batches b"
            ),
            'total_stock_qty'      => $this->scalar(
                "SELECT COALESCE(SUM(CASE WHEN b.status IN ('available','low') THEN b.quantity ELSE 0 END), 0)
                   FROM medicine_batches b"
            ),
            'expired_qty'          => $this->scalar(
                "SELECT COALESCE(SUM(CASE WHEN b.status IN ('expired') THEN b.quantity ELSE 0 END), 0)
                   FROM medicine_batches b"
            ),
            'near_expiry_qty'      => $this->scalar(
                "SELECT COALESCE(SUM(b.quantity), 0)
                   FROM medicine_batches b
                  WHERE b.expiry_date > CURDATE()
                    AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)
                    AND b.status IN ('available','low')
                    AND b.quantity > 0"
            ),

            // Low-stock medicines count
            'low_stock_count'      => $this->lowStockList(true),

            // Today
            'today_sales'          => $this->scalar(
                "SELECT COALESCE(SUM(s.total), 0)
                   FROM sales s
                  WHERE s.status = 'completed' AND DATE(s.sale_date) = CURDATE()"
            ),
            'today_profit'         => $this->scalar(
                "SELECT COALESCE(SUM(si.quantity * (si.unit_price - si.cost_price)), 0)
                   FROM sales s
                   JOIN sale_items si ON si.sale_id = s.id
                  WHERE s.status = 'completed' AND DATE(s.sale_date) = CURDATE()"
            ),

            // Month
            'monthly_sales'        => $this->scalar(
                "SELECT COALESCE(SUM(s.total), 0)
                   FROM sales s
                  WHERE s.status = 'completed' AND YEAR(s.sale_date) = {$year} AND MONTH(s.sale_date) = {$month}"
            ),
            'monthly_expenses'     => $this->scalar(
                "SELECT COALESCE(SUM(e.amount), 0)
                   FROM expenses e
                  WHERE YEAR(e.expense_date) = {$year} AND MONTH(e.expense_date) = {$month}"
            ),
            'monthly_income'       => $this->scalar(
                "SELECT COALESCE(SUM(i.amount), 0)
                   FROM income i
                  WHERE YEAR(i.income_date) = {$year} AND MONTH(i.income_date) = {$month}"
            ),

            // Pending / balances
            'pending_purchases'    => $this->scalar(
                "SELECT COUNT(*) FROM purchases WHERE status IN ('pending','received') AND deleted_at IS NULL"
            ),
            'supplier_balance'     => $this->scalar(
                "SELECT COALESCE(SUM(total - amount_paid), 0) FROM purchases WHERE total > amount_paid AND deleted_at IS NULL"
            ),
            'customer_balance'     => $this->scalar(
                "SELECT COALESCE(SUM(balance), 0) FROM customers WHERE balance > 0 AND deleted_at IS NULL"
            ),

            // Alert lists
            'low_stock_list'       => $this->lowStockList(false),
            'near_expiry_list'     => $this->nearExpiryList(),
            'expired_list'         => $this->expiredList(),

            // Chart data (Phase 14) — real data only
            'chart_sales_12m'      => $this->salesTrend12m(),
            'chart_payments'       => $this->paymentMethodsMonth(),
        ];
    }

    /**
     * Last 12 calendar months of sales revenue and expenses (real data).
     */
    private function salesTrend12m(): array
    {
        $labels = [];
        $start = null;
        for ($i = 11; $i >= 0; $i--) {
            $labels[] = date('M Y', strtotime("first day of -{$i} months"));
        }
        $first = date('Y-m-01', strtotime('first day of -11 months'));

        $sales = array_fill(0, 12, 0.0);
        foreach ($this->all(
            "SELECT DATE_FORMAT(s.sale_date, '%Y-%m') AS ym, COALESCE(SUM(s.total), 0) AS total
               FROM sales s
              WHERE s.status = 'completed' AND s.sale_date >= ?
              GROUP BY DATE_FORMAT(s.sale_date, '%Y-%m')",
            [$first]
        ) as $r) {
            $idx = array_search(date('Y-m', strtotime($r['ym'] . '-01')), $this->monthKeys($labels));
            if ($idx !== false) {
                $sales[$idx] = (float) $r['total'];
            }
        }

        $expenses = array_fill(0, 12, 0.0);
        foreach ($this->all(
            "SELECT DATE_FORMAT(e.expense_date, '%Y-%m') AS ym, COALESCE(SUM(e.amount), 0) AS total
               FROM expenses e
              WHERE e.expense_date >= ?
              GROUP BY DATE_FORMAT(e.expense_date, '%Y-%m')",
            [$first]
        ) as $r) {
            $idx = array_search(date('Y-m', strtotime($r['ym'] . '-01')), $this->monthKeys($labels));
            if ($idx !== false) {
                $expenses[$idx] = (float) $r['total'];
            }
        }

        return [
            'labels'   => $labels,
            'datasets' => [
                ['label' => 'Sales',    'data' => $sales,    'color' => '#0d6efd'],
                ['label' => 'Expenses', 'data' => $expenses, 'color' => '#dc3545'],
            ],
        ];
    }

    /**
     * Current-month sales split by payment method.
     */
    private function paymentMethodsMonth(): array
    {
        $rows = $this->all(
            "SELECT s.payment_method, COALESCE(SUM(s.total), 0) AS total
               FROM sales s
              WHERE s.status = 'completed' AND DATE_FORMAT(s.sale_date, '%Y-%m') = ?
              GROUP BY s.payment_method",
            [date('Y-m')]
        );

        $labels = array_map(
            static fn (array $r): string => ucwords(str_replace('_', ' ', $r['payment_method'])),
            $rows
        );

        return [
            'labels' => $labels,
            'data'   => array_map(static fn (array $r): float => (float) $r['total'], $rows),
        ];
    }

    /** Generate the Y-m keys that correspond to the label array. */
    private function monthKeys(array $labels): array
    {
        $keys = [];
        foreach ($labels as $label) {
            $keys[] = date('Y-m', strtotime($label));
        }
        return $keys;
    }

    private function all(string $sql, array $params = []): array
    {
        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Scalar helper — returns a single numeric result from a query.
     */
    private function scalar(string $sql): float|int|string
    {
        $result = Database::connection()->query($sql)->fetchColumn();
        return is_numeric($result) ? $result + 0 : $result;
    }

    /**
     * List of medicines whose total stock <= their reorder_level.
     *
     * @return array|int  array of rows when $list=true, scalar count otherwise
     */
    private function lowStockList(bool $countOnly = false): array|int
    {
        // Subquery keeps the aggregate out of HAVING (MariaDB-safe).
        $sql = 'SELECT m.id, m.name, m.reorder_level, COALESCE(t.qty, 0) AS qty
                  FROM medicines m
                  LEFT JOIN (
                      SELECT medicine_id,
                             SUM(CASE WHEN status IN (\'available\',\'low\') THEN quantity ELSE 0 END) AS qty
                        FROM medicine_batches
                       GROUP BY medicine_id
                  ) t ON t.medicine_id = m.id
                 WHERE m.deleted_at IS NULL
                   AND COALESCE(t.qty, 0) <= m.reorder_level
                 ORDER BY (m.reorder_level - COALESCE(t.qty, 0)) DESC';

        if ($countOnly) {
            return count(Database::connection()->query($sql)->fetchAll());
        }

        return Database::connection()->query($sql)->fetchAll();
    }

    /**
     * Batches whose expiry_date is within 90 days.
     */
    private function nearExpiryList(): array
    {
        return Database::connection()->query(
            "SELECT b.id, b.batch_number, b.expiry_date, b.quantity, m.name AS medicine_name
               FROM medicine_batches b
               JOIN medicines m ON m.id = b.medicine_id
              WHERE b.expiry_date > CURDATE()
                AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)
                AND b.status IN ('available','low')
                AND b.quantity > 0
              ORDER BY b.expiry_date ASC
              LIMIT 5"
        )->fetchAll();
    }

    /**
     * Batches already past their expiry date (may still have stock).
     */
    private function expiredList(): array
    {
        return Database::connection()->query(
            "SELECT b.id, b.batch_number, b.expiry_date, b.quantity, m.name AS medicine_name
               FROM medicine_batches b
               JOIN medicines m ON m.id = b.medicine_id
              WHERE b.expiry_date <= CURDATE()
                AND b.quantity > 0
                AND b.status IN ('available','low','expired')
              ORDER BY b.expiry_date ASC
              LIMIT 5"
        )->fetchAll();
    }
}