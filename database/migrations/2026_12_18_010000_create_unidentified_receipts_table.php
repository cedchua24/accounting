<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unidentified_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('record_code', 80)->nullable()->unique();
            $table->foreignId('financial_account_id')->constrained()->restrictOnDelete();
            $table->enum('payment_type', ['cash', 'e_wallet', 'bank_transfer']);
            $table->date('receipt_date');
            $table->string('currency', 3)->default('PHP');
            $table->decimal('amount', 19, 4);
            $table->string('sender_name')->nullable();
            $table->string('external_reference', 120)->nullable();
            $table->text('notes')->nullable();
            $table->enum('status', ['open', 'matched', 'personal', 'cancelled'])->default('open');
            $table->enum('resolution_type', ['customer_payment', 'personal', 'cancelled'])->nullable();
            $table->string('resolution_reference', 120)->nullable();
            $table->string('resolution_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'receipt_date']);
            $table->index(['payment_type', 'financial_account_id']);
        });

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->foreignId('unidentified_receipt_id')->nullable()
                ->after('financial_account_adjustment_id')
                ->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unidentified_receipt_id');
        });
        Schema::dropIfExists('unidentified_receipts');
    }
};
