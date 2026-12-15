<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Database;

/**
 * Audit log viewer (Phase 16).
 *
 * Read-only review of the audit_logs table. Filtered and paginated, with the
 * JSON before/after snapshots decoded for display. Requires view-audit-logs.
 */
final class AuditController extends BaseController
{
    private const PER_PAGE = 25;

    public function index(): void
    {
        requirePermission('view-audit-logs');

        $filters = [
            'module'    => trim((string) ($_GET['module'] ?? '')),
            'action'    => trim((string) ($_GET['action'] ?? '')),
            'q'         => trim((string) ($_GET['q'] ?? '')),
            'user_id'   => (int) ($_GET['user_id'] ?? 0),
            'date_from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['date_from'] ?? '')) ? (string) $_GET['date_from'] : '',
            'date_to'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['date_to'] ?? '')) ? (string) $_GET['date_to'] : '',
        ];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $pdo = Database::connection();
        $where = ['1=1'];
        $params = [];

        if ($filters['module'] !== '') {
            $where[] = 'a.module = ?';
            $params[] = $filters['module'];
        }
        if ($filters['action'] !== '') {
            $where[] = 'a.action = ?';
            $params[] = $filters['action'];
        }
        if ($filters['q'] !== '') {
            $like = '%' . $filters['q'] . '%';
            $where[] = '(a.description LIKE ? OR u.username LIKE ? OR a.ip_address LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        if ($filters['user_id'] > 0) {
            $where[] = 'a.user_id = ?';
            $params[] = $filters['user_id'];
        }
        if ($filters['date_from'] !== '') {
            $where[] = 'DATE(a.created_at) >= ?';
            $params[] = $filters['date_from'];
        }
        if ($filters['date_to'] !== '') {
            $where[] = 'DATE(a.created_at) <= ?';
            $params[] = $filters['date_to'];
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE $whereSql");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $offset = ($page - 1) * self::PER_PAGE;

        $stmt = $pdo->prepare(
            "SELECT a.*, u.username, u.name AS user_name
               FROM audit_logs a
               LEFT JOIN users u ON u.id = a.user_id
              WHERE $whereSql
              ORDER BY a.id DESC
              LIMIT ? OFFSET ?"
        );
        $stmt->execute(array_merge($params, [self::PER_PAGE, $offset]));

        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['old_decoded'] = is_string($row['old_values']) ? json_decode($row['old_values'], true) : [];
            $row['new_decoded'] = is_string($row['new_values']) ? json_decode($row['new_values'], true) : [];
        }
        unset($row);

        $modules = $pdo->query('SELECT DISTINCT module FROM audit_logs ORDER BY module ASC')->fetchAll(\PDO::FETCH_COLUMN);

        $this->view('audit.index', [
            'title'      => 'Audit Logs — ' . APP_NAME,
            'page'       => 'audit',
            'pageTitle'  => 'Audit Logs',
            'logs'       => $rows,
            'pagination' => [
                'total'    => $total,
                'page'     => $page,
                'per_page' => self::PER_PAGE,
                'pages'    => max(1, (int) ceil($total / self::PER_PAGE)),
            ],
            'filters'    => $filters,
            'modules'    => $modules,
        ]);
    }

    public function show(int $id): void
    {
        requirePermission('view-audit-logs');

        $stmt = Database::connection()->prepare(
            'SELECT a.*, u.username, u.name AS user_name
               FROM audit_logs a
               LEFT JOIN users u ON u.id = a.user_id
              WHERE a.id = ?'
        );
        $stmt->execute([$id]);
        $log = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($log === false) {
            abort(404, 'Audit log entry not found.');
        }

        $log['old_decoded'] = is_string($log['old_values']) ? json_decode($log['old_values'], true) : [];
        $log['new_decoded'] = is_string($log['new_values']) ? json_decode($log['new_values'], true) : [];

        $this->view('audit.show', [
            'title'      => 'Audit Entry #' . $id . ' — ' . APP_NAME,
            'page'       => 'audit',
            'pageTitle'  => 'Audit Entry #' . $id,
            'breadcrumb' => [['Audit Logs', 'audit'], ['Entry #' . $id]],
            'log'        => $log,
        ]);
    }
}