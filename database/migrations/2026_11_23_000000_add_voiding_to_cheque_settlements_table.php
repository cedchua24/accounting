<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('cheque_settlements', 'status')) {
            Schema::table('cheque_settlements', fn (Blueprint $table) =>
                $table->enum('status', ['posted', 'voided'])->default('posted')->after('ledger_effect'));
        }
        if (! Schema::hasColumn('cheque_settlements', 'previous_cheque_status')) {
            Schema::table('cheque_settlements', fn (Blueprint $table) =>
                $table->enum('previous_cheque_status', ['pending', 'deposited'])->default('pending')->after('status'));
        }
        if (! Schema::hasColumn('cheque_settlements', 'reversal_journal_entry_id')) {
            Schema::table('cheque_settlements', fn (Blueprint $table) =>
                $table->foreignId('reversal_journal_entry_id')->nullable()->after('journal_entry_id')
                    ->constrained('journal_entries')->nullOnDelete());
        }
        if (! Schema::hasColumn('cheque_settlements', 'voided_by')) {
            Schema::table('cheque_settlements', fn (Blueprint $table) =>
                $table->foreignId('voided_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete());
        }
        if (! Schema::hasColumn('cheque_settlements', 'voided_at')) {
            Schema::table('cheque_settlements', fn (Blueprint $table) =>
                $table->timestamp('voided_at')->nullable()->after('voided_by'));
        }
        if (! Schema::hasColumn('cheque_settlements', 'void_reason')) {
            Schema::table('cheque_settlements', fn (Blueprint $table) =>
                $table->string('void_reason', 255)->nullable()->after('voided_at'));
        }

        // MySQL may use the original unique index to support cheque_id's foreign
        // key, so create a non-unique replacement before allowing re-settlement.
        if (! $this->indexExists('cheque_settlements_cheque_id_index')) {
            Schema::table('cheque_settlements', fn (Blueprint $table) => $table->index('cheque_id'));
        }
        if ($this->indexExists('cheque_settlements_cheque_id_unique')) {
            Schema::table('cheque_settlements', fn (Blueprint $table) => $table->dropUnique(['cheque_id']));
        }
        if (! $this->indexExists('cheque_settlements_cheque_id_status_index')) {
            Schema::table('cheque_settlements', fn (Blueprint $table) => $table->index(['cheque_id', 'status']));
        }

        // A failed MySQL ALTER can leave columns in place without constraints.
        if (DB::getDriverName() === 'mysql') {
            if (! $this->foreignKeyExists('cheque_settlements_reversal_journal_entry_id_foreign')) {
                Schema::table('cheque_settlements', fn (Blueprint $table) =>
                    $table->foreign('reversal_journal_entry_id')->references('id')->on('journal_entries')->nullOnDelete());
            }
            if (! $this->foreignKeyExists('cheque_settlements_voided_by_foreign')) {
                Schema::table('cheque_settlements', fn (Blueprint $table) =>
                    $table->foreign('voided_by')->references('id')->on('users')->nullOnDelete());
            }
        }
    }

    public function down(): void
    {
        Schema::table('cheque_settlements', function (Blueprint $table) {
            $table->dropIndex(['cheque_id', 'status']);
            $table->dropConstrainedForeignId('voided_by');
            $table->dropConstrainedForeignId('reversal_journal_entry_id');
            $table->dropColumn(['status', 'previous_cheque_status', 'voided_at', 'void_reason']);
            $table->unique('cheque_id');
            $table->dropIndex(['cheque_id']);
        });
    }

    private function indexExists(string $name): bool
    {
        if (DB::getDriverName() === 'mysql') {
            return DB::table('information_schema.statistics')
                ->where('table_schema', DB::getDatabaseName())
                ->where('table_name', 'cheque_settlements')
                ->where('index_name', $name)
                ->exists();
        }

        return collect(Schema::getIndexes('cheque_settlements'))->contains(
            fn (array $index) => ($index['name'] ?? null) === $name
        );
    }

    private function foreignKeyExists(string $name): bool
    {
        return DB::table('information_schema.table_constraints')
            ->where('constraint_schema', DB::getDatabaseName())
            ->where('table_name', 'cheque_settlements')
            ->where('constraint_name', $name)
            ->where('constraint_type', 'FOREIGN KEY')
            ->exists();
    }
};
