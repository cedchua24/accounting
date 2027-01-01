<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\ChartAccountController;
use App\Http\Controllers\Api\ChartAccountGroupController;
use App\Http\Controllers\Api\ChequeController;
use App\Http\Controllers\Api\CollectionController;
use App\Http\Controllers\Api\CounterpartyController;
use App\Http\Controllers\Api\CreditCardController;
use App\Http\Controllers\Api\CustomerPaymentReconciliationController;
use App\Http\Controllers\Api\CustomerPaymentExcessAllocationController;
use App\Http\Controllers\Api\CustomerCreditController;
use App\Http\Controllers\Api\CustomerRefundController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\EndOfDaySettlementController;
use App\Http\Controllers\Api\ExpenseCategoryController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\ExpenseItemController;
use App\Http\Controllers\Api\ExpenseLedgerController;
use App\Http\Controllers\Api\ExpenseSetupController;
use App\Http\Controllers\Api\ExpenseTypeController;
use App\Http\Controllers\Api\FinancialAccountAdjustmentController;
use App\Http\Controllers\Api\FinancialAccountApplicationTypeController;
use App\Http\Controllers\Api\FinancialAccountController;
use App\Http\Controllers\Api\FinancialAccountTransferController;
use App\Http\Controllers\Api\FinancialAccountTypeController;
use App\Http\Controllers\Api\FinancialInstitutionController;
use App\Http\Controllers\Api\ForecastController;
use App\Http\Controllers\Api\IntegratedCustomerOrderController;
use App\Http\Controllers\Api\IntegratedExpenseController;
use App\Http\Controllers\Api\IntegratedPurchaseOrderController;
use App\Http\Controllers\Api\InterbranchOrderController;
use App\Http\Controllers\Api\JournalEntryController;
use App\Http\Controllers\Api\LoanController;
use App\Http\Controllers\Api\LoanInstallmentController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PaymentMethodController;
use App\Http\Controllers\Api\PaymentObligationController;
use App\Http\Controllers\Api\PurchaseOrderController;
use App\Http\Controllers\Api\SalesInvoiceController;
use App\Http\Controllers\Api\ShopBranchController;
use App\Http\Controllers\Api\TransactionTypeController;
use App\Http\Controllers\Api\UnidentifiedReceiptController;
use App\Http\Controllers\Api\UserAccountController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
Route::post('/integrations/bakingstore/session', [AuthController::class, 'exchangeBakingStoreSession'])
    ->middleware('throttle:10,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/integrations/shop-branches', [ShopBranchController::class, 'index']);
    Route::get('/integrations/shop-branch', [ShopBranchController::class, 'show']);
    Route::get('/collections', [CollectionController::class, 'index']);
    Route::get('/customer-credits', [CustomerCreditController::class, 'index']);
    Route::get('/customer-credits/history', [CustomerCreditController::class, 'history']);
    Route::get('/customer-credits/movements', [CustomerCreditController::class, 'movementHistory']);
    Route::get('/customer-credits/payment-methods', [CustomerCreditController::class, 'byPaymentMethod']);
    Route::get('/customer-credits/payment-methods/history', [CustomerCreditController::class, 'paymentMethodHistory']);
    Route::get('/unidentified-receipts', [UnidentifiedReceiptController::class, 'index']);
    Route::post('/unidentified-receipts', [UnidentifiedReceiptController::class, 'store']);
    Route::get('/unidentified-receipts/{unidentifiedReceipt}', [UnidentifiedReceiptController::class, 'show']);
    Route::post('/unidentified-receipts/{unidentifiedReceipt}/resolve', [UnidentifiedReceiptController::class, 'resolve']);
    Route::get('/dashboard/total-cash-balance', [DashboardController::class, 'totalCashBalance']);
    Route::get('/dashboard/collections', [DashboardController::class, 'collections']);
    Route::get('/dashboard/payments', [DashboardController::class, 'payments']);
    Route::get('/dashboard/upcoming-dues', [DashboardController::class, 'upcomingDues']);
    Route::get('/dashboard/upcoming-dues-list', [DashboardController::class, 'upcomingDuesList']);
    Route::get('/dashboard/cash-flow', [DashboardController::class, 'cashFlow']);
    Route::get('/dashboard/recent-activity', [DashboardController::class, 'recentActivity']);
    Route::get('/forecast/cash', [ForecastController::class, 'index']);
    Route::get('/financial-account-application-types', [FinancialAccountApplicationTypeController::class, 'index']);
    Route::get('/financial-account-types', [FinancialAccountTypeController::class, 'index']);
    Route::get('/transaction-types', [TransactionTypeController::class, 'index']);
    Route::get('/credit-cards', [CreditCardController::class, 'index']);
    Route::post('/credit-cards/deposits', [CreditCardController::class, 'deposit']);
    Route::get('/credit-cards/paid-transactions', [CreditCardController::class, 'paidTransactions']);
    Route::post('/credit-cards/payments/{payment}/void', [CreditCardController::class, 'voidPayment']);
    Route::get('/credit-cards/{financialAccount}', [CreditCardController::class, 'show']);
    Route::get('/credit-cards/{financialAccount}/payment-methods', [CreditCardController::class, 'paymentMethods']);
    Route::get('/credit-cards/{financialAccount}/funding-accounts', [CreditCardController::class, 'fundingAccounts']);
    Route::get('/credit-cards/{financialAccount}/transactions', [CreditCardController::class, 'transactions']);
    Route::post('/credit-cards/{financialAccount}/transactions', [CreditCardController::class, 'storeTransaction']);
    Route::put('/credit-cards/{financialAccount}/transactions/{payment}', [CreditCardController::class, 'updateTransaction']);
    Route::post('/credit-cards/{financialAccount}/payments', [CreditCardController::class, 'pay']);
    Route::post('/credit-cards/{financialAccount}/settle-from-balance', [CreditCardController::class, 'settleFromBalance']);
    Route::get('/credit-cards/{financialAccount}/adjustments', [CreditCardController::class, 'adjustments']);
    Route::post('/credit-cards/{financialAccount}/adjustments', [CreditCardController::class, 'storeAdjustment']);
    Route::get('/credit-cards/{financialAccount}/adjustments/{financialAccountAdjustment}', [CreditCardController::class, 'showAdjustment']);
    Route::post('/credit-cards/{financialAccount}/adjustments/{financialAccountAdjustment}/void', [CreditCardController::class, 'voidAdjustment']);
    Route::apiResource('users', UserController::class)->middleware('super_admin');
    Route::get('/financial-institutions/list', [FinancialInstitutionController::class, 'list']);
    Route::get('/user-accounts/list', [UserAccountController::class, 'list']);
    Route::get('/branches/list', [BranchController::class, 'list']);
    Route::get('/chart-account-groups/list', [ChartAccountGroupController::class, 'list']);
    Route::get('/chart-accounts/list', [ChartAccountController::class, 'list']);
    Route::get('/chart-accounts/tree', [ChartAccountController::class, 'tree']);
    Route::get('/payment-methods/list', [PaymentMethodController::class, 'list']);
    Route::get('/cheques/summary', [ChequeController::class, 'summary']);
    Route::get('/cheques/banks', [ChequeController::class, 'banks']);
    Route::get('/cheques/banks/{financialAccount}/dues', [ChequeController::class, 'bankDues']);
    Route::get('/counterparties/list', [CounterpartyController::class, 'list']);
    Route::get('/expense-types/list', [ExpenseTypeController::class, 'list']);
    Route::get('/expense-categories/list', [ExpenseCategoryController::class, 'list']);
    Route::get('/expense-items/list', [ExpenseItemController::class, 'list']);
    Route::get('/expense-setup', [ExpenseSetupController::class, 'index']);
    Route::get('/expense-ledger', [ExpenseLedgerController::class, 'index']);
    Route::get('/expenses/ledger', [ExpenseLedgerController::class, 'index']);
    Route::apiResources([
        'chart-account-groups' => ChartAccountGroupController::class,
        'chart-accounts' => ChartAccountController::class,
        'expense-types' => ExpenseTypeController::class,
        'expense-categories' => ExpenseCategoryController::class,
        'expense-items' => ExpenseItemController::class,
        'branches' => BranchController::class,
        'financial-institutions' => FinancialInstitutionController::class,
        'financial-accounts' => FinancialAccountController::class,
        'user-accounts' => UserAccountController::class,
        'payment-methods' => PaymentMethodController::class,
        'payment-obligations' => PaymentObligationController::class,
        'counterparties' => CounterpartyController::class,
        'purchase-orders' => PurchaseOrderController::class,
        'expenses' => ExpenseController::class,
        'sales-invoices' => SalesInvoiceController::class,
    ]);
    Route::post('/expenses/{expense}/approve', [ExpenseController::class, 'approve']);
    Route::post('/expenses/{expense}/reject', [ExpenseController::class, 'reject']);
    Route::get('/payments/voided', [PaymentController::class, 'voided']);
    Route::apiResource('payments', PaymentController::class)->only(['index', 'store', 'show', 'destroy']);
    Route::get('/cheques/deposit-options', [ChequeController::class, 'depositOptions']);
    Route::post('/cheques/deposits', [ChequeController::class, 'deposit']);
    Route::get('/cheques/checking-accounts', [ChequeController::class, 'checkingAccounts']);
    Route::get('/cheques/checking-accounts/{financialAccount}', [ChequeController::class, 'checkingAccount']);
    Route::apiResource('cheques', ChequeController::class);
    Route::post('/cheques/{cheque}/mark-paid', [ChequeController::class, 'markPaid']);
    Route::get('/cheques/{cheque}/settlement-options', [ChequeController::class, 'settlementOptions']);
    Route::post('/cheques/{cheque}/settle', [ChequeController::class, 'settle']);
    Route::post('/cheques/{cheque}/void-settlement', [ChequeController::class, 'voidSettlement']);
    Route::patch('/cheques/{cheque}/due-date', [ChequeController::class, 'updateDueDate']);
    Route::get('/loans/creation-options', [LoanController::class, 'creationOptions']);
    Route::get('/loans/upcoming-dues', [LoanController::class, 'upcomingDues']);
      Route::get('/loan-payments', [LoanController::class, 'paidPayments']);
    Route::get('/loan-installments/upcoming-dues', [LoanController::class, 'upcomingDues']);
    Route::get('/loans/list', [LoanController::class, 'index']);
    Route::apiResource('loans', LoanController::class);
    Route::post('/loans/{loan}/cancel', [LoanController::class, 'cancel']);
    Route::get('/loans/{loan}/payment-methods', [LoanController::class, 'paymentMethods']);
    Route::get('/loans/{loan}/payment-accounts', [LoanController::class, 'paymentAccounts']);
    Route::get('/loans/{loan}/payments', [LoanController::class, 'payments']);
    Route::post('/loans/{loan}/payments', [LoanController::class, 'storePayment']);
      Route::post('/loans/{loan}/payments/{loanPayment}/void', [LoanController::class, 'voidPayment']);
    Route::delete('/loans/{loan}/payments/{loanPayment}', [LoanController::class, 'destroyPayment']);
    Route::patch('/loans/{loan}/installments/{loanInstallment}', [LoanInstallmentController::class, 'update']);
    Route::get('/loans/{loan}/installments/{loanInstallment}/adjustments', [LoanInstallmentController::class, 'adjustments']);
    Route::post('/payments/{payment}/post', [PaymentController::class, 'post']);
    Route::post('/payments/{payment}/void', [PaymentController::class, 'void']);
    Route::apiResource('customer-refunds', CustomerRefundController::class)
        ->parameters(['customer-refunds' => 'customerRefund'])
        ->only(['index', 'store', 'show', 'destroy']);
    Route::post('/customer-refunds/{customerRefund}/post', [CustomerRefundController::class, 'post']);
    Route::post('/customer-refunds/{customerRefund}/void', [CustomerRefundController::class, 'void']);
    Route::apiResource('end-of-day-settlements', EndOfDaySettlementController::class)
        ->parameters(['end-of-day-settlements' => 'endOfDaySettlement'])
        ->only(['index', 'store', 'show', 'destroy']);
    Route::post('/end-of-day-settlements/{endOfDaySettlement}/post', [EndOfDaySettlementController::class, 'post']);
    Route::post('/end-of-day-settlements/{endOfDaySettlement}/void', [EndOfDaySettlementController::class, 'void']);
    Route::get('/financial-accounts/{financialAccount}/balance', [FinancialAccountController::class, 'balance']);
    Route::get('/financial-accounts/{financialAccount}/transactions', [FinancialAccountController::class, 'movements']);
    Route::get('/financial-accounts/{financialAccount}/movements', [FinancialAccountController::class, 'movements']);
    Route::get('/financial-accounts/{financialAccount}/adjustments', [FinancialAccountAdjustmentController::class, 'accountIndex']);
    Route::post('/financial-accounts/{financialAccount}/adjustments', [FinancialAccountAdjustmentController::class, 'accountStore']);
    Route::get('/financial-accounts/{financialAccount}/adjustments/{financialAccountAdjustment}', [FinancialAccountAdjustmentController::class, 'accountShow']);
    Route::post('/financial-accounts/{financialAccount}/adjustments/{financialAccountAdjustment}/void', [FinancialAccountAdjustmentController::class, 'accountVoid']);
    Route::apiResource('account-transfers', FinancialAccountTransferController::class)
        ->parameters(['account-transfers' => 'financialAccountTransfer'])
        ->only(['index', 'store', 'show', 'destroy']);
    Route::post('/account-transfers/{financialAccountTransfer}/post', [FinancialAccountTransferController::class, 'post']);
    Route::post('/account-transfers/{financialAccountTransfer}/void', [FinancialAccountTransferController::class, 'void']);
    Route::apiResource('account-adjustments', FinancialAccountAdjustmentController::class)
        ->parameters(['account-adjustments' => 'financialAccountAdjustment'])
        ->only(['index', 'store', 'show', 'destroy']);
    Route::post('/account-adjustments/{financialAccountAdjustment}/post', [FinancialAccountAdjustmentController::class, 'post']);
    Route::post('/account-adjustments/{financialAccountAdjustment}/void', [FinancialAccountAdjustmentController::class, 'void']);
    Route::get('/integrations/customer-order', [IntegratedCustomerOrderController::class, 'show']);
    Route::post('/integrations/customer-orders/summaries', [IntegratedCustomerOrderController::class, 'summaries']);
    Route::get('/integrations/customer-orders/refund-candidates', [IntegratedCustomerOrderController::class, 'refundCandidates']);
    Route::post('/integrations/customer-orders/refund-candidates', [IntegratedCustomerOrderController::class, 'refundCandidates']);
    Route::post('/shopOrderTransaction/fetchOnlineShopOrderRefundTransactionListV2', [IntegratedCustomerOrderController::class, 'refundCandidates']);
    Route::get('/integrations/customer-payment-report', [IntegratedCustomerOrderController::class, 'paymentReport']);
    Route::post('/integrations/customer-order/payments', [IntegratedCustomerOrderController::class, 'store']);
    Route::get('/integrations/customer-credit', [IntegratedCustomerOrderController::class, 'availableCredit']);
    Route::get('/integrations/customer-credits', [CustomerCreditController::class, 'branchIndex']);
    Route::get('/integrations/customer-credits/history', [CustomerCreditController::class, 'branchHistory']);
    Route::post('/integrations/customer-order/credit', [IntegratedCustomerOrderController::class, 'applyCredit']);
    Route::get('/customer-payment-excess-allocations', [CustomerPaymentExcessAllocationController::class, 'index']);
    Route::get('/customer-payment-excess-allocations/{customerPaymentExcessAllocation}/settlement-options', [CustomerPaymentExcessAllocationController::class, 'settlementOptions']);
    Route::post('/customer-payment-excess-allocations/{customerPaymentExcessAllocation}/settlements', [CustomerPaymentExcessAllocationController::class, 'settle']);
    Route::get('/integrations/purchase-order', [IntegratedPurchaseOrderController::class, 'show']);
    Route::post('/integrations/purchase-orders/summaries', [IntegratedPurchaseOrderController::class, 'summaries']);
    Route::post('/integrations/purchase-order/payments', [IntegratedPurchaseOrderController::class, 'store']);
    Route::post('/integrations/expenses', [IntegratedExpenseController::class, 'store']);
    Route::post('/integrations/expenses/summaries', [IntegratedExpenseController::class, 'summaries']);
    Route::post('/integrations/expenses/cancel', [IntegratedExpenseController::class, 'cancel']);
    Route::get('/integrations/customer-payment-reconciliation', [CustomerPaymentReconciliationController::class, 'index']);
    Route::get('/integrations/unconfirmed-customer-payments', [CustomerPaymentReconciliationController::class, 'unconfirmed']);
    Route::put('/integrations/customer-payment-lines/{paymentLine}/confirmation', [CustomerPaymentReconciliationController::class, 'update']);
    Route::apiResource('interbranch-orders', InterbranchOrderController::class);
    Route::post('/interbranch-orders/{interbranchOrder}/post', [InterbranchOrderController::class, 'post']);
    Route::post('/interbranch-orders/{interbranchOrder}/void', [InterbranchOrderController::class, 'void']);
    Route::get('/journal-entries', [JournalEntryController::class, 'index']);
    Route::get('/journal-entries/{journalEntry}', [JournalEntryController::class, 'show']);
});
