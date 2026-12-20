<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_branch_integrations', function (Blueprint $table) {
            $table->string('api_base_url', 255)->nullable()->after('external_branch_id');
        });

        DB::table('shop_branch_integrations')
            ->where('source_key', 'bakingstore-branch-1')
            ->where('external_branch_id', 5)
            ->update([
                'api_base_url' => 'https://commonwealth-api.mdrbakingsupplies.com/api',
                'updated_at' => now(),
            ]);

        DB::table('shop_branch_integrations')
            ->where('source_key', 'bakingstore-branch-2')
            ->where('external_branch_id', 8)
            ->update([
                'api_base_url' => 'https://caloocan-api.mdrbakingsupplies.com/api',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        Schema::table('shop_branch_integrations', function (Blueprint $table) {
            $table->dropColumn('api_base_url');
        });
    }
};
