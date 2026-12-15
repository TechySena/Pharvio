<?php

declare(strict_types=1);

namespace Pharvio\Services;

/**
 * FIRST EXPIRY, FIRST OUT — pure, deterministic FEFO allocation engine.
 *
 * This service owns the "which batch, how much" decision and nothing else.
 * It is deliberately free of any I/O (no PDO, no session, no requests) so that
 * every FEFO rule can be exercised by the automated suite without a database.
 *
 * The caller (InventoryService::adjustOut) is responsible for the actual
 * persistence side — row locking (SELECT ... FOR UPDATE), the batch UPDATEs,
 * stock-movement recording and the surrounding transaction. That separation
 * mirrors the FEFO invariants required by the specification:
 *
 *   * multiple batches      → allocate from the earliest expiry first
 *   * partial batch depletion → take only what the batch holds, then move on
 *   * expired batches       → never sold (only written off via 'expired')
 *   * insufficient stock    → never over-deduct; report the shortfall
 *   * exact stock quantity  → allocate precisely, leaving zero batches behind
 *   * concurrent transactions → handled by the caller via FOR UPDATE / FOR UPDATE;
 *                               this engine just guarantees a consistent plan
 *
 * Inputs are plain associative rows (typically the result of a FOR UPDATE
 * SELECT ordered by expiry_date ASC, id ASC), so the engine is trivially
 * testable with hand-built fixtures.
 */
final class FefoService
{
    /**
     * Compute a FEFO take plan for `$quantity` units over `$batches`.
     *
     * The caller must pass batches in FEFO order: earliest expiry first,
     * oldest id as tie-breaker — which is exactly what the locking SELECT in
     * InventoryService::adjustOut provides (ORDER BY expiry_date ASC, id ASC).
     *
     * @param array<int, array<string, mixed>> $batches FEFO-ordered batch rows.
     * @param bool $skipExpired never allocate from an already-expired batch.
     *
     * @return array{
     *     lines:     list<array{batch: array<string, mixed>, take: int}>,
     *     total_take: int,
     *     remaining: int,
     *     shortfall: int,
     *     exact:     bool
     * }
     */
    public static function allocate(array $batches, int $quantity, bool $skipExpired = true): array
    {
        $remaining = max(0, $quantity);
        $lines     = [];
        $totalTake = 0;
        $today     = date('Y-m-d');

        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }

            $expiry  = (string) ($batch['expiry_date'] ?? '');
            $sellable = $expiry === '' || strcmp($expiry, $today) > 0;

            if ($skipExpired && !$sellable) {
                // Expired batches are never sold.
                continue;
            }

            $available = (int) ($batch['quantity'] ?? 0);
            if ($available <= 0) {
                // Depleted batch — nothing can be taken from it.
                continue;
            }

            $take      = min($remaining, $available);
            $lines[]   = ['batch' => $batch, 'take' => $take];
            $remaining -= $take;
            $totalTake += $take;
        }

        return [
            'lines'      => $lines,
            'total_take' => $totalTake,
            'remaining'  => $remaining,
            'shortfall'  => $remaining > 0 ? $remaining : 0,
            'exact'      => $remaining === 0,
        ];
    }

    /**
     * Convenience predicate: can `$quantity` units be fully satisfied from
     * `$batches` under FEFO (and without selling expired stock)?
     */
    public static function canSatisfy(array $batches, int $quantity, bool $skipExpired = true): bool
    {
        $plan = self::allocate($batches, $quantity, $skipExpired);
        return $plan['remaining'] === 0;
    }
}
