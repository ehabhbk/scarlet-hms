<?php

namespace App\Domains\Pharmacy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Stocktake extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'stocktake_number', 'branch_id', 'warehouse_id', 'status', 'is_partial', 'notes',
        'created_by', 'approved_by', 'approved_at',
    ];

    protected function casts(): array { return ['is_partial' => 'boolean', 'approved_at' => 'datetime']; }

    public function items(): HasMany { return $this->hasMany(StocktakeItem::class); }
}
