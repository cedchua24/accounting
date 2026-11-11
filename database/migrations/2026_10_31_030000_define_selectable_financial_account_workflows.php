<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('financial_account_application_types', 'is_selectable')) {
            Schema::table('financial_account_application_types', function (Blueprint $table) {
                $table->boolean('is_selectable')->default(false)->after('is_active');
                $table->index(['is_selectable', 'is_active'], 'financial_account_application_selectable');
            });
        }

        // A failed MySQL DDL statement may leave this new, empty table behind.
        // Recreate it so the migration can safely resume.
        Schema::dropIfExists('financial_account_type_applications');
        Schema::create('financial_account_type_applications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('financial_account_type_id');
            $table->unsignedBigInteger('application_type_id');
            $table->timestamps();
            $table->foreign('financial_account_type_id', 'fa_type_apps_account_type_fk')
                ->references('id')->on('financial_account_types')->cascadeOnDelete();
            $table->foreign('application_type_id', 'fa_type_apps_application_fk')
                ->references('id')->on('financial_account_application_types')->cascadeOnDelete();
            $table->unique(
                ['financial_account_type_id', 'application_type_id'],
                'financial_account_type_application_unique'
            );
        });

        $now = now();
        $selectable = [
            'customer_receipt' => [
                'name' => 'Online order payments',
                'description' => 'Receive payments for online customer orders.',
                'direction' => 'incoming',
                'display_order' => 10,
            ],
            'purchase_order_payment' => [
                'name' => 'Purchase order payments',
                'description' => 'Pay suppliers and settle purchase orders.',
                'direction' => 'outgoing',
                'display_order' => 20,
            ],
            'expense_payment' => [
                'name' => 'Expense payments',
                'description' => 'Pay operating expenses and employee expenses.',
                'direction' => 'outgoing',
                'display_order' => 30,
            ],
            'customer_refund' => [
                'name' => 'Customer refunds',
                'description' => 'Return money to customers for approved refunds.',
                'direction' => 'outgoing',
                'display_order' => 40,
            ],
        ];

        DB::table('financial_account_application_types')->update(['is_selectable' => false]);
        foreach ($selectable as $code => $values) {
            DB::table('financial_account_application_types')
                ->where('code', $code)
                ->update([...$values, 'is_selectable' => true, 'is_active' => true, 'updated_at' => $now]);
        }

        $accountTypeIds = DB::table('financial_account_types')->pluck('id', 'code');
        $applicationTypeIds = DB::table('financial_account_application_types')
            ->whereIn('code', array_keys($selectable))
            ->pluck('id', 'code');

        $workflowsByAccountType = [
            'cash' => ['customer_receipt', 'purchase_order_payment', 'expense_payment', 'customer_refund'],
            'bank_account' => ['customer_receipt', 'purchase_order_payment', 'expense_payment', 'customer_refund'],
            'e_wallet' => ['customer_receipt', 'purchase_order_payment', 'expense_payment', 'customer_refund'],
            'credit_card' => ['purchase_order_payment', 'expense_payment'],
            'checking_account' => ['purchase_order_payment', 'expense_payment'],
        ];

        foreach ($workflowsByAccountType as $accountType => $applicationCodes) {
            foreach ($applicationCodes as $applicationCode) {
                DB::table('financial_account_type_applications')->insert([
                    'financial_account_type_id' => $accountTypeIds[$accountType],
                    'application_type_id' => $applicationTypeIds[$applicationCode],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        DB::table('financial_account_types')->where('code', 'credit_card')->update([
            'description' => 'A revolving liability for purchase orders and expenses; it does not store, send, or receive cash.',
            'supports_incoming' => false,
            'supports_outgoing' => false,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_account_type_applications');

        DB::table('financial_account_application_types')->update(['is_selectable' => true]);

        Schema::table('financial_account_application_types', function (Blueprint $table) {
            $table->dropIndex('financial_account_application_selectable');
            $table->dropColumn('is_selectable');
        });

        DB::table('financial_account_types')->where('code', 'credit_card')->update([
            'description' => 'A revolving card liability used for purchases and expenses, then repaid from an asset account.',
            'supports_outgoing' => true,
        ]);
    }
};
