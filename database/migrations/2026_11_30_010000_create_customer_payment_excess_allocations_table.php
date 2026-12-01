<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_payment_excess_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sales_invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('liability_account_id')->constrained('chart_accounts')->restrictOnDelete();
            $table->string('purpose', 40);
            $table->string('provider_name', 120)->nullable();
            $table->decimal('amount', 14, 4);
            $table->char('currency', 3);
            $table->string('status', 20)->default('held');
            $table->decimal('settled_amount', 14, 4)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['sales_invoice_id', 'purpose', 'status'], 'customer_excess_invoice_purpose_status');
            $table->index(['provider_name', 'status'], 'customer_excess_provider_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_payment_excess_allocations');
    }
};
