<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CustomerPaymentExcessAllocation extends Model
{
    use HasFactory;

    public const PURPOSE_DELIVERY_FEE = 'delivery_fee';

    public const PURPOSE_REFUNDABLE_OVERPAYMENT = 'refundable_overpayment';

    public const PURPOSE_OTHER = 'other';

    public const PURPOSE_CUSTOMER_CREDIT = 'customer_credit';

    protected $fillable = [
        'payment_id', 'sales_invoice_id', 'liability_account_id', 'purpose',
        'provider_name', 'amount', 'currency', 'status', 'settled_amount', 'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
        'settled_amount' => 'decimal:4',
    ];

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public function salesInvoice()
    {
        return $this->belongsTo(SalesInvoice::class);
    }

    public function liabilityAccount()
    {
        return $this->belongsTo(ChartAccount::class, 'liability_account_id');
    }

    public function settlements()
    {
        return $this->hasMany(CustomerPaymentExcessSettlement::class);
    }

}
