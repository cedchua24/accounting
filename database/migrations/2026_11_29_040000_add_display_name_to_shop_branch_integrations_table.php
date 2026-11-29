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
            $table->string('display_name', 120)->nullable()->after('source_key');
        });

        DB::table('shop_branch_integrations')
            ->orderBy('id')
            ->get(['id', 'branch_id'])
            ->each(function ($integration) {
                DB::table('shop_branch_integrations')
                    ->where('id', $integration->id)
                    ->update([
                        'display_name' => DB::table('branches')
                            ->where('id', $integration->branch_id)
                            ->value('name'),
                    ]);
            });
    }

    public function down(): void
    {
        Schema::table('shop_branch_integrations', function (Blueprint $table) {
            $table->dropColumn('display_name');
        });
    }
};
