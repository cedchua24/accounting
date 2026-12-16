<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_payment_excess_settlements', function (Blueprint $table) {
            $table->decimal('transaction_fee', 18, 4)->default(0)->after('amount');
            $table->foreignId('fee_expense_id')->nullable()->after('transaction_fee')->constrained('expenses')->nullOnDelete();
            $table->foreignId('fee_payment_id')->nullable()->after('fee_expense_id')->constrained('payments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_payment_excess_settlements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fee_payment_id');
            $table->dropConstrainedForeignId('fee_expense_id');
            $table->dropColumn('transaction_fee');
        });
    }
};
