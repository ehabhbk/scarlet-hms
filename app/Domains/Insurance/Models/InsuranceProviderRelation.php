<?php

namespace App\Domains\Insurance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InsuranceProviderRelation extends Model
{
    protected $fillable = [
        'insurance_provider_id', 'related_provider_id', 'relation_type', 'label', 'notes',
        'patient_share_percent', 'company_share_percent',
    ];

    protected function casts(): array
    {
        return [
            'patient_share_percent' => 'decimal:2',
            'company_share_percent' => 'decimal:2',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(InsuranceProvider::class, 'insurance_provider_id');
    }

    public function relatedProvider(): BelongsTo
    {
        return $this->belongsTo(InsuranceProvider::class, 'related_provider_id');
    }
}
