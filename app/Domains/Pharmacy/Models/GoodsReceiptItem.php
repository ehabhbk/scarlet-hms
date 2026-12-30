<?php

namespace App\Domains\Pharmacy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GoodsReceiptItem extends Model
{
    protected $fillable = [
        'goods_receipt_id', 'purchase_order_item_id', 'medication_id', 'medication_batch_id',
        'batch_number', 'expires_at', 'quantity', 'free_quantity', 'unit_cost', 'sale_price',
        'discount_amount', 'tax_amount', 'line_total',
    ];

    protected function casts(): array
    {
        return ['expires_at' => 'date', 'quantity' => 'decimal:3', 'free_quantity' => 'decimal:3', 'unit_cost' => 'decimal:2', 'sale_price' => 'decimal:2', 'discount_amount' => 'decimal:2', 'tax_amount' => 'decimal:2', 'line_total' => 'decimal:2'];
    }

    public function goodsReceipt(): BelongsTo { return $this->belongsTo(GoodsReceipt::class); }
    public function medication(): BelongsTo { return $this->belongsTo(Medication::class); }
    public function batch(): BelongsTo { return $this->belongsTo(MedicationBatch::class, 'medication_batch_id'); }
}
