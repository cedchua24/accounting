<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class CustomerRefund extends Model
{
    use HasFactory;

    protected $fillable = [
        'number', 'original_payment_id', 'sales_invoice_id', 'branch_id', 'customer_id',
        'financial_account_id', 'payment_method_id', 'refund_account_id', 'refund_date',
        'currency', 'amount', 'recipient_name', 'payout_method', 'destination_institution',
        'destination_account_name', 'destination_account_identifier', 'transaction_fee', 'payout_reference',
        'reference', 'reason', 'idempotency_key', 'status', 'created_by',
    ];

    protected $hidden = ['destination_account_identifier'];

    protected $appends = ['masked_destination_account'];

    protected $attributes = ['status' => 'draft'];

    protected $casts = [
        'refund_date' => 'date', 'amount' => 'decimal:4', 'transaction_fee' => 'decimal:4',
        'posted_at' => 'datetime', 'voided_at' => 'datetime',
    ];

    public function originalPayment() { return $this->belongsTo(Payment::class, 'original_payment_id'); }
    public function salesInvoice() { return $this->belongsTo(SalesInvoice::class); }
    public function branch() { return $this->belongsTo(Branch::class); }
    public function customer() { return $this->belongsTo(Counterparty::class, 'customer_id'); }
    public function financialAccount() { return $this->belongsTo(FinancialAccount::class); }
    public function paymentMethod() { return $this->belongsTo(PaymentMethod::class); }
    public function refundAccount() { return $this->belongsTo(ChartAccount::class, 'refund_account_id'); }
    public function journalEntries() { return $this->hasMany(JournalEntry::class); }

    protected function destinationAccountIdentifier(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value ? Crypt::decryptString($value) : null,
            set: function (?string $value) {
                $normalized = preg_replace('/\s+/', '', trim((string) $value));

                return [
                    'destination_account_identifier' => $normalized === '' ? null : Crypt::encryptString($normalized),
                    'destination_account_identifier_last4' => $normalized === '' ? null : substr($normalized, -4),
                ];
            },
        );
    }

    protected function maskedDestinationAccount(): Attribute
    {
        return Attribute::get(fn () => $this->destination_account_identifier_last4
            ? '•••• '.$this->destination_account_identifier_last4
            : null);
    }
}
