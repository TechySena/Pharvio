<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Auth;
use Pharvio\Core\Database;
use PDO;

/**
 * Customer data layer (Phase 9).
 *
 * Handles customer CRUD (soft delete only — a customer with sales or payment
 * history must survive for financial integrity), balance maintenance and the
 * customer payment ledger.
 *
 * The stored `customers.balance` is the authoritative outstanding amount. It is
 * credited during a credit sale (Phase 10) and debited by `recordPayment()`.
 * Payments are always backed by a `customer_payments` row so the ledger can be
 * re-audited (Phase 12 accounting).
 */
final class CustomerService
{
    // ------------------------------------------------------------------ reads

    /**
     * Paginated customer list with search / status filter.
     *
     * @param array $filters ['q'=>string, 'status'=>string]
     * @return array{items: array, total: int, page: int, per_page: int, pages: int}
     */
    public function list(array $filters = [], int $page = 1, int $perPage = 10): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $where = ['c.deleted_at IS NULL'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(c.name LIKE ? OR c.phone LIKE ? OR c.email LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like);
        }

        $status = (string) ($filters['status'] ?? '');
        if ($status !== '' && in_array($status, ['active', 'inactive'], true)) {
            $where[] = 'c.status = ?';
            $params[] = $status;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM customers c WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            "SELECT c.*,
                    COALESCE(s.sales_count, 0)    AS sales_count,
                    COALESCE(s.sales_total, 0)    AS sales_total,
                    COALESCE(p.payments_count, 0) AS payments_count,
                    COALESCE(p.payments_total, 0) AS payments_total
               FROM customers c
               LEFT JOIN (
                    SELECT customer_id,
                           COUNT(*)     AS sales_count,
                           SUM(total)   AS sales_total
                      FROM sales
                     WHERE customer_id IS NOT NULL
                       AND status <> 'void'
                       AND status <> 'returned'
                     GROUP BY customer_id
               ) s ON s.customer_id = c.id
               LEFT JOIN (
                    SELECT customer_id,
                           COUNT(*)     AS payments_count,
                           SUM(amount)  AS payments_total
                      FROM customer_payments
                     GROUP BY customer_id
               ) p ON p.customer_id = c.id
              WHERE $whereSql
              ORDER BY c.name ASC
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
     * A single customer with its aggregate ledger summary.
     */
    public function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            "SELECT c.*,
                    COALESCE(s.sales_count, 0)    AS sales_count,
                    COALESCE(s.sales_total, 0)    AS sales_total,
                    COALESCE(s.sales_paid, 0)     AS sales_paid,
                    COALESCE(p.payments_count, 0) AS payments_count,
                    COALESCE(p.payments_total, 0) AS payments_total
               FROM customers c
               LEFT JOIN (
                    SELECT customer_id,
                           COUNT(*)                   AS sales_count,
                           SUM(total)                 AS sales_total,
                           SUM(amount_paid)           AS sales_paid
                      FROM sales
                     WHERE customer_id IS NOT NULL
                       AND status <> 'void'
                       AND status <> 'returned'
                     GROUP BY customer_id
               ) s ON s.customer_id = c.id
               LEFT JOIN (
                    SELECT customer_id,
                           COUNT(*)     AS payments_count,
                           SUM(amount)  AS payments_total
                      FROM customer_payments
                     GROUP BY customer_id
               ) p ON p.customer_id = c.id
              WHERE c.id = ? AND c.deleted_at IS NULL
              LIMIT 1"
        );
        $stmt->execute([$id]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC);

        return $customer === false ? null : $customer;
    }

    /**
     * Active customers for dropdowns (POS, receipts, reports).
     */
    public function activeOptions(): array
    {
        return Database::connection()->query(
            "SELECT id, name, phone, customer_type
               FROM customers
              WHERE status = 'active' AND deleted_at IS NULL
              ORDER BY name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Sales ledger rows for a customer (chronological, newest first).
     */
    public function sales(int $id): array
    {
        $stmt = Database::connection()->prepare(
            "SELECT s.id, s.receipt_number, s.sale_date, s.total, s.amount_paid,
                    (s.total - s.amount_paid)              AS outstanding,
                    s.payment_method, s.payment_status, s.status,
                    u.username AS user_username
               FROM sales s
               LEFT JOIN users u ON u.id = s.user_id
              WHERE s.customer_id = ?
                AND s.status <> 'void'
                AND s.status <> 'returned'
              ORDER BY s.sale_date DESC, s.id DESC
              LIMIT 100"
        );
        $stmt->execute([$id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Payment ledger rows for a customer (newest first).
     */
    public function payments(int $id): array
    {
        $stmt = Database::connection()->prepare(
            "SELECT cp.id, cp.amount, cp.payment_method, cp.reference,
                    cp.payment_date, cp.notes, cp.created_at,
                    u.username AS user_username
               FROM customer_payments cp
               LEFT JOIN users u ON u.id = cp.user_id
              WHERE cp.customer_id = ?
              ORDER BY cp.payment_date DESC, cp.id DESC
              LIMIT 200"
        );
        $stmt->execute([$id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ----------------------------------------------------------------- writes

    public function create(array $data): int
    {
        $stmt = Database::connection()->prepare(
            "INSERT INTO customers
                (name, phone, email, address, date_of_birth, customer_type,
                 credit_limit, balance, status, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0.00, ?, ?)"
        );
        $stmt->execute([
            $data['name'],
            $this->nullable($data['phone'] ?? null),
            $this->nullable($data['email'] ?? null),
            $this->nullable($data['address'] ?? null),
            $this->nullableDate($data['date_of_birth'] ?? null),
            $data['customer_type'] ?? 'walk_in',
            $data['credit_limit'] ?? '0.00',
            $data['status'] ?? 'active',
            $this->nullable($data['notes'] ?? null),
        ]);

        return (int) Database::connection()->lastInsertId();
    }

    public function update(int $id, array $data): void
    {
        $stmt = Database::connection()->prepare(
            "UPDATE customers SET
                name = ?, phone = ?, email = ?, address = ?, date_of_birth = ?,
                customer_type = ?, credit_limit = ?, status = ?, notes = ?
              WHERE id = ? AND deleted_at IS NULL"
        );
        $stmt->execute([
            $data['name'],
            $this->nullable($data['phone'] ?? null),
            $this->nullable($data['email'] ?? null),
            $this->nullable($data['address'] ?? null),
            $this->nullableDate($data['date_of_birth'] ?? null),
            $data['customer_type'] ?? 'walk_in',
            $data['credit_limit'] ?? '0.00',
            $data['status'] ?? 'active',
            $this->nullable($data['notes'] ?? null),
            $id,
        ]);
    }

    /**
     * Soft-delete a customer. Refused when sales or payment history exists.
     */
    public function delete(int $id): bool
    {
        $stmt = Database::connection()->prepare(
            'SELECT (SELECT COUNT(*) FROM sales WHERE customer_id = ? AND status <> ?)
                  + (SELECT COUNT(*) FROM customer_payments WHERE customer_id = ?) AS total'
        );
        $stmt->execute([$id, 'void', $id]);

        if ((int) $stmt->fetchColumn() > 0) {
            return false;
        }

        $stmt = Database::connection()->prepare(
            "UPDATE customers SET deleted_at = NOW(), status = 'inactive' WHERE id = ?"
        );
        $stmt->execute([$id]);
        return true;
    }

    /**
     * Add credit to a customer's balance (called when a credit/partial sale is
     * recorded in Phase 10). Returns the new balance.
     */
    public function applyCredit(int $id, string $amount): float
    {
        $stmt = Database::connection()->prepare(
            'UPDATE customers SET balance = balance + ? WHERE id = ? AND deleted_at IS NULL'
        );
        $stmt->execute([$amount, $id]);
        return (float) $this->currentBalance($id);
    }

    /**
     * Record a customer payment against the outstanding balance.
     *
     * @return array{ok: bool, message: string, balance: float}
     */
    public function recordPayment(int $id, array $data): array
    {
        $pdo = Database::connection();
        $amount = (string) ($data['amount'] ?? '0');

        if (!is_numeric($amount) || (float) $amount <= 0) {
            return ['ok' => false, 'message' => 'Enter a payment amount greater than zero.', 'balance' => 0.0];
        }

        // Normalise to 2dp string to avoid floating point drift.
        $amount = number_format((float) $amount, 2, '.', '');

        $customer = $this->find($id);
        if ($customer === null) {
            return ['ok' => false, 'message' => 'Customer not found.', 'balance' => 0.0];
        }

        if ($this->cmpMoney($amount, (string) $customer['balance']) > 0) {
            return [
                'ok'      => false,
                'message' => 'Amount exceeds the outstanding balance of ' . number_format((float) $customer['balance'], 2) . '.',
                'balance' => (float) $customer['balance'],
            ];
        }

        $method = (string) ($data['payment_method'] ?? 'cash');
        if (!in_array($method, ['cash', 'mobile_money', 'card', 'bank_transfer'], true)) {
            $method = 'cash';
        }

        $paymentDate = trim((string) ($data['payment_date'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate)) {
            $paymentDate = date('Y-m-d');
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO customer_payments
                    (customer_id, amount, payment_method, reference, payment_date, notes, user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $id,
                $amount,
                $method,
                $this->nullable($data['reference'] ?? null),
                $paymentDate,
                $this->nullable($data['notes'] ?? null),
                (int) Auth::id(),
            ]);

            $stmt = $pdo->prepare(
                'UPDATE customers SET balance = balance - ? WHERE id = ? AND deleted_at IS NULL'
            );
            $stmt->execute([$amount, $id]);

            $newBalance = $this->currentBalance($id);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            error_log('Customer payment failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'The payment could not be recorded. Please try again.', 'balance' => 0.0];
        }

        return [
            'ok'      => true,
            'message' => 'Payment of ' . number_format((float) $amount, 2) . ' recorded. Outstanding balance is now ' . number_format($newBalance, 2) . '.',
            'balance' => $newBalance,
        ];
    }

    // ---------------------------------------------------------------- helpers

    private function currentBalance(int $id): float
    {
        $stmt = Database::connection()->prepare(
            'SELECT balance FROM customers WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        return (float) $stmt->fetchColumn();
    }

    private function nullable(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value !== '' ? $value : null;
    }

    /**
     * Compare two DECIMAL strings: -1, 0, 1 (integer cents, no float drift).
     */
    private function cmpMoney(string $a, string $b): int
    {
        $ca = (int) round(((float) $a) * 100);
        $cb = (int) round(((float) $b) * 100);
        return $ca <=> $cb;
    }

    private function nullableDate(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        if ($value === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        return $value;
    }
}