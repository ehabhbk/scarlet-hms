<?php

namespace App\Domains\Insurance\Models;

use App\Domains\Patients\Models\Patient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientInsurance extends Model
{
    protected $fillable = [
        'patient_id', 'insurance_provider_id', 'policy_number',
        'guarantor_name', 'insurance_relation_type', 'insurance_subsidiary_id',
        'insurance_class_id', 'valid_from', 'valid_to', 'status',
    ];

    protected function casts(): array
    {
        return [
            'valid_from' => 'date',
            'valid_to' => 'date',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(InsuranceProvider::class, 'insurance_provider_id');
    }

    public function subsidiary(): BelongsTo
    {
        return $this->belongsTo(InsuranceSubsidiary::class, 'insurance_subsidiary_id');
    }

    public function insuranceClass(): BelongsTo
    {
        return $this->belongsTo(InsuranceProviderClass::class, 'insurance_class_id');
    }
}
