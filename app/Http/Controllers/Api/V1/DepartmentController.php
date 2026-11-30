<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Identity\Models\Department;
use App\Http\Controllers\Controller;
use App\Http\Resources\DepartmentResource;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class DepartmentController extends Controller
{
    private const TYPES = ['clinic', 'department', 'clinical', 'diagnostics', 'support'];

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 100), 5), 200);

        $departments = Department::query()
            ->with('branch:id,code,name_ar,name_en')
            ->when($request->integer('branch_id'), fn ($q, $id) => $q->where('branch_id', $id))
            ->when($request->string('type')->toString(), fn ($q, $type) => $q->where('type', $type))
            ->when($request->has('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($request->string('search')->toString(), function ($q, $search) {
                $q->where(function ($inner) use ($search) {
                    $inner->where('name_ar', 'like', '%'.$search.'%')
                        ->orWhere('name_en', 'like', '%'.$search.'%')
                        ->orWhere('code', 'like', '%'.$search.'%');
                });
            })
            ->orderBy('sort_order')
            ->orderBy('name_ar')
            ->paginate($perPage);

        return ApiResponse::paginated(
            $departments,
            DepartmentResource::collection($departments),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateDepartment($request);

        $department = Department::create($data);

        return ApiResponse::created(
            new DepartmentResource($department->load('branch')),
            'Department created.',
        );
    }

    public function show(Department $department): JsonResponse
    {
        return ApiResponse::success(new DepartmentResource($department->load('branch')));
    }

    public function update(Request $request, Department $department): JsonResponse
    {
        $data = $this->validateDepartment($request, $department);

        $department->update($data);

        return ApiResponse::success(
            new DepartmentResource($department->load('branch')),
            'Department updated.',
        );
    }

    public function destroy(Department $department): JsonResponse
    {
        if ($department->children()->exists()) {
            return ApiResponse::error('لا يمكن حذف قسم له أقسام فرعية.', null, 422);
        }

        $checkedTables = [
            'users' => 'department_id',
            'reception_visits' => 'department_id',
            'reception_department_sessions' => 'department_id',
            'appointments' => 'department_id',
            'encounters' => 'department_id',
            'wards' => 'department_id',
        ];

        foreach ($checkedTables as $table => $column) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            if (DB::table($table)->where($column, $department->id)->exists()) {
                return ApiResponse::error('لا يمكن حذف قسم مستخدم في بيانات أخرى. يمكن إلغاء نشاطه بدلاً من ذلك.', null, 422);
            }
        }

        $department->delete();

        return ApiResponse::success(null, 'Department deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateDepartment(Request $request, ?Department $department = null): array
    {
        $rules = [
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'parent_id' => ['nullable', 'integer', 'exists:departments,id'],
            'code' => ['required', 'string', 'max:30'],
            'name_ar' => ['required', 'string', 'max:150'],
            'name_en' => ['nullable', 'string', 'max:150'],
            'type' => ['required', Rule::in(self::TYPES)],
            'location' => ['nullable', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ];

        $codeRule = Rule::unique('departments', 'code');
        if ($department) {
            $codeRule->ignore($department->id);
        } else {
            $codeRule->where(fn ($query) => $query->where('branch_id', $request->integer('branch_id')));
        }
        $rules['code'] = ['required', 'string', 'max:30', $codeRule];

        $data = $request->validate($rules);
        $data['is_active'] = $data['is_active'] ?? true;
        $data['sort_order'] = $data['sort_order'] ?? 0;
        $data['parent_id'] = $data['parent_id'] ?? null;

        return $data;
    }
}
