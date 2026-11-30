<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\HumanResources\Models\Employee;
use App\Domains\Identity\Models\User;
use App\Http\Controllers\Controller;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EmployeeController extends Controller
{
    /**
     * @return array<int, int>
     */
    private function leafExpenseAccountIds(): array
    {
        $parentIds = DB::table('accounts')->whereNotNull('parent_id')->pluck('parent_id')->unique()->all();

        return DB::table('accounts')
            ->where('type', 'expense')
            ->where('is_active', true)
            ->whereNotIn('id', $parentIds)
            ->pluck('id')
            ->all();
    }

    public function index(Request $request): JsonResponse
    {
        $employees = Employee::query()
            ->with(['user:id,name,username', 'employeeDepartment:id,code,name_ar,name_en', 'salaryAccount:id,code,name_ar,name_en'])
            ->when($request->string('staff_type')->toString(), fn ($q, $type) => $q->where('staff_type', $type))
            ->when($request->integer('department_id'), fn ($q, $id) => $q->where('department_id', $id))
            ->orderBy('name')
            ->paginate(min(max($request->integer('per_page', 100), 5), 200));

        return ApiResponse::paginated($employees, $employees);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateEmployee($request);

        $employee = Employee::create($data);
        $this->syncUserProfile($employee);

        return ApiResponse::created(
            $employee->load(['user:id,name,username', 'employeeDepartment:id,code,name_ar,name_en', 'salaryAccount:id,code,name_ar,name_en']),
            'Employee created.',
        );
    }

    public function show(Employee $employee): JsonResponse
    {
        return ApiResponse::success(
            $employee->load(['user', 'employeeDepartment', 'salaryAccount']),
        );
    }

    public function update(Request $request, Employee $employee): JsonResponse
    {
        $data = $this->validateEmployee($request, $employee);

        $employee->update($data);
        $this->syncUserProfile($employee, array_keys($data));

        return ApiResponse::success(
            $employee->load(['user:id,name,username', 'employeeDepartment:id,code,name_ar,name_en', 'salaryAccount:id,code,name_ar,name_en']),
            'Employee updated.',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validateEmployee(Request $request, ?Employee $employee = null): array
    {
        $rules = [
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'employee_number' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:255'],
            'staff_type' => ['nullable', Rule::in(['doctor', 'nurse'])],
            'specialty' => ['nullable', 'string', 'max:150'],
            'department' => ['nullable', 'string', 'max:60'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'job_title' => ['nullable', 'string', 'max:100'],
            'basic_salary' => ['nullable', 'numeric', 'min:0'],
            'commission_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'salary_mode' => ['nullable', Rule::in(['none', 'fixed', 'monthly'])],
            'salary_account_id' => ['nullable', 'integer', Rule::in($this->leafExpenseAccountIds())],
            'hired_on' => ['nullable', 'date'],
            'status' => ['nullable', 'string', 'max:20'],
        ];

        $numberRule = Rule::unique('employees', 'employee_number');
        $rules['employee_number'] = $employee
            ? ['required', 'string', 'max:40', $numberRule->ignore($employee->id)]
            : ['required', 'string', 'max:40', $numberRule];

        $data = $request->validate($rules);
        $data['salary_mode'] = $data['salary_mode'] ?? 'none';

        return $data;
    }

    /**
     * Keep the linked login in step with the clinical profile so reception
     * assignment lists and clinician dues use the same data.
     *
     * @param  array<int, string>|null  $changedKeys
     */
    private function syncUserProfile(Employee $employee, ?array $changedKeys = null): void
    {
        if (! $employee->user_id) {
            return;
        }

        $user = User::query()->find($employee->user_id);
        if (! $user) {
            return;
        }

        $values = [
            'job_title' => $employee->job_title,
            'staff_type' => $employee->staff_type,
            'specialty' => $employee->specialty,
            'department_id' => $employee->department_id,
            'salary_mode' => $employee->salary_mode,
            'salary_account_id' => $employee->salary_account_id,
        ];

        if ($changedKeys !== null) {
            $keyMap = [
                'job_title' => 'job_title',
                'staff_type' => 'staff_type',
                'specialty' => 'specialty',
                'department_id' => 'department_id',
                'salary_mode' => 'salary_mode',
                'salary_account_id' => 'salary_account_id',
            ];
            $values = collect($values)->only(collect($keyMap)
                ->filter(fn ($column, $key) => in_array($key, $changedKeys, true) || in_array($column, $changedKeys, true))
                ->keys()
                ->all())->all();
        }

        if ($values !== []) {
            $user->update($values);
        }
    }
}
