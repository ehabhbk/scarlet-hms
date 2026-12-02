<?php

namespace App\Domains\Insurance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InsuranceProvider extends Model
{
    protected static function booted(): void
    {
        static::saving(function (InsuranceProvider $provider) {
            if ($provider->isDirty('coverage_percent') && ! $provider->isDirty('company_share_percent')) {
                $company = round((float) $provider->coverage_percent, 2);
                $provider->company_share_percent = $company;
                $provider->patient_share_percent = round(100 - $company, 2);
            }
        });
    }

    protected $fillable = [
        'code', 'name', 'contact_phone', 'contact_email',
        'coverage_percent', 'patient_share_percent', 'company_share_percent', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'coverage_percent' => 'decimal:2',
            'patient_share_percent' => 'decimal:2',
            'company_share_percent' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function patientInsurances(): HasMany
    {
        return $this->hasMany(PatientInsurance::class);
    }

    public function coverages(): HasMany
    {
        return $this->hasMany(InsuranceProviderCoverage::class);
    }

    public function classes(): HasMany
    {
        return $this->hasMany(InsuranceProviderClass::class);
    }

    public function claims(): HasMany
    {
        return $this->hasMany(InsuranceClaim::class);
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(InsuranceContract::class);
    }

    public function subsidiaries(): HasMany
    {
        return $this->hasMany(InsuranceSubsidiary::class);
    }

    public function relations(): HasMany
    {
        return $this->hasMany(InsuranceProviderRelation::class);
    }
}
