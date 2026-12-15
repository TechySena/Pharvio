<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;
use Pharvio\Services\AccountingService;
use Pharvio\Services\AuditLogService;

/**
 * Accounting (Phase 12).
 *
 * Permissions:
 *   view-accounting   → overview dashboard (P&L + balances + ledger)
 *   view-income       → income list
 *   create-income     → record income
 *   view-expenses     → expense list
 *   create-expense    → record expenses
 *   manage-accounts   → financial account management
 */
final class AccountingController extends BaseController
{
    private const PER_PAGE = 15;

    public function index(): void
    {
        requirePermission('view-accounting');

        $service = new AccountingService();
        $data    = $service->overview(
            trim((string) ($_GET['date_from'] ?? '')),
            trim((string) ($_GET['date_to'] ?? ''))
        );

        $this->view('accounting.index', [
            'title'      => 'Accounting — ' . APP_NAME,
            'page'       => 'accounting',
            'pageTitle'  => 'Accounting',
            'kpis'       => $data['kpis'],
            'accounts'   => $data['accounts'],
            'ledger'     => $data['ledger'],
            'permissions' => [
                'income'    => Auth::hasPermission('view-income'),
                'expenses'  => Auth::hasPermission('view-expenses'),
                'accounts'  => Auth::hasPermission('manage-accounts'),
            ],
            'date_from'  => trim((string) ($_GET['date_from'] ?? '')),
            'date_to'    => trim((string) ($_GET['date_to'] ?? '')),
        ]);
    }

    // ------------------------------------------------------------------ income

    public function income(): void
    {
        requirePermission('view-income');

        $service = new AccountingService();
        $filters = [
            'q'              => trim((string) ($_GET['q'] ?? '')),
            'payment_method' => (string) ($_GET['payment_method'] ?? ''),
            'date_from'      => (string) ($_GET['date_from'] ?? ''),
            'date_to'        => (string) ($_GET['date_to'] ?? ''),
        ];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->incomeList($filters, $page, self::PER_PAGE);

        $this->view('accounting.income', [
            'title'      => 'Income — ' . APP_NAME,
            'page'       => 'accounting',
            'pageTitle'  => 'Income',
            'breadcrumb' => [['Accounting', 'accounting'], ['Income']],
            'items'      => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
            'canCreate'  => Auth::hasPermission('create-income'),
        ]);
    }

    public function incomeCreate(): void
    {
        requirePermission('create-income');

        $this->view('accounting.income_form', [
            'title'      => 'Record Income — ' . APP_NAME,
            'page'       => 'accounting',
            'pageTitle'  => 'Record Income',
            'breadcrumb' => [['Accounting', 'accounting'], ['Income', 'accounting/income'], ['Record']],
            'accounts'   => (new AccountingService())->accountOptions(),
            'isIncome'   => true,
            'old'        => $_SESSION['_old'] ?? [],
            'errors'     => flash_get('validation_errors', []),
        ]);
        unset($_SESSION['_old']);
    }

    public function incomeStore(): void
    {
        requirePermission('create-income');
        $this->requireCsrf();

        $data = [
            'account_id'     => (string) ($_POST['account_id'] ?? ''),
            'amount'         => (string) ($_POST['amount'] ?? '0'),
            'source'         => trim((string) ($_POST['source'] ?? '')),
            'description'    => trim((string) ($_POST['description'] ?? '')),
            'income_date'    => trim((string) ($_POST['income_date'] ?? date('Y-m-d'))),
            'payment_method' => in_array($_POST['payment_method'] ?? '', ['cash','mobile_money','card','bank_transfer','credit','other'], true)
                ? $_POST['payment_method'] : 'cash',
            'reference'      => trim((string) ($_POST['reference'] ?? '')),
        ];

        $errors = $this->validateMoney($data, 'income');
        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = $data;
            $this->redirect('accounting/income/create');
        }

        $service = new AccountingService();
        $id = $service->createIncome($data, (int) Auth::id());

        AuditLogService::log(
            'create',
            'income',
            $id,
            'Income recorded: ' . $data['source'] . ' (¢' . $data['amount'] . ')',
            [],
            $data
        );
        flash_set('success', 'Income of ' . money($data['amount']) . ' recorded.');
        $this->redirect('accounting/income');
    }

    // ------------------------------------------------------------------ expenses

    public function expenses(): void
    {
        requirePermission('view-expenses');

        $service = new AccountingService();
        $filters = [
            'q'              => trim((string) ($_GET['q'] ?? '')),
            'payment_method' => (string) ($_GET['payment_method'] ?? ''),
            'date_from'      => (string) ($_GET['date_from'] ?? ''),
            'date_to'        => (string) ($_GET['date_to'] ?? ''),
        ];
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $result = $service->expenseList($filters, $page, self::PER_PAGE);

        $this->view('accounting.expenses', [
            'title'      => 'Expenses — ' . APP_NAME,
            'page'       => 'accounting',
            'pageTitle'  => 'Expenses',
            'breadcrumb' => [['Accounting', 'accounting'], ['Expenses']],
            'items'      => $result['items'],
            'pagination' => $result,
            'filters'    => $filters,
            'canCreate'  => Auth::hasPermission('create-expense'),
        ]);
    }

    public function expenseCreate(): void
    {
        requirePermission('create-expense');

        $this->view('accounting.expense_form', [
            'title'      => 'Record Expense — ' . APP_NAME,
            'page'       => 'accounting',
            'pageTitle'  => 'Record Expense',
            'breadcrumb' => [['Accounting', 'accounting'], ['Expenses', 'accounting/expenses'], ['Record']],
            'accounts'   => (new AccountingService())->accountOptions(),
            'old'        => $_SESSION['_old'] ?? [],
            'errors'     => flash_get('validation_errors', []),
        ]);
        unset($_SESSION['_old']);
    }

    public function expenseStore(): void
    {
        requirePermission('create-expense');
        $this->requireCsrf();

        $data = [
            'category'       => trim((string) ($_POST['category'] ?? 'other')),
            'account_id'     => (string) ($_POST['account_id'] ?? ''),
            'payee'          => trim((string) ($_POST['payee'] ?? '')),
            'amount'         => (string) ($_POST['amount'] ?? '0'),
            'expense_date'   => trim((string) ($_POST['expense_date'] ?? date('Y-m-d'))),
            'payment_method' => in_array($_POST['payment_method'] ?? '', ['cash','mobile_money','card','bank_transfer','other'], true)
                ? $_POST['payment_method'] : 'cash',
            'description'    => trim((string) ($_POST['description'] ?? '')),
            'reference'      => trim((string) ($_POST['reference'] ?? '')),
        ];

        $errors = $this->validateMoney($data, 'expense');
        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = $data;
            $this->redirect('accounting/expenses/create');
        }

        $service = new AccountingService();
        $id = $service->createExpense($data, (int) Auth::id());

        AuditLogService::log(
            'create',
            'expenses',
            $id,
            'Expense recorded: ' . ($data['payee'] !== '' ? $data['payee'] : $data['category']) . ' (¢' . $data['amount'] . ')',
            [],
            $data
        );
        flash_set('success', 'Expense of ' . money($data['amount']) . ' recorded.');
        $this->redirect('accounting/expenses');
    }

    // ------------------------------------------------------------------ accounts

    public function accounts(): void
    {
        requirePermission('manage-accounts');

        $service = new AccountingService();

        $this->view('accounting.accounts', [
            'title'      => 'Accounts — ' . APP_NAME,
            'page'       => 'accounting',
            'pageTitle'  => 'Financial Accounts',
            'breadcrumb' => [['Accounting', 'accounting'], ['Accounts']],
            'accounts'   => $service->accountsList(),
        ]);
    }

    public function accountCreate(): void
    {
        requirePermission('manage-accounts');

        $this->view('accounting.account_form', [
            'title'      => 'Add Account — ' . APP_NAME,
            'page'       => 'accounting',
            'pageTitle'  => 'Add Account',
            'breadcrumb' => [['Accounting', 'accounting'], ['Accounts', 'accounting/accounts'], ['Add']],
            'old'        => $_SESSION['_old'] ?? [],
            'errors'     => flash_get('validation_errors', []),
        ]);
        unset($_SESSION['_old']);
    }

    public function accountStore(): void
    {
        requirePermission('manage-accounts');
        $this->requireCsrf();

        $data = [
            'name'            => trim((string) ($_POST['name'] ?? '')),
            'type'            => in_array($_POST['type'] ?? '', ['cash','mobile_money','bank','other'], true) ? $_POST['type'] : 'cash',
            'account_number'  => trim((string) ($_POST['account_number'] ?? '')),
            'description'     => trim((string) ($_POST['description'] ?? '')),
            'opening_balance' => (string) ($_POST['opening_balance'] ?? '0'),
            'is_default'      => isset($_POST['is_default']) ? 1 : 0,
        ];

        $errors = [];
        if ($data['name'] === '') {
            $errors[] = 'Account name is required.';
        } elseif (mb_strlen($data['name']) > 100) {
            $errors[] = 'Account name must be 100 characters or fewer.';
        }
        if (!is_numeric($data['opening_balance']) || (float) $data['opening_balance'] < 0) {
            $errors[] = 'Opening balance must be zero or a positive number.';
        }

        if ($errors !== []) {
            flash_set('validation_errors', $errors);
            $_SESSION['_old'] = $data;
            $this->redirect('accounting/accounts/create');
        }

        $service = new AccountingService();
        $id = $service->createAccount($data);

        AuditLogService::log('create', 'accounts', $id, 'Account created: ' . $data['name'], [], $data);
        flash_set('success', 'Account "' . $data['name'] . '" added.');
        $this->redirect('accounting/accounts');
    }

    public function accountDelete(int $id): void
    {
        requirePermission('manage-accounts');
        $this->requireCsrf();

        $service = new AccountingService();
        if ($service->deleteAccount($id)) {
            AuditLogService::log('delete', 'accounts', $id, 'Account deactivated', [], []);
            flash_set('success', 'Account deactivated.');
        } else {
            flash_set('error', 'The account cannot be deactivated because it is the default account or has linked income/expense records.');
        }
        $this->redirect('accounting/accounts');
    }

    // --------------------------------------------------------------- helpers

    private function validateMoney(array $d, string $type): array
    {
        $errors = [];
        $dateKey = $type === 'income' ? 'income_date' : 'expense_date';

        if (!is_numeric($d['amount']) || (float) $d['amount'] <= 0) {
            $errors[] = 'Enter an amount greater than zero.';
        }
        if ($type === 'income' && $d['source'] === '') {
            $errors[] = 'Income source is required.';
        }
        if ($d[$dateKey] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d[$dateKey])) {
            $errors[] = 'Enter a valid date.';
        }
        if ($d['account_id'] !== '' && (!is_numeric($d['account_id']) || (int) $d['account_id'] < 1)) {
            $errors[] = 'Select a valid account.';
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