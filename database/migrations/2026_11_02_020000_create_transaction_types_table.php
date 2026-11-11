<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 60)->unique();
            $table->string('name', 100);
            $table->string('description')->nullable();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        $types = [
            ['CUSTOMER_PAYMENT', 'Customer payment', 'Payment received from a customer'],
            ['PURCHASE_ORDER_PAYMENT', 'Purchase order payment', 'Payment made for a purchase order'],
            ['EXPENSE_PAYMENT', 'Expense payment', 'Payment made for an expense'],
            ['DIRECT_PAYMENT', 'Direct payment', 'Payment without a linked operating document'],
            ['CREDIT_CARD_PAYMENT', 'Credit card payment', 'Payment applied to a credit card statement'],
            ['LOAN_PAYMENT', 'Loan payment', 'Payment made against a borrowed loan'],
            ['LOAN_COLLECTION', 'Loan collection', 'Collection received against a lent loan'],
            ['ACCOUNT_TRANSFER_SEND', 'Account transfer sent', 'Transfer leaving this financial account'],
            ['ACCOUNT_TRANSFER_RECEIVE', 'Account transfer received', 'Transfer entering this financial account'],
            ['BALANCE_ADJUSTMENT', 'Balance adjustment', 'Audited financial-account balance adjustment'],
            ['CREDIT_CARD_SOA_ADJUSTMENT', 'Credit card SOA adjustment', 'Adjustment applied to a credit card statement'],
            ['CUSTOMER_REFUND', 'Customer refund', 'Refund issued to a customer'],
            ['COLLECTION_TRANSFER', 'Collection transfer', 'End-of-day collection settlement'],
            ['REVERSAL_CUSTOMER_PAYMENT', 'Customer payment reversal', null],
            ['REVERSAL_PURCHASE_ORDER_PAYMENT', 'Purchase order payment reversal', null],
            ['REVERSAL_EXPENSE_PAYMENT', 'Expense payment reversal', null],
            ['REVERSAL_DIRECT_PAYMENT', 'Direct payment reversal', null],
            ['REVERSAL_CREDIT_CARD_PAYMENT', 'Credit card payment reversal', null],
            ['REVERSAL_ACCOUNT_TRANSFER_SEND', 'Sent transfer reversal', null],
            ['REVERSAL_ACCOUNT_TRANSFER_RECEIVE', 'Received transfer reversal', null],
            ['REVERSAL_BALANCE_ADJUSTMENT', 'Balance adjustment reversal', null],
            ['REVERSAL_CREDIT_CARD_SOA_ADJUSTMENT', 'Credit card SOA adjustment reversal', null],
            ['REVERSAL_CUSTOMER_REFUND', 'Customer refund reversal', null],
            ['REVERSAL_COLLECTION_TRANSFER', 'Collection transfer reversal', null],
            ['OTHER', 'Other', 'Journal activity without a more specific transaction type'],
        ];

        DB::table('transaction_types')->insert(array_map(
            fn (array $type, int $index) => [
                'code' => $type[0],
                'name' => $type[1],
                'description' => $type[2],
                'display_order' => ($index + 1) * 10,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $types,
            array_keys($types),
        ));

        Schema::table('journal_lines', function (Blueprint $table) {
            $table->foreignId('transaction_type_id')->nullable()->after('journal_entry_id')
                ->constrained('transaction_types')->restrictOnDelete();
        });

        $typeIds = DB::table('transaction_types')->pluck('id', 'code');

        DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->select([
                'journal_lines.id', 'journal_lines.chart_account_id', 'journal_entries.kind',
                'journal_entries.payment_id', 'journal_entries.loan_payment_id',
                'journal_entries.financial_account_transfer_id', 'journal_entries.financial_account_adjustment_id',
            ])
            ->orderBy('journal_lines.id')
            ->chunkById(500, function ($lines) use ($typeIds) {
                foreach ($lines as $line) {
                    $code = $this->resolveExistingType($line);
                    DB::table('journal_lines')->where('id', $line->id)->update([
                        'transaction_type_id' => $typeIds[$code] ?? $typeIds['OTHER'],
                    ]);
                }
            }, 'journal_lines.id', 'id');
    }

    private function resolveExistingType(object $line): string
    {
        if (in_array($line->kind, ['account_transfer', 'account_transfer_reversal'], true)) {
            $transfer = DB::table('financial_account_transfers')->where('id', $line->financial_account_transfer_id)->first();
            $sourceChartAccountId = $transfer
                ? DB::table('financial_accounts')->where('id', $transfer->source_financial_account_id)->value('chart_account_id')
                : null;
            $code = (int) $line->chart_account_id === (int) $sourceChartAccountId
                ? 'ACCOUNT_TRANSFER_SEND'
                : 'ACCOUNT_TRANSFER_RECEIVE';

            return $line->kind === 'account_transfer_reversal' ? 'REVERSAL_'.$code : $code;
        }

        if (in_array($line->kind, ['account_balance_adjustment', 'account_balance_adjustment_reversal'], true)) {
            $hasStatement = DB::table('financial_account_adjustments')
                ->where('id', $line->financial_account_adjustment_id)
                ->whereNotNull('payment_obligation_id')
                ->exists();
            $code = $hasStatement ? 'CREDIT_CARD_SOA_ADJUSTMENT' : 'BALANCE_ADJUSTMENT';

            return $line->kind === 'account_balance_adjustment_reversal' ? 'REVERSAL_'.$code : $code;
        }

        if (in_array($line->kind, ['customer_refund', 'customer_refund_reversal'], true)) {
            return $line->kind === 'customer_refund_reversal' ? 'REVERSAL_CUSTOMER_REFUND' : 'CUSTOMER_REFUND';
        }

        if (in_array($line->kind, ['end_of_day_settlement', 'end_of_day_reversal'], true)) {
            return $line->kind === 'end_of_day_reversal' ? 'REVERSAL_COLLECTION_TRANSFER' : 'COLLECTION_TRANSFER';
        }

        if ($line->payment_id) {
            $payment = DB::table('payments')->where('id', $line->payment_id)->first();
            $code = match ($payment?->type) {
                'customer' => 'CUSTOMER_PAYMENT',
                'purchase_order' => 'PURCHASE_ORDER_PAYMENT',
                'expense' => 'EXPENSE_PAYMENT',
                default => $this->isCreditCardPayment((int) $line->payment_id) ? 'CREDIT_CARD_PAYMENT' : 'DIRECT_PAYMENT',
            };

            return $line->kind === 'reversal' ? 'REVERSAL_'.$code : $code;
        }

        if ($line->loan_payment_id) {
            $direction = DB::table('loan_payments')
                ->join('loans', 'loans.id', '=', 'loan_payments.loan_id')
                ->where('loan_payments.id', $line->loan_payment_id)
                ->value('loans.direction');

            return $direction === 'lent' ? 'LOAN_COLLECTION' : 'LOAN_PAYMENT';
        }

        return 'OTHER';
    }

    private function isCreditCardPayment(int $paymentId): bool
    {
        return DB::table('payment_allocations')
            ->join('payment_obligations', 'payment_obligations.id', '=', 'payment_allocations.payment_obligation_id')
            ->where('payment_allocations.payment_id', $paymentId)
            ->where('payment_obligations.type', 'credit_card_statement')
            ->exists();
    }

    public function down(): void
    {
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('transaction_type_id');
        });
        Schema::dropIfExists('transaction_types');
    }
};
