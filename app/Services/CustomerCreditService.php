<?php

namespace App\Services;

use App\Models\ChartAccount;
use App\Models\Counterparty;
use App\Models\CustomerCreditApplication;
use App\Models\CustomerPaymentExcessAllocation;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\SalesInvoice;
use Illuminate\Validation\ValidationException;

class CustomerCreditService
{
    public const LIABILITY_CODE = 'CUSTOMER-CREDIT-PAYABLE';

    public function available(int $customerId, int $branchId, string $currency): string
    {
        $funded = CustomerPaymentExcessAllocation::query()
            ->where('purpose', CustomerPaymentExcessAllocation::PURPOSE_CUSTOMER_CREDIT)
            ->where('currency', $currency)
            ->whereHas('payment', fn ($query) => $query->where('status', 'posted')
                ->where('branch_id', $branchId)->where('counterparty_id', $customerId))
            ->sum('amount');
        $applied = CustomerCreditApplication::query()
            ->whereIn('sales_invoice_id', SalesInvoice::query()->select('id')->where('customer_id', $customerId)
                ->where('branch_id', $branchId)->where('currency', $currency))
            ->sum('amount');

        return bcsub((string) $funded, (string) $applied, 4);
    }

    // The caller locks the customer and target invoice for the entire posting transaction.
    public function apply(SalesInvoice $invoice, array $data, ?int $userId): void
    {
        $amount = (string) $data['amount'];
        if (bccomp($amount, $this->available($invoice->customer_id, $invoice->branch_id, $invoice->currency), 4) > 0) {
            throw ValidationException::withMessages(['amount' => 'The customer does not have enough credit at this branch.']);
        }

        $liability = ChartAccount::where('code', self::LIABILITY_CODE)->firstOrFail();
        $receivable = ChartAccount::firstOrCreate(['code' => 'AR-TRADE'], [
            'name' => 'Trade Accounts Receivable', 'type' => 'asset', 'is_active' => true,
        ]);
        $entry = JournalEntry::create([
            'kind' => 'payment', 'number' => 'CREDIT-'.$data['idempotency_key'],
            'entry_date' => $data['payment_date'], 'memo' => 'Customer credit applied to '.$invoice->number,
            'created_by' => $userId,
        ]);
        $line = [
            'branch_id' => $invoice->branch_id, 'counterparty_id' => $invoice->customer_id,
            'description' => 'Customer credit applied to '.$invoice->number,
        ];
        $entry->lines()->createMany([
            $line + ['chart_account_id' => $liability->id, 'debit' => $amount, 'credit' => 0],
            $line + ['chart_account_id' => $receivable->id, 'debit' => 0, 'credit' => $amount],
        ]);
        $invoice->creditApplications()->create([
            'journal_entry_id' => $entry->id, 'idempotency_key' => $data['idempotency_key'], 'amount' => $amount,
        ]);
    }

    public function assertFundingCanBeVoided(Payment $payment): void
    {
        $funded = (string) $payment->excessAllocations()
            ->where('purpose', CustomerPaymentExcessAllocation::PURPOSE_CUSTOMER_CREDIT)->lockForUpdate()->get()->sum('amount');
        if (bccomp($funded, '0', 4) <= 0) return;

        Counterparty::query()->whereKey($payment->counterparty_id)->lockForUpdate()->firstOrFail();
        if (bccomp($funded, $this->available($payment->counterparty_id, $payment->branch_id, $payment->currency), 4) > 0) {
            throw ValidationException::withMessages([
                'status' => 'This payment funded customer credit that has already been used on another order.',
            ]);
        }
    }
}
