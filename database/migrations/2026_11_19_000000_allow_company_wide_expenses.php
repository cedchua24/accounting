<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Fresh SQLite databases already receive a nullable column from the
        // original table migration. Existing MySQL databases need the column
        // constraint relaxed in place.
        if (DB::getDriverName() !== 'sqlite' && Schema::hasTable('expenses')) {
            DB::statement('ALTER TABLE expenses MODIFY branch_id BIGINT UNSIGNED NULL');
        }
    }

    public function down(): void
    {
        // Branch-less system expenses are valid records and must not be deleted
        // merely to restore the old database constraint.
    }
};
