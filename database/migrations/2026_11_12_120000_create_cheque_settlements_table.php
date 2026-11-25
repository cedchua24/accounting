<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cheque_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cheque_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('financial_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_method_id')->constrained()->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->date('settlement_date');
            $table->decimal('amount', 19, 4);
            $table->string('reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->enum('ledger_effect', ['same_account', 'reclassified', 'tracking_only']);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cheque_settlements');
    }
};
