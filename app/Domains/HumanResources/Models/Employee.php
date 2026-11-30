<?php

namespace App\Domains\HumanResources\Models;

use App\Domains\Accounting\Models\Account;
use App\Domains\Identity\Models\Department;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Employee extends Model
{
    protected $fillable = [
        'user_id', 'employee_number', 'name', 'staff_type', 'specialty',
        'department', 'department_id', 'job_title', 'basic_salary',
        'commission_percent', 'salary_mode', 'salary_account_id',
        'hired_on', 'status',
    ];

    protected function casts(): array
    {
        return [
            'basic_salary' => 'decimal:2',
            'commission_percent' => 'decimal:2',
            'hired_on' => 'date',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function employeeDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function salaryAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'salary_account_id');
    }

    public function attendance(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class);
    }
}
