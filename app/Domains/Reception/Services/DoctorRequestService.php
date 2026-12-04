<?php

namespace App\Domains\Reception\Services;

use App\Domains\Accounting\Models\Account;
use App\Domains\Encounters\Models\Encounter;
use App\Domains\Identity\Models\User;
use App\Domains\Laboratory\Models\LabOrder;
use App\Domains\Laboratory\Models\LabOrderItem;
use App\Domains\Laboratory\Models\LabTest;
use App\Domains\Radiology\Models\RadiologyOrder;
use App\Domains\Radiology\Models\RadiologyStudy;
use App\Domains\Reception\Models\ReceptionDepartmentSession;
use App\Domains\Reception\Models\ReceptionShift;
use App\Domains\Reception\Models\ReceptionVisit;
use App\Domains\Reception\Models\ReceptionVisitItem;
use App\Domains\Services\Models\Service;
use App\Support\Sequences\SequenceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates the reception charges requested from the clinical workspace.
 *
 * A doctor or nurse requests services, laboratory tests or radiology studies
 * from the encounter. The request is written as an unpaid extra reception
 * visit so the receptionist sees it inside the patient card and collects the
 * patient share exactly like a manually added reception charge.
 */
class DoctorRequestService
{
    public function __construct(private readonly SequenceService $sequences) {}

    /**
     * @param  array<int, array{type: string, id: int, doctor_id?: int|null, nurse_ids?: array<int, int>}>  $lines
     */
    public function create(Encounter $encounter, array $lines, User $actor): ReceptionVisit
    {
        $branchId = (int) $encounter->branch_id;
        $departmentId = (int) $encounter->department_id;
        $patientId = (int) $encounter->patient_id;

        $shift = ReceptionShift::query()
            ->where('branch_id', $branchId)
            ->where('status', ReceptionShift::STATUS_OPEN)
            ->latest('id')
            ->first();

        if (! $shift) {
            throw ValidationException::withMessages([
                'shift' => ['Open a reception shift before requesting services or tests.'],
            ]);
        }

        $session = ReceptionDepartmentSession::query()
            ->where('branch_id', $branchId)
            ->where('department_id', $departmentId)
            ->where('reception_shift_id', $shift->id)
            ->where('status', ReceptionDepartmentSession::STATUS_OPEN)
            ->latest('id')
            ->first();

        if (! $session) {
            throw ValidationException::withMessages([
                'department' => ['Open the reception department before requesting services or tests.'],
            ]);
        }

        $base = ReceptionVisit::query()
            ->where('branch_id', $branchId)
            ->where('patient_id', $patientId)
            ->latest('id')
            ->first();

        if (! $base) {
            throw ValidationException::withMessages([
                'patient' => ['This patient has no reception registration yet. Register the patient at reception first.'],
            ]);
        }

        $prepared = $this->prepareLines($encounter, $lines, $session, $shift);

        if ($prepared['items'] === []) {
            throw ValidationException::withMessages([
                'items' => ['Select at least one service, laboratory test or radiology study.'],
            ]);
        }

        return DB::transaction(function () use ($encounter, $prepared, $branchId, $departmentId, $shift, $session, $base, $actor) {
            $gross = round(array_sum(array_column($prepared['items'], 'price')), 2);
            $receiptNumber = $this->sequences->next('reception_receipt', 'RC', 6);
            $registrationNumber = $base->registration_number
                ?? $this->sequences->nextNumber('reception_registration', '', 1);
            $first = $prepared['items'][0];

            $visit = ReceptionVisit::create([
                'receipt_number' => $receiptNumber,
                'registration_number' => $registrationNumber,
                'kind' => ReceptionVisit::KIND_EXTRA,
                'parent_visit_id' => $base->parent_visit_id ?: $base->id,
                'patient_id' => $encounter->patient_id,
                'reception_shift_id' => $shift->id,
                'reception_department_session_id' => $session->id,
                'branch_id' => $branchId,
                'department_id' => $departmentId,
                'service_id' => null,
                'service_code' => count($prepared['items']) === 1 ? $first['code'] : null,
                'service_name_ar' => count($prepared['items']) === 1 ? $first['name_ar'] : 'خدمات وفحوصات مطلوبة من العيادة',
                'service_name_en' => count($prepared['items']) === 1 ? $first['name_en'] : 'Clinic requested services and tests',
                'service_price' => $gross,
                'amount' => $gross,
                'patient_amount' => $gross,
                'insurance_company_amount' => 0,
                'discount_amount' => 0,
                'queue_ticket_id' => $base->queue_ticket_id,
                'queue_number' => $base->queue_number,
                'queue_prefix' => $base->queue_prefix,
                'queue_date' => $base->queue_date,
                'collected_by' => $actor->id,
                'notes' => 'Requested from encounter '.$encounter->encounter_number,
            ]);

            foreach ($prepared['items'] as $line) {
                $quantity = max(1, (int) ($line['quantity'] ?? 1));
                $unitPrice = round((float) $line['price'], 2);
                $lineTotal = round($unitPrice * $quantity, 2);
                $referenceId = $line['reference_id'];
                $referenceNumber = null;

                if ($line['type'] === ReceptionVisitItem::TYPE_LAB) {
                    $order = LabOrder::create([
                        'order_number' => (string) $this->sequences->nextNumber('lab_order', '', 1),
                        'registration_number' => $registrationNumber,
                        'patient_id' => $encounter->patient_id,
                        'encounter_id' => $encounter->id,
                        'branch_id' => $branchId,
                        'doctor_id' => $line['doctor_id'] ?: $actor->id,
                        'status' => LabOrder::STATUS_ORDERED,
                        'ordered_at' => now(),
                    ]);

                    $order->items()->create([
                        'lab_test_id' => $line['reference_id'],
                        'status' => LabOrderItem::STATUS_PENDING,
                        'result_unit' => $line['unit'],
                    ]);

                    $referenceId = $order->id;
                    $referenceNumber = (string) $registrationNumber;
                } elseif ($line['type'] === ReceptionVisitItem::TYPE_RADIOLOGY) {
                    $order = RadiologyOrder::create([
                        'order_number' => $this->sequences->next('radiology_order', 'RAD', 6),
                        'patient_id' => $encounter->patient_id,
                        'encounter_id' => $encounter->id,
                        'branch_id' => $branchId,
                        'doctor_id' => $line['doctor_id'] ?: $actor->id,
                        'radiology_study_id' => $line['reference_id'],
                        'study_description' => $line['name_ar'] ?: 'Radiology study',
                        'modality' => $line['modality'],
                        'status' => RadiologyOrder::STATUS_ORDERED,
                        'ordered_at' => now(),
                    ]);

                    $referenceId = $order->id;
                    $referenceNumber = $order->order_number;
                }

                $visit->items()->create([
                    'type' => $line['type'],
                    'reference_id' => $referenceId,
                    'code' => $line['code'],
                    'name_ar' => $line['name_ar'],
                    'name_en' => $line['name_en'],
                    'price' => $unitPrice,
                    'discount_type' => null,
                    'discount_value' => 0,
                    'discount_amount' => 0,
                    'net_price' => $lineTotal,
                    'patient_amount' => $lineTotal,
                    'paid_amount' => 0,
                    'insurance_amount' => 0,
                    'quantity' => $quantity,
                    'reference_number' => $referenceNumber,
                    'revenue_account_id' => $line['revenue_account_id'],
                    'doctor_id' => $line['doctor_id'],
                    'nurse_id' => $line['nurse_ids'][0] ?? null,
                    'nurse_ids' => $line['nurse_ids'],
                    'encounter_id' => $encounter->id,
                    'requested_by' => $actor->id,
                ]);
            }

            return $visit;
        });
    }

    /**
     * @param  array<int, array{type: string, id: int, doctor_id?: int|null, nurse_ids?: array<int, int>}>  $lines
     * @return array{items: array<int, array<string, mixed>>}
     */
    private function prepareLines(Encounter $encounter, array $lines, ReceptionDepartmentSession $session, ReceptionShift $shift): array
    {
        $serviceIds = [];
        $labIds = [];
        $radiologyIds = [];
        $assignments = [];

        foreach ($lines as $line) {
            $type = (string) ($line['type'] ?? '');
            $id = (int) ($line['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            $nurseIds = array_values(array_unique(array_map('intval', $line['nurse_ids'] ?? [])));
            $assignments[$type.':'.$id] = [
                'doctor_id' => ! empty($line['doctor_id']) ? (int) $line['doctor_id'] : ($encounter->doctor_id ?: $session->doctor_id),
                'nurse_ids' => $nurseIds ?: ($encounter->nurse_id ? [(int) $encounter->nurse_id] : ($session->nurse_id ? [(int) $session->nurse_id] : [])),
                'quantity' => max(1, (int) ($line['quantity'] ?? 1)),
            ];

            match ($type) {
                ReceptionVisitItem::TYPE_SERVICE => $serviceIds[] = $id,
                ReceptionVisitItem::TYPE_LAB => $labIds[] = $id,
                ReceptionVisitItem::TYPE_RADIOLOGY => $radiologyIds[] = $id,
                default => null,
            };
        }

        $serviceIds = array_values(array_unique($serviceIds));
        $labIds = array_values(array_unique($labIds));
        $radiologyIds = array_values(array_unique($radiologyIds));

        $services = $serviceIds !== [] ? Service::query()->whereIn('id', $serviceIds)->get()->keyBy('id') : collect();
        $labTests = $labIds !== [] ? LabTest::query()->whereIn('id', $labIds)->get()->keyBy('id') : collect();
        $studies = $radiologyIds !== [] ? RadiologyStudy::query()->whereIn('id', $radiologyIds)->get()->keyBy('id') : collect();

        $serviceAccount = $this->revenueAccount('4010');
        $labAccount = $this->revenueAccount('4030');
        $radiologyAccount = $this->revenueAccount('4040');

        $items = [];

        foreach ($serviceIds as $id) {
            $service = $services->get($id);
            if (! $service) {
                continue;
            }
            $assignment = $assignments[ReceptionVisitItem::TYPE_SERVICE.':'.$id] ?? [];
            $items[] = [
                'type' => ReceptionVisitItem::TYPE_SERVICE,
                'reference_id' => $service->id,
                'code' => $service->code,
                'name_ar' => $service->name_ar,
                'name_en' => $service->name_en,
                'price' => round((float) $service->price, 2),
                'unit' => null,
                'modality' => null,
                'revenue_account_id' => $service->revenue_account_id ?: $serviceAccount,
                'doctor_id' => $assignment['doctor_id'] ?? null,
                'nurse_ids' => $assignment['nurse_ids'] ?? [],
                'quantity' => $assignment['quantity'] ?? 1,
            ];
        }

        foreach ($labIds as $id) {
            $test = $labTests->get($id);
            if (! $test) {
                continue;
            }
            $assignment = $assignments[ReceptionVisitItem::TYPE_LAB.':'.$id] ?? [];
            $items[] = [
                'type' => ReceptionVisitItem::TYPE_LAB,
                'reference_id' => $test->id,
                'code' => $test->code,
                'name_ar' => $test->name_ar,
                'name_en' => $test->name_en,
                'price' => round((float) $test->price, 2),
                'unit' => $test->unit,
                'modality' => null,
                'revenue_account_id' => $labAccount,
                'doctor_id' => $assignment['doctor_id'] ?? null,
                'nurse_ids' => $assignment['nurse_ids'] ?? [],
                'quantity' => $assignment['quantity'] ?? 1,
            ];
        }

        foreach ($radiologyIds as $id) {
            $study = $studies->get($id);
            if (! $study) {
                continue;
            }
            $assignment = $assignments[ReceptionVisitItem::TYPE_RADIOLOGY.':'.$id] ?? [];
            $items[] = [
                'type' => ReceptionVisitItem::TYPE_RADIOLOGY,
                'reference_id' => $study->id,
                'code' => $study->code,
                'name_ar' => $study->name_ar,
                'name_en' => $study->name_en,
                'price' => round((float) $study->price, 2),
                'unit' => null,
                'modality' => $study->modality,
                'revenue_account_id' => $radiologyAccount,
                'doctor_id' => $assignment['doctor_id'] ?? null,
                'nurse_ids' => $assignment['nurse_ids'] ?? [],
                'quantity' => $assignment['quantity'] ?? 1,
            ];
        }

        return ['items' => $items];
    }

    private function revenueAccount(string $code): ?int
    {
        return Account::query()->where('code', $code)->where('is_active', true)->value('id');
    }
}

