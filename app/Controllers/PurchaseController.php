<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;
use Pharvio\Services\AuditLogService;
use Pharvio\Services\MedicineService;
use Pharvio\Services\PurchaseService;
use Pharvio\Services\SupplierService;

/**
 * Purchasing (Phase 8).
 *
 * A purchase order is created (`pending`), then the goods are received which
 * atomically creates/tops-up batches and adds stock. Payments can be recorded
 * against a purchase and an unreceived order can be cancelled.
 *
 * Permissions:
 *   view-purchases  → list/show
 *   create-purchase → create form/store
 *   receive-purchase→ receive (adds stock)
 *   edit-purchase   → record payments / cancel
 */
final class PurchaseController extends BaseController
{
    private const PER_PAGE = 15;

    public function index(): void
    {
        requirePermission('view-purchases');

        $service = new PurchaseService();
        $filters = [
            'q'           => trim((string) ($_GET['q'] ?? '')),
            'supplier_id' => (int) ($_GET['supplier_id'] ?? 0),
            'status'      => (string) ($_GET['status'] ?? ''),
            'date_from'   => (string) ($_GET['date_from'] ?? ''),
            'date_to'     => (string) ($_GET['date_to'] ?? ''),
        ];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->list($filters, $page, self::PER_PAGE);

        $this->view('purchases.index', [
            'title'      => 'Purchases — ' . APP_NAME,
            'page'       => 'purchases',
            'pageTitle'  => 'Purchases',
            'purchases'  => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
            'suppliers'  => (new SupplierService())->activeOptions(),
            'canCreate'  => Auth::hasPermission('create-purchase'),
        ]);
    }

    public function create(): void
    {
        requirePermission('create-purchase');

        $old = $_SESSION['_old'] ?? [];
        unset($_SESSION['_old']);

        $service = new PurchaseService();
        $medicines = (new MedicineService())->activeForInventory();

        $this->view('purchases.create', [
            'title'      => 'New Purchase — ' . APP_NAME,
            'page'       => 'purchases',
            'pageTitle'  => 'New Purchase Order',
            'breadcrumb' => [['Purchases', 'purchases'], ['New Purchase']],
            'suppliers'  => (new SupplierService())->activeOptions(),
            'medicines'  => $medicines,
            'invoiceNumber' => $service->nextInvoiceNumber(),
            'old'        => $old,
            'errors'     => flash_get('validation_errors', []),
            'extraJs'    => '<script src="' . e(asset_url('js/purchases.js')) . '"></script>',
        ]);
    }

    public function store(): void
    {
        requirePermission('create-purchase');
        $this->requireCsrf();

        $data = [
            'supplier_id'    => (int) ($_POST['supplier_id'] ?? 0),
            'invoice_number' => trim((string) ($_POST['invoice_number'] ?? '')),
            'purchase_date'  => trim((string) ($_POST['purchase_date'] ?? '')),
            'payment_method' => (string) ($_POST['payment_method'] ?? 'credit'),
            'amount_paid'    => (string) ($_POST['amount_paid'] ?? '0'),
            'discount'       => (string) ($_POST['discount'] ?? '0'),
            'tax'            => (string) ($_POST['tax'] ?? '0'),
            'notes'          => trim((string) ($_POST['notes'] ?? '')),
            'items'          => $_POST['items'] ?? [],
        ];

        $service = new PurchaseService();
        $result = $service->create($data);

        if (!$result['ok']) {
            flash_set('validation_errors', $result['errors']);
            flash_set('error', $result['message']);
            $_SESSION['_old'] = $data;
            $this->redirect('purchases/create');
        }

        AuditLogService::log('create', 'purchases', $result['id'], 'Purchase order created', [], $data);
        flash_set('success', $result['message']);
        $this->redirect('purchases/' . $result['id']);
    }

    public function show(int $id): void
    {
        requirePermission('view-purchases');

        $service = new PurchaseService();
        $purchase = $service->find($id);
        if ($purchase === null) {
            abort(404, 'Purchase not found.');
        }

        $this->view('purchases.show', [
            'title'      => 'Purchase ' . $purchase['invoice_number'] . ' — ' . APP_NAME,
            'page'       => 'purchases',
            'pageTitle'  => 'Purchase ' . $purchase['invoice_number'],
            'breadcrumb' => [['Purchases', 'purchases'], [$purchase['invoice_number']]],
            'purchase'   => $purchase,
            'canReceive' => Auth::hasPermission('receive-purchase'),
            'canManage'  => Auth::hasPermission('edit-purchase'),
        ]);
    }

    public function receive(int $id): void
    {
        requirePermission('receive-purchase');
        $this->requireCsrf();

        $service = new PurchaseService();
        $purchase = $service->find($id);
        if ($purchase === null) {
            abort(404, 'Purchase not found.');
        }

        $result = $service->receive($id);
        if ($result['ok']) {
            AuditLogService::log('receive', 'purchases', $id, 'Purchase received: ' . $purchase['invoice_number']);
            flash_set('success', $result['message']);
        } else {
            flash_set('error', $result['message']);
        }
        $this->redirect('purchases/' . $id);
    }

    public function pay(int $id): void
    {
        requirePermission('edit-purchase');
        $this->requireCsrf();

        $service = new PurchaseService();
        $purchase = $service->find($id);
        if ($purchase === null) {
            abort(404, 'Purchase not found.');
        }

        $amount = (string) ($_POST['amount'] ?? '0');
        $method = (string) ($_POST['payment_method'] ?? 'cash');

        $result = $service->pay($id, $amount, $method);
        if ($result['ok']) {
            AuditLogService::log('payment', 'purchases', $id, 'Payment recorded: ' . $amount);
            flash_set('success', $result['message']);
        } else {
            flash_set('error', $result['message']);
        }
        $this->redirect('purchases/' . $id);
    }

    public function cancel(int $id): void
    {
        requirePermission('edit-purchase');
        $this->requireCsrf();

        $service = new PurchaseService();
        $purchase = $service->find($id);
        if ($purchase === null) {
            abort(404, 'Purchase not found.');
        }

        $result = $service->cancel($id);
        if ($result['ok']) {
            AuditLogService::log('delete', 'purchases', $id, 'Purchase cancelled: ' . $purchase['invoice_number']);
            flash_set('success', $result['message']);
        } else {
            flash_set('error', $result['message']);
        }
        $this->redirect('purchases/' . $id);
    }

    // --------------------------------------------------------------- helpers

    private function requireCsrf(): void
    {
        $csrf = (string) ($_POST['_csrf'] ?? '');
        if (!hash_equals((string) ($_SESSION['_csrf'] ?? ''), $csrf)) {
            abort(403, 'Invalid or expired security token. Please go back and try again.');
        }
    }
}