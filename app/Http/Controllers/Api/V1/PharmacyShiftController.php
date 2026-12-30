<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Pharmacy\Models\PharmacyShift;
use App\Domains\Pharmacy\Services\PharmacyShiftService;
use App\Http\Controllers\Controller;
use App\Support\Audit\AuditLogger;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PharmacyShiftController extends Controller
{
    public function __construct(
        private readonly PharmacyShiftService $shifts,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = PharmacyShift::query()->with(['operator:id,name', 'closer:id,name']);
        if ($branchId = $request->integer('branch_id')) {
            $query->where('branch_id', $branchId);
        }
        if ($status = $request->string('status')->toString()) {
            $query->where('status', $status);
        }
        $shifts = $query->orderByDesc('opened_at')->paginate(min(max($request->integer('per_page', 20), 5), 100));

        return ApiResponse::paginated($shifts, $shifts);
    }

    public function current(Request $request): JsonResponse
    {
        $branchId = $request->integer('branch_id') ?: $request->user()->branch_id;
        $shift = PharmacyShift::query()->with('operator:id,name')
            ->where('branch_id', $branchId)->where('status', PharmacyShift::STATUS_OPEN)->latest('id')->first();

        return ApiResponse::success($shift);
    }

    public function open(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'warehouse_id' => ['nullable', 'integer', 'exists:pharmacy_warehouses,id'],
            'opening_cash' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $shift = $this->shifts->open($data, $request->user());
        } catch (ValidationException $e) {
            return ApiResponse::error('Cannot open shift.', $e->errors(), 422);
        }
        $this->audit->log('pharmacy.shift.opened', $shift, [], $shift->getAttributes(), 'Pharmacy shift opened');

        return ApiResponse::created($shift, 'Shift opened.');
    }

    public function close(Request $request, PharmacyShift $pharmacyShift): JsonResponse
    {
        $data = $request->validate([
            'actual_cash' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $shift = $this->shifts->close($pharmacyShift->id, $data, $request->user());
        } catch (ValidationException $e) {
            return ApiResponse::error('Cannot close shift.', $e->errors(), 422);
        }
        $this->audit->log('pharmacy.shift.closed', $shift, [], $shift->getChanges(), 'Pharmacy shift closed');

        return ApiResponse::success($shift, 'Shift closed.');
    }
}
