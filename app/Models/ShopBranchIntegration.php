<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopBranchIntegration extends Model
{
    protected $fillable = [
        'branch_id',
        'source_key',
        'display_name',
        'external_branch_id',
        'api_base_url',
        'is_active',
    ];

    protected $casts = [
        'external_branch_id' => 'integer',
        'is_active' => 'boolean',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
