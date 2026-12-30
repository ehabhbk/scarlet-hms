<?php

namespace App\Domains\Pharmacy\Models;

use App\Domains\Identity\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PharmacyWarehouse extends Model
{
    protected $fillable = ['branch_id', 'code', 'name_ar', 'name_en', 'is_default', 'is_active'];

    protected function casts(): array { return ['is_default' => 'boolean', 'is_active' => 'boolean']; }

    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function batches(): HasMany { return $this->hasMany(MedicationBatch::class); }
}
