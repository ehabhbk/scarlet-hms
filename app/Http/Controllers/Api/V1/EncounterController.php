<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Encounters\Models\Encounter;
use App\Domains\Encounters\Requests\StoreClinicalNoteRequest;
use App\Domains\Encounters\Requests\StoreDiagnosisRequest;
use App\Domains\Encounters\Requests\StoreEncounterRequest;
use App\Domains\Encounters\Requests\StoreVitalsRequest;
use App\Domains\Encounters\Requests\UpdateEncounterRequest;
use App\Domains\Encounters\Services\EncounterService;
use App\Domains\Identity\Models\User;
use App\Domains\Laboratory\Models\LabOrder;
use App\Domains\Laboratory\Models\LabTest;
use App\Domains\Pharmacy\Models\Prescription;
use App\Domains\Radiology\Models\RadiologyOrder;
use App\Domains\Radiology\Models\RadiologyStudy;
use App\Domains\Reception\Models\ReceptionDepartmentSession;
use App\Domains\Reception\Models\ReceptionShift;
use App\Domains\Reception\Models\ReceptionVisit;
use App\Domains\Reception\Models\ReceptionVisitItem;
use App\Domains\Reception\Services\DoctorRequestService;
use App\Domains\Scheduling\Models\Appointment;
use App\Domains\Services\Models\Service;
use App\Domains\Settings\Models\Setting;
use App\Http\Controllers\Controller;
use App\Http\Resources\ClinicalNoteResource;
use App\Http\Resources\DiagnosisResource;
use App\Http\Resources\EncounterResource;
use App\Http\Resources\VitalSignResource;
use App\Support\Http\ApiResponse;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EncounterController extends Controller
{
    public function __construct(private readonly EncounterService $encounterService) {}

    public function index(Request $request): JsonResponse
    {
        $query = Encounter::query()
            ->with([
                'patient:id,mrn,first_name_ar,last_name_ar,first_name_en,last_name_en,date_of_birth,gender,phone,alt_phone,national_id,passport_number',
                'doctor:id,name,job_title',
                'department:id,name_ar,name_en',
                'branch:id,code,name_ar,name_en',
                'diagnoses',
            ])
            ->withCount(['vitalSigns', 'clinicalNotes']);

        if ($status = $request->string('status')->toString()) {
            $statuses = explode(',', $status);
            $query->whereIn('status', $statuses);
        }

        if ($request->boolean('open')) {
            $query->open();
        }

        if ($patientId = $request->integer('patient_id')) {
            $query->where('patient_id', $patientId);
        }

        if ($doctorId = $request->integer('doctor_id')) {
            $query->where('doctor_id', $doctorId);
        }

        if ($departmentId = $request->integer('department_id')) {
            $query->where('department_id', $departmentId);
        }

        if ($branchId = $request->integer('branch_id')) {
            $query->where('branch_id', $branchId);
        }

        if ($type = $request->string('type')->toString()) {
            $query->where('type', $type);
        }

        if ($date = $request->string('date')->toString()) {
            $query->whereDate('started_at', $date);
        }

        if ($dateFrom = $request->string('date_from')->toString()) {
            $query->whereDate('started_at', '>=', $dateFrom);
        }

        if ($dateTo = $request->string('date_to')->toString()) {
            $query->whereDate('started_at', '<=', $dateTo);
        }

        if ($search = $request->string('search')->toString()) {
            $like = '%'.$search.'%';
            $query->where(function ($q) use ($like) {
                $q->where('encounter_number', 'like', $like)
                    ->orWhereHas('patient', function ($patient) use ($like) {
                        $patient->where('mrn', 'like', $like)
                            ->orWhere('first_name_ar', 'like', $like)
                            ->orWhere('last_name_ar', 'like', $like)
                            ->orWhere('first_name_en', 'like', $like)
                            ->orWhere('last_name_en', 'like', $like);
                    });
            });
        }

        $this->scopeToViewer($query, $request->user());

        $encounters = $query
            ->orderByDesc('started_at')
            ->paginate(min(max($request->integer('per_page', 20), 5), 100))
            ->withQueryString();

        return ApiResponse::paginated($encounters, EncounterResource::collection($encounters));
    }

    /**
     * Clinical staff only see patients in their own department or patients they
     * are personally assigned to (as doctor/nurse on a requested service).
     * Administrative accounts without a clinical role or assignment see none.
     */
    private function scopeToViewer($query, ?User $user): void
    {
        if (! $user) {
            $query->whereRaw('1 = 0');

            return;
        }

        $isClinical = $user->hasRole(['doctor', 'medical_director', 'nurse']);

        $assignedPatientIds = ReceptionVisitItem::query()
            ->join('reception_visits', 'reception_visits.id', '=', 'reception_visit_items.reception_visit_id')
            ->where(function ($inner) use ($user) {
                $inner->where('reception_visit_items.doctor_id', $user->id)
                    ->orWhere('reception_visit_items.nurse_id', $user->id)
                    ->orWhereJsonContains('reception_visit_items.nurse_ids', $user->id);
            })
            ->select('reception_visits.patient_id');

        $query->where(function ($outer) use ($user, $isClinical, $assignedPatientIds) {
            $outer->where('doctor_id', $user->id)
                ->orWhere('nurse_id', $user->id)
                ->orWhereIn('patient_id', $assignedPatientIds);

            if ($isClinical && $user->department_id) {
                $outer->orWhere('department_id', $user->department_id);
            }
        });
    }

    /**
     * Doctor and nurse names currently on duty for the viewer's branch and
     * department. Read from the open reception department sessions.
     */
    public function onDuty(Request $request): JsonResponse
    {
        $user = $request->user();
        $branchId = $request->integer('branch_id') ?: (int) $user?->branch_id;
        $departmentId = $request->integer('department_id') ?: (int) $user?->department_id;

        $shift = ReceptionShift::query()
            ->where('branch_id', $branchId)
            ->where('status', ReceptionShift::STATUS_OPEN)
            ->latest('id')
            ->first();

        $sessions = $shift
            ? ReceptionDepartmentSession::query()
                ->where('branch_id', $branchId)
                ->where('reception_shift_id', $shift->id)
                ->where('status', ReceptionDepartmentSession::STATUS_OPEN)
                ->when($departmentId, fn ($query) => $query->where('department_id', $departmentId))
                ->with([
                    'doctor:id,name,username',
                    'nurse:id,name,username',
                    'department:id,name_ar,name_en',
                ])
                ->get()
            : collect();

        $doctorNames = $sessions->map(fn ($session) => $session->doctor?->name ?: $session->doctor?->username)->filter()->unique()->values();
        $nurseNames = $sessions->map(fn ($session) => $session->nurse?->name ?: $session->nurse?->username)->filter()->unique()->values();

        return ApiResponse::success([
            'shift' => $shift ? $this->shiftBrief($shift) : null,
            'doctor_names' => $doctorNames,
            'nurse_names' => $nurseNames,
            'departments' => $sessions->map(fn ($session) => [
                'session_id' => $session->id,
                'department_id' => $session->department_id,
                'department_name_ar' => $session->department?->name_ar,
                'department_name_en' => $session->department?->name_en,
                'doctor_name' => $session->doctor?->name ?: $session->doctor?->username,
                'nurse_name' => $session->nurse?->name ?: $session->nurse?->username,
            ])->values(),
        ]);
    }

    public function store(StoreEncounterRequest $request): JsonResponse
    {
        $encounter = $this->encounterService->create(
            $request->validated(),
            $request->user()
        );

        return $encounter->wasRecentlyCreated
            ? ApiResponse::created(new EncounterResource($encounter), __('encounters.started'))
            : ApiResponse::success(new EncounterResource($encounter), __('encounters.existing'));
    }

    public function show(Encounter $encounter): JsonResponse
    {
        $encounter->load([
            'patient.allergies',
            'patient.conditions',
            'patient.insurances.provider:id,code,name,coverage_percent',
            'branch',
            'department',
            'doctor',
            'appointment',
            'vitalSigns' => fn ($query) => $query->latest('recorded_at'),
            'vitalSigns.recordedBy:id,name',
            'diagnoses.diagnosedBy:id,name',
            'clinicalNotes' => fn ($query) => $query->latest('created_at'),
            'clinicalNotes.author:id,name',
        ]);

        return ApiResponse::success(new EncounterResource($encounter));
    }

    public function update(UpdateEncounterRequest $request, Encounter $encounter): JsonResponse
    {
        $encounter = $this->encounterService->update(
            $encounter,
            $request->validated(),
            $request->user()
        );

        return ApiResponse::success(
            new EncounterResource($encounter->load(['patient', 'doctor', 'department'])),
            __('encounters.updated')
        );
    }

    public function sign(Request $request, Encounter $encounter): JsonResponse
    {
        $encounter = $this->encounterService->sign($encounter, $request->user());

        return ApiResponse::success(new EncounterResource($encounter), __('encounters.signed'));
    }

    public function storeVitals(StoreVitalsRequest $request, Encounter $encounter): JsonResponse
    {
        $vitals = $this->encounterService->addVitals(
            $encounter,
            $request->validated(),
            $request->user()
        );

        return ApiResponse::created(new VitalSignResource($vitals), __('encounters.vitals_recorded'));
    }

    public function storeDiagnosis(StoreDiagnosisRequest $request, Encounter $encounter): JsonResponse
    {
        $diagnosis = $this->encounterService->addDiagnosis(
            $encounter,
            $request->validated(),
            $request->user()
        );

        return ApiResponse::created(new DiagnosisResource($diagnosis), __('encounters.diagnosis_added'));
    }

    public function storeNote(StoreClinicalNoteRequest $request, Encounter $encounter): JsonResponse
    {
        $note = $this->encounterService->addNote(
            $encounter,
            $request->validated(),
            $request->user()
        );

        return ApiResponse::created(
            new ClinicalNoteResource($note->load('author:id,name')),
            __('encounters.note_added')
        );
    }

    /**
     * All vital signs recorded for the patient across every visit. Used by the
     * encounter vitals tab to show trends between visits.
     */
    public function patientVitals(Encounter $encounter): JsonResponse
    {
        $vitals = $encounter->patient
            ? $encounter->patient->vitalSigns()
                ->with(['recordedBy:id,name', 'encounter:id,encounter_number,started_at'])
                ->orderByDesc('recorded_at')
                ->limit(100)
                ->get()
            : collect();

        $rows = $vitals->map(fn ($vital) => [
            'id' => $vital->id,
            'patient_id' => $vital->patient_id,
            'encounter_id' => $vital->encounter_id,
            'encounter_number' => $vital->encounter?->encounter_number,
            'encounter_started_at' => $vital->encounter?->started_at?->toIso8601String(),
            'temperature_c' => $vital->temperature_c,
            'heart_rate' => $vital->heart_rate,
            'respiratory_rate' => $vital->respiratory_rate,
            'systolic_bp' => $vital->systolic_bp,
            'diastolic_bp' => $vital->diastolic_bp,
            'oxygen_saturation' => $vital->oxygen_saturation,
            'weight_kg' => $vital->weight_kg,
            'height_cm' => $vital->height_cm,
            'bmi' => $vital->bmi,
            'pain_score' => $vital->pain_score,
            'notes' => $vital->notes,
            'recorded_by' => $vital->recordedBy?->name,
            'recorded_at' => $vital->recorded_at?->toIso8601String(),
        ])->values();

        return ApiResponse::success($rows);
    }

    /**
     * Chart data for the encounter tabs: laboratory orders, radiology orders
     * with their images and reports, prescriptions and appointments. Served
     * from the encounters permission so doctors and nurses can read it without
     * the department-specific permissions of each module.
     */
    public function chart(Encounter $encounter): JsonResponse
    {
        $patientId = $encounter->patient_id;

        $labOrders = LabOrder::query()
            ->where('patient_id', $patientId)
            ->with([
                'doctor:id,name',
                'branch:id,code,name_ar,name_en',
                'items.test.parameters',
                'items.values.parameter',
                'items.enteredByUser:id,name',
                'items.approvedByUser:id,name',
            ])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $radiologyOrders = RadiologyOrder::query()
            ->where('patient_id', $patientId)
            ->with(['doctor:id,name', 'reporter:id,name', 'study:id,code,name_ar,name_en,modality', 'images'])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $prescriptions = Prescription::query()
            ->where('patient_id', $patientId)
            ->with(['doctor:id,name', 'items.medication'])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $appointments = Appointment::query()
            ->where('patient_id', $patientId)
            ->with(['doctor:id,name', 'department:id,name_ar,name_en', 'creator:id,name'])
            ->orderByDesc('scheduled_at')
            ->limit(50)
            ->get()
            ->map(fn (Appointment $appointment) => [
                'id' => $appointment->id,
                'appointment_number' => $appointment->appointment_number,
                'patient_id' => $appointment->patient_id,
                'doctor_id' => $appointment->doctor_id,
                'doctor' => $appointment->doctor?->only(['id', 'name']),
                'department_id' => $appointment->department_id,
                'department' => $appointment->department?->only(['id', 'name_ar', 'name_en']),
                'scheduled_at' => $appointment->scheduled_at?->toIso8601String(),
                'scheduled_date' => $appointment->scheduled_at?->toDateString(),
                'scheduled_time' => $appointment->scheduled_at?->format('H:i'),
                'duration_minutes' => $appointment->duration_minutes,
                'type' => $appointment->type,
                'status' => $appointment->status,
                'reason' => $appointment->reason,
                'notes' => $appointment->notes,
                'created_by' => $appointment->created_by,
                'requested_by' => $appointment->creator?->name,
                'created_at' => $appointment->created_at?->toIso8601String(),
            ]);

        return ApiResponse::success([
            'lab_orders' => $labOrders,
            'radiology_orders' => $radiologyOrders,
            'prescriptions' => $prescriptions,
            'appointments' => $appointments,
        ]);
    }

    /**
     * Reception services/tests requested for this patient, with the assigned
     * doctor and nurse names. Used by the clinic page and the encounter tabs.
     */
    public function services(Request $request, Encounter $encounter): JsonResponse
    {
        $query = ReceptionVisitItem::query()
            ->whereHas('visit', fn ($query) => $query->where('patient_id', $encounter->patient_id))
            ->with([
                'doctor:id,name,username',
                'nurse:id,name,username',
                'visit:id,receipt_number,kind,patient_amount,branch_id,department_id,created_at',
            ]);

        // When the encounter page asks for the current visit, keep doctor
        // requests linked to this encounter plus reception-registered items
        // for the same patient that are not linked to another encounter.
        if ($request->boolean('current')) {
            $query->where(function ($query) use ($encounter) {
                $query->where('encounter_id', $encounter->id)
                    ->orWhereNull('encounter_id');
            });
        }

        $items = $query
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        $nurseIds = $items->flatMap(fn ($item) => $item->nurse_ids ?? [])->unique()->values();
        $nurses = $nurseIds->isNotEmpty()
            ? User::query()->whereIn('id', $nurseIds)->pluck('name', 'id')
            : collect();

        $rows = $items->map(fn ($item) => [
            'id' => $item->id,
            'visit_id' => $item->reception_visit_id,
            'receipt_number' => $item->visit?->receipt_number,
            'kind' => $item->type,
            'code' => $item->code,
            'name_ar' => $item->name_ar,
            'name_en' => $item->name_en,
            'price' => $item->price,
            'quantity' => (int) $item->quantity,
            'net_price' => $item->net_price,
            'patient_amount' => $item->patient_amount,
            'paid_amount' => $item->paid_amount,
            'requested_by' => $item->requested_by,
            'doctor_id' => $item->doctor_id,
            'doctor_name' => $item->doctor?->name ?: $item->doctor?->username,
            'nurse_id' => $item->nurse_id,
            'nurse_ids' => $item->nurse_ids ?? [],
            'nurse_names' => collect($item->nurse_ids ?? [])
                ->map(fn ($id) => $nurses[(int) $id] ?? null)
                ->filter()
                ->values(),
            'is_paid' => round((float) $item->patient_amount - (float) $item->paid_amount, 2) <= 0.01,
        ])->values();

        return ApiResponse::success($rows);
    }

    /**
     * Assign any doctor and/or nurses to a requested service, test or study.
     */
    public function assignService(Request $request, Encounter $encounter, ReceptionVisitItem $item): JsonResponse
    {
        $visit = $item->visit;
        abort_if(! $visit || (int) $visit->patient_id !== (int) $encounter->patient_id, 404);

        $data = $request->validate([
            'doctor_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'nurse_ids' => ['nullable', 'array'],
            'nurse_ids.*' => ['integer', Rule::exists('users', 'id')->where('is_active', true)],
        ]);

        $nurseIds = array_values(array_unique(array_map('intval', $data['nurse_ids'] ?? [])));
        $item->update([
            'doctor_id' => ! empty($data['doctor_id']) ? (int) $data['doctor_id'] : null,
            'nurse_ids' => $nurseIds,
            'nurse_id' => $nurseIds[0] ?? null,
        ]);

        return ApiResponse::success([
            'id' => $item->id,
            'doctor_id' => $item->doctor_id,
            'nurse_ids' => $item->nurse_ids ?? [],
        ], 'Assignment saved.');
    }

    /**
     * Doctor/nurse request for services, laboratory tests or radiology studies.
     * The request becomes an unpaid reception visit so the receptionist can
     * collect the patient share from the patient card.
     */
    public function requestItems(Request $request, Encounter $encounter, DoctorRequestService $requests): JsonResponse
    {
        abort_if($encounter->isSigned(), 422, 'This encounter is signed and cannot request new items.');

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.type' => ['required', Rule::in(['service', 'lab', 'radiology'])],
            'items.*.id' => ['required', 'integer'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:50'],
            'items.*.doctor_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'items.*.nurse_ids' => ['nullable', 'array'],
            'items.*.nurse_ids.*' => ['integer', Rule::exists('users', 'id')->where('is_active', true)],
        ]);

        $visit = $requests->create($encounter, $data['items'], $request->user());

        return ApiResponse::created(
            $visit->load(['items', 'department:id,name_ar,name_en']),
            'Request sent to reception.'
        );
    }

    /**
     * Delete a doctor-requested item that has not been paid yet. Only the user
     * who created the request can delete it.
     */
    public function deleteRequest(Request $request, Encounter $encounter, ReceptionVisitItem $item): JsonResponse
    {
        $visit = $item->visit;
        abort_if(! $visit || (int) $visit->patient_id !== (int) $encounter->patient_id, 404);

        $isOwner = (int) ($item->requested_by ?? 0) === (int) $request->user()->id;
        abort_unless($isOwner, 403, 'You can only delete requests you created.');

        abort_if((float) $item->paid_amount > 0.009, 422, 'A paid request cannot be deleted.');

        DB::transaction(function () use ($item, $visit) {
            if ($item->type === ReceptionVisitItem::TYPE_LAB && $item->reference_id) {
                LabOrder::query()->whereKey($item->reference_id)->delete();
            }
            if ($item->type === ReceptionVisitItem::TYPE_RADIOLOGY && $item->reference_id) {
                RadiologyOrder::query()->whereKey($item->reference_id)->delete();
            }

            $item->delete();

            $remaining = $visit->items()->count();
            if ($remaining === 0) {
                $visit->delete();
            } else {
                $gross = round((float) $visit->items()->sum(DB::raw('price * quantity')), 2);
                $visit->update([
                    'service_price' => $gross,
                    'amount' => $gross,
                    'patient_amount' => $gross,
                ]);
            }
        });

        return ApiResponse::success(null, 'Request deleted.');
    }

    /**
     * Catalog data for the doctor request modals: active services, lab tests
     * and radiology studies with their prices.
     */
    public function catalogs(): JsonResponse
    {
        return ApiResponse::success([
            'services' => Service::query()
                ->where('is_active', true)
                ->orderBy('name_ar')
                ->get(['id', 'code', 'name_ar', 'name_en', 'category', 'price', 'revenue_account_id']),
            'lab_tests' => LabTest::query()
                ->where('is_active', true)
                ->orderBy('name_ar')
                ->get(['id', 'code', 'name_ar', 'name_en', 'category', 'unit', 'price']),
            'radiology_studies' => RadiologyStudy::query()
                ->where('is_active', true)
                ->orderBy('name_ar')
                ->get(['id', 'code', 'name_ar', 'name_en', 'modality', 'price']),
        ]);
    }

    /**
     * Issue the full patient medical file as a PDF containing every tab of the
     * encounter: patient data, visits, history, examination, vitals, diagnoses,
     * notes, laboratory, services, radiology, treatments and appointments.
     */
    public function medicalFile(Encounter $encounter): Response
    {
        $encounter->load([
            'patient.allergies',
            'patient.conditions',
            'patient.insurances.provider:id,code,name',
            'branch',
            'department',
            'doctor:id,name,job_title',
            'nurse:id,name,job_title',
            'vitalSigns' => fn ($query) => $query->latest('recorded_at'),
            'vitalSigns.recordedBy:id,name',
            'diagnoses.diagnosedBy:id,name',
            'clinicalNotes.author:id,name',
        ]);

        $patientId = $encounter->patient_id;

        $previousEncounters = Encounter::query()
            ->where('patient_id', $patientId)
            ->where('id', '!=', $encounter->id)
            ->with(['department:id,name_ar,name_en', 'doctor:id,name'])
            ->orderByDesc('started_at')
            ->limit(15)
            ->get();

        $patientVitals = $encounter->patient
            ? $encounter->patient->vitalSigns()
                ->with(['recordedBy:id,name', 'encounter:id,encounter_number'])
                ->orderByDesc('recorded_at')
                ->limit(50)
                ->get()
            : collect();

        $labOrders = LabOrder::query()
            ->where('patient_id', $patientId)
            ->where('encounter_id', $encounter->id)
            ->with(['items.test', 'doctor:id,name'])
            ->orderByDesc('id')
            ->get();

        $radiologyOrders = RadiologyOrder::query()
            ->where('patient_id', $patientId)
            ->where('encounter_id', $encounter->id)
            ->with(['images', 'study', 'doctor:id,name', 'reporter:id,name'])
            ->orderByDesc('id')
            ->get();

        $prescriptions = Prescription::query()
            ->where('patient_id', $patientId)
            ->where('encounter_id', $encounter->id)
            ->with(['items.medication', 'doctor:id,name'])
            ->orderByDesc('id')
            ->get();

        $appointments = Appointment::query()
            ->where('patient_id', $patientId)
            ->with(['doctor:id,name', 'department:id,name_ar,name_en'])
            ->orderByDesc('scheduled_at')
            ->limit(20)
            ->get();

        $visits = ReceptionVisit::query()
            ->where('patient_id', $patientId)
            ->with(['items.doctor:id,name'])
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        $settings = Setting::query()
            ->get(['key', 'value'])
            ->mapWithKeys(fn (Setting $setting) => [
                $setting->key => $setting->value['value'] ?? null,
            ])
            ->all();

        $logo = trim((string) ($settings['hospital_logo_url'] ?? ''));
        if ($logo !== '' && ! preg_match('#^(https?:)?//#i', $logo) && ! str_starts_with($logo, 'data:')) {
            $candidate = public_path(ltrim($logo, '/'));
            if (is_file($candidate)) {
                $logo = $candidate;
            }
        }

        $html = view('encounters.medical-file', [
            'encounter' => $encounter,
            'patient' => $encounter->patient,
            'previousEncounters' => $previousEncounters,
            'patientVitals' => $patientVitals,
            'labOrders' => $labOrders,
            'radiologyOrders' => $radiologyOrders,
            'prescriptions' => $prescriptions,
            'appointments' => $appointments,
            'visits' => $visits,
            'settings' => $settings,
            'logo' => $logo,
        ])->render();

        $tempDir = storage_path('app/mpdf');
        if (! is_dir($tempDir)) {
            @mkdir($tempDir, 0777, true);
        }

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'tempDir' => $tempDir,
            'default_font' => 'dejavusans',
            'default_font_size' => 10,
        ]);
        $mpdf->autoScriptToLang = true;
        $mpdf->autoLangToFont = true;
        $mpdf->SetDirectionality('rtl');
        $mpdf->WriteHTML($html);

        $filename = 'medical-file-'.$encounter->encounter_number.'.pdf';

        return response($mpdf->Output($filename, Destination::STRING_RETURN), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function shiftBrief(ReceptionShift $shift): array
    {
        $shift->loadMissing(['opener:id,name,username']);

        return [
            'id' => $shift->id,
            'shift_number' => $shift->shift_number,
            'branch_id' => $shift->branch_id,
            'shift_date' => $shift->shift_date?->toDateString(),
            'status' => $shift->status,
            'opened_at' => $shift->opened_at?->toIso8601String(),
            'opened_by_name' => $shift->opener?->name ?: $shift->opener?->username,
            'opening_balance' => $shift->opening_balance,
        ];
    }
}
