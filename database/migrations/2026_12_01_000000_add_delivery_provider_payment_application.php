<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('financial_account_application_types')->updateOrInsert(
            ['code' => 'delivery_provider_payment'],
            [
                'name' => 'Lalamove / delivery fees',
                'description' => 'Pay Lalamove or another delivery provider for fees collected from customers.',
                'direction' => 'outgoing',
                'display_order' => 40,
                'is_active' => true,
                'is_selectable' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );

        DB::table('financial_account_application_types')
            ->where('code', 'customer_refund')
            ->update(['display_order' => 50, 'updated_at' => $now]);

        $applicationId = DB::table('financial_account_application_types')
            ->where('code', 'delivery_provider_payment')
            ->value('id');

        $accountTypeIds = DB::table('financial_account_types')
            ->whereIn('code', ['cash', 'bank_account', 'checking_account', 'e_wallet'])
            ->pluck('id');

        foreach ($accountTypeIds as $accountTypeId) {
            DB::table('financial_account_type_applications')->insertOrIgnore([
                'financial_account_type_id' => $accountTypeId,
                'application_type_id' => $applicationId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $applicationId = DB::table('financial_account_application_types')
            ->where('code', 'delivery_provider_payment')
            ->value('id');

        if ($applicationId) {
            DB::table('financial_account_applications')->where('application_id', $applicationId)->delete();
            DB::table('financial_account_type_applications')->where('application_type_id', $applicationId)->delete();
            DB::table('financial_account_application_types')->where('id', $applicationId)->delete();
        }

        DB::table('financial_account_application_types')
            ->where('code', 'customer_refund')
            ->update(['display_order' => 40, 'updated_at' => now()]);
    }
};
