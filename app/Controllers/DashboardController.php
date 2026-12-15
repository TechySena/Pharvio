<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Services\DashboardService;
use Pharvio\Services\NotificationService;

/**
 * Dashboard landing page.
 *
 * KPI numbers come exclusively from DashboardService — no hard-coded data.
 * NotificationService::syncStockAlerts() is called once per page load so
 * the bell badge and alerts lists stay current.
 */
final class DashboardController extends BaseController
{
    public function index(): void
    {
        requireAuth();
        NotificationService::syncStockAlerts();

        $service = new DashboardService();
        $stats = $service->getStats();

        $this->view('dashboard.index', [
            'title'       => 'Dashboard — ' . APP_NAME,
            'page'        => 'dashboard',
            'pageTitle'   => 'Dashboard',
            'stats'       => $stats,
            'success'     => flash_get('success'),
            'info'        => flash_get('info'),
            'extraJs'     => '<script src="' . asset_url('vendor/chartjs/chart.umd.min.js') . '"></script>'
                           . '<script src="' . asset_url('js/dashboard.js') . '"></script>',
        ]);
    }
}