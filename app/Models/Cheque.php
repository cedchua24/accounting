<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Cheque extends Model
{
    use HasFactory;

    public const OUTSTANDING_STATUSES = ['pending', 'deposited'];

    protected $fillable = [
        'branch_id', 'cheque_number', 'financial_account_id',
        'counterparty_id', 'payment_id', 'issue_date', 'due_date',
        'payment_date', 'currency', 'amount', 'status', 'notes', 'created_by',
    ];

    protected $attributes = ['status' => 'pending', 'currency' => 'PHP'];

    protected $casts = [
        'issue_date' => 'date',
        'due_date' => 'date',
        'payment_date' => 'date',
        'amount' => 'decimal:4',
    ];

    protected $appends = ['monitoring_status', 'is_overdue', 'days_until_due'];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function financialAccount()
    {
        return $this->belongsTo(FinancialAccount::class);
    }

    public function counterparty()
    {
        return $this->belongsTo(Counterparty::class);
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public function settlement()
    {
        return $this->hasOne(ChequeSettlement::class)->latestOfMany();
    }

    public function settlements()
    {
        return $this->hasMany(ChequeSettlement::class);
    }

    public function dueDateAdjustments()
    {
        return $this->hasMany(ChequeDueDateAdjustment::class)->latest('id');
    }

    public function linkedExpenses()
    {
        return $this->hasMany(Expense::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeOutstanding($query)
    {
        return $query->whereIn('status', self::OUTSTANDING_STATUSES);
    }

    public function getIsOverdueAttribute(): bool
    {
        return in_array($this->status, self::OUTSTANDING_STATUSES, true)
            && $this->due_date->isBefore(today());
    }

    public function getDaysUntilDueAttribute(): ?int
    {
        if (! in_array($this->status, self::OUTSTANDING_STATUSES, true)) {
            return null;
        }

        return today()->diffInDays($this->due_date, false);
    }

    public function getMonitoringStatusAttribute(): string
    {
        if (! in_array($this->status, self::OUTSTANDING_STATUSES, true)) {
            return $this->status;
        }

        if ($this->is_overdue) {
            return 'overdue';
        }

        return $this->due_date->isToday() ? 'due_today' : 'upcoming';
    }
}
