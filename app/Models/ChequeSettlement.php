<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChequeSettlement extends Model
{
    protected $fillable = [
        'cheque_id', 'financial_account_id', 'payment_method_id', 'journal_entry_id',
        'reversal_journal_entry_id', 'settlement_date', 'amount', 'reference', 'notes',
        'ledger_effect', 'status', 'previous_cheque_status', 'created_by',
        'voided_by', 'voided_at', 'void_reason',
    ];

    protected $attributes = ['status' => 'posted', 'previous_cheque_status' => 'pending'];

    protected $casts = [
        'settlement_date' => 'date', 'amount' => 'decimal:4', 'voided_at' => 'datetime',
    ];

    public function cheque() { return $this->belongsTo(Cheque::class); }
    public function financialAccount() { return $this->belongsTo(FinancialAccount::class); }
    public function paymentMethod() { return $this->belongsTo(PaymentMethod::class); }
    public function journalEntry() { return $this->belongsTo(JournalEntry::class); }
    public function reversalJournalEntry() { return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id'); }
    public function linkedExpense() { return $this->hasOne(Expense::class); }
    public function voidedBy() { return $this->belongsTo(User::class, 'voided_by'); }
}
