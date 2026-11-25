<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('user_accounts')
            ->where('name', 'BDO MDR Consumer Goods Trading')
            ->update([
                'name' => 'MDR Consumer Goods Trading',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        DB::table('user_accounts')
            ->where('code', 'HOLDER-2363E4F60AA9')
            ->where('name', 'MDR Consumer Goods Trading')
            ->update([
                'name' => 'BDO MDR Consumer Goods Trading',
                'updated_at' => now(),
            ]);
    }
};
