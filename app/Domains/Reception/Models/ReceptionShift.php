<?php

namespace App\Domains\Reception\Models;

use App\Domains\Identity\Models\Branch;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReceptionShift extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    protected $fillable = [
        'shift_number',
        'branch_id',
        'shift_date',
        'opened_by',
        'opened_at',
        'closed_by',
        'closed_at',
        'opening_balance',
        'status',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'shift_date' => 'date',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'opening_balance' => 'decimal:2',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function departmentSessions(): HasMany
    {
        return $this->hasMany(ReceptionDepartmentSession::class, 'reception_shift_id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(ReceptionVisit::class, 'reception_shift_id');
    }
}
