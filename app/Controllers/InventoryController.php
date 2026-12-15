<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;
use Pharvio\Services\AuditLogService;
use Pharvio\Services\InventoryService;
use PDOException;

/**
 * Inventory levels, stock adjustments and movement history (Phase 6).
 *
 * Permissions:
 *   view-inventory          → index / low-stock / expired / expiring
 *   view-stock-movements    → movements history
 *   adjust-stock            → adjust form / process adjustment
 */
final class InventoryController extends BaseController
{
    private const PER_PAGE = 15;

    public function index(): void
    {
        requirePermission('view-inventory');

        $service = new InventoryService();
        $filters = [
            'q'            => trim((string) ($_GET['q'] ?? '')),
            'category_id'  => (int) ($_GET['category_id'] ?? 0),
            'stock_status' => (string) ($_GET['stock_status'] ?? ''),
        ];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->levels($filters, $page, self::PER_PAGE);

        $this->view('inventory.index', [
            'title'      => 'Inventory — ' . APP_NAME,
            'page'       => 'inventory',
            'pageTitle'  => 'Inventory',
            'summary'    => $service->summary(),
            'levels'     => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
            'categories' => (new \Pharvio\Services\MedicineService())->categories(),
            'canAdjust'  => Auth::hasPermission('adjust-stock'),
            'canViewMovements' => Auth::hasPermission('view-stock-movements'),
            'canViewBatches'   => Auth::hasPermission('view-batches'),
            'success'    => flash_get('success'),
            'extraJs'    => '<script src="' . e(asset_url('js/inventory.js')) . '"></script>',
        ]);
    }

    // ---------------------------------------------------------------- adjust

    public function showAdjust(): void
    {
        requirePermission('adjust-stock');

        $service = new InventoryService();
        $this->view('inventory.adjust', [
            'title'      => 'Adjust Stock — ' . APP_NAME,
            'page'       => 'inventory',
            'pageTitle'  => 'Adjust Stock',
            'breadcrumb' => [['Inventory', 'inventory'], ['Adjust Stock']],
            'medicines'  => (new \Pharvio\Services\MedicineService())->activeForInventory(),
            'types'      => InventoryService::ALL_TYPES,
            'old'        => $_SESSION['_old'] ?? [],
            'errors'     => flash_get('validation_errors', []),
            'extraJs'    => '<script src="' . e(asset_url('js/inventory.js')) . '"></script>',
        ]);
        unset($_SESSION['_old']);
    }

    public function adjust(): void
    {
        requirePermission('adjust-stock');
        $this->requireCsrf();

        $data = [
            'medicine_id' => (int) ($_POST['medicine_id'] ?? 0),
            'batch_id'    => (int) ($_POST['batch_id'] ?? 0),
            'type'        => (string) ($_POST['type'] ?? ''),
            'quantity'    => (int) ($_POST['quantity'] ?? 0),
            'notes'       => trim((string) ($_POST['notes'] ?? '')),
        ];

        $errors = $this->validateAdjustment($data);
        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = $data;
            $this->redirect('inventory/adjust');
        }

        $service = new InventoryService();
        $result = $service->adjust($data);

        if (!$result['ok']) {
            flash_set('error', $result['message']);
            $_SESSION['_old'] = $data;
            $this->redirect('inventory/adjust');
        }

        AuditLogService::log('update', 'inventory', $data['medicine_id'],
            'Stock adjusted (' . $data['type'] . ', ' . $data['quantity'] . ' units)',
            [], $result['movements']);

        flash_set('success', 'Stock adjusted. ' . count($result['movements']) . ' batch(es) updated.');
        $this->redirect('inventory/adjust');
    }

    // -------------------------------------------------------------- movements

    public function movements(): void
    {
        requirePermission('view-stock-movements');

        $service = new InventoryService();
        $filters = [
            'q'             => trim((string) ($_GET['q'] ?? '')),
            'movement_type' => (string) ($_GET['movement_type'] ?? ''),
            'date_from'     => (string) ($_GET['date_from'] ?? ''),
            'date_to'       => (string) ($_GET['date_to'] ?? ''),
        ];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->movements($filters, $page, 20);

        $this->view('inventory.movements', [
            'title'      => 'Stock Movements — ' . APP_NAME,
            'page'       => 'inventory',
            'pageTitle'  => 'Stock Movements',
            'breadcrumb' => [['Inventory', 'inventory'], ['Stock Movements']],
            'movements'  => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
            'types'      => InventoryService::ALL_TYPES,
        ]);
    }

    // ------------------------------------------------------------ alert lists

    public function lowStock(): void
    {
        requirePermission('view-inventory');

        $service = new InventoryService();
        $filters = ['q' => trim((string) ($_GET['q'] ?? ''))];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->lowStock($filters, $page, self::PER_PAGE);

        $this->view('inventory.low-stock', [
            'title'      => 'Low Stock — ' . APP_NAME,
            'page'       => 'inventory',
            'pageTitle'  => 'Low Stock',
            'breadcrumb' => [['Inventory', 'inventory'], ['Low Stock']],
            'rows'       => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
            'summary'    => $service->summary(),
            'canAdjust'  => Auth::hasPermission('adjust-stock'),
        ]);
    }

    public function expired(): void
    {
        requirePermission('view-inventory');

        $service = new InventoryService();
        $filters = ['q' => trim((string) ($_GET['q'] ?? ''))];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->expired($filters, $page, self::PER_PAGE);

        $this->view('inventory.expired', [
            'title'      => 'Expired Stock — ' . APP_NAME,
            'page'       => 'inventory',
            'pageTitle'  => 'Expired Stock',
            'breadcrumb' => [['Inventory', 'inventory'], ['Expired Stock']],
            'rows'       => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
        ]);
    }

    public function expiring(): void
    {
        requirePermission('view-inventory');

        $daysRaw = (string) ($_GET['days'] ?? '90');
        $days = in_array($daysRaw, ['7', '30', '60', '90'], true) ? (int) $daysRaw : 90;

        $service = new InventoryService();
        $filters = ['q' => trim((string) ($_GET['q'] ?? ''))];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->expiring($days, $filters, $page, self::PER_PAGE);

        $this->view('inventory.expiring', [
            'title'      => 'Expiring Stock — ' . APP_NAME,
            'page'       => 'inventory',
            'pageTitle'  => 'Expiring Stock',
            'breadcrumb' => [['Inventory', 'inventory'], ['Expiring Stock']],
            'rows'       => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
            'days'       => $days,
        ]);
    }

    // --------------------------------------------------------------- helpers

    private function validateAdjustment(array $d): array
    {
        $errors = [];

        if ($d['medicine_id'] <= 0) {
            $errors[] = 'Select a medicine.';
        }
        if (!in_array($d['type'], InventoryService::ALL_TYPES, true)) {
            $errors[] = 'Select a valid adjustment type.';
        }
        if ($d['quantity'] <= 0) {
            $errors[] = 'Quantity must be greater than zero.';
        } elseif ($d['quantity'] > 999999) {
            $errors[] = 'Quantity is too large.';
        }
        if (in_array($d['type'], InventoryService::IN_TYPES, true) && $d['batch_id'] <= 0) {
            $errors[] = 'Select a batch to receive the stock.';
        }

        return $errors;
    }

    private function requireCsrf(): void
    {
        $csrf = (string) ($_POST['_csrf'] ?? '');
        if (!hash_equals((string) ($_SESSION['_csrf'] ?? ''), $csrf)) {
            abort(403, 'Invalid or expired security token. Please go back and try again.');
        }
    }
}