<?php

namespace App\Domains\Services\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceEntitlement extends Model
{
    protected $fillable = [
        'service_id',
        'staff_type',
        'due_mode',
        'due_value',
        'insured_due_mode',
        'insured_due_value',
    ];

    protected function casts(): array
    {
        return [
            'due_value' => 'decimal:2',
            'insured_due_value' => 'decimal:2',
        ];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
