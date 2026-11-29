<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_branch_integrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('source_key', 80);
            $table->unsignedBigInteger('external_branch_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['source_key', 'external_branch_id'], 'shop_branch_external_identity_unique');
            $table->index(['branch_id', 'is_active']);
        });

        DB::table('branches')
            ->whereNotNull('legacy_source')
            ->whereNotNull('legacy_id')
            ->orderBy('id')
            ->get(['id', 'legacy_source', 'legacy_id', 'is_active'])
            ->each(function ($branch) {
                $sourceKey = Str::endsWith($branch->legacy_source, '.shop')
                    ? Str::beforeLast($branch->legacy_source, '.shop')
                    : $branch->legacy_source;

                DB::table('shop_branch_integrations')->insertOrIgnore([
                    'branch_id' => $branch->id,
                    'source_key' => $sourceKey,
                    'external_branch_id' => $branch->legacy_id,
                    'is_active' => $branch->is_active,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_branch_integrations');
    }
};
