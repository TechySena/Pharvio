<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Auth;
use Pharvio\Core\Database;
use PDO;
use Throwable;

/**
 * Medicine batch data layer (Phase 6).
 *
 * A batch is a single receipt/lot of a medicine with its own expiry date,
 * quantity, cost and selling price. Every created batch immediately produces
 * an `opening_stock` stock-movement record so the inventory trail is complete.
 *
 * Batch quantities are NEVER edited directly here — incoming stock is added by
 * creating a batch (or later via purchases), outgoing stock is removed through
 * StockAdjustments (InventoryService). Editing a batch only touches metadata
 * such as batch number, dates, prices, supplier and notes.
 */
final class BatchService
{
    public const VALID_STATUSES = ['available', 'low', 'depleted', 'expired', 'disposed', 'quarantined'];

    public const EXPIRY_FILTERS = ['expired', '7', '30', '60', '90'];

    // ------------------------------------------------------------------ reads

    /**
     * Paginated batch list with search / filters.
     *
     * @param array $filters ['q'=>string, 'medicine_id'=>int, 'status'=>string, 'expiry'=>string]
     * @return array{items: array, total: int, page: int, per_page: int, pages: int}
     */
    public function list(array $filters = [], int $page = 1, int $perPage = 15): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $where = [];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(b.batch_number LIKE ? OR m.name LIKE ? OR m.generic_name LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like);
        }

        $medicineId = (int) ($filters['medicine_id'] ?? 0);
        if ($medicineId > 0) {
            $where[] = 'b.medicine_id = ?';
            $params[] = $medicineId;
        }

        if (!empty($filters['status']) && in_array($filters['status'], self::VALID_STATUSES, true)) {
            $where[] = 'b.status = ?';
            $params[] = $filters['status'];
        }

        // Expiry windows are date-driven (never trust a stale stored status).
        $expiry = (string) ($filters['expiry'] ?? '');
        if ($expiry === 'expired') {
            $where[] = 'b.expiry_date <= CURDATE()';
        } elseif (in_array($expiry, ['7', '30', '60', '90'], true)) {
            $where[] = 'b.expiry_date > CURDATE()';
            $where[] = 'b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)';
            $params[] = (int) $expiry;
        }

        $whereSql = $where === [] ? '1=1' : implode(' AND ', $where);

        $countStmt = Database::connection()->prepare(
            "SELECT COUNT(*)
               FROM medicine_batches b
               JOIN medicines m ON m.id = b.medicine_id AND m.deleted_at IS NULL
              WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            "SELECT b.*, m.name AS medicine_name, m.sku, m.reorder_level,
                    m.is_prescription, s.name AS supplier_name,
                    u.name AS unit_name, u.abbreviation AS unit_abbr,
                    DATEDIFF(b.expiry_date, CURDATE()) AS days_left
               FROM medicine_batches b
               JOIN medicines m ON m.id = b.medicine_id AND m.deleted_at IS NULL
               LEFT JOIN suppliers s    ON s.id = b.supplier_id
               LEFT JOIN medicine_units u ON u.id = m.unit_id
              WHERE $whereSql
              ORDER BY b.expiry_date ASC, b.created_at DESC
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

    public function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            "SELECT b.*, m.name AS medicine_name, m.sku, m.reorder_level, m.status AS medicine_status,
                    m.is_prescription, c.name AS category_name, s.name AS supplier_name,
                    u.name AS unit_name, u.abbreviation AS unit_abbr,
                    DATEDIFF(b.expiry_date, CURDATE()) AS days_left
               FROM medicine_batches b
               JOIN medicines m ON m.id = b.medicine_id
               LEFT JOIN medicine_categories c ON c.id = m.category_id
               LEFT JOIN suppliers s            ON s.id = b.supplier_id
               LEFT JOIN medicine_units u       ON u.id = m.unit_id
              WHERE b.id = ?
              LIMIT 1"
        );
        $stmt->execute([$id]);
        $batch = $stmt->fetch(PDO::FETCH_ASSOC);

        return $batch === false ? null : $batch;
    }

    /**
     * Active (non-deleted) medicines for the batch creation dropdown.
     */
    public function activeMedicines(): array
    {
        return Database::connection()->query(
            "SELECT m.id, m.name, m.strength, m.sku, m.reorder_level,
                    COALESCE(t.qty, 0) AS stock_qty
               FROM medicines m
               LEFT JOIN (
                   SELECT medicine_id,
                          SUM(CASE WHEN status IN ('available','low') THEN quantity ELSE 0 END) AS qty
                     FROM medicine_batches
                    GROUP BY medicine_id
               ) t ON t.medicine_id = m.id
              WHERE m.deleted_at IS NULL AND m.status = 'active'
              ORDER BY m.name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Active suppliers for the batch dropdown.
     */
    public function suppliers(): array
    {
        return Database::connection()->query(
            "SELECT id, name, phone FROM suppliers WHERE status = 'active' ORDER BY name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Stock-movement history for a single batch.
     */
    public function movements(int $batchId): array
    {
        $stmt = Database::connection()->prepare(
            "SELECT sm.*, u.name AS user_name
               FROM stock_movements sm
               LEFT JOIN users u ON u.id = sm.user_id
              WHERE sm.batch_id = ?
              ORDER BY sm.created_at DESC, sm.id DESC"
        );
        $stmt->execute([$batchId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ----------------------------------------------------------------- writes

    /**
     * Create a batch and record its opening stock movement atomically.
     *
     * @throws \PDOException when the batch number already exists for the medicine
     */
    public function create(array $data): int
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $reorderLevel = $this->reorderLevel((int) $data['medicine_id']);
            $status = $this->computeStatus((int) $data['quantity'], (string) $data['expiry_date'], $reorderLevel);

            $stmt = $pdo->prepare(
                'INSERT INTO medicine_batches
                    (medicine_id, supplier_id, batch_number, manufacturing_date, expiry_date,
                     quantity, initial_quantity, cost_price, selling_price, status, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                (int) $data['medicine_id'],
                !empty($data['supplier_id']) ? (int) $data['supplier_id'] : null,
                trim((string) $data['batch_number']),
                !empty($data['manufacturing_date']) ? $data['manufacturing_date'] : null,
                $data['expiry_date'],
                (int) $data['quantity'],
                (int) $data['quantity'],
                $data['cost_price'],
                $data['selling_price'],
                $status,
                trim((string) $data['notes']) !== '' ? $data['notes'] : null,
            ]);
            $id = (int) $pdo->lastInsertId();

            $quantity = (int) $data['quantity'];
            $stmt = $pdo->prepare(
                'INSERT INTO stock_movements
                    (medicine_id, batch_id, movement_type, quantity, previous_quantity, new_quantity,
                     unit_cost, reference_type, reference_id, notes, user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                (int) $data['medicine_id'],
                $id,
                'opening_stock',
                $quantity,
                0,
                $quantity,
                $data['cost_price'],
                'batch',
                $id,
                'Opening stock — manually created batch ' . trim((string) $data['batch_number']),
                Auth::id(),
            ]);

            $pdo->commit();
            return $id;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Update batch metadata. Quantity is intentionally NOT editable here —
     * stock changes must flow through stock adjustments (or purchases later).
     */
    public function update(int $id, array $data): void
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $batch = $this->find($id);
            if ($batch === null) {
                throw new \RuntimeException('Batch not found.');
            }

            $reorderLevel = $this->reorderLevel((int) $batch['medicine_id']);
            $status = $this->computeStatus((int) $batch['quantity'], (string) $data['expiry_date'], $reorderLevel);

            $stmt = $pdo->prepare(
                'UPDATE medicine_batches SET
                    supplier_id = ?, batch_number = ?, manufacturing_date = ?, expiry_date = ?,
                    cost_price = ?, selling_price = ?, status = ?, notes = ?
                  WHERE id = ?'
            );
            $stmt->execute([
                !empty($data['supplier_id']) ? (int) $data['supplier_id'] : null,
                trim((string) $data['batch_number']),
                !empty($data['manufacturing_date']) ? $data['manufacturing_date'] : null,
                $data['expiry_date'],
                $data['cost_price'],
                $data['selling_price'],
                $status,
                trim((string) $data['notes']) !== '' ? $data['notes'] : null,
                $id,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Derive the canonical batch status from quantity, expiry and reorder level.
     */
    public function computeStatus(int $quantity, string $expiryDate, int $reorderLevel): string
    {
        if ($expiryDate !== '' && strtotime($expiryDate) < strtotime(date('Y-m-d'))) {
            return 'expired';
        }
        if ($quantity <= 0) {
            return 'depleted';
        }
        if ($quantity <= $reorderLevel) {
            return 'low';
        }
        return 'available';
    }

    public function medicineReorderLevel(int $medicineId): int
    {
        return $this->reorderLevel($medicineId);
    }

    private function reorderLevel(int $medicineId): int
    {
        $stmt = Database::connection()->prepare(
            'SELECT reorder_level FROM medicines WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$medicineId]);
        return (int) ($stmt->fetchColumn() ?: 0);
    }
}