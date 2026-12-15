<?php
/**
 * Migration — 2026-09-17 — Add AI Assistant permission (PHASE 15).
 *
 * Adds the `use-ai-assistant` permission and grants it to all three
 * primary roles (Super Administrator, Pharmacy Manager, Pharmacist).
 * The Assistant's data context is still filtered per-role at request
 * time by AiAssistantService, so RBAC is enforced regardless of the grant.
 *
 * Safe to re-run (idempotent). Apply via phpMyAdmin/SQL import or by
 * running:  php database/migrations/2026_09_17_add_ai_assistant_permission.php
 */

$sql = <<<'SQL'
INSERT IGNORE INTO `permissions` (`name`, `slug`, `module`, `description`)
VALUES ('Use AI Assistant', 'use-ai-assistant', 'ai', 'Use the AI assistant for role-filtered pharmacy insights');

INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id
FROM `roles` r
JOIN `permissions` p ON p.slug = 'use-ai-assistant'
WHERE r.slug IN ('super_admin', 'pharmacy_manager', 'pharmacist')
  AND NOT EXISTS (
      SELECT 1 FROM `role_permissions` rp
      WHERE rp.role_id = r.id AND rp.permission_id = p.id
  );
SQL;

require __DIR__ . '/../../config/bootstrap.php';

use Pharvio\Core\Database;

try {
    $pdo = Database::connection();
    $pdo->exec($sql);
    echo "Migration applied: use-ai-assistant permission + role grants.\n";
    $count = (int) $pdo->query(
        "SELECT COUNT(*) FROM permissions WHERE slug = 'use-ai-assistant'"
    )->fetchColumn();
    echo "use-ai-assistant permission rows: {$count}\n";
    return 0;
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    return 1;
}