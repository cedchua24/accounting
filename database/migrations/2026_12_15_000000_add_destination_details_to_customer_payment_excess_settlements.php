<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_payment_excess_settlements', function (Blueprint $table) {
            $table->string('payout_method', 30)->nullable()->after('amount');
            $table->string('recipient_name')->nullable()->after('payout_method');
            $table->string('destination_institution')->nullable()->after('recipient_name');
            $table->string('destination_account_name')->nullable()->after('destination_institution');
            $table->text('destination_account_identifier')->nullable()->after('destination_account_name');
            $table->string('destination_account_identifier_last4', 4)->nullable()->after('destination_account_identifier');
        });
    }

    public function down(): void
    {
        Schema::table('customer_payment_excess_settlements', function (Blueprint $table) {
            $table->dropColumn([
                'payout_method', 'recipient_name', 'destination_institution',
                'destination_account_name', 'destination_account_identifier',
                'destination_account_identifier_last4',
            ]);
        });
    }
};
