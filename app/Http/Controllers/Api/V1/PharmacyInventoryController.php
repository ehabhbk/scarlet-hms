<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Pharmacy\Models\Medication;
use App\Domains\Pharmacy\Models\MedicationBatch;
use App\Domains\Pharmacy\Models\PharmacyWarehouse;
use App\Domains\Pharmacy\Models\StockMovement;
use App\Domains\Pharmacy\Services\PharmacyInventoryService;
use App\Http\Controllers\Controller;
use App\Support\Audit\AuditLogger;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PharmacyInventoryController extends Controller
{
    public function __construct(
        private readonly PharmacyInventoryService $inventory,
        private readonly AuditLogger $audit,
    ) {}

    public function warehouses(Request $request): JsonResponse
    {
        $branchId = $request->integer('branch_id') ?: $request->user()->branch_id;
        $warehouses = PharmacyWarehouse::query()
            ->where('branch_id', $branchId)
            ->when($request->has('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->orderByDesc('is_default')->orderBy('id')->get();

        return ApiResponse::success($warehouses);
    }

    public function storeWarehouse(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'code' => ['required', 'string', 'max:40'],
            'name_ar' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'is_default' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $data['branch_id'] = $data['branch_id'] ?? $request->user()->branch_id;

        $warehouse = DB::transaction(function () use ($data) {
            if (! empty($data['is_default'])) {
                PharmacyWarehouse::query()->where('branch_id', $data['branch_id'])->update(['is_default' => false]);
            }
            return PharmacyWarehouse::create($data);
        });

        $this->audit->log('pharmacy.warehouse.created', $warehouse, [], $warehouse->getAttributes(), 'Warehouse created');

        return ApiResponse::created($warehouse, 'Warehouse created.');
    }

    public function updateWarehouse(Request $request, PharmacyWarehouse $warehouse): JsonResponse
    {
        $data = $request->validate([
            'code' => ['sometimes', 'string', 'max:40'],
            'name_ar' => ['sometimes', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'is_default' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $old = $warehouse->getAttributes();
        DB::transaction(function () use ($data, $warehouse) {
            if (! empty($data['is_default'])) {
                PharmacyWarehouse::query()->where('branch_id', $warehouse->branch_id)->update(['is_default' => false]);
            }
            $warehouse->update($data);
        });
        $this->audit->log('pharmacy.warehouse.updated', $warehouse, $old, $warehouse->getChanges(), 'Warehouse updated');

        return ApiResponse::success($warehouse, 'Warehouse updated.');
    }

    public function batches(Request $request): JsonResponse
    {
        $query = MedicationBatch::query()->with(['medication:id,code,name_ar,name_en,unit,min_stock,reorder_level,sale_price', 'warehouse:id,name_ar,name_en,code']);

        if ($medicationId = $request->integer('medication_id')) {
            $query->where('medication_id', $medicationId);
        }
        if ($warehouseId = $request->integer('warehouse_id')) {
            $query->where('warehouse_id', $warehouseId);
        }
        if ($branchId = $request->integer('branch_id')) {
            $query->whereHas('warehouse', fn ($q) => $q->where('branch_id', $branchId));
        }
        if ($search = $request->string('search')->toString()) {
            $like = '%'.$search.'%';
            $query->where(function ($q) use ($like) {
                $q->where('batch_number', 'like', $like)
                    ->orWhereHas('medication', fn ($m) => $m->where('name_ar', 'like', $like)
                        ->orWhere('name_en', 'like', $like)->orWhere('code', 'like', $like));
            });
        }
        if ($request->boolean('expired')) {
            $query->whereNotNull('expires_at')->where('expires_at', '<', today());
        } elseif ($days = $request->integer('expiring_days')) {
            $query->whereNotNull('expires_at')->where('expires_at', '>=', today())->where('expires_at', '<=', today()->addDays($days));
        }
        if ($request->boolean('in_stock')) {
            $query->where('quantity_on_hand', '>', 0);
        }

        $batches = $query->orderBy('expires_at')->orderBy('id')->paginate(min(max($request->integer('per_page', 25), 5), 100));

        return ApiResponse::paginated($batches, $batches);
    }

    public function movements(Request $request): JsonResponse
    {
        $query = StockMovement::query()->with(['medication:id,code,name_ar,name_en', 'batch:id,batch_number,expires_at', 'warehouse:id,name_ar', 'performer:id,name']);

        if ($medicationId = $request->integer('medication_id')) {
            $query->where('medication_id', $medicationId);
        }
        if ($warehouseId = $request->integer('warehouse_id')) {
            $query->where('warehouse_id', $warehouseId);
        }
        if ($branchId = $request->integer('branch_id')) {
            $query->where('branch_id', $branchId);
        }
        if ($type = $request->string('movement_type')->toString()) {
            $query->where('movement_type', $type);
        }
        if ($from = $request->string('date_from')->toString()) {
            $query->whereDate('occurred_at', '>=', $from);
        }
        if ($to = $request->string('date_to')->toString()) {
            $query->whereDate('occurred_at', '<=', $to);
        }

        $movements = $query->orderByDesc('occurred_at')->orderByDesc('id')->paginate(min(max($request->integer('per_page', 25), 5), 100));

        return ApiResponse::paginated($movements, $movements);
    }

    public function adjust(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'warehouse_id' => ['nullable', 'integer', 'exists:pharmacy_warehouses,id'],
            'medication_id' => ['required', 'integer', 'exists:medications,id'],
            'medication_batch_id' => ['nullable', 'integer', 'exists:medication_batches,id'],
            'new_quantity' => ['required', 'numeric', 'min:0'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $branchId = (int) ($data['branch_id'] ?? $request->user()->branch_id);
        $warehouse = ! empty($data['warehouse_id'])
            ? PharmacyWarehouse::query()->findOrFail((int) $data['warehouse_id'])
            : $this->inventory->defaultWarehouse($branchId);

        DB::transaction(function () use ($data, $branchId, $warehouse, $request) {
            $this->inventory->adjust(
                $branchId, $warehouse->id, (int) $data['medication_id'],
                isset($data['medication_batch_id']) ? (int) $data['medication_batch_id'] : null,
                (float) $data['new_quantity'], $data['reason'], $request->user()->id
            );
        });

        $this->audit->log('pharmacy.stock.adjusted', Medication::query()->find($data['medication_id']), [], $data, 'Stock adjustment: '.$data['reason']);

        return ApiResponse::success(null, 'Stock adjusted.');
    }

    public function transfer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'medication_id' => ['required', 'integer', 'exists:medications,id'],
            'from_warehouse_id' => ['required', 'integer', 'exists:pharmacy_warehouses,id'],
            'to_warehouse_id' => ['required', 'integer', 'different:from_warehouse_id', 'exists:pharmacy_warehouses,id'],
            'quantity' => ['required', 'numeric', 'min:0.001'],
            'medication_batch_id' => ['nullable', 'integer', 'exists:medication_batches,id'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $from = PharmacyWarehouse::query()->findOrFail((int) $data['from_warehouse_id']);
        $to = PharmacyWarehouse::query()->findOrFail((int) $data['to_warehouse_id']);
        $actor = $request->user();

        $result = DB::transaction(function () use ($data, $from, $to, $actor) {
            $allocations = $this->inventory->consume(
                $from->branch_id, $from->id, (int) $data['medication_id'], (float) $data['quantity'],
                'transfer_out', 'PHARMACY_TRANSFER', null, $actor->id,
                isset($data['medication_batch_id']) ? (int) $data['medication_batch_id'] : null,
                false, false, $data['reason'] ?? null
            );
            $medication = Medication::query()->findOrFail((int) $data['medication_id']);

            foreach ($allocations as $allocation) {
                $sourceBatch = $allocation['batch'];
                $qty = $allocation['quantity'];
                if ($qty <= 0) {
                    continue;
                }
                $batch = $this->inventory->receive(
                    $to->branch_id, $to->id, $medication->id, $qty,
                    $sourceBatch->batch_number, $sourceBatch->expires_at?->toDateString(),
                    (float) $sourceBatch->purchase_price, (float) $sourceBatch->sale_price,
                    'PHARMACY_TRANSFER', null, $actor->id, $sourceBatch->manufactured_at?->toDateString(),
                    $data['reason'] ?? null
                );
                StockMovement::query()->where('medication_batch_id', $batch->id)
                    ->where('movement_type', 'purchase_in')
                    ->where('reference_type', 'PHARMACY_TRANSFER')
                    ->latest('id')->first()?->update(['movement_type' => 'transfer_in']);
            }

            return ['transferred' => (float) $data['quantity'], 'from' => $from->code, 'to' => $to->code];
        });

        $this->audit->log('pharmacy.stock.transferred', Medication::query()->find($data['medication_id']), [], $result, 'Inter-warehouse stock transfer');

        return ApiResponse::success($result, 'Stock transferred.');
    }

    public function alerts(Request $request): JsonResponse
    {
        $days = max(1, min(365, $request->integer('expiring_days', 90)));
        $branchId = $request->integer('branch_id') ?: $request->user()->branch_id;

        $expiring = MedicationBatch::query()->with(['medication:id,code,name_ar,name_en', 'warehouse:id,name_ar'])
            ->whereHas('warehouse', fn ($q) => $q->where('branch_id', $branchId))
            ->where('quantity_on_hand', '>', 0)
            ->whereNotNull('expires_at')
            ->where('expires_at', '>=', today())
            ->where('expires_at', '<=', today()->addDays($days))
            ->orderBy('expires_at')->get();

        $expired = MedicationBatch::query()->with(['medication:id,code,name_ar,name_en', 'warehouse:id,name_ar'])
            ->whereHas('warehouse', fn ($q) => $q->where('branch_id', $branchId))
            ->where('quantity_on_hand', '>', 0)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', today())
            ->orderBy('expires_at')->get();

        $lowStock = Medication::query()
            ->where('is_active', true)
            ->whereColumn('stock_quantity', '<=', DB::raw('GREATEST(reorder_level, min_stock)'))
            ->orderBy('stock_quantity')->get(['id', 'code', 'name_ar', 'name_en', 'stock_quantity', 'reorder_level', 'min_stock']);

        return ApiResponse::success([
            'expiring' => $expiring,
            'expired' => $expired,
            'low_stock' => $lowStock,
            'counts' => [
                'expiring' => $expiring->count(),
                'expired' => $expired->count(),
                'low_stock' => $lowStock->count(),
            ],
        ]);
    }

    public function valuation(Request $request): JsonResponse
    {
        $query = MedicationBatch::query()->selectRaw(
            'medication_id, SUM(quantity_on_hand) as quantity, SUM(quantity_on_hand * purchase_price) as cost_value, SUM(quantity_on_hand * sale_price) as sale_value'
        )->groupBy('medication_id');

        if ($warehouseId = $request->integer('warehouse_id')) {
            $query->where('warehouse_id', $warehouseId);
        }
        if ($branchId = $request->integer('branch_id')) {
            $query->whereHas('warehouse', fn ($q) => $q->where('branch_id', $branchId));
        }
        $rows = $query->get()->map(fn ($row) => [
            'medication_id' => $row->medication_id,
            'quantity' => (float) $row->quantity,
            'cost_value' => round((float) $row->cost_value, 2),
            'sale_value' => round((float) $row->sale_value, 2),
        ]);

        return ApiResponse::success([
            'items' => $rows,
            'totals' => [
                'quantity' => round($rows->sum('quantity'), 3),
                'cost_value' => round($rows->sum('cost_value'), 2),
                'sale_value' => round($rows->sum('sale_value'), 2),
            ],
        ]);
    }
}
