<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('branches')
            ->select(['id', 'code', 'name'])
            ->orderBy('id')
            ->each(function (object $branch): void {
                DB::table('branches')
                    ->where('id', $branch->id)
                    ->update([
                        'code' => Str::upper(trim((string) $branch->code)),
                        'name' => Str::upper(trim((string) $branch->name)),
                    ]);
            });
    }

    public function down(): void
    {
        // The original letter casing cannot be reconstructed reliably.
    }
};
