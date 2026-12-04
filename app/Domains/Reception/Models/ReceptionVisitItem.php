<?php

namespace App\Domains\Reception\Models;

use App\Domains\Accounting\Models\Account;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReceptionVisitItem extends Model
{
    public const TYPE_SERVICE = 'service';

    public const TYPE_LAB = 'lab';

    public const TYPE_RADIOLOGY = 'radiology';

    protected $fillable = [
        'reception_visit_id', 'type', 'reference_id', 'code', 'name_ar',
        'name_en', 'price', 'discount_type', 'discount_value', 'discount_amount',
        'net_price', 'patient_amount', 'paid_amount', 'insurance_amount', 'discounted_by',
        'quantity', 'reference_number', 'revenue_account_id',
        'doctor_id', 'nurse_id', 'nurse_ids', 'encounter_id', 'requested_by',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'discount_value' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'net_price' => 'decimal:2',
            'patient_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'insurance_amount' => 'decimal:2',
            'quantity' => 'integer',
            'nurse_ids' => 'array',
        ];
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(ReceptionVisit::class, 'reception_visit_id');
    }

    public function revenueAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Identity\Models\User::class, 'doctor_id');
    }

    public function nurse(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Identity\Models\User::class, 'nurse_id');
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Encounters\Models\Encounter::class, 'encounter_id');
    }
}
