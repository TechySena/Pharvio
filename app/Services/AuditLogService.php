<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Auth;
use Pharvio\Core\Database;

/**
 * Writes JSON audit log rows for meaningful security & business events.
 *
 * Audit failures must never break the main flow, so every error is logged
 * with error_log() and swallowed.
 */
final class AuditLogService
{
    public static function log(
        string $action,
        string $module,
        ?int $recordId = null,
        ?string $description = null,
        array $oldValues = [],
        array $newValues = []
    ): void {
        try {
            $stmt = Database::connection()->prepare(
                'INSERT INTO audit_logs
                    (user_id, action, module, record_id, old_values, new_values,
                     description, ip_address, user_agent)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                Auth::id(),
                $action,
                $module,
                $recordId,
                $oldValues !== [] ? json_encode($oldValues) : null,
                $newValues !== [] ? json_encode($newValues) : null,
                $description,
                $_SERVER['REMOTE_ADDR'] ?? null,
                substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
            ]);
        } catch (\Throwable $e) {
            error_log('Audit log failure: ' . $e->getMessage());
        }
    }
}