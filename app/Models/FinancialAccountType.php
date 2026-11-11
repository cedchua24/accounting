<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FinancialAccountType extends Model
{
    use HasFactory;

    protected $fillable = [
        'code', 'name', 'description', 'accounting_type', 'normal_balance',
        'requires_financial_institution', 'requires_account_number', 'supports_credit_limit',
        'supports_incoming', 'supports_outgoing', 'display_order', 'is_active',
    ];

    protected $casts = [
        'requires_financial_institution' => 'boolean',
        'requires_account_number' => 'boolean',
        'supports_credit_limit' => 'boolean',
        'supports_incoming' => 'boolean',
        'supports_outgoing' => 'boolean',
        'display_order' => 'integer',
        'is_active' => 'boolean',
    ];

    public function financialAccounts()
    {
        return $this->hasMany(FinancialAccount::class, 'kind', 'code');
    }

    public function allowedApplications()
    {
        return $this->belongsToMany(
            FinancialAccountApplicationType::class,
            'financial_account_type_applications',
            'financial_account_type_id',
            'application_type_id'
        )->orderBy('display_order');
    }
}
