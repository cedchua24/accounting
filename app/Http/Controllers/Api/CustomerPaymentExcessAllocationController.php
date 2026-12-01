<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCustomerPaymentExcessSettlementRequest;
use App\Models\CustomerPaymentExcessAllocation;
use App\Models\FinancialAccount;
use App\Models\FinancialAccountApplication;
use App\Models\PaymentMethod;
use App\Services\CustomerPaymentExcessSettlementService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustomerPaymentExcessAllocationController extends Controller
{
    public function __construct(private CustomerPaymentExcessSettlementService $settlements) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'purpose' => ['nullable', Rule::in(['delivery_fee', 'refundable_overpayment', 'other'])],
            'status' => ['nullable', Rule::in(['held', 'partially_settled', 'settled'])],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);

        return CustomerPaymentExcessAllocation::query()
            ->when($filters['purpose'] ?? null, fn ($query, $purpose) => $query->where('purpose', $purpose))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['branch_id'] ?? null, fn ($query, $branchId) => $query
                ->whereHas('payment', fn ($payments) => $payments->where('branch_id', $branchId)))
            ->with([
                'liabilityAccount',
                'salesInvoice',
                'payment.branch',
                'payment.lines.financialAccount.institution',
                'payment.lines.paymentMethod',
                'settlements.payment.lines.financialAccount.institution',
                'settlements.payment.lines.paymentMethod',
            ])
            ->latest('id')
            ->paginate(25);
    }

    public function settle(
        StoreCustomerPaymentExcessSettlementRequest $request,
        CustomerPaymentExcessAllocation $customerPaymentExcessAllocation,
    ) {
        $settlement = $this->settlements->settle(
            $customerPaymentExcessAllocation,
            $request->validated(),
            $request->user()?->id,
        );

        return response()->json($settlement, 201);
    }

    public function settlementOptions(CustomerPaymentExcessAllocation $customerPaymentExcessAllocation)
    {
        $allocation = $customerPaymentExcessAllocation->loadMissing('payment.branch');
        abort_unless(
            $allocation->purpose === CustomerPaymentExcessAllocation::PURPOSE_DELIVERY_FEE,
            404,
        );

        $branchId = $allocation->payment?->branch_id;
        $accounts = FinancialAccount::query()
            ->with(['institution', 'accessibleBranches', 'applications'])
            ->where('is_active', true)
            ->where('usable_for_payments', true)
            ->where('currency', $allocation->currency)
            ->where('kind', '!=', 'credit_card')
            ->when($branchId, fn ($query) => $query->availableToBranch((int) $branchId))
            ->where(fn ($query) => $query
                ->whereDoesntHave('applications')
                ->orWhereHas('applications.type', fn ($types) => $types
                    ->where('code', FinancialAccountApplication::DELIVERY_PROVIDER_PAYMENT)))
            ->orderBy('name')
            ->get();

        $methods = PaymentMethod::query()
            ->where('is_active', true)
            ->where('creates_obligation', false)
            ->whereIn('type', PaymentMethod::DELIVERY_PROVIDER_PAYOUT_TYPES)
            ->orderBy('name')
            ->get();

        return response()->json([
            'payment_methods' => $methods,
            'financial_accounts' => $accounts,
        ]);
    }
}
