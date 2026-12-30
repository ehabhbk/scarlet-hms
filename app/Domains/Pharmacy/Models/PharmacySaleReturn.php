<?php

namespace App\Domains\Pharmacy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PharmacySaleReturn extends Model
{
    protected $fillable = [
        'return_number', 'pharmacy_sale_id', 'branch_id', 'shift_id', 'total_amount',
        'insurance_amount', 'patient_amount', 'reason', 'status', 'returned_by', 'returned_at',
    ];

    protected function casts(): array
    {
        return ['total_amount' => 'decimal:2', 'insurance_amount' => 'decimal:2', 'patient_amount' => 'decimal:2', 'returned_at' => 'datetime'];
    }

    public function items(): HasMany { return $this->hasMany(PharmacySaleReturnItem::class); }
    public function sale(): BelongsTo { return $this->belongsTo(PharmacySale::class, 'pharmacy_sale_id'); }
}
