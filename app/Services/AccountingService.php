<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Auth;
use Pharvio\Core\Database;
use PDO;

/**
 * Accounting data layer (Phase 12).
 *
 * Provides the financial overview (P&L, account balances, AR, inventory
 * value), CRUD for income / expenses / accounts, and a unified money-movement
 * ledger that stitches together sales payments, customer payments, income,
 * expenses and purchase payments.
 */
final class AccountingService
{
    // ------------------------------------------------------------------ overview

    /**
     * Full overview data: KPI cards, P&L breakdown, account balances and
     * the recent payments ledger.  Applies optional date range to sales,
     * income and expenses.
     *
     * @return array{kpis: array, pnl: array, accounts: array, ledger: array}
     */
    public function overview(string $dateFrom = '', string $dateTo = ''): array
    {
        $pdo = Database::connection();

        // --- Account balances (all-time, unaffected by date range) ---
        $accStmt = $pdo->query(
            "SELECT a.*,
                    COALESCE(i.inc, 0)  AS income_total,
                    COALESCE(e.exp, 0)  AS expense_total
               FROM accounts a
               LEFT JOIN (SELECT account_id, SUM(amount) AS inc FROM income GROUP BY account_id) i ON i.account_id = a.id
               LEFT JOIN (SELECT account_id, SUM(amount) AS exp FROM expenses GROUP BY account_id) e ON e.account_id = a.id
              WHERE a.status = 1
              ORDER BY a.is_default DESC, a.name ASC"
        );
        $accounts = [];
        foreach ($accStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $incomeTotal  = (float) $row['income_total'];
            $expenseTotal = (float) $row['expense_total'];
            $row['current_balance'] = (float) $row['opening_balance'] + $incomeTotal - $expenseTotal;
            $accounts[] = $row;
        }

        // --- Accounts receivable (all-time) ---
        $ar = (float) $pdo->query(
            "SELECT COALESCE(SUM(balance), 0) FROM customers WHERE deleted_at IS NULL AND balance > 0"
        )->fetchColumn();

        // --- Inventory value (all-time) ---
        $inv = (float) $pdo->query(
            "SELECT COALESCE(SUM(quantity * cost_price), 0) FROM medicine_batches WHERE quantity > 0"
        )->fetchColumn();

        // --- Date range: apply to P&L line items ---
        $salesParams   = [];
        $incomeParams  = [];
        $expenseParams = [];
        $whereSales    = [];
        $whereIncome   = [];
        $whereExpense  = [];

        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $whereSales[]   = 's.sale_date >= ?';
            $whereIncome[]  = 'i.income_date >= ?';
            $whereExpense[] = 'e.expense_date >= ?';
            $salesParams[]   = $dateFrom . ' 00:00:00';
            $incomeParams[]  = $dateFrom;
            $expenseParams[] = $dateFrom;
        }
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $whereSales[]   = 's.sale_date <= ?';
            $whereIncome[]  = 'i.income_date <= ?';
            $whereExpense[] = 'e.expense_date <= ?';
            $salesParams[]   = $dateTo . ' 23:59:59';
            $incomeParams[]  = $dateTo;
            $expenseParams[] = $dateTo;
        }

        // --- Sales revenue (net) ---
        $salesCond = $whereSales !== []
            ? implode(' AND ', $whereSales) . " AND s.status IN ('completed','returned')"
            : "s.status IN ('completed','returned')";
        $retWhere  = '';
        $retParams = [];
        if ($whereSales !== []) {
            $conditions = [];
            foreach ($whereSales as $cond) {
                $conditions[] = str_replace('s.sale_date', 'r.return_date', $cond);
            }
            $retWhere  = "WHERE r.status = 'completed' AND " . implode(' AND ', $conditions);
            $retParams = $salesParams;
        } else {
            $retWhere = "WHERE r.status = 'completed'";
        }

        $salesStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(s.total), 0) FROM sales s WHERE $salesCond"
        );
        $salesStmt->execute($salesParams);
        $salesRevenue = (float) $salesStmt->fetchColumn();

        $retStmt = $pdo->prepare("SELECT COALESCE(SUM(r.total), 0) FROM returns r $retWhere");
        $retStmt->execute($retParams);
        $returnsTotal = (float) $retStmt->fetchColumn();

        $netSales = $salesRevenue - $returnsTotal;

        // --- Other income ---
        $incWhere   = $whereIncome !== [] ? 'WHERE ' . implode(' AND ', $whereIncome) : '';
        $incStmt    = $pdo->prepare("SELECT COALESCE(SUM(i.amount), 0) FROM income i $incWhere");
        $incStmt->execute($incomeParams);
        $otherIncome = (float) $incStmt->fetchColumn();

        // --- COGS (cost of goods sold) ---
        $cogsStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(si.cost_price * (si.quantity - si.returned_qty)), 0)
               FROM sale_items si
               JOIN sales s ON s.id = si.sale_id
              WHERE $salesCond"
        );
        $cogsStmt->execute($salesParams);
        $cogs = (float) $cogsStmt->fetchColumn();

        // --- Operating expenses ---
        $expWhere  = $whereExpense !== [] ? 'WHERE ' . implode(' AND ', $whereExpense) : '';
        $expStmt   = $pdo->prepare("SELECT COALESCE(SUM(e.amount), 0) FROM expenses e $expWhere");
        $expStmt->execute($expenseParams);
        $opExpenses = (float) $expStmt->fetchColumn();

        // --- Net profit ---
        $grossProfit = $netSales - $cogs;
        $netProfit   = $netSales + $otherIncome - $cogs - $opExpenses;

        // --- Recent ledger (last 20 movements) ---
        $ledger = $this->ledger([], 1, 20)['items'];

        return [
            'kpis' => [
                'sales_revenue' => $salesRevenue,
                'returns_total' => $returnsTotal,
                'net_sales'     => $netSales,
                'other_income'  => $otherIncome,
                'total_income'  => $netSales + $otherIncome,
                'cogs'          => $cogs,
                'gross_profit'  => $grossProfit,
                'op_expenses'   => $opExpenses,
                'net_profit'    => $netProfit,
                'ar'            => $ar,
                'inventory'     => $inv,
            ],
            'accounts' => $accounts,
            'ledger'   => $ledger,
        ];
    }

    // ------------------------------------------------------------------ income

    public function incomeList(array $filters = [], int $page = 1, int $perPage = 15): array
    {
        $page    = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $where  = [];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(i.source LIKE ? OR i.description LIKE ? OR i.reference LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like);
        }

        $method = (string) ($filters['payment_method'] ?? '');
        if ($method !== '' && in_array($method, ['cash','mobile_money','card','bank_transfer','credit','other'], true)) {
            $where[] = 'i.payment_method = ?';
            $params[] = $method;
        }

        foreach (['date_from' => 'i.income_date >=', 'date_to' => 'i.income_date <='] as $key => $col) {
            $val = (string) ($filters[$key] ?? '');
            if ($val !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
                $where[] = "$col ?";
                $params[] = $val;
            }
        }

        $whereSql = $where === [] ? '1=1' : implode(' AND ', $where);

        $countStmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM income i WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            "SELECT i.*, a.name AS account_name, u.username AS user_username
               FROM income i
               LEFT JOIN accounts a ON a.id = i.account_id
               LEFT JOIN users u ON u.id = i.user_id
              WHERE $whereSql
              ORDER BY i.income_date DESC, i.id DESC
              LIMIT ? OFFSET ?"
        );
        $stmt->execute(array_merge($params, [$perPage, ($page - 1) * $perPage]));

        return [
            'items'    => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'pages'    => max(1, (int) ceil($total / $perPage)),
        ];
    }

    public function createIncome(array $data, int $userId): int
    {
        Database::connection()->prepare(
            "INSERT INTO income (account_id, user_id, amount, source, description, income_date, payment_method, reference)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $this->nullableInt($data['account_id'] ?? null),
            $userId,
            $data['amount'],
            $data['source'],
            $this->nullable($data['description'] ?? null),
            $data['income_date'],
            $data['payment_method'],
            $this->nullable($data['reference'] ?? null),
        ]);

        return (int) Database::connection()->lastInsertId();
    }

    // ------------------------------------------------------------------ expenses

    public function expenseList(array $filters = [], int $page = 1, int $perPage = 15): array
    {
        $page    = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $where  = [];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(e.category LIKE ? OR e.payee LIKE ? OR e.description LIKE ? OR e.reference LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like);
        }

        $method = (string) ($filters['payment_method'] ?? '');
        if ($method !== '' && in_array($method, ['cash','mobile_money','card','bank_transfer','other'], true)) {
            $where[] = 'e.payment_method = ?';
            $params[] = $method;
        }

        foreach (['date_from' => 'e.expense_date >=', 'date_to' => 'e.expense_date <='] as $key => $col) {
            $val = (string) ($filters[$key] ?? '');
            if ($val !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
                $where[] = "$col ?";
                $params[] = $val;
            }
        }

        $whereSql = $where === [] ? '1=1' : implode(' AND ', $where);

        $countStmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM expenses e WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            "SELECT e.*, a.name AS account_name, u.username AS user_username
               FROM expenses e
               LEFT JOIN accounts a ON a.id = e.account_id
               LEFT JOIN users u ON u.id = e.user_id
              WHERE $whereSql
              ORDER BY e.expense_date DESC, e.id DESC
              LIMIT ? OFFSET ?"
        );
        $stmt->execute(array_merge($params, [$perPage, ($page - 1) * $perPage]));

        return [
            'items'    => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'pages'    => max(1, (int) ceil($total / $perPage)),
        ];
    }

    public function createExpense(array $data, int $userId): int
    {
        Database::connection()->prepare(
            "INSERT INTO expenses (category, account_id, user_id, payee, amount, expense_date, payment_method, description, reference)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $data['category'] ?? 'other',
            $this->nullableInt($data['account_id'] ?? null),
            $userId,
            $this->nullable($data['payee'] ?? null),
            $data['amount'],
            $data['expense_date'],
            $data['payment_method'],
            $this->nullable($data['description'] ?? null),
            $this->nullable($data['reference'] ?? null),
        ]);

        return (int) Database::connection()->lastInsertId();
    }

    // ------------------------------------------------------------------ accounts

    public function accountsList(): array
    {
        $stmt = Database::connection()->query(
            "SELECT a.*,
                    COALESCE(i.inc, 0)  AS income_total,
                    COALESCE(e.exp, 0)  AS expense_total
               FROM accounts a
               LEFT JOIN (SELECT account_id, SUM(amount) AS inc FROM income GROUP BY account_id) i ON i.account_id = a.id
               LEFT JOIN (SELECT account_id, SUM(amount) AS exp FROM expenses GROUP BY account_id) e ON e.account_id = a.id
              WHERE a.status = 1
              ORDER BY a.is_default DESC, a.name ASC"
        );

        $accounts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['current_balance'] = (float) $row['opening_balance']
                                    + (float) $row['income_total']
                                    - (float) $row['expense_total'];
            $accounts[] = $row;
        }
        return $accounts;
    }

    public function accountOptions(): array
    {
        return Database::connection()->query(
            "SELECT id, name, type FROM accounts WHERE status = 1 ORDER BY is_default DESC, name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createAccount(array $data): int
    {
        Database::connection()->prepare(
            "INSERT INTO accounts (name, type, account_number, description, opening_balance, is_default)
             VALUES (?, ?, ?, ?, ?, ?)"
        )->execute([
            $data['name'],
            $data['type'] ?? 'cash',
            $this->nullable($data['account_number'] ?? null),
            $this->nullable($data['description'] ?? null),
            $data['opening_balance'] ?? '0.00',
            ($data['is_default'] ?? 0) ? 1 : 0,
        ]);

        return (int) Database::connection()->lastInsertId();
    }

    public function deleteAccount(int $id): bool
    {
        $account = Database::connection()->prepare(
            'SELECT id, is_default,
                    (SELECT COUNT(*) FROM income WHERE account_id = a.id)
                  + (SELECT COUNT(*) FROM expenses WHERE account_id = a.id) AS linked
               FROM accounts a
              WHERE a.id = ?'
        );
        $account->execute([$id]);
        $row = $account->fetch(PDO::FETCH_ASSOC);

        if ($row === false || (int) $row['is_default'] === 1 || (int) $row['linked'] > 0) {
            return false;
        }

        Database::connection()->prepare('UPDATE accounts SET status = 0 WHERE id = ?')->execute([$id]);
        return true;
    }

    // --------------------------------------------------------------- payments ledger

    /**
     * Unified money-movement ledger (last 100 rows by default).
     *
     * @return array{items: array, total: int, page: int, per_page: int, pages: int}
     */
    public function ledger(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $page    = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $where  = [];
        $params = [];

        $method = (string) ($filters['payment_method'] ?? '');
        if ($method !== '' && in_array($method, ['cash','mobile_money','card','bank_transfer','credit','other'], true)) {
            $where[] = "l.method = ?";
            $params[] = $method;
        }

        foreach (['date_from' => 'l.date >=', 'date_to' => 'l.date <='] as $key => $col) {
            $val = (string) ($filters[$key] ?? '');
            if ($val !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
                $where[] = "$col ?";
                $params[] = $val;
            }
        }

        $whereSql = $where === [] ? '1=1' : implode(' AND ', $where);

        // Total rows for pagination.
        $countStmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM (
                SELECT sp.paid_at AS date FROM sale_payments sp JOIN sales s ON s.id = sp.sale_id WHERE s.status <> 'void'
                UNION ALL
                SELECT cp.payment_date AS date FROM customer_payments cp
                UNION ALL
                SELECT i.income_date AS date FROM income i
                UNION ALL
                SELECT e.expense_date AS date FROM expenses e
                UNION ALL
                SELECT p.purchase_date AS date FROM purchases p WHERE p.amount_paid > 0
            ) l WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            "SELECT l.*
               FROM (
                SELECT sp.paid_at AS date, sp.id AS sid, s.receipt_number AS reference,
                       'Sale' AS category,
                       CASE WHEN sp.amount >= 0 THEN 'in' ELSE 'out' END AS direction,
                       sp.payment_method AS method, sp.amount
                  FROM sale_payments sp
                  JOIN sales s ON s.id = sp.sale_id
                 WHERE s.status <> 'void'

                UNION ALL

                SELECT cp.payment_date AS date, cp.id AS sid, cp.reference,
                       'Customer Payment' AS category, 'in' AS direction,
                       cp.payment_method AS method, cp.amount
                  FROM customer_payments cp

                UNION ALL

                SELECT i.income_date AS date, i.id AS sid, i.reference,
                       'Income' AS category, 'in' AS direction,
                       i.payment_method AS method, i.amount
                  FROM income i

                UNION ALL

                SELECT e.expense_date AS date, e.id AS sid, e.reference,
                       'Expense' AS category, 'out' AS direction,
                       e.payment_method AS method, e.amount
                  FROM expenses e

                UNION ALL

                SELECT p.purchase_date AS date, p.id AS sid, p.invoice_number AS reference,
                       'Purchase' AS category, 'out' AS direction,
                       p.payment_method AS method, p.amount_paid AS amount
                  FROM purchases p
                 WHERE p.amount_paid > 0
            ) l
            WHERE $whereSql
            ORDER BY l.date DESC, l.sid DESC
            LIMIT ? OFFSET ?"
        );
        $stmt->execute(array_merge($params, [$perPage, ($page - 1) * $perPage]));

        return [
            'items'    => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'pages'    => max(1, (int) ceil($total / $perPage)),
        ];
    }

    // ---------------------------------------------------------------- helpers

    private function nullable(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value !== '' ? $value : null;
    }

    private function nullableInt(mixed $value): ?int
    {
        $value = trim((string) ($value ?? ''));
        return $value !== '' ? (int) $value : null;
    }
}