<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Pharmacy\Models\PharmacySale;
use App\Domains\Pharmacy\Models\PharmacySaleReturn;
use App\Domains\Pharmacy\Services\PharmacySalesService;
use App\Http\Controllers\Controller;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PharmacySalesController extends Controller
{
    public function __construct(private readonly PharmacySalesService $sales) {}

    public function index(Request $request): JsonResponse
    {
        $query = PharmacySale::query()->with(['items.medication:id,code,name_ar,name_en', 'payments', 'prescription:id,prescription_number', 'patient:id,mrn,first_name_ar,last_name_ar', 'insuranceProvider:id,name']);

        if ($branchId = $request->integer('branch_id')) {
            $query->where('branch_id', $branchId);
        }
        if ($shiftId = $request->integer('shift_id')) {
            $query->where('shift_id', $shiftId);
        }
        if ($patientId = $request->integer('patient_id')) {
            $query->where('patient_id', $patientId);
        }
        if ($type = $request->string('sale_type')->toString()) {
            $query->where('sale_type', $type);
        }
        if ($from = $request->string('date_from')->toString()) {
            $query->whereDate('sold_at', '>=', $from);
        }
        if ($to = $request->string('date_to')->toString()) {
            $query->whereDate('sold_at', '<=', $to);
        }
        if ($search = $request->string('search')->toString()) {
            $like = '%'.$search.'%';
            $query->where(fn ($q) => $q->where('sale_number', 'like', $like)->orWhereHas('patient', fn ($p) => $p->where('mrn', 'like', $like)));
        }

        $sales = $query->orderByDesc('sold_at')->orderByDesc('id')->paginate(min(max($request->integer('per_page', 25), 5), 100));

        return ApiResponse::paginated($sales, $sales);
    }

    public function show(PharmacySale $pharmacySale): JsonResponse
    {
        $pharmacySale->load(['items.medication', 'payments', 'returns.items', 'prescription.patient', 'prescription.doctor', 'patient', 'insuranceProvider', 'soldBy:id,name']);

        return ApiResponse::success($pharmacySale);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->saleRules());
        $bypass = $request->user()->hasPermission(\App\Support\Permissions::PHARMACY_MANAGE);
        $data['allow_expired'] = $bypass && ($data['allow_expired'] ?? false);
        $data['allow_negative_stock'] = $bypass && ($data['allow_negative_stock'] ?? false);

        try {
            $sale = $this->sales->createSale($data, $request->user());
        } catch (ValidationException $e) {
            return ApiResponse::error('Sale could not be completed.', $e->errors(), 422);
        }

        return ApiResponse::created($sale, 'Sale completed.');
    }

    public function returns(Request $request): JsonResponse
    {
        $query = PharmacySaleReturn::query()->with(['items.medication:id,code,name_ar,name_en', 'sale:id,sale_number']);
        if ($branchId = $request->integer('branch_id')) {
            $query->where('branch_id', $branchId);
        }
        if ($saleId = $request->integer('pharmacy_sale_id')) {
            $query->where('pharmacy_sale_id', $saleId);
        }
        $returns = $query->orderByDesc('id')->paginate(min(max($request->integer('per_page', 25), 5), 100));

        return ApiResponse::paginated($returns, $returns);
    }

    public function storeReturn(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pharmacy_sale_id' => ['required', 'integer', 'exists:pharmacy_sales,id'],
            'reason' => ['required', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.pharmacy_sale_item_id' => ['required', 'integer', 'exists:pharmacy_sale_items,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.condition' => ['nullable', 'in:good,damaged,expired'],
            'items.*.restock' => ['nullable', 'boolean'],
        ]);

        try {
            $return = $this->sales->createReturn($data, $request->user());
        } catch (ValidationException $e) {
            return ApiResponse::error('Return could not be completed.', $e->errors(), 422);
        }

        return ApiResponse::created($return, 'Sale return recorded.');
    }

    /**
     * @return array<string, mixed>
     */
    private function saleRules(): array
    {
        return [
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'warehouse_id' => ['nullable', 'integer', 'exists:pharmacy_warehouses,id'],
            'shift_id' => ['nullable', 'integer', 'exists:pharmacy_shifts,id'],
            'require_open_shift' => ['nullable', 'boolean'],
            'patient_id' => ['nullable', 'integer', 'exists:patients,id'],
            'prescription_id' => ['nullable', 'integer', 'exists:prescriptions,id'],
            'insurance_provider_id' => ['nullable', 'integer', 'exists:insurance_providers,id'],
            'coverage_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', 'max:30'],
            'payment_reference' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string'],
            'allow_expired' => ['nullable', 'boolean'],
            'allow_negative_stock' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.medication_id' => ['required', 'integer', 'exists:medications,id'],
            'items.*.prescription_item_id' => ['nullable', 'integer', 'exists:prescription_items,id'],
            'items.*.batch_id' => ['nullable', 'integer', 'exists:medication_batches,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.covered' => ['nullable', 'boolean'],
            'items.*.notes' => ['nullable', 'string'],
        ];
    }
}
