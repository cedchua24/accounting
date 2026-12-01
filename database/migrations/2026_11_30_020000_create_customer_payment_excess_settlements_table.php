<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_payment_excess_settlements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_payment_excess_allocation_id');
            $table->foreign(
                'customer_payment_excess_allocation_id',
                'customer_excess_settlement_allocation_fk'
            )->references('id')->on('customer_payment_excess_allocations')->cascadeOnDelete();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 14, 4);
            $table->timestamps();

            $table->unique('payment_id');
            $table->index(
                ['customer_payment_excess_allocation_id', 'created_at'],
                'customer_excess_settlement_allocation_date'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_payment_excess_settlements');
    }
};
