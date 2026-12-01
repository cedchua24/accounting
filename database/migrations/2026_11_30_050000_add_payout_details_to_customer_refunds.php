<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_refunds', function (Blueprint $table) {
            $table->string('payout_method', 30)->nullable()->after('recipient_name');
            $table->string('destination_account_name')->nullable()->after('destination_institution');
            $table->decimal('transaction_fee', 19, 4)->default(0)->after('destination_account_identifier_last4');
        });
    }

    public function down(): void
    {
        Schema::table('customer_refunds', function (Blueprint $table) {
            $table->dropColumn(['payout_method', 'destination_account_name', 'transaction_fee']);
        });
    }
};
