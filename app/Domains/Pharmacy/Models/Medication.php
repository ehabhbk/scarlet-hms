<?php

namespace App\Domains\Pharmacy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Medication extends Model
{
    use SoftDeletes;

    public const TYPE_DRUG = 'drug';
    public const TYPE_SUPPLY = 'supply';

    protected $fillable = [
        'code', 'name_ar', 'name_en', 'generic_name', 'form', 'strength',
        'unit', 'unit_price', 'stock_quantity', 'reorder_level', 'is_active',
        'barcode', 'brand_name', 'scientific_name', 'category', 'drug_class',
        'active_ingredient', 'dosage_form', 'manufacturer', 'origin_country',
        'purchase_unit', 'sale_unit', 'conversion_factor', 'purchase_price', 'sale_price',
        'min_stock', 'max_stock', 'rack_location', 'item_type', 'status', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'stock_quantity' => 'integer',
            'reorder_level' => 'integer',
            'conversion_factor' => 'decimal:4',
            'purchase_price' => 'decimal:2',
            'sale_price' => 'decimal:2',
            'min_stock' => 'integer',
            'max_stock' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function batches(): HasMany
    {
        return $this->hasMany(MedicationBatch::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function getEffectiveSalePriceAttribute(): float
    {
        return (float) ($this->sale_price > 0 ? $this->sale_price : $this->unit_price);
    }
}
