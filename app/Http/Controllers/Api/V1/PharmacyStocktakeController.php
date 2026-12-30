<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Pharmacy\Models\Stocktake;
use App\Domains\Pharmacy\Services\PharmacyStocktakeService;
use App\Http\Controllers\Controller;
use App\Support\Audit\AuditLogger;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PharmacyStocktakeController extends Controller
{
    public function __construct(
        private readonly PharmacyStocktakeService $stocktakes,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Stocktake::query();
        if ($branchId = $request->integer('branch_id')) {
            $query->where('branch_id', $branchId);
        }
        if ($status = $request->string('status')->toString()) {
            $query->where('status', $status);
        }
        $stocktakes = $query->orderByDesc('id')->paginate(min(max($request->integer('per_page', 20), 5), 100));

        return ApiResponse::paginated($stocktakes, $stocktakes);
    }

    public function show(Stocktake $stocktake): JsonResponse
    {
        $stocktake->load(['items.medication:id,code,name_ar,name_en,unit', 'items.batch:id,batch_number,expires_at']);

        return ApiResponse::success($stocktake);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'warehouse_id' => ['nullable', 'integer', 'exists:pharmacy_warehouses,id'],
            'is_partial' => ['nullable', 'boolean'],
            'medication_ids' => ['nullable', 'array'],
            'medication_ids.*' => ['integer', 'exists:medications,id'],
            'notes' => ['nullable', 'string'],
            'items' => ['nullable', 'array'],
            'items.*.medication_id' => ['required', 'integer', 'exists:medications,id'],
            'items.*.medication_batch_id' => ['nullable', 'integer', 'exists:medication_batches,id'],
            'items.*.counted_quantity' => ['nullable', 'numeric', 'min:0'],
        ]);

        $stocktake = $this->stocktakes->create($data, $request->user());
        $this->audit->log('pharmacy.stocktake.created', $stocktake, [], $stocktake->getAttributes(), 'Stocktake created');

        return ApiResponse::created($stocktake, 'Stocktake created.');
    }

    public function recordCounts(Request $request, Stocktake $stocktake): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.stocktake_item_id' => ['required', 'integer', 'exists:stocktake_items,id'],
            'items.*.counted_quantity' => ['required', 'numeric', 'min:0'],
            'items.*.reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $stocktake = $this->stocktakes->recordCounts($stocktake->id, $data['items']);
        } catch (ValidationException $e) {
            return ApiResponse::error('Cannot record counts.', $e->errors(), 422);
        }
        $this->audit->log('pharmacy.stocktake.counted', $stocktake, [], $data, 'Stocktake counts recorded (no stock impact yet)');

        return ApiResponse::success($stocktake, 'Counts recorded. Stock will update after approval.');
    }

    public function approve(Stocktake $stocktake): JsonResponse
    {
        try {
            $stocktake = $this->stocktakes->approve($stocktake->id, request()->user());
        } catch (ValidationException $e) {
            return ApiResponse::error('Cannot approve stocktake.', $e->errors(), 422);
        }
        $this->audit->log('pharmacy.stocktake.approved', $stocktake, [], ['status' => $stocktake->status], 'Stocktake approved and applied');

        return ApiResponse::success($stocktake, 'Stocktake approved and stock updated.');
    }

    public function cancel(Stocktake $stocktake): JsonResponse
    {
        try {
            $stocktake = $this->stocktakes->cancel($stocktake->id);
        } catch (ValidationException $e) {
            return ApiResponse::error('Cannot cancel stocktake.', $e->errors(), 422);
        }
        $this->audit->log('pharmacy.stocktake.cancelled', $stocktake, [], ['status' => $stocktake->status], 'Stocktake cancelled');

        return ApiResponse::success($stocktake, 'Stocktake cancelled.');
    }
}
