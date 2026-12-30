<?php

namespace App\Domains\Pharmacy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MedicationBatch extends Model
{
    protected $fillable = [
        'medication_id', 'warehouse_id', 'batch_number', 'manufactured_at', 'expires_at',
        'purchase_price', 'sale_price', 'quantity_on_hand', 'quantity_reserved', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'manufactured_at' => 'date',
            'expires_at' => 'date',
            'purchase_price' => 'decimal:2',
            'sale_price' => 'decimal:2',
            'quantity_on_hand' => 'decimal:3',
            'quantity_reserved' => 'decimal:3',
            'is_active' => 'boolean',
        ];
    }

    public function medication(): BelongsTo { return $this->belongsTo(Medication::class); }
    public function warehouse(): BelongsTo { return $this->belongsTo(PharmacyWarehouse::class); }

    public function getAvailableQuantityAttribute(): float
    {
        return max(0, (float) $this->quantity_on_hand - (float) $this->quantity_reserved);
    }

    public function getIsExpiredAttribute(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
