<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;
use Pharvio\Services\AuditLogService;
use Pharvio\Services\ReportService;

/**
 * Reports hub, report rendering and CSV export (Phase 14).
 *
 * Permissions:
 *   view-reports    → browse the hub and view any report
 *   export-reports  → download CSV exports
 */
final class ReportController extends BaseController
{
    public function index(): void
    {
        requirePermission('view-reports');

        $this->view('reports.index', [
            'title'      => 'Reports — ' . APP_NAME,
            'page'       => 'reports',
            'pageTitle'  => 'Reports',
            'reports'    => ReportService::REPORTS,
            'canExport'  => Auth::hasPermission('export-reports'),
        ]);
    }

    public function show(): void
    {
        requirePermission('view-reports');

        $type = (string) ($_GET['type'] ?? 'sales-daily');
        $service = new ReportService();
        $def = $service->definition($type);
        if ($def === null) {
            abort(404, 'Report not found.');
        }

        [$from, $to] = $service->resolveRange(
            $def,
            (string) ($_GET['period'] ?? ''),
            trim((string) ($_GET['from'] ?? '')),
            trim((string) ($_GET['to'] ?? ''))
        );

        $report = $service->run($type, $from, $to);

        $this->view('reports.view', [
            'title'      => $report['title'] . ' — Reports — ' . APP_NAME,
            'page'       => 'reports',
            'pageTitle'  => $report['title'],
            'breadcrumb' => [['Reports', 'reports'], [$report['title']]],
            'report'     => $report,
            'def'        => $def,
            'periods'    => ReportService::PERIODS,
            'selectedPeriod' => (string) ($_GET['period'] ?? ($def['default'] ?? 'last30')),
            'from'       => $from,
            'to'         => $to,
            'generatedAt'=> date('Y-m-d H:i:s'),
            'canExport'  => Auth::hasPermission('export-reports'),
            'extraJs'    => '<script src="' . asset_url('vendor/chartjs/chart.umd.min.js') . '"></script>'
                          . '<script src="' . asset_url('js/reports.js') . '"></script>',
        ]);
    }

    public function export(): void
    {
        requirePermission('export-reports');

        $type = (string) ($_GET['type'] ?? '');
        $service = new ReportService();
        $def = $service->definition($type);
        if ($def === null) {
            abort(404, 'Report not found.');
        }

        [$from, $to] = $service->resolveRange(
            $def,
            (string) ($_GET['period'] ?? ''),
            trim((string) ($_GET['from'] ?? '')),
            trim((string) ($_GET['to'] ?? ''))
        );

        $report = $service->run($type, $from, $to);

        if ($def['date']) {
            $filename = 'pharvio-' . $type . '-' . ($from ?: 'all') . '-to-' . ($to ?: 'all') . '.csv';
        } else {
            $filename = 'pharvio-' . $type . '.csv';
        }

        $csv = $this->toCsv($report['columns'], $report['rows']);

        // Keep a copy in storage/exports (spec folder structure).
        $exportDir = STORAGE_PATH . DIRECTORY_SEPARATOR . 'exports';
        if (!is_dir($exportDir)) {
            @mkdir($exportDir, 0755, true);
        }
        @file_put_contents($exportDir . DIRECTORY_SEPARATOR . date('Ymd-His-') . $filename, $csv);

        AuditLogService::log('export', 'reports', null, 'CSV export: ' . $report['title']);

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store');
        echo "\xEF\xBB\xBF" . $csv;
        exit;
    }

    /**
     * Build a CSV string (Excel-friendly, BOM added by caller).
     */
    private function toCsv(array $columns, array $rows): string
    {
        $out = fopen('php://temp', 'r+');

        fputcsv($out, array_map(static fn (array $c): string => $c['label'], $columns));

        foreach ($rows as $row) {
            $line = [];
            foreach ($columns as $col) {
                $value = (string) ($row[$col['key']] ?? '');
                $line[] = $col['type'] === 'money' ? number_format((float) $value, 2) : $value;
            }
            fputcsv($out, $line);
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);
        return (string) $csv;
    }
}