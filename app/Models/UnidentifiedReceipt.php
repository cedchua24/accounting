<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UnidentifiedReceipt extends Model
{
    use HasFactory;

    protected $fillable = [
        'record_code', 'financial_account_id', 'payment_type', 'receipt_date', 'currency',
        'amount', 'sender_name', 'external_reference', 'notes', 'status',
        'resolution_type', 'resolution_reference', 'resolution_reason',
        'created_by', 'resolved_by', 'resolved_at',
    ];

    protected $casts = [
        'receipt_date' => 'date',
        'amount' => 'decimal:4',
        'resolved_at' => 'datetime',
    ];

    public function financialAccount() { return $this->belongsTo(FinancialAccount::class); }
    public function journalEntries() { return $this->hasMany(JournalEntry::class); }
    public function createdBy() { return $this->belongsTo(User::class, 'created_by'); }
    public function resolvedBy() { return $this->belongsTo(User::class, 'resolved_by'); }
}
