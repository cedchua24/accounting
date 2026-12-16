<?php

namespace App\Services;

use App\Models\CustomerPaymentExcessAllocation;
use App\Models\CustomerPaymentExcessSettlement;
use App\Models\Expense;
use App\Models\ExpenseItem;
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
            $transactionFee = bcadd((string) ($data['transaction_fee'] ?? 0), '0', 4);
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

            $recipientName = trim((string) ($data['recipient_name'] ?? $allocation->provider_name ?? ''));
            if ($recipientName === '') {
                throw ValidationException::withMessages([
                    'recipient_name' => 'Enter the external delivery provider or recipient.',
                ]);
            }

            $destinationInstitution = trim((string) ($data['destination_institution'] ?? ''));
            $destinationAccountName = trim((string) ($data['destination_account_name'] ?? ''));
            $destinationAccountIdentifier = trim((string) ($data['destination_account_identifier'] ?? ''));
            if ($method->type !== 'cash'
                && ($destinationInstitution === '' || $destinationAccountName === '' || $destinationAccountIdentifier === '')) {
                throw ValidationException::withMessages([
                    'destination_account_identifier' => 'Enter the external bank or wallet, account name, and account or mobile number.',
                ]);
            }
            if ($method->type !== 'cash' && trim((string) ($data['reference'] ?? '')) === '') {
                throw ValidationException::withMessages([
                    'reference' => 'Enter the external bank or e-wallet transaction reference.',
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
                'transaction_fee' => $transactionFee,
                'payout_method' => $method->type,
                'recipient_name' => $recipientName,
                'destination_institution' => $method->type === 'cash' ? null : $destinationInstitution,
                'destination_account_name' => $method->type === 'cash' ? null : $destinationAccountName,
                'destination_account_identifier' => $method->type === 'cash' ? null : $destinationAccountIdentifier,
            ]);

            if (bccomp($transactionFee, '0', 4) === 1) {
                $feeItemKey = $method->type === 'e_wallet' ? 'E_WALLET_FEE' : 'BANK_TRANSFER_FEE';
                $expenseItem = ExpenseItem::query()
                    ->where('system_key', $feeItemKey)
                    ->where('is_active', true)
                    ->first();
                if (! $expenseItem) {
                    throw ValidationException::withMessages([
                        'transaction_fee' => 'The transaction-fee expense category is not configured.',
                    ]);
                }

                $feeExpense = Expense::create([
                    'branch_id' => $branchId,
                    'number' => 'EXP-DELIVERY-FEE-'.$settlement->id,
                    'payee_id' => null,
                    'chart_account_id' => $expenseItem->chart_account_id,
                    'expense_item_id' => $expenseItem->id,
                    'financial_account_id' => $account->id,
                    'expense_date' => $data['payment_date'],
                    'currency' => $allocation->currency,
                    'amount' => $transactionFee,
                    'status' => 'unpaid',
                    'description' => 'Transaction fee for delivery-provider payment to '.$recipientName,
                    'reference' => $data['reference'] ?? $payment->number,
                    'approval_status' => 'approved',
                    'approved_by' => $userId,
                    'approved_at' => now(),
                    'is_received' => true,
                    'received_date' => $data['payment_date'],
                    'source_type' => 'delivery_provider_payment_fee',
                    'source_id' => $settlement->id,
                    'system_generated' => true,
                    'created_by' => $userId,
                ]);
                $feePayment = Payment::create([
                    'number' => 'PAY-'.Str::upper((string) Str::ulid()),
                    'branch_id' => $branchId,
                    'type' => 'expense',
                    'direction' => 'outflow',
                    'counterparty_id' => null,
                    'expense_id' => $feeExpense->id,
                    'offset_account_id' => $expenseItem->chart_account_id,
                    'payment_date' => $data['payment_date'],
                    'currency' => $allocation->currency,
                    'amount' => $transactionFee,
                    'memo' => 'Delivery-provider transaction fee for '.$recipientName,
                    'created_by' => $userId,
                ]);
                $feePayment->lines()->create([
                    'financial_account_id' => $account->id,
                    'payment_method_id' => $method->id,
                    'amount' => $transactionFee,
                    'reference' => $data['reference'] ?? null,
                ]);
                $feePayment = $this->posting->post($feePayment, $userId);
                $settlement->update([
                    'fee_expense_id' => $feeExpense->id,
                    'fee_payment_id' => $feePayment->id,
                ]);
            }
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
            'feeExpense.expenseItem.category.expenseType',
            'feePayment.lines.financialAccount.institution',
            'feePayment.journalEntries.lines.chartAccount',
        ];
    }
}
