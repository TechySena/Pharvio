<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Auth;
use Pharvio\Core\Database;

/**
 * Lightweight notification read/write + daily stock-alert sync.
 *
 * Every method is scoped to the current user (`Auth::id()`).
 * `syncStockAlerts()` runs idempotently — one alert per inventory issue per
 * user per calendar day.
 */
final class NotificationService
{
    public static function unreadCount(): int
    {
        $userId = Auth::id();
        if ($userId === null) {
            return 0;
        }
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0'
        );
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    public static function latest(int $limit = 5): array
    {
        $userId = Auth::id();
        if ($userId === null) {
            return [];
        }
        $stmt = Database::connection()->prepare(
            'SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT ?'
        );
        $stmt->execute([$userId, $limit]);
        return $stmt->fetchAll();
    }

    public static function all(): array
    {
        $userId = Auth::id();
        if ($userId === null) {
            return [];
        }
        $stmt = Database::connection()->prepare(
            'SELECT * FROM notifications WHERE user_id = ? ORDER BY is_read ASC, created_at DESC LIMIT 200'
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    public static function markRead(int $id): void
    {
        Database::connection()->prepare(
            'UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?'
        )->execute([$id, Auth::id()]);
    }

    public static function markAllRead(): void
    {
        Database::connection()->prepare(
            'UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0'
        )->execute([Auth::id()]);
    }

    /**
     * Synchronise daily stock/expiry notifications for the current user.
     * Runs cheap idempotent checks — one alert per type per day.
     */
    public static function syncStockAlerts(): void
    {
        $userId = Auth::id();
        if ($userId === null) {
            return;
        }

        $pdo = Database::connection();

        // Low stock
        $lowStock = $pdo->query(
            "SELECT m.id, m.name, COALESCE(t.qty, 0) AS qty, m.reorder_level
               FROM medicines m
               LEFT JOIN (
                   SELECT medicine_id,
                          SUM(CASE WHEN status IN ('available','low') THEN quantity ELSE 0 END) AS qty
                     FROM medicine_batches
                    GROUP BY medicine_id
               ) t ON t.medicine_id = m.id
              WHERE m.deleted_at IS NULL
                AND COALESCE(t.qty, 0) <= m.reorder_level
              ORDER BY (m.reorder_level - COALESCE(t.qty, 0)) DESC
              LIMIT 5"
        )->fetchAll();

        foreach ($lowStock as $row) {
            $title = 'Low stock: ' . $row['name'];
            if (!self::existsToday($userId, $title)) {
                self::create($userId, $title,
                    $row['name'] . ' has only ' . $row['qty'] . ' units left (reorder level: ' . $row['reorder_level'] . ')',
                    'warning', 'inventory'
                );
            }
        }

        // Near expiry (90 days)
        $nearExpiry = $pdo->query(
            "SELECT b.batch_number, b.expiry_date, b.quantity, m.name
               FROM medicine_batches b
               JOIN medicines m ON m.id = b.medicine_id
              WHERE b.expiry_date > CURDATE()
                AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)
                AND b.status IN ('available','low')
                AND b.quantity > 0
              ORDER BY b.expiry_date ASC
              LIMIT 5"
        )->fetchAll();

        foreach ($nearExpiry as $row) {
            $title = 'Expiring soon: ' . $row['name'];
            if (!self::existsToday($userId, $title)) {
                self::create($userId, $title,
                    'Batch ' . $row['batch_number'] . ' of ' . $row['name'] . ' expires on ' . $row['expiry_date'],
                    'danger', 'inventory'
                );
            }
        }

        // Expired
        $expired = $pdo->query(
            "SELECT b.batch_number, b.expiry_date, b.quantity, m.name
               FROM medicine_batches b
               JOIN medicines m ON m.id = b.medicine_id
              WHERE b.expiry_date <= CURDATE()
                AND b.quantity > 0
                AND b.status IN ('available','low','expired')
              ORDER BY b.expiry_date ASC
              LIMIT 5"
        )->fetchAll();

        foreach ($expired as $row) {
            $title = 'Expired: ' . $row['name'];
            if (!self::existsToday($userId, $title)) {
                self::create($userId, $title,
                    'Batch ' . $row['batch_number'] . ' of ' . $row['name'] . ' expired on ' . $row['expiry_date'],
                    'danger', 'inventory'
                );
            }
        }
    }

    // ---------------------------------------------------------------- private

    private static function existsToday(int $userId, string $title): bool
    {
        $stmt = Database::connection()->prepare(
            'SELECT 1 FROM notifications WHERE user_id = ? AND title = ? AND DATE(created_at) = CURDATE() LIMIT 1'
        );
        $stmt->execute([$userId, $title]);
        return (bool) $stmt->fetch();
    }

    private static function create(int $userId, string $title, string $message, string $type, string $module): void
    {
        Database::connection()->prepare(
            'INSERT INTO notifications (user_id, title, message, type, module) VALUES (?, ?, ?, ?, ?)'
        )->execute([$userId, $title, $message, $type, $module]);
    }
}