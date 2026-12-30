<?php

namespace App\Domains\Pharmacy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Supplier extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'code', 'name', 'contact_person', 'phone', 'email', 'address', 'tax_number',
        'opening_balance', 'is_active', 'notes',
    ];

    protected function casts(): array { return ['opening_balance' => 'decimal:2', 'is_active' => 'boolean']; }
}
