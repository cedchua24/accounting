<?php

namespace App\Services;

use App\Models\ChartAccount;
use App\Models\CustomerRefund;
use App\Models\CustomerPaymentExcessAllocation;
use App\Models\Expense;
use App\Models\ExpenseItem;
use App\Models\FinancialAccount;
use App\Models\FinancialAccountApplication;
use App\Models\JournalLine;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\SalesInvoice;
use App\Models\ShopBranchIntegration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerRefundService
{
    public function __construct(private BranchCustomerOrderGateway $branchOrders) {}

    public function create(array $data, ?int $userId): CustomerRefund
    {
        return DB::transaction(function () use ($data, $userId) {
            $fromCustomerOrder = isset($data['transaction_id']);
            if (isset($data['transaction_id'])) {
                $selection = collect($data)->only([
                    'financial_account_id', 'payment_method_id', 'recipient_name', 'payout_method',
                    'destination_institution', 'destination_account_name',
                    'destination_account_identifier', 'transaction_fee', 'payout_reference', 'reference',
                ])->all();
                $data = [...$this->customerOrderRefundData(
                    (int) $data['branch_id'],
                    (int) $data['transaction_id'],
                ), ...array_filter($selection, fn ($value) => $value !== null && $value !== '')];
            }

            if (! empty($data['idempotency_key'])) {
                $existing = CustomerRefund::where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) {
                    return $existing->load($this->relations());
                }
            }

            $payment = Payment::query()->lockForUpdate()->findOrFail($data['original_payment_id']);
            $this->assertOriginalPayment($payment);
            $method = PaymentMethod::findOrFail($data['payment_method_id']);
            $data['recipient_name'] = trim((string) ($data['recipient_name'] ?? $payment->counterparty?->name ?? '')) ?: null;
            $data['payout_method'] = $data['payout_method'] ?? $method->type;
            $data['transaction_fee'] = $data['transaction_fee'] ?? 0;
            if ($fromCustomerOrder && $data['recipient_name'] === null) {
                throw ValidationException::withMessages(['recipient_name' => 'Enter the customer who will receive the refund.']);
            }
            if ($fromCustomerOrder && $data['payout_method'] !== 'cash'
                && (trim((string) ($data['destination_institution'] ?? '')) === ''
                    || trim((string) ($data['destination_account_name'] ?? '')) === ''
                    || trim((string) ($data['destination_account_identifier'] ?? '')) === '')) {
                throw ValidationException::withMessages([
                    'destination_account_identifier' => 'Enter the external bank or wallet, account name, and account or mobile number.',
                ]);
            }
            if ($fromCustomerOrder && $data['payout_method'] !== 'cash'
                && trim((string) ($data['payout_reference'] ?? '')) === '') {
                throw ValidationException::withMessages([
                    'payout_reference' => 'Enter the bank or e-wallet transaction reference number.',
                ]);
            }
            $refundAccount = ChartAccount::firstOrCreate(
                ['code' => 'SALES-RETURNS'],
                ['name' => 'Sales Returns and Allowances', 'type' => 'revenue', 'is_active' => true]
            );
            $post = ! empty($data['post']);
            unset($data['post']);
            $refund = CustomerRefund::create([
                ...$data,
                'number' => 'REF-'.Str::upper((string) Str::ulid()),
                'sales_invoice_id' => $payment->sales_invoice_id,
                'branch_id' => $payment->branch_id,
                'customer_id' => $payment->counterparty_id,
                'refund_account_id' => $refundAccount->id,
                'created_by' => $userId,
            ]);

            return $post
                ? $this->post($refund, $userId)
                : $refund->load($this->relations());
        });
    }

    public function post(CustomerRefund $refund, ?int $userId): CustomerRefund
    {
        return DB::transaction(function () use ($refund, $userId) {
            $refund = CustomerRefund::query()->lockForUpdate()->findOrFail($refund->id);
            if ($refund->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Only draft refunds can be posted.']);
            }

            $payment = Payment::query()->lockForUpdate()->findOrFail($refund->original_payment_id);
            $this->assertOriginalPayment($payment);
            $alreadyRefunded = CustomerRefund::where('original_payment_id', $payment->id)
                ->where('status', 'posted')->sum('amount');
            $nonRefundableAllocated = $payment->excessAllocations()
                ->where('purpose', '!=', CustomerPaymentExcessAllocation::PURPOSE_REFUNDABLE_OVERPAYMENT)
                ->sum('amount');
            $refundable = bcsub(
                bcsub((string) $payment->amount, (string) $nonRefundableAllocated, 4),
                (string) $alreadyRefunded,
                4,
            );
            if (bccomp((string) $refund->amount, $refundable, 4) === 1) {
                throw ValidationException::withMessages(['amount' => 'The refund exceeds the remaining refundable payment amount.']);
            }

            $account = FinancialAccount::with('chartAccount', 'applications')->lockForUpdate()->findOrFail($refund->financial_account_id);
            $method = PaymentMethod::findOrFail($refund->payment_method_id);
            $this->assertRefundAccount($account, $method, $refund);
            $totalDisbursement = bcadd((string) $refund->amount, (string) $refund->transaction_fee, 4);

            $available = JournalLine::where('chart_account_id', $account->chart_account_id)
                ->selectRaw('COALESCE(SUM(debit - credit), 0) AS balance')->value('balance');
            if (bccomp((string) $available, $totalDisbursement, 4) === -1) {
                throw ValidationException::withMessages(['amount' => 'The refund and transaction fee exceed the selected account balance.']);
            }

            $entry = $refund->journalEntries()->create([
                'kind' => 'customer_refund',
                'number' => 'JE-'.$refund->number,
                'entry_date' => $refund->refund_date,
                'memo' => $refund->reason,
                'created_by' => $userId,
            ]);
            $lines = [
                [
                    'branch_id' => $refund->branch_id,
                    'chart_account_id' => $refund->refund_account_id,
                    'counterparty_id' => $refund->customer_id,
                    'debit' => $refund->amount, 'credit' => 0,
                    'description' => 'Customer return: '.$refund->reason,
                ],
                [
                    'branch_id' => $refund->branch_id,
                    'chart_account_id' => $account->chart_account_id,
                    'counterparty_id' => $refund->customer_id,
                    'debit' => 0, 'credit' => $totalDisbursement,
                    'description' => Str::headline($refund->payout_method ?: $method->type)
                        .($refund->payout_reference ? ': '.$refund->payout_reference : ($refund->reference ? ': '.$refund->reference : '')),
                ],
            ];
            if (bccomp((string) $refund->transaction_fee, '0', 4) === 1) {
                $feeAccount = ChartAccount::firstOrCreate(
                    ['code' => 'PAYMENT-FEES'],
                    ['name' => 'Bank and Payment Processing Fees', 'type' => 'expense', 'is_active' => true]
                );
                array_splice($lines, 1, 0, [[
                    'branch_id' => $refund->branch_id,
                    'chart_account_id' => $feeAccount->id,
                    'counterparty_id' => $refund->customer_id,
                    'debit' => $refund->transaction_fee, 'credit' => 0,
                    'description' => 'Refund transaction fee'.($refund->destination_institution ? ': '.$refund->destination_institution : ''),
                ]]);

                $expenseItem = ExpenseItem::query()
                    ->where('system_key', 'REFUND_TRANSACTION_FEE')
                    ->where('is_active', true)
                    ->firstOrFail();
                Expense::updateOrCreate(
                    ['source_type' => 'customer_refund_fee', 'source_id' => $refund->id],
                    [
                        'branch_id' => $refund->branch_id,
                        'number' => 'EXP-REFUND-FEE-'.$refund->id,
                        'payee_id' => null,
                        'chart_account_id' => $feeAccount->id,
                        'expense_item_id' => $expenseItem->id,
                        'financial_account_id' => $account->id,
                        'expense_date' => $refund->refund_date,
                        'currency' => $refund->currency,
                        'amount' => $refund->transaction_fee,
                        'status' => 'paid',
                        'description' => 'Transaction fee for customer refund '.$refund->number,
                        'reference' => $refund->payout_reference ?: ($refund->reference ?: $refund->number),
                        'approval_status' => 'approved',
                        'approved_by' => $userId,
                        'approved_at' => now(),
                        'is_received' => true,
                        'received_date' => $refund->refund_date,
                        'system_generated' => true,
                        'created_by' => $userId,
                    ]
                );
            }
            $entry->lines()->createMany($lines);
            $refund->update(['status' => 'posted', 'posted_by' => $userId, 'posted_at' => now()]);
            $this->refreshInvoiceStatus($refund->salesInvoice);

            return $refund->fresh($this->relations());
        });
    }

    public function void(CustomerRefund $refund, string $reason, ?int $userId): CustomerRefund
    {
        return DB::transaction(function () use ($refund, $reason, $userId) {
            $refund = CustomerRefund::query()->lockForUpdate()->findOrFail($refund->id);
            if ($refund->status !== 'posted') {
                throw ValidationException::withMessages(['status' => 'Only posted refunds can be voided.']);
            }

            $original = $refund->journalEntries()->where('kind', 'customer_refund')->with('lines')->firstOrFail();
            $reversal = $refund->journalEntries()->create([
                'kind' => 'customer_refund_reversal',
                'number' => 'VOID-'.$refund->number,
                'entry_date' => now()->toDateString(),
                'memo' => $reason,
                'created_by' => $userId,
            ]);
            $reversal->lines()->createMany($original->lines->map(fn ($line) => [
                'branch_id' => $line->branch_id,
                'chart_account_id' => $line->chart_account_id,
                'counterparty_id' => $line->counterparty_id,
                'debit' => $line->credit,
                'credit' => $line->debit,
                'description' => 'Reversal: '.$line->description,
            ])->all());
            $refund->update([
                'status' => 'voided', 'voided_by' => $userId,
                'voided_at' => now(), 'void_reason' => $reason,
            ]);
            Expense::where('source_type', 'customer_refund_fee')
                ->where('source_id', $refund->id)
                ->update(['status' => 'cancelled']);
            $this->refreshInvoiceStatus($refund->salesInvoice);

            return $refund->fresh($this->relations());
        });
    }

    public function refreshInvoiceStatus(SalesInvoice $invoice): void
    {
        $received = (string) $invoice->payments()
            ->where('status', 'posted')
            ->with('excessAllocations')
            ->get()
            ->sum(fn (Payment $payment) => (float) $payment->amount - $payment->excessAllocations->sum(fn ($allocation) => (float) $allocation->amount));
        $received = bcadd($received, (string) $invoice->creditApplications()->sum('amount'), 4);
        $refunded = (string) $invoice->refunds()->where('status', 'posted')->sum('amount');
        $netSale = max(0, (float) $invoice->total_amount - (float) $refunded);
        $netReceived = max(0, (float) $received - (float) $refunded);

        // A refund changes the sale total as well as the retained payment. When
        // the money kept after a refund fully covers the remaining order, the
        // order is settled and must stay "paid" instead of looking unfinished.
        if ((float) $refunded >= (float) $invoice->total_amount || $netSale <= 0) {
            $status = 'refunded';
        } elseif ($netReceived >= $netSale) {
            $status = 'paid';
        } elseif ((float) $refunded > 0) {
            $status = 'partially_refunded';
        } else {
            $status = $netReceived <= 0 ? 'unpaid' : 'partially_paid';
        }
        $invoice->update(['status' => $status]);
    }

    private function assertOriginalPayment(Payment $payment): void
    {
        if ($payment->type !== 'customer' || $payment->status !== 'posted' || ! $payment->sales_invoice_id) {
            throw ValidationException::withMessages(['original_payment_id' => 'Refunds require a posted customer payment.']);
        }
    }

    private function customerOrderRefundData(int $branchId, int $transactionId): array
    {
        $integration = ShopBranchIntegration::query()
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->whereHas('branch', fn ($branch) => $branch->where('is_active', true))
            ->first();

        if (! $integration) {
            throw ValidationException::withMessages([
                'branch_id' => 'The selected branch is not mapped to an active Baking Store integration.',
            ]);
        }

        $invoice = SalesInvoice::query()
            ->where('legacy_id', $transactionId)
            ->where('legacy_source', $integration->source_key.'.shop_order_transaction')
            ->first();

        if (! $invoice) {
            throw ValidationException::withMessages([
                'transaction_id' => 'The customer order was not found for the selected branch.',
            ]);
        }

        $order = collect($this->branchOrders->refundOrders(
            branchId: $integration->branch_id,
            transactionId: $transactionId,
        ))->first();

        if (! $order) {
            throw ValidationException::withMessages([
                'transaction_id' => 'The online customer order no longer exists in the shop system.',
            ]);
        }

        $payments = $invoice->payments()
            ->where('status', 'posted')
            ->with(['lines.financialAccount.institution', 'lines.paymentMethod', 'refunds', 'excessAllocations'])
            ->latest('payment_date')
            ->latest('id')
            ->get();
        $received = $payments->reduce(function (string $total, Payment $payment) {
            $nonRefundableAllocated = $payment->excessAllocations
                ->where('purpose', '!=', CustomerPaymentExcessAllocation::PURPOSE_REFUNDABLE_OVERPAYMENT)
                ->reduce(
                    fn (string $allocated, CustomerPaymentExcessAllocation $allocation) => bcadd($allocated, (string) $allocation->amount, 4),
                    '0.0000',
                );

            return bcadd($total, bcsub((string) $payment->amount, $nonRefundableAllocated, 4), 4);
        }, '0.0000');
        $refunded = (string) $invoice->refunds()->where('status', 'posted')->sum('amount');
        $netReceived = bcsub($received, $refunded, 4);
        $amount = bcsub($netReceived, (string) $order['order_total'], 4);

        if (bccomp($amount, '0', 4) !== 1) {
            throw ValidationException::withMessages([
                'transaction_id' => 'This customer order has no refundable payment difference.',
            ]);
        }

        $payment = $payments->first(function (Payment $payment) use ($amount) {
            $alreadyRefunded = $payment->refunds
                ->where('status', 'posted')
                ->sum(fn (CustomerRefund $refund) => (float) $refund->amount);
            $nonRefundableAllocated = $payment->excessAllocations
                ->where('purpose', '!=', CustomerPaymentExcessAllocation::PURPOSE_REFUNDABLE_OVERPAYMENT)
                ->sum(fn (CustomerPaymentExcessAllocation $allocation) => (float) $allocation->amount);

            return bccomp(
                bcsub(bcsub((string) $payment->amount, (string) $nonRefundableAllocated, 4), (string) $alreadyRefunded, 4),
                $amount,
                4,
            ) >= 0;
        });
        $line = $payment?->lines->sortByDesc('amount')->first();

        if (! $payment || ! $line) {
            throw ValidationException::withMessages([
                'transaction_id' => 'The refundable difference cannot be linked to one posted customer payment.',
            ]);
        }

        return [
            'original_payment_id' => $payment->id,
            'financial_account_id' => $line->financial_account_id,
            'payment_method_id' => $line->payment_method_id,
            'refund_date' => now()->toDateString(),
            'currency' => $payment->currency,
            'amount' => $amount,
            'recipient_name' => $invoice->customer?->name,
            'destination_institution' => $line->financialAccount->institution?->name
                ?: $line->paymentMethod->name,
            'reference' => 'ORDER-'.$transactionId,
            'reason' => 'Customer order #'.$transactionId.' refund',
            'post' => true,
        ];
    }

    private function assertRefundAccount(FinancialAccount $account, PaymentMethod $method, CustomerRefund $refund): void
    {
        $applications = $account->applications->pluck('application');
        if (! $account->is_active || $account->currency !== $refund->currency
            || $account->kind === 'credit_card' || $account->chartAccount?->type !== 'asset'
            || ! $account->usable_for_payments
            || ! $account->isAvailableToBranch((int) $refund->branch_id)
            || ($applications->isNotEmpty() && ! $applications->contains(FinancialAccountApplication::CUSTOMER_REFUND))) {
            throw ValidationException::withMessages(['financial_account_id' => 'Select an available customer-refund cash, bank, or e-wallet account.']);
        }
        $methodMatchesAccount = in_array($account->kind, $method->compatibleFundingAccountKinds(), true);
        if (! $method->is_active || $method->creates_obligation
            || ! in_array($method->type, ['cash', 'bank_transfer', 'e_wallet'], true)
            || ! $methodMatchesAccount) {
            throw ValidationException::withMessages(['payment_method_id' => 'Select an active refund method compatible with the selected account.']);
        }
    }

    private function relations(): array
    {
        return [
            'originalPayment', 'salesInvoice', 'branch', 'customer',
            'financialAccount.institution', 'financialAccount.chartAccount',
            'paymentMethod', 'refundAccount', 'journalEntries.lines.chartAccount',
        ];
    }
}
