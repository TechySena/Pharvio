<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Database;
use Throwable;

/**
 * Health-check endpoint.
 *
 * Verifies that PHP is running, the configuration is present, and the
 * database connection works — without exposing sensitive information.
 */
final class HealthController extends BaseController
{
    public function index(): void
    {
        $checks = [
            'php' => ['ok' => true, 'message' => 'PHP ' . PHP_VERSION],
        ];

        // Configuration present?
        $envPresent = is_file(ROOT_PATH . DIRECTORY_SEPARATOR . '.env');
        $checks['configuration'] = [
            'ok' => $envPresent,
            'message' => $envPresent ? '.env file found' : '.env file missing (used .env.example defaults)',
        ];

        // Database connection?
        try {
            $pdo = Database::connection();
            $pdo->query('SELECT 1');
            $checks['database'] = ['ok' => true, 'message' => 'Database connection OK'];
        } catch (Throwable $e) {
            $checks['database'] = ['ok' => false, 'message' => 'Database connection failed'];
        }

        $allOk = count(array_filter($checks, fn (array $c) => !$c['ok'])) === 0;

        // Plain HTML page (not JSON) so it doubles as a browser health check.
        header('Content-Type: text/html; charset=utf-8');
        $appName = APP_NAME;
        $statusClass = $allOk ? 'success' : 'warning';
        $statusText = $allOk ? 'All systems operational' : 'Some checks failed';

        include VIEWS_PATH . '/health.php';
    }
}