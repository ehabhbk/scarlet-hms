<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Pharmacy\Models\Medication;
use App\Domains\Pharmacy\Models\MedicationBatch;
use App\Domains\Pharmacy\Services\PharmacyInventoryService;
use App\Http\Controllers\Controller;
use App\Support\Audit\AuditLogger;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MedicationController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PharmacyInventoryService $inventory,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Medication::query()->withCount('batches');

        if ($search = $request->string('search')->toString()) {
            $like = '%'.$search.'%';
            $query->where(function ($q) use ($like) {
                $q->where('name_ar', 'like', $like)
                    ->orWhere('name_en', 'like', $like)
                    ->orWhere('code', 'like', $like)
                    ->orWhere('generic_name', 'like', $like)
                    ->orWhere('brand_name', 'like', $like)
                    ->orWhere('scientific_name', 'like', $like)
                    ->orWhere('barcode', 'like', $like)
                    ->orWhere('active_ingredient', 'like', $like);
            });
        }

        if ($barcode = $request->string('barcode')->toString()) {
            $query->where('barcode', $barcode);
        }

        if ($category = $request->string('category')->toString()) {
            $query->where('category', $category);
        }

        if ($itemType = $request->string('item_type')->toString()) {
            $query->where('item_type', $itemType);
        }

        if ($status = $request->string('status')->toString()) {
            $query->where('status', $status);
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->boolean('low_stock')) {
            $query->whereColumn('stock_quantity', '<=', DB::raw('GREATEST(reorder_level, min_stock)'));
        }

        $medications = $query->orderBy('name_ar')->paginate(min(max($request->integer('per_page', 25), 5), 100));

        return ApiResponse::paginated($medications, $medications);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateMedication($request);
        $data['sale_price'] = $data['sale_price'] ?? $data['unit_price'] ?? 0;
        $data['purchase_price'] = $data['purchase_price'] ?? 0;

        $medication = DB::transaction(function () use ($data, $request) {
            $medication = Medication::create($data);
            if ($request->filled('initial_quantity') && (float) $request->input('initial_quantity') > 0) {
                $branchId = (int) ($request->input('branch_id') ?: $request->user()->branch_id);
                $warehouse = $this->inventory->defaultWarehouse($branchId);
                $this->inventory->receive(
                    $branchId, $warehouse->id, $medication->id,
                    (float) $request->input('initial_quantity'),
                    (string) ($request->input('initial_batch_number') ?: 'OPEN-'.now()->format('Ymd')),
                    $request->input('initial_expires_at'),
                    (float) $data['purchase_price'],
                    (float) $data['sale_price'],
                    'OPENING', null, $request->user()->id
                );
            }
            $this->audit->log('pharmacy.medication.created', $medication, [], $medication->getAttributes(), 'Created medication master');

            return $medication;
        });

        return ApiResponse::created($medication, 'Medication created.');
    }

    public function show(Medication $medication): JsonResponse
    {
        $medication->load(['batches.warehouse']);

        return ApiResponse::success($medication);
    }

    public function update(Request $request, Medication $medication): JsonResponse
    {
        $old = $medication->getAttributes();
        $data = $this->validateMedication($request, $medication->id);
        $medication->update($data);
        $this->audit->log('pharmacy.medication.updated', $medication, $old, $medication->getChanges(), 'Updated medication master');

        return ApiResponse::success($medication, 'Medication updated.');
    }

    public function destroy(Medication $medication): JsonResponse
    {
        if (MedicationBatch::query()->where('medication_id', $medication->id)->where('quantity_on_hand', '>', 0)->exists()) {
            throw ValidationException::withMessages(['medication' => ['Cannot delete a medication with stock on hand.']]);
        }
        $this->audit->log('pharmacy.medication.deleted', $medication, $medication->getAttributes(), [], 'Deleted medication master');
        $medication->delete();

        return ApiResponse::success(null, 'Medication deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateMedication(Request $request, ?int $id = null): array
    {
        $uniqueCode = 'unique:medications,code'.($id ? ','.$id : '');
        $uniqueBarcode = 'nullable|string|max:80|unique:medications,barcode'.($id ? ','.$id : '');

        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', $uniqueCode],
            'name_ar' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'generic_name' => ['nullable', 'string', 'max:255'],
            'form' => ['nullable', 'string', 'max:40'],
            'strength' => ['nullable', 'string', 'max:40'],
            'unit' => ['nullable', 'string', 'max:20'],
            'unit_price' => ['nullable', 'numeric', 'min:0'],
            'stock_quantity' => ['nullable', 'integer', 'min:0'],
            'reorder_level' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'barcode' => [$uniqueBarcode],
            'brand_name' => ['nullable', 'string', 'max:255'],
            'scientific_name' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:80'],
            'drug_class' => ['nullable', 'string', 'max:80'],
            'active_ingredient' => ['nullable', 'string', 'max:255'],
            'dosage_form' => ['nullable', 'string', 'max:60'],
            'manufacturer' => ['nullable', 'string', 'max:255'],
            'origin_country' => ['nullable', 'string', 'max:80'],
            'purchase_unit' => ['nullable', 'string', 'max:30'],
            'sale_unit' => ['nullable', 'string', 'max:30'],
            'conversion_factor' => ['nullable', 'numeric', 'min:0.0001'],
            'purchase_price' => ['nullable', 'numeric', 'min:0'],
            'sale_price' => ['nullable', 'numeric', 'min:0'],
            'min_stock' => ['nullable', 'integer', 'min:0'],
            'max_stock' => ['nullable', 'integer', 'min:0'],
            'rack_location' => ['nullable', 'string', 'max:80'],
            'item_type' => ['nullable', 'in:drug,supply'],
            'status' => ['nullable', 'in:active,inactive,discontinued'],
            'notes' => ['nullable', 'string'],
        ]);

        if (isset($data['status'])) {
            $data['is_active'] = $data['status'] === 'active';
        }

        return $data;
    }
}
