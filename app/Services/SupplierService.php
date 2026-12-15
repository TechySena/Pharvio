<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Database;
use PDO;

/**
 * Supplier data layer (Phase 8).
 *
 * Handles supplier CRUD (soft delete only — suppliers with purchase or batch
 * history must survive for financial integrity) and financial aggregates:
 * total purchased, total paid and the outstanding supplier balance.
 *
 * The balance is always derived from the purchases table
 * (SUM(total - amount_paid)), never stored, so it can never drift.
 */
final class SupplierService
{
    // ------------------------------------------------------------------ reads

    /**
     * Paginated supplier list with search / status filter.
     *
     * @param array $filters ['q'=>string, 'status'=>string]
     * @return array{items: array, total: int, page: int, per_page: int, pages: int}
     */
    public function list(array $filters = [], int $page = 1, int $perPage = 10): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $where = ['s.deleted_at IS NULL'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(s.name LIKE ? OR s.contact_person LIKE ? OR s.email LIKE ? OR s.phone LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like);
        }

        $status = (string) ($filters['status'] ?? '');
        if ($status !== '' && in_array($status, ['active', 'inactive'], true)) {
            $where[] = 's.status = ?';
            $params[] = $status;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM suppliers s WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            "SELECT s.*,
                    COALESCE(p.orders, 0)     AS orders_count,
                    COALESCE(p.purchased, 0)  AS purchased_total,
                    COALESCE(p.paid, 0)       AS paid_total,
                    (COALESCE(p.purchased, 0) - COALESCE(p.paid, 0)) AS balance
               FROM suppliers s
               LEFT JOIN (
                   SELECT supplier_id,
                          COUNT(*)                                   AS orders,
                          SUM(total)                                 AS purchased,
                          SUM(amount_paid)                           AS paid
                     FROM purchases
                    WHERE deleted_at IS NULL
                      AND status <> 'cancelled'
                    GROUP BY supplier_id
               ) p ON p.supplier_id = s.id
              WHERE $whereSql
              ORDER BY s.name ASC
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
     * A single supplier with its financial summary.
     */
    public function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            "SELECT s.*,
                    COALESCE(p.orders, 0)     AS orders_count,
                    COALESCE(p.purchased, 0)  AS purchased_total,
                    COALESCE(p.paid, 0)       AS paid_total,
                    (COALESCE(p.purchased, 0) - COALESCE(p.paid, 0)) AS balance
               FROM suppliers s
               LEFT JOIN (
                   SELECT supplier_id,
                          COUNT(*)                                   AS orders,
                          SUM(total)                                 AS purchased,
                          SUM(amount_paid)                           AS paid
                     FROM purchases
                    WHERE deleted_at IS NULL
                      AND status <> 'cancelled'
                    GROUP BY supplier_id
               ) p ON p.supplier_id = s.id
              WHERE s.id = ? AND s.deleted_at IS NULL
              LIMIT 1"
        );
        $stmt->execute([$id]);
        $supplier = $stmt->fetch(PDO::FETCH_ASSOC);

        return $supplier === false ? null : $supplier;
    }

    /**
     * Active suppliers for dropdowns (purchase create, batch create).
     */
    public function activeOptions(): array
    {
        return Database::connection()->query(
            "SELECT id, name, phone FROM suppliers
              WHERE status = 'active' AND deleted_at IS NULL
              ORDER BY name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    // ----------------------------------------------------------------- writes

    public function create(array $data): int
    {
        $stmt = Database::connection()->prepare(
            'INSERT INTO suppliers
                (name, contact_person, email, phone, address, city, region, tax_id, notes, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $data['name'],
            $this->nullable($data['contact_person'] ?? null),
            $this->nullable($data['email'] ?? null),
            $this->nullable($data['phone'] ?? null),
            $this->nullable($data['address'] ?? null),
            $this->nullable($data['city'] ?? null),
            $this->nullable($data['region'] ?? null),
            $this->nullable($data['tax_id'] ?? null),
            $this->nullable($data['notes'] ?? null),
            $data['status'] ?? 'active',
        ]);

        return (int) Database::connection()->lastInsertId();
    }

    public function update(int $id, array $data): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE suppliers SET
                name = ?, contact_person = ?, email = ?, phone = ?, address = ?,
                city = ?, region = ?, tax_id = ?, notes = ?, status = ?
              WHERE id = ? AND deleted_at IS NULL'
        );
        $stmt->execute([
            $data['name'],
            $this->nullable($data['contact_person'] ?? null),
            $this->nullable($data['email'] ?? null),
            $this->nullable($data['phone'] ?? null),
            $this->nullable($data['address'] ?? null),
            $this->nullable($data['city'] ?? null),
            $this->nullable($data['region'] ?? null),
            $this->nullable($data['tax_id'] ?? null),
            $this->nullable($data['notes'] ?? null),
            $data['status'] ?? 'active',
            $id,
        ]);
    }

    /**
     * Soft-delete a supplier. Refused when purchase or batch history exists.
     */
    public function delete(int $id): bool
    {
        $stmt = Database::connection()->prepare(
            'SELECT (SELECT COUNT(*) FROM purchases WHERE supplier_id = ? AND deleted_at IS NULL)
                  + (SELECT COUNT(*) FROM medicine_batches WHERE supplier_id = ?) AS total'
        );
        $stmt->execute([$id, $id]);

        if ((int) $stmt->fetchColumn() > 0) {
            return false;
        }

        $stmt = Database::connection()->prepare(
            "UPDATE suppliers SET deleted_at = NOW(), status = 'inactive' WHERE id = ?"
        );
        $stmt->execute([$id]);
        return true;
    }

    // ---------------------------------------------------------------- helpers

    private function nullable(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value !== '' ? $value : null;
    }
}