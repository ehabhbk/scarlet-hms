<?php

namespace App\Domains\Pharmacy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StocktakeItem extends Model
{
    protected $fillable = [
        'stocktake_id', 'medication_id', 'medication_batch_id', 'system_quantity', 'counted_quantity',
        'variance_quantity', 'unit_cost', 'variance_value', 'reason',
    ];

    protected function casts(): array
    {
        return ['system_quantity' => 'decimal:3', 'counted_quantity' => 'decimal:3', 'variance_quantity' => 'decimal:3', 'unit_cost' => 'decimal:2', 'variance_value' => 'decimal:2'];
    }

    public function medication(): BelongsTo { return $this->belongsTo(Medication::class); }
    public function batch(): BelongsTo { return $this->belongsTo(MedicationBatch::class, 'medication_batch_id'); }
}
