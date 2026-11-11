<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private array $selectableCodes = [
        'customer_receipt',
        'purchase_order_payment',
        'expense_payment',
        'customer_refund',
    ];

    public function up(): void
    {
        DB::table('financial_account_application_types')
            ->whereIn('code', $this->selectableCodes)
            ->update([
                'is_active' => true,
                'is_selectable' => true,
                'updated_at' => now(),
            ]);

        DB::table('financial_account_application_types')
            ->whereNotIn('code', $this->selectableCodes)
            ->update([
                'is_active' => false,
                'is_selectable' => false,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        DB::table('financial_account_application_types')
            ->whereNotIn('code', $this->selectableCodes)
            ->where('code', '!=', 'unclassified')
            ->update(['is_active' => true]);
    }
};
