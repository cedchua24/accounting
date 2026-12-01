<?php

namespace App\Services;

use App\Models\CustomerPaymentExcessAllocation;
use App\Models\CustomerPaymentExcessSettlement;
use App\Models\FinancialAccount;
use App\Models\FinancialAccountApplication;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerPaymentExcessSettlementService
{
    public function __construct(private PaymentPostingService $posting) {}

    public function settle(CustomerPaymentExcessAllocation $allocation, array $data, ?int $userId): CustomerPaymentExcessSettlement
    {
        return DB::transaction(function () use ($allocation, $data, $userId) {
            $allocation = CustomerPaymentExcessAllocation::query()
                ->with('payment.branch')
                ->lockForUpdate()
                ->findOrFail($allocation->id);

            if ($allocation->purpose !== CustomerPaymentExcessAllocation::PURPOSE_DELIVERY_FEE) {
                throw ValidationException::withMessages([
                    'allocation' => 'Only delivery-fee allocations can be paid to a delivery provider.',
                ]);
            }

            $remaining = bcsub((string) $allocation->amount, (string) $allocation->settled_amount, 4);
            $amount = bcadd((string) $data['amount'], '0', 4);
            if (bccomp($remaining, '0', 4) !== 1 || bccomp($amount, $remaining, 4) === 1) {
                throw ValidationException::withMessages([
                    'amount' => 'The payout amount exceeds the delivery fee still held.',
                ]);
            }

            $account = FinancialAccount::query()
                ->with('applications', 'chartAccount')
                ->lockForUpdate()
                ->findOrFail($data['financial_account_id']);
            $method = PaymentMethod::query()->findOrFail($data['payment_method_id']);
            $branchId = $allocation->payment->branch_id;

            if (! $account->is_active
                || ! $account->usable_for_payments
                || $account->currency !== $allocation->currency
                || ($branchId && ! $account->isAvailableToBranch((int) $branchId))
                || ! $account->canPayForApplication(FinancialAccountApplication::DELIVERY_PROVIDER_PAYMENT)) {
                throw ValidationException::withMessages([
                    'financial_account_id' => 'Select an active payment account available to this branch and workflow.',
                ]);
            }
            if (! $method->is_active
                || $method->creates_obligation
                || ! in_array($method->type, PaymentMethod::DELIVERY_PROVIDER_PAYOUT_TYPES, true)
                || ! in_array($account->kind, $method->compatibleFundingAccountKinds(), true)) {
                throw ValidationException::withMessages([
                    'payment_method_id' => 'Select Cash, E-wallet, or Bank transfer using a compatible payment account.',
                ]);
            }

            $payment = Payment::create([
                'number' => 'PAY-'.Str::upper((string) Str::ulid()),
                'branch_id' => $branchId,
                'type' => 'chart_account',
                'direction' => 'outflow',
                'counterparty_id' => null,
                'offset_account_id' => $allocation->liability_account_id,
                'payment_date' => $data['payment_date'],
                'currency' => $allocation->currency,
                'amount' => $amount,
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'memo' => trim('Delivery fee paid to '.($allocation->provider_name ?: 'delivery provider').'. '.($data['notes'] ?? '')),
                'created_by' => $userId,
            ]);
            $payment->lines()->create([
                'financial_account_id' => $account->id,
                'payment_method_id' => $method->id,
                'amount' => $amount,
                'reference' => $data['reference'] ?? null,
            ]);
            $payment = $this->posting->post($payment, $userId);

            $settlement = $allocation->settlements()->create([
                'payment_id' => $payment->id,
                'amount' => $amount,
            ]);
            $settledAmount = bcadd((string) $allocation->settled_amount, $amount, 4);
            $allocation->update([
                'settled_amount' => $settledAmount,
                'status' => bccomp($settledAmount, (string) $allocation->amount, 4) >= 0
                    ? 'settled'
                    : 'partially_settled',
            ]);

            return $settlement->fresh($this->relations());
        });
    }

    public function refreshAllocation(CustomerPaymentExcessAllocation $allocation): void
    {
        $settledAmount = $allocation->settlements()
            ->whereHas('payment', fn ($query) => $query->where('status', 'posted'))
            ->sum('amount');
        $status = bccomp((string) $settledAmount, '0', 4) === 0
            ? 'held'
            : (bccomp((string) $settledAmount, (string) $allocation->amount, 4) >= 0 ? 'settled' : 'partially_settled');

        $allocation->update([
            'settled_amount' => $settledAmount,
            'status' => $status,
        ]);
    }

    private function relations(): array
    {
        return [
            'allocation.payment.lines.financialAccount.institution',
            'allocation.payment.lines.paymentMethod',
            'payment.lines.financialAccount.institution',
            'payment.lines.paymentMethod',
            'payment.journalEntries.lines.chartAccount',
        ];
    }
}
