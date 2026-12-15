<?php

declare(strict_types=1);

namespace Pharvio\Services;

use Pharvio\Core\Database;

/**
 * Reads and (whitelisted) writes application settings.
 *
 * Only keys in {@see self::EDITABLE} may be persisted — arbitrary keys from
 * the client are rejected so a compromised request can never inject rows or
 * overwrite settings that the UI does not expose.
 */
final class SettingService
{
    /**
     * Settings the UI may edit. Anything else must be changed in the database
     * (or via a migration) on purpose.
     */
    public const EDITABLE = [
        'pharmacy_name',
        'pharmacy_address',
        'pharmacy_phone',
        'pharmacy_email',
        'currency',
        'currency_symbol',
        'timezone',
        'tax_rate',
        'receipt_footer',
        'low_stock_threshold',
        'expiry_warning_days',
        'date_format',
    ];

    /**
     * A single setting value, or the given default when unset.
     */
    public static function get(string $name, mixed $default = null): mixed
    {
        $stmt = Database::connection()->prepare(
            'SELECT value FROM settings WHERE name = ? LIMIT 1'
        );
        $stmt->execute([$name]);
        $value = $stmt->fetchColumn();
        return $value === false ? $default : $value;
    }

    /**
     * Every setting as a name => value map.
     */
    public static function all(): array
    {
        $rows = Database::connection()->query(
            'SELECT name, value, description, updated_at FROM settings ORDER BY id ASC'
        )->fetchAll(\PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $out[$row['name']] = $row;
        }
        return $out;
    }

    /**
     * Persist settings for the keys given. Unknown keys are ignored
     * (whitelist enforced). Returns the number of rows changed.
     */
    public static function saveMany(array $pairs): int
    {
        $pdo = Database::connection();
        $changed = 0;
        foreach ($pairs as $name => $value) {
            if (!in_array($name, self::EDITABLE, true)) {
                continue;
            }
            $stmt = $pdo->prepare(
                'UPDATE settings SET value = ? WHERE name = ?'
            );
            $stmt->execute([(string) $value, $name]);
            $changed += $stmt->rowCount();
        }
        return $changed;
    }
}