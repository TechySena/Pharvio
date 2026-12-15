<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;
use Pharvio\Services\AuditLogService;
use Pharvio\Services\CustomerService;
use Pharvio\Services\MedicineService;
use Pharvio\Services\ReturnService;
use Pharvio\Services\SaleService;

/**
 * Point-of-Sale + Sales management (Phase 10).
 *
 * Permissions:
 *   access-pos    → POS terminal page
 *   process-sale  → POST /pos/checkout
 *   view-sales    → sales list / show
 *   create-sale   → (unused here; checkout uses process-sale)
 *   void-sale     → void a sale
 *   view-receipt  → printable receipt
 */
final class SaleController extends BaseController
{
    private const PER_PAGE = 15;

    // --------------------------------------------------------------------- POS

    /**
     * Render the POS terminal.
     */
    public function pos(): void
    {
        requirePermission('access-pos');

        $medicines  = (new MedicineService())->activeForInventory();
        $customers  = (new CustomerService())->activeOptions();

        $this->view('pos.index', [
            'title'      => 'Point of Sale — ' . APP_NAME,
            'page'       => 'pos',
            'pageTitle'  => 'Point of Sale',
            'medicines'  => $medicines,
            'customers'  => $customers,
            'extraJs'    => '<script src="' . e(asset_url('js/pos.js')) . '"></script>',
            'extraCss'   => '<style>.pos-wrapper{display:flex;flex-wrap:wrap;gap:1rem;height:calc(100vh - 160px);overflow:auto}.pos-catalogue{flex:1 1 320px;overflow-y:auto}.pos-cart{flex:0 0 420px;min-width:360px;display:flex;flex-direction:column;border-left:1px solid #dee2e6;padding-left:1rem}.pos-cart form{min-height:0}@media (max-width: 991.98px){.pos-wrapper{height:auto;overflow:visible}.pos-catalogue{flex-basis:100%}.pos-cart{flex:1 1 100%;min-width:0;width:100%;border-left:0;border-top:1px solid #dee2e6;padding-left:0;padding-top:1rem}}</style>',
        ]);
    }

    /**
     * Process the POS checkout (AJAX, returns JSON).
     */
    public function checkout(): void
    {
        requirePermission('process-sale');

        // CSRF check via header (sent by Pharvio.fetch).
        $csrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!hash_equals((string) ($_SESSION['_csrf'] ?? ''), $csrf)) {
            response()->json(['ok' => false, 'message' => 'Invalid or expired security token.'], 403);
        }

        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            response()->json(['ok' => false, 'message' => 'Invalid request body.'], 400);
        }

        $service = new SaleService();
        $result  = $service->processOrder($data);

        if ($result['ok']) {
            response()->json([
                'ok'       => true,
                'message'  => $result['message'],
                'sale_id'  => $result['sale_id'],
                'receipt'  => route_url('sales/' . $result['sale_id'] . '/receipt'),
            ]);
        } else {
            response()->json(['ok' => false, 'message' => $result['message']], 422);
        }
    }

    // ----------------------------------------------------------------- sales

    /**
     * Sales list with filters.
     */
    public function index(): void
    {
        requirePermission('view-sales');

        $service = new SaleService();
        $filters = [
            'q'              => trim((string) ($_GET['q'] ?? '')),
            'date_from'      => (string) ($_GET['date_from'] ?? ''),
            'date_to'        => (string) ($_GET['date_to'] ?? ''),
            'payment_method' => (string) ($_GET['payment_method'] ?? ''),
            'payment_status' => (string) ($_GET['payment_status'] ?? ''),
            'customer_id'    => (int) ($_GET['customer_id'] ?? 0),
            'user_id'        => (int) ($_GET['user_id'] ?? 0),
        ];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->list($filters, $page, self::PER_PAGE);

        $this->view('sales.index', [
            'title'      => 'Sales — ' . APP_NAME,
            'page'       => 'sales',
            'pageTitle'  => 'Sales',
            'sales'      => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
            'canVoid'    => Auth::hasPermission('void-sale'),
        ]);
    }

    /**
     * Sale detail.
     */
    public function show(int $id): void
    {
        requirePermission('view-sales');

        $service = new SaleService();
        $sale    = $service->find($id);
        if ($sale === null) {
            abort(404, 'Sale not found.');
        }

        $returnService     = new ReturnService();
        $saleReturns       = $returnService->returnsForSale($id);
        $hasReturnable     = false;
        if ($sale['status'] === 'completed') {
            foreach ($sale['items'] as $item) {
                if (((int) $item['quantity'] - (int) $item['returned_qty']) > 0) {
                    $hasReturnable = true;
                    break;
                }
            }
        }

        $this->view('sales.show', [
            'title'              => 'Sale ' . $sale['receipt_number'] . ' — ' . APP_NAME,
            'page'               => 'sales',
            'pageTitle'          => 'Sale ' . $sale['receipt_number'],
            'breadcrumb'         => [['Sales', 'sales'], [$sale['receipt_number']]],
            'sale'               => $sale,
            'canVoid'            => Auth::hasPermission('void-sale'),
            'canProcessReturn'   => Auth::hasPermission('process-return'),
            'hasReturnable'      => $hasReturnable,
            'saleReturns'        => $saleReturns,
        ]);
    }

    /**
     * Printable receipt (no layout chrome).
     */
    public function receipt(int $id): void
    {
        requirePermission('view-receipt');

        $service = new SaleService();
        $sale    = $service->find($id);
        if ($sale === null) {
            abort(404, 'Sale not found.');
        }

        view('sales.receipt', [
            'title' => 'Receipt ' . $sale['receipt_number'],
            'sale'  => $sale,
        ], ['layout' => null]);
    }

    /**
     * Void a completed sale (POST only).
     */
    public function void(int $id): void
    {
        requirePermission('void-sale');
        $this->requireCsrf();

        $service = new SaleService();
        $result  = $service->void($id);

        if ($result['ok']) {
            flash_set('success', $result['message']);
        } else {
            flash_set('error', $result['message']);
        }
        $this->redirect('sales/' . $id);
    }

    // --------------------------------------------------------------- helpers

    private function requireCsrf(): void
    {
        $csrf = (string) ($_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!hash_equals((string) ($_SESSION['_csrf'] ?? ''), $csrf)) {
            abort(403, 'Invalid or expired security token. Please go back and try again.');
        }
    }
}
