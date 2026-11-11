<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('cheques', 'direction')) {
            Schema::table('cheques', function (Blueprint $table) {
                $table->dropIndex(['direction', 'cheque_number']);
                $table->dropColumn('direction');
            });
        }

        if (Schema::hasColumn('cheques', 'bank_name')) {
            Schema::table('cheques', function (Blueprint $table) {
                $table->dropColumn('bank_name');
            });
        }
    }

    public function down(): void
    {
        Schema::table('cheques', function (Blueprint $table) {
            $table->enum('direction', ['issued', 'received'])->default('issued')->after('branch_id');
            $table->string('bank_name')->nullable()->after('payment_id');
            $table->index(['direction', 'cheque_number']);
        });
    }
};
