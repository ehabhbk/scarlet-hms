<?php

namespace App\Domains\Pharmacy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PharmacySaleItem extends Model
{
    protected $fillable = [
        'pharmacy_sale_id', 'medication_id', 'medication_batch_id', 'prescription_item_id',
        'quantity', 'returned_quantity', 'unit_price', 'discount_amount', 'tax_amount',
        'line_total', 'insurance_covered', 'patient_share',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'returned_quantity' => 'decimal:3', 'unit_price' => 'decimal:2', 'discount_amount' => 'decimal:2', 'tax_amount' => 'decimal:2', 'line_total' => 'decimal:2', 'insurance_covered' => 'decimal:2', 'patient_share' => 'decimal:2'];
    }

    public function medication(): BelongsTo { return $this->belongsTo(Medication::class); }
    public function sale(): BelongsTo { return $this->belongsTo(PharmacySale::class, 'pharmacy_sale_id'); }
}
