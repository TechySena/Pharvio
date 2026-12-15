<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Database;
use PDO;

/**
 * Medicine catalogue data layer.
 *
 * Handles:
 *  - paginated, filterable medicine list (search across name/generic/brand/barcode/SKU)
 *  - full medicine CRUD (soft delete only — transaction history must survive)
 *  - medicine categories and units CRUD (blocked while still referenced)
 *  - lightweight stock summary per medicine (sum of available/low batches)
 */
final class MedicineService
{
    private const VALID_STATUSES = ['active', 'inactive', 'discontinued'];

    // ------------------------------------------------------------------ reads

    /**
     * List medicines with search, filters and pagination.
     *
     * @param array $filters ['q' => string, 'category_id' => int|null, 'status' => string|null]
     * @return array{items: array, total: int, page: int, per_page: int, pages: int}
     */
    public function list(array $filters = [], int $page = 1, int $perPage = 10): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $where = ['m.deleted_at IS NULL'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(m.name LIKE ? OR m.generic_name LIKE ? OR m.brand LIKE ? OR m.barcode LIKE ? OR m.sku LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like, $like);
        }

        $categoryId = (int) ($filters['category_id'] ?? 0);
        if ($categoryId > 0) {
            $where[] = 'm.category_id = ?';
            $params[] = $categoryId;
        }

        if (isset($filters['status']) && in_array($filters['status'], self::VALID_STATUSES, true)) {
            $where[] = 'm.status = ?';
            $params[] = $filters['status'];
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM medicines m WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            "SELECT m.*, c.name AS category_name, c.description AS category_description,
                    u.name AS unit_name, u.abbreviation AS unit_abbr,
                    COALESCE(bs.qty, 0) AS stock_qty, COUNT(b.id) AS batch_count
               FROM medicines m
               LEFT JOIN medicine_categories c ON c.id = m.category_id
               LEFT JOIN medicine_units u     ON u.id = m.unit_id
               LEFT JOIN (
                   SELECT medicine_id,
                          SUM(CASE WHEN status IN ('available','low') THEN quantity ELSE 0 END) AS qty
                     FROM medicine_batches
                    GROUP BY medicine_id
               ) bs ON bs.medicine_id = m.id
               LEFT JOIN medicine_batches b ON b.medicine_id = m.id
              WHERE $whereSql
              GROUP BY m.id
              ORDER BY m.name ASC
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
            "SELECT m.*, c.name AS category_name, u.name AS unit_name, u.abbreviation AS unit_abbr
               FROM medicines m
               LEFT JOIN medicine_categories c ON c.id = m.category_id
               LEFT JOIN medicine_units u     ON u.id = m.unit_id
              WHERE m.id = ? AND m.deleted_at IS NULL
              LIMIT 1"
        );
        $stmt->execute([$id]);
        $medicine = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($medicine === false) {
            return null;
        }

        // Current available stock + total batch record count.
        $stockStmt = Database::connection()->prepare(
            "SELECT COALESCE(SUM(CASE WHEN status IN ('available','low') THEN quantity ELSE 0 END), 0) AS qty,
                    COUNT(*) AS batches
               FROM medicine_batches
              WHERE medicine_id = ?"
        );
        $stockStmt->execute([$id]);
        $stock = $stockStmt->fetch(PDO::FETCH_ASSOC);

        $medicine['stock_qty'] = (int) $stock['qty'];
        $medicine['batch_count'] = (int) $stock['batches'];

        return $medicine;
    }

    // ----------------------------------------------------------------- writes

    /**
     * Create a medicine. Returns the new id.
     *
     * @throws \PDOException on duplicate SKU/barcode or invalid FK
     */
    public function create(array $data): int
    {
        $stmt = Database::connection()->prepare(
            'INSERT INTO medicines
                (category_id, unit_id, name, generic_name, brand, dosage_form, strength,
                 barcode, sku, description, is_prescription, reorder_level,
                 cost_price, selling_price, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $data['category_id'] ?: null,
            $data['unit_id'] ?: null,
            $data['name'],
            $data['generic_name'] ?? null,
            $data['brand'] ?? null,
            $data['dosage_form'] ?? null,
            $data['strength'] ?? null,
            $data['barcode'] ?: null,
            $data['sku'] ?: null,
            $data['description'] !== '' ? $data['description'] : null,
            (int) ($data['is_prescription'] ?? 0),
            (int) ($data['reorder_level'] ?? 10),
            $data['cost_price'] ?? 0,
            $data['selling_price'] ?? 0,
            $data['status'] ?? 'active',
        ]);

        return (int) Database::connection()->lastInsertId();
    }

    public function update(int $id, array $data): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE medicines SET
                category_id = ?, unit_id = ?, name = ?, generic_name = ?, brand = ?,
                dosage_form = ?, strength = ?, barcode = ?, sku = ?, description = ?,
                is_prescription = ?, reorder_level = ?, cost_price = ?, selling_price = ?,
                status = ?
              WHERE id = ? AND deleted_at IS NULL'
        );
        $stmt->execute([
            $data['category_id'] ?: null,
            $data['unit_id'] ?: null,
            $data['name'],
            $data['generic_name'] ?? null,
            $data['brand'] ?? null,
            $data['dosage_form'] ?? null,
            $data['strength'] ?? null,
            $data['barcode'] ?: null,
            $data['sku'] ?: null,
            $data['description'] !== '' ? $data['description'] : null,
            (int) ($data['is_prescription'] ?? 0),
            (int) ($data['reorder_level'] ?? 10),
            $data['cost_price'] ?? 0,
            $data['selling_price'] ?? 0,
            $data['status'] ?? 'active',
            $id,
        ]);
    }

    /**
     * Soft-delete a medicine. A hard delete is refused when the medicine has
     * any transaction history (sales, purchases or batches).
     */
    public function delete(int $id, bool $force = false): bool
    {
        $uses = Database::connection()->prepare(
            'SELECT (SELECT COUNT(*) FROM sale_items WHERE medicine_id = ?)
                  + (SELECT COUNT(*) FROM purchase_items WHERE medicine_id = ?)
                  + (SELECT COUNT(*) FROM medicine_batches WHERE medicine_id = ?) AS total'
        );
        $uses->execute([$id, $id, $id]);
        $total = (int) $uses->fetchColumn();

        if ($total > 0 && !$force) {
            return false;
        }

        $stmt = Database::connection()->prepare('UPDATE medicines SET deleted_at = NOW(), status = ? WHERE id = ?');
        $stmt->execute([$force ? 'discontinued' : 'inactive', $id]);
        return true;
    }

    // ------------------------------------------------------------------ categories

    /**
     * Active medicines with current stock — used by the inventory adjustment
     * form dropdown so the cashier can pick a medicine then its batches.
     */
    public function activeForInventory(): array
    {
        return Database::connection()->query(
            "SELECT m.id, m.name, m.generic_name, m.brand, m.strength, m.sku, m.reorder_level,
                    m.cost_price, m.selling_price,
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

    public function categories(): array
    {
        return Database::connection()->query(
            'SELECT c.id, c.name, c.description,
                    (SELECT COUNT(*) FROM medicines m WHERE m.category_id = c.id AND m.deleted_at IS NULL) AS medicine_count,
                    (SELECT COUNT(*) FROM medicines m WHERE m.category_id = c.id AND m.deleted_at IS NULL AND m.status = "active") AS active_count
               FROM medicine_categories c
              ORDER BY c.name ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createCategory(string $name, ?string $description = null): int
    {
        $stmt = Database::connection()->prepare(
            'INSERT INTO medicine_categories (name, description) VALUES (?, ?)'
        );
        $stmt->execute([$name, $description !== '' ? $description : null]);
        return (int) Database::connection()->lastInsertId();
    }

    public function updateCategory(int $id, string $name, ?string $description = null): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE medicine_categories SET name = ?, description = ? WHERE id = ?'
        );
        $stmt->execute([$name, $description !== '' ? $description : null, $id]);
    }

    /**
     * Delete a category. Refused while any medicine references it.
     */
    public function deleteCategory(int $id): bool
    {
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM medicines WHERE category_id = ? AND deleted_at IS NULL'
        );
        $stmt->execute([$id]);
        if ((int) $stmt->fetchColumn() > 0) {
            return false;
        }

        $stmt = Database::connection()->prepare('DELETE FROM medicine_categories WHERE id = ?');
        $stmt->execute([$id]);
        return true;
    }

    // ------------------------------------------------------------------ units

    public function units(): array
    {
        return Database::connection()->query(
            'SELECT u.id, u.name, u.abbreviation,
                    (SELECT COUNT(*) FROM medicines m WHERE m.unit_id = u.id AND m.deleted_at IS NULL) AS medicine_count
               FROM medicine_units u
              ORDER BY u.name ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createUnit(string $name, string $abbreviation): int
    {
        $stmt = Database::connection()->prepare(
            'INSERT INTO medicine_units (name, abbreviation) VALUES (?, ?)'
        );
        $stmt->execute([$name, $abbreviation]);
        return (int) Database::connection()->lastInsertId();
    }

    public function updateUnit(int $id, string $name, string $abbreviation): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE medicine_units SET name = ?, abbreviation = ? WHERE id = ?'
        );
        $stmt->execute([$name, $abbreviation, $id]);
    }

    /**
     * Delete a unit. Refused while any medicine references it.
     */
    public function deleteUnit(int $id): bool
    {
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM medicines WHERE unit_id = ? AND deleted_at IS NULL'
        );
        $stmt->execute([$id]);
        if ((int) $stmt->fetchColumn() > 0) {
            return false;
        }

        $stmt = Database::connection()->prepare('DELETE FROM medicine_units WHERE id = ?');
        $stmt->execute([$id]);
        return true;
    }
}