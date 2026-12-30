<?php

namespace App\Domains\Pharmacy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierPayment extends Model
{
    protected $fillable = ['supplier_id', 'goods_receipt_id', 'amount', 'method', 'reference', 'paid_at', 'paid_by', 'notes'];

    protected function casts(): array { return ['amount' => 'decimal:2', 'paid_at' => 'datetime']; }

    public function supplier(): BelongsTo { return $this->belongsTo(Supplier::class); }
}
