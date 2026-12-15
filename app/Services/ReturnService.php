<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Auth;
use Pharvio\Core\Database;
use PDO;
use Throwable;

/**
 * Sales return data layer + atomic refund engine (Phase 11).
 *
 * A return is a single, atomic transaction:
 *
 *   1. Lock the sale and its line items (SELECT … FOR UPDATE).
 *   2. Validate every requested quantity against the still-returnable
 *      amount (`sale_items.quantity - sale_items.returned_qty`).
 *   3. Restore stock to the exact batch that was sold, recompute the batch
 *      status and record a `sale_return` stock movement.
 *   4. Insert the return header + return_items and mark movements.
 *   5. Settle the refund:
 *        - returned goods first erase any unpaid share of the original sale
 *          (customer balance is debited by that share — debt forgiveness);
 *        - the share the customer actually paid becomes a cash refund logged
 *          as a negative `sale_payments` row;
 *        - refund_method = 'credit' converts the whole refund into store
 *          credit against the customer balance instead of paying out cash.
 *   6. A full return of every line flags the sale `returned` + `refunded`.
 *
 * If any step fails the whole return rolls back — no partial stock restore
 * and no partial refund.
 */
final class ReturnService
{
    public const REFUND_METHODS = ['cash', 'mobile_money', 'card', 'bank_transfer', 'credit'];

    public const VALID_STATUSES = ['pending', 'approved', 'completed', 'cancelled'];

    // ------------------------------------------------------------------ reads

    /**
     * Paginated return list with filters.
     *
     * @param array $filters ['q', 'date_from', 'date_to', 'refund_method', 'status']
     * @return array{items: array, total: int, page: int, per_page: int, pages: int}
     */
    public function list(array $filters = [], int $page = 1, int $perPage = 15): array
    {
        $page    = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $where  = [];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(r.return_number LIKE ? OR s.receipt_number LIKE ? OR c.name LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like);
        }

        $dateFrom = (string) ($filters['date_from'] ?? '');
        if ($dateFrom !== '' && $this->isDate($dateFrom)) {
            $where[] = 'DATE(r.return_date) >= ?';
            $params[] = $dateFrom;
        }

        $dateTo = (string) ($filters['date_to'] ?? '');
        if ($dateTo !== '' && $this->isDate($dateTo)) {
            $where[] = 'DATE(r.return_date) <= ?';
            $params[] = $dateTo;
        }

        $method = (string) ($filters['refund_method'] ?? '');
        if ($method !== '' && in_array($method, self::REFUND_METHODS, true)) {
            $where[] = 'r.refund_method = ?';
            $params[] = $method;
        }

        $status = (string) ($filters['status'] ?? '');
        if ($status !== '' && in_array($status, self::VALID_STATUSES, true)) {
            $where[] = 'r.status = ?';
            $params[] = $status;
        }

        $whereSql = $where === [] ? '1=1' : implode(' AND ', $where);

        $countStmt = Database::connection()->prepare(
            "SELECT COUNT(*)
               FROM returns r
               JOIN sales s ON s.id = r.sale_id
               LEFT JOIN customers c ON c.id = r.customer_id
              WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            "SELECT r.*, s.receipt_number, c.name AS customer_name,
                    u.username AS user_username,
                    COALESCE(ri.items_count, 0) AS items_count
               FROM returns r
               JOIN sales s ON s.id = r.sale_id
               LEFT JOIN customers c ON c.id = r.customer_id
               LEFT JOIN users u ON u.id = r.user_id
               LEFT JOIN (
                   SELECT return_id, COUNT(*) AS items_count
                     FROM return_items GROUP BY return_id
               ) ri ON ri.return_id = r.id
              WHERE $whereSql
              ORDER BY r.return_date DESC, r.id DESC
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

    /**
     * A single return with its items, the original sale and customer.
     */
    public function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            "SELECT r.*, s.receipt_number, s.total AS sale_total,
                    c.name AS customer_name, c.phone AS customer_phone,
                    u.username AS user_username
               FROM returns r
               JOIN sales s ON s.id = r.sale_id
               LEFT JOIN customers c ON c.id = r.customer_id
               LEFT JOIN users u ON u.id = r.user_id
              WHERE r.id = ?
              LIMIT 1"
        );
        $stmt->execute([$id]);
        $return = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($return === false) {
            return null;
        }

        $itemStmt = Database::connection()->prepare(
            "SELECT ri.*, m.name AS medicine_name, m.sku,
                    b.batch_number, b.expiry_date
               FROM return_items ri
               JOIN medicines m ON m.id = ri.medicine_id
               JOIN medicine_batches b ON b.id = ri.batch_id
              WHERE ri.return_id = ?
              ORDER BY ri.id ASC"
        );
        $itemStmt->execute([$id]);
        $return['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

        return $return;
    }

    /**
     * A completed sale prepared for the return form.
     *
     * Returns the sale header plus each line with its still-returnable
     * quantity (`quantity - returned_qty`). Returns null when the sale does
     * not exist or cannot accept returns.
     */
    public function saleForReturn(int $saleId): ?array
    {
        $stmt = Database::connection()->prepare(
            "SELECT s.*, c.name AS customer_name, c.phone AS customer_phone,
                    u.username AS cashier
               FROM sales s
               LEFT JOIN customers c ON c.id = s.customer_id
               LEFT JOIN users u ON u.id = s.user_id
              WHERE s.id = ?
              LIMIT 1"
        );
        $stmt->execute([$saleId]);
        $sale = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($sale === false || $sale['status'] !== 'completed') {
            return null;
        }

        $itemStmt = Database::connection()->prepare(
            "SELECT si.*, m.name AS medicine_name, m.sku,
                    b.batch_number, b.expiry_date, m.reorder_level,
                    (si.quantity - si.returned_qty) AS returnable
               FROM sale_items si
               JOIN medicines m ON m.id = si.medicine_id
               JOIN medicine_batches b ON b.id = si.batch_id
              WHERE si.sale_id = ?
              ORDER BY si.id ASC"
        );
        $itemStmt->execute([$saleId]);
        $sale['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

        return $sale;
    }

    /**
     * Every return recorded against a sale (newest first) — shown on the sale
     * detail page.
     */
    public function returnsForSale(int $saleId): array
    {
        $stmt = Database::connection()->prepare(
            "SELECT r.*, u.username AS user_username,
                    COALESCE(ri.items_count, 0) AS items_count
               FROM returns r
               LEFT JOIN users u ON u.id = r.user_id
               LEFT JOIN (
                   SELECT return_id, COUNT(*) AS items_count
                     FROM return_items GROUP BY return_id
               ) ri ON ri.return_id = r.id
              WHERE r.sale_id = ?
              ORDER BY r.return_date DESC, r.id DESC"
        );
        $stmt->execute([$saleId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Next sequential return number: RT-YYYYMMDD-NNNN.
     */
    public function nextReturnNumber(): string
    {
        $datePart = date('Ymd');
        $stmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM returns WHERE return_number LIKE ?"
        );
        $stmt->execute(['RT-' . $datePart . '-%']);
        $seq = (int) $stmt->fetchColumn() + 1;
        return 'RT-' . $datePart . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    // ----------------------------------------------------------------- writes

    /**
     * Process an atomic sales return.
     *
     * @param array $data [
     *   'sale_id'       => int,
     *   'refund_method' => string|null (cash|mobile_money|card|bank_transfer|credit),
     *   'reason'        => string|null,
     *   'notes'         => string|null,
     *   'items'         => [['sale_item_id'=>int, 'quantity'=>int, 'reason'=>string|null]],
     * ]
     * @return array{ok: bool, message: string, return_id: int|null}
     */
    public function processReturn(array $data): array
    {
        $errors = $this->validate($data);
        if ($errors !== []) {
            return ['ok' => false, 'message' => implode(' ', $errors), 'return_id' => null];
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $saleId     = (int) $data['sale_id'];
            $userId     = (int) Auth::id();
            $refundType = (string) ($data['refund_method'] ?? 'cash');
            $reason     = $this->nullable($data['reason'] ?? null);
            $notes      = $this->nullable($data['notes'] ?? null);
            $returnNo   = $this->nextReturnNumber();

            // Lock the sale so parallel returns can never double-return stock.
            $saleStmt = $pdo->prepare(
                'SELECT id, receipt_number, customer_id, subtotal, discount, tax,
                        total, amount_paid, payment_status, status
                   FROM sales WHERE id = ? LIMIT 1 FOR UPDATE'
            );
            $saleStmt->execute([$saleId]);
            $sale = $saleStmt->fetch(PDO::FETCH_ASSOC);

            if ($sale === false) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Sale not found.', 'return_id' => null];
            }
            if ($sale['status'] !== 'completed') {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Only completed sales can be returned.', 'return_id' => null];
            }

            $saleItemsStmt = $pdo->prepare(
                "SELECT si.*, m.name AS medicine_name, m.reorder_level
                   FROM sale_items si
                   JOIN medicines m ON m.id = si.medicine_id
                  WHERE si.sale_id = ?
                  ORDER BY si.id ASC
                  FOR UPDATE"
            );
            $saleItemsStmt->execute([$saleId]);
            $saleItems = [];
            foreach ($saleItemsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $saleItems[(int) $row['id']] = $row;
            }

            $customerId = (int) ($sale['customer_id'] ?? 0) ?: null;
            if ($refundType === 'credit' && $customerId === null) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Credit refunds require a customer on the original sale.', 'return_id' => null];
            }

            $totalCents      = (int) round(((float) $sale['total']) * 100);
            $subtotalCents   = (int) round(((float) $sale['subtotal']) * 100);
            $paidCents       = (int) round(((float) $sale['amount_paid']) * 100);

            $batchService = new BatchService();
            $returnLines  = [];
            $movementIds  = [];
            $returnCents  = 0;

            // --- Validate + restore stock per line (inside the lock) ---
            foreach ($data['items'] as $line) {
                $saleItemId = (int) $line['sale_item_id'];
                $qty        = (int) $line['quantity'];

                $si = $saleItems[$saleItemId] ?? null;
                if ($si === null) {
                    $pdo->rollBack();
                    return ['ok' => false, 'message' => 'Return line does not belong to this sale.', 'return_id' => null];
                }

                $returnable = (int) $si['quantity'] - (int) $si['returned_qty'];
                if ($qty < 1 || $qty > $returnable) {
                    $pdo->rollBack();
                    return [
                        'ok'      => false,
                        'message' => 'Cannot return ' . $qty . ' of ' . $si['medicine_name']
                                   . ' — only ' . $returnable . ' unit(s) are returnable.',
                        'return_id' => null,
                    ];
                }

                $batchId = (int) $si['batch_id'];
                $batchStmt = $pdo->prepare(
                    'SELECT id, quantity, expiry_date, cost_price, status
                       FROM medicine_batches WHERE id = ? LIMIT 1 FOR UPDATE'
                );
                $batchStmt->execute([$batchId]);
                $batch = $batchStmt->fetch(PDO::FETCH_ASSOC);

                if ($batch === false) {
                    $pdo->rollBack();
                    return ['ok' => false, 'message' => 'Sold batch no longer exists.', 'return_id' => null];
                }

                $previous = (int) $batch['quantity'];
                $new      = $previous + $qty;
                $status   = $batchService->computeStatus($new, (string) $batch['expiry_date'], (int) $si['reorder_level']);

                $pdo->prepare('UPDATE medicine_batches SET quantity = ?, status = ? WHERE id = ?')
                     ->execute([$new, $status, $batchId]);

                $pdo->prepare(
                    'INSERT INTO stock_movements
                        (medicine_id, batch_id, movement_type, quantity, previous_quantity, new_quantity,
                         unit_cost, reference_type, reference_id, notes, user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    (int) $si['medicine_id'],
                    $batchId,
                    'sale_return',
                    $qty,
                    $previous,
                    $new,
                    $si['cost_price'],
                    'sale_return',
                    0,
                    'Return ' . $returnNo . ' — ' . $si['medicine_name'] . ' ×' . $qty,
                    $userId,
                ]);
                $movementIds[] = (int) $pdo->lastInsertId();

                // Refund value at the sale price, adjusted for the sale-level
                // discount share (integer cents — no float drift).
                $lineGrossCents = (int) round(((float) $si['unit_price']) * 100) * $qty;
                if ($subtotalCents > 0 && $totalCents !== $subtotalCents) {
                    $lineRefundCents = (int) round($lineGrossCents * $totalCents / $subtotalCents);
                } else {
                    $lineRefundCents = $lineGrossCents;
                }
                $returnCents += $lineRefundCents;

                $returnLines[] = [
                    'sale_item_id' => $saleItemId,
                    'medicine_id'  => (int) $si['medicine_id'],
                    'batch_id'     => $batchId,
                    'quantity'     => $qty,
                    'unit_price'   => $si['unit_price'],
                    'line_total'   => number_format($lineRefundCents / 100, 2, '.', ''),
                    'reason'       => $this->nullable($line['reason'] ?? null),
                ];

                // Accumulate the returned quantity on the sale line.
                $pdo->prepare('UPDATE sale_items SET returned_qty = returned_qty + ? WHERE id = ?')
                     ->execute([$qty, $saleItemId]);
            }

            $returnTotal = number_format($returnCents / 100, 2, '.', '');

            // --- Insert return header + items ---
            $pdo->prepare(
                'INSERT INTO returns
                    (return_number, sale_id, customer_id, user_id, return_date,
                     total, refund_method, status, reason, notes)
                 VALUES (?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?)'
            )->execute([
                $returnNo,
                $saleId,
                $customerId,
                $userId,
                $returnTotal,
                $refundType,
                'completed',
                $reason,
                $notes,
            ]);
            $returnId = (int) $pdo->lastInsertId();

            $itemStmt = $pdo->prepare(
                'INSERT INTO return_items
                    (return_id, sale_item_id, medicine_id, batch_id, quantity,
                     unit_price, line_total, reason)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($returnLines as $line) {
                $itemStmt->execute([
                    $returnId,
                    $line['sale_item_id'],
                    $line['medicine_id'],
                    $line['batch_id'],
                    $line['quantity'],
                    $line['unit_price'],
                    $line['line_total'],
                    $line['reason'],
                ]);
            }

            if ($movementIds !== []) {
                $inPlace = implode(',', array_fill(0, count($movementIds), '?'));
                $pdo->prepare("UPDATE stock_movements SET reference_id = ? WHERE id IN ($inPlace)")
                     ->execute(array_merge([$returnId], $movementIds));
            }

            // --- Refund handling ---
            // Outstanding is what the customer still owes on this sale. The
            // returned goods cancel that much debt first; the share they paid
            // becomes a cash payout (or store credit when method = credit).
            $outstandingCents = max(0, $totalCents - $paidCents);
            $forgivenCents    = min($outstandingCents, $returnCents);
            $cashCents        = $returnCents - $forgivenCents;

            if ($refundType === 'credit') {
                // Whole refund becomes store credit against the account
                // (balance may go negative — that is credit the pharmacy
                // owes the customer). A customer is mandatory for credit
                // refunds, which the validation above guarantees.
                $pdo->prepare(
                    'UPDATE customers SET balance = balance - ? WHERE id = ? AND deleted_at IS NULL'
                )->execute([number_format($returnCents / 100, 2, '.', ''), $customerId]);
            } else {
                if ($customerId !== null && $forgivenCents > 0) {
                    // Returned goods erase the unpaid share of the sale.
                    $pdo->prepare(
                        'UPDATE customers SET balance = balance - ? WHERE id = ? AND deleted_at IS NULL'
                    )->execute([number_format($forgivenCents / 100, 2, '.', ''), $customerId]);
                }
                if ($cashCents > 0) {
                    // Money actually paid out — negative payment row keeps the
                    // sale's money ledger balanced (also for walk-in refunds,
                    // where there is no balance to adjust).
                    $pdo->prepare(
                        'INSERT INTO sale_payments
                            (sale_id, amount, payment_method, reference, paid_at, user_id)
                         VALUES (?, ?, ?, ?, NOW(), ?)'
                    )->execute([
                        $saleId,
                        number_format(-($cashCents / 100), 2, '.', ''),
                        $refundType,
                        $returnNo,
                        $userId,
                    ]);
                }
            }

            // --- Flag a fully-returned sale ---
            $remainingStmt = $pdo->prepare(
                'SELECT COUNT(*) FROM sale_items WHERE sale_id = ? AND returned_qty < quantity'
            );
            $remainingStmt->execute([$saleId]);
            $remaining = (int) $remainingStmt->fetchColumn();

            if ($remaining === 0) {
                $pdo->prepare("UPDATE sales SET status = 'returned', payment_status = 'refunded' WHERE id = ?")
                     ->execute([$saleId]);
            }

            AuditLogService::log(
                'create',
                'returns',
                $returnId,
                'Return processed: ' . $returnNo . ' against sale ' . $sale['receipt_number'] . ' (¢' . $returnTotal . ')',
                [],
                ['sale_id' => $saleId, 'total' => $returnTotal, 'refund_method' => $refundType, 'items' => count($returnLines)]
            );

            $pdo->commit();

            return [
                'ok'        => true,
                'message'   => 'Return ' . $returnNo . ' processed. Refund of ' . money($returnTotal) . ' recorded.',
                'return_id' => $returnId,
            ];
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('Return processing failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'The return could not be processed. Please try again.', 'return_id' => null];
        }
    }

    // --------------------------------------------------------------- validation

    private function validate(array $data): array
    {
        $errors = [];

        $saleId = (int) ($data['sale_id'] ?? 0);
        if ($saleId < 1) {
            $errors[] = 'Select a sale to return.';
        }

        $refundType = (string) ($data['refund_method'] ?? 'cash');
        if (!in_array($refundType, self::REFUND_METHODS, true)) {
            $errors[] = 'Invalid refund method.';
        }

        $items = $data['items'] ?? [];
        if (!is_array($items) || $items === []) {
            $errors[] = 'No items selected for return.';
        } else {
            foreach ($items as $index => $item) {
                $prefix = 'Item ' . ((int) $index + 1);
                if (!is_array($item)) {
                    $errors[] = $prefix . ': invalid.';
                    continue;
                }
                if ((int) ($item['sale_item_id'] ?? 0) < 1) {
                    $errors[] = $prefix . ': missing item.';
                }
                if ((int) ($item['quantity'] ?? 0) < 1) {
                    $errors[] = $prefix . ': quantity must be at least 1.';
                }
            }
        }

        return $errors;
    }

    // ---------------------------------------------------------------- helpers

    private function nullable(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value !== '' ? $value : null;
    }

    private function isDate(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
    }
}