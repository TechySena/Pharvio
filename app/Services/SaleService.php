<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Auth;
use Pharvio\Core\Database;
use PDO;
use Throwable;

/**
 * Sale data layer + atomic POS checkout engine (Phase 10).
 *
 * The POS checkout is a single, atomic transaction:
 *
 *  1. Lock all sellable batches of each medicine (SELECT … FOR UPDATE).
 *  2. Compute the FEFO take plan per medicine.
 *  3. Deduct batch stock, update batch status.
 *  4. Record stock_movements (type = 'sale').
 *  5. Insert the sale header, line items (one row per batch allocation)
 *     and any payment rows.
 *  6. Adjust customer balance for credit/partial sales.
 *
 * If any step fails the entire sale rolls back — no partial stock.
 */
final class SaleService
{
    // ------------------------------------------------------------------ reads

    /**
     * Paginated sale list with filters.
     *
     * @param array $filters ['q', 'date_from', 'date_to', 'payment_method',
     *                        'payment_status', 'customer_id', 'user_id']
     */
    public function list(array $filters = [], int $page = 1, int $perPage = 15): array
    {
        $page    = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $where  = ['s.status <> ?'];
        $params = ['void'];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(s.receipt_number LIKE ? OR c.name LIKE ? OR u.username LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like);
        }

        $dateFrom = (string) ($filters['date_from'] ?? '');
        if ($dateFrom !== '' && $this->isDate($dateFrom)) {
            $where[] = 'DATE(s.sale_date) >= ?';
            $params[] = $dateFrom;
        }

        $dateTo = (string) ($filters['date_to'] ?? '');
        if ($dateTo !== '' && $this->isDate($dateTo)) {
            $where[] = 'DATE(s.sale_date) <= ?';
            $params[] = $dateTo;
        }

        $method = (string) ($filters['payment_method'] ?? '');
        if ($method !== '' && in_array($method, ['cash', 'mobile_money', 'card', 'bank_transfer', 'credit'], true)) {
            $where[] = 's.payment_method = ?';
            $params[] = $method;
        }

        $pStatus = (string) ($filters['payment_status'] ?? '');
        if ($pStatus !== '' && in_array($pStatus, ['paid', 'partial', 'unpaid', 'refunded'], true)) {
            $where[] = 's.payment_status = ?';
            $params[] = $pStatus;
        }

        $customerId = (int) ($filters['customer_id'] ?? 0);
        if ($customerId > 0) {
            $where[] = 's.customer_id = ?';
            $params[] = $customerId;
        }

        $userId = (int) ($filters['user_id'] ?? 0);
        if ($userId > 0) {
            $where[] = 's.user_id = ?';
            $params[] = $userId;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = Database::connection()->prepare(
            "SELECT COUNT(*)
               FROM sales s
               LEFT JOIN customers c ON c.id = s.customer_id
               LEFT JOIN users u     ON u.id = s.user_id
              WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            "SELECT s.*, c.name AS customer_name, u.username AS cashier,
                    COALESCE(si.items_count, 0) AS items_count
               FROM sales s
               LEFT JOIN customers c ON c.id = s.customer_id
               LEFT JOIN users u     ON u.id = s.user_id
               LEFT JOIN (
                   SELECT sale_id, COUNT(*) AS items_count
                     FROM sale_items GROUP BY sale_id
               ) si ON si.sale_id = s.id
              WHERE $whereSql
              ORDER BY s.sale_date DESC, s.id DESC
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
     * A single sale with items and payments.
     */
    public function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            "SELECT s.*, c.name AS customer_name, c.phone AS customer_phone,
                    c.email AS customer_email, u.username AS cashier
               FROM sales s
               LEFT JOIN customers c ON c.id = s.customer_id
               LEFT JOIN users u     ON u.id = s.user_id
              WHERE s.id = ?
              LIMIT 1"
        );
        $stmt->execute([$id]);
        $sale = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($sale === false) {
            return null;
        }

        $itemStmt = Database::connection()->prepare(
            "SELECT si.*, m.name AS medicine_name, m.sku,
                    b.batch_number, b.expiry_date
               FROM sale_items si
               JOIN medicines m ON m.id = si.medicine_id
               JOIN medicine_batches b ON b.id = si.batch_id
              WHERE si.sale_id = ?
              ORDER BY si.id ASC"
        );
        $itemStmt->execute([$id]);
        $sale['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

        $payStmt = Database::connection()->prepare(
            "SELECT sp.*, u.username AS cashier
               FROM sale_payments sp
               LEFT JOIN users u ON u.id = sp.user_id
              WHERE sp.sale_id = ?
              ORDER BY sp.paid_at ASC, sp.id ASC"
        );
        $payStmt->execute([$id]);
        $sale['payments'] = $payStmt->fetchAll(PDO::FETCH_ASSOC);

        return $sale;
    }

    /**
     * Next sequential receipt number: RC-YYYYMMDD-0001.
     */
    public function nextReceiptNumber(): string
    {
        $datePart = date('Ymd');
        $stmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM sales WHERE receipt_number LIKE ?"
        );
        $stmt->execute(['RC-' . $datePart . '-%']);
        $seq = (int) $stmt->fetchColumn() + 1;
        return 'RC-' . $datePart . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    // ----------------------------------------------------------------- writes

    /**
     * Process an atomic POS sale.
     *
     * @param array $data [
     *   'items'           => [['medicine_id'=>int, 'quantity'=>int, 'unit_price'=>string]],
     *   'customer_id'     => int|null,
     *   'payment_method'  => string,
     *   'amount_paid'     => string,
     *   'discount'        => string,
     *   'tax'             => string,
     *   'notes'           => string,
     * ]
     * @return array{ok: bool, message: string, sale_id: int|null}
     */
    public function processOrder(array $data): array
    {
        $errors = $this->validateOrder($data);
        if ($errors !== []) {
            return ['ok' => false, 'message' => implode(' ', $errors), 'sale_id' => null];
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $userId      = (int) Auth::id();
            $customerId  = (int) ($data['customer_id'] ?? 0) ?: null;
            $method      = (string) ($data['payment_method'] ?? 'cash');
            $discount    = $this->money($data['discount'] ?? 0) ?? '0.00';
            $tax         = $this->money($data['tax'] ?? 0) ?? '0.00';
            $notes       = $this->nullable($data['notes'] ?? null);
            $receiptNo   = $this->nextReceiptNumber();

            $saleItems    = [];
            $movementIds  = [];
            $batchService = new BatchService();

            foreach ($data['items'] as $cartLine) {
                $medicineId = (int) $cartLine['medicine_id'];
                $quantity   = max(1, (int) $cartLine['quantity']);
                $unitPrice  = $this->money($cartLine['unit_price'] ?? 0) ?? '0.00';

                // Verify medicine exists and is active.
                $medStmt = $pdo->prepare(
                    "SELECT id, reorder_level, name FROM medicines
                      WHERE id = ? AND deleted_at IS NULL AND status = 'active' LIMIT 1"
                );
                $medStmt->execute([$medicineId]);
                $medicine = $medStmt->fetch(PDO::FETCH_ASSOC);
                if ($medicine === false) {
                    $pdo->rollBack();
                    return ['ok' => false, 'message' => 'Medicine #' . $medicineId . ' is not available.', 'sale_id' => null];
                }

                // Lock all sellable batches in FEFO order.
                $batchStmt = $pdo->prepare(
                    "SELECT id, batch_number, quantity, expiry_date, cost_price, status
                       FROM medicine_batches
                      WHERE medicine_id = ? AND quantity > 0
                        AND expiry_date > CURDATE()
                        AND status IN ('available','low')
                      ORDER BY expiry_date ASC, id ASC
                      FOR UPDATE"
                );
                $batchStmt->execute([$medicineId]);
                $batches = $batchStmt->fetchAll(PDO::FETCH_ASSOC);

                $plan = FefoService::allocate($batches, $quantity, true);

                if ($plan['shortfall'] > 0) {
                    $pdo->rollBack();
                    return [
                        'ok'      => false,
                        'message' => 'Insufficient stock for ' . $medicine['name'] . ' (' . $plan['shortfall'] . ' unit(s) short).',
                        'sale_id' => null,
                    ];
                }

                // Proportional discount split across batch allocations.
                $totalQtyForMedicine = $quantity;

                foreach ($plan['lines'] as $line) {
                    $batch = $line['batch'];
                    $take  = $line['take'];

                    $previous = (int) $batch['quantity'];
                    $new      = $previous - $take;

                    $status = $batchService->computeStatus($new, (string) $batch['expiry_date'], (int) $medicine['reorder_level']);
                    $pdo->prepare('UPDATE medicine_batches SET quantity = ?, status = ? WHERE id = ?')
                         ->execute([$new, $status, $batch['id']]);

                    $pdo->prepare(
                        'INSERT INTO stock_movements
                            (medicine_id, batch_id, movement_type, quantity, previous_quantity, new_quantity,
                             unit_cost, reference_type, reference_id, notes, user_id)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    )->execute([
                        $medicineId,
                        $batch['id'],
                        'sale',
                        $take,
                        $previous,
                        $new,
                        $batch['cost_price'],
                        'sale',
                        0,
                        'Sale ' . $receiptNo . ' — ' . $medicine['name'] . ' ×' . $take,
                        $userId,
                    ]);
                    $movementIds[] = (int) $pdo->lastInsertId();

                    $saleItems[] = [
                        'medicine_id' => $medicineId,
                        'batch_id'    => $batch['id'],
                        'quantity'    => $take,
                        'unit_price'  => $unitPrice,
                        'cost_price'  => $batch['cost_price'],
                        'line_total'  => number_format((float) $unitPrice * $take, 2, '.', ''),
                    ];
                }
            }

            // --- Compute sale totals (integer cents, no float drift) ---
            $subtotalCents = 0;
            foreach ($saleItems as $si) {
                $subtotalCents += (int) round(((float) $si['line_total']) * 100);
            }
            $subtotal   = number_format($subtotalCents / 100, 2, '.', '');
            $discountC  = $discount;
            $taxC       = $tax;
            $totalCents = $subtotalCents
                        - (int) round(((float) $discountC) * 100)
                        + (int) round(((float) $taxC) * 100);
            if ($totalCents < 0) {
                $totalCents = 0;
            }
            $total = number_format($totalCents / 100, 2, '.', '');

            $amountPaid = $this->money($data['amount_paid'] ?? 0) ?? '0.00';
            if ($method === 'credit') {
                $amountPaid = '0.00';
            }
            $paidCents   = (int) round(((float) $amountPaid) * 100);
            // Overpayment is the normal POS cash case (tendered > total): the
            // difference becomes change_due given back to the customer.
            $changeCents = max(0, $paidCents - $totalCents);
            $changeDue   = number_format($changeCents / 100, 2, '.', '');

            if ($paidCents >= $totalCents) {
                $paymentStatus = 'paid';
            } elseif ($paidCents > 0) {
                $paymentStatus = 'partial';
            } else {
                $paymentStatus = 'unpaid';
            }

            // --- Insert sale header ---
            $pdo->prepare(
                'INSERT INTO sales
                    (receipt_number, customer_id, user_id, sale_date, subtotal, discount, tax,
                     total, amount_paid, change_due, payment_method, payment_status, status, notes)
                 VALUES (?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $receiptNo,
                $customerId,
                $userId,
                $subtotal,
                $discountC,
                $taxC,
                $total,
                $amountPaid,
                $changeDue,
                $method,
                $paymentStatus,
                'completed',
                $notes,
            ]);
            $saleId = (int) $pdo->lastInsertId();

            // --- Update stock_movements reference_id to this sale ---
            if ($movementIds !== []) {
                $inPlace = implode(',', array_fill(0, count($movementIds), '?'));
                $pdo->prepare("UPDATE stock_movements SET reference_id = ? WHERE id IN ($inPlace)")
                     ->execute(array_merge([$saleId], $movementIds));
            }

            // --- Insert sale_items ---
            $itemStmt = $pdo->prepare(
                'INSERT INTO sale_items
                    (sale_id, medicine_id, batch_id, quantity, unit_price, cost_price, discount, line_total, returned_qty)
                 VALUES (?, ?, ?, ?, ?, ?, 0.00, ?, 0)'
            );
            foreach ($saleItems as $si) {
                $itemStmt->execute([
                    $saleId,
                    $si['medicine_id'],
                    $si['batch_id'],
                    $si['quantity'],
                    $si['unit_price'],
                    $si['cost_price'],
                    $si['line_total'],
                ]);
            }

            // --- Insert sale_payments ---
            if ($paidCents > 0) {
                $pdo->prepare(
                    'INSERT INTO sale_payments (sale_id, amount, payment_method, reference, paid_at, user_id)
                     VALUES (?, ?, ?, NULL, NOW(), ?)'
                )->execute([$saleId, $amountPaid, $method, $userId]);
            }

            // --- Adjust customer balance for credit/partial ---
            $outstandingCents = $totalCents - $paidCents;
            if ($outstandingCents > 0 && $customerId !== null) {
                $outstanding = number_format($outstandingCents / 100, 2, '.', '');
                (new CustomerService())->applyCredit($customerId, $outstanding);
            }

            AuditLogService::log('create', 'sales', $saleId, 'Sale completed: ' . $receiptNo);

            $pdo->commit();

            return [
                'ok'      => true,
                'message' => 'Sale completed. Receipt ' . $receiptNo,
                'sale_id' => $saleId,
            ];
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('Sale checkout failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'The sale could not be processed. Please try again.', 'sale_id' => null];
        }
    }

    /**
     * Void a sale (status → void). Does not restore stock (returns are Phase 11).
     */
    public function void(int $saleId): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare(
                'SELECT id, status, receipt_number FROM sales WHERE id = ? LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([$saleId]);
            $sale = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($sale === false) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Sale not found.'];
            }
            if ($sale['status'] !== 'completed') {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Only completed sales can be voided.'];
            }

            $pdo->prepare("UPDATE sales SET status = 'void' WHERE id = ?")->execute([$saleId]);

            AuditLogService::log('void', 'sales', $saleId, 'Sale voided: ' . $sale['receipt_number']);

            $pdo->commit();
            return ['ok' => true, 'message' => 'Sale ' . $sale['receipt_number'] . ' has been voided.'];
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('Sale void failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Could not void the sale. Please try again.'];
        }
    }

    // --------------------------------------------------------------- validation

    private function validateOrder(array $data): array
    {
        $errors = [];

        $items = $data['items'] ?? [];
        if (!is_array($items) || $items === []) {
            $errors[] = 'Cart is empty.';
        } else {
            foreach ($items as $index => $item) {
                $prefix = 'Item ' . ((int) $index + 1);
                if (!is_array($item)) {
                    $errors[] = $prefix . ': invalid.';
                    continue;
                }
                $medicineId = (int) ($item['medicine_id'] ?? 0);
                if ($medicineId < 1) {
                    $errors[] = $prefix . ': select a medicine.';
                }
                $qty = (int) ($item['quantity'] ?? 0);
                if ($qty < 1) {
                    $errors[] = $prefix . ': quantity must be at least 1.';
                }
                if ($this->money($item['unit_price'] ?? null) === null) {
                    $errors[] = $prefix . ': invalid price.';
                }
            }
        }

        $method = (string) ($data['payment_method'] ?? 'cash');
        if (!in_array($method, ['cash', 'mobile_money', 'card', 'bank_transfer', 'credit'], true)) {
            $errors[] = 'Select a valid payment method.';
        }

        if ($this->money($data['amount_paid'] ?? null) === null) {
            $errors[] = 'Invalid amount paid.';
        }

        if ($this->money($data['discount'] ?? null) === null) {
            $errors[] = 'Invalid discount.';
        }
        if ($this->money($data['tax'] ?? null) === null) {
            $errors[] = 'Invalid tax.';
        }

        return $errors;
    }

    // ---------------------------------------------------------------- helpers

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

    private function nullable(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value !== '' ? $value : null;
    }

    private function isDate(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;
    }
}
