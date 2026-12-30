<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Pharmacy\Models\Prescription;
use App\Domains\Pharmacy\Services\PharmacySalesService;
use App\Http\Controllers\Controller;
use App\Support\Audit\AuditLogger;
use App\Support\Http\ApiResponse;
use App\Support\Sequences\SequenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PrescriptionController extends Controller
{
    public function __construct(
        private readonly SequenceService $sequences,
        private readonly PharmacySalesService $sales,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Prescription::query()
            ->with(['patient:id,mrn,first_name_ar,last_name_ar,first_name_en,last_name_en', 'doctor:id,name', 'branch:id,name_ar,name_en', 'insuranceProvider:id,name', 'items.medication']);

        if ($status = $request->string('status')->toString()) {
            $query->where('status', $status);
        }

        if ($patientId = $request->integer('patient_id')) {
            $query->where('patient_id', $patientId);
        }

        if ($branchId = $request->integer('branch_id')) {
            $query->where('branch_id', $branchId);
        }

        if ($search = $request->string('search')->toString()) {
            $like = '%'.$search.'%';
            $query->where(function ($q) use ($like) {
                $q->where('prescription_number', 'like', $like)
                    ->orWhereHas('patient', fn ($p) => $p->where('mrn', 'like', $like)
                        ->orWhere('first_name_ar', 'like', $like)->orWhere('last_name_ar', 'like', $like)
                        ->orWhere('first_name_en', 'like', $like)->orWhere('last_name_en', 'like', $like));
            });
        }

        $prescriptions = $query->orderByDesc('created_at')->paginate(min(max($request->integer('per_page', 20), 5), 100));

        return ApiResponse::paginated($prescriptions, $prescriptions);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'patient_id' => ['required', 'integer', 'exists:patients,id'],
            'encounter_id' => ['nullable', 'integer', 'exists:encounters,id'],
            'appointment_id' => ['nullable', 'integer', 'exists:appointments,id'],
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'doctor_id' => ['nullable', 'integer', 'exists:users,id'],
            'insurance_provider_id' => ['nullable', 'integer', 'exists:insurance_providers,id'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.medication_id' => ['required', 'integer', 'exists:medications,id'],
            'items.*.dosage' => ['nullable', 'string', 'max:60'],
            'items.*.frequency' => ['nullable', 'string', 'max:60'],
            'items.*.duration' => ['nullable', 'string', 'max:60'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.instructions' => ['nullable', 'string'],
        ]);

        $prescription = DB::transaction(function () use ($data, $request) {
            $prescription = Prescription::create([
                'prescription_number' => $this->sequences->next('prescription', 'PRX', 6),
                'patient_id' => $data['patient_id'],
                'encounter_id' => $data['encounter_id'] ?? null,
                'appointment_id' => $data['appointment_id'] ?? null,
                'branch_id' => $data['branch_id'],
                'doctor_id' => $data['doctor_id'] ?? $request->user()->id,
                'insurance_provider_id' => $data['insurance_provider_id'] ?? null,
                'status' => Prescription::STATUS_PENDING,
                'source' => 'clinic',
                'sent_to_pharmacy_at' => now(),
                'notes' => $data['notes'] ?? null,
                'prescribed_at' => now(),
            ]);

            foreach ($data['items'] as $item) {
                $prescription->items()->create($item);
            }

            return $prescription;
        });

        $prescription->load(['patient', 'doctor', 'branch', 'items.medication']);
        $this->audit->log('pharmacy.prescription.created', $prescription, [], $prescription->getAttributes(), 'Prescription '.$prescription->prescription_number);

        return ApiResponse::created($prescription, 'Prescription created.');
    }

    public function show(Prescription $prescription): JsonResponse
    {
        $prescription->load(['patient', 'doctor', 'branch', 'encounter', 'insuranceProvider', 'items.medication', 'dispenses.medication', 'dispenses.dispenser', 'sales']);

        return ApiResponse::success($prescription);
    }

    /**
     * Backward-compatible dispense endpoint now backed by the batch/FEFO-aware
     * sales service with partial dispense support and double-dispense guards.
     */
    public function dispense(Request $request, Prescription $prescription): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.prescription_item_id' => ['required', 'integer', 'exists:prescription_items,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.batch_id' => ['nullable', 'integer', 'exists:medication_batches,id'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.covered' => ['nullable', 'boolean'],
            'shift_id' => ['nullable', 'integer', 'exists:pharmacy_shifts,id'],
            'warehouse_id' => ['nullable', 'integer', 'exists:pharmacy_warehouses,id'],
            'insurance_provider_id' => ['nullable', 'integer', 'exists:insurance_providers,id'],
            'coverage_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', 'max:30'],
            'payment_reference' => ['nullable', 'string', 'max:80'],
            'dispense_notes' => ['nullable', 'string'],
            'allow_expired' => ['nullable', 'boolean'],
            'allow_negative_stock' => ['nullable', 'boolean'],
            'require_open_shift' => ['nullable', 'boolean'],
        ]);

        $bypass = $request->user()->hasPermission(\App\Support\Permissions::PHARMACY_MANAGE);
        $payload = array_merge($data, [
            'prescription_id' => $prescription->id,
            'patient_id' => $prescription->patient_id,
            'doctor_id' => $prescription->doctor_id,
            'branch_id' => $prescription->branch_id,
            'allow_expired' => $bypass && ($data['allow_expired'] ?? false),
            'allow_negative_stock' => $bypass && ($data['allow_negative_stock'] ?? false),
            'require_open_shift' => $data['require_open_shift'] ?? false,
        ]);

        try {
            $sale = $this->sales->createSale($payload, $request->user(), (bool) $payload['require_open_shift']);
        } catch (ValidationException $e) {
            return ApiResponse::error('Dispense failed.', $e->errors(), 422);
        }

        $prescription->refresh()->load(['patient', 'items.medication', 'dispenses.medication', 'sales']);

        return ApiResponse::success([
            'prescription' => $prescription,
            'sale' => $sale,
        ], 'Prescription dispensed.');
    }

    public function cancel(Prescription $prescription): JsonResponse
    {
        if ($prescription->status === Prescription::STATUS_DISPENSED || $prescription->dispenses()->exists()) {
            return ApiResponse::error('Cannot cancel a dispensed prescription.', 422);
        }

        $prescription->update(['status' => Prescription::STATUS_CANCELLED]);
        $this->audit->log('pharmacy.prescription.cancelled', $prescription, [], ['status' => Prescription::STATUS_CANCELLED], 'Prescription cancelled');

        return ApiResponse::success($prescription, 'Prescription cancelled.');
    }
}
