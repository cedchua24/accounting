<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('expense_categories')
            ->where('code', 'CHEQUE')
            ->update([
                'name' => 'Cheque Fees and Charges',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        DB::table('expense_categories')
            ->where('code', 'CHEQUE')
            ->update([
                'name' => 'Cheque',
                'updated_at' => now(),
            ]);
    }
};
