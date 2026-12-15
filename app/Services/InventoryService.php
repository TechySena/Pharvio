<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Auth;
use Pharvio\Core\Database;
use PDO;
use Throwable;

/**
 * Inventory level aggregates + stock adjustment engine (Phase 6).
 *
 *  - `levels()`            per-medicine stock levels (qty, cost value, batches)
 *  - `movements()`         stock-movement history with filters & pagination
 *  - `adjust()`            ATOMIC stock adjustments. Outgoing adjustments
 *                          (`adjustment_out`, `damaged`, `expired`) deduct stock
 *                          using FIRST-EXPIRY-FIRST-OUT across batches.
 *  - `lowStock/expired/expiring`  alert-style inventories
 *
 * Every stock change produces a stock_movements row and refreshes the affected
 * batches' status. All stock-changing operations run inside a DB transaction
 * with row locks (SELECT ... FOR UPDATE) to stay safe under concurrency.
 */
final class InventoryService
{
    public const IN_TYPES = ['adjustment_in'];

    public const OUT_TYPES = ['adjustment_out', 'damaged', 'expired'];

    public const ALL_TYPES = ['adjustment_in', 'adjustment_out', 'damaged', 'expired'];

    // ------------------------------------------------------------------ reads

    /**
     * Aggregate inventory statistics for the inventory overview cards.
     */
    public function summary(): array
    {
        $pdo = Database::connection();

        $available = $pdo->query(
            "SELECT COALESCE(SUM(CASE WHEN status IN ('available','low') THEN quantity ELSE 0 END), 0)  AS units,
                    COALESCE(SUM(CASE WHEN status IN ('available','low') THEN quantity * cost_price ELSE 0 END), 0) AS value
               FROM medicine_batches"
        )->fetch(PDO::FETCH_ASSOC);

        return [
            'total_medicines' => (int) $this->scalar(
                "SELECT COUNT(*) FROM medicines WHERE deleted_at IS NULL"
            ),
            'total_units'     => (int) $available['units'],
            'stock_value'     => (float) $available['value'],
            'low_stock_count' => (int) $this->scalar(
                "SELECT COUNT(*)
                   FROM (
                       SELECT m.id, m.reorder_level, COALESCE(t.qty, 0) AS qty
                         FROM medicines m
                         LEFT JOIN (
                             SELECT medicine_id, SUM(CASE WHEN status IN ('available','low') THEN quantity ELSE 0 END) AS qty
                               FROM medicine_batches GROUP BY medicine_id
                         ) t ON t.medicine_id = m.id
                        WHERE m.deleted_at IS NULL
                          AND COALESCE(t.qty, 0) <= m.reorder_level
                   ) low_items"
            ),
            'out_of_stock' => (int) $this->scalar(
                "SELECT COUNT(*)
                   FROM (
                       SELECT m.id, COALESCE(t.qty, 0) AS qty
                         FROM medicines m
                         LEFT JOIN (
                             SELECT medicine_id, SUM(CASE WHEN status IN ('available','low') THEN quantity ELSE 0 END) AS qty
                               FROM medicine_batches GROUP BY medicine_id
                         ) t ON t.medicine_id = m.id
                        WHERE m.deleted_at IS NULL
                          AND COALESCE(t.qty, 0) <= 0
                   ) out_items"
            ),
            'expired_units' => (int) $this->scalar(
                "SELECT COALESCE(SUM(b.quantity), 0)
                   FROM medicine_batches b
                  WHERE b.expiry_date <= CURDATE() AND b.quantity > 0"
            ),
            'expired_batches' => (int) $this->scalar(
                "SELECT COUNT(*)
                   FROM medicine_batches b
                  WHERE b.expiry_date <= CURDATE() AND b.quantity > 0"
            ),
            'expiring_7'     => $this->expiringCount(7),
            'expiring_30'    => $this->expiringCount(30),
            'expiring_60'    => $this->expiringCount(60),
            'expiring_90'    => $this->expiringCount(90),
        ];
    }

    /**
     * Per-medicine stock levels with search, stock-status filter & pagination.
     *
     * @param array $filters ['q'=>string, 'category_id'=>int, 'stock_status'=>string]
     */
    public function levels(array $filters = [], int $page = 1, int $perPage = 15): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $where = ['m.deleted_at IS NULL'];
        $params = [];
        $having = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(m.name LIKE ? OR m.generic_name LIKE ? OR m.brand LIKE ? OR m.sku LIKE ? OR m.barcode LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like, $like);
        }

        $categoryId = (int) ($filters['category_id'] ?? 0);
        if ($categoryId > 0) {
            $where[] = 'm.category_id = ?';
            $params[] = $categoryId;
        }

        $stockStatus = (string) ($filters['stock_status'] ?? '');
        $having = match ($stockStatus) {
            'low'      => ['COALESCE(t.qty, 0) > 0', 'COALESCE(t.qty, 0) <= m.reorder_level'],
            'out'      => ['COALESCE(t.qty, 0) = 0'],
            'expiring' => ['COALESCE(x.min_expiry, DATE_ADD(CURDATE(), INTERVAL 1000 DAY)) <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)'],
            'expired'  => ['COALESCE(x.has_expired, 0) = 1'],
            default    => [],
        };

        $whereSql = implode(' AND ', $where);
        $havingSql = $having === [] ? '' : 'HAVING ' . implode(' AND ', $having);

        $countStmt = Database::connection()->prepare(
            "SELECT COUNT(*)
               FROM medicines m
              WHERE $whereSql"
        );
        $countStmt->execute($params);

        $stmt = Database::connection()->prepare(
            "SELECT m.id, m.name, m.generic_name, m.brand, m.sku, m.barcode,
                    m.reorder_level, m.status AS medicine_status,
                    c.name AS category_name,
                    COALESCE(t.qty, 0) AS stock_qty,
                    COALESCE(t.value, 0) AS stock_value,
                    COALESCE(t.batch_count, 0) AS batch_count,
                    x.min_expiry, x.has_expired
               FROM medicines m
               LEFT JOIN medicine_categories c ON c.id = m.category_id
               LEFT JOIN (
                   SELECT medicine_id,
                          SUM(CASE WHEN status IN ('available','low') THEN quantity ELSE 0 END)            AS qty,
                          SUM(CASE WHEN status IN ('available','low') THEN quantity * cost_price ELSE 0 END) AS value,
                          COUNT(*) AS batch_count
                     FROM medicine_batches
                    GROUP BY medicine_id
               ) t ON t.medicine_id = m.id
               LEFT JOIN (
                   SELECT medicine_id,
                          MIN(CASE WHEN expiry_date > CURDATE() THEN expiry_date END)                    AS min_expiry,
                          MAX(CASE WHEN expiry_date <= CURDATE() AND quantity > 0 THEN 1 ELSE 0 END) AS has_expired
                     FROM medicine_batches
                    GROUP BY medicine_id
               ) x ON x.medicine_id = m.id
              WHERE $whereSql
              GROUP BY m.id
              $havingSql
              ORDER BY m.name ASC
              LIMIT ? OFFSET ?"
        );

        // COUNT(*) over the same row set, including the HAVING filter.
        $countRows = Database::connection()->prepare(
            "SELECT m.id
               FROM medicines m
               LEFT JOIN (
                   SELECT medicine_id,
                          SUM(CASE WHEN status IN ('available','low') THEN quantity ELSE 0 END) AS qty
                     FROM medicine_batches GROUP BY medicine_id
               ) t ON t.medicine_id = m.id
               LEFT JOIN (
                   SELECT medicine_id,
                          MIN(CASE WHEN expiry_date > CURDATE() THEN expiry_date END)                    AS min_expiry,
                          MAX(CASE WHEN expiry_date <= CURDATE() AND quantity > 0 THEN 1 ELSE 0 END) AS has_expired
                     FROM medicine_batches GROUP BY medicine_id
               ) x ON x.medicine_id = m.id
              WHERE $whereSql
              GROUP BY m.id
              $havingSql"
        );
        $countRows->execute($params);
        $total = count($countRows->fetchAll(PDO::FETCH_COLUMN));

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
     * All batches belonging to a medicine (for expandable inventory rows).
     */
    public function batchBreakdown(int $medicineId): array
    {
        $stmt = Database::connection()->prepare(
            "SELECT b.id, b.batch_number, b.expiry_date, b.quantity, b.cost_price,
                    b.selling_price, b.status,
                    DATEDIFF(b.expiry_date, CURDATE()) AS days_left,
                    s.name AS supplier_name
               FROM medicine_batches b
               LEFT JOIN suppliers s ON s.id = b.supplier_id
              WHERE b.medicine_id = ?
              ORDER BY b.expiry_date ASC, b.id ASC"
        );
        $stmt->execute([$medicineId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Stock-movement history with filters and pagination.
     *
     * @param array $filters ['q'=>string, 'movement_type'=>string, 'date_from'=>string, 'date_to'=>string]
     */
    public function movements(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $where = [];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(m.name LIKE ? OR b.batch_number LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like);
        }

        $type = (string) ($filters['movement_type'] ?? '');
        if ($type !== '' && in_array($type, self::ALL_TYPES, true)) {
            $where[] = 'sm.movement_type = ?';
            $params[] = $type;
        }

        $dateFrom = (string) ($filters['date_from'] ?? '');
        if ($dateFrom !== '' && $this->isDate($dateFrom)) {
            $where[] = 'DATE(sm.created_at) >= ?';
            $params[] = $dateFrom;
        }

        $dateTo = (string) ($filters['date_to'] ?? '');
        if ($dateTo !== '' && $this->isDate($dateTo)) {
            $where[] = 'DATE(sm.created_at) <= ?';
            $params[] = $dateTo;
        }

        $whereSql = $where === [] ? '1=1' : implode(' AND ', $where);

        $countStmt = Database::connection()->prepare(
            "SELECT COUNT(*)
               FROM stock_movements sm
               JOIN medicines m         ON m.id = sm.medicine_id
               JOIN medicine_batches b  ON b.id = sm.batch_id
              WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            "SELECT sm.*, m.name AS medicine_name, m.sku, b.batch_number, u.name AS user_name
               FROM stock_movements sm
               JOIN medicines m         ON m.id = sm.medicine_id
               JOIN medicine_batches b  ON b.id = sm.batch_id
               LEFT JOIN users u        ON u.id = sm.user_id
              WHERE $whereSql
              ORDER BY sm.created_at DESC, sm.id DESC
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

    // ------------------------------------------------------- alert inventories

    /**
     * Medicines whose total stock is at or below their reorder level.
     */
    public function lowStock(array $filters = [], int $page = 1, int $perPage = 15): array
    {
        $where = ['m.deleted_at IS NULL', 'COALESCE(t.qty, 0) <= m.reorder_level'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = 'm.name LIKE ?';
            $params[] = '%' . $q . '%';
        }
        $whereSql = implode(' AND ', $where);

        return $this->paginateIndex(
            "SELECT m.id, m.name, m.sku, m.reorder_level, COALESCE(t.qty, 0) AS stock_qty,
                    (m.reorder_level - COALESCE(t.qty, 0)) AS deficit
               FROM medicines m
               LEFT JOIN (
                   SELECT medicine_id, SUM(CASE WHEN status IN ('available','low') THEN quantity ELSE 0 END) AS qty
                     FROM medicine_batches GROUP BY medicine_id
               ) t ON t.medicine_id = m.id
              WHERE $whereSql
              GROUP BY m.id
              ORDER BY deficit DESC, m.name ASC",
            $params,
            $page,
            $perPage
        );
    }

    /**
     * Batches past their expiry date that still hold stock.
     */
    public function expired(array $filters = [], int $page = 1, int $perPage = 15): array
    {
        $where = ['b.expiry_date <= CURDATE()', 'b.quantity > 0'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(m.name LIKE ? OR b.batch_number LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like);
        }
        $whereSql = implode(' AND ', $where);

        return $this->paginateIndex(
            "SELECT b.id, b.medicine_id, b.batch_number, b.expiry_date, b.quantity, b.cost_price,
                    m.name AS medicine_name, m.sku,
                    DATEDIFF(CURDATE(), b.expiry_date) AS days_ago
               FROM medicine_batches b
               JOIN medicines m ON m.id = b.medicine_id
              WHERE $whereSql
              ORDER BY b.expiry_date ASC, b.id ASC",
            $params,
            $page,
            $perPage
        );
    }

    /**
     * Batches expiring within the next N days (not yet expired).
     */
    public function expiring(int $withinDays, array $filters = [], int $page = 1, int $perPage = 15): array
    {
        $withinDays = max(1, min(365, $withinDays));

        $where = ['b.expiry_date > CURDATE()', 'b.quantity > 0'];
        $where[] = 'b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)';
        $params = [$withinDays];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(m.name LIKE ? OR b.batch_number LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like);
        }
        $whereSql = implode(' AND ', $where);

        return $this->paginateIndex(
            "SELECT b.id, b.medicine_id, b.batch_number, b.expiry_date, b.quantity, b.cost_price,
                    m.name AS medicine_name, m.sku, m.reorder_level,
                    DATEDIFF(b.expiry_date, CURDATE()) AS days_left
               FROM medicine_batches b
               JOIN medicines m ON m.id = b.medicine_id
              WHERE $whereSql
              ORDER BY b.expiry_date ASC, b.id ASC",
            $params,
            $page,
            $perPage
        );
    }

    // ------------------------------------------------------------- adjustment

    /**
     * Apply an ATOMIC stock adjustment.
     *
     * @param array $data [
     *   'medicine_id' => int, 'type' => 'adjustment_in|adjustment_out|damaged|expired',
     *   'quantity' => int, 'batch_id' => int (0 = auto-FEFO for outgoing),
     *   'notes' => string
     * ]
     * @return array{ok: bool, message: string, movements: array}
     * @throws \PDOException
     */
    public function adjust(array $data): array
    {
        $type = (string) ($data['type'] ?? '');
        $quantity = max(1, (int) ($data['quantity'] ?? 0));
        $medicineId = (int) ($data['medicine_id'] ?? 0);
        $batchId = (int) ($data['batch_id'] ?? 0);
        $notes = trim((string) ($data['notes'] ?? ''));

        if (!in_array($type, self::ALL_TYPES, true)) {
            return ['ok' => false, 'message' => 'Invalid adjustment type.', 'movements' => []];
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            // Medicine must exist, be active and not deleted.
            $medStmt = $pdo->prepare(
                "SELECT id, name, reorder_level, status FROM medicines
                  WHERE id = ? AND deleted_at IS NULL LIMIT 1"
            );
            $medStmt->execute([$medicineId]);
            $medicine = $medStmt->fetch(PDO::FETCH_ASSOC);

            if ($medicine === false) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Medicine not found.', 'movements' => []];
            }
            if ($medicine['status'] !== 'active') {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'This medicine is not active and cannot receive stock adjustments.', 'movements' => []];
            }

            $reference = 'stock_adjustment';
            $movements = [];

            if (in_array($type, self::IN_TYPES, true)) {
                $movements = $this->adjustIn($pdo, $medicine, $batchId, $quantity, $type, $notes, $reference);
            } else {
                $movements = $this->adjustOut($pdo, $medicine, $batchId, $quantity, $type, $notes, $reference);
            }

            $pdo->commit();

            return [
                'ok'        => true,
                'message'   => 'Stock adjusted successfully.',
                'movements' => $movements,
            ];
        } catch (StockAdjustmentException $e) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => $e->getMessage(), 'movements' => []];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // ---------------------------------------------------------- FEFO deduction

    /**
     * Incoming adjustment — add stock to a specific batch.
     *
     * @throws StockAdjustmentException
     */
    private function adjustIn(object $pdo, array $medicine, int $batchId, int $quantity, string $type, string $notes, string $reference): array
    {
        $stmt = $pdo->prepare(
            "SELECT id, batch_number, quantity, expiry_date, cost_price, status
               FROM medicine_batches
              WHERE id = ? AND medicine_id = ?
               LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([$batchId, $medicine['id']]);
        $batch = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($batch === false) {
            throw new StockAdjustmentException('Select a valid batch for this medicine.');
        }
        if ($batch['status'] === 'disposed' || $batch['status'] === 'quarantined') {
            throw new StockAdjustmentException('This batch cannot receive stock in its current state.');
        }

        $previous = (int) $batch['quantity'];
        $new = $previous + $quantity;
        $status = (new BatchService())->computeStatus($new, (string) $batch['expiry_date'], (int) $medicine['reorder_level']);

        $stmt = $pdo->prepare('UPDATE medicine_batches SET quantity = ?, status = ? WHERE id = ?');
        $stmt->execute([$new, $status, $batch['id']]);

        $movement = $this->recordMovement($pdo, $medicine['id'], $batch['id'], $type, $quantity, $previous, $new, $batch['cost_price'], $reference, $medicine['id'], $notes);
        return [$movement];
    }

    /**
     * Outgoing adjustment — deduct stock using FEFO (earliest expiry first).
     *
     * If a specific batch is given it must hold enough stock itself.
     * Otherwise batches are consumed in expiry order across the medicine.
     *
     * @throws StockAdjustmentException
     */
    private function adjustOut(object $pdo, array $medicine, int $batchId, int $quantity, string $type, string $notes, string $reference): array
    {
        $movements = [];

        if ($batchId > 0) {
            $stmt = $pdo->prepare(
                "SELECT id, batch_number, quantity, expiry_date, cost_price, status
                   FROM medicine_batches
                  WHERE id = ? AND medicine_id = ?
                   LIMIT 1 FOR UPDATE"
            );
            $stmt->execute([$batchId, $medicine['id']]);
            $batch = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($batch === false) {
                throw new StockAdjustmentException('Select a valid batch for this medicine.');
            }

            // Expired stock may only be written off via the 'expired' movement.
            $isExpired = strtotime((string) $batch['expiry_date']) < strtotime(date('Y-m-d'));
            if ($type !== 'expired' && $isExpired) {
                throw new StockAdjustmentException('This batch has expired. Use the "Expired" adjustment type instead.');
            }
            if ($type === 'expired' && !$isExpired) {
                throw new StockAdjustmentException('This batch has not expired yet.');
            }

            if ((int) $batch['quantity'] < $quantity) {
                throw new StockAdjustmentException('Insufficient stock in batch ' . $batch['batch_number'] . '.');
            }

            $previous = (int) $batch['quantity'];
            $new = $previous - $quantity;
            $status = (new BatchService())->computeStatus($new, (string) $batch['expiry_date'], (int) $medicine['reorder_level']);

            $stmt = $pdo->prepare('UPDATE medicine_batches SET quantity = ?, status = ? WHERE id = ?');
            $stmt->execute([$new, $status, $batch['id']]);

            $movements[] = $this->recordMovement($pdo, $medicine['id'], $batch['id'], $type, $quantity, $previous, $new, $batch['cost_price'], $reference, $medicine['id'], $notes);
            return $movements;
        }

        // Auto FEFO: lock all sellable batches of this medicine, earliest expiry first.
        $stmt = $pdo->prepare(
            "SELECT id, batch_number, quantity, expiry_date, cost_price, status
               FROM medicine_batches
              WHERE medicine_id = ? AND quantity > 0
                AND expiry_date > CURDATE()
                AND status IN ('available','low')
              ORDER BY expiry_date ASC, id ASC
              FOR UPDATE"
        );
        $stmt->execute([$medicine['id']]);
        $batches = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // For the 'expired' type pick from expired batches with stock (FEFO order).
        if ($batches === [] && $type === 'expired') {
            $stmt = $pdo->prepare(
                "SELECT id, batch_number, quantity, expiry_date, cost_price, status
                   FROM medicine_batches
                  WHERE medicine_id = ? AND quantity > 0
                    AND expiry_date <= CURDATE()
                  ORDER BY expiry_date ASC, id ASC
                  FOR UPDATE"
            );
            $stmt->execute([$medicine['id']]);
            $batches = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $remaining = $quantity;

        // Delegate the "which batch, how much" decision to the shared FEFO
        // engine so the locked SELECT and the movement writes never drift from
        // the exact engine the automated suite exercises.
        $plan = FefoService::allocate($batches, $quantity, $type !== 'expired');

        foreach ($plan['lines'] as $line) {
            $batch    = $line['batch'];
            $take     = $line['take'];
            $previous = (int) $batch['quantity'];
            $new      = $previous - $take;
            $remaining -= $take;

            $status = (new BatchService())->computeStatus($new, (string) $batch['expiry_date'], (int) $medicine['reorder_level']);

            $stmt = $pdo->prepare('UPDATE medicine_batches SET quantity = ?, status = ? WHERE id = ?');
            $stmt->execute([$new, $status, $batch['id']]);

            $movements[] = $this->recordMovement($pdo, $medicine['id'], $batch['id'], $type, $take, $previous, $new, $batch['cost_price'], $reference, $medicine['id'], $notes);
        }

        if ($remaining > 0) {
            throw new StockAdjustmentException('Insufficient stock: ' . $remaining . ' more unit(s) needed than are available.');
        }

        return $movements;
    }

    // ------------------------------------------------------------ infrastructure

    private function recordMovement(
        object $pdo,
        int $medicineId,
        int $batchId,
        string $type,
        int $quantity,
        int $previous,
        int $new,
        string $unitCost,
        string $reference,
        int $referenceId,
        string $notes
    ): array {
        $stmt = $pdo->prepare(
            'INSERT INTO stock_movements
                (medicine_id, batch_id, movement_type, quantity, previous_quantity, new_quantity,
                 unit_cost, reference_type, reference_id, notes, user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $medicineId,
            $batchId,
            $type,
            $quantity,
            $previous,
            $new,
            $unitCost,
            $reference,
            $referenceId,
            $notes !== '' ? $notes : null,
            Auth::id(),
        ]);

        return [
            'batch_id' => $batchId,
            'quantity' => $quantity,
            'previous' => $previous,
            'new'      => $new,
            'type'     => $type,
        ];
    }

    private function expiringCount(int $days): int
    {
        return (int) $this->scalar(
            "SELECT COUNT(*)
               FROM medicine_batches b
              WHERE b.expiry_date > CURDATE()
                AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL $days DAY)
                AND b.quantity > 0"
        );
    }

    /** Shared pagination helper for the alert-style inventories. */
    private function paginateIndex(string $sql, array $params, int $page, int $perPage): array
    {
        $pdo = Database::connection();

        // Count rows for the same WHERE (the GROUP BY is preserved in $sql, so
        // wrap it in a derived table for a clean count).
        $countSql = 'SELECT COUNT(*) FROM (' . $sql . ') derived';
        $stmt = $pdo->prepare($countSql);
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();

        $stmt = $pdo->prepare($sql . ' LIMIT ? OFFSET ?');
        $offset = ($page - 1) * $perPage;
        $stmt->execute(array_merge($params, [$perPage, $offset]));

        return [
            'items'    => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'total'    => $total,
            'page'     => max(1, $page),
            'per_page' => $perPage,
            'pages'    => max(1, (int) ceil($total / $perPage)),
        ];
    }

    private function scalar(string $sql): float|int|string
    {
        $result = Database::connection()->query($sql)->fetchColumn();
        return is_numeric($result) ? $result + 0 : $result;
    }

    private function isDate(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;
    }
}

/**
 * Friendly, expected adjustment failure (rolled back, shown to the user).
 */
final class StockAdjustmentException extends \RuntimeException
{
}