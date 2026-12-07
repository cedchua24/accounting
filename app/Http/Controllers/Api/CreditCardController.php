<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCreditCardAdjustmentRequest;
use App\Http\Requests\StoreCreditCardPaymentRequest;
use App\Http\Requests\StoreCreditCardTransactionRequest;
use App\Http\Requests\UpdateCreditCardTransactionRequest;
use App\Models\FinancialAccount;
use App\Models\FinancialAccountAdjustment;
use App\Models\Payment;
use App\Models\PaymentLine;
use App\Models\PaymentMethod;
use App\Models\PaymentObligation;
use App\Services\CreditCardCycleService;
use App\Services\CreditCardDepositBalanceService;
use App\Services\CreditCardPaymentService;
use App\Services\FinancialAccountAdjustmentService;
use App\Services\PaymentPostingService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CreditCardController extends Controller
{
    public function __construct(
        private CreditCardCycleService $cycles,
        private CreditCardDepositBalanceService $depositBalances,
        private CreditCardPaymentService $payments,
        private FinancialAccountAdjustmentService $adjustments,
        private PaymentPostingService $postingService,
    ) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'financial_institution_id' => ['nullable', 'integer', 'exists:financial_institutions,id'],
            'active' => ['nullable', 'boolean'],
            'as_of' => ['nullable', 'date'],
        ]);
        $asOf = Carbon::parse($filters['as_of'] ?? today()->toDateString())->startOfDay();

        $cards = FinancialAccount::query()
            ->with([
                'institution', 'userAccount', 'ownerBranch', 'accessibleBranches',
                'defaultDebitAccount',
                'creditCardStatements.allocations.payment',
                'creditCardStatements.charges.paymentLine.payment.branch',
                'creditCardStatements.charges.paymentLine.payment.purchaseOrder.branch',
            ])
            ->where('kind', 'credit_card')
            ->when($filters['branch_id'] ?? null, fn ($query, $branch) => $query->availableToBranch((int) $branch))
            ->when($filters['financial_institution_id'] ?? null, fn ($query, $institutionId) => $query->where('financial_institution_id', $institutionId))
            ->when(array_key_exists('active', $filters), fn ($query) => $query->where('is_active', $request->boolean('active')))
            ->orderBy('name')
            ->get()
            ->map(fn (FinancialAccount $card) => $this->summary($card, $asOf))
            ->sortBy(fn (array $card) => implode('|', [
                bccomp($card['nearest_payable_amount'], '0.0000', 4) === 1 ? '0' : '1',
                $card['nearest_payable_due_date'] ?? '9999-12-31',
                $card['name'],
            ]))
            ->values();
        $nearestPayable = $cards->first(fn (array $card) => bccomp($card['nearest_payable_amount'], '0.0000', 4) === 1);
        $totalsByCurrency = $cards
            ->groupBy('currency')
            ->map(fn ($currencyCards, $currency) => [
                'currency' => $currency,
                'total_credit_limit' => $this->sum($currencyCards, 'credit_limit'),
                'total_outstanding_balance' => $this->sum($currencyCards, 'outstanding_balance'),
                'total_available_credit' => $this->sum($currencyCards, 'available_credit'),
                'total_amount_due' => $this->sum($currencyCards, 'amount_due'),
                'total_deposited_amount' => $this->sum($currencyCards, 'deposited_amount'),
                'total_deposit_balance' => $this->sum($currencyCards, 'deposit_balance'),
            ])
            ->values();
        $singleCurrencyTotals = $totalsByCurrency->count() === 1 ? $totalsByCurrency->first() : null;

        return response()->json([
            'as_of' => $asOf->toDateString(),
            'total' => $cards->count(),
            'summary' => [
                'currency' => $singleCurrencyTotals['currency'] ?? null,
                'total_credit_limit' => $singleCurrencyTotals['total_credit_limit'] ?? null,
                'total_outstanding_balance' => $singleCurrencyTotals['total_outstanding_balance'] ?? null,
                'total_available_credit' => $singleCurrencyTotals['total_available_credit'] ?? null,
                'total_amount_due' => $singleCurrencyTotals['total_amount_due'] ?? null,
                'total_deposited_amount' => $singleCurrencyTotals['total_deposited_amount'] ?? null,
                'total_deposit_balance' => $singleCurrencyTotals['total_deposit_balance'] ?? null,
                'nearest_payable_due_date' => $nearestPayable['nearest_payable_due_date'] ?? null,
                'nearest_payable_amount' => $nearestPayable['nearest_payable_amount'] ?? '0.0000',
                'by_currency' => $totalsByCurrency,
            ],
            'data' => $cards,
        ]);
    }

    public function show(Request $request, FinancialAccount $financialAccount)
    {
        $filters = $request->validate([
            'as_of' => ['nullable', 'date'],
        ]);
        abort_unless($financialAccount->kind === 'credit_card', 404, 'The selected financial account is not a credit card.');

        $asOf = Carbon::parse($filters['as_of'] ?? today()->toDateString())->startOfDay();
        $financialAccount->load([
            'institution', 'userAccount', 'ownerBranch', 'accessibleBranches',
            'defaultDebitAccount',
            'creditCardStatements.allocations.payment',
            'creditCardStatements.linkedExpenses.expenseItem.category.expenseType',
            'creditCardStatements.linkedExpenses.financialAccountAdjustment',
        ]);

        $details = $this->summary($financialAccount, $asOf);
        $details['statement_history'] = $financialAccount->creditCardStatements
            ->map(fn (PaymentObligation $statement) => $this->statementDetails($statement))
            ->sortByDesc('statement_date')
            ->values();

        return response()->json($details);
    }

    public function paymentMethods(FinancialAccount $financialAccount)
    {
        abort_unless($financialAccount->kind === 'credit_card', 404, 'The selected financial account is not a credit card.');

        $methods = PaymentMethod::query()
            ->forCreditCardPayments()
            ->orderBy('name')
            ->get()
            ->map(fn (PaymentMethod $method) => [
                ...$method->toArray(),
                'compatible_funding_account_kinds' => $method->compatibleFundingAccountKinds(),
            ]);

        return response()->json([
            'credit_card_id' => $financialAccount->id,
            'data' => $methods,
        ]);
    }

    public function fundingAccounts(Request $request, FinancialAccount $financialAccount)
    {
        abort_unless($financialAccount->kind === 'credit_card', 404, 'The selected financial account is not a credit card.');

        $filters = $request->validate([
            'payment_method_id' => ['required', 'integer', 'exists:payment_methods,id'],
            'branch_id' => [
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->where('is_active', true),
            ],
        ]);
        $method = PaymentMethod::query()
            ->forCreditCardPayments()
            ->find($filters['payment_method_id']);
        if (! $method) {
            throw ValidationException::withMessages([
                'payment_method_id' => 'Select a payment method applicable to credit-card payments.',
            ]);
        }

        $accounts = FinancialAccount::query()
            ->with('institution', 'ownerBranch', 'accessibleBranches')
            ->where('is_active', true)
            ->where('usable_for_payments', true)
            ->where('currency', $financialAccount->currency)
            ->whereIn('kind', $method->compatibleFundingAccountKinds())
            ->whereHas('chartAccount', fn ($query) => $query->where('type', 'asset'))
            ->when($filters['branch_id'] ?? null, fn ($query, $branchId) => $query->availableToBranch((int) $branchId))
            ->orderBy('name')
            ->get();

        return response()->json([
            'credit_card_id' => $financialAccount->id,
            'payment_method' => $method,
            'branch_id' => isset($filters['branch_id']) ? (int) $filters['branch_id'] : null,
            'data' => $accounts,
        ]);
    }

    public function pay(StoreCreditCardPaymentRequest $request, FinancialAccount $financialAccount)
    {
        $result = $this->payments->pay($financialAccount, $request->validated(), $request->user()->id);

        return response()->json($result, 201);
    }

    public function settleFromBalance(Request $request, FinancialAccount $financialAccount)
    {
        $data = $request->validate([
            'payment_date' => ['required', 'date'],
            'statement_id' => ['nullable', 'integer', 'exists:payment_obligations,id'],
            'amount' => ['nullable', 'numeric', 'gt:0'],
            'additional_expense_amount' => ['nullable', 'numeric', 'gt:0'],
            'expense_item_id' => [
                'nullable', 'required_with:additional_expense_amount', 'integer',
                Rule::exists('expense_items', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)->where('is_hidden', false)),
            ],
            'expense_reason' => ['nullable', 'string', 'max:1000'],
            'expense_reference' => ['nullable', 'string', 'max:100'],
        ]);

        $result = $this->payments->settleFromBalance($financialAccount, $data, $request->user()->id);

        return response()->json($result, 201);
    }

    public function deposit(Request $request)
    {
        $data = $request->validate([
            'credit_card_id' => [
                'required', 'integer',
                Rule::exists('financial_accounts', 'id')->where(fn ($query) => $query
                    ->where('kind', 'credit_card')->where('is_active', true)),
            ],
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('is_active', true)],
            'funding_account_id' => ['required', Rule::exists('financial_accounts', 'id')->where('is_active', true)],
            'payment_method_id' => ['required', Rule::exists('payment_methods', 'id')->where('is_active', true)],
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'reference' => ['nullable', 'string', 'max:100'],
            'memo' => ['nullable', 'string'],
            'idempotency_key' => ['nullable', 'uuid', 'unique:payments,idempotency_key'],
        ]);
        $creditCard = FinancialAccount::findOrFail($data['credit_card_id']);
        unset($data['credit_card_id']);

        // A deposit remains unconsumed card balance until the user explicitly
        // applies it to a statement through settle-from-balance.
        $result = $this->payments->deposit($creditCard, $data, $request->user()->id);

        return response()->json($result, 201);
    }

    public function paidTransactions(Request $request)
    {
        $filters = $request->validate([
            'credit_card_id' => ['nullable', 'integer', 'exists:financial_accounts,id'],
            'account_holder_id' => ['nullable', 'integer', 'exists:user_accounts,id'],
            'financial_institution_id' => ['nullable', 'integer', 'exists:financial_institutions,id'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'status' => ['nullable', Rule::in(['posted', 'voided'])],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = Payment::query()
            ->where('type', 'chart_account')
            ->where('direction', 'outflow')
            ->whereIn('status', ['posted', 'voided'])
            ->whereHas('offsetAccount.financialAccount', fn ($account) => $account
                ->where('kind', 'credit_card')
                ->when($filters['credit_card_id'] ?? null, fn ($card, $id) => $card->whereKey($id))
                ->when($filters['account_holder_id'] ?? null, fn ($card, $id) => $card->where('account_holder', $id))
                ->when($filters['financial_institution_id'] ?? null, fn ($card, $id) => $card->where('financial_institution_id', $id)))
            ->when($filters['date_from'] ?? null, fn ($payment, $date) => $payment->whereDate('payment_date', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($payment, $date) => $payment->whereDate('payment_date', '<=', $date))
            ->when($filters['status'] ?? null, fn ($payment, $status) => $payment->where('status', $status))
            ->when(trim((string) ($filters['search'] ?? '')), function ($payment, string $search) {
                $term = '%'.$search.'%';
                $payment->where(fn ($match) => $match
                    ->where('number', 'like', $term)
                    ->orWhere('memo', 'like', $term)
                    ->orWhereHas('lines', fn ($line) => $line
                        ->where('reference', 'like', $term)
                        ->orWhereHas('financialAccount', fn ($account) => $account->where('name', 'like', $term)))
                    ->orWhereHas('offsetAccount.financialAccount', fn ($card) => $card
                        ->where('name', 'like', $term)
                        ->orWhereHas('institution', fn ($institution) => $institution->where('name', 'like', $term))
                        ->orWhereHas('userAccount', fn ($holder) => $holder->where('name', 'like', $term))));
            });

        $summaryQuery = clone $query;
        $postedSummaryQuery = (clone $summaryQuery)->where('status', 'posted');
        $totalsByCurrency = (clone $postedSummaryQuery)->reorder()
            ->selectRaw('currency, COUNT(*) as transaction_count, SUM(amount) as total_paid')
            ->groupBy('currency')->orderBy('currency')->get()->map(fn ($row) => [
                'currency' => $row->currency,
                'transaction_count' => (int) $row->transaction_count,
                'total_paid' => number_format((float) $row->total_paid, 4, '.', ''),
            ])->values();
        $transactions = $query->with([
            'branch', 'lines.financialAccount.institution', 'lines.paymentMethod',
            'offsetAccount.financialAccount.institution', 'offsetAccount.financialAccount.userAccount',
            'allocations.obligation.linkedExpenses.expenseItem.category',
        ])->latest('payment_date')->latest('id')->paginate($filters['per_page'] ?? 20);
        $cards = FinancialAccount::query()->with('institution', 'userAccount')
            ->where('kind', 'credit_card')->where('is_active', true)->orderBy('name')->get();

        return response()->json([
            ...$transactions->toArray(),
            'summary' => [
                'transaction_count' => (clone $summaryQuery)->count(),
                'posted_count' => (clone $summaryQuery)->where('status', 'posted')->count(),
                'voided_count' => (clone $summaryQuery)->where('status', 'voided')->count(),
                'total_paid' => number_format((float) (clone $postedSummaryQuery)->sum('amount'), 4, '.', ''),
                'totals_by_currency' => $totalsByCurrency,
            ],
            'filters' => [
                'credit_cards' => $cards,
                'account_holders' => $cards->pluck('userAccount')->filter()->unique('id')->sortBy('name')->values(),
                'institutions' => $cards->pluck('institution')->filter()->unique('id')->sortBy('name')->values(),
            ],
        ]);
    }

    public function voidPayment(Request $request, Payment $payment)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $payment->loadMissing('offsetAccount.financialAccount');
        $creditCard = $payment->offsetAccount?->financialAccount;

        abort_unless(
            $payment->type === 'chart_account'
            && $payment->direction === 'outflow'
            && $creditCard?->kind === 'credit_card',
            404,
            'The selected credit-card payment was not found.'
        );

        return $this->postingService->void($payment, $data['reason'], $request->user()->id);
    }

    public function storeTransaction(StoreCreditCardTransactionRequest $request, FinancialAccount $financialAccount)
    {
        abort_unless($financialAccount->kind === 'credit_card', 404, 'The selected financial account is not a credit card.');

        $payment = DB::transaction(fn () => $this->postCardTransaction(
            $financialAccount,
            $request->validated(),
            $request->user()->id,
        ));

        return response()->json($payment, 201);
    }

    public function transactions(FinancialAccount $financialAccount)
    {
        abort_unless($financialAccount->kind === 'credit_card', 404, 'The selected financial account is not a credit card.');

        return PaymentLine::query()
            ->where('financial_account_id', $financialAccount->id)
            ->whereHas('paymentMethod', fn ($query) => $query->where('type', 'credit_card'))
            ->whereHas('payment', fn ($query) => $query
                ->where('direction', 'outflow')
                ->where('status', 'posted'))
            ->with(['payment.branch', 'payment.purchaseOrder.branch', 'obligationCharges.obligation'])
            ->get()
            ->sortByDesc(fn (PaymentLine $line) => $line->payment->payment_date?->format('Y-m-d').' '.str_pad((string) $line->payment_id, 12, '0', STR_PAD_LEFT))
            ->values()
            ->map(fn (PaymentLine $line) => [
                'id' => $line->payment->id,
                'number' => $line->payment->number,
                'payment_date' => $line->payment->payment_date?->toDateString(),
                'due_date' => $line->obligationCharges->first()?->obligation?->due_date?->toDateString(),
                'amount' => $line->amount,
                'installment_count' => $line->installment_count,
                'reference' => $line->reference,
                'memo' => $line->payment->memo,
                'currency' => $line->payment->currency,
                'purchase_order_number' => $line->payment->purchaseOrder?->number,
                'branch_name' => $line->payment->branch?->name
                    ?? $line->payment->purchaseOrder?->branch?->name,
            ]);
    }

    public function updateTransaction(UpdateCreditCardTransactionRequest $request, FinancialAccount $financialAccount, Payment $payment)
    {
        abort_unless($financialAccount->kind === 'credit_card', 404, 'The selected financial account is not a credit card.');

        $replacement = DB::transaction(function () use ($request, $financialAccount, $payment) {
            $original = Payment::query()
                ->with('lines.paymentMethod')
                ->lockForUpdate()
                ->findOrFail($payment->id);
            $cardLine = $original->lines->firstWhere('financial_account_id', $financialAccount->id);

            abort_unless(
                $original->direction === 'outflow'
                && $original->status === 'posted'
                && $cardLine?->paymentMethod?->type === 'credit_card',
                409,
                'Only an active posted credit-card charge can be edited.'
            );

            $data = [
                ...$request->validated(),
                'amount' => $cardLine->amount,
                'installment_count' => $cardLine->installment_count,
                'reference' => $cardLine->reference,
            ];

            $this->postingService->void($original, 'Edited credit-card transaction', $request->user()->id);
            $replacement = Payment::create([
                'number' => 'PAY-'.Str::upper((string) Str::ulid()),
                'branch_id' => $original->branch_id,
                'type' => $original->type,
                'direction' => $original->direction,
                'counterparty_id' => $original->counterparty_id,
                'sales_invoice_id' => $original->sales_invoice_id,
                'purchase_order_id' => $original->purchase_order_id,
                'expense_id' => $original->expense_id,
                'offset_account_id' => $original->offset_account_id,
                'payment_date' => $data['payment_date'],
                'currency' => $original->currency,
                'amount' => $cardLine->amount,
                'memo' => $data['memo'] ?? null,
                'created_by' => $request->user()->id,
            ]);
            $replacement->lines()->create([
                'financial_account_id' => $cardLine->financial_account_id,
                'payment_method_id' => $cardLine->payment_method_id,
                'amount' => $cardLine->amount,
                'installment_count' => $cardLine->installment_count,
                'reference' => $cardLine->reference,
            ]);
            $replacement->allocations()->createMany($original->allocations->map(fn ($allocation) => [
                'payment_obligation_id' => $allocation->payment_obligation_id,
                'amount' => $allocation->amount,
            ])->all());
            $replacement = $this->postingService->post(
                $replacement,
                $request->user()->id,
                $data['due_date'] ?? null,
            );
            $original->update(['void_reason' => "Edited and replaced by {$replacement->number}"]);
            $replacement->setAttribute('replaced_payment_id', $original->id);

            return $replacement;
        });

        return response()->json($replacement);
    }

    private function postCardTransaction(FinancialAccount $financialAccount, array $data, ?int $userId): Payment
    {
        $card = FinancialAccount::query()->with('defaultDebitAccount')->lockForUpdate()->findOrFail($financialAccount->id);
        $amount = bcadd((string) $data['amount'], '0', 4);

        if (! $card->defaultDebitAccount?->is_active || ! $card->defaultDebitAccount?->is_postable) {
            throw ValidationException::withMessages([
                'credit_card' => 'The credit card must have an active, postable dedicated debit ledger.',
            ]);
        }

        $method = PaymentMethod::query()
            ->where('type', 'credit_card')
            ->where('is_active', true)
            ->orderBy('id')
            ->first();
        if (! $method) {
            throw ValidationException::withMessages([
                'credit_card' => 'Configure one active credit-card payment method before posting transactions.',
            ]);
        }

        if (bccomp((string) $card->available_balance, $amount, 4) === -1) {
            throw ValidationException::withMessages([
                'amount' => "The transaction exceeds the card's available credit of {$card->currency} {$card->available_balance}.",
            ]);
        }

        $payment = Payment::create([
            'number' => 'PAY-'.Str::upper((string) Str::ulid()),
            'branch_id' => null,
            'type' => 'chart_account',
            'direction' => 'outflow',
            'offset_account_id' => $card->default_debit_account_id,
            'payment_date' => $data['payment_date'],
            'currency' => $card->currency,
            'amount' => $amount,
            'idempotency_key' => $data['idempotency_key'] ?? null,
            'memo' => $data['memo'] ?? null,
            'created_by' => $userId,
        ]);
        $payment->lines()->create([
            'financial_account_id' => $card->id,
            'payment_method_id' => $method->id,
            'amount' => $amount,
            'installment_count' => $data['installment_count'] ?? 1,
            'reference' => $data['reference'] ?? null,
        ]);

        return $this->postingService->post($payment, $userId, $data['due_date'] ?? null);
    }

    public function adjustments(Request $request, FinancialAccount $financialAccount)
    {
        abort_unless($financialAccount->kind === 'credit_card', 404, 'The selected financial account is not a credit card.');
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['draft', 'posted', 'voided'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $adjustments = FinancialAccountAdjustment::query()
            ->with($this->adjustmentRelations())
            ->where('financial_account_id', $financialAccount->id)
            ->whereNotNull('payment_obligation_id')
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['from'] ?? null, fn ($query, $date) => $query->whereDate('adjustment_date', '>=', $date))
            ->when($filters['to'] ?? null, fn ($query, $date) => $query->whereDate('adjustment_date', '<=', $date))
            ->latest('adjustment_date')
            ->latest('id')
            ->paginate()
            ->through(fn (FinancialAccountAdjustment $adjustment) => $this->adjustmentDetails($adjustment));

        return response()->json($adjustments);
    }

    public function storeAdjustment(StoreCreditCardAdjustmentRequest $request, FinancialAccount $financialAccount)
    {
        $adjustment = $this->adjustments->createCreditCardAdjustment(
            $financialAccount,
            $request->validated(),
            $request->user()->id,
        );

        return response()->json($this->adjustmentDetails($adjustment), 201);
    }

    public function showAdjustment(FinancialAccount $financialAccount, FinancialAccountAdjustment $financialAccountAdjustment)
    {
        $this->assertCardAdjustment($financialAccount, $financialAccountAdjustment);

        return response()->json($this->adjustmentDetails(
            $financialAccountAdjustment->load($this->adjustmentRelations())
        ));
    }

    public function voidAdjustment(Request $request, FinancialAccount $financialAccount, FinancialAccountAdjustment $financialAccountAdjustment)
    {
        $this->assertCardAdjustment($financialAccount, $financialAccountAdjustment);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $adjustment = $this->adjustments->void($financialAccountAdjustment, $data['reason'], $request->user()->id);

        return response()->json($this->adjustmentDetails($adjustment));
    }

    private function assertCardAdjustment(FinancialAccount $financialAccount, FinancialAccountAdjustment $adjustment): void
    {
        abort_unless(
            $financialAccount->kind === 'credit_card'
            && (int) $adjustment->financial_account_id === (int) $financialAccount->id
            && $adjustment->payment_obligation_id !== null,
            404,
            'The selected credit-card adjustment was not found.'
        );
    }

    private function adjustmentDetails(FinancialAccountAdjustment $adjustment): array
    {
        $difference = (string) $adjustment->adjustment_amount;

        return [
            'id' => $adjustment->id,
            'number' => $adjustment->number,
            'status' => $adjustment->status,
            'adjustment_date' => $adjustment->adjustment_date?->toDateString(),
            'currency' => $adjustment->currency,
            'expected_amount_due_before' => $adjustment->expected_amount_due_before,
            'paid_amount_before' => $adjustment->paid_amount_before,
            'actual_amount_due' => $adjustment->actual_amount_due,
            'adjustment_amount' => $difference,
            'direction' => bccomp($difference, '0.0000', 4) === 1
                ? 'INCREASE'
                : (bccomp($difference, '0.0000', 4) === -1 ? 'DECREASE' : 'NO_CHANGE'),
            'reference' => $adjustment->reference,
            'reason' => $adjustment->reason,
            'credit_card' => $adjustment->financialAccount,
            'statement' => $adjustment->paymentObligation,
            'adjustment_account' => $adjustment->adjustmentAccount,
            'journal_transactions' => $adjustment->journalEntries,
            'expense' => $adjustment->linkedExpense,
            'audit' => [
                'created_by' => $adjustment->createdBy,
                'created_at' => $adjustment->created_at,
                'posted_by' => $adjustment->postedBy,
                'posted_at' => $adjustment->posted_at,
                'voided_by' => $adjustment->voidedBy,
                'voided_at' => $adjustment->voided_at,
                'void_reason' => $adjustment->void_reason,
            ],
        ];
    }

    private function adjustmentRelations(): array
    {
        return [
            'financialAccount.institution', 'financialAccount.chartAccount',
            'adjustmentAccount', 'paymentObligation', 'journalEntries.lines.chartAccount',
            'linkedExpense.expenseItem.category.expenseType',
            'createdBy', 'postedBy', 'voidedBy',
        ];
    }

    private function summary(FinancialAccount $card, Carbon $asOf): array
    {
        [$nextClosingDate] = $this->cycles->cycleDates($asOf->copy(), $card);
        $statements = $card->creditCardStatements
            ->map(fn (PaymentObligation $statement) => $this->statementSummary($statement))
            ->filter(fn (array $statement) => bccomp($statement['balance_due'], '0.0000', 4) === 1)
            ->sortBy('due_date')
            ->values();
        $nearestStatement = $statements->first();
        $nearestStatementModel = $nearestStatement
            ? $card->creditCardStatements->firstWhere('id', $nearestStatement['id'])
            : null;
        $sourcePayment = $nearestStatementModel?->charges
            ->map(fn ($charge) => $charge->paymentLine?->payment)
            ->filter(fn (?Payment $payment) => $payment?->status === 'posted' && $payment->purchaseOrder)
            ->sortByDesc('id')
            ->first();
        $nearestDueDate = $nearestStatement
            ? Carbon::parse($nearestStatement['due_date'])->startOfDay()
            : null;
        $nearestPayableAmount = $nearestStatement['balance_due'] ?? '0.0000';
        $amountDue = $statements->reduce(
            fn (string $total, array $statement) => bcadd($total, $statement['balance_due'], 4),
            '0.0000'
        );
        $depositSummary = $this->depositBalances->summary($card);
        $depositedAmount = $depositSummary['deposited_amount'];
        $depositBalance = $depositSummary['deposit_balance'];
        $ledgerBalance = bcadd((string) $card->current_balance, '0', 4);
        $grossCardBalance = bcadd($ledgerBalance, $depositBalance, 4);
        $outstandingBalance = bccomp($grossCardBalance, $amountDue, 4) === -1 ? $amountDue : $grossCardBalance;
        $outstandingBalance = bccomp($outstandingBalance, '0.0000', 4) === 1 ? $outstandingBalance : '0.0000';
        $availableCredit = $card->available_balance;
        $daysUntilDue = $nearestDueDate ? $asOf->diffInDays($nearestDueDate, false) : null;

        return [
            'id' => $card->id,
            'created_at' => $card->created_at?->toDateString(),
            'name' => $card->name,
            'account_holder' => $card->account_holder,
            'user_account' => $card->userAccount,
            'institution' => $card->institution,
            'owner_branch' => $card->ownerBranch,
            'accessible_branches' => $card->accessibleBranches,
            'default_debit_account' => $card->defaultDebitAccount,
            'is_company_wide' => $card->is_company_wide,
            'masked_account_number' => $card->masked_account_number,
            'currency' => $card->currency,
            'credit_limit' => $card->credit_limit,
            'outstanding_balance' => $outstandingBalance,
            'available_credit' => $availableCredit,
            'deposited_amount' => $depositedAmount,
            'deposit_balance' => $depositBalance,
            'amount_due' => $amountDue,
            'nearest_payable_due_date' => $nearestDueDate?->toDateString(),
            'nearest_payable_amount' => $nearestPayableAmount,
            'source_purchase_order_number' => $sourcePayment?->purchaseOrder?->number,
            'source_branch_name' => $sourcePayment?->branch?->name
                ?? $sourcePayment?->purchaseOrder?->branch?->name,
            'next_due_amount' => $nearestPayableAmount,
            'statement_day' => $card->statement_day,
            'due_day' => $card->due_day,
            'next_closing_date' => $nextClosingDate->toDateString(),
            'nearest_due_date' => $nearestDueDate?->toDateString(),
            'days_until_due' => $daysUntilDue,
            'due_status' => $this->dueStatus($amountDue, $daysUntilDue),
            'is_active' => $card->is_active,
            'unpaid_statements' => $statements,
        ];
    }

    private function statementSummary(PaymentObligation $statement): array
    {
        $total = bcadd(
            bcadd((string) $statement->principal_amount, (string) $statement->interest_amount, 4),
            bcadd((string) $statement->fee_amount, (string) $statement->adjustment_amount, 4),
            4
        );
        $paid = $statement->allocations
            ->filter(fn ($allocation) => $allocation->payment?->status === 'posted')
            ->reduce(fn (string $sum, $allocation) => bcadd($sum, (string) $allocation->amount, 4), '0.0000');
        $balance = bcsub($total, $paid, 4);

        return [
            'id' => $statement->id,
            'number' => $statement->number,
            'statement_date' => $statement->statement_date?->toDateString(),
            'due_date' => $statement->due_date->toDateString(),
            'status' => $statement->status,
            'total_amount' => $total,
            'paid_amount' => $paid,
            'balance_due' => bccomp($balance, '0.0000', 4) === 1 ? $balance : '0.0000',
            'minimum_due' => $statement->minimum_due,
        ];
    }

    private function statementDetails(PaymentObligation $statement): array
    {
        return $this->statementSummary($statement) + [
            'payments' => $statement->allocations
                ->filter(fn ($allocation) => $allocation->payment)
                ->map(fn ($allocation) => [
                    'id' => $allocation->payment->id,
                    'number' => $allocation->payment->number,
                    'payment_date' => $allocation->payment->payment_date?->toDateString(),
                    'status' => $allocation->payment->status,
                    'amount' => $allocation->amount,
                ])
                ->values(),
            'linked_expenses' => $statement->linkedExpenses
                ->map(fn ($expense) => [
                    'id' => $expense->id,
                    'number' => $expense->number,
                    'amount' => $expense->amount,
                    'currency' => $expense->currency,
                    'expense_date' => $expense->expense_date?->toDateString(),
                    'status' => $expense->status,
                    'description' => $expense->description,
                    'reference' => $expense->reference,
                    'expense_item' => $expense->expenseItem,
                    'expense_category' => $expense->expenseItem?->category,
                    'expense_type' => $expense->expenseItem?->category?->expenseType,
                    'adjustment_id' => $expense->financial_account_adjustment_id,
                ])
                ->values(),
        ];
    }

    private function dueStatus(string $amountDue, ?int $daysUntilDue): string
    {
        if (bccomp($amountDue, '0.0000', 4) !== 1) {
            return 'NO_AMOUNT_DUE';
        }
        if ($daysUntilDue < 0) {
            return 'OVERDUE';
        }
        if ($daysUntilDue === 0) {
            return 'DUE_TODAY';
        }

        if ($daysUntilDue <= 7) {
            return 'DUE_URGENT';
        }

        return $daysUntilDue <= 10 ? 'DUE_SOON' : 'UPCOMING';
    }

    private function sum($items, string $field): string
    {
        return $items->reduce(
            fn (string $total, array $item) => bcadd($total, (string) ($item[$field] ?? '0'), 4),
            '0.0000'
        );
    }
}
