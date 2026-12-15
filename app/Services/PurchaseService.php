<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Auth;
use Pharvio\Core\Database;
use PDO;
use PDOException;
use Throwable;

/**
 * Purchase data layer + atomic receiving engine (Phase 8).
 *
 * A purchase goes through two distinct steps:
 *
 *  1. STORE (pending)  — the order is recorded with its items. NO stock is
 *     touched and NO batches are created; the supplier balance for a declared
 *     total simply appears once the purchase exists.
 *
 *  2. RECEIVE — creates/extends the medicine batches and adds stock. This is
 *     the stock-change step and therefore runs inside a single transaction:
 *     the purchase row is locked (SELECT ... FOR UPDATE) so a purchase cannot
 *     be received twice or cancelled mid-receipt, then every item produces a
 *     batch (or tops up an existing batch with the same medicine + batch
 *     number) and a `purchase` stock-movement row. If any step fails the whole
 *     receipt rolls back — no partial stock.
 *
 * Payments simply raise `amount_paid`; the supplier balance is always derived
 * (total - amount_paid), never stored.
 */
final class PurchaseService
{
    public const STATUS_ORDER = ['pending', 'received', 'partial', 'completed', 'cancelled'];

    // ------------------------------------------------------------------ reads

    /**
     * Paginated purchase list with filters.
     *
     * @param array $filters ['q'=>string, 'supplier_id'=>int, 'status'=>string, 'date_from'=>string, 'date_to'=>string]
     * @return array{items: array, total: int, page: int, per_page: int, pages: int}
     */
    public function list(array $filters = [], int $page = 1, int $perPage = 15): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $where = ['pu.deleted_at IS NULL'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(pu.invoice_number LIKE ? OR s.name LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like);
        }

        $supplierId = (int) ($filters['supplier_id'] ?? 0);
        if ($supplierId > 0) {
            $where[] = 'pu.supplier_id = ?';
            $params[] = $supplierId;
        }

        $status = (string) ($filters['status'] ?? '');
        if ($status !== '' && in_array($status, self::STATUS_ORDER, true)) {
            $where[] = 'pu.status = ?';
            $params[] = $status;
        }

        $dateFrom = (string) ($filters['date_from'] ?? '');
        if ($dateFrom !== '' && $this->isDate($dateFrom)) {
            $where[] = 'pu.purchase_date >= ?';
            $params[] = $dateFrom;
        }

        $dateTo = (string) ($filters['date_to'] ?? '');
        if ($dateTo !== '' && $this->isDate($dateTo)) {
            $where[] = 'pu.purchase_date <= ?';
            $params[] = $dateTo;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = Database::connection()->prepare(
            "SELECT COUNT(*)
               FROM purchases pu
               JOIN suppliers s ON s.id = pu.supplier_id
              WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            "SELECT pu.*, s.name AS supplier_name,
                    (pu.total - pu.amount_paid) AS balance,
                    u.name AS user_name, u.username AS user_username
               FROM purchases pu
               JOIN suppliers s ON s.id = pu.supplier_id
               LEFT JOIN users u ON u.id = pu.user_id
              WHERE $whereSql
              ORDER BY pu.purchase_date DESC, pu.id DESC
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
     * A single purchase with its items.
     */
    public function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            "SELECT pu.*, s.name AS supplier_name, s.phone AS supplier_phone,
                    u.name AS user_name, u.username AS user_username,
                    (pu.total - pu.amount_paid) AS balance
               FROM purchases pu
               JOIN suppliers s ON s.id = pu.supplier_id
               LEFT JOIN users u ON u.id = pu.user_id
              WHERE pu.id = ? AND pu.deleted_at IS NULL
              LIMIT 1"
        );
        $stmt->execute([$id]);
        $purchase = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($purchase === false) {
            return null;
        }

        $purchase['items'] = $this->items($id);
        return $purchase;
    }

    /**
     * Items of a purchase, joined with medicine + received batch details.
     */
    public function items(int $purchaseId): array
    {
        $stmt = Database::connection()->prepare(
            "SELECT pi.*, m.name AS medicine_name, m.sku, m.generic_name, m.strength,
                    u.name AS unit_name, u.abbreviation AS unit_abbr,
                    b.batch_number AS received_batch, b.id AS batch_id
               FROM purchase_items pi
               JOIN medicines m ON m.id = pi.medicine_id
               LEFT JOIN medicine_units u   ON u.id = m.unit_id
               LEFT JOIN medicine_batches b ON b.id = pi.batch_id
              WHERE pi.purchase_id = ?
              ORDER BY pi.id ASC"
        );
        $stmt->execute([$purchaseId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * The next sequential invoice number, e.g. PO-20260916-0007.
     */
    public function nextInvoiceNumber(string $prefix = 'PO'): string
    {
        $datePart = date('Ymd');

        $stmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM purchases
              WHERE invoice_number LIKE ?"
        );
        $stmt->execute([$prefix . '-' . $datePart . '-%']);
        $seq = (int) $stmt->fetchColumn() + 1;

        return $prefix . '-' . $datePart . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    // ----------------------------------------------------------------- writes

    /**
     * Record a purchase order (status always `pending` on create; no stock).
     *
     * Validates supplier existence and every line item against the medicine
     * catalogue before inserting the purchase header + items atomically.
     *
     * @return array{ok: bool, message: string, id: int|null, errors: array}
     */
    public function create(array $data): array
    {
        $errors = $this->validateCreate($data);
        if ($errors !== []) {
            return ['ok' => false, 'message' => 'Please fix the highlighted fields.', 'id' => null, 'errors' => $errors];
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $supplierId = (int) $data['supplier_id'];
            $items = $this->normaliseItems($data['items'] ?? []);

            $subtotal = $this->sumMoney(array_map(fn(array $i): string => $i['line_total'], $items));
            $discount = $this->money($data['discount'] ?? 0) ?? '0.00';
            $tax      = $this->money($data['tax'] ?? 0) ?? '0.00';
            $total    = $this->money($subtotal - $discount + $tax) ?? '0.00';
            $amountPaid = $this->money($data['amount_paid'] ?? 0) ?? '0.00';

            if ($this->cmp($amountPaid, $total) > 0) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Amount paid cannot exceed the purchase total.', 'id' => null, 'errors' => []];
            }

            $invoice = trim((string) ($data['invoice_number'] ?? ''));
            if ($invoice === '') {
                $invoice = $this->nextInvoiceNumber();
            }

            $stmt = $pdo->prepare(
                'INSERT INTO purchases
                    (invoice_number, supplier_id, user_id, purchase_date, subtotal, discount, tax,
                     total, amount_paid, payment_method, status, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $invoice,
                $supplierId,
                Auth::id(),
                $data['purchase_date'],
                $subtotal,
                $discount,
                $tax,
                $total,
                $amountPaid,
                $data['payment_method'] ?? 'credit',
                'pending',
                $this->nullable($data['notes'] ?? null),
            ]);
            $purchaseId = (int) $pdo->lastInsertId();

            $itemStmt = $pdo->prepare(
                'INSERT INTO purchase_items
                    (purchase_id, medicine_id, batch_number, quantity, cost_price, selling_price, expiry_date, line_total)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($items as $item) {
                $itemStmt->execute([
                    $purchaseId,
                    $item['medicine_id'],
                    $this->nullable($item['batch_number'] ?? null),
                    $item['quantity'],
                    $item['cost_price'],
                    $item['selling_price'],
                    $this->nullableDate($item['expiry_date'] ?? null),
                    $item['line_total'],
                ]);
            }

            $pdo->commit();

            return ['ok' => true, 'message' => 'Purchase order created. Receive the goods to add them to stock.', 'id' => $purchaseId, 'errors' => []];
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('Purchase create failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'The purchase could not be saved. Please try again.', 'id' => null, 'errors' => []];
        }
    }

    /**
     * Receive the goods of a pending purchase: create/top-up batches, add stock
     * and record `purchase` stock movements — all atomically.
     *
     * @return array{ok: bool, message: string, movements: int}
     */
    public function receive(int $purchaseId): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $purchase = $this->lockPurchase($pdo, $purchaseId);
            if ($purchase === null) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Purchase not found.', 'movements' => 0];
            }

            if ($purchase['status'] === 'cancelled') {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'This purchase has been cancelled and cannot be received.', 'movements' => 0];
            }
            if ($purchase['status'] !== 'pending') {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'This purchase has already been received.', 'movements' => 0];
            }

            $items = $this->lockedItems($pdo, $purchaseId);
            if ($items === []) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'This purchase has no items to receive.', 'movements' => 0];
            }

            $movementCount = 0;
            $batchService = new BatchService();
            $medicine = [
                'reorder_level' => 0,
            ];

            $batchQry = $pdo->prepare(
                "SELECT id, quantity, cost_price, selling_price, status, expiry_date
                   FROM medicine_batches
                  WHERE medicine_id = ? AND batch_number = ?
                  LIMIT 1 FOR UPDATE"
            );
            $insertBatch = $pdo->prepare(
                'INSERT INTO medicine_batches
                    (medicine_id, supplier_id, purchase_item_id, batch_number, manufacturing_date, expiry_date,
                     quantity, initial_quantity, cost_price, selling_price, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $updateBatchStock = $pdo->prepare(
                'UPDATE medicine_batches SET quantity = ?, cost_price = ?, selling_price = ?, status = ? WHERE id = ?'
            );
            $movementStmt = $pdo->prepare(
                'INSERT INTO stock_movements
                    (medicine_id, batch_id, movement_type, quantity, previous_quantity, new_quantity,
                     unit_cost, reference_type, reference_id, notes, user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );

            foreach ($items as $item) {
                $quantity = (int) $item['quantity'];
                $batchNumber = trim((string) ($item['batch_number'] ?? ''));
                if ($batchNumber === '') {
                    $batchNumber = 'BATCH-' . $purchaseId . '-' . (int) $item['id'];
                }
                $batchNumber = mb_substr($batchNumber, 0, 100);
                $expiryDate = (string) $item['expiry_date'];
                $cost = (string) $item['cost_price'];
                $selling = (string) $item['selling_price'];

                $reorderLevel = $batchService->medicineReorderLevel((int) $item['medicine_id']);
                $medicine['reorder_level'] = $reorderLevel;

                // Existing batch with the same medicine + batch number receives a top-up.
                $batchQry->execute([(int) $item['medicine_id'], $batchNumber]);
                $existing = $batchQry->fetch(PDO::FETCH_ASSOC);

                if ($existing !== false) {
                    $previous = (int) $existing['quantity'];
                    $new = $previous + $quantity;
                    $status = $batchService->computeStatus($new, (string) $existing['expiry_date'], $reorderLevel);

                    $updateBatchStock->execute([$new, $cost, $selling, $status, (int) $existing['id']]);
                    $batchId = (int) $existing['id'];
                } else {
                    $status = $batchService->computeStatus($quantity, $expiryDate, $reorderLevel);
                    $insertBatch->execute([
                        (int) $item['medicine_id'],
                        (int) $purchase['supplier_id'],
                        (int) $item['id'],
                        $batchNumber,
                        null,
                        $this->nullableDate($expiryDate),
                        $quantity,
                        $quantity,
                        $cost,
                        $selling,
                        $status,
                    ]);
                    $batchId = (int) $pdo->lastInsertId();
                    $previous = 0;
                    $new = $quantity;
                }

                $movementStmt->execute([
                    (int) $item['medicine_id'],
                    $batchId,
                    'purchase',
                    $quantity,
                    $previous,
                    $new,
                    $cost,
                    'purchase',
                    $purchaseId,
                    'Purchase ' . $purchase['invoice_number'] . ' — received ' . $quantity . ' unit(s)',
                    Auth::id(),
                ]);
                $movementCount++;

                // Link the item to the batch it produced.
                $pdo->prepare('UPDATE purchase_items SET batch_id = ? WHERE id = ?')
                    ->execute([$batchId, (int) $item['id']]);
            }

            $finalStatus = ($this->cmp((string) $purchase['amount_paid'], (string) $purchase['total']) >= 0)
                ? 'completed'
                : 'received';

            $pdo->prepare(
                "UPDATE purchases SET status = ?, received_at = NOW() WHERE id = ?"
            )->execute([$finalStatus, $purchaseId]);

            $pdo->commit();

            return ['ok' => true, 'message' => 'Purchase received. Stock updated and batches created.', 'movements' => $movementCount];
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('Purchase receive failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'The purchase could not be received. Please try again.', 'movements' => 0];
        }
    }

    /**
     * Record an additional payment against a purchase.
     *
     * @return array{ok: bool, message: string}
     */
    public function pay(int $purchaseId, string $amount, string $method = 'cash'): array
    {
        $amount = $this->money($amount);
        if ($amount === null || $this->cmp($amount, '0.00') <= 0) {
            return ['ok' => false, 'message' => 'Enter a payment amount greater than zero.'];
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $purchase = $this->lockPurchase($pdo, $purchaseId);
            if ($purchase === null) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Purchase not found.'];
            }
            if ($purchase['status'] === 'cancelled') {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'A cancelled purchase cannot receive payments.'];
            }

            $outstanding = $this->money((string) ($purchase['total'] - $purchase['amount_paid'])) ?? '0.00';
            if ($this->cmp($amount, $outstanding) > 0) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Amount exceeds the outstanding balance of ' . money($outstanding) . '.'];
            }

            $newPaid = $this->money((string) ($purchase['amount_paid'] + $amount)) ?? '0.00';

            $pdo->prepare(
                'UPDATE purchases SET amount_paid = ?, payment_method = ? WHERE id = ?'
            )->execute([$newPaid, $method, $purchaseId]);

            // If the goods were already received and this payment settles the
            // order, mark it completed.
            if ($purchase['status'] === 'received' && $this->cmp($newPaid, (string) $purchase['total']) >= 0) {
                $pdo->prepare("UPDATE purchases SET status = 'completed' WHERE id = ?")->execute([$purchaseId]);
            }

            $pdo->commit();

            return ['ok' => true, 'message' => 'Payment of ' . money($amount) . ' recorded. New balance: ' . money($this->money((string) ($purchase['total'] - $newPaid)) ?? '0.00'), 'balance' => $this->money((string) ($purchase['total'] - $newPaid)) ?? '0.00'];
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('Purchase payment failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'The payment could not be recorded. Please try again.'];
        }
    }

    /**
     * Cancel a purchase that has not been received.
     *
     * @return array{ok: bool, message: string}
     */
    public function cancel(int $purchaseId): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $purchase = $this->lockPurchase($pdo, $purchaseId);
            if ($purchase === null) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Purchase not found.'];
            }
            if ($purchase['status'] !== 'pending') {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Only pending purchases can be cancelled.'];
            }

            $pdo->prepare("UPDATE purchases SET status = 'cancelled' WHERE id = ?")->execute([$purchaseId]);
            $pdo->commit();

            return ['ok' => true, 'message' => 'Purchase order cancelled.'];
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('Purchase cancel failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'The purchase could not be cancelled. Please try again.'];
        }
    }

    // --------------------------------------------------------------- validation

    /**
     * Validate the purchase create payload. Returns a list of user-facing errors.
     */
    private function validateCreate(array $data): array
    {
        $errors = [];

        $supplierId = (int) ($data['supplier_id'] ?? 0);
        if ($supplierId < 1) {
            $errors[] = 'Select a supplier.';
        } else {
            $stmt = Database::connection()->prepare(
                "SELECT id FROM suppliers WHERE id = ? AND status = 'active' AND deleted_at IS NULL LIMIT 1"
            );
            $stmt->execute([$supplierId]);
            if ($stmt->fetchColumn() === false) {
                $errors[] = 'Select a valid, active supplier.';
            }
        }

        $date = (string) ($data['purchase_date'] ?? '');
        if (!$this->isDate($date)) {
            $errors[] = 'Purchase date must be a valid date.';
        }

        $method = (string) ($data['payment_method'] ?? 'credit');
        if (!in_array($method, ['cash', 'mobile_money', 'card', 'bank_transfer', 'credit', 'other'], true)) {
            $errors[] = 'Select a valid payment method.';
        }

        $items = $data['items'] ?? [];
        if (!is_array($items) || $items === []) {
            $errors[] = 'Add at least one medicine line to the purchase.';
        } else {
            foreach ($items as $index => $item) {
                $prefix = 'Line ' . ((int) $index + 1);

                if (!is_array($item)) {
                    $errors[] = $prefix . ': invalid line.';
                    continue;
                }

                $medicineId = (int) ($item['medicine_id'] ?? 0);
                if ($medicineId < 1) {
                    $errors[] = $prefix . ': choose a medicine.';
                } else {
                    $stmt = Database::connection()->prepare(
                        "SELECT id FROM medicines WHERE id = ? AND status = 'active' AND deleted_at IS NULL LIMIT 1"
                    );
                    $stmt->execute([$medicineId]);
                    if ($stmt->fetchColumn() === false) {
                        $errors[] = $prefix . ': the selected medicine is no longer active.';
                    }
                }

                $quantity = (int) ($item['quantity'] ?? 0);
                if ($quantity < 1) {
                    $errors[] = $prefix . ': quantity must be at least 1.';
                }

                if ($this->money($item['cost_price'] ?? null) === null) {
                    $errors[] = $prefix . ': cost price must be a valid number.';
                }
                if ($this->money($item['selling_price'] ?? null) === null) {
                    $errors[] = $prefix . ': selling price must be a valid number.';
                }
                if (isset($item['expiry_date']) && !$this->isDate((string) $item['expiry_date'])) {
                    $errors[] = $prefix . ': expiry date must be a valid date.';
                }
            }
        }

        if ($this->money($data['discount'] ?? null) === null) {
            $errors[] = 'Discount must be a valid number.';
        }
        if ($this->money($data['tax'] ?? null) === null) {
            $errors[] = 'Tax must be a valid number.';
        }
        if ($this->money($data['amount_paid'] ?? null) === null) {
            $errors[] = 'Amount paid must be a valid number.';
        }

        return $errors;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Normalise raw POST item lines into clean arrays with DECIMAL-safe money.
     */
    private function normaliseItems(array $items): array
    {
        $clean = [];
        foreach ($items as $raw) {
            if (!is_array($raw)) {
                continue;
            }

            $medicineId = (int) ($raw['medicine_id'] ?? 0);
            $quantity   = max(0, (int) ($raw['quantity'] ?? 0));
            $cost       = $this->money($raw['cost_price'] ?? null) ?? '0.00';
            $selling    = $this->money($raw['selling_price'] ?? null) ?? '0.00';
            $lineTotal  = $this->money($quantity * (float) $cost) ?? '0.00';

            if ($medicineId < 1 || $quantity < 1) {
                continue;
            }

            $clean[] = [
                'medicine_id'   => $medicineId,
                'batch_number'  => $this->nullable($raw['batch_number'] ?? null),
                'quantity'      => $quantity,
                'cost_price'    => $cost,
                'selling_price' => $selling,
                'expiry_date'   => trim((string) ($raw['expiry_date'] ?? '')),
                'line_total'    => $lineTotal,
            ];
        }

        return $clean;
    }

    /**
     * Lock and return a single purchase row (FOR UPDATE) within $pdo's tx.
     */
    private function lockPurchase(object $pdo, int $purchaseId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT * FROM purchases WHERE id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$purchaseId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Lock the purchase's items so a concurrent receive cannot see half-state.
     */
    private function lockedItems(object $pdo, int $purchaseId): array
    {
        $stmt = $pdo->prepare(
            'SELECT * FROM purchase_items WHERE purchase_id = ? ORDER BY id ASC FOR UPDATE'
        );
        $stmt->execute([$purchaseId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Format a value as a DECIMAL string ('123.45') or null when invalid.
     */
    private function money(mixed $value): ?string
    {
        if ($value === '' || $value === null) {
            return null;
        }
        if (!is_numeric($value)) {
            return null;
        }
        return number_format((float) $value, 2, '.', '');
    }

    /**
     * Sum a list of DECIMAL strings without float drift (integer cents).
     */
    private function sumMoney(array $values): string
    {
        $cents = 0;
        foreach ($values as $value) {
            $cents += (int) round(((float) $value) * 100);
        }
        return number_format($cents / 100, 2, '.', '');
    }

    /**
     * Compare two DECIMAL strings: -1, 0, 1 (integer-cents, no float drift).
     */
    private function cmp(string $a, string $b): int
    {
        $ca = (int) round(((float) $a) * 100);
        $cb = (int) round(((float) $b) * 100);
        return $ca <=> $cb;
    }

    private function nullable(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value !== '' ? $value : null;
    }

    private function nullableDate(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value !== '' && $this->isDate($value) ? $value : null;
    }

    private function isDate(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;
    }
}