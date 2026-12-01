<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_refunds', function (Blueprint $table) {
            $table->string('payout_reference', 100)->nullable()->after('transaction_fee');
        });
    }

    public function down(): void
    {
        Schema::table('customer_refunds', function (Blueprint $table) {
            $table->dropColumn('payout_reference');
        });
    }
};
