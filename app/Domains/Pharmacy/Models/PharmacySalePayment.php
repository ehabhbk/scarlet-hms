<?php

namespace App\Domains\Pharmacy\Models;

use Illuminate\Database\Eloquent\Model;

class PharmacySalePayment extends Model
{
    protected $fillable = ['pharmacy_sale_id', 'method', 'amount', 'reference', 'paid_at', 'received_by'];

    protected function casts(): array { return ['amount' => 'decimal:2', 'paid_at' => 'datetime']; }
}
