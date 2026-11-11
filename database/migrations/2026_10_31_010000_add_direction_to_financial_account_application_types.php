<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_account_application_types', function (Blueprint $table) {
            $table->string('direction', 20)->default('both')->after('description');
            $table->index(['direction', 'is_active'], 'financial_account_application_direction');
        });

        $now = now();
        $types = [
            ['customer_receipt', 'Customer receipts', 'Receive customer and order payments', 'incoming', 10, true],
            ['loan_collection', 'Loan collections', 'Receive repayments for money lent', 'incoming', 20, true],
            ['direct_receipt', 'Direct receipts', 'Receive money directly against a ledger account', 'incoming', 30, true],
            ['end_of_day_settlement', 'End-of-day settlements', 'Send or receive daily branch remittances', 'both', 40, true],
            ['purchase_order_payment', 'Purchase order payments', 'Pay suppliers and purchase orders', 'outgoing', 50, true],
            ['expense_payment', 'Expense payments', 'Pay employee and operating expenses', 'outgoing', 60, true],
            ['loan_payment', 'Loan repayments', 'Pay principal, scheduled interest, and overdue interest', 'outgoing', 70, true],
            ['customer_refund', 'Customer refunds', 'Return money to customers for approved refunds', 'outgoing', 80, true],
            ['obligation_payment', 'Obligation payments', 'Pay cards, cheques, and other obligations', 'outgoing', 90, true],
            ['direct_payment', 'Direct payments', 'Pay money directly to a ledger account', 'outgoing', 100, true],
            ['interbranch_settlement', 'Interbranch settlements', 'Send or receive settlements between branches', 'both', 110, true],
            ['account_transfer', 'Account transfers', 'Send or receive funds between financial accounts', 'both', 120, true],
            ['balance_adjustment', 'Balance adjustments', 'Increase or decrease an account through audited reconciliation', 'both', 130, true],
            ['unclassified', 'Unclassified', 'Legacy account awaiting manual classification', 'both', 999, false],
        ];

        foreach ($types as [$code, $name, $description, $direction, $order, $active]) {
            DB::table('financial_account_application_types')->updateOrInsert(
                ['code' => $code],
                [
                    'name' => $name,
                    'description' => $description,
                    'direction' => $direction,
                    'display_order' => $order,
                    'is_active' => $active,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }

    public function down(): void
    {
        DB::table('financial_account_application_types')->whereIn('code', [
            'loan_collection', 'direct_receipt', 'loan_payment', 'customer_refund',
        ])->delete();

        Schema::table('financial_account_application_types', function (Blueprint $table) {
            $table->dropIndex('financial_account_application_direction');
            $table->dropColumn('direction');
        });
    }
};
