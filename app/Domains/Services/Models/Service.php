<?php

namespace App\Domains\Services\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Service extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'code',
        'name_ar',
        'name_en',
        'category',
        'price',
        'is_price_variable',
        'revenue_account_id',
        'doctor_due_mode',
        'doctor_due_value',
        'doctor_insured_due_mode',
        'doctor_insured_due_value',
        'nurse_due_mode',
        'nurse_due_value',
        'nurse_insured_due_mode',
        'nurse_insured_due_value',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_price_variable' => 'boolean',
            'doctor_due_value' => 'decimal:2',
            'doctor_insured_due_value' => 'decimal:2',
            'nurse_due_value' => 'decimal:2',
            'nurse_insured_due_value' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function entitlements(): HasMany
    {
        return $this->hasMany(ServiceEntitlement::class);
    }
}
