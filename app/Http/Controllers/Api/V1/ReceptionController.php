<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\PaymentMethod;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\InvoiceItem;
use App\Domains\Billing\Models\Payment;
use App\Domains\Encounters\Models\Encounter;
use App\Domains\Encounters\Services\EncounterService;
use App\Domains\Identity\Models\Branch;
use App\Domains\Identity\Models\Department;
use App\Domains\Identity\Models\User;
use App\Domains\Insurance\Models\InsuranceClaim;
use App\Domains\Insurance\Models\InsuranceProvider;
use App\Domains\Insurance\Models\InsuranceProviderClass;
use App\Domains\Insurance\Models\PatientInsurance;
use App\Domains\Laboratory\Models\LabOrder;
use App\Domains\Laboratory\Models\LabOrderItem;
use App\Domains\Laboratory\Models\LabTest;
use App\Domains\Patients\Models\Patient;
use App\Domains\Patients\Services\PatientService;
use App\Domains\Radiology\Models\RadiologyOrder;
use App\Domains\Radiology\Models\RadiologyStudy;
use App\Domains\Reception\Models\ReceptionDepartmentSession;
use App\Domains\Reception\Models\ReceptionShift;
use App\Domains\Reception\Models\ReceptionVisit;
use App\Domains\Reception\Models\ReceptionVisitItem;
use App\Domains\Reception\Models\StaffEntitlementPayment;
use App\Domains\Scheduling\Models\QueueTicket;
use App\Domains\Scheduling\Services\QueueService;
use App\Domains\Services\Models\Service;
use App\Domains\Settings\Models\Setting;
use App\Events\QueueUpdated;
use App\Http\Controllers\Controller;
use App\Support\Http\ApiResponse;
use App\Support\Permissions;
use App\Support\Sequences\SequenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReceptionController extends Controller
{
    public function __construct(
        private readonly SequenceService $sequences,
        private readonly PatientService $patients,
        private readonly EncounterService $encounters,
        private readonly QueueService $queues,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = ReceptionVisit::query()->with('queueTicket:id,status,number,prefix,queue_date,branch_id,department_id');

        $viewer = $request->user();
        if ($viewer && ! $viewer->hasPermission(Permissions::RECEPTION_DEPARTMENTS_OVERRIDE)) {
            $query->whereHas('departmentSession', fn ($session) => $session->where('opened_by', $viewer->id));
        }

        if ($request->filled('date')) {
            $query->whereDate('queue_date', $request->input('date'));
        }
        if ($departmentId = $request->integer('department_id')) {
            $query->where('department_id', $departmentId);
        }
        if ($patientId = $request->integer('patient_id')) {
            $query->where('patient_id', $patientId);
        }
        if ($shiftId = $request->integer('shift_id')) {
            $query->where('reception_shift_id', $shiftId);
        }
        if ($search = trim((string) $request->input('search'))) {
            $like = '%'.$search.'%';
            $query->where(function ($query) use ($like) {
                $query->where('receipt_number', 'like', $like)
                    ->orWhere('registration_number', 'like', $like)
                    ->orWhere('service_name_ar', 'like', $like)
                    ->orWhereHas('patient', fn ($q) => $q->search($like));
            });
        }

        $paginator = $query
            ->orderByDesc('id')
            ->paginate(min(max($request->integer('per_page', 15), 1), 100));

        $items = $paginator->getCollection()
            ->map(fn (ReceptionVisit $visit) => $this->receiptPayload($visit))
            ->values()
            ->all();

        return ApiResponse::paginated($paginator, $items);
    }

    /*
    |--------------------------------------------------------------------------
    | Shifts
    |--------------------------------------------------------------------------
    */

    public function shifts(Request $request): JsonResponse
    {
        $branchId = $this->branchId($request);

        $shifts = ReceptionShift::query()
            ->where('branch_id', $branchId)
            ->orderByDesc('id')
            ->paginate(min(max($request->integer('per_page', 20), 5), 100));

        $items = $shifts->getCollection()
            ->map(fn (ReceptionShift $shift) => $this->shiftBrief($shift))
            ->values()
            ->all();

        return ApiResponse::paginated($shifts, $items);
    }

    public function currentShift(Request $request): JsonResponse
    {
        $shift = $this->currentOpenShift($this->branchId($request));

        return ApiResponse::success(
            $shift ? $this->shiftSummary($shift, $request->user(), $request->boolean('mine')) : null
        );
    }

    public function shiftShow(Request $request, ReceptionShift $shift): JsonResponse
    {
        abort_if($shift->branch_id !== $this->branchId($request), 404);

        return ApiResponse::success($this->shiftSummary($shift, $request->user(), $request->boolean('mine')));
    }

    public function openShift(Request $request): JsonResponse
    {
        abort_unless($request->user()?->hasPermission(Permissions::RECEPTION_SHIFT_MANAGE), 403, 'You cannot open a reception shift.');

        $data = $request->validate([
            'opening_balance' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $branchId = $this->branchId($request);
        abort_if($this->currentOpenShift($branchId), 422, 'A reception shift is already open.');

        $shift = ReceptionShift::create([
            'shift_number' => $this->sequences->next('reception_shift', 'SH', 6),
            'branch_id' => $branchId,
            'shift_date' => today()->toDateString(),
            'opened_by' => $request->user()->id,
            'opened_at' => now(),
            'opening_balance' => round((float) ($data['opening_balance'] ?? 0), 2),
            'status' => ReceptionShift::STATUS_OPEN,
            'notes' => $data['notes'] ?? null,
        ]);

        return ApiResponse::created($this->shiftSummary($shift->fresh()), 'Reception shift opened.');
    }

    public function closeShift(Request $request, ReceptionShift $shift): JsonResponse
    {
        abort_unless($request->user()?->hasPermission(Permissions::RECEPTION_SHIFT_MANAGE), 403, 'You cannot close a reception shift.');
        abort_if($shift->branch_id !== $this->branchId($request), 404);
        abort_if($shift->status !== ReceptionShift::STATUS_OPEN, 422, 'This shift is already closed.');

        $openDepartments = $shift->departmentSessions()
            ->where('status', ReceptionDepartmentSession::STATUS_OPEN)
            ->with('department:id,name_ar,name_en')
            ->get();

        abort_if(
            $openDepartments->isNotEmpty(),
            422,
            'Close all open departments before closing the shift: '.$openDepartments->map(fn ($session) => $session->department?->name_ar)->filter()->join('، ').'.'
        );

        $shift->update([
            'status' => ReceptionShift::STATUS_CLOSED,
            'closed_by' => $request->user()->id,
            'closed_at' => now(),
        ]);

        return ApiResponse::success($this->shiftSummary($shift->fresh()), 'Reception shift closed.');
    }

    public function callQueueTicket(Request $request, ReceptionVisit $receptionVisit): JsonResponse
    {
        $user = $request->user();
        abort_unless(
            $user && ($user->hasPermission(Permissions::RECEPTION_MANAGE) || $user->hasPermission(Permissions::PAYMENTS_COLLECT) || $user->hasPermission('queues.manage')),
            403,
            'You cannot call patients for this department.'
        );
        abort_if($receptionVisit->branch_id !== $this->branchId($request), 404);

        $ticket = $receptionVisit->queueTicket;
        abort_if(! $ticket, 422, 'This patient does not have an active queue ticket.');
        abort_if(
            ! in_array($ticket->status, [QueueTicket::STATUS_WAITING, QueueTicket::STATUS_SKIPPED, QueueTicket::STATUS_NO_SHOW], true),
            422,
            'This patient has already been called.'
        );

        $ticket = $this->queues->call($ticket, $user);

        return ApiResponse::success([
            'id' => $ticket->id,
            'display_number' => $ticket->displayNumber(),
            'status' => $ticket->status,
        ], 'Patient called to the waiting screen.');
    }

    /*
    |--------------------------------------------------------------------------
    | Daily department sessions
    |--------------------------------------------------------------------------
    */

    public function departments(Request $request): JsonResponse
    {
        $branchId = $this->branchId($request);
        $date = $request->date('date')?->toDateString() ?: today()->toDateString();

        $user = $request->user();
        $canOverride = $user?->hasPermission(\App\Support\Permissions::RECEPTION_DEPARTMENTS_OVERRIDE);

        $sessions = ReceptionDepartmentSession::query()
            ->where('branch_id', $branchId)
            ->whereDate('session_date', $date)
            ->where('status', ReceptionDepartmentSession::STATUS_OPEN)
            ->with(['opener:id,name,username', 'doctor:id,name,username', 'nurse:id,name,username'])
            ->get()
            ->keyBy('department_id');

        $departments = Department::query()
            ->where('is_active', true)
            ->where(function ($query) use ($branchId) {
                $query->where('branch_id', $branchId)->orWhereNull('branch_id');
            })
            ->orderBy('sort_order')
            ->orderBy('name_ar')
            ->get()
            ->map(function (Department $department) use ($sessions, $user, $canOverride) {
                $session = $sessions->get($department->id);
                $isOwn = $session && $user && $session->opened_by === $user->id;
                $isOpenForUser = $session && ($canOverride || $isOwn);

                return [
                    'id' => $department->id,
                    'code' => $department->code,
                    'name_ar' => $department->name_ar,
                    'name_en' => $department->name_en,
                    'name' => app()->getLocale() === 'ar' ? $department->name_ar : ($department->name_en ?: $department->name_ar),
                    'is_active' => true,
                    'is_open' => (bool) $isOpenForUser,
                    'is_open_by_other' => (bool) ($session && ! $isOpenForUser),
                    'opened_by_user_id' => $session?->opened_by,
                    'session_id' => $session?->id,
                    'doctor_id' => $session?->doctor_id,
                    'doctor_name' => $session?->doctor?->name ?: $session?->doctor?->username,
                    'nurse_id' => $session?->nurse_id,
                    'nurse_name' => $session?->nurse?->name ?: $session?->nurse?->username,
                    'opened_by_name' => $session?->opener?->name ?: $session?->opener?->username,
                    'opened_at' => $session?->opened_at?->toIso8601String(),
                ];
            });

        return ApiResponse::success($departments->values()->all());
    }

    public function openDepartment(Request $request, Department $department): JsonResponse
    {
        $branchId = $this->branchId($request);
        abort_if($department->branch_id && $department->branch_id !== $branchId, 404);
        abort_unless($department->is_active, 422, 'This department is not active.');

        $data = $request->validate([
            'doctor_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'nurse_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
        ]);

        $shift = $this->currentOpenShift($branchId);
        abort_if(! $shift, 422, 'Open a reception shift before opening a department.');

        $sessionDate = $this->shiftDate($shift);

        abort_if(
            ReceptionDepartmentSession::query()
                ->where('branch_id', $branchId)
                ->where('department_id', $department->id)
                ->whereDate('session_date', $sessionDate)
                ->where('status', ReceptionDepartmentSession::STATUS_OPEN)
                ->exists(),
            422,
            'This department is already open.'
        );

        $session = ReceptionDepartmentSession::create([
            'reception_shift_id' => $shift->id,
            'branch_id' => $branchId,
            'department_id' => $department->id,
            'session_date' => $sessionDate,
            'opened_by' => $request->user()->id,
            'opened_at' => now(),
            'doctor_id' => ! empty($data['doctor_id']) ? (int) $data['doctor_id'] : null,
            'nurse_id' => ! empty($data['nurse_id']) ? (int) $data['nurse_id'] : null,
            'status' => ReceptionDepartmentSession::STATUS_OPEN,
        ]);

        return ApiResponse::created($session->load(['department:id,name_ar,name_en', 'opener:id,name,username']), 'Department opened.');
    }

    public function updateDepartmentDoctor(Request $request, Department $department): JsonResponse
    {
        $branchId = $this->branchId($request);
        abort_if($department->branch_id && $department->branch_id !== $branchId, 404);

        $shift = $this->currentOpenShift($branchId);
        abort_if(! $shift, 422, 'Open a reception shift before updating a department.');

        $session = $this->requireOpenDepartmentSession($branchId, (int) $department->id, $shift, $request->user());

        $data = $request->validate([
            'doctor_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'nurse_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
        ]);

        $session->update([
            'doctor_id' => array_key_exists('doctor_id', $data)
                ? (! empty($data['doctor_id']) ? (int) $data['doctor_id'] : null)
                : $session->doctor_id,
            'nurse_id' => array_key_exists('nurse_id', $data)
                ? (! empty($data['nurse_id']) ? (int) $data['nurse_id'] : null)
                : $session->nurse_id,
        ]);

        return ApiResponse::success(
            $session->fresh(['department:id,name_ar,name_en', 'opener:id,name,username', 'doctor:id,name,username', 'nurse:id,name,username']),
            'Default staff updated.'
        );
    }

    public function closeDepartment(Request $request, Department $department): JsonResponse
    {
        $branchId = $this->branchId($request);
        $shift = $this->currentOpenShift($branchId);
        abort_if(! $shift, 422, 'Open a reception shift before closing a department.');

        $session = ReceptionDepartmentSession::query()
            ->where('branch_id', $branchId)
            ->where('reception_shift_id', $shift->id)
            ->where('department_id', $department->id)
            ->whereDate('session_date', $this->shiftDate($shift))
            ->where('status', ReceptionDepartmentSession::STATUS_OPEN)
            ->latest('id')
            ->firstOrFail();

        $user = $request->user();
        if ($session->opened_by !== $user->id && ! $user->hasPermission(\App\Support\Permissions::RECEPTION_DEPARTMENTS_OVERRIDE)) {
            abort(403, 'This department is open by another user.');
        }

        $session->update([
            'status' => ReceptionDepartmentSession::STATUS_CLOSED,
            'closed_by' => $user->id,
            'closed_at' => now(),
        ]);

        return ApiResponse::success($session->load(['department:id,name_ar,name_en', 'opener:id,name,username']), 'Department closed.');
    }

    /**
     * Send a staff entitlement payout for a reception shift. The amount is
     * validated against the staff due calculated from the shift's assigned
     * services, then recorded with one or more payment methods.
     */
    public function sendEntitlement(Request $request, ReceptionShift $shift): JsonResponse
    {
        $branchId = $this->branchId($request);
        abort_if($shift->branch_id !== $branchId, 404);

        $user = $request->user();
        abort_unless(
            $user?->hasAnyPermission([Permissions::RECEPTION_MANAGE, Permissions::PAYMENTS_COLLECT, Permissions::RECEPTION_DEPARTMENTS_OVERRIDE]) ?? false,
            403,
            'You cannot send staff entitlements.'
        );

        $data = $request->validate([
            'staff_id' => ['required', 'integer', 'exists:users,id'],
            'methods' => ['nullable', 'array', 'min:1'],
            'methods.*.method' => ['required', 'string', Rule::exists(PaymentMethod::class, 'code')],
            'methods.*.amount' => ['required', 'numeric', 'min:0'],
        ]);

        $staffId = (int) $data['staff_id'];
        $methods = collect($data['methods'] ?? []);
        $amount = round((float) $methods->sum('amount'), 2);
        abort_if($amount <= 0, 422, 'The entitlement amount must be greater than zero.');

        $due = $this->staffShiftEntitlement($branchId, $shift, $staffId);
        abort_if($amount > round($due, 2) + 0.001, 422, 'The entitlement amount exceeds the staff due for this shift.');

        $sent = collect();
        foreach ($methods as $method) {
            $methodAmount = round((float) $method['amount'], 2);
            if ($methodAmount <= 0) {
                continue;
            }

            $sent->push(StaffEntitlementPayment::query()->create([
                'shift_id' => $shift->id,
                'staff_id' => $staffId,
                'amount' => $methodAmount,
                'method' => $method['method'],
                'paid_at' => now(),
                'sent_by' => $user->id,
                'notes' => 'Entitlement payout',
            ]));
        }

        abort_if($sent->isEmpty(), 422, 'No valid entitlement payment methods were provided.');

        return ApiResponse::success([
            'sent' => $sent->values()->all(),
            'staff_id' => $staffId,
            'amount' => $amount,
            'due' => $due,
        ], 'Entitlement sent.');
    }

    /**
     * Doctors and nurses that can be assigned to reception services.
     */
    public function staff(Request $request): JsonResponse
    {
        $departmentId = $request->integer('department_id') ?: null;

        $staff = User::query()
            ->active()
            ->whereHas('roles', fn ($query) => $query->whereIn('name', ['doctor', 'medical_director', 'nurse']))
            ->when($departmentId, fn ($query) => $query->where('department_id', $departmentId))
            ->with([
                'roles:id,name,name_ar,name_en',
                'department:id,name_ar,name_en',
                'salaryAccount:id,code,name_ar,name_en',
            ])
            ->orderBy('name')
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'job_title' => $user->job_title,
                'staff_type' => $user->staff_type,
                'specialty' => $user->specialty,
                'salary_mode' => $user->salary_mode,
                'salary_account_id' => $user->salary_account_id,
                'salary_account' => $user->salaryAccount?->only(['id', 'code', 'name_ar', 'name_en']),
                'department_id' => $user->department_id,
                'department' => $user->department ? [
                    'id' => $user->department->id,
                    'name_ar' => $user->department->name_ar,
                    'name_en' => $user->department->name_en,
                ] : null,
                'is_online' => $user->tokens()->where('last_used_at', '>=', now()->subMinutes(5))->exists(),
                'roles' => $user->roles->map(fn ($role) => [
                    'id' => $role->id,
                    'name' => $role->name,
                    'name_ar' => $role->name_ar,
                    'name_en' => $role->name_en,
                ])->values()->all(),
            ])
            ->values()
            ->all();

        return ApiResponse::success($staff);
    }

    /*
    |--------------------------------------------------------------------------
    | Reception visits
    |--------------------------------------------------------------------------
    */

    /**
     * Register a patient inside an open department. A service/payment is optional:
     * the receptionist can charge services and tests afterwards from the patient row.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'patient_id' => ['nullable', 'integer', 'exists:patients,id'],
            'name' => ['required_without:patient_id', 'string', 'max:200'],
            'phone' => ['required_without:patient_id', 'string', 'max:30'],
            'gender' => ['required_without:patient_id', 'string', Rule::in(['male', 'female', 'other'])],
            'age' => ['required_without:patient_id', 'integer', 'min:0', 'max:120'],
            'address' => ['required_without:patient_id', 'string', 'max:255'],
            'insurance_provider_id' => ['nullable', 'integer', Rule::exists('insurance_providers', 'id')->where('is_active', true)],
            'policy_number' => ['nullable', 'string', 'max:60'],
            'guarantor_name' => ['nullable', 'string', 'max:255'],
            'insurance_relation_type' => ['nullable', 'string', 'max:120'],
            'insurance_subsidiary_id' => ['nullable', 'integer', 'exists:insurance_subsidiaries,id'],
            'insurance_class_id' => ['nullable', 'integer', 'exists:insurance_provider_classes,id'],
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'service_id' => ['nullable', 'integer', Rule::exists('services', 'id')->where('is_active', true)],
            'doctor_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'nurse_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'nurse_ids' => ['nullable', 'array'],
            'nurse_ids.*' => ['integer', Rule::exists('users', 'id')->where('is_active', true)],
            'payment_method_id' => ['nullable', 'integer', Rule::exists('payment_methods', 'id')->where('is_active', true)],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $actor = $request->user();
        $branchId = $this->branchId($request);
        $shift = $this->currentOpenShift($branchId);
        abort_if(! $shift, 422, 'Open a reception shift before registering patients.');

        $department = Department::query()->findOrFail($data['department_id']);
        $session = $this->requireOpenDepartmentSession($branchId, (int) $department->id, $shift, $request->user());
        $service = ! empty($data['service_id']) ? Service::query()->findOrFail($data['service_id']) : null;
        $paymentMethod = ! empty($data['payment_method_id'])
            ? $this->resolvePaymentMethod((int) $data['payment_method_id'])
            : null;
        $revenueAccount = $service ? $this->revenueAccountForService($service) : null;

        $patient = ! empty($data['patient_id'])
            ? Patient::query()->findOrFail($data['patient_id'])
            : null;
        $provider = $this->resolveInsuranceProvider($data['insurance_provider_id'] ?? null, $patient);
        $relationType = $data['insurance_relation_type'] ?? $this->activeInsuranceRelationType($patient, $provider?->id);
        $classId = ! empty($data['insurance_class_id'])
            ? (int) $data['insurance_class_id']
            : $this->activeInsuranceClassId($patient, $provider?->id);

        $gross = $service ? round((float) $service->price, 2) : 0;
        [$patientAmount, $companyAmount] = $this->insuranceSplit($provider, $gross, 'service', $relationType, $classId);

        if ($patientAmount > 0 && ! $paymentMethod) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['A payment method is required for the patient share.'],
            ]);
        }

        $queueDate = $this->shiftDate($shift);
        $receiptNumber = $this->sequences->next('reception_receipt', 'RC', 6);
        $registrationNumber = $this->sequences->nextNumber('reception_registration', '', 1);

        $visit = DB::transaction(function () use (
            $data, $actor, $branchId, $shift, $session, $department, $service, $paymentMethod,
            $revenueAccount, $provider, $gross, $patientAmount, $companyAmount,
            $queueDate, $receiptNumber, $registrationNumber, $relationType, $classId
        ) {
            $patient = ! empty($data['patient_id'])
                ? Patient::query()->findOrFail($data['patient_id'])
                : $this->registerPatient($data, $actor, $branchId, $provider);

            if ($provider) {
                $this->syncPatientInsurance(
                    $patient,
                    $provider,
                    $data['policy_number'] ?? null,
                    $data['guarantor_name'] ?? null,
                    $relationType,
                    ! empty($data['insurance_subsidiary_id']) ? (int) $data['insurance_subsidiary_id'] : null,
                    $classId,
                );
            }

            $queueNumber = $this->sequences->nextNumber(
                'reception_queue:'.$shift->id.':'.$department->id,
                '',
                1
            );

            $queueTicket = QueueTicket::create([
                'queue_date' => $queueDate,
                'branch_id' => $branchId,
                'department_id' => $department->id,
                'reception_shift_id' => $shift->id,
                'patient_id' => $patient->id,
                'number' => $queueNumber,
                'prefix' => '',
                'status' => QueueTicket::STATUS_WAITING,
                'priority' => QueueTicket::PRIORITY_NORMAL,
                'created_by' => $actor->id,
            ]);

            $invoice = null;
            $payment = null;
            $claim = null;

            if ($gross > 0 && $revenueAccount) {
                $invoice = Invoice::create([
                    'invoice_number' => $this->sequences->next('invoice', 'INV', 6),
                    'patient_id' => $patient->id,
                    'branch_id' => $branchId,
                    'department_id' => $department->id,
                    'status' => $companyAmount > 0 ? Invoice::STATUS_PARTIAL : Invoice::STATUS_PAID,
                    'subtotal' => $gross,
                    'discount' => 0,
                    'tax' => 0,
                    'total' => $gross,
                    'paid' => $patientAmount,
                    'balance' => $companyAmount,
                    'currency' => config('scarlet.currency', 'SDG'),
                    'issued_at' => now(),
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $actor->id,
                ]);

                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'description' => $service->name_ar,
                    'code' => $service->code,
                    'unit_price' => $gross,
                    'quantity' => 1,
                    'total' => $gross,
                ]);

                if ($patientAmount > 0 && $paymentMethod) {
                    $payment = Payment::create([
                        'invoice_id' => $invoice->id,
                        'payment_number' => $this->sequences->next('payment', 'PAY', 6),
                        'method' => $paymentMethod->code,
                        'amount' => $patientAmount,
                        'reference' => $receiptNumber,
                        'paid_at' => now(),
                        'collected_by' => $actor->id,
                        'notes' => 'Reception visit',
                    ]);
                }

                $claim = $this->createClaim($patient, $provider, $invoice, $companyAmount, $actor);
            }

            $visit = ReceptionVisit::create([
                'receipt_number' => $receiptNumber,
                'registration_number' => $registrationNumber,
                'kind' => $service ? ReceptionVisit::KIND_SERVICE : ReceptionVisit::KIND_REGISTRATION,
                'parent_visit_id' => null,
                'patient_id' => $patient->id,
                'insurance_provider_id' => $provider?->id,
                'insurance_claim_id' => $claim?->id,
                'reception_shift_id' => $shift->id,
                'reception_department_session_id' => $session->id,
                'branch_id' => $branchId,
                'department_id' => $department->id,
                'service_id' => $service?->id,
                'service_code' => $service?->code,
                'service_name_ar' => $service?->name_ar,
                'service_name_en' => $service?->name_en,
                'service_price' => $gross,
                'amount' => $patientAmount,
                'patient_amount' => $patientAmount,
                'insurance_company_amount' => $companyAmount,
                'discount_amount' => 0,
                'payment_method_id' => $paymentMethod?->id,
                'payment_method_code' => $paymentMethod?->code,
                'payment_method_name_ar' => $paymentMethod?->name_ar,
                'payment_method_name_en' => $paymentMethod?->name_en,
                'invoice_id' => $invoice?->id,
                'payment_id' => $payment?->id,
                'queue_ticket_id' => $queueTicket->id,
                'queue_number' => $queueNumber,
                'queue_prefix' => '',
                'queue_date' => $queueDate,
                'collected_by' => $actor->id,
                'notes' => $data['notes'] ?? null,
            ]);

            $doctorId = ! empty($data['doctor_id']) ? (int) $data['doctor_id'] : ($session->doctor_id ?: null);
            $nurseIds = array_values(array_unique(array_map('intval', $data['nurse_ids'] ?? [])));
            if (! empty($data['nurse_id']) && ! in_array((int) $data['nurse_id'], $nurseIds, true)) {
                $nurseIds[] = (int) $data['nurse_id'];
            }
            if ($nurseIds === [] && $session->nurse_id) {
                $nurseIds[] = (int) $session->nurse_id;
            }
            $nurseId = $nurseIds[0] ?? null;

            // Every registration opens an encounter in the "waiting" state so
            // the patient appears on the clinic board before a doctor starts
            // the visit from the speaker/start button.
            $encounter = $this->createRegistrationEncounter(
                $patient,
                $branchId,
                (int) $department->id,
                $doctorId,
                $nurseId,
                $actor,
                $service ? 'خدمة استقبال: '.$service->name_ar : null,
            );
            $queueTicket->update([
                'encounter_id' => $encounter->id,
                'doctor_id' => $doctorId,
            ]);

            if ($gross > 0 && $revenueAccount) {
                $item = $visit->items()->create([
                    'type' => ReceptionVisitItem::TYPE_SERVICE,
                    'reference_id' => $service->id,
                    'code' => $service->code,
                    'name_ar' => $service->name_ar,
                    'name_en' => $service->name_en,
                    'price' => $gross,
                    'net_price' => $gross,
                    'patient_amount' => $patientAmount,
                    'paid_amount' => $payment ? $patientAmount : 0,
                    'insurance_amount' => $companyAmount,
                    'quantity' => 1,
                    'reference_number' => null,
                    'revenue_account_id' => $revenueAccount->id,
                    'doctor_id' => $doctorId,
                    'nurse_id' => $nurseId,
                    'nurse_ids' => $nurseIds,
                    'encounter_id' => $encounter?->id,
                ]);

                if ($payment) {
                    $payment->update(['reception_visit_item_id' => $item->id]);
                }

                $this->postPaymentJournal(
                    $visit,
                    $paymentMethod,
                    [$revenueAccount->id => $gross],
                    $actor,
                    'إيصال استقبال: '.$service->name_ar.' - '.$patient->full_name_ar,
                    $provider,
                    $companyAmount,
                    collect([$item])
                );
            }

            return $visit;
        });

        event(new QueueUpdated($branchId));

        return ApiResponse::created($this->receiptPayload($visit), 'Reception visit created.');
    }

    /**
     * Charge additional services, laboratory tests and radiology studies for an
     * already registered patient. Every charge gets its own thermal receipt and
     * reuses the queue number issued at registration.
     */
    public function addItems(Request $request, ReceptionVisit $receptionVisit): JsonResponse
    {
        $data = $request->validate([
            'service_ids' => ['nullable', 'array'],
            'service_ids.*' => ['integer', Rule::exists('services', 'id')->where('is_active', true)],
            'lab_test_ids' => ['nullable', 'array'],
            'lab_test_ids.*' => ['integer', Rule::exists('lab_tests', 'id')->where('is_active', true)],
            'radiology_study_ids' => ['nullable', 'array'],
            'radiology_study_ids.*' => ['integer', Rule::exists('radiology_studies', 'id')->where('is_active', true)],
            'assignments' => ['nullable', 'array'],
            'assignments.*.type' => ['required_with:assignments', Rule::in([ReceptionVisitItem::TYPE_SERVICE])],
            'assignments.*.id' => ['required_with:assignments', 'integer'],
            'assignments.*.doctor_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'assignments.*.nurse_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'assignments.*.nurse_ids' => ['nullable', 'array'],
            'assignments.*.nurse_ids.*' => ['integer', Rule::exists('users', 'id')->where('is_active', true)],
            'payment_method_id' => ['nullable', 'integer', Rule::exists('payment_methods', 'id')->where('is_active', true)],
            'payments' => ['nullable', 'array', 'min:1'],
            'payments.*.payment_method_id' => ['required_with:payments', 'integer', Rule::exists('payment_methods', 'id')->where('is_active', true)],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'min:0'],
            'assign_only' => ['nullable', 'boolean'],
            'quantities' => ['nullable', 'array'],
            'quantities.*.type' => ['required_with:quantities', Rule::in([ReceptionVisitItem::TYPE_SERVICE, ReceptionVisitItem::TYPE_LAB, ReceptionVisitItem::TYPE_RADIOLOGY])],
            'quantities.*.id' => ['required_with:quantities', 'integer'],
            'quantities.*.quantity' => ['required_with:quantities', 'integer', 'min:1'],
            'quantities.*.price' => ['nullable', 'numeric', 'min:0'],
            'insurance_provider_id' => ['nullable', 'integer', Rule::exists('insurance_providers', 'id')->where('is_active', true)],
            'discounts' => ['nullable', 'array'],
            'discounts.*.type' => ['required_with:discounts', Rule::in([ReceptionVisitItem::TYPE_SERVICE, ReceptionVisitItem::TYPE_LAB, ReceptionVisitItem::TYPE_RADIOLOGY])],
            'discounts.*.id' => ['required_with:discounts', 'integer'],
            'discounts.*.discount_type' => ['required_with:discounts', Rule::in(['percent', 'amount'])],
            'discounts.*.discount_value' => ['required_with:discounts', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $serviceIds = array_values(array_unique(array_map('intval', $data['service_ids'] ?? [])));
        $labIds = array_values(array_unique(array_map('intval', $data['lab_test_ids'] ?? [])));
        $radiologyIds = array_values(array_unique(array_map('intval', $data['radiology_study_ids'] ?? [])));

        $existingServiceIds = $receptionVisit->items()
            ->where('type', ReceptionVisitItem::TYPE_SERVICE)
            ->pluck('reference_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $existingLabIds = $receptionVisit->items()
            ->where('type', ReceptionVisitItem::TYPE_LAB)
            ->pluck('reference_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $existingRadiologyIds = $receptionVisit->items()
            ->where('type', ReceptionVisitItem::TYPE_RADIOLOGY)
            ->pluck('reference_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $serviceIds = array_values(array_diff($serviceIds, $existingServiceIds));
        $labIds = array_values(array_diff($labIds, $existingLabIds));
        $radiologyIds = array_values(array_diff($radiologyIds, $existingRadiologyIds));

        if ($serviceIds === [] && $labIds === [] && $radiologyIds === []) {
            throw ValidationException::withMessages([
                'items' => ['All selected items are already assigned to this visit.'],
            ]);
        }

        $assignments = [];
        foreach ($data['assignments'] ?? [] as $assignment) {
            if (($assignment['type'] ?? null) !== ReceptionVisitItem::TYPE_SERVICE) {
                continue;
            }
            $nurseIds = array_values(array_unique(array_map('intval', $assignment['nurse_ids'] ?? [])));
            if (! empty($assignment['nurse_id']) && ! in_array((int) $assignment['nurse_id'], $nurseIds, true)) {
                $nurseIds[] = (int) $assignment['nurse_id'];
            }
            $assignments[(int) $assignment['id']] = [
                'doctor_id' => ! empty($assignment['doctor_id']) ? (int) $assignment['doctor_id'] : null,
                'nurse_id' => $nurseIds[0] ?? null,
                'nurse_ids' => $nurseIds,
            ];
        }

        if ($serviceIds === [] && $labIds === [] && $radiologyIds === []) {
            throw ValidationException::withMessages([
                'items' => ['Select at least one service, laboratory test or radiology study.'],
            ]);
        }

        $actor = $request->user();
        $branchId = $this->branchId($request);
        $shift = $this->currentOpenShift($branchId);
        abort_if(! $shift, 422, 'Open a reception shift before charging services.');
        $session = $this->requireOpenDepartmentSession($branchId, (int) $receptionVisit->department_id, $shift, $request->user());

        $discounts = [];
        foreach ($data['discounts'] ?? [] as $discount) {
            $value = round((float) $discount['discount_value'], 2);
            if ($discount['discount_type'] === 'percent' && $value > 100) {
                throw ValidationException::withMessages([
                    'discounts' => ['Discount percentage cannot exceed 100.'],
                ]);
            }
            $discounts[$discount['type'].':'.(int) $discount['id']] = [
                'type' => $discount['discount_type'],
                'value' => $value,
            ];
        }

        if ($discounts !== []) {
            abort_unless($actor->hasPermission(Permissions::RECEPTION_DISCOUNT), 403, 'You do not have permission to apply discounts.');
        }

        $assignOnly = (bool) ($data['assign_only'] ?? false);
        $legacyPaymentMethodId = ! empty($data['payment_method_id']) ? (int) $data['payment_method_id'] : null;
        $paymentSplits = $assignOnly ? [] : $this->buildPaymentSplits($data['payments'] ?? []);
        $paymentMethod = $paymentSplits[0]['method']
            ?? (! $assignOnly && $legacyPaymentMethodId ? $this->resolvePaymentMethod($legacyPaymentMethodId) : null);
        $provider = $this->resolveInsuranceProvider(
            $data['insurance_provider_id'] ?? null,
            $receptionVisit->patient
        );
        $relationType = $this->activeInsuranceRelationType($receptionVisit->patient, $provider?->id);
        $classId = $this->activeInsuranceClassId($receptionVisit->patient, $provider?->id);
        $labAccount = $labIds !== [] ? $this->resolveRevenueAccount(null, '4030') : null;
        $radiologyAccount = $radiologyIds !== [] ? $this->resolveRevenueAccount(null, '4040') : null;

        $services = $serviceIds !== [] ? Service::query()->whereIn('id', $serviceIds)->get()->keyBy('id') : collect();
        $labTests = $labIds !== [] ? LabTest::query()->whereIn('id', $labIds)->get()->keyBy('id') : collect();
        $studies = $radiologyIds !== [] ? RadiologyStudy::query()->whereIn('id', $radiologyIds)->get()->keyBy('id') : collect();

        $lines = [];
        $credits = [];
        $gross = 0;
        $discountTotal = 0;

        $quantityOverrides = [];
        foreach ($data['quantities'] ?? [] as $quantityRow) {
            $quantityOverrides[($quantityRow['type'] ?? ReceptionVisitItem::TYPE_SERVICE).':'.(int) $quantityRow['id']] = $quantityRow;
        }

        foreach ($serviceIds as $id) {
            $service = $services->get($id);
            if (! $service) {
                continue;
            }
            $account = $this->revenueAccountForService($service);
            $override = $quantityOverrides[ReceptionVisitItem::TYPE_SERVICE.':'.$id] ?? null;
            $quantity = max(1, (int) ($override['quantity'] ?? 1));
            $unitPrice = round((float) $service->price, 2);
            if ($service->is_price_variable && isset($override['price'])) {
                $unitPrice = round((float) $override['price'], 2);
            }
            $line = [
                'type' => ReceptionVisitItem::TYPE_SERVICE,
                'reference_id' => $service->id,
                'code' => $service->code,
                'name_ar' => $service->name_ar,
                'name_en' => $service->name_en,
                'price' => round($unitPrice * $quantity, 2),
                'quantity' => $quantity,
                'reference_number' => null,
                'lab_test_id' => null,
                'study_id' => null,
                'revenue_account_id' => $account->id,
                'doctor_id' => $assignments[$id]['doctor_id'] ?? $session->doctor_id,
                'nurse_id' => $assignments[$id]['nurse_id'] ?? $session->nurse_id,
                'nurse_ids' => $assignments[$id]['nurse_ids'] ?? ($session->nurse_id ? [$session->nurse_id] : []),
            ];
            $line = $this->applyDiscount($line, $discounts, $actor->id);
            $gross += $line['price'];
            $discountTotal += $line['discount_amount'];
            $credits[$account->id] = ($credits[$account->id] ?? 0) + $line['net_price'];
            $lines[] = $line;
        }

        foreach ($labIds as $id) {
            $test = $labTests->get($id);
            if (! $test) {
                continue;
            }
            $line = [
                'type' => ReceptionVisitItem::TYPE_LAB,
                'reference_id' => $test->id,
                'code' => $test->code,
                'name_ar' => $test->name_ar,
                'name_en' => $test->name_en,
                'price' => round((float) $test->price, 2),
                'reference_number' => null,
                'lab_test_id' => $test->id,
                'study_id' => null,
                'revenue_account_id' => $labAccount->id,
            ];
            $line = $this->applyDiscount($line, $discounts, $actor->id);
            $gross += $line['price'];
            $discountTotal += $line['discount_amount'];
            $credits[$labAccount->id] = ($credits[$labAccount->id] ?? 0) + $line['net_price'];
            $lines[] = $line;
        }

        foreach ($radiologyIds as $id) {
            $study = $studies->get($id);
            if (! $study) {
                continue;
            }
            $line = [
                'type' => ReceptionVisitItem::TYPE_RADIOLOGY,
                'reference_id' => $study->id,
                'code' => $study->code,
                'name_ar' => $study->name_ar,
                'name_en' => $study->name_en,
                'price' => round((float) $study->price, 2),
                'reference_number' => null,
                'lab_test_id' => null,
                'study_id' => $study->id,
                'revenue_account_id' => $radiologyAccount->id,
            ];
            $line = $this->applyDiscount($line, $discounts, $actor->id);
            $gross += $line['price'];
            $discountTotal += $line['discount_amount'];
            $credits[$radiologyAccount->id] = ($credits[$radiologyAccount->id] ?? 0) + $line['net_price'];
            $lines[] = $line;
        }

        if ($lines === []) {
            throw ValidationException::withMessages([
                'items' => ['None of the selected items is available.'],
            ]);
        }

        $gross = round($gross, 2);
        $discountTotal = round($discountTotal, 2);
        $net = round($gross - $discountTotal, 2);
        $companyAmount = 0.0;
        foreach ($lines as $line) {
            $category = match ($line['type']) {
                ReceptionVisitItem::TYPE_LAB => 'lab',
                ReceptionVisitItem::TYPE_RADIOLOGY => 'radiology',
                default => 'service',
            };
            $companyAmount += round((float) $line['net_price'] * $this->insuranceCompanyPercent($provider, $category, $relationType, $classId) / 100, 2);
        }
        $companyAmount = round(min($companyAmount, $net), 2);
        $patientAmount = round($net - $companyAmount, 2);

        if (! $assignOnly && $paymentSplits === [] && $legacyPaymentMethodId && $patientAmount > 0) {
            $paymentMethod = $this->resolvePaymentMethod($legacyPaymentMethodId);
            $paymentSplits = [['method' => $paymentMethod, 'amount' => $patientAmount]];
        }

        if (! $assignOnly && $patientAmount > 0 && $paymentSplits === []) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['A payment method is required for the patient share.'],
            ]);
        }

        if ($paymentSplits !== []) {
            $paidTotal = round(array_sum(array_column($paymentSplits, 'amount')), 2);
            if (abs($paidTotal - $patientAmount) > 0.01) {
                throw ValidationException::withMessages([
                    'payments' => ['The payment split must equal the patient share of '.$patientAmount.'.'],
                ]);
            }
        }

        $receiptNumber = $this->sequences->next('reception_receipt', 'RC', 6);

        $registrationNumber = $receptionVisit->parent_visit_id
            ? (ReceptionVisit::query()->where('id', $receptionVisit->parent_visit_id)->value('registration_number')
                ?? $receptionVisit->registration_number)
            : $receptionVisit->registration_number;
        if (! $registrationNumber) {
            $registrationNumber = $this->sequences->nextNumber('reception_registration', '', 1);
        }

        $visit = DB::transaction(function () use (
            $receptionVisit, $data, $actor, $shift, $session, $assignOnly, $paymentMethod, $paymentSplits, $provider,
            $lines, $credits, $gross, $discountTotal, $net, $patientAmount, $companyAmount,
            $receiptNumber, $registrationNumber, $labTests, $studies, $relationType, $classId
        ) {
            foreach ($lines as &$line) {
                if ($line['lab_test_id']) {
                    $test = $labTests->get($line['lab_test_id']);
                    $order = LabOrder::create([
                        'order_number' => (string) $this->sequences->nextNumber('lab_order', '', 1),
                        'registration_number' => $registrationNumber,
                        'patient_id' => $receptionVisit->patient_id,
                        'branch_id' => $receptionVisit->branch_id,
                        'doctor_id' => $actor->id,
                        'status' => LabOrder::STATUS_ORDERED,
                        'ordered_at' => now(),
                        'notes' => $data['notes'] ?? null,
                    ]);
                    $order->items()->create([
                        'lab_test_id' => $line['lab_test_id'],
                        'status' => LabOrderItem::STATUS_PENDING,
                        'result_unit' => $test?->unit,
                    ]);
                    $line['reference_number'] = (string) $registrationNumber;
                    $line['reference_id'] = $order->id;
                } elseif ($line['study_id']) {
                    $study = $studies->get($line['study_id']);
                    $order = RadiologyOrder::create([
                        'order_number' => $this->sequences->next('radiology_order', 'RAD', 6),
                        'patient_id' => $receptionVisit->patient_id,
                        'branch_id' => $receptionVisit->branch_id,
                        'doctor_id' => $actor->id,
                        'radiology_study_id' => $study?->id,
                        'study_description' => $study?->name_ar ?: 'Radiology study',
                        'modality' => $study?->modality,
                        'status' => RadiologyOrder::STATUS_ORDERED,
                        'ordered_at' => now(),
                    ]);
                    $line['reference_number'] = $order->order_number;
                    $line['reference_id'] = $order->id;
                }
            }
            unset($line);

            $invoice = Invoice::create([
                'invoice_number' => $this->sequences->next('invoice', 'INV', 6),
                'patient_id' => $receptionVisit->patient_id,
                'branch_id' => $receptionVisit->branch_id,
                'department_id' => $receptionVisit->department_id,
                'status' => $assignOnly && $patientAmount > 0
                    ? Invoice::STATUS_ISSUED
                    : ($companyAmount > 0 ? Invoice::STATUS_PARTIAL : Invoice::STATUS_PAID),
                'subtotal' => $gross,
                'discount' => $discountTotal,
                'tax' => 0,
                'total' => $net,
                'paid' => $assignOnly ? 0 : $patientAmount,
                'balance' => $assignOnly ? $net : $companyAmount,
                'currency' => config('scarlet.currency', 'SDG'),
                'issued_at' => now(),
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
            ]);

            foreach ($lines as $line) {
                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'description' => $line['name_ar'],
                    'code' => $line['code'],
                    'unit_price' => $line['net_price'],
                    'quantity' => 1,
                    'total' => $line['net_price'],
                ]);
            }

            $payment = null;

            $claim = $this->createClaim($receptionVisit->patient, $provider, $invoice, $companyAmount, $actor);

            $firstLine = $lines[0];
            $visit = ReceptionVisit::create([
                'receipt_number' => $receiptNumber,
                'registration_number' => $registrationNumber,
                'kind' => ReceptionVisit::KIND_EXTRA,
                'parent_visit_id' => $receptionVisit->parent_visit_id ?: $receptionVisit->id,
                'patient_id' => $receptionVisit->patient_id,
                'insurance_provider_id' => $provider?->id,
                'insurance_claim_id' => $claim?->id,
                'reception_shift_id' => $shift->id,
                'reception_department_session_id' => $session->id,
                'branch_id' => $receptionVisit->branch_id,
                'department_id' => $receptionVisit->department_id,
                'service_id' => $receptionVisit->service_id,
                'service_code' => count($lines) === 1 ? $firstLine['code'] : null,
                'service_name_ar' => count($lines) === 1 ? $firstLine['name_ar'] : 'خدمات وفحوصات إضافية',
                'service_name_en' => count($lines) === 1 ? $firstLine['name_en'] : 'Additional services and tests',
                'service_price' => $gross,
                'amount' => $patientAmount,
                'patient_amount' => $patientAmount,
                'insurance_company_amount' => $companyAmount,
                'discount_amount' => $discountTotal,
                'payment_method_id' => $paymentMethod?->id,
                'payment_splits' => $assignOnly ? null : $this->serializePaymentSplits($paymentSplits),
                'payment_method_code' => $paymentMethod?->code,
                'payment_method_name_ar' => $paymentMethod?->name_ar,
                'payment_method_name_en' => $paymentMethod?->name_en,
                'invoice_id' => $invoice->id,
                'payment_id' => $payment?->id,
                'queue_ticket_id' => $receptionVisit->queue_ticket_id,
                'queue_number' => $receptionVisit->queue_number,
                'queue_prefix' => $receptionVisit->queue_prefix,
                'queue_date' => $receptionVisit->queue_date,
                'collected_by' => $actor->id,
                'notes' => $data['notes'] ?? null,
            ]);

            // Reuse the encounter opened when the patient was registered instead
            // of creating a second clinic card for the same visit.
            $existingEncounter = $receptionVisit->queue_ticket_id
                ? QueueTicket::query()->find($receptionVisit->queue_ticket_id)?->encounter
                : null;

            $createdItems = [];
            foreach ($lines as $line) {
                $encounter = $existingEncounter;
                if (! $encounter && $line['type'] === ReceptionVisitItem::TYPE_SERVICE
                    && (! empty($line['doctor_id']) || ! empty($line['nurse_id']))) {
                    $encounter = $this->createServiceEncounter(
                        $visit,
                        $line['doctor_id'] ? (int) $line['doctor_id'] : null,
                        $line['nurse_id'] ? (int) $line['nurse_id'] : null,
                        $actor,
                        $line['name_ar']
                    );
                    $existingEncounter = $encounter;
                } elseif ($encounter && $line['type'] === ReceptionVisitItem::TYPE_SERVICE) {
                    $assignments = [];
                    if (! $encounter->doctor_id && ! empty($line['doctor_id'])) {
                        $assignments['doctor_id'] = (int) $line['doctor_id'];
                    }
                    if (! $encounter->nurse_id && ! empty($line['nurse_id'])) {
                        $assignments['nurse_id'] = (int) $line['nurse_id'];
                    }
                    if ($assignments !== []) {
                        $encounter->update($assignments);
                    }
                }

                $createdItems[] = $visit->items()->create([
                    'type' => $line['type'],
                    'reference_id' => $line['reference_id'],
                    'code' => $line['code'],
                    'name_ar' => $line['name_ar'],
                    'name_en' => $line['name_en'],
                    'price' => $line['price'],
                    'discount_type' => $line['discount_type'],
                    'discount_value' => $line['discount_value'],
                    'discount_amount' => $line['discount_amount'],
                    'net_price' => $line['net_price'],
                    'discounted_by' => $line['discounted_by'],
                    'quantity' => $line['quantity'] ?? 1,
                    'reference_number' => $line['reference_number'],
                    'revenue_account_id' => $line['revenue_account_id'],
                    'doctor_id' => $line['doctor_id'] ?? null,
                    'nurse_id' => $line['nurse_id'] ?? null,
                    'nurse_ids' => $line['nurse_ids'] ?? [],
                    'encounter_id' => $encounter?->id,
                ]);
            }

            $items = collect($createdItems);
            $shares = $this->allocateItemShares($items, $patientAmount, $companyAmount, $provider, $relationType, $classId);
            foreach ($items as $item) {
                $item->update([
                    'patient_amount' => $shares[$item->id]['patient'],
                    'insurance_amount' => $shares[$item->id]['company'],
                ]);
            }

            if (! $assignOnly && $patientAmount > 0 && $paymentSplits !== []) {
                $this->recordVisitItemPayments($visit, $paymentSplits, $actor);
                $firstPayment = Payment::query()
                    ->where('reference', $receiptNumber)
                    ->orderBy('id')
                    ->first();
                $visit->update([
                    'payment_id' => $firstPayment?->id,
                    'payment_number' => $firstPayment?->payment_number,
                ]);
            }

            $this->postPaymentJournal(
                $visit,
                $paymentMethod,
                $credits,
                $actor,
                'إيصال استقبال إضافي: '.$firstLine['name_ar'].' - '.$receptionVisit->patient?->full_name_ar,
                $provider,
                $companyAmount,
                $items,
                $paymentSplits
            );

            return $visit;
        });

        return ApiResponse::created($this->receiptPayload($visit), 'Services and tests charged.');
    }

    /**
     * Collect payment for items that were assigned to the patient first.
     */
    public function collectPayment(Request $request, ReceptionVisit $receptionVisit): JsonResponse
    {
        $data = $request->validate([
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.payment_method_id' => ['required', 'integer', Rule::exists('payment_methods', 'id')->where('is_active', true)],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
            'item_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $this->assertVisitEditable($request, $receptionVisit);

        $actor = $request->user();
        $branchId = $this->branchId($request);
        $shift = $this->currentOpenShift($branchId);
        abort_if(! $shift, 422, 'Open a reception shift before collecting payment.');
        $this->requireOpenDepartmentSession($branchId, (int) $receptionVisit->department_id, $shift, $request->user());

        $items = $receptionVisit->items()->get();
        abort_if($items->isEmpty(), 422, 'This receipt has no assigned items to collect.');

        $targetItem = null;
        if (! empty($data['item_id'])) {
            $targetItem = $items->firstWhere('id', (int) $data['item_id']);
            abort_if(! $targetItem, 422, 'The selected item does not belong to this receipt.');
        }

        $patientAmount = $targetItem
            ? round((float) $targetItem->patient_amount - (float) $targetItem->paid_amount, 2)
            : $this->remainingPatientAmount($receptionVisit);

        abort_if($patientAmount <= 0.01, 422, $targetItem
            ? 'This item is already paid.'
            : 'This receipt has no outstanding patient share to collect.');

        $splits = $this->buildPaymentSplits($data['payments']);
        $paidTotal = round(array_sum(array_column($splits, 'amount')), 2);
        if (abs($paidTotal - $patientAmount) > 0.01) {
            throw ValidationException::withMessages([
                'payments' => ['The payment split must equal the outstanding patient share of '.$patientAmount.'.'],
            ]);
        }

        $visit = DB::transaction(function () use ($receptionVisit, $targetItem, $splits, $actor, $data) {
            if ($targetItem) {
                $this->recordItemPayment($receptionVisit, $targetItem, $splits, $actor);
            } else {
                $this->recordVisitItemPayments($receptionVisit, $splits, $actor);
            }

            $receptionVisit->update(['notes' => $data['notes'] ?? $receptionVisit->notes]);
            $this->rebuildVisitFinancials($receptionVisit->fresh());

            return $receptionVisit->fresh();
        });

        return ApiResponse::success($this->receiptPayload($visit), 'Payment collected.');
    }

    /**
     * Pay all assigned receipts for the selected patient in one transaction.
     */
    public function collectAllPayments(Request $request): JsonResponse
    {
        $data = $request->validate([
            'visit_ids' => ['required', 'array', 'min:1'],
            'visit_ids.*' => ['integer'],
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.payment_method_id' => ['required', 'integer', Rule::exists('payment_methods', 'id')->where('is_active', true)],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
            'item_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $visitIds = array_values(array_unique(array_map('intval', $data['visit_ids'])));
        $visits = ReceptionVisit::query()->whereIn('id', $visitIds)->get()->keyBy('id');
        abort_if($visits->count() !== count($visitIds), 422, 'One or more receipts were not found.');

        $actor = $request->user();
        $branchId = $this->branchId($request);
        $shift = $this->currentOpenShift($branchId);
        abort_if(! $shift, 422, 'Open a reception shift before collecting payment.');

        $totalPatientAmount = 0.0;
        $orderedVisits = [];

        foreach ($visitIds as $id) {
            $visit = $visits->get($id);
            $this->assertVisitEditable($request, $visit);
            $this->requireOpenDepartmentSession($branchId, (int) $visit->department_id, $shift, $request->user());

            $items = $visit->items()->get();
            abort_if($items->isEmpty(), 422, 'One of the receipts has no assigned items to collect.');

            $remaining = $this->remainingPatientAmount($visit);
            abort_if($remaining <= 0.01, 422, 'One of the receipts has no outstanding patient share to collect.');

            $totalPatientAmount = round($totalPatientAmount + $remaining, 2);
            $orderedVisits[] = $visit;
        }

        $splits = $this->buildPaymentSplits($data['payments']);
        $paidTotal = round(array_sum(array_column($splits, 'amount')), 2);
        if (abs($paidTotal - $totalPatientAmount) > 0.01) {
            throw ValidationException::withMessages([
                'payments' => ['The payment split must equal the outstanding patient share of '.$totalPatientAmount.'.'],
            ]);
        }

        $updated = DB::transaction(function () use ($orderedVisits, $splits, $actor, $data) {
            $pool = array_map(fn (array $split) => [
                'method' => $split['method'],
                'amount' => round((float) $split['amount'], 2),
            ], $splits);

            return collect($orderedVisits)->map(function (ReceptionVisit $visit) use (&$pool, $actor, $data) {
                $remaining = $this->remainingPatientAmount($visit);
                $slice = [];

                foreach ($pool as $index => $row) {
                    if ($remaining <= 0.01) {
                        break;
                    }
                    if ($row['amount'] <= 0.01) {
                        continue;
                    }
                    $take = round(min($remaining, $row['amount']), 2);
                    $slice[] = ['method' => $row['method'], 'amount' => $take];
                    $pool[$index]['amount'] = round($row['amount'] - $take, 2);
                    $remaining = round($remaining - $take, 2);
                }

                if ($slice !== []) {
                    $this->recordVisitItemPayments($visit, $slice, $actor);
                    $visit->update(['notes' => $data['notes'] ?? $visit->notes]);
                    $this->rebuildVisitFinancials($visit->fresh());
                }

                return $this->receiptPayload($visit->fresh());
            });
        });

        return ApiResponse::success($updated->all(), 'All receipts paid.');
    }

    private function remainingPatientAmount(ReceptionVisit $visit): float
    {
        return round((float) $visit->items()->get()->sum(
            fn (ReceptionVisitItem $item) => max(0, (float) $item->patient_amount - (float) $item->paid_amount)
        ), 2);
    }

    /**
     * @param  array<int, array{method: PaymentMethod, amount: float}>  $splits
     */
    private function recordItemPayment(ReceptionVisit $visit, ReceptionVisitItem $item, array $splits, $actor): void
    {
        $paid = 0.0;

        foreach ($splits as $split) {
            if ($split['amount'] <= 0) {
                continue;
            }

            Payment::create([
                'invoice_id' => $visit->invoice_id,
                'reception_visit_item_id' => $item->id,
                'payment_number' => $this->sequences->next('payment', 'PAY', 6),
                'method' => $split['method']->code,
                'amount' => round((float) $split['amount'], 2),
                'reference' => $visit->receipt_number,
                'paid_at' => now(),
                'collected_by' => $actor->id,
            ]);

            $paid = round($paid + (float) $split['amount'], 2);
        }

        $item->increment('paid_amount', $paid);
        $this->applyPaymentMethodToVisit($visit, $splits[0]['method'], $actor);
    }

    /**
     * Allocate a receipt-level payment across the visit's unpaid items.
     *
     * @param  array<int, array{method: PaymentMethod, amount: float}>  $splits
     */
    private function recordVisitItemPayments(ReceptionVisit $visit, array $splits, $actor): void
    {
        $pool = array_map(fn (array $split) => [
            'method' => $split['method'],
            'amount' => round((float) $split['amount'], 2),
        ], $splits);

        foreach ($visit->items()->orderBy('id')->get() as $item) {
            $remaining = round((float) $item->patient_amount - (float) $item->paid_amount, 2);
            if ($remaining <= 0.01) {
                continue;
            }

            $paid = 0.0;

            foreach ($pool as $index => $row) {
                if ($remaining <= 0.01) {
                    break;
                }
                if ($row['amount'] <= 0.01) {
                    continue;
                }

                $take = round(min($remaining, $row['amount']), 2);
                Payment::create([
                    'invoice_id' => $visit->invoice_id,
                    'reception_visit_item_id' => $item->id,
                    'payment_number' => $this->sequences->next('payment', 'PAY', 6),
                    'method' => $row['method']->code,
                    'amount' => $take,
                    'reference' => $visit->receipt_number,
                    'paid_at' => now(),
                    'collected_by' => $actor->id,
                ]);

                $pool[$index]['amount'] = round($row['amount'] - $take, 2);
                $remaining = round($remaining - $take, 2);
                $paid = round($paid + $take, 2);
            }

            if ($paid > 0) {
                $item->increment('paid_amount', $paid);
            }
        }

        $this->applyPaymentMethodToVisit($visit, $splits[0]['method'], $actor);
    }

    private function applyPaymentMethodToVisit(ReceptionVisit $visit, PaymentMethod $method, $actor): void
    {
        $visit->update([
            'payment_method_id' => $method->id,
            'payment_method_code' => $method->code,
            'payment_method_name_ar' => $method->name_ar,
            'payment_method_name_en' => $method->name_en,
            'collected_by' => $actor->id,
        ]);
    }

    public function show(ReceptionVisit $receptionVisit): JsonResponse
    {
        return ApiResponse::success($this->receiptPayload($receptionVisit));
    }

    /**
     * Edit an assigned service/test: clinician assignment and/or discount.
     */
    public function updateItem(Request $request, ReceptionVisitItem $item): JsonResponse
    {
        $this->assertVisitEditable($request, $item->visit);

        $data = $request->validate([
            'doctor_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'nurse_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'nurse_ids' => ['nullable', 'array'],
            'nurse_ids.*' => ['integer', Rule::exists('users', 'id')->where('is_active', true)],
            'discount_type' => ['nullable', Rule::in(['percent', 'amount'])],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'quantity' => ['sometimes', 'integer', 'min:1'],
        ]);

        if (array_key_exists('quantity', $data) && $item->type === ReceptionVisitItem::TYPE_LAB) {
            throw ValidationException::withMessages([
                'quantity' => ['Laboratory test quantity cannot be changed.'],
            ]);
        }

        if (array_key_exists('discount_type', $data) || array_key_exists('discount_value', $data)) {
            abort_unless($request->user()->hasPermission(Permissions::RECEPTION_DISCOUNT), 403, 'You do not have permission to apply discounts.');
        }

        $visit = $item->visit;
        $updates = [];

        if ($item->type === ReceptionVisitItem::TYPE_SERVICE) {
            if (array_key_exists('doctor_id', $data)) {
                $updates['doctor_id'] = $data['doctor_id'] ? (int) $data['doctor_id'] : null;
            }
            if (array_key_exists('nurse_id', $data)) {
                $updates['nurse_id'] = $data['nurse_id'] ? (int) $data['nurse_id'] : null;
            }
            if (array_key_exists('nurse_ids', $data)) {
                $nurseIds = array_values(array_unique(array_map('intval', $data['nurse_ids'])));
                $updates['nurse_ids'] = $nurseIds;
                $updates['nurse_id'] = $nurseIds[0] ?? ($updates['nurse_id'] ?? null);
            }
        }

        if (array_key_exists('quantity', $data)) {
            $oldQuantity = max(1, (int) $item->quantity);
            $newQuantity = max(1, (int) $data['quantity']);
            $unitPrice = round((float) $item->price / $oldQuantity, 2);

            $updates['quantity'] = $newQuantity;
            $updates['price'] = round($unitPrice * $newQuantity, 2);
        }

        if (array_key_exists('discount_type', $data) || array_key_exists('discount_value', $data)) {
            $type = $data['discount_type'] ?? $item->discount_type ?? 'percent';
            $value = round((float) ($data['discount_value'] ?? $item->discount_value ?? 0), 2);
            $gross = (float) ($updates['price'] ?? $item->price);

            if ($type === 'percent' && $value > 100) {
                throw ValidationException::withMessages([
                    'discount_value' => ['Discount percentage cannot exceed 100.'],
                ]);
            }

            $discount = min(round($gross, 2), max(0, $type === 'percent' ? round($gross * $value / 100, 2) : $value));
            $updates = array_merge($updates, [
                'discount_type' => $value > 0 ? $type : null,
                'discount_value' => $value > 0 ? $value : 0,
                'discount_amount' => $discount,
                'net_price' => round($gross - $discount, 2),
                'discounted_by' => $value > 0 ? $request->user()->id : null,
            ]);
        } elseif (array_key_exists('quantity', $data)) {
            // Keep the existing discount in sync when only the quantity changes.
            $gross = (float) $updates['price'];
            $type = $item->discount_type ?? 'percent';
            $value = round((float) ($item->discount_value ?? 0), 2);
            $discount = min($gross, max(0, $type === 'percent' ? round($gross * $value / 100, 2) : $value));
            $updates['discount_amount'] = $discount;
            $updates['net_price'] = round($gross - $discount, 2);
        }

        DB::transaction(function () use ($item, $visit, $updates) {
            if ($updates !== []) {
                $item->update($updates);
            }

            if ($item->encounter_id && ($updates['doctor_id'] ?? null) !== null) {
                $item->encounter()->update([
                    'doctor_id' => $updates['doctor_id'] ?? $item->doctor_id,
                    'nurse_id' => $updates['nurse_id'] ?? $item->nurse_id,
                ]);
            }

            $this->rebuildVisitFinancials($visit->fresh());
        });

        return ApiResponse::success($this->receiptPayload($visit->fresh()), 'Reception item updated.');
    }

    /**
     * Delete an assigned service/test and remove its amount from the journal,
     * invoice, payment and revenue totals.
     */
    public function deleteItem(Request $request, ReceptionVisitItem $item): JsonResponse
    {
        abort_unless($request->user()?->hasPermission(\App\Support\Permissions::RECEPTION_PAYMENT_DELETE), 403, 'You cannot delete reception items.');
        $visit = $item->visit;
        $this->assertVisitEditable($request, $visit);

        DB::transaction(function () use ($item, $visit) {
            if ($item->encounter_id) {
                Encounter::query()->whereKey($item->encounter_id)->delete();
            }
            if ($item->type === ReceptionVisitItem::TYPE_LAB && $item->reference_id) {
                LabOrder::query()->whereKey($item->reference_id)->delete();
            }
            if ($item->type === ReceptionVisitItem::TYPE_RADIOLOGY && $item->reference_id) {
                RadiologyOrder::query()->whereKey($item->reference_id)->delete();
            }

            Payment::query()->where('reception_visit_item_id', $item->id)->delete();
            $item->delete();
            $this->rebuildVisitFinancials($visit->fresh());
        });

        return ApiResponse::success($this->receiptPayload($visit->fresh()), 'Reception item deleted.');
    }

    /**
     * Delete only the payment document. Services and the posted journal remain
     * intact so revenue and receivables are not silently changed.
     */
    public function deletePayment(Request $request, ReceptionVisit $receptionVisit): JsonResponse
    {
        abort_unless($request->user()?->hasPermission(\App\Support\Permissions::RECEPTION_PAYMENT_DELETE), 403, 'You cannot delete payments.');
        $this->assertVisitEditable($request, $receptionVisit);

        $data = $request->validate([
            'item_id' => ['nullable', 'integer'],
        ]);

        $item = null;
        if (! empty($data['item_id'])) {
            $item = $receptionVisit->items()->whereKey((int) $data['item_id'])->first();
            abort_if(! $item, 422, 'The selected item does not belong to this receipt.');
        }

        $baseQuery = Payment::query()
            ->where('reference', $receptionVisit->receipt_number)
            ->when($receptionVisit->invoice_id, fn ($query) => $query->where('invoice_id', $receptionVisit->invoice_id));
        abort_if(! (clone $baseQuery)->exists(), 422, 'This receipt has no payment to delete.');

        $paymentQuery = $baseQuery;
        if ($item) {
            $itemQuery = (clone $baseQuery)->where('reception_visit_item_id', $item->id);
            if ((clone $itemQuery)->exists()) {
                $paymentQuery = $itemQuery;
            }
            // Legacy receipts paid as a whole have no item link; deleting the
            // payment from an item cancels the receipt payment documents.
        }

        DB::transaction(function () use ($receptionVisit, $paymentQuery, $item) {
            $paymentQuery->delete();

            if ($item) {
                $item->update(['paid_amount' => 0]);
            } else {
                $receptionVisit->items()->update(['paid_amount' => 0]);
            }

            $remaining = Payment::query()
                ->where('reference', $receptionVisit->receipt_number)
                ->when($receptionVisit->invoice_id, fn ($query) => $query->where('invoice_id', $receptionVisit->invoice_id))
                ->orderBy('id')
                ->get();

            if ($remaining->isEmpty()) {
                $receptionVisit->update([
                    'payment_id' => null,
                    'payment_number' => null,
                    'payment_splits' => null,
                    'payment_method_id' => null,
                    'payment_method_code' => null,
                ]);

                if ($receptionVisit->invoice_id) {
                    $invoice = $receptionVisit->invoice;
                    $receptionVisit->invoice()->update([
                        'paid' => 0,
                        'balance' => round((float) $invoice->total, 2),
                        'status' => Invoice::STATUS_ISSUED,
                    ]);
                }

                return;
            }

            $methodMap = PaymentMethod::query()
                ->whereIn('code', $remaining->pluck('method')->unique()->all())
                ->get()
                ->keyBy('code');

            $splits = [];
            foreach ($remaining->groupBy('method') as $code => $rows) {
                $method = $methodMap->get($code);
                if (! $method) {
                    continue;
                }
                $splits[] = [
                    'method' => $method,
                    'amount' => round((float) $rows->sum('amount'), 2),
                ];
            }

            $firstMethod = $splits[0]['method'] ?? null;
            $firstPayment = $remaining->first();
            $paid = round((float) $remaining->sum('amount'), 2);

            $receptionVisit->update([
                'payment_id' => $firstPayment?->id,
                'payment_number' => $firstPayment?->payment_number,
                'payment_splits' => $splits === [] ? null : $this->serializePaymentSplits($splits),
                'payment_method_id' => $firstMethod?->id,
                'payment_method_code' => $firstMethod?->code,
                'payment_method_name_ar' => $firstMethod?->name_ar,
                'payment_method_name_en' => $firstMethod?->name_en,
            ]);

            if ($receptionVisit->invoice_id) {
                $invoice = $receptionVisit->invoice;
                $total = round((float) $invoice->total, 2);
                $receptionVisit->invoice()->update([
                    'paid' => $paid,
                    'balance' => max(0, round($total - $paid, 2)),
                    'status' => $paid + 0.01 >= $total ? Invoice::STATUS_PAID : Invoice::STATUS_PARTIAL,
                ]);
            }
        });

        return ApiResponse::success($this->receiptPayload($receptionVisit->fresh()), 'Payment document deleted.');
    }

    /*
    |--------------------------------------------------------------------------
    | Catalog items created from reception (المزيد)
    |--------------------------------------------------------------------------
    */

    public function storeCatalogItem(Request $request, string $type): JsonResponse
    {
        abort_unless(in_array($type, ['services', 'lab-tests', 'radiology-studies'], true), 404);

        $rules = [
            'name_ar' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'price' => ['required', 'numeric', 'min:0'],
            'code' => ['nullable', 'string', 'max:40'],
        ];

        if ($type === 'services') {
            $rules['code'] = ['nullable', 'string', 'max:40', 'unique:services,code'];
            $rules['revenue_account_id'] = ['nullable', 'integer', 'exists:accounts,id'];
        } elseif ($type === 'lab-tests') {
            $rules['code'] = ['nullable', 'string', 'max:40', 'unique:lab_tests,code'];
            $rules['unit'] = ['nullable', 'string', 'max:30'];
        } else {
            $rules['code'] = ['nullable', 'string', 'max:40', 'unique:radiology_studies,code'];
            $rules['modality'] = ['nullable', 'string', 'max:40'];
        }

        $data = $request->validate($rules);
        $data['is_active'] = true;

        if ($type === 'services') {
            $data['code'] = $data['code'] ?? null;
            $data['code'] = $data['code'] ?: $this->sequences->next('reception_catalog_service', 'SRV', 4);
            $data['revenue_account_id'] = $data['revenue_account_id'] ?? null;
            $data['revenue_account_id'] = $data['revenue_account_id'] ?: Account::query()->where('code', '4010')->value('id');
            $item = Service::create($data);
        } elseif ($type === 'lab-tests') {
            $data['code'] = $data['code'] ?? null;
            $data['code'] = $data['code'] ?: $this->sequences->next('reception_catalog_lab_test', 'LAB', 4);
            $item = LabTest::create($data);
        } else {
            $data['code'] = $data['code'] ?? null;
            $data['code'] = $data['code'] ?: $this->sequences->next('reception_catalog_radiology_study', 'RAD', 4);
            $item = RadiologyStudy::create($data);
        }

        return ApiResponse::created($item, 'Catalog item created.');
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function branchId(Request $request): int
    {
        $branchId = $request->user()->branch_id ?: Branch::query()->where('is_active', true)->value('id');
        abort_if(! $branchId, 422, 'No active branch is configured for reception.');

        return (int) $branchId;
    }

    /**
     * @param  array<int, array{payment_method_id: mixed, amount: mixed}>  $rows
     * @return array<int, array{method: PaymentMethod, amount: float}>
     */
    private function buildPaymentSplits(array $rows, ?int $legacyMethodId = null): array
    {
        $byMethod = [];
        foreach ($rows as $row) {
            $methodId = (int) ($row['payment_method_id'] ?? 0);
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if ($methodId <= 0 || $amount <= 0) {
                continue;
            }
            $byMethod[$methodId] = round(($byMethod[$methodId] ?? 0) + $amount, 2);
        }

        if ($byMethod === [] && $legacyMethodId) {
            $byMethod[$legacyMethodId] = 0;
        }

        $splits = [];
        foreach ($byMethod as $methodId => $amount) {
            $splits[] = [
                'method' => $this->resolvePaymentMethod($methodId),
                'amount' => $amount,
            ];
        }

        return $splits;
    }

    /**
     * @param  array<int, array{method: PaymentMethod, amount: float}>  $splits
     * @return array<int, array{payment_method_id: int, amount: float}>
     */
    private function serializePaymentSplits(array $splits): array
    {
        return array_map(
            fn (array $split) => [
                'payment_method_id' => (int) $split['method']->id,
                'amount' => round((float) $split['amount'], 2),
            ],
            $splits
        );
    }

    private function shiftDate(ReceptionShift $shift): string
    {
        return $shift->shift_date?->toDateString() ?: today()->toDateString();
    }

    private function currentOpenShift(int $branchId): ?ReceptionShift
    {
        return ReceptionShift::query()
            ->where('branch_id', $branchId)
            ->where('status', ReceptionShift::STATUS_OPEN)
            ->latest('id')
            ->first();
    }

    private function requireOpenDepartmentSession(
        int $branchId,
        int $departmentId,
        ReceptionShift $shift,
        $user = null
    ): ReceptionDepartmentSession {
        $session = ReceptionDepartmentSession::query()
            ->where('branch_id', $branchId)
            ->where('department_id', $departmentId)
            ->where('reception_shift_id', $shift->id)
            ->whereDate('session_date', $this->shiftDate($shift))
            ->where('status', ReceptionDepartmentSession::STATUS_OPEN)
            ->latest('id')
            ->first();

        abort_if(! $session, 422, 'Open this department before registering or charging patients.');
        if ($user && $session->opened_by !== $user->id && ! $user->hasPermission(\App\Support\Permissions::RECEPTION_DEPARTMENTS_OVERRIDE)) {
            abort(403, 'This department is open by another user.');
        }

        return $session;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function registerPatient(array $data, $actor, int $branchId, ?InsuranceProvider $provider): Patient
    {
        [$firstName, $lastName] = $this->splitName((string) $data['name']);
        $phone = trim((string) ($data['phone'] ?? ''));
        $normalizedName = $this->normalizePatientName((string) $data['name']);

        if ($phone !== '' && $normalizedName !== '') {
            $phoneDigits = preg_replace('/\D+/', '', $phone) ?: '';
            $existing = Patient::query()
                ->where('phone', $phone)
                ->when($phoneDigits !== '', fn ($query) => $query->orWhere('phone', 'like', '%'.$phoneDigits.'%'))
                ->limit(200)
                ->get()
                ->first(function (Patient $patient) use ($normalizedName) {
                    $fullName = trim(($patient->first_name_ar ?? '').' '.($patient->last_name_ar ?? ''));

                    return $this->normalizePatientName($fullName) === $normalizedName;
                });

            if ($existing) {
                $updates = [];
                foreach (['age', 'address', 'gender'] as $field) {
                    if (empty($existing->{$field}) && ! empty($data[$field])) {
                        $updates[$field] = $data[$field];
                    }
                }
                if ($updates) {
                    $updates['updated_by'] = $actor->id;
                    $existing->update($updates);
                }

                return $existing->fresh();
            }
        }

        return $this->patients->register([
            'first_name_ar' => $firstName,
            'last_name_ar' => $lastName,
            'phone' => $data['phone'],
            'gender' => $data['gender'],
            'age' => (int) $data['age'],
            'address' => $data['address'],
        ], $actor, $branchId, true);
    }

    private function normalizePatientName(string $name): string
    {
        $name = str_replace(
            ['أ', 'إ', 'آ', 'ى', 'ة'],
            ['ا', 'ا', 'ا', 'ي', 'ه'],
            mb_strtolower(trim($name), 'UTF-8'),
        );
        $name = preg_replace('/[\s\x{064B}-\x{065F}]+/u', '', $name) ?: '';

        return $name;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/u', trim($name), 2) ?: [];
        $first = $parts[0] ?? trim($name);
        $last = $parts[1] ?? '';

        return [$first, $last];
    }

    private function resolveInsuranceProvider(?int $providerId, ?Patient $patient): ?InsuranceProvider
    {
        if ($providerId) {
            $provider = InsuranceProvider::query()
                ->whereKey($providerId)
                ->where('is_active', true)
                ->first();

            if (! $provider) {
                throw ValidationException::withMessages([
                    'insurance_provider_id' => ['The selected insurance company is not active.'],
                ]);
            }

            return $provider;
        }

        if (! $patient) {
            return null;
        }

        $policy = PatientInsurance::query()
            ->where('patient_id', $patient->id)
            ->where('status', 'active')
            ->whereHas('provider', fn ($q) => $q->where('is_active', true))
            ->with('provider')
            ->latest('id')
            ->first();

        return $policy?->provider;
    }

    private function activeInsuranceRelationType(?Patient $patient, ?int $providerId = null): ?string
    {
        if (! $patient) {
            return null;
        }

        return $patient->insurances()
            ->where('status', 'active')
            ->when($providerId, fn ($query) => $query->where('insurance_provider_id', $providerId))
            ->latest('id')
            ->value('insurance_relation_type');
    }

    private function activeInsuranceClassId(?Patient $patient, ?int $providerId = null): ?int
    {
        if (! $patient) {
            return null;
        }

        $classId = $patient->insurances()
            ->where('status', 'active')
            ->when($providerId, fn ($query) => $query->where('insurance_provider_id', $providerId))
            ->latest('id')
            ->value('insurance_class_id');

        return $classId ? (int) $classId : null;
    }

    private function syncPatientInsurance(
        Patient $patient,
        InsuranceProvider $provider,
        ?string $policyNumber = null,
        ?string $guarantorName = null,
        ?string $relationType = null,
        ?int $subsidiaryId = null,
        ?int $classId = null,
    ): void {
        $exists = $patient->insurances()
            ->where('insurance_provider_id', $provider->id)
            ->where('status', 'active')
            ->exists();

        if ($exists) {
            $patient->insurances()
                ->where('insurance_provider_id', $provider->id)
                ->where('status', 'active')
                ->update([
                    'policy_number' => $policyNumber ?? 'POL-'.$patient->id,
                    'guarantor_name' => $guarantorName,
                    'insurance_relation_type' => $relationType,
                    'insurance_subsidiary_id' => $subsidiaryId,
                    'insurance_class_id' => $classId,
                ]);

            return;
        }

        $patient->insurances()
            ->where('status', 'active')
            ->where('insurance_provider_id', '!=', $provider->id)
            ->update(['status' => 'inactive']);

        $patient->insurances()->create([
            'insurance_provider_id' => $provider->id,
            'policy_number' => $policyNumber ?? 'POL-'.$patient->id,
            'guarantor_name' => $guarantorName,
            'insurance_relation_type' => $relationType,
            'insurance_subsidiary_id' => $subsidiaryId,
            'insurance_class_id' => $classId,
            'status' => 'active',
            'valid_from' => today()->toDateString(),
        ]);
    }

    /**
     * Resolve the company share percent for an item category. Falls back to the
     * provider-level split when no category coverage is configured.
     */
    private function insuranceCompanyPercent(
        ?InsuranceProvider $provider,
        string $category,
        ?string $relationType = null,
        ?int $classId = null,
    ): float {
        if (! $provider) {
            return 0.0;
        }

        if ($relationType) {
            $relations = $provider->relationLoaded('relations')
                ? $provider->relations
                : $provider->relations()->get();
            $relation = $relations->first(fn ($item) => $item->relation_type === $relationType || $item->label === $relationType);
            if ($relation && $relation->company_share_percent !== null) {
                return min(max((float) $relation->company_share_percent, 0), 100);
            }
        }

        // Patient-specific insurance class (A/B/C...) overrides category coverages.
        if ($classId) {
            /** @var InsuranceProviderClass|null $class */
            $class = $provider->classes()->whereKey($classId)->where('is_active', true)->first();
            if ($class && $class->company_share_percent !== null) {
                return min(max((float) $class->company_share_percent, 0), 100);
            }
        }

        $coverages = $provider->relationLoaded('coverages')
            ? $provider->coverages
            : $provider->coverages()->get();

        $coverage = $coverages->firstWhere('category', $category);
        if ($coverage && $coverage->company_share_percent !== null) {
            return min(max((float) $coverage->company_share_percent, 0), 100);
        }

        $fallback = $provider->company_share_percent ?? $provider->coverage_percent;

        return min(max((float) $fallback, 0), 100);
    }

    private function itemInsuranceCategory(ReceptionVisitItem $item): string
    {
        return match ($item->type) {
            ReceptionVisitItem::TYPE_LAB => 'lab',
            ReceptionVisitItem::TYPE_RADIOLOGY => 'radiology',
            default => 'service',
        };
    }

    /**
     * @return array{0: float, 1: float} patient share, company share
     */
    private function insuranceSplit(
        ?InsuranceProvider $provider,
        float $gross,
        string $category = 'service',
        ?string $relationType = null,
        ?int $classId = null,
    ): array {
        $companyPercent = $this->insuranceCompanyPercent($provider, $category, $relationType, $classId);
        $companyAmount = round($gross * $companyPercent / 100, 2);
        $patientAmount = round($gross - $companyAmount, 2);

        return [$patientAmount, $companyAmount];
    }

    /**
     * Company share total for a set of items, honouring per-category coverages.
     */
    private function insuranceCompanyTotal(
        ?InsuranceProvider $provider,
        Collection $items,
        float $net,
        ?string $relationType = null,
        ?int $classId = null,
    ): float {
        if (! $provider || $net <= 0) {
            return 0.0;
        }

        $total = 0.0;
        foreach ($items as $item) {
            $percent = $this->insuranceCompanyPercent($provider, $this->itemInsuranceCategory($item), $relationType, $classId);
            $total += round((float) $item->net_price * $percent / 100, 2);
        }

        return round(min($total, $net), 2);
    }

    private function createClaim(
        ?Patient $patient,
        ?InsuranceProvider $provider,
        Invoice $invoice,
        float $companyAmount,
        $actor
    ): ?InsuranceClaim {
        if (! $patient || ! $provider || $companyAmount <= 0) {
            return null;
        }

        return InsuranceClaim::create([
            'claim_number' => $this->sequences->next('insurance_claim', 'CLM', 6),
            'patient_id' => $patient->id,
            'insurance_provider_id' => $provider->id,
            'invoice_id' => $invoice->id,
            'claimed_amount' => $companyAmount,
            'approved_amount' => 0,
            'status' => InsuranceClaim::STATUS_SUBMITTED,
            'notes' => 'Reception claim for receipt '.$invoice->invoice_number,
            'submitted_at' => now(),
            'created_by' => $actor->id,
        ]);
    }

    /**
     * @param  array<string, array{type: string, value: float}>  $discounts
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function applyDiscount(array $line, array $discounts, int $actorId): array
    {
        $key = $line['type'].':'.$line['reference_id'];
        $discount = $discounts[$key] ?? null;

        $line['discount_type'] = null;
        $line['discount_value'] = 0;
        $line['discount_amount'] = 0;
        $line['discounted_by'] = null;
        $line['net_price'] = $line['price'];

        if (! $discount) {
            return $line;
        }

        $amount = $discount['type'] === 'percent'
            ? round($line['price'] * $discount['value'] / 100, 2)
            : round($discount['value'], 2);
        $amount = min($line['price'], max(0, $amount));

        $line['discount_type'] = $discount['type'];
        $line['discount_value'] = $discount['value'];
        $line['discount_amount'] = $amount;
        $line['net_price'] = round($line['price'] - $amount, 2);
        $line['discounted_by'] = $actorId;

        return $line;
    }

    private function resolvePaymentMethod(int $paymentMethodId): PaymentMethod
    {
        $method = PaymentMethod::query()
            ->with('account:id,code,name_ar,name_en,type,is_active')
            ->findOrFail($paymentMethodId);

        if (! $method->account || ! $method->account->is_active) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['The selected payment method has no active account in the chart of accounts.'],
            ]);
        }

        return $method;
    }

    private function revenueAccountForService(Service $service): Account
    {
        return $this->resolveRevenueAccount($service->revenue_account_id ?: null, '4010');
    }

    private function resolveRevenueAccount(?int $accountId, string $fallbackCode): Account
    {
        $id = $accountId ?: Account::query()->where('code', $fallbackCode)->value('id');
        $account = $id ? Account::query()->whereKey($id)->where('is_active', true)->first() : null;

        if (! $account) {
            throw ValidationException::withMessages([
                'account' => ['No active revenue account is configured for this item.'],
            ]);
        }

        return $account;
    }

    private function resolveInsuranceReceivableAccount(): Account
    {
        $account = Account::query()
            ->where('code', '1014')
            ->where('is_active', true)
            ->first();

        if (! $account) {
            throw ValidationException::withMessages([
                'account' => ['No active insurance receivable account is configured.'],
            ]);
        }

        return $account;
    }

    private function resolvePatientReceivableAccount(): Account
    {
        $account = Account::query()
            ->where('code', '1013')
            ->where('is_active', true)
            ->first();

        if (! $account) {
            throw ValidationException::withMessages([
                'account' => ['No active patient receivable account is configured.'],
            ]);
        }

        return $account;
    }

    /**
     * Create an encounter for a service so the patient appears in the doctor's
     * encounter list inside the same department.
     */
    private function createRegistrationEncounter(
        Patient $patient,
        int $branchId,
        int $departmentId,
        ?int $doctorId,
        ?int $nurseId,
        $actor,
        ?string $serviceName = null
    ): Encounter {
        $dateKey = now()->format('Ymd');

        return Encounter::create([
            'encounter_number' => $this->sequences->next('encounter:'.$dateKey, 'ENC-'.$dateKey, 4),
            'patient_id' => $patient->id,
            'branch_id' => $branchId,
            'department_id' => $departmentId,
            'doctor_id' => $doctorId,
            'nurse_id' => $nurseId,
            'type' => Encounter::TYPE_OUTPATIENT,
            'status' => Encounter::STATUS_OPEN,
            'started_at' => now(),
            'chief_complaint' => $serviceName ? 'خدمة استقبال: '.$serviceName : null,
            'created_by' => $actor->id,
        ]);
    }

    private function createServiceEncounter(
        ReceptionVisit $visit,
        ?int $doctorId,
        ?int $nurseId,
        $actor,
        string $serviceName
    ): ?Encounter {
        if (! $doctorId && ! $nurseId) {
            return null;
        }

        return $this->createRegistrationEncounter(
            Patient::query()->findOrFail($visit->patient_id),
            (int) $visit->branch_id,
            (int) $visit->department_id,
            $doctorId,
            $nurseId,
            $actor,
            $serviceName,
        );
    }

    /**
     * Split each item's net amount so the sum of item shares matches the visit
     * totals exactly, which keeps the journal balanced after edits/deletes.
     *
     * @param  Collection<int, ReceptionVisitItem>  $items
     * @return array<int, array{patient: float, company: float}>
     */
    private function allocateItemShares(
        Collection $items,
        float $patientTotal,
        float $companyTotal,
        ?InsuranceProvider $provider = null,
        ?string $relationType = null,
        ?int $classId = null,
    ): array {
        $net = round((float) $items->sum(fn ($item) => (float) $item->net_price), 2);
        $rate = $net > 0 ? $companyTotal / $net : 0;
        $lastId = $items->last()?->id;
        $companyUsed = 0.0;
        $shares = [];

        foreach ($items as $item) {
            $itemNet = round((float) $item->net_price, 2);
            if ($provider) {
                $percent = $this->insuranceCompanyPercent($provider, $this->itemInsuranceCategory($item), $relationType, $classId);
                $company = $item->id === $lastId
                    ? round($companyTotal - $companyUsed, 2)
                    : round($itemNet * $percent / 100, 2);
            } else {
                $company = $item->id === $lastId
                    ? round($companyTotal - $companyUsed, 2)
                    : round($itemNet * $rate, 2);
            }
            $company = max(0, min($itemNet, $company));
            $companyUsed = round($companyUsed + $company, 2);

            $shares[$item->id] = [
                'patient' => round($itemNet - $company, 2),
                'company' => $company,
            ];
        }

        return $shares;
    }

    private function visitEditable(ReceptionVisit $visit): bool
    {
        if ((bool) Setting::get('reception_allow_edit_previous_shifts', false)) {
            return true;
        }

        $current = $this->currentOpenShift((int) $visit->branch_id);

        return $current !== null && (int) $current->id === (int) $visit->reception_shift_id;
    }

    private function assertVisitEditable(Request $request, ReceptionVisit $visit): void
    {
        $user = $request->user();

        abort_unless(
            $user?->hasAnyPermission([Permissions::RECEPTION_MANAGE, Permissions::PAYMENTS_COLLECT]) ?? false,
            403,
            'You cannot modify reception charges.'
        );

        // A receptionist can only change visits inside a department they
        // opened themselves. Supervisors receive the override permission.
        $session = $visit->departmentSession;
        if (
            $user &&
            $session &&
            (int) $session->opened_by !== (int) $user->id &&
            ! $user->hasPermission(Permissions::RECEPTION_DEPARTMENTS_OVERRIDE)
        ) {
            abort(403, 'This department is open by another user.');
        }

        abort_if(
            ! $this->visitEditable($visit),
            422,
            'This visit belongs to a closed shift. Enable previous-shift editing in general settings first.'
        );
    }

    /**
     * Recalculate a visit after an item is edited/deleted and mirror the effect
     * into the invoice, payment, insurance claim and posted journal entry.
     */
    private function rebuildVisitFinancials(ReceptionVisit $visit): void
    {
        $items = $visit->items()->get();
        $provider = $visit->insuranceProvider;

        $gross = round((float) $items->sum(fn ($item) => (float) $item->price), 2);
        $discount = round((float) $items->sum(fn ($item) => (float) $item->discount_amount), 2);
        $net = round($gross - $discount, 2);
        $relationType = $this->activeInsuranceRelationType($visit->patient, $provider?->id);
        $classId = $this->activeInsuranceClassId($visit->patient, $provider?->id);
        $companyAmount = $this->insuranceCompanyTotal($provider, $items, $net, $relationType, $classId);
        $patientAmount = round($net - $companyAmount, 2);
        $shares = $this->allocateItemShares($items, $patientAmount, $companyAmount, $provider, $relationType, $classId);

        foreach ($items as $item) {
            $item->update([
                'patient_amount' => $shares[$item->id]['patient'],
                'insurance_amount' => $shares[$item->id]['company'],
            ]);
        }

        $visit->update([
            'service_price' => $gross,
            'amount' => $patientAmount,
            'patient_amount' => $patientAmount,
            'insurance_company_amount' => $companyAmount,
            'discount_amount' => $discount,
        ]);

        $payments = Payment::query()
            ->where('reference', $visit->receipt_number)
            ->when($visit->invoice_id, fn ($query) => $query->where('invoice_id', $visit->invoice_id))
            ->orderBy('id')
            ->get();

        // Keep item-linked payments in sync with the recomputed patient shares
        // (for example when a discount is applied after the item was paid).
        foreach ($items as $item) {
            $linked = $payments
                ->where('reception_visit_item_id', $item->id)
                ->values();

            if ($linked->isEmpty()) {
                if ((float) $item->paid_amount > (float) $item->patient_amount + 0.01) {
                    $item->update(['paid_amount' => (float) $item->patient_amount]);
                }

                continue;
            }

            $paid = round((float) $linked->sum('amount'), 2);
            $target = round(min($paid, (float) $item->patient_amount), 2);
            $excess = round($paid - $target, 2);

            if ($excess > 0.01) {
                foreach ($linked->reverse() as $payment) {
                    if ($excess <= 0.01) {
                        break;
                    }

                    $amount = round((float) $payment->amount, 2);
                    $take = min($excess, $amount);
                    $newAmount = round($amount - $take, 2);

                    if ($newAmount <= 0.01) {
                        $payment->delete();
                    } else {
                        $payment->update(['amount' => $newAmount]);
                    }

                    $excess = round($excess - $take, 2);
                }
            }

            if (abs((float) $item->paid_amount - $target) > 0.01) {
                $item->update(['paid_amount' => $target]);
            }
        }

        $payments = Payment::query()
            ->where('reference', $visit->receipt_number)
            ->when($visit->invoice_id, fn ($query) => $query->where('invoice_id', $visit->invoice_id))
            ->orderBy('id')
            ->get();
        $paidTotal = round((float) $payments->sum('amount'), 2);

        $methodMap = $payments->isNotEmpty()
            ? PaymentMethod::query()->whereIn('code', $payments->pluck('method')->unique()->all())->get()->keyBy('code')
            : collect();

        $collectedSplits = [];
        foreach ($payments->groupBy('method') as $code => $rows) {
            $method = $methodMap->get($code);
            if (! $method) {
                continue;
            }
            $collectedSplits[] = [
                'method' => $method,
                'amount' => round((float) $rows->sum('amount'), 2),
            ];
        }

        if ($collectedSplits === []) {
            $visit->update([
                'payment_id' => null,
                'payment_number' => null,
                'payment_splits' => null,
                'payment_method_id' => null,
                'payment_method_code' => null,
                'payment_method_name_ar' => null,
                'payment_method_name_en' => null,
            ]);
        } else {
            $firstPayment = $payments->first();
            $firstMethod = $collectedSplits[0]['method'];
            $visit->update([
                'payment_id' => $firstPayment?->id,
                'payment_number' => $firstPayment?->payment_number,
                'payment_splits' => $this->serializePaymentSplits($collectedSplits),
                'payment_method_id' => $firstMethod->id,
                'payment_method_code' => $firstMethod->code,
                'payment_method_name_ar' => $firstMethod->name_ar,
                'payment_method_name_en' => $firstMethod->name_en,
            ]);
        }

        $unpaidPatientShare = max(0, round($patientAmount - $paidTotal, 2));

        if ($visit->invoice_id) {
            $visit->invoice()->update([
                'subtotal' => $gross,
                'discount' => $discount,
                'total' => $net,
                'paid' => $paidTotal,
                'balance' => max(0, round($net - $paidTotal, 2)),
                'status' => $unpaidPatientShare > 0.01
                    ? ($paidTotal > 0.01 ? Invoice::STATUS_PARTIAL : Invoice::STATUS_ISSUED)
                    : ($companyAmount > 0.01 ? Invoice::STATUS_PARTIAL : Invoice::STATUS_PAID),
            ]);
        }

        if ($visit->insurance_claim_id) {
            if ($companyAmount <= 0) {
                InsuranceClaim::query()->whereKey($visit->insurance_claim_id)->delete();
                $visit->update(['insurance_claim_id' => null]);
            } else {
                InsuranceClaim::query()->whereKey($visit->insurance_claim_id)->update(['claimed_amount' => $companyAmount]);
            }
        }

        $entry = JournalEntry::query()
            ->where('reference_type', 'RECEPTION_VISIT')
            ->where('reference_id', $visit->id)
            ->first();

        if ($entry) {
            $entry->lines()->delete();
            $entry->delete();
        }

        if ($items->isEmpty()) {
            return;
        }

        $description = 'إيصال استقبال: '.$items->first()->name_ar.' - '.$visit->patient?->full_name_ar;
        $entry = JournalEntry::create([
            'entry_number' => $this->sequences->next('journal_entry', 'JE', 6),
            'entry_date' => $visit->queue_date?->toDateString() ?: today()->toDateString(),
            'description' => $description,
            'reference_type' => 'RECEPTION_VISIT',
            'reference_id' => $visit->id,
            'status' => 'posted',
            'posted_by' => $visit->collected_by,
        ]);

        foreach ($collectedSplits as $split) {
            if ($split['amount'] <= 0) {
                continue;
            }
            $entry->lines()->create([
                'account_id' => $split['method']->account_id,
                'debit' => round((float) $split['amount'], 2),
                'credit' => 0,
                'description' => 'تحصيل: '.$split['method']->name_ar,
                'reference_type' => 'RECEPTION_VISIT',
                'reference_id' => $visit->id,
            ]);
        }

        if ($unpaidPatientShare > 0.01) {
            $entry->lines()->create([
                'account_id' => $this->resolvePatientReceivableAccount()->id,
                'debit' => $unpaidPatientShare,
                'credit' => 0,
                'description' => 'مدين المريض: '.$visit->patient?->full_name_ar,
                'reference_type' => 'RECEPTION_VISIT',
                'reference_id' => $visit->id,
            ]);
        }

        foreach ($items as $item) {
            $share = $shares[$item->id];

            if ($share['company'] > 0 && $provider) {
                $entry->lines()->create([
                    'account_id' => $this->resolveInsuranceReceivableAccount()->id,
                    'debit' => $share['company'],
                    'credit' => 0,
                    'description' => 'مطالبة شركة تأمين: '.$provider->name,
                    'reference_type' => 'RECEPTION_VISIT_ITEM',
                    'reference_id' => $item->id,
                ]);
            }

            if ((float) $item->net_price > 0) {
                $entry->lines()->create([
                    'account_id' => $item->revenue_account_id,
                    'debit' => 0,
                    'credit' => round((float) $item->net_price, 2),
                    'description' => $description,
                    'reference_type' => 'RECEPTION_VISIT_ITEM',
                    'reference_id' => $item->id,
                ]);
            }
        }
    }

    /**
     * @param  array<int, float>  $credits
     * @param  Collection<int, ReceptionVisitItem>|null  $items
     * @param  array<int, array{method: PaymentMethod, amount: float}>  $paymentSplits
     */
    private function postPaymentJournal(
        ReceptionVisit $visit,
        ?PaymentMethod $paymentMethod,
        array $credits,
        $actor,
        string $description,
        ?InsuranceProvider $provider,
        float $companyAmount,
        ?Collection $items = null,
        array $paymentSplits = []
    ): void {
        $entry = JournalEntry::create([
            'entry_number' => $this->sequences->next('journal_entry', 'JE', 6),
            'entry_date' => $visit->queue_date?->toDateString() ?: today()->toDateString(),
            'description' => $description,
            'reference_type' => 'RECEPTION_VISIT',
            'reference_id' => $visit->id,
            'status' => 'posted',
            'posted_by' => $actor->id,
        ]);

        $patientAmount = round((float) $visit->patient_amount, 2);
        $splits = $paymentSplits !== []
            ? $paymentSplits
            : ($paymentMethod && $patientAmount > 0
                ? [['method' => $paymentMethod, 'amount' => $patientAmount]]
                : []);

        foreach ($splits as $split) {
            if ($split['amount'] <= 0) {
                continue;
            }
            $entry->lines()->create([
                'account_id' => $split['method']->account_id,
                'debit' => round((float) $split['amount'], 2),
                'credit' => 0,
                'description' => 'تحصيل: '.$split['method']->name_ar,
                'reference_type' => 'RECEPTION_VISIT',
                'reference_id' => $visit->id,
            ]);
        }

        if ($splits === [] && $patientAmount > 0) {
            $entry->lines()->create([
                'account_id' => $this->resolvePatientReceivableAccount()->id,
                'debit' => $patientAmount,
                'credit' => 0,
                'description' => 'مدين المريض: '.$visit->patient?->full_name_ar,
                'reference_type' => 'RECEPTION_VISIT',
                'reference_id' => $visit->id,
            ]);
        }

        if ($items && $items->isNotEmpty()) {
            $shares = $this->allocateItemShares(
                $items,
                $patientAmount,
                $companyAmount,
                $provider,
                $this->activeInsuranceRelationType($visit->patient, $provider?->id),
                $this->activeInsuranceClassId($visit->patient, $provider?->id),
            );

            foreach ($items as $item) {
                $share = $shares[$item->id];
                $itemDescription = $description ?: 'إيصال استقبال: '.$item->name_ar;

                if ($share['company'] > 0 && $provider) {
                    $entry->lines()->create([
                        'account_id' => $this->resolveInsuranceReceivableAccount()->id,
                        'debit' => $share['company'],
                        'credit' => 0,
                        'description' => 'مطالبة شركة تأمين: '.$provider->name,
                        'reference_type' => 'RECEPTION_VISIT_ITEM',
                        'reference_id' => $item->id,
                    ]);
                }

                if ((float) $item->net_price > 0) {
                    $entry->lines()->create([
                        'account_id' => $item->revenue_account_id,
                        'debit' => 0,
                        'credit' => round((float) $item->net_price, 2),
                        'description' => $itemDescription,
                        'reference_type' => 'RECEPTION_VISIT_ITEM',
                        'reference_id' => $item->id,
                    ]);
                }
            }

            return;
        }

        if ($companyAmount > 0 && $provider) {
            $entry->lines()->create([
                'account_id' => $this->resolveInsuranceReceivableAccount()->id,
                'debit' => $companyAmount,
                'credit' => 0,
                'description' => 'مطالبة شركة تأمين: '.$provider->name,
            ]);
        }

        foreach ($credits as $accountId => $amount) {
            if ($amount <= 0) {
                continue;
            }

            $entry->lines()->create([
                'account_id' => $accountId,
                'debit' => 0,
                'credit' => round((float) $amount, 2),
                'description' => $description,
            ]);
        }
    }

    private function receiptPayload(ReceptionVisit $visit): array
    {
        $visit->load([
            'patient:id,mrn,first_name_ar,last_name_ar,first_name_en,last_name_en,gender,age,phone,address',
            'patient.insurances:id,patient_id,insurance_provider_id,status,policy_number,guarantor_name,insurance_relation_type,insurance_subsidiary_id,insurance_class_id',
            'patient.insurances.insuranceClass:id,name,company_share_percent,patient_share_percent',
            'branch:id,name_ar,name_en',
            'department:id,name_ar,name_en',
            'service:id,code,name_ar,name_en',
            'paymentMethod:id,code,name_ar,name_en,account_id',
            'insuranceProvider:id,code,name,coverage_percent',
            'insuranceClaim:id,claim_number,status,claimed_amount',
            'shift:id,shift_number',
            'collector:id,name,username',
            'invoice:id,invoice_number',
            'payment:id,payment_number,method',
            'items.doctor:id,name,username',
            'items.nurse:id,name,username',
        ]);

        $patient = $visit->patient;
        $department = $visit->department;
        $service = $visit->service;

        $nurseIds = $visit->items
            ->flatMap(fn (ReceptionVisitItem $item) => $item->nurse_ids ?? [])
            ->filter()
            ->unique()
            ->values()
            ->all();
        $nurseNames = $nurseIds !== []
            ? User::query()->whereIn('id', $nurseIds)->pluck('name', 'id')
            : collect();

        $payments = $visit->invoice_id
            ? Payment::query()
                ->where('invoice_id', $visit->invoice_id)
                ->where('reference', $visit->receipt_number)
                ->with('collector:id,name,username')
                ->orderBy('id')
                ->get()
            : collect();
        // When a different user collects the payment, the receipt should name
        // the actual collector rather than whoever registered the visit.
        $receiptCollector = $payments->last()?->collector ?: $visit->collector;
        $paymentMethodMap = $payments->isNotEmpty()
            ? PaymentMethod::query()->whereIn('code', $payments->pluck('method')->unique()->all())->get()->keyBy('code')
            : collect();
        $activeInsurance = $patient?->insurances->firstWhere('status', 'active');

        return [
            'id' => $visit->id,
            'receipt_number' => $visit->receipt_number,
            'registration_number' => $visit->registration_number,
            'is_editable' => $this->visitEditable($visit),
            'kind' => $visit->kind,
            'parent_visit_id' => $visit->parent_visit_id,
            'shift_id' => $visit->reception_shift_id,
            'shift_number' => $visit->shift?->shift_number,
            'queue_ticket_id' => $visit->queue_ticket_id,
            'queue_number' => $visit->queue_number,
            'queue_label' => $visit->queue_prefix
                ? $visit->queue_prefix.str_pad((string) $visit->queue_number, 3, '0', STR_PAD_LEFT)
                : (string) $visit->queue_number,
            'queue_status' => $visit->queueTicket?->status,
            'queue_date' => $visit->queue_date?->toDateString(),
            'patient' => [
                'id' => $patient?->id,
                'mrn' => $patient?->mrn,
                'name_ar' => $patient?->full_name_ar,
                'name_en' => $patient?->full_name_en,
                'gender' => $patient?->gender,
                'age' => $patient?->age,
                'phone' => $patient?->phone,
                'address' => $patient?->address,
                'insurance_provider_id' => $activeInsurance?->insurance_provider_id ?? null,
                'policy_number' => $activeInsurance?->policy_number,
                'guarantor_name' => $activeInsurance?->guarantor_name,
                'insurance_relation_type' => $activeInsurance?->insurance_relation_type,
                'insurance_subsidiary_id' => $activeInsurance?->insurance_subsidiary_id,
                'insurance_class_id' => $activeInsurance?->insurance_class_id,
                'insurance_class_name' => $activeInsurance?->insuranceClass?->name,
            ],
            'patient_name' => $patient?->full_name_ar,
            'department' => [
                'id' => $department?->id,
                'name_ar' => $department?->name_ar,
                'name_en' => $department?->name_en,
            ],
            'department_name' => $department?->name_ar,
            'service' => $service ? [
                'id' => $service->id,
                'code' => $visit->service_code ?: $service->code,
                'name_ar' => $visit->service_name_ar,
                'name_en' => $visit->service_name_en ?: $service->name_en,
            ] : null,
            'service_name' => $visit->service_name_ar,
            'service_price' => $visit->service_price,
            'amount' => $visit->amount,
            'patient_amount' => $visit->patient_amount,
            'insurance_company_amount' => $visit->insurance_company_amount,
            'discount_amount' => $visit->discount_amount,
            'insurance_provider' => $visit->insuranceProvider ? [
                'id' => $visit->insuranceProvider->id,
                'code' => $visit->insuranceProvider->code,
                'name' => $visit->insuranceProvider->name,
                'coverage_percent' => $visit->insuranceProvider->coverage_percent,
                'patient_share_percent' => $visit->insuranceProvider->patient_share_percent,
                'company_share_percent' => $visit->insuranceProvider->company_share_percent,
                'classes' => $visit->insuranceProvider->classes?->map(fn ($class) => [
                    'id' => $class->id,
                    'name' => $class->name,
                    'patient_share_percent' => $class->patient_share_percent,
                    'company_share_percent' => $class->company_share_percent,
                ])->values()->all(),
            ] : null,
            'insurance_claim_number' => $visit->insuranceClaim?->claim_number,
            'items' => $visit->items->map(fn (ReceptionVisitItem $item) => [
                'id' => $item->id,
                'type' => $item->type,
                'code' => $item->code,
                'name_ar' => $item->name_ar,
                'name_en' => $item->name_en,
                'price' => $item->price,
                'discount_type' => $item->discount_type,
                'discount_value' => $item->discount_value,
                'discount_amount' => $item->discount_amount,
                'net_price' => $item->net_price,
                'patient_amount' => $item->patient_amount,
                'paid_amount' => $item->paid_amount,
                'insurance_amount' => $item->insurance_amount,
                'quantity' => $item->quantity,
                'reference_id' => $item->reference_id,
                'reference_number' => $item->reference_number,
                'doctor_id' => $item->doctor_id,
                'doctor_name' => $item->doctor?->name,
                'nurse_id' => $item->nurse_id,
                'nurse_name' => $item->nurse?->name,
                'nurse_ids' => array_values(array_map('intval', $item->nurse_ids ?? [])),
                'nurse_names' => collect($item->nurse_ids ?? [])
                    ->map(fn ($id) => $nurseNames->get((int) $id))
                    ->filter()
                    ->values()
                    ->all(),
                'encounter_id' => $item->encounter_id,
            ])->values()->all(),
            'payment_method' => $visit->paymentMethod ? [
                'id' => $visit->paymentMethod->id,
                'code' => $visit->payment_method_code,
                'name_ar' => $visit->payment_method_name_ar,
                'name_en' => $visit->payment_method_name_en ?: $visit->paymentMethod->name_en,
            ] : null,
            'payment_method_name' => $visit->payment_method_name_ar,
            'invoice_number' => $visit->invoice?->invoice_number,
            'payment_number' => $visit->payment?->payment_number,
            'payments' => $payments->map(fn (Payment $payment) => [
                'id' => $payment->id,
                'payment_number' => $payment->payment_number,
                'reception_visit_item_id' => $payment->reception_visit_item_id,
                'code' => $payment->method,
                'name_ar' => $paymentMethodMap->get($payment->method)?->name_ar ?: $payment->method,
                'name_en' => $paymentMethodMap->get($payment->method)?->name_en,
                'amount' => $payment->amount,
                'collector' => $payment->collector ? [
                    'id' => $payment->collector->id,
                    'name' => $payment->collector->name,
                    'username' => $payment->collector->username,
                ] : null,
            ])->values()->all(),
            'collected_by' => [
                'id' => $receiptCollector?->id,
                'name' => $receiptCollector?->name,
                'username' => $receiptCollector?->username,
            ],
            'collected_by_name' => $receiptCollector?->name ?: $receiptCollector?->username ?: '—',
            'notes' => $visit->notes,
            'created_at' => $visit->created_at?->toIso8601String(),
        ];
    }

    private function shiftBrief(ReceptionShift $shift): array
    {
        $shift->loadMissing(['opener:id,name,username', 'closer:id,name,username']);

        return [
            'id' => $shift->id,
            'shift_number' => $shift->shift_number,
            'branch_id' => $shift->branch_id,
            'shift_date' => $shift->shift_date?->toDateString(),
            'status' => $shift->status,
            'opened_at' => $shift->opened_at?->toIso8601String(),
            'closed_at' => $shift->closed_at?->toIso8601String(),
            'opened_by_name' => $shift->opener?->name ?: $shift->opener?->username,
            'closed_by_name' => $shift->closer?->name ?: $shift->closer?->username,
            'opening_balance' => $shift->opening_balance,
        ];
    }

    /**
     * @return array{doctor: float, nurse: float}
     */
    private function serviceEntitlements(Service $service, float $net, bool $insured): array
    {
        $rules = $service->relationLoaded('entitlements')
            ? $service->entitlements
            : $service->loadMissing('entitlements')->entitlements;

        $amount = fn (string $mode, float $value): float => round(
            $mode === 'fixed' ? $value : $net * $value / 100,
            2,
        );

        $resolve = function (string $type) use ($rules, $service, $insured, $amount): float {
            $rule = $rules->firstWhere('staff_type', $type);

            if ($rule) {
                $mode = $insured && $rule->insured_due_mode
                    ? (string) $rule->insured_due_mode
                    : (string) ($rule->due_mode ?: 'percent');
                $value = $insured && $rule->insured_due_mode
                    ? (float) ($rule->insured_due_value ?? $rule->due_value ?? 0)
                    : (float) ($rule->due_value ?? 0);

                return $amount($mode, $value);
            }

            // Fallback for catalog rows created before dynamic entitlements.
            $mode = $insured && $service->{$type.'_insured_due_mode'}
                ? (string) $service->{$type.'_insured_due_mode'}
                : (string) ($service->{$type.'_due_mode'} ?: 'percent');
            $value = $insured && $service->{$type.'_insured_due_mode'}
                ? (float) ($service->{$type.'_insured_due_value'} ?? $service->{$type.'_due_value'} ?? 100)
                : (float) ($service->{$type.'_due_value'} ?? 100);

            return $amount($mode, $value);
        };

        return [
            'doctor' => max(0, $resolve('doctor')),
            'nurse' => max(0, $resolve('nurse')),
        ];
    }

    private function staffShiftEntitlement(int $branchId, ReceptionShift $shift, int $staffId): float
    {
        $visits = $shift->visits()->with(['items'])->get();

        $total = 0.0;
        foreach ($visits as $visit) {
            foreach ($visit->items as $item) {
                if ($item->type !== ReceptionVisitItem::TYPE_SERVICE) {
                    continue;
                }

                $net = round((float) $item->net_price, 2);
                if ($net <= 0) {
                    continue;
                }

                $service = $item->reference_id ? Service::query()->with('entitlements')->find($item->reference_id) : null;
                $insured = $visit->insurance_provider_id !== null
                    || (float) $visit->insurance_company_amount > 0
                    || (float) $item->insurance_amount > 0;
                $dues = $service ? $this->serviceEntitlements($service, $net, $insured) : ['doctor' => $net, 'nurse' => $net];

                $doctorId = ! empty($item->doctor_id) ? (int) $item->doctor_id : null;
                $nurseIds = array_values(array_unique(array_filter(array_map(
                    'intval',
                    array_merge($item->nurse_ids ?? [], $item->nurse_id ? [(int) $item->nurse_id] : []),
                ))));

                if ($doctorId && $doctorId === $staffId) {
                    $total += (float) $dues['doctor'];
                }

                foreach ($nurseIds as $nurseId) {
                    if ($nurseId === $staffId) {
                        $total += (float) round($dues['nurse'] / count($nurseIds), 2);
                    }
                }
            }
        }

        return round($total, 2);
    }

    private function shiftSummary(ReceptionShift $shift, $viewer = null, bool $mine = false): array
    {
        $shift->loadMissing(['opener:id,name,username', 'closer:id,name,username', 'branch:id,name_ar,name_en']);
        $shift->loadCount(['visits', 'departmentSessions']);

        $seeAll = ! $mine || ! $viewer || $viewer->hasPermission(Permissions::RECEPTION_DEPARTMENTS_OVERRIDE);

        $openDepartments = $shift->departmentSessions()
            ->where('status', ReceptionDepartmentSession::STATUS_OPEN)
            ->when(! $seeAll, fn ($query) => $query->where('opened_by', $viewer->id))
            ->with('department:id,name_ar,name_en', 'opener:id,name,username', 'doctor:id,name,username', 'nurse:id,name,username')
            ->orderBy('id')
            ->get();

        $visitsQuery = $shift->visits()->with([
            'paymentMethod:id,code,name_ar,name_en',
            'collector:id,name,username',
            'department:id,name_ar,name_en',
            'insuranceProvider:id,code,name',
            'items',
        ]);

        if (! $seeAll) {
            $visitsQuery->whereHas('departmentSession', fn ($query) => $query->where('opened_by', $viewer->id));
        }

        $visits = $visitsQuery->orderBy('id')->get();

        $paymentRows = Payment::query()
            ->whereIn('invoice_id', $visits->pluck('invoice_id')->filter()->unique()->all())
            ->whereIn('reference', $visits->pluck('receipt_number')->filter()->unique()->all())
            ->with('collector:id,name,username')
            ->orderBy('id')
            ->get()
            ->groupBy('invoice_id');
        $paymentMethodMap = PaymentMethod::query()
            ->whereIn('code', $paymentRows->flatten()->pluck('method')->filter()->unique()->all())
            ->get()
            ->keyBy('code');

        $byPaymentMethod = [];
        $byUser = [];
        $byDepartment = [];
        $byInsuranceProvider = [];
        $byStaff = [];
        $staffTotals = [];

        $gross = 0;
        $discount = 0;
        $patientTotal = 0;
        $collectedTotal = 0;
        $outstandingTotal = 0;
        $paidReceipts = 0;
        $unpaidReceipts = 0;
        $insuranceTotal = 0;

        $serviceIds = $visits
            ->flatMap(fn (ReceptionVisit $visit) => $visit->items
                ->where('type', ReceptionVisitItem::TYPE_SERVICE)
                ->pluck('reference_id'))
            ->filter()
            ->unique()
            ->all();
        $services = $serviceIds !== []
            ? Service::query()->with('entitlements')->whereIn('id', $serviceIds)->get()->keyBy('id')
            : collect();

        foreach ($visits as $visit) {
            $itemGross = $visit->items->sum(fn ($item) => (float) $item->price);
            $itemDiscount = $visit->items->sum(fn ($item) => (float) $item->discount_amount);
            $gross += $itemGross > 0 ? $itemGross : (float) $visit->service_price;
            $discount += $itemDiscount > 0 ? $itemDiscount : (float) $visit->discount_amount;

            $patientAmount = round((float) $visit->patient_amount, 2);
            $insuranceAmount = round((float) $visit->insurance_company_amount, 2);
            $visitPayments = ($visit->invoice_id ? $paymentRows->get($visit->invoice_id, collect()) : collect())
                ->where('reference', $visit->receipt_number)
                ->values();
            $visitCollected = round((float) $visitPayments->sum('amount'), 2);
            $visitOutstanding = round(max(0, $patientAmount - $visitCollected), 2);

            $patientTotal += $patientAmount;
            $collectedTotal += $visitCollected;
            $outstandingTotal += $visitOutstanding;
            $insuranceTotal += $insuranceAmount;
            if ($visitPayments->isNotEmpty()) {
                $paidReceipts += 1;
            }
            if ($visitOutstanding > 0.01) {
                $unpaidReceipts += 1;
            }

            foreach ($visitPayments as $payment) {
                $method = $paymentMethodMap->get($payment->method);
                $methodKey = $method?->id ?: 'none';
                if (! isset($byPaymentMethod[$methodKey])) {
                    $byPaymentMethod[$methodKey] = [
                        'id' => $method?->id,
                        'code' => $method?->code ?: $payment->method ?: 'none',
                        'name_ar' => $method?->name_ar ?: ($payment->method ?: 'بدون تحصيل'),
                        'name_en' => $method?->name_en ?: ($payment->method ?: 'No collection'),
                        'amount' => 0,
                        'count' => 0,
                    ];
                }
                $byPaymentMethod[$methodKey]['amount'] += (float) $payment->amount;
                $byPaymentMethod[$methodKey]['count'] += 1;

                $user = $payment->collector;
                $userKey = $user?->id ?: 'none';
                if (! isset($byUser[$userKey])) {
                    $byUser[$userKey] = [
                        'id' => $user?->id,
                        'name' => $user?->name ?: $user?->username ?: '—',
                        'username' => $user?->username ?: '',
                        'amount' => 0,
                        'count' => 0,
                        'by_payment_method' => [],
                    ];
                }
                $byUser[$userKey]['amount'] += (float) $payment->amount;
                $byUser[$userKey]['count'] += 1;
                if (! isset($byUser[$userKey]['by_payment_method'][$methodKey])) {
                    $byUser[$userKey]['by_payment_method'][$methodKey] = [
                        'id' => $method?->id,
                        'code' => $method?->code ?: $payment->method ?: 'none',
                        'name_ar' => $method?->name_ar ?: ($payment->method ?: 'بدون تحصيل'),
                        'name_en' => $method?->name_en ?: ($payment->method ?: 'No collection'),
                        'amount' => 0,
                        'count' => 0,
                    ];
                }
                $byUser[$userKey]['by_payment_method'][$methodKey]['amount'] += (float) $payment->amount;
                $byUser[$userKey]['by_payment_method'][$methodKey]['count'] += 1;
            }

            if ($visitPayments->isEmpty() && $visitOutstanding > 0.01) {
                if (! isset($byPaymentMethod['none'])) {
                    $byPaymentMethod['none'] = [
                        'id' => null,
                        'code' => 'none',
                        'name_ar' => 'بدون تحصيل',
                        'name_en' => 'No collection',
                        'amount' => 0,
                        'count' => 0,
                    ];
                }
                $byPaymentMethod['none']['amount'] += $visitOutstanding;
                $byPaymentMethod['none']['count'] += 1;
            }

            $department = $visit->department;
            $departmentKey = $department?->id ?: 'none';
            if (! isset($byDepartment[$departmentKey])) {
                $byDepartment[$departmentKey] = [
                    'id' => $department?->id,
                    'name_ar' => $department?->name_ar ?: '—',
                    'name_en' => $department?->name_en,
                    'amount' => 0,
                    'count' => 0,
                ];
            }
            $byDepartment[$departmentKey]['amount'] += $patientAmount;
            $byDepartment[$departmentKey]['count'] += 1;

            $provider = $visit->insuranceProvider;
            if ($provider && $insuranceAmount > 0) {
                if (! isset($byInsuranceProvider[$provider->id])) {
                    $byInsuranceProvider[$provider->id] = [
                        'id' => $provider->id,
                        'name' => $provider->name,
                        'amount' => 0,
                        'count' => 0,
                    ];
                }
                $byInsuranceProvider[$provider->id]['amount'] += $insuranceAmount;
                $byInsuranceProvider[$provider->id]['count'] += 1;
            }

            $visitStaffSeen = [];
            foreach ($visit->items as $item) {
                if ($item->type !== ReceptionVisitItem::TYPE_SERVICE) {
                    continue;
                }

                $net = round((float) $item->net_price, 2);
                if ($net <= 0) {
                    continue;
                }

                $service = $item->reference_id ? $services->get((int) $item->reference_id) : null;
                $insured = $visit->insurance_provider_id !== null
                    || (float) $visit->insurance_company_amount > 0
                    || (float) $item->insurance_amount > 0;
                $dues = $service
                    ? $this->serviceEntitlements($service, $net, $insured)
                    : ['doctor' => $net, 'nurse' => $net];

                $doctorId = ! empty($item->doctor_id) ? (int) $item->doctor_id : null;
                $nurseIds = array_values(array_unique(array_filter(array_map(
                    'intval',
                    array_merge($item->nurse_ids ?? [], $item->nurse_id ? [$item->nurse_id] : []),
                ))));

                if ($doctorId) {
                    if (! isset($staffTotals[$doctorId])) {
                        $staffTotals[$doctorId] = [
                            'role' => 'doctor',
                            'amount' => 0,
                            'count' => 0,
                            'patients' => 0,
                            'department_id' => $department?->id ?: null,
                            'department_name_ar' => $department?->name_ar ?: null,
                            'department_name_en' => $department?->name_en ?: null,
                        ];
                    }
                    $staffTotals[$doctorId]['amount'] += $dues['doctor'];
                    $staffTotals[$doctorId]['count'] += 1;
                    if (! isset($visitStaffSeen[$doctorId])) {
                        $visitStaffSeen[$doctorId] = true;
                        $staffTotals[$doctorId]['patients'] += 1;
                    }
                }

                if ($nurseIds !== []) {
                    $nurseShare = round($dues['nurse'] / count($nurseIds), 2);
                    foreach ($nurseIds as $nurseId) {
                        if (! isset($staffTotals[$nurseId])) {
                            $staffTotals[$nurseId] = [
                                'role' => 'nurse',
                                'amount' => 0,
                                'count' => 0,
                                'patients' => 0,
                                'department_id' => $department?->id ?: null,
                                'department_name_ar' => $department?->name_ar ?: null,
                                'department_name_en' => $department?->name_en ?: null,
                            ];
                        }
                        $staffTotals[$nurseId]['amount'] += $nurseShare;
                        $staffTotals[$nurseId]['count'] += 1;
                        if (! isset($visitStaffSeen[$nurseId])) {
                            $visitStaffSeen[$nurseId] = true;
                            $staffTotals[$nurseId]['patients'] += 1;
                        }
                    }
                }
            }
        }

        $staffUsers = $staffTotals !== []
            ? User::query()
                ->with(['roles:id,name', 'salaryAccount:id,code,name_ar,name_en'])
                ->whereIn('id', array_keys($staffTotals))
                ->get(['id', 'name', 'staff_type', 'specialty', 'salary_mode', 'salary_account_id'])
                ->keyBy('id')
            : collect();
        foreach ($staffTotals as $staffId => $entry) {
            $staffUser = $staffUsers->get($staffId);

            // Only real clinical staff earn entitlements. Administrative
            // accounts (e.g. the system manager) must never be listed here.
            $clinicalRoles = ['doctor', 'medical_director', 'nurse', 'metron'];
            $isClinical = $staffUser
                && (in_array($staffUser->staff_type, ['doctor', 'nurse'], true)
                    || $staffUser->roles->whereIn('name', $clinicalRoles)->isNotEmpty());
            if (! $isClinical) {
                continue;
            }

            $byStaff[] = [
                'id' => (int) $staffId,
                'name' => $staffUser?->name ?: '—',
                'role' => $entry['role'],
                'staff_type' => $staffUser?->staff_type,
                'specialty' => $staffUser?->specialty,
                'salary_mode' => $staffUser?->salary_mode,
                'salary_account_id' => $staffUser?->salary_account_id,
                'salary_account' => $staffUser?->salaryAccount ? [
                    'id' => $staffUser->salaryAccount->id,
                    'code' => $staffUser->salaryAccount->code,
                    'name_ar' => $staffUser->salaryAccount->name_ar,
                    'name_en' => $staffUser->salaryAccount->name_en,
                ] : null,
                'amount' => round((float) $entry['amount'], 2),
                'count' => (int) $entry['count'],
                'patients' => (int) ($entry['patients'] ?? 0),
                'department_id' => isset($staffTotals[$staffId]['department_id']) ? (int) $staffTotals[$staffId]['department_id'] : null,
                'department_name_ar' => $staffTotals[$staffId]['department_name_ar'] ?? null,
                'department_name_en' => $staffTotals[$staffId]['department_name_en'] ?? null,
            ];
        }

        return [
            'shift' => $this->shiftBrief($shift),
            'can_close' => $shift->status === ReceptionShift::STATUS_OPEN && $openDepartments->isEmpty(),
            'open_departments' => $openDepartments->map(fn (ReceptionDepartmentSession $session) => [
                'id' => $session->id,
                'department_id' => $session->department_id,
                'name_ar' => $session->department?->name_ar,
                'name_en' => $session->department?->name_en,
                'doctor_id' => $session->doctor_id,
                'doctor_name' => $session->doctor?->name ?: $session->doctor?->username,
                'nurse_id' => $session->nurse_id,
                'nurse_name' => $session->nurse?->name ?: $session->nurse?->username,
                'opened_by_name' => $session->opener?->name ?: $session->opener?->username,
                'opened_at' => $session->opened_at?->toIso8601String(),
            ])->values()->all(),
            'totals' => [
                'gross' => round($gross, 2),
                'discount' => round($discount, 2),
                'net' => round($gross - $discount, 2),
                'patient_amount' => round($patientTotal, 2),
                'insurance_amount' => round($insuranceTotal, 2),
                'collected' => round($collectedTotal, 2),
                'outstanding' => round($outstandingTotal, 2),
                'opening_balance' => (float) $shift->opening_balance,
                'expected_cash' => round((float) $shift->opening_balance + $collectedTotal, 2),
                'receipts_count' => $visits->count(),
                'paid_receipts_count' => $paidReceipts,
                'unpaid_receipts_count' => $unpaidReceipts,
                'by_payment_method' => array_values($byPaymentMethod),
                'by_user' => array_values(array_map(function ($u) { $u['by_payment_method'] = array_values($u['by_payment_method'] ?? []); return $u; }, $byUser)),
                'by_department' => array_values($byDepartment),
                'by_insurance_provider' => array_values($byInsuranceProvider),
                'by_staff' => $byStaff,
                'sent_entitlement' => round((float) StaffEntitlementPayment::query()->where('shift_id', $shift->id)->sum('amount'), 2),
            ],
        ];
    }
}
