<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('financial_accounts')
            ->where('kind', 'credit_card')
            ->update([
                'usable_for_receipts' => false,
                'usable_for_payments' => false,
                'updated_at' => now(),
            ]);

        $disallowedApplicationIds = DB::table('financial_account_application_types')
            ->whereIn('code', ['customer_receipt', 'customer_refund'])
            ->pluck('id');

        $restrictedAccountIds = DB::table('financial_accounts')
            ->whereIn('kind', ['checking_account', 'credit_card'])
            ->pluck('id');

        DB::table('financial_account_applications')
            ->whereIn('financial_account_id', $restrictedAccountIds)
            ->whereIn('application_id', $disallowedApplicationIds)
            ->delete();
    }

    public function down(): void
    {
        // Historical account permissions cannot be reconstructed reliably.
    }
};
