<?php

namespace App\Domains\Pharmacy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PharmacySaleReturnItem extends Model
{
    protected $fillable = [
        'pharmacy_sale_return_id', 'pharmacy_sale_item_id', 'medication_id', 'medication_batch_id',
        'quantity', 'restock', 'condition', 'line_total',
    ];

    protected function casts(): array { return ['quantity' => 'decimal:3', 'restock' => 'boolean', 'line_total' => 'decimal:2']; }

    public function medication(): BelongsTo { return $this->belongsTo(Medication::class); }
    public function saleItem(): BelongsTo { return $this->belongsTo(PharmacySaleItem::class, 'pharmacy_sale_item_id'); }
}
