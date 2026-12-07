<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreChequeRequest;
use App\Http\Requests\UpdateChequeDueDateRequest;
use App\Models\Cheque;
use App\Models\ChequeSettlement;
use App\Models\Expense;
use App\Models\ExpenseItem;
use App\Models\FinancialAccount;
use App\Models\JournalEntry;
use App\Models\PaymentMethod;
use App\Services\FinancialAccountTransferService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ChequeController extends Controller
{
    private const RELATIONS = ['branch', 'financialAccount.institution', 'financialAccount.userAccount', 'counterparty', 'payment.purchaseOrder', 'settlement.financialAccount.institution', 'settlement.financialAccount.userAccount', 'settlement.paymentMethod', 'settlement.linkedExpense.expenseItem.category', 'settlement.voidedBy'];

    public function __construct(private FinancialAccountTransferService $transfers) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'status' => ['nullable', Rule::in(['pending', 'deposited', 'paid', 'bounced', 'cancelled', 'outstanding', 'overdue', 'settled_history', 'voided'])],
            'due_from' => ['nullable', 'date'],
            'due_to' => ['nullable', 'date', 'after_or_equal:due_from'],
            'payment_from' => ['nullable', 'date'],
            'payment_to' => ['nullable', 'date', 'after_or_equal:payment_from'],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        return $this->filteredQuery($filters)
            ->with(self::RELATIONS)
            ->orderByRaw("CASE WHEN status IN ('pending', 'deposited') THEN 0 ELSE 1 END")
            ->orderBy('due_date')
            ->orderBy('id')
            ->paginate($filters['per_page'] ?? 15);
    }

    public function summary(Request $request)
    {
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'due_from' => ['nullable', 'date'],
            'due_to' => ['nullable', 'date', 'after_or_equal:due_from'],
        ]);
        $query = $this->filteredQuery($filters);
        $today = today()->toDateString();

        $amounts = (clone $query)->outstanding()
            ->select('currency', DB::raw('COUNT(*) AS cheque_count'), DB::raw('SUM(amount) AS amount'))
            ->groupBy('currency')
            ->orderBy('currency')
            ->toBase()
            ->get()
            ->map(fn ($row) => [
                'currency' => $row->currency,
                'cheque_count' => (int) $row->cheque_count,
                'amount' => number_format((float) $row->amount, 4, '.', ''),
            ]);

        return [
            'as_of' => $today,
            'counts' => [
                'overdue' => (clone $query)->outstanding()->whereDate('due_date', '<', $today)->count(),
                'due_today' => (clone $query)->outstanding()->whereDate('due_date', $today)->count(),
                'upcoming' => (clone $query)->outstanding()->whereDate('due_date', '>', $today)->count(),
                'paid' => (clone $query)->where('status', 'paid')->count(),
                'bounced' => (clone $query)->where('status', 'bounced')->count(),
            ],
            'outstanding_by_currency' => $amounts,
        ];
    }

    public function banks(Request $request)
    {
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'due_from' => ['nullable', 'date'],
            'due_to' => ['nullable', 'date', 'after_or_equal:due_from'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);
        $search = $filters['search'] ?? null;
        unset($filters['search']);
        $filters['status'] = 'outstanding';
        $today = today();

        $accounts = $this->filteredQuery($filters)
            ->whereNotNull('financial_account_id')
            ->with('financialAccount.institution', 'financialAccount.ownerBranch')
            ->orderBy('due_date')
            ->get()
            ->groupBy('financial_account_id')
            ->map(function ($cheques) use ($today) {
                $account = $cheques->first()->financialAccount;

                return [
                    'financial_account_id' => $account->id,
                    'account_name' => $account->name,
                    'masked_account_number' => $account->masked_account_number,
                    'currency' => $account->currency,
                    'institution' => $account->institution,
                    'owner_branch' => $account->ownerBranch,
                    'outstanding_count' => $cheques->count(),
                    'overdue_count' => $cheques->filter(fn ($cheque) => $cheque->due_date->isBefore($today))->count(),
                    'due_today_count' => $cheques->filter(fn ($cheque) => $cheque->due_date->isToday())->count(),
                    'upcoming_count' => $cheques->filter(fn ($cheque) => $cheque->due_date->isAfter($today))->count(),
                    'outstanding_amount' => number_format((float) $cheques->sum('amount'), 4, '.', ''),
                    'nearest_due_date' => $cheques->first()->due_date->toDateString(),
                ];
            })
            ->when($search, fn ($accounts, $value) => $accounts->filter(fn ($account) => str_contains(
                strtolower(($account['institution']?->name ?? '').' '.$account['account_name'].' '.($account['masked_account_number'] ?? '')),
                strtolower($value),
            )))
            ->sortBy(fn ($account) => strtolower(($account['institution']?->name ?? '').' '.$account['account_name']))
            ->values();

        return [
            'as_of' => $today->toDateString(),
            'data' => $accounts,
        ];
    }

    public function checkingAccounts()
    {
        $accounts = FinancialAccount::query()
            ->with('institution', 'ownerBranch', 'accessibleBranches')
            ->where('kind', 'checking_account')
            ->where('is_active', true)
            ->withCount([
                'cheques as outstanding_cheques_count' => fn ($query) => $query->outstanding(),
                'cheques as paid_cheques_count' => fn ($query) => $query->where('status', 'paid'),
            ])
            ->withSum(['cheques as outstanding_cheques_amount' => fn ($query) => $query->outstanding()], 'amount')
            ->withSum(['cheques as linked_outstanding_cheques_amount' => fn ($query) => $query->outstanding()->whereNotNull('payment_id')], 'amount')
            ->orderByDesc('is_active')->orderBy('name')->get()
            ->each(function (FinancialAccount $account) {
                $outstanding = (float) ($account->outstanding_cheques_amount ?? 0);
                $linkedOutstanding = (float) ($account->linked_outstanding_cheques_amount ?? 0);
                $account->setAttribute('outstanding_cheques_amount', number_format($outstanding, 4, '.', ''));
                $account->setAttribute('money_in_account', number_format((float) $account->available_balance + $linkedOutstanding, 4, '.', ''));
                $account->makeHidden('linked_outstanding_cheques_amount');
            });

        return [
            'data' => $accounts,
        ];
    }

    public function checkingAccount(FinancialAccount $financialAccount)
    {
        abort_unless($financialAccount->kind === 'checking_account', 404, 'Checking account not found.');

        $outstanding = $financialAccount->cheques()->outstanding();
        $outstandingAmount = (float) (clone $outstanding)->sum('amount');
        $linkedOutstandingAmount = (float) (clone $outstanding)->whereNotNull('payment_id')->sum('amount');
        $financialAccount->setAttribute(
            'money_in_account',
            number_format((float) $financialAccount->available_balance + $linkedOutstandingAmount, 4, '.', '')
        );

        return [
            'account' => $financialAccount->load('institution', 'ownerBranch', 'accessibleBranches'),
            'cheques' => Cheque::query()->where('financial_account_id', $financialAccount->id)
                ->with(self::RELATIONS)->latest('issue_date')->latest('id')->get(),
            'summary' => [
                'outstanding_count' => (clone $outstanding)->count(),
                'paid_count' => $financialAccount->cheques()->where('status', 'paid')->count(),
                'outstanding_amount' => number_format($outstandingAmount, 4, '.', ''),
                'money_in_account' => $financialAccount->money_in_account,
            ],
        ];
    }

    public function bankDues(Request $request, FinancialAccount $financialAccount)
    {
        abort_unless($financialAccount->kind === 'checking_account', 404, 'Cheque dues are only available for checking accounts.');
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'due_status' => ['nullable', Rule::in(['outstanding', 'overdue', 'due_today', 'upcoming'])],
            'due_from' => ['nullable', 'date'],
            'due_to' => ['nullable', 'date', 'after_or_equal:due_from'],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $filters['status'] = 'outstanding';
        $today = today();
        $query = $this->filteredQuery($filters)
            ->where('financial_account_id', $financialAccount->id);

        match ($filters['due_status'] ?? 'outstanding') {
            'overdue' => $query->whereDate('due_date', '<', $today),
            'due_today' => $query->whereDate('due_date', $today),
            'upcoming' => $query->whereDate('due_date', '>', $today),
            default => $query,
        };

        $summaryQuery = clone $query;
        $cheques = $query->with(self::RELATIONS)
            ->orderBy('due_date')
            ->orderBy('id')
            ->paginate($filters['per_page'] ?? 15);

        return [
            'as_of' => $today->toDateString(),
            'bank_account' => $financialAccount->load('institution', 'ownerBranch'),
            'due_status' => $filters['due_status'] ?? 'outstanding',
            'total_due_amount' => number_format((float) $summaryQuery->sum('amount'), 4, '.', ''),
            'cheques' => $cheques,
        ];
    }

    public function store(StoreChequeRequest $request)
    {
        $data = $request->validated();
        $data['created_by'] = $request->user()->id;

        return response()->json(Cheque::create($data)->load(self::RELATIONS), 201);
    }

    public function show(Cheque $cheque)
    {
        return $cheque->load(self::RELATIONS);
    }

    public function update(StoreChequeRequest $request, Cheque $cheque)
    {
        abort_if($cheque->status === 'cancelled', 409, 'A cancelled cheque cannot be edited.');
        $cheque->update($request->validated());

        return $cheque->fresh(self::RELATIONS);
    }

    public function updateDueDate(UpdateChequeDueDateRequest $request, Cheque $cheque)
    {
        abort_unless(in_array($cheque->status, Cheque::OUTSTANDING_STATUSES, true), 409, 'Only an outstanding cheque due date can be edited.');

        $result = DB::transaction(function () use ($request, $cheque) {
            $cheque = Cheque::query()->lockForUpdate()->findOrFail($cheque->id);
            abort_unless(in_array($cheque->status, Cheque::OUTSTANDING_STATUSES, true), 409, 'Only an outstanding cheque due date can be edited.');

            $data = $request->validated();
            $newDueDate = \Carbon\Carbon::parse($data['due_date'])->startOfDay();
            if ($newDueDate->lt($cheque->issue_date)) {
                throw ValidationException::withMessages([
                    'due_date' => 'The cheque due date cannot be before its issue date.',
                ]);
            }
            if ($newDueDate->isSameDay($cheque->due_date)) {
                throw ValidationException::withMessages([
                    'due_date' => 'Choose a different due date.',
                ]);
            }

            $adjustment = $cheque->dueDateAdjustments()->create([
                'old_due_date' => $cheque->due_date,
                'new_due_date' => $newDueDate,
                'reason' => $data['reason'],
                'adjusted_by' => $request->user()?->id,
            ]);
            $cheque->update(['due_date' => $newDueDate]);

            return [
                'message' => 'Cheque due date updated successfully.',
                'adjustment' => $adjustment->load('adjustedByUser:id,name'),
                'cheque' => $cheque->fresh(self::RELATIONS),
            ];
        });

        return response()->json($result);
    }

    public function markPaid(Request $request, Cheque $cheque)
    {
        abort_unless(in_array($cheque->status, Cheque::OUTSTANDING_STATUSES, true), 409, 'Only an outstanding cheque can be marked paid.');
        $data = $request->validate([
            'payment_date' => ['required', 'date', 'after_or_equal:'.$cheque->issue_date->toDateString()],
            'payment_id' => ['nullable', 'exists:payments,id'],
            'notes' => ['nullable', 'string'],
        ]);
        $data['status'] = 'paid';
        $cheque->update($data);

        return $cheque->fresh(self::RELATIONS);
    }

    public function settlementOptions(Cheque $cheque)
    {
        abort_unless(in_array($cheque->status, Cheque::OUTSTANDING_STATUSES, true), 409, 'Only an outstanding cheque can be settled.');

        $methods = PaymentMethod::query()
            ->where('is_active', true)
            ->where('creates_obligation', false)
            ->whereIn('type', PaymentMethod::CHEQUE_SETTLEMENT_TYPES)
            ->orderBy('name')
            ->get();
        $accounts = FinancialAccount::query()
            ->with('institution', 'userAccount')
            ->where('is_active', true)
            ->where('usable_for_payments', true)
            ->where('currency', $cheque->currency)
            ->whereIn('kind', ['cash', 'bank_account', 'checking_account', 'e_wallet'])
            ->when($cheque->branch_id, fn ($query, $branchId) => $query->availableToBranch((int) $branchId))
            ->orderBy('name')
            ->get();

        $expenseItems = ExpenseItem::query()
            ->with('category', 'chartAccount')
            ->whereHas('category', fn ($category) => $category->where('code', 'CHEQUE')->where('is_active', true))
            ->where('is_active', true)->where('is_hidden', false)
            ->orderBy('display_order')->orderBy('name')->get();

        return [
            'payment_methods' => $methods,
            'financial_accounts' => $accounts,
            'expense_category' => $expenseItems->first()?->category,
            'expense_items' => $expenseItems,
        ];
    }

    public function deposit(Request $request)
    {
        $data = $request->validate([
            'source_financial_account_id' => ['required', 'integer', 'exists:financial_accounts,id'],
            'destination_financial_account_id' => [
                'required', 'integer', 'different:source_financial_account_id',
                Rule::exists('financial_accounts', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)->where('kind', 'checking_account')),
            ],
            'transfer_method' => ['required', Rule::in(['cash', 'online', 'e_wallet'])],
            'transfer_date' => ['required', 'date'],
            'currency' => ['required', 'string', 'size:3'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'reference' => ['nullable', 'string', 'max:100'],
            'memo' => ['nullable', 'string'],
            'idempotency_key' => ['nullable', 'uuid', 'unique:financial_account_transfers,idempotency_key'],
        ]);
        $data['currency'] = strtoupper($data['currency']);
        $data['idempotency_key'] = $data['idempotency_key'] ?? $request->header('Idempotency-Key');

        return response()->json($this->transfers->createChequeDeposit($data, $request->user()?->id), 201);
    }

    public function depositOptions()
    {
        return [
            'payment_methods' => PaymentMethod::query()
                ->where('is_active', true)
                ->where('creates_obligation', false)
                ->whereIn('type', PaymentMethod::CHEQUE_SETTLEMENT_TYPES)
                ->orderBy('name')->get(),
            'financial_accounts' => FinancialAccount::query()
                ->with('institution', 'userAccount')
                ->where('is_active', true)
                ->whereIn('kind', ['cash', 'bank_account', 'checking_account', 'e_wallet'])
                ->where(fn ($query) => $query
                    ->where('kind', 'checking_account')
                    ->orWhere('usable_for_payments', true))
                ->orderBy('name')->get(),
        ];
    }

    public function settle(Request $request, Cheque $cheque)
    {
        abort_unless(in_array($cheque->status, Cheque::OUTSTANDING_STATUSES, true), 409, 'Only an outstanding cheque can be settled.');
        $data = $request->validate([
            'settlement_date' => ['required', 'date', 'after_or_equal:'.$cheque->issue_date->toDateString()],
            'payment_method_id' => ['nullable', 'integer', 'exists:payment_methods,id'],
            'financial_account_id' => ['nullable', 'integer', 'exists:financial_accounts,id'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string'],
            'additional_expense_amount' => ['nullable', 'numeric', 'min:0'],
            'expense_item_id' => ['nullable', 'integer', 'exists:expense_items,id'],
            'expense_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        return DB::transaction(function () use ($request, $cheque, $data) {
            $cheque = Cheque::query()->lockForUpdate()->findOrFail($cheque->id);
            abort_unless(in_array($cheque->status, Cheque::OUTSTANDING_STATUSES, true), 409, 'This cheque was already settled.');
            $journalEntry = null;
            $ledgerEffect = 'tracking_only';
            $originalAccount = FinancialAccount::query()
                ->with('chartAccount')
                ->lockForUpdate()
                ->find($cheque->financial_account_id);
            abort_unless($originalAccount, 422, 'This cheque is not connected to a checking account.');
            $additionalExpense = bcadd((string) ($data['additional_expense_amount'] ?? 0), '0', 4);
            $expenseItem = null;
            if (bccomp($additionalExpense, '0.0000', 4) === 1) {
                if ($data['settlement_date'] <= $cheque->due_date->toDateString()) {
                    throw ValidationException::withMessages([
                        'additional_expense_amount' => 'An overdue cheque expense can only be recorded after the cheque due date.',
                    ]);
                }
                if (empty($data['expense_item_id'])) {
                    throw ValidationException::withMessages(['expense_item_id' => 'Select the cheque expense.']);
                }
                $expenseItem = ExpenseItem::query()->with('category', 'chartAccount')
                    ->where('is_active', true)->where('is_hidden', false)
                    ->findOrFail($data['expense_item_id']);
                if ($expenseItem->category?->code !== 'CHEQUE'
                    || ! $expenseItem->chartAccount?->is_active
                    || ! $expenseItem->chartAccount?->is_postable
                    || $expenseItem->chartAccount?->type !== 'expense') {
                    throw ValidationException::withMessages([
                        'expense_item_id' => 'Select an active expense from Cheque Fees and Charges.',
                    ]);
                }
            }
            $requiredBalance = bcadd((string) $cheque->amount, $additionalExpense, 4);
            if (bccomp((string) $originalAccount->available_balance, $requiredBalance, 4) < 0) {
                $shortfall = bcsub($requiredBalance, (string) $originalAccount->available_balance, 4);
                throw ValidationException::withMessages([
                    'financial_account_id' => "Deposit {$cheque->currency} {$shortfall} more before settling this cheque.",
                ]);
            }
            $method = PaymentMethod::query()->where('is_active', true)->where('type', 'bank_transfer')->first();
            abort_unless($method, 422, 'Configure an active online-transfer payment method before settling cheques.');
            $account = $originalAccount;
            if ($cheque->payment_id) $ledgerEffect = 'same_account';

            if ($expenseItem) {
                $journalEntry = JournalEntry::create([
                    'kind' => 'payment',
                    'number' => 'JE-CHK-FEE-'.Str::upper((string) Str::ulid()),
                    'entry_date' => $data['settlement_date'],
                    'memo' => $data['expense_reason'] ?? 'Overdue cheque interest or penalty',
                    'created_by' => $request->user()?->id,
                ]);
                $journalEntry->lines()->createMany([
                    [
                        'branch_id' => $cheque->branch_id,
                        'chart_account_id' => $expenseItem->chart_account_id,
                        'debit' => $additionalExpense,
                        'credit' => 0,
                        'description' => $data['expense_reason'] ?? 'Overdue cheque expense',
                    ],
                    [
                        'branch_id' => $cheque->branch_id,
                        'chart_account_id' => $account->chart_account_id,
                        'debit' => 0,
                        'credit' => $additionalExpense,
                        'description' => 'Cheque expense paid from '.$account->name,
                    ],
                ]);
            }

            $settlement = ChequeSettlement::create([
                'cheque_id' => $cheque->id, 'financial_account_id' => $account->id,
                'payment_method_id' => $method->id, 'journal_entry_id' => $journalEntry?->id,
                'settlement_date' => $data['settlement_date'], 'amount' => bcadd((string) $cheque->amount, $additionalExpense, 4),
                'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null,
                'ledger_effect' => $ledgerEffect, 'status' => 'posted',
                'previous_cheque_status' => $cheque->status,
                'created_by' => $request->user()?->id,
            ]);
            if ($expenseItem) {
                Expense::create([
                    'branch_id' => $cheque->branch_id,
                    'number' => 'EXP-CHK-'.Str::upper((string) Str::ulid()),
                    'chart_account_id' => $expenseItem->chart_account_id,
                    'expense_item_id' => $expenseItem->id,
                    'financial_account_id' => $account->id,
                    'cheque_id' => $cheque->id,
                    'cheque_settlement_id' => $settlement->id,
                    'expense_date' => $data['settlement_date'],
                    'currency' => $cheque->currency,
                    'amount' => $additionalExpense,
                    'status' => 'paid',
                    'description' => $data['expense_reason'] ?? 'Overdue cheque interest or penalty',
                    'reference' => $data['reference'] ?? $cheque->cheque_number,
                    'approval_status' => 'approved',
                    'approved_by' => $request->user()?->id,
                    'approved_at' => now(),
                    'is_received' => true,
                    'received_date' => $data['settlement_date'],
                    'source_type' => 'cheque_settlement',
                    'source_id' => $settlement->id,
                    'system_generated' => true,
                    'created_by' => $request->user()?->id,
                ]);
            }
            $cheque->update(['status' => 'paid', 'payment_date' => $data['settlement_date']]);

            return $cheque->fresh(self::RELATIONS);
        });
    }

    public function voidSettlement(Request $request, Cheque $cheque)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        return DB::transaction(function () use ($request, $cheque, $data) {
            $cheque = Cheque::query()->lockForUpdate()->findOrFail($cheque->id);
            $settlement = ChequeSettlement::query()
                ->where('cheque_id', $cheque->id)
                ->latest('id')->lockForUpdate()->first();

            if (! $settlement || $settlement->status !== 'posted' || $cheque->status !== 'paid') {
                throw ValidationException::withMessages([
                    'status' => 'Only the current posted cheque settlement can be voided.',
                ]);
            }

            $original = $settlement->journalEntry()->with('lines')->first();
            $reversal = null;
            if ($original) {
                $reversal = JournalEntry::create([
                    'kind' => 'reversal',
                    'number' => 'VOID-CHK-'.$settlement->id.'-'.Str::upper((string) Str::ulid()),
                    'entry_date' => today()->toDateString(),
                    'memo' => $data['reason'],
                    'created_by' => $request->user()?->id,
                ]);
                $reversal->lines()->createMany($original->lines->map(fn ($line) => [
                    'branch_id' => $line->branch_id,
                    'chart_account_id' => $line->chart_account_id,
                    'counterparty_id' => $line->counterparty_id,
                    'debit' => $line->credit,
                    'credit' => $line->debit,
                    'description' => 'Reversal: '.$line->description,
                ])->all());
            }

            $settlement->update([
                'status' => 'voided',
                'reversal_journal_entry_id' => $reversal?->id,
                'voided_by' => $request->user()?->id,
                'voided_at' => now(),
                'void_reason' => $data['reason'],
            ]);
            $settlement->linkedExpense()->update(['status' => 'cancelled']);
            $cheque->update([
                'status' => in_array($settlement->previous_cheque_status, Cheque::OUTSTANDING_STATUSES, true)
                    ? $settlement->previous_cheque_status
                    : 'pending',
                'payment_date' => null,
            ]);

            return $cheque->fresh(self::RELATIONS);
        });
    }

    public function destroy(Cheque $cheque)
    {
        abort_if($cheque->status === 'paid', 409, 'A paid cheque cannot be deleted.');
        $cheque->delete();

        return response()->noContent();
    }

    private function filteredQuery(array $filters)
    {
        return Cheque::query()
            ->when($filters['branch_id'] ?? null, fn ($query, $value) => $query->where('branch_id', $value))
            ->when(($filters['status'] ?? null) === 'outstanding', fn ($query) => $query->outstanding())
            ->when(($filters['status'] ?? null) === 'overdue', fn ($query) => $query->outstanding()->whereDate('due_date', '<', today()))
            ->when(($filters['status'] ?? null) === 'settled_history', fn ($query) => $query->where(fn ($history) => $history
                ->where('status', 'paid')
                ->orWhereHas('settlement', fn ($settlement) => $settlement->where('status', 'voided'))))
            ->when(($filters['status'] ?? null) === 'voided', fn ($query) => $query
                ->whereHas('settlement', fn ($settlement) => $settlement->where('status', 'voided')))
            ->when(isset($filters['status']) && ! in_array($filters['status'], ['outstanding', 'overdue', 'settled_history', 'voided'], true), fn ($query) => $query->where('status', $filters['status']))
            ->when($filters['due_from'] ?? null, fn ($query, $value) => $query->whereDate('due_date', '>=', $value))
            ->when($filters['due_to'] ?? null, fn ($query, $value) => $query->whereDate('due_date', '<=', $value))
            ->when($filters['payment_from'] ?? null, fn ($query, $value) => $query->where(fn ($date) => $date
                ->whereDate('payment_date', '>=', $value)
                ->orWhereHas('settlement', fn ($settlement) => $settlement->whereDate('settlement_date', '>=', $value))))
            ->when($filters['payment_to'] ?? null, fn ($query, $value) => $query->where(fn ($date) => $date
                ->whereDate('payment_date', '<=', $value)
                ->orWhereHas('settlement', fn ($settlement) => $settlement->whereDate('settlement_date', '<=', $value))))
            ->when($filters['search'] ?? null, fn ($query, $value) => $query->where(function ($search) use ($value) {
                $search->where('cheque_number', 'like', "%{$value}%")
                    ->orWhereHas('counterparty', fn ($counterparty) => $counterparty->where('name', 'like', "%{$value}%"));
            }));
    }
}
