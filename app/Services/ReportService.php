<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Database;

/**
 * Database-driven reports (Phase 14).
 *
 * Every report is computed from real database data — nothing is fabricated.
 * Reports expose a generic shape so the view can render any of them:
 *
 *   [
 *     'type'    => slug,
 *     'title'   => string,
 *     'columns' => [ ['key'=>..., 'label'=>..., 'type'=>'money|number|date|text|badge'], ... ],
 *     'rows'    => array of associative rows,
 *     'chart'   => ?['type'=>'line|bar|doughnut','labels'=>[], 'datasets'=>[['label','data','color']]],
 *     'summary' => [ ['label'=>..., 'value'=>..., 'format'=>'money|number|text'], ... ],
 *   ]
 */
final class ReportService
{
    /** Optional period presets shown on the report filter bar. */
    public const PERIODS = [
        'today'       => 'Today',
        'yesterday'   => 'Yesterday',
        'last7'       => 'Last 7 days',
        'last30'      => 'Last 30 days',
        'this_month'  => 'This month',
        'last_month'  => 'Last month',
        'this_year'   => 'This year',
        'all'         => 'All time',
    ];

    /** Registry of every report type (spec #32). */
    public const REPORTS = [
        'sales-daily'       => ['name' => 'Daily Sales',          'icon' => 'bi-calendar-day',       'desc' => 'Sales, returns and net totals grouped by day.', 'date' => true,  'default' => 'last30', 'chart' => 'line'],
        'sales-weekly'      => ['name' => 'Weekly Sales',         'icon' => 'bi-calendar-week',      'desc' => 'Sales grouped by ISO week.',                    'date' => true,  'default' => 'last30', 'chart' => 'bar'],
        'sales-monthly'     => ['name' => 'Monthly Sales',        'icon' => 'bi-calendar3',          'desc' => 'Sales grouped by calendar month.',              'date' => true,  'default' => 'this_year', 'chart' => 'bar'],
        'sales-yearly'      => ['name' => 'Yearly Sales',         'icon' => 'bi-calendar2-range',    'desc' => 'Sales grouped by year.',                        'date' => true,  'default' => 'all', 'chart' => 'bar'],
        'profit'            => ['name' => 'Profit &amp; Loss',    'icon' => 'bi-graph-up-arrow',     'desc' => 'Sales, cost of goods, expenses and net profit by day.', 'date' => true, 'default' => 'last30', 'chart' => 'line'],
        'expenses'          => ['name' => 'Expenses',             'icon' => 'bi-arrow-up-circle',    'desc' => 'Expense totals by day and category.',           'date' => true,  'default' => 'last30', 'chart' => 'doughnut'],
        'purchases'         => ['name' => 'Purchases',            'icon' => 'bi-truck',              'desc' => 'Purchase orders with supplier and balance.',     'date' => true,  'default' => 'last30', 'chart' => 'bar'],
        'inventory'         => ['name' => 'Inventory',            'icon' => 'bi-boxes',              'desc' => 'Current stock levels and inventory value.',      'date' => false, 'default' => 'all'],
        'low-stock'         => ['name' => 'Low Stock',            'icon' => 'bi-exclamation-triangle','desc' => 'Medicines at or below their reorder level.',    'date' => false, 'default' => 'all'],
        'expired'           => ['name' => 'Expired Medicines',    'icon' => 'bi-bug',                'desc' => 'Batches whose expiry date has passed.',          'date' => false, 'default' => 'all'],
        'near-expiry'       => ['name' => 'Near-Expiry Medicines','icon' => 'bi-clock-history',      'desc' => 'Batches expiring within the next 90 days.',      'date' => false, 'default' => 'all'],
        'top-selling'       => ['name' => 'Top-Selling Medicines','icon' => 'bi-trophy',             'desc' => 'Best-selling medicines by units and revenue.',   'date' => true,  'default' => 'last30', 'chart' => 'bar'],
        'by-pharmacist'     => ['name' => 'Sales by Pharmacist',  'icon' => 'bi-person-badge',       'desc' => 'Sales activity grouped by user.',               'date' => true,  'default' => 'last30', 'chart' => 'bar'],
        'by-payment'        => ['name' => 'Sales by Payment',     'icon' => 'bi-credit-card',        'desc' => 'Sales totals per payment method.',              'date' => true,  'default' => 'last30', 'chart' => 'doughnut'],
        'supplier-purchases'=> ['name' => 'Supplier Purchases',   'icon' => 'bi-person-lines-fill',  'desc' => 'Purchases grouped by supplier.',                'date' => true,  'default' => 'last30', 'chart' => 'bar'],
        'customer-balances' => ['name' => 'Customer Balances',    'icon' => 'bi-people',             'desc' => 'Customers currently owing a balance.',          'date' => false, 'default' => 'all'],
        'attendance'        => ['name' => 'Attendance',           'icon' => 'bi-person-check',       'desc' => 'Employee attendance aggregated by period.',     'date' => true,  'default' => 'last30', 'chart' => 'bar'],
        'payroll'           => ['name' => 'Payroll',              'icon' => 'bi-cash-stack',         'desc' => 'Payroll records for the selected period.',       'date' => true,  'default' => 'all', 'chart' => 'bar'],
    ];

    private const PAYMENT_LABELS = [
        'cash'         => 'Cash',
        'mobile_money' => 'Mobile Money',
        'card'         => 'Card',
        'bank_transfer'=> 'Bank Transfer',
        'credit'       => 'Credit',
        'other'        => 'Other',
    ];

    public function definition(string $type): ?array
    {
        return self::REPORTS[$type] ?? null;
    }

    /**
     * Resolve the effective date range for a report.
     * Period presets win when given; otherwise explicit from/to dates.
     */
    public function resolveRange(array $def, string $period, string $from, string $to): array
    {
        if (!$def['date']) {
            return ['', ''];
        }

        if ($period === '' || !isset(self::PERIODS[$period])) {
            $period = (string) ($def['default'] ?? 'last30');
        }

        if ($period === 'custom') {
            $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : '';
            $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : '';
            if ($from !== '' && $to !== '' && $from > $to) {
                [$from, $to] = [$to, $from];
            }
            return [$from, $to];
        }

        return $this->periodRange($period);
    }

    /**
     * From/To date strings (Y-m-d) for a preset period.
     */
    public function periodRange(string $period): array
    {
        $today = date('Y-m-d');
        return match ($period) {
            'today'       => [$today, $today],
            'yesterday'   => [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))],
            'last7'       => [date('Y-m-d', strtotime('-6 days')), $today],
            'last30'      => [date('Y-m-d', strtotime('-29 days')), $today],
            'this_month'  => [date('Y-m-01'), $today],
            'last_month'  => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
            'this_year'   => [date('Y-01-01'), $today],
            default       => ['2000-01-01', $today], // 'all'
        };
    }

    /**
     * Build a full report for the given type and date range.
     */
    public function run(string $type, string $from, string $to): array
    {
        $def = $this->definition($type);
        if ($def === null) {
            return ['type' => $type, 'title' => 'Unknown Report', 'columns' => [], 'rows' => [], 'chart' => null, 'summary' => []];
        }

        $method = 'report' . str_replace('-', '', ucwords($type, '-'));
        if (!method_exists($this, $method)) {
            $method = 'reportFallback';
        }

        [$columns, $rows, $chart, $summary] = $this->{$method}($from, $to);

        return [
            'type'    => $type,
            'title'   => $def['name'],
            'columns' => $columns,
            'rows'    => $rows,
            'chart'   => $chart,
            'summary' => $summary,
        ];
    }

    // -------------------------------------------------------------- reports

    private function reportSalesDaily(string $from, string $to): array
    {
        $sql = "SELECT a.sdate AS date,
                       a.sales_count, a.units AS units_sold, a.gross,
                       COALESCE(b.returns_value, 0) AS returns_value,
                       a.gross - COALESCE(b.returns_value, 0) AS net
                  FROM (
                       SELECT DATE(s.sale_date) AS sdate,
                              COUNT(*) AS sales_count,
                              COALESCE(SUM(si.quantity), 0) AS units,
                              COALESCE(SUM(s.total), 0) AS gross
                         FROM sales s
                         JOIN sale_items si ON si.sale_id = s.id
                        WHERE s.status = 'completed' AND DATE(s.sale_date) BETWEEN ? AND ?
                        GROUP BY DATE(s.sale_date)
                  ) a
                  LEFT JOIN (
                       SELECT DATE(r.return_date) AS rdate, COALESCE(SUM(r.total), 0) AS returns_value
                         FROM returns r
                        WHERE r.status IN ('approved','completed') AND DATE(r.return_date) BETWEEN ? AND ?
                        GROUP BY DATE(r.return_date)
                  ) b ON b.rdate = a.sdate
                 ORDER BY a.sdate ASC";
        $rows = $this->all($sql, [$from, $to, $from, $to]);

        $totals = $this->totals($rows, ['units_sold', 'gross', 'returns_value', 'net']);

        return [
            [
                ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
                ['key' => 'sales_count', 'label' => 'Sales', 'type' => 'number'],
                ['key' => 'units_sold', 'label' => 'Units', 'type' => 'number'],
                ['key' => 'gross', 'label' => 'Gross', 'type' => 'money'],
                ['key' => 'returns_value', 'label' => 'Returns', 'type' => 'money'],
                ['key' => 'net', 'label' => 'Net Sales', 'type' => 'money'],
            ],
            $rows,
            $this->chart('line', $rows, 'date', [['Net Sales', 'net', '#0d6efd']]),
            $this->makeSummary($totals, ['units_sold' => 'Units sold', 'gross' => 'Gross sales', 'returns_value' => 'Returns', 'net' => 'Net sales']),
        ];
    }

    private function reportSalesWeekly(string $from, string $to): array
    {
        $sql = "SELECT a.yw, a.start_date, a.end_date, a.sales_count, a.units_sold, a.gross,
                       COALESCE(b.returns_value, 0) AS returns_value,
                       a.gross - COALESCE(b.returns_value, 0) AS net
                  FROM (
                       SELECT YEARWEEK(s.sale_date, 3) AS yw,
                              MIN(DATE(s.sale_date)) AS start_date,
                              MAX(DATE(s.sale_date)) AS end_date,
                              COUNT(*) AS sales_count,
                              COALESCE(SUM(si.quantity), 0) AS units_sold,
                              COALESCE(SUM(s.total), 0) AS gross
                         FROM sales s
                         JOIN sale_items si ON si.sale_id = s.id
                        WHERE s.status = 'completed' AND DATE(s.sale_date) BETWEEN ? AND ?
                        GROUP BY YEARWEEK(s.sale_date, 3)
                  ) a
                  LEFT JOIN (
                       SELECT YEARWEEK(r.return_date, 3) AS yw, COALESCE(SUM(r.total), 0) AS returns_value
                         FROM returns r
                        WHERE r.status IN ('approved','completed') AND DATE(r.return_date) BETWEEN ? AND ?
                        GROUP BY YEARWEEK(r.return_date, 3)
                  ) b ON b.yw = a.yw
                 ORDER BY a.start_date ASC";
        $rows = $this->all($sql, [$from, $to, $from, $to]);

        foreach ($rows as &$row) {
            $row['week'] = (int) substr((string) $row['yw'], 0, 4) . '-W' . (int) substr((string) $row['yw'], 4);
            $row['week_label'] = $row['week'] . ' (' . $row['start_date'] . ' → ' . $row['end_date'] . ')';
        }
        unset($row);

        return [
            [
                ['key' => 'week_label', 'label' => 'Week', 'type' => 'text'],
                ['key' => 'sales_count', 'label' => 'Sales', 'type' => 'number'],
                ['key' => 'units_sold', 'label' => 'Units', 'type' => 'number'],
                ['key' => 'gross', 'label' => 'Gross', 'type' => 'money'],
                ['key' => 'returns_value', 'label' => 'Returns', 'type' => 'money'],
                ['key' => 'net', 'label' => 'Net Sales', 'type' => 'money'],
            ],
            $rows,
            $this->chart('bar', $rows, 'week_label', [['Net Sales', 'net', '#198754']]),
            $this->makeSummary($this->totals($rows, ['gross', 'returns_value', 'net']), ['gross' => 'Gross sales', 'returns_value' => 'Returns', 'net' => 'Net sales']),
        ];
    }

    private function reportSalesMonthly(string $from, string $to): array
    {
        $sql = "SELECT a.ym,
                       DATE_FORMAT(a.ym, '%b %Y') AS month,
                       a.sales_count, a.units_sold, a.gross,
                       COALESCE(b.returns_value, 0) AS returns_value,
                       a.gross - COALESCE(b.returns_value, 0) AS net
                  FROM (
                       SELECT DATE_FORMAT(s.sale_date, '%Y-%m') AS ym,
                              COUNT(*) AS sales_count,
                              COALESCE(SUM(si.quantity), 0) AS units_sold,
                              COALESCE(SUM(s.total), 0) AS gross
                         FROM sales s
                         JOIN sale_items si ON si.sale_id = s.id
                        WHERE s.status = 'completed' AND DATE(s.sale_date) BETWEEN ? AND ?
                        GROUP BY DATE_FORMAT(s.sale_date, '%Y-%m')
                  ) a
                  LEFT JOIN (
                       SELECT DATE_FORMAT(r.return_date, '%Y-%m') AS ym, COALESCE(SUM(r.total), 0) AS returns_value
                         FROM returns r
                        WHERE r.status IN ('approved','completed') AND DATE(r.return_date) BETWEEN ? AND ?
                        GROUP BY DATE_FORMAT(r.return_date, '%Y-%m')
                  ) b ON b.ym = a.ym
                 ORDER BY a.ym ASC";
        $rows = $this->all($sql, [$from, $to, $from, $to]);

        return [
            [
                ['key' => 'month', 'label' => 'Month', 'type' => 'text'],
                ['key' => 'sales_count', 'label' => 'Sales', 'type' => 'number'],
                ['key' => 'units_sold', 'label' => 'Units', 'type' => 'number'],
                ['key' => 'gross', 'label' => 'Gross', 'type' => 'money'],
                ['key' => 'returns_value', 'label' => 'Returns', 'type' => 'money'],
                ['key' => 'net', 'label' => 'Net Sales', 'type' => 'money'],
            ],
            $rows,
            $this->chart('bar', $rows, 'month', [['Net Sales', 'net', '#0d6efd']]),
            $this->makeSummary($this->totals($rows, ['gross', 'returns_value', 'net']), ['gross' => 'Gross sales', 'returns_value' => 'Returns', 'net' => 'Net sales']),
        ];
    }

    private function reportSalesYearly(string $from, string $to): array
    {
        $sql = "SELECT a.yr,
                       a.sales_count, a.units_sold, a.gross,
                       COALESCE(b.returns_value, 0) AS returns_value,
                       a.gross - COALESCE(b.returns_value, 0) AS net
                  FROM (
                       SELECT YEAR(s.sale_date) AS yr,
                              COUNT(*) AS sales_count,
                              COALESCE(SUM(si.quantity), 0) AS units_sold,
                              COALESCE(SUM(s.total), 0) AS gross
                         FROM sales s
                         JOIN sale_items si ON si.sale_id = s.id
                        WHERE s.status = 'completed' AND DATE(s.sale_date) BETWEEN ? AND ?
                        GROUP BY YEAR(s.sale_date)
                  ) a
                  LEFT JOIN (
                       SELECT YEAR(r.return_date) AS yr, COALESCE(SUM(r.total), 0) AS returns_value
                         FROM returns r
                        WHERE r.status IN ('approved','completed') AND DATE(r.return_date) BETWEEN ? AND ?
                        GROUP BY YEAR(r.return_date)
                  ) b ON b.yr = a.yr
                 ORDER BY a.yr ASC";
        $rows = $this->all($sql, [$from, $to, $from, $to]);

        foreach ($rows as &$row) {
            $row['year'] = (int) $row['yr'];
        }
        unset($row);

        return [
            [
                ['key' => 'year', 'label' => 'Year', 'type' => 'number'],
                ['key' => 'sales_count', 'label' => 'Sales', 'type' => 'number'],
                ['key' => 'units_sold', 'label' => 'Units', 'type' => 'number'],
                ['key' => 'gross', 'label' => 'Gross', 'type' => 'money'],
                ['key' => 'returns_value', 'label' => 'Returns', 'type' => 'money'],
                ['key' => 'net', 'label' => 'Net Sales', 'type' => 'money'],
            ],
            $rows,
            $this->chart('bar', $rows, 'year', [['Net Sales', 'net', '#198754']]),
            $this->makeSummary($this->totals($rows, ['gross', 'returns_value', 'net']), ['gross' => 'Gross sales', 'returns_value' => 'Returns', 'net' => 'Net sales']),
        ];
    }

    private function reportProfit(string $from, string $to): array
    {
        $days = [];

        foreach ($this->all(
            "SELECT DATE(s.sale_date) AS d,
                    COALESCE(SUM(s.total), 0) AS sales,
                    COALESCE(SUM(si.quantity * si.cost_price), 0) AS cogs
               FROM sales s
               JOIN sale_items si ON si.sale_id = s.id
              WHERE s.status = 'completed' AND DATE(s.sale_date) BETWEEN ? AND ?
              GROUP BY DATE(s.sale_date)",
            [$from, $to]
        ) as $r) {
            $days[$r['d']] = ['sales' => (float) $r['sales'], 'cogs' => (float) $r['cogs'], 'returns' => 0.0, 'expenses' => 0.0, 'income' => 0.0];
        }

        foreach ($this->all(
            "SELECT DATE(r.return_date) AS d, COALESCE(SUM(r.total), 0) AS total
               FROM returns r
              WHERE r.status IN ('approved','completed') AND DATE(r.return_date) BETWEEN ? AND ?
              GROUP BY DATE(r.return_date)",
            [$from, $to]
        ) as $r) {
            $days[$r['d']] = ($days[$r['d']] ?? ['sales' => 0.0, 'cogs' => 0.0, 'returns' => 0.0, 'expenses' => 0.0, 'income' => 0.0]);
            $days[$r['d']]['returns'] = (float) $r['total'];
        }

        foreach ($this->all(
            "SELECT DATE(e.expense_date) AS d, COALESCE(SUM(e.amount), 0) AS total
               FROM expenses e
              WHERE DATE(e.expense_date) BETWEEN ? AND ?
              GROUP BY DATE(e.expense_date)",
            [$from, $to]
        ) as $r) {
            $days[$r['d']] = ($days[$r['d']] ?? ['sales' => 0.0, 'cogs' => 0.0, 'returns' => 0.0, 'expenses' => 0.0, 'income' => 0.0]);
            $days[$r['d']]['expenses'] = (float) $r['total'];
        }

        foreach ($this->all(
            "SELECT DATE(i.income_date) AS d, COALESCE(SUM(i.amount), 0) AS total
               FROM income i
              WHERE DATE(i.income_date) BETWEEN ? AND ?
              GROUP BY DATE(i.income_date)",
            [$from, $to]
        ) as $r) {
            $days[$r['d']] = ($days[$r['d']] ?? ['sales' => 0.0, 'cogs' => 0.0, 'returns' => 0.0, 'expenses' => 0.0, 'income' => 0.0]);
            $days[$r['d']]['income'] = (float) $r['total'];
        }

        ksort($days);

        $rows = [];
        foreach ($days as $date => $v) {
            $netSales   = $v['sales'] - $v['returns'];
            $grossProfit = $v['sales'] - $v['cogs'] - $v['returns'];
            $netProfit  = $grossProfit - $v['expenses'] + $v['income'];
            $rows[] = [
                'date'         => $date,
                'sales'        => $v['sales'],
                'returns_value'=> $v['returns'],
                'net_sales'    => $netSales,
                'cogs'         => $v['cogs'],
                'gross_profit' => $grossProfit,
                'expenses'     => $v['expenses'],
                'income'       => $v['income'],
                'net_profit'   => $netProfit,
            ];
        }

        return [
            [
                ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
                ['key' => 'sales', 'label' => 'Sales', 'type' => 'money'],
                ['key' => 'returns_value', 'label' => 'Returns', 'type' => 'money'],
                ['key' => 'net_sales', 'label' => 'Net Sales', 'type' => 'money'],
                ['key' => 'cogs', 'label' => 'Cost of Goods', 'type' => 'money'],
                ['key' => 'gross_profit', 'label' => 'Gross Profit', 'type' => 'money'],
                ['key' => 'expenses', 'label' => 'Expenses', 'type' => 'money'],
                ['key' => 'income', 'label' => 'Other Income', 'type' => 'money'],
                ['key' => 'net_profit', 'label' => 'Net Profit', 'type' => 'money'],
            ],
            $rows,
            $this->chart('line', $rows, 'date', [
                ['Net Profit', 'net_profit', '#198754'],
                ['Expenses', 'expenses', '#dc3545'],
            ]),
            $this->makeSummary(
                $this->totals($rows, ['sales', 'net_sales', 'cogs', 'gross_profit', 'expenses', 'net_profit']),
                ['sales' => 'Sales', 'net_sales' => 'Net sales', 'cogs' => 'Cost of goods', 'gross_profit' => 'Gross profit', 'expenses' => 'Expenses', 'net_profit' => 'Net profit']
            ),
        ];
    }

    private function reportExpenses(string $from, string $to): array
    {
        $rows = $this->all(
            "SELECT DATE(e.expense_date) AS date, COUNT(*) AS expense_count, COALESCE(SUM(e.amount), 0) AS amount
               FROM expenses e
              WHERE DATE(e.expense_date) BETWEEN ? AND ?
              GROUP BY DATE(e.expense_date)
              ORDER BY e.expense_date ASC",
            [$from, $to]
        );

        $categories = $this->all(
            "SELECT e.category, COUNT(*) AS expense_count, COALESCE(SUM(e.amount), 0) AS amount
               FROM expenses e
              WHERE DATE(e.expense_date) BETWEEN ? AND ?
              GROUP BY e.category
              ORDER BY SUM(e.amount) DESC",
            [$from, $to]
        );

        $chart = $this->chart('doughnut', $categories, 'category', [['Amount', 'amount', '']]);

        $summary = [
            ['label' => 'Expense entries', 'value' => (int) $this->totals($rows, ['expense_count'])['expense_count'], 'format' => 'number'],
            ['label' => 'Total expenses', 'value' => $this->totals($rows, ['amount'])['amount'], 'format' => 'money'],
        ];
        if ($categories !== []) {
            $summary[] = ['label' => 'Top category', 'value' => (string) $categories[0]['category'], 'format' => 'text'];
        }

        return [
            [
                ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
                ['key' => 'expense_count', 'label' => 'Entries', 'type' => 'number'],
                ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
            ],
            $rows,
            $chart,
            $summary,
        ];
    }

    private function reportPurchases(string $from, string $to): array
    {
        $rows = $this->all(
            "SELECT p.id, p.invoice_number, p.purchase_date, COALESCE(s.name, '-') AS supplier,
                    p.status, p.payment_method, p.total, p.amount_paid,
                    (p.total - p.amount_paid) AS balance
               FROM purchases p
               LEFT JOIN suppliers s ON s.id = p.supplier_id
              WHERE p.deleted_at IS NULL AND p.purchase_date BETWEEN ? AND ?
              ORDER BY p.purchase_date DESC, p.id DESC",
            [$from, $to]
        );

        $daily = $this->all(
            "SELECT p.purchase_date AS date, COALESCE(SUM(p.total), 0) AS total
               FROM purchases p
              WHERE p.deleted_at IS NULL AND p.purchase_date BETWEEN ? AND ?
              GROUP BY p.purchase_date
              ORDER BY p.purchase_date ASC",
            [$from, $to]
        );

        $totals = $this->totals($rows, ['total', 'amount_paid', 'balance']);

        return [
            [
                ['key' => 'purchase_date', 'label' => 'Date', 'type' => 'date'],
                ['key' => 'invoice_number', 'label' => 'Invoice', 'type' => 'text'],
                ['key' => 'supplier', 'label' => 'Supplier', 'type' => 'text'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'badge'],
                ['key' => 'payment_method', 'label' => 'Payment', 'type' => 'text'],
                ['key' => 'total', 'label' => 'Total', 'type' => 'money'],
                ['key' => 'amount_paid', 'label' => 'Paid', 'type' => 'money'],
                ['key' => 'balance', 'label' => 'Balance', 'type' => 'money'],
            ],
            $rows,
            $this->chart('bar', $daily, 'date', [['Purchase Total', 'total', '#6f42c1']]),
            $this->makeSummary($totals, ['total' => 'Total purchases', 'amount_paid' => 'Paid', 'balance' => 'Outstanding']),
        ];
    }

    private function reportInventory(string $from, string $to): array
    {
        $rows = $this->all(
            "SELECT m.id, m.name, m.barcode, m.reorder_level,
                    COALESCE(t.qty, 0) AS stock_qty,
                    COALESCE(t.cost_value, 0) AS cost_value,
                    COALESCE(t.selling_value, 0) AS selling_value
               FROM medicines m
               LEFT JOIN (
                    SELECT medicine_id,
                           SUM(CASE WHEN status IN ('available','low') THEN quantity ELSE 0 END) AS qty,
                           SUM(CASE WHEN status IN ('available','low') THEN quantity * cost_price ELSE 0 END) AS cost_value,
                           SUM(CASE WHEN status IN ('available','low') THEN quantity * selling_price ELSE 0 END) AS selling_value
                      FROM medicine_batches
                     GROUP BY medicine_id
               ) t ON t.medicine_id = m.id
              WHERE m.deleted_at IS NULL
              ORDER BY m.name ASC"
        );

        foreach ($rows as &$row) {
            $row['stock_status'] = $row['stock_qty'] <= 0 ? 'out_of_stock'
                : ($row['stock_qty'] <= $row['reorder_level'] ? 'low' : 'in_stock');
        }
        unset($row);

        $totalUnits = (int) array_sum(array_column($rows, 'stock_qty'));
        $totalValue = array_sum(array_column($rows, 'cost_value'));

        return [
            [
                ['key' => 'name', 'label' => 'Medicine', 'type' => 'text'],
                ['key' => 'barcode', 'label' => 'Barcode', 'type' => 'text'],
                ['key' => 'reorder_level', 'label' => 'Reorder Level', 'type' => 'number'],
                ['key' => 'stock_qty', 'label' => 'Stock', 'type' => 'number'],
                ['key' => 'stock_status', 'label' => 'Status', 'type' => 'badge'],
                ['key' => 'cost_value', 'label' => 'Cost Value', 'type' => 'money'],
                ['key' => 'selling_value', 'label' => 'Selling Value', 'type' => 'money'],
            ],
            $rows,
            null,
            [
                ['label' => 'Medicines', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total units', 'value' => $totalUnits, 'format' => 'number'],
                ['label' => 'Inventory value', 'value' => $totalValue, 'format' => 'money'],
            ],
        ];
    }

    private function reportLowStock(string $from, string $to): array
    {
        $rows = $this->all(
            "SELECT m.id, m.name, m.reorder_level, COALESCE(t.qty, 0) AS stock_qty
               FROM medicines m
               LEFT JOIN (
                    SELECT medicine_id,
                           SUM(CASE WHEN status IN ('available','low') THEN quantity ELSE 0 END) AS qty
                      FROM medicine_batches
                     GROUP BY medicine_id
               ) t ON t.medicine_id = m.id
              WHERE m.deleted_at IS NULL
                AND COALESCE(t.qty, 0) <= m.reorder_level
              ORDER BY (m.reorder_level - COALESCE(t.qty, 0)) DESC"
        );

        foreach ($rows as &$row) {
            $row['status'] = $row['stock_qty'] <= 0 ? 'out_of_stock' : 'low';
            $row['shortfall'] = max(0, (int) $row['reorder_level'] - (int) $row['stock_qty']);
        }
        unset($row);

        return [
            [
                ['key' => 'name', 'label' => 'Medicine', 'type' => 'text'],
                ['key' => 'reorder_level', 'label' => 'Reorder Level', 'type' => 'number'],
                ['key' => 'stock_qty', 'label' => 'On Hand', 'type' => 'number'],
                ['key' => 'shortfall', 'label' => 'Shortfall', 'type' => 'number'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'badge'],
            ],
            $rows,
            null,
            [['label' => 'Low-stock medicines', 'value' => count($rows), 'format' => 'number']],
        ];
    }

    private function reportExpired(string $from, string $to): array
    {
        $rows = $this->all(
            "SELECT b.id, b.batch_number, b.expiry_date, b.quantity, b.cost_price,
                    m.name AS medicine, COALESCE(s.name, '-') AS supplier
               FROM medicine_batches b
               JOIN medicines m ON m.id = b.medicine_id
               LEFT JOIN suppliers s ON s.id = b.supplier_id
              WHERE b.expiry_date <= CURDATE()
                AND (b.quantity > 0 OR b.status = 'expired')
              ORDER BY b.expiry_date ASC"
        );

        $totalValue = array_sum(array_map(
            static fn (array $r): float => (float) $r['cost_price'] * (float) $r['quantity'],
            $rows
        ));

        return [
            [
                ['key' => 'medicine', 'label' => 'Medicine', 'type' => 'text'],
                ['key' => 'batch_number', 'label' => 'Batch', 'type' => 'text'],
                ['key' => 'expiry_date', 'label' => 'Expired On', 'type' => 'date'],
                ['key' => 'quantity', 'label' => 'Units', 'type' => 'number'],
                ['key' => 'cost_price', 'label' => 'Unit Cost', 'type' => 'money'],
                ['key' => 'supplier', 'label' => 'Supplier', 'type' => 'text'],
            ],
            $rows,
            null,
            [
                ['label' => 'Expired batches', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total units', 'value' => (int) array_sum(array_column($rows, 'quantity')), 'format' => 'number'],
                ['label' => 'Stock value affected', 'value' => $totalValue, 'format' => 'money'],
            ],
        ];
    }

    private function reportNearExpiry(string $from, string $to): array
    {
        $rows = $this->all(
            "SELECT b.id, b.batch_number, b.expiry_date, b.quantity, b.cost_price,
                    m.name AS medicine, COALESCE(s.name, '-') AS supplier,
                    DATEDIFF(b.expiry_date, CURDATE()) AS days_left
               FROM medicine_batches b
               JOIN medicines m ON m.id = b.medicine_id
               LEFT JOIN suppliers s ON s.id = b.supplier_id
              WHERE b.expiry_date > CURDATE()
                AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)
                AND b.status IN ('available','low')
                AND b.quantity > 0
              ORDER BY b.expiry_date ASC"
        );

        return [
            [
                ['key' => 'medicine', 'label' => 'Medicine', 'type' => 'text'],
                ['key' => 'batch_number', 'label' => 'Batch', 'type' => 'text'],
                ['key' => 'expiry_date', 'label' => 'Expiry', 'type' => 'date'],
                ['key' => 'days_left', 'label' => 'Days Left', 'type' => 'number'],
                ['key' => 'quantity', 'label' => 'Units', 'type' => 'number'],
                ['key' => 'cost_price', 'label' => 'Unit Cost', 'type' => 'money'],
                ['key' => 'supplier', 'label' => 'Supplier', 'type' => 'text'],
            ],
            $rows,
            null,
            [
                ['label' => 'Batches expiring', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total units', 'value' => (int) array_sum(array_column($rows, 'quantity')), 'format' => 'number'],
            ],
        ];
    }

    private function reportTopSelling(string $from, string $to): array
    {
        $rows = $this->all(
            "SELECT m.id, m.name,
                    COALESCE(SUM(si.quantity - si.returned_qty), 0) AS qty_sold,
                    COALESCE(SUM(si.line_total), 0) - COALESCE(SUM(si.returned_qty * si.unit_price), 0) AS revenue
               FROM sale_items si
               JOIN sales s   ON s.id = si.sale_id
               JOIN medicines m ON m.id = si.medicine_id
              WHERE s.status = 'completed' AND DATE(s.sale_date) BETWEEN ? AND ?
              GROUP BY m.id, m.name
              ORDER BY qty_sold DESC
              LIMIT 20",
            [$from, $to]
        );

        return [
            [
                ['key' => 'name', 'label' => 'Medicine', 'type' => 'text'],
                ['key' => 'qty_sold', 'label' => 'Units Sold', 'type' => 'number'],
                ['key' => 'revenue', 'label' => 'Revenue', 'type' => 'money'],
            ],
            $rows,
            $this->chart('bar', array_slice($rows, 0, 10), 'name', [['Units Sold', 'qty_sold', '#0d6efd']]),
            $this->makeSummary($this->totals($rows, ['qty_sold', 'revenue']), ['qty_sold' => 'Units sold', 'revenue' => 'Revenue']),
        ];
    }

    private function reportByPharmacist(string $from, string $to): array
    {
        $rows = $this->all(
            "SELECT u.id, u.name, u.username,
                    a.sales_count, a.gross,
                    COALESCE(b.returns_value, 0) AS returns_value,
                    a.gross - COALESCE(b.returns_value, 0) AS net
               FROM users u
               LEFT JOIN (
                    SELECT user_id, COUNT(*) AS sales_count, COALESCE(SUM(total), 0) AS gross
                      FROM sales
                     WHERE status = 'completed' AND DATE(sale_date) BETWEEN ? AND ?
                     GROUP BY user_id
               ) a ON a.user_id = u.id
               LEFT JOIN (
                    SELECT user_id, COALESCE(SUM(total), 0) AS returns_value
                      FROM returns
                     WHERE status IN ('approved','completed') AND DATE(return_date) BETWEEN ? AND ?
                     GROUP BY user_id
               ) b ON b.user_id = u.id
              WHERE a.user_id IS NOT NULL OR b.user_id IS NOT NULL
              ORDER BY a.gross DESC",
            [$from, $to, $from, $to]
        );

        return [
            [
                ['key' => 'name', 'label' => 'Pharmacist', 'type' => 'text'],
                ['key' => 'sales_count', 'label' => 'Sales', 'type' => 'number'],
                ['key' => 'gross', 'label' => 'Gross', 'type' => 'money'],
                ['key' => 'returns_value', 'label' => 'Returns', 'type' => 'money'],
                ['key' => 'net', 'label' => 'Net Sales', 'type' => 'money'],
            ],
            $rows,
            $this->chart('bar', $rows, 'name', [['Net Sales', 'net', '#fd7e14']]),
            $this->makeSummary($this->totals($rows, ['sales_count', 'gross', 'net']), ['sales_count' => 'Sales', 'gross' => 'Gross sales', 'net' => 'Net sales']),
        ];
    }

    private function reportByPayment(string $from, string $to): array
    {
        $rows = $this->all(
            "SELECT s.payment_method, COUNT(*) AS sales_count, COALESCE(SUM(s.total), 0) AS gross
               FROM sales s
              WHERE s.status = 'completed' AND DATE(s.sale_date) BETWEEN ? AND ?
              GROUP BY s.payment_method
              ORDER BY gross DESC",
            [$from, $to]
        );

        foreach ($rows as &$row) {
            $row['payment_label'] = self::PAYMENT_LABELS[$row['payment_method']] ?? $row['payment_method'];
        }
        unset($row);

        return [
            [
                ['key' => 'payment_label', 'label' => 'Payment Method', 'type' => 'text'],
                ['key' => 'sales_count', 'label' => 'Sales', 'type' => 'number'],
                ['key' => 'gross', 'label' => 'Gross', 'type' => 'money'],
            ],
            $rows,
            $this->chart('doughnut', $rows, 'payment_label', [['Gross', 'gross', '']]),
            $this->makeSummary($this->totals($rows, ['sales_count', 'gross']), ['sales_count' => 'Sales', 'gross' => 'Gross sales']),
        ];
    }

    private function reportSupplierPurchases(string $from, string $to): array
    {
        $rows = $this->all(
            "SELECT s.id, s.name,
                    COUNT(p.id) AS purchase_count,
                    COALESCE(SUM(p.total), 0) AS total,
                    COALESCE(SUM(p.amount_paid), 0) AS paid,
                    COALESCE(SUM(p.total - p.amount_paid), 0) AS balance
               FROM suppliers s
               LEFT JOIN purchases p
                      ON p.supplier_id = s.id
                     AND p.deleted_at IS NULL
                     AND p.purchase_date BETWEEN ? AND ?
              WHERE s.deleted_at IS NULL
              GROUP BY s.id, s.name
             HAVING COUNT(p.id) > 0
              ORDER BY total DESC",
            [$from, $to]
        );

        return [
            [
                ['key' => 'name', 'label' => 'Supplier', 'type' => 'text'],
                ['key' => 'purchase_count', 'label' => 'Purchases', 'type' => 'number'],
                ['key' => 'total', 'label' => 'Total', 'type' => 'money'],
                ['key' => 'paid', 'label' => 'Paid', 'type' => 'money'],
                ['key' => 'balance', 'label' => 'Balance', 'type' => 'money'],
            ],
            $rows,
            $this->chart('bar', $rows, 'name', [['Total', 'total', '#6f42c1']]),
            $this->makeSummary($this->totals($rows, ['purchase_count', 'total', 'paid', 'balance']), ['purchase_count' => 'Purchases', 'total' => 'Total purchased', 'paid' => 'Paid', 'balance' => 'Outstanding']),
        ];
    }

    private function reportCustomerBalances(string $from, string $to): array
    {
        $rows = $this->all(
            "SELECT c.id, c.name, c.phone, c.customer_type, c.balance, c.credit_limit,
                    (SELECT COUNT(*) FROM sales s WHERE s.customer_id = c.id AND s.status = 'completed') AS sales_count
               FROM customers c
              WHERE c.deleted_at IS NULL AND c.balance > 0
              ORDER BY c.balance DESC"
        );

        return [
            [
                ['key' => 'name', 'label' => 'Customer', 'type' => 'text'],
                ['key' => 'phone', 'label' => 'Phone', 'type' => 'text'],
                ['key' => 'customer_type', 'label' => 'Type', 'type' => 'badge'],
                ['key' => 'sales_count', 'label' => 'Total Sales', 'type' => 'number'],
                ['key' => 'balance', 'label' => 'Balance', 'type' => 'money'],
                ['key' => 'credit_limit', 'label' => 'Credit Limit', 'type' => 'money'],
            ],
            $rows,
            null,
            [
                ['label' => 'Customers owing', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total outstanding', 'value' => (float) array_sum(array_column($rows, 'balance')), 'format' => 'money'],
            ],
        ];
    }

    private function reportAttendance(string $from, string $to): array
    {
        $rows = $this->all(
            "SELECT e.id, e.employee_code, e.name, e.department, e.position,
                    COUNT(a.id) AS days_recorded,
                    COALESCE(SUM(CASE WHEN a.status = 'present'  THEN 1 ELSE 0 END), 0) AS present,
                    COALESCE(SUM(CASE WHEN a.status = 'late'     THEN 1 ELSE 0 END), 0) AS late,
                    COALESCE(SUM(CASE WHEN a.status = 'half_day' THEN 1 ELSE 0 END), 0) AS half_days,
                    COALESCE(SUM(CASE WHEN a.status = 'absent'   THEN 1 ELSE 0 END), 0) AS absent,
                    COALESCE(SUM(CASE WHEN a.status = 'on_leave' THEN 1 ELSE 0 END), 0) AS leaves,
                    COALESCE(SUM(a.hours_worked), 0) AS total_hours
               FROM employees e
               LEFT JOIN attendance a
                      ON a.employee_id = e.id
                     AND a.date BETWEEN ? AND ?
              WHERE e.deleted_at IS NULL
              GROUP BY e.id, e.employee_code, e.name, e.department, e.position
             HAVING COUNT(a.id) > 0
              ORDER BY total_hours DESC, e.name ASC",
            [$from, $to]
        );

        return [
            [
                ['key' => 'employee_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'name', 'label' => 'Employee', 'type' => 'text'],
                ['key' => 'department', 'label' => 'Department', 'type' => 'text'],
                ['key' => 'days_recorded', 'label' => 'Days', 'type' => 'number'],
                ['key' => 'present', 'label' => 'Present', 'type' => 'number'],
                ['key' => 'late', 'label' => 'Late', 'type' => 'number'],
                ['key' => 'half_days', 'label' => 'Half Days', 'type' => 'number'],
                ['key' => 'absent', 'label' => 'Absent', 'type' => 'number'],
                ['key' => 'leaves', 'label' => 'Leave', 'type' => 'number'],
                ['key' => 'total_hours', 'label' => 'Hours', 'type' => 'number'],
            ],
            $rows,
            $this->chart('bar', $rows, 'name', [['Hours Worked', 'total_hours', '#0dcaf0']]),
            $this->makeSummary($this->totals($rows, ['days_recorded', 'total_hours']), ['days_recorded' => 'Recorded days', 'total_hours' => 'Hours worked']),
        ];
    }

    private function reportPayroll(string $from, string $to): array
    {
        $rows = $this->all(
            "SELECT pr.id, e.employee_code, e.name,
                    pr.pay_period_start, pr.pay_period_end,
                    pr.basic_salary, pr.allowances, pr.overtime_pay, pr.deductions, pr.net_salary,
                    pr.payment_date, pr.payment_method, pr.status
               FROM payroll pr
               JOIN employees e ON e.id = pr.employee_id
              WHERE pr.pay_period_end BETWEEN ? AND ?
                AND pr.status != 'cancelled'
              ORDER BY pr.pay_period_start DESC, pr.id DESC",
            [$from, $to]
        );

        foreach ($rows as &$row) {
            $row['period'] = $row['pay_period_start'] . ' → ' . $row['pay_period_end'];
        }
        unset($row);

        return [
            [
                ['key' => 'period', 'label' => 'Pay Period', 'type' => 'text'],
                ['key' => 'employee_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'name', 'label' => 'Employee', 'type' => 'text'],
                ['key' => 'basic_salary', 'label' => 'Basic', 'type' => 'money'],
                ['key' => 'allowances', 'label' => 'Allowances', 'type' => 'money'],
                ['key' => 'overtime_pay', 'label' => 'Overtime', 'type' => 'money'],
                ['key' => 'deductions', 'label' => 'Deductions', 'type' => 'money'],
                ['key' => 'net_salary', 'label' => 'Net', 'type' => 'money'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'badge'],
            ],
            $rows,
            null,
            [
                ['label' => 'Pay slips', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Gross total', 'value' => $this->sum($rows, 'basic_salary') + $this->sum($rows, 'allowances') + $this->sum($rows, 'overtime_pay'), 'format' => 'money'],
                ['label' => 'Net total', 'value' => $this->sum($rows, 'net_salary'), 'format' => 'money'],
            ],
        ];
    }

    // --------------------------------------------------------------- helpers

    /**
     * Build a Chart.js-friendly chart description from rows.
     */
    private function chart(string $type, array $rows, string $labelKey, array $datasets): ?array
    {
        if ($rows === []) {
            return null;
        }

        $built = [];
        foreach ($datasets as [$label, $key, $color]) {
            $built[] = [
                'label' => $label,
                'data'  => array_map(static fn (array $r) => (float) ($r[$key] ?? 0), $rows),
                'color' => $color,
            ];
        }

        return [
            'type'    => $type,
            'labels'  => array_map(static fn (array $r) => (string) ($r[$labelKey] ?? ''), $rows),
            'datasets'=> $built,
        ];
    }

    private function totals(array $rows, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = array_sum(array_map(static fn (array $r) => (float) ($r[$key] ?? 0), $rows));
        }
        return $out;
    }

    private function sum(array $rows, string $key): float
    {
        return array_sum(array_map(static fn (array $r) => (float) ($r[$key] ?? 0), $rows));
    }

    private function makeSummary(array $totals, array $labels): array
    {
        $countKeys = ['sales_count', 'units_sold', 'purchase_count', 'expense_count', 'days_recorded',
                      'present', 'late', 'half_days', 'absent', 'leaves', 'total_hours', 'qty_sold'];

        $summary = [];
        foreach ($labels as $key => $label) {
            $format = in_array($key, $countKeys, true) ? 'number' : 'money';
            $summary[] = ['label' => $label, 'value' => $totals[$key], 'format' => $format];
        }
        return $summary;
    }

    /** Fallback for an unknown report method — never returns fabricated data. */
    private function reportFallback(string $from, string $to): array
    {
        return [[], [], null, []];
    }

    /**
     * Helper: fetch all rows with bound parameters.
     */
    private function all(string $sql, array $params = []): array
    {
        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}