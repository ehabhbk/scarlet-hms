<?php

namespace App\Domains\Insurance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InsuranceProviderCoverage extends Model
{
    protected $fillable = [
        'insurance_provider_id',
        'category',
        'patient_share_percent',
        'company_share_percent',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'patient_share_percent' => 'decimal:2',
            'company_share_percent' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(InsuranceProvider::class, 'insurance_provider_id');
    }
}
