<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_refunds', function (Blueprint $table) {
            $table->string('recipient_name')->nullable()->after('amount');
            $table->string('destination_institution')->nullable()->after('recipient_name');
            $table->text('destination_account_identifier')->nullable()->after('destination_institution');
            $table->string('destination_account_identifier_last4', 4)->nullable()->after('destination_account_identifier');
        });
    }

    public function down(): void
    {
        Schema::table('customer_refunds', function (Blueprint $table) {
            $table->dropColumn([
                'recipient_name',
                'destination_institution',
                'destination_account_identifier',
                'destination_account_identifier_last4',
            ]);
        });
    }
};
