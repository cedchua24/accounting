<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $branchId = DB::table('branches')->where('code', 'MDR-CALOOCAN')->value('id');
        if (! $branchId) {
            return;
        }

        DB::table('shop_branch_integrations')->updateOrInsert(
            ['source_key' => 'bakingstore-branch-2', 'external_branch_id' => 8],
            [
                'branch_id' => $branchId,
                'display_name' => 'MDR Caloocan',
                'is_active' => true,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
    }

    public function down(): void
    {
        DB::table('shop_branch_integrations')
            ->where('source_key', 'bakingstore-branch-2')
            ->where('external_branch_id', 8)
            ->delete();
    }
};
