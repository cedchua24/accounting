<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    use HasFactory;

    protected $fillable = [
        'number', 'branch_id', 'type', 'direction', 'counterparty_id',
        'sales_invoice_id', 'purchase_order_id', 'expense_id', 'offset_account_id',
        'payment_date', 'currency', 'amount', 'idempotency_key', 'status', 'memo',
        'created_by', 'posted_by', 'posted_at', 'voided_by', 'voided_at', 'void_reason',
    ];

    protected $attributes = ['status' => 'draft'];

    protected $casts = ['payment_date' => 'date', 'amount' => 'decimal:4', 'posted_at' => 'datetime', 'voided_at' => 'datetime'];

    protected static function booted(): void
    {
        static::created(function (Payment $payment): void {
            $payment->refreshRecordCode();
        });
    }

    public function refreshRecordCode(): void
    {
        if (! $this->exists) {
            return;
        }

        $this->loadMissing(['purchaseOrder', 'salesInvoice']);
        $isCustomerCollection = $this->type === 'customer' && $this->direction === 'inflow';
        $sourceOrderId = $isCustomerCollection
            ? ($this->salesInvoice?->legacy_id ?? $this->sales_invoice_id)
            : ($this->purchaseOrder?->legacy_id ?? $this->purchase_order_id);
        $branchId = $this->branch_id;

        $recordCode = static::formatRecordCode(
            $this->id,
            $this->payment_date?->format('Ymd') ?? $this->created_at?->format('Ymd'),
            $sourceOrderId,
            $branchId,
            $isCustomerCollection ? 'CO' : 'PAY',
            $isCustomerCollection ? '' : 'PO',
        );

        if ($this->record_code !== $recordCode) {
            $this->forceFill(['record_code' => $recordCode])->saveQuietly();
        }
    }

    public static function formatRecordCode(
        int $id,
        ?string $compactDate,
        int|string|null $sourceOrderId = null,
        int|string|null $branchId = null,
        string $prefix = 'PAY',
        string $sourcePrefix = 'PO',
    ): string {
        return implode('-', array_filter([
            strtoupper($prefix),
            $id,
            $sourceOrderId !== null ? strtoupper($sourcePrefix).$sourceOrderId : null,
            $compactDate ?: 'NODATE',
            $branchId !== null ? 'B'.$branchId : null,
        ], fn ($value) => $value !== null && $value !== ''));
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function lines()
    {
        return $this->hasMany(PaymentLine::class);
    }

    public function cheque()
    {
        return $this->hasOne(Cheque::class);
    }

    public function counterparty()
    {
        return $this->belongsTo(Counterparty::class);
    }

    public function purchaseOrder()
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function salesInvoice()
    {
        return $this->belongsTo(SalesInvoice::class);
    }

    public function expense()
    {
        return $this->belongsTo(Expense::class);
    }

    public function offsetAccount()
    {
        return $this->belongsTo(ChartAccount::class, 'offset_account_id');
    }

    public function journalEntries()
    {
        return $this->hasMany(JournalEntry::class);
    }

    public function voidedBy()
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function allocations()
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function refunds()
    {
        return $this->hasMany(CustomerRefund::class, 'original_payment_id');
    }

    public function excessAllocations()
    {
        return $this->hasMany(CustomerPaymentExcessAllocation::class);
    }

    public function excessAllocationSettlements()
    {
        return $this->hasMany(CustomerPaymentExcessSettlement::class);
    }
}
