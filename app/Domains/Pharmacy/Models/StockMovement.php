<?php

namespace App\Domains\Pharmacy\Models;

use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends Model
{
    protected $fillable = [
        'branch_id', 'warehouse_id', 'medication_id', 'medication_batch_id', 'movement_type',
        'quantity', 'unit_cost', 'unit_price', 'reference_type', 'reference_id', 'notes',
        'performed_by', 'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_cost' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'occurred_at' => 'datetime',
        ];
    }

    public function medication(): BelongsTo { return $this->belongsTo(Medication::class); }
    public function batch(): BelongsTo { return $this->belongsTo(MedicationBatch::class, 'medication_batch_id'); }
    public function warehouse(): BelongsTo { return $this->belongsTo(PharmacyWarehouse::class); }
    public function performer(): BelongsTo { return $this->belongsTo(User::class, 'performed_by'); }
}
