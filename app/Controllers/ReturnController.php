<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Services\ReturnService;

/**
 * Sales returns (Phase 11).
 *
 * Permissions:
 *   view-returns    → return list / show / sale-for-return lookup
 *   process-return  → create / store
 */
final class ReturnController extends BaseController
{
    private const PER_PAGE = 15;

    /**
     * Returns list with filters.
     */
    public function index(): void
    {
        requirePermission('view-returns');

        $service = new ReturnService();
        $filters = [
            'q'             => trim((string) ($_GET['q'] ?? '')),
            'date_from'     => (string) ($_GET['date_from'] ?? ''),
            'date_to'       => (string) ($_GET['date_to'] ?? ''),
            'refund_method' => (string) ($_GET['refund_method'] ?? ''),
            'status'        => (string) ($_GET['status'] ?? ''),
        ];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->list($filters, $page, self::PER_PAGE);

        $this->view('returns.index', [
            'title'      => 'Returns — ' . APP_NAME,
            'page'       => 'returns',
            'pageTitle'  => 'Returns',
            'returns'    => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
        ]);
    }

    /**
     * Return form. Accepts ?sale_id=N to pre-load a completed sale; otherwise
     * the operator first searches for the original sale by id.
     */
    public function create(): void
    {
        requirePermission('process-return');

        $service = new ReturnService();
        $sale = null;

        $saleId = (int) ($_GET['sale_id'] ?? 0);
        if ($saleId > 0) {
            $sale = $service->saleForReturn($saleId);
            if ($sale === null) {
                flash_set('error', 'Sale #' . $saleId . ' is not available for return (it may not exist or has already been returned).');
                $this->redirect('returns/create');
            }
        }

        $this->view('returns.create', [
            'title'      => 'Process Return — ' . APP_NAME,
            'page'       => 'returns',
            'pageTitle'  => 'Process Return',
            'breadcrumb' => [['Returns', 'returns'], ['New Return']],
            'sale'       => $sale,
            'saleId'     => $saleId,
        ]);
    }

    /**
     * Process a return submission (POST, PRG).
     */
    public function store(): void
    {
        requirePermission('process-return');
        $this->requireCsrf();

        $saleId = (int) ($_POST['sale_id'] ?? 0);

        $saleItemIds = (array) ($_POST['sale_item_id'] ?? []);
        $quantities  = (array) ($_POST['quantity'] ?? []);
        $reasons     = (array) ($_POST['item_reason'] ?? []);

        $items = [];
        foreach ($saleItemIds as $index => $saleItemId) {
            $items[] = [
                'sale_item_id' => (int) $saleItemId,
                'quantity'     => (int) ($quantities[$index] ?? 0),
                'reason'       => (string) ($reasons[$index] ?? ''),
            ];
        }

        $service = new ReturnService();
        $result  = $service->processReturn([
            'sale_id'       => $saleId,
            'refund_method' => (string) ($_POST['refund_method'] ?? 'cash'),
            'reason'        => (string) ($_POST['reason'] ?? ''),
            'notes'         => (string) ($_POST['notes'] ?? ''),
            'items'         => $items,
        ]);

        if ($result['ok']) {
            flash_set('success', $result['message']);
            $this->redirect('returns/' . $result['return_id']);
        }

        flash_set('error', $result['message']);
        $this->redirect('returns/create?sale_id=' . $saleId);
    }

    /**
     * Return detail.
     */
    public function show(int $id): void
    {
        requirePermission('view-returns');

        $service = new ReturnService();
        $return  = $service->find($id);
        if ($return === null) {
            abort(404, 'Return not found.');
        }

        $this->view('returns.show', [
            'title'      => 'Return ' . $return['return_number'] . ' — ' . APP_NAME,
            'page'       => 'returns',
            'pageTitle'  => 'Return ' . $return['return_number'],
            'breadcrumb' => [['Returns', 'returns'], [$return['return_number']]],
            'return'     => $return,
        ]);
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