<?php

namespace App\Domains\Pharmacy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PrescriptionItem extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PARTIAL = 'partial';
    public const STATUS_DISPENSED = 'dispensed';
    public const STATUS_UNAVAILABLE = 'unavailable';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'prescription_id', 'medication_id', 'dosage', 'frequency',
        'duration', 'quantity', 'instructions', 'dispensed_quantity', 'status',
        'unit_price', 'dispense_notes',
    ];

    protected function casts(): array { return ['dispensed_quantity' => 'integer', 'unit_price' => 'decimal:2']; }

    public function prescription(): BelongsTo { return $this->belongsTo(Prescription::class); }
    public function medication(): BelongsTo { return $this->belongsTo(Medication::class); }
    public function dispenses(): HasMany { return $this->hasMany(Dispense::class); }

    public function getRemainingQuantityAttribute(): int
    {
        return max(0, (int) $this->quantity - (int) $this->dispensed_quantity);
    }
}
