<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePaymentRequest;
use App\Models\Payment;
use App\Services\PaymentPostingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
{
    public function __construct(private PaymentPostingService $postingService) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'type' => ['nullable', 'string'],
            'direction' => ['nullable', Rule::in(['inflow', 'outflow'])],
            'status' => ['nullable', Rule::in(['draft', 'review', 'posted', 'voided'])],
            'active' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
            'day_from' => ['nullable', 'date_format:Y-m-d'],
            'day_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:day_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $dayFrom = $filters['day_from'] ?? $filters['day_to'] ?? now()->toDateString();
        $dayTo = $filters['day_to'] ?? $dayFrom;

        $query = Payment::query()
            ->whereHas('lines')
            ->whereDate('payment_date', '>=', $dayFrom)
            ->whereDate('payment_date', '<=', $dayTo)
            ->when($filters['branch_id'] ?? null, fn (Builder $builder, int $branchId) => $builder->where('branch_id', $branchId))
            ->when($filters['type'] ?? null, fn (Builder $builder, string $type) => $builder->where('type', $type))
            ->when($filters['direction'] ?? null, fn (Builder $builder, string $direction) => $builder->where('direction', $direction))
            ->when($request->boolean('active'), fn (Builder $builder) => $builder->whereIn('status', ['draft', 'posted']))
            ->when(trim((string) ($filters['search'] ?? '')), function (Builder $builder, string $search) {
                $term = '%'.$search.'%';
                $builder->where(function (Builder $matches) use ($term) {
                    $matches->where('number', 'like', $term)
                        ->orWhere('memo', 'like', $term)
                        ->orWhereHas('branch', fn (Builder $branch) => $branch->where('name', 'like', $term)->orWhere('code', 'like', $term))
                        ->orWhereHas('counterparty', fn (Builder $counterparty) => $counterparty->where('name', 'like', $term)->orWhere('code', 'like', $term))
                        ->orWhereHas('purchaseOrder', fn (Builder $order) => $order->where('number', 'like', $term))
                        ->orWhereHas('expense', fn (Builder $expense) => $expense->where('number', 'like', $term))
                        ->orWhereHas('lines', fn (Builder $lines) => $lines
                            ->where('reference', 'like', $term)
                            ->orWhereHas('financialAccount', fn (Builder $account) => $account->where('name', 'like', $term))
                            ->orWhereHas('paymentMethod', fn (Builder $method) => $method->where('name', 'like', $term)));
                });
            });

        $summaryQuery = clone $query;
        $totalVolume = (float) (clone $summaryQuery)->sum('amount');
        $cardChargeVolume = (float) (clone $summaryQuery)
            ->whereHas('lines.paymentMethod', fn (Builder $method) => $method->where('type', 'credit_card'))
            ->sum('amount');
        $chequeVolume = (float) (clone $summaryQuery)
            ->whereHas('lines.paymentMethod', fn (Builder $method) => $method->where('type', 'cheque'))
            ->sum('amount');
        $cardSettlementVolume = (float) (clone $summaryQuery)
            ->where(function (Builder $settlements) {
                $settlements->whereHas('allocations.obligation', fn (Builder $obligation) => $obligation->where('type', 'credit_card_statement'))
                    ->orWhere('memo', 'like', 'Credit card payment for %');
            })
            ->sum('amount');
        $summary = [
            'total_volume' => number_format($totalVolume, 4, '.', ''),
            'transaction_count' => (clone $summaryQuery)->count(),
            'needs_review_count' => (clone $summaryQuery)->where('status', 'draft')->count(),
            'posted_count' => (clone $summaryQuery)->where('status', 'posted')->count(),
            'card_charge_volume' => number_format($cardChargeVolume, 4, '.', ''),
            'card_settlement_volume' => number_format($cardSettlementVolume, 4, '.', ''),
            'cheque_volume' => number_format($chequeVolume, 4, '.', ''),
            'cash_payment_volume' => number_format(max(0, $totalVolume - $cardChargeVolume - $cardSettlementVolume - $chequeVolume), 4, '.', ''),
        ];

        $status = ($filters['status'] ?? null) === 'review' ? 'draft' : ($filters['status'] ?? null);
        $payments = $query
            ->when($status, fn (Builder $builder, string $value) => $builder->where('status', $value))
            ->with('branch', 'lines.financialAccount.institution', 'lines.financialAccount.ownerBranch', 'lines.paymentMethod', 'allocations.obligation', 'refunds', 'counterparty', 'salesInvoice', 'purchaseOrder', 'expense', 'offsetAccount')
            ->latest('payment_date')
            ->latest('id')
            ->paginate($filters['per_page'] ?? 15);

        return response()->json([
            ...$payments->toArray(),
            'summary' => $summary,
            'period' => ['day_from' => $dayFrom, 'day_to' => $dayTo],
        ]);
    }

    public function voided(Request $request)
    {
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'direction' => ['nullable', Rule::in(['inflow', 'outflow'])],
            'search' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $dateFrom = $filters['date_from'] ?? now()->startOfMonth()->toDateString();
        $dateTo = $filters['date_to'] ?? now()->toDateString();

        $query = Payment::query()
            ->where('status', 'voided')
            ->whereNotNull('voided_at')
            ->whereDate('voided_at', '>=', $dateFrom)
            ->whereDate('voided_at', '<=', $dateTo)
            ->when($filters['branch_id'] ?? null, fn (Builder $builder, int $branchId) => $builder->where('branch_id', $branchId))
            ->when($filters['direction'] ?? null, fn (Builder $builder, string $direction) => $builder->where('direction', $direction))
            ->when(trim((string) ($filters['search'] ?? '')), function (Builder $builder, string $search) {
                $term = '%'.$search.'%';
                $builder->where(function (Builder $matches) use ($term) {
                    $matches->where('number', 'like', $term)
                        ->orWhere('record_code', 'like', $term)
                        ->orWhere('memo', 'like', $term)
                        ->orWhere('void_reason', 'like', $term)
                        ->orWhereHas('branch', fn (Builder $branch) => $branch->where('name', 'like', $term)->orWhere('code', 'like', $term))
                        ->orWhereHas('counterparty', fn (Builder $party) => $party->where('name', 'like', $term)->orWhere('code', 'like', $term))
                        ->orWhereHas('purchaseOrder', fn (Builder $order) => $order->where('number', 'like', $term))
                        ->orWhereHas('expense', fn (Builder $expense) => $expense->where('number', 'like', $term))
                        ->orWhereHas('lines', fn (Builder $lines) => $lines
                            ->where('reference', 'like', $term)
                            ->orWhereHas('financialAccount', fn (Builder $account) => $account->where('name', 'like', $term))
                            ->orWhereHas('paymentMethod', fn (Builder $method) => $method->where('name', 'like', $term)));
                });
            });

        $summaryQuery = clone $query;
        $summary = [
            'transaction_count' => (clone $summaryQuery)->count(),
            'total_reversed' => number_format((float) (clone $summaryQuery)->sum('amount'), 4, '.', ''),
            'money_removed' => number_format((float) (clone $summaryQuery)->where('direction', 'inflow')->sum('amount'), 4, '.', ''),
            'money_restored' => number_format((float) (clone $summaryQuery)->where('direction', 'outflow')->sum('amount'), 4, '.', ''),
        ];

        $payments = $query
            ->with([
                'branch', 'voidedBy', 'counterparty', 'salesInvoice', 'purchaseOrder', 'expense',
                'lines.financialAccount.institution', 'lines.financialAccount.ownerBranch', 'lines.paymentMethod',
                'journalEntries' => fn ($entries) => $entries->where('kind', 'reversal')->with('lines.chartAccount'),
            ])
            ->latest('voided_at')
            ->latest('id')
            ->paginate($filters['per_page'] ?? 20);

        return response()->json([
            ...$payments->toArray(),
            'summary' => $summary,
            'period' => ['date_from' => $dateFrom, 'date_to' => $dateTo],
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StorePaymentRequest $request)
    {
        $payment = DB::transaction(function () use ($request) {
            $data = $request->safe()->except(['post', 'allocations', 'lines']);
            $data['number'] = 'PAY-'.Str::upper((string) Str::ulid());
            $data['direction'] = $data['type'] === 'customer' ? 'inflow' : 'outflow';
            $data['currency'] = strtoupper($data['currency']);
            $data['amount'] = collect($request->input('lines'))->sum('amount');
            $data['created_by'] = $request->user()->id;
            if ($data['type'] === 'customer') {
                $data['counterparty_id'] = \App\Models\SalesInvoice::findOrFail($data['sales_invoice_id'])->customer_id;
            } elseif ($data['type'] === 'purchase_order') {
                $data['counterparty_id'] = \App\Models\PurchaseOrder::findOrFail($data['purchase_order_id'])->supplier_id;
            } elseif ($data['type'] === 'expense') {
                $data['counterparty_id'] = \App\Models\Expense::findOrFail($data['expense_id'])->payee_id;
            }
            $payment = Payment::create($data);
            $payment->lines()->createMany($request->input('lines'));
            $payment->allocations()->createMany($request->input('allocations', []));

            return $request->boolean('post')
                ? $this->postingService->post($payment, $request->user()->id)
                : $payment;
        });

        return response()->json($payment->loadMissing($this->relations()), 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Payment $payment)
    {
        return $payment->load($this->relations());
    }

    /**
     * Update the specified resource in storage.
     */
    public function post(Request $request, Payment $payment)
    {
        return $this->postingService->post($payment, $request->user()->id);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function void(Request $request, Payment $payment)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->postingService->void($payment, $data['reason'], $request->user()->id);
    }

    public function destroy(Payment $payment)
    {
        abort_unless($payment->status === 'draft', 409, 'Only draft payments can be deleted.');
        $payment->delete();

        return response()->noContent();
    }

    private function relations(): array
    {
        return ['branch', 'lines.financialAccount.institution', 'lines.financialAccount.ownerBranch', 'lines.financialAccount.chartAccount', 'lines.paymentMethod', 'lines.obligationCharges.obligation', 'refunds', 'counterparty', 'salesInvoice', 'purchaseOrder', 'expense', 'offsetAccount', 'allocations.obligation', 'journalEntries.lines.chartAccount'];
    }
}
