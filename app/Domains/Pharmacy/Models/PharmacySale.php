<?php

namespace App\Domains\Pharmacy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PharmacySale extends Model
{
    public const TYPE_WALK_IN = 'walk_in';
    public const TYPE_PRESCRIPTION = 'prescription';

    protected $fillable = [
        'sale_number', 'branch_id', 'warehouse_id', 'shift_id', 'patient_id', 'prescription_id',
        'doctor_id', 'insurance_provider_id', 'sale_type', 'status', 'subtotal', 'discount_total',
        'tax_total', 'total', 'insurance_amount', 'patient_amount', 'paid_amount', 'due_amount',
        'payment_method', 'notes', 'sold_by', 'sold_at',
    ];

    protected function casts(): array
    {
        return ['subtotal' => 'decimal:2', 'discount_total' => 'decimal:2', 'tax_total' => 'decimal:2', 'total' => 'decimal:2', 'insurance_amount' => 'decimal:2', 'patient_amount' => 'decimal:2', 'paid_amount' => 'decimal:2', 'due_amount' => 'decimal:2', 'sold_at' => 'datetime'];
    }

    public function items(): HasMany { return $this->hasMany(PharmacySaleItem::class); }
    public function payments(): HasMany { return $this->hasMany(PharmacySalePayment::class); }
    public function returns(): HasMany { return $this->hasMany(PharmacySaleReturn::class); }
    public function prescription(): BelongsTo { return $this->belongsTo(Prescription::class); }
    public function soldBy(): BelongsTo { return $this->belongsTo(\App\Domains\Identity\Models\User::class, 'sold_by'); }
    public function patient(): BelongsTo { return $this->belongsTo(\App\Domains\Patients\Models\Patient::class); }
    public function insuranceProvider(): BelongsTo { return $this->belongsTo(\App\Domains\Insurance\Models\InsuranceProvider::class); }
    public function shift(): BelongsTo { return $this->belongsTo(PharmacyShift::class); }
}
