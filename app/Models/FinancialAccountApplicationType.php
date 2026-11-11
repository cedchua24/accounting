<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FinancialAccountApplicationType extends Model
{
    use HasFactory;

    protected $fillable = [
        'code', 'name', 'description', 'direction', 'display_order', 'is_active', 'is_selectable',
    ];

    protected $appends = ['supports_incoming', 'supports_outgoing'];

    protected $casts = [
        'display_order' => 'integer',
        'is_active' => 'boolean',
        'is_selectable' => 'boolean',
    ];

    public function applications()
    {
        return $this->hasMany(FinancialAccountApplication::class, 'application_id');
    }

    public function compatibleAccountTypes()
    {
        return $this->belongsToMany(
            FinancialAccountType::class,
            'financial_account_type_applications',
            'application_type_id',
            'financial_account_type_id'
        )->orderBy('display_order');
    }

    public function getSupportsIncomingAttribute(): bool
    {
        return in_array($this->direction, ['incoming', 'both'], true);
    }

    public function getSupportsOutgoingAttribute(): bool
    {
        return in_array($this->direction, ['outgoing', 'both'], true);
    }
}
