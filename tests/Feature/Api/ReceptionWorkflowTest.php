<?php

namespace Tests\Feature\Api;

use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\PaymentMethod;
use App\Domains\Encounters\Models\Encounter;
use App\Domains\Identity\Models\Department;
use App\Domains\Identity\Models\User;
use App\Domains\Insurance\Models\InsuranceProvider;
use App\Domains\Laboratory\Models\LabOrder;
use App\Domains\Laboratory\Models\LabTest;
use App\Domains\Patients\Models\Patient;
use App\Domains\Radiology\Models\RadiologyStudy;
use App\Domains\Reception\Models\ReceptionShift;
use App\Domains\Reception\Models\ReceptionVisit;
use App\Domains\Scheduling\Models\QueueTicket;
use App\Domains\Services\Models\Service;
use App\Domains\Settings\Models\Setting;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\UserSeeder;
use Laravel\Sanctum\Sanctum;

class ReceptionWorkflowTest extends ApiTestCase
{
    protected InsuranceProvider $provider;

    protected User $doctor;

    protected User $nurse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            SettingSeeder::class,
            ChartOfAccountsSeeder::class,
            PaymentMethodSeeder::class,
            UserSeeder::class,
            CatalogSeeder::class,
        ]);

        $this->provider = InsuranceProvider::create([
            'code' => 'TMPINS',
            'name' => 'Temporary Insurer',
            'coverage_percent' => 50,
            'is_active' => true,
        ]);

        $this->doctor = User::query()->where('username', 'doctor')->firstOrFail();
        $this->nurse = User::query()->where('username', 'nurse')->firstOrFail();
    }

    public function test_assignments_shift_gate_edits_deletes_and_journal_balance(): void
    {
        $admin = $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/reception/shifts/open', ['opening_balance' => 1000])
            ->assertCreated();

        $staff = $this->getJson('/api/v1/reception/staff')->assertOk()->json('data');
        $staffIds = collect($staff)->pluck('id');
        $this->assertTrue($staffIds->contains($this->doctor->id), 'doctor missing from staff endpoint');
        $this->assertTrue($staffIds->contains($this->nurse->id), 'nurse missing from staff endpoint');

        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')
            ->assertCreated();

        Sanctum::actingAs($admin, ['*']);

        $cash = PaymentMethod::query()->where('code', 'cash')->firstOrFail();
        $service = Service::query()->where('code', 'CONSULT')->firstOrFail();
        $lab = LabTest::query()->where('code', 'CBC')->firstOrFail();
        $study = RadiologyStudy::query()->where('code', 'MRI-BRAIN')->firstOrFail();

        $register = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Tmp Patient',
            'phone' => '0500000000',
            'gender' => 'male',
            'age' => 33,
            'address' => 'Tmp address',
            'department_id' => $this->department->id,
            'service_id' => $service->id,
            'doctor_id' => $this->doctor->id,
            'nurse_id' => $this->nurse->id,
            'insurance_provider_id' => $this->provider->id,
            'payment_method_id' => $cash->id,
        ])->assertCreated();

        $firstVisitId = (int) $register->json('data.id');
        $firstItem = $register->json('data.items.0');
        $this->assertEquals($this->doctor->id, $firstItem['doctor_id']);
        $this->assertEquals($this->nurse->id, $firstItem['nurse_id']);
        $this->assertNotNull($firstItem['encounter_id']);

        $encounter = Encounter::query()->findOrFail($firstItem['encounter_id']);
        $this->assertEquals($this->doctor->id, $encounter->doctor_id);
        $this->assertEquals($this->nurse->id, $encounter->nurse_id);

        $extra = $this->postJson('/api/v1/reception/visits/'.$firstVisitId.'/items', [
            'lab_test_ids' => [$lab->id],
            'radiology_study_ids' => [$study->id],
            'payment_method_id' => $cash->id,
            'insurance_provider_id' => $this->provider->id,
        ])->assertCreated();

        $secondVisitId = (int) $extra->json('data.id');
        $this->assertNotEquals($firstVisitId, $secondVisitId);
        $this->assertCount(2, $extra->json('data.items'));
        $this->assertEqualsWithDelta(0, (float) $extra->json('data.discount_amount'), 0.01);
        $this->assertEqualsWithDelta(1075, (float) $extra->json('data.patient_amount'), 0.01);
        $this->assertEqualsWithDelta(1075, (float) $extra->json('data.insurance_company_amount'), 0.01);
        $this->assertNotNull($extra->json('data.insurance_claim_number'));

        $this->assertJournalBalanced($secondVisitId);

        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/close')
            ->assertOk();
        Sanctum::actingAs($admin, ['*']);
        $this->postJson('/api/v1/reception/shifts/'.ReceptionVisit::query()->findOrFail($firstVisitId)->reception_shift_id.'/close')
            ->assertOk();

        $itemId = (int) collect($extra->json('data.items'))->first()['id'];

        $this->patchJson('/api/v1/reception/items/'.$itemId, [
            'doctor_id' => $this->doctor->id,
        ])->assertStatus(422);

        Setting::put('reception_allow_edit_previous_shifts', true, 'general', true);

        $this->patchJson('/api/v1/reception/items/'.$itemId, [
            'nurse_id' => $this->nurse->id,
            'discount_type' => 'amount',
            'discount_value' => 20,
        ])->assertOk();

        $updated = $this->getJson('/api/v1/reception/visits/'.$secondVisitId)->assertOk()->json('data');
        $this->assertTrue($updated['is_editable']);
        $this->assertEqualsWithDelta(20, (float) collect($updated['items'])->firstWhere('id', $itemId)['discount_amount'], 0.01);
        $this->assertJournalBalanced($secondVisitId);

        $this->deleteJson('/api/v1/reception/items/'.$itemId)->assertOk();
        $afterDelete = $this->getJson('/api/v1/reception/visits/'.$secondVisitId)->assertOk()->json('data');
        $this->assertCount(1, $afterDelete['items']);
        $this->assertJournalBalanced($secondVisitId);

        $entriesBeforePaymentDelete = JournalEntry::query()
            ->where('reference_type', 'RECEPTION_VISIT')
            ->where('reference_id', $secondVisitId)
            ->count();
        $this->deleteJson('/api/v1/reception/visits/'.$secondVisitId.'/payment')->assertOk();
        $afterPaymentDelete = $this->getJson('/api/v1/reception/visits/'.$secondVisitId)->assertOk()->json('data');
        $this->assertNull($afterPaymentDelete['payment_number']);
        $this->assertNotNull($afterPaymentDelete['invoice_number']);
        $this->assertEquals(
            $entriesBeforePaymentDelete,
            JournalEntry::query()
                ->where('reference_type', 'RECEPTION_VISIT')
                ->where('reference_id', $secondVisitId)
                ->count()
        );

        $remainingItemId = (int) collect($afterPaymentDelete['items'])->first()['id'];
        $this->patchJson('/api/v1/reception/items/'.$remainingItemId, [
            'discount_type' => 'amount',
            'discount_value' => 15,
        ])->assertOk();
        $this->assertJournalBalanced($secondVisitId);
    }

    public function test_payment_splits_and_multiple_nurses_are_recorded(): void
    {
        $admin = $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/reception/shifts/open')->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')->assertCreated();
        Sanctum::actingAs($admin, ['*']);

        $cash = PaymentMethod::query()->where('code', 'cash')->firstOrFail();
        $bank = PaymentMethod::query()->where('code', 'bank')->firstOrFail();
        $service = Service::query()->where('code', 'CONSULT')->firstOrFail();

        $register = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Split Payer',
            'phone' => '0500000001',
            'gender' => 'female',
            'age' => 28,
            'address' => 'Split address',
            'department_id' => $this->department->id,
        ])->assertCreated();
        $visitId = (int) $register->json('data.id');

        $net = round((float) $service->price, 2);
        $cashAmount = round($net / 2, 2);
        $bankAmount = round($net - $cashAmount, 2);

        $extra = $this->postJson('/api/v1/reception/visits/'.$visitId.'/items', [
            'service_ids' => [$service->id],
            'assignments' => [[
                'type' => 'service',
                'id' => $service->id,
                'doctor_id' => $this->doctor->id,
                'nurse_ids' => [$this->nurse->id, $this->doctor->id],
            ]],
            'payments' => [
                ['payment_method_id' => $cash->id, 'amount' => $cashAmount],
                ['payment_method_id' => $bank->id, 'amount' => $bankAmount],
            ],
        ])->assertCreated();

        $payments = $extra->json('data.payments');
        $this->assertCount(2, $payments);
        $this->assertEqualsWithDelta($cashAmount, (float) $payments[0]['amount'], 0.01);
        $this->assertEqualsWithDelta($bankAmount, (float) $payments[1]['amount'], 0.01);

        $item = collect($extra->json('data.items'))->firstWhere('type', 'service');
        $this->assertCount(2, $item['nurse_ids']);
        $this->assertCount(2, $item['nurse_names']);
        $this->assertJournalBalanced((int) $extra->json('data.id'));

        $secondVisitId = (int) $extra->json('data.id');
        $this->patchJson('/api/v1/reception/items/'.$item['id'], [
            'discount_type' => 'percent',
            'discount_value' => 10,
        ])->assertOk();

        $updated = $this->getJson('/api/v1/reception/visits/'.$secondVisitId)->assertOk()->json('data');
        $paid = collect($updated['payments'])->sum(fn (array $payment) => (float) $payment['amount']);
        $this->assertEqualsWithDelta((float) $updated['patient_amount'], (float) $paid, 0.01);
        $this->assertJournalBalanced($secondVisitId);
    }

    public function test_items_can_be_assigned_before_payment_is_collected(): void
    {
        $admin = $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/reception/shifts/open')->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')->assertCreated();
        Sanctum::actingAs($admin, ['*']);

        $cash = PaymentMethod::query()->where('code', 'cash')->firstOrFail();
        $bank = PaymentMethod::query()->where('code', 'bank')->firstOrFail();
        $service = Service::query()->where('code', 'CONSULT')->firstOrFail();

        $register = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Assign First Patient',
            'phone' => '0500000009',
            'gender' => 'male',
            'age' => 31,
            'address' => 'Assignment address',
            'department_id' => $this->department->id,
        ])->assertCreated();
        $visitId = (int) $register->json('data.id');

        $assigned = $this->postJson('/api/v1/reception/visits/'.$visitId.'/items', [
            'service_ids' => [$service->id],
            'assign_only' => true,
        ])->assertCreated();

        $extraVisitId = (int) $assigned->json('data.id');
        $this->assertCount(0, $assigned->json('data.payments'));
        $this->assertNull($assigned->json('data.payment_number'));
        $this->assertGreaterThan(0, (float) $assigned->json('data.patient_amount'));
        $this->assertJournalBalanced($extraVisitId);

        $net = round((float) $service->price, 2);
        $cashAmount = round($net / 2, 2);
        $bankAmount = round($net - $cashAmount, 2);

        $collected = $this->postJson('/api/v1/reception/visits/'.$extraVisitId.'/payments', [
            'payments' => [
                ['payment_method_id' => $cash->id, 'amount' => $cashAmount],
                ['payment_method_id' => $bank->id, 'amount' => $bankAmount],
            ],
        ])->assertOk();

        $this->assertCount(2, $collected->json('data.payments'));
        $this->assertEqualsWithDelta($cashAmount, (float) $collected->json('data.payments.0.amount'), 0.01);
        $this->assertEqualsWithDelta($bankAmount, (float) $collected->json('data.payments.1.amount'), 0.01);
        $this->assertJournalBalanced($extraVisitId);

        $itemId = (int) collect($collected->json('data.items'))->firstWhere('type', 'service')['id'];
        $this->patchJson('/api/v1/reception/items/'.$itemId, [
            'doctor_id' => $this->doctor->id,
            'nurse_ids' => [$this->nurse->id],
            'discount_type' => 'percent',
            'discount_value' => 10,
        ])->assertOk();
        $this->assertJournalBalanced($extraVisitId);

        $summary = $this->getJson('/api/v1/reception/shifts/current')->assertOk();
        $staff = collect($summary->json('data.totals.by_staff'));
        $this->assertTrue($staff->contains(fn (array $entry) => $entry['id'] === $this->doctor->id && $entry['role'] === 'doctor'));
        $this->assertTrue($staff->contains(fn (array $entry) => $entry['id'] === $this->nurse->id && $entry['role'] === 'nurse'));
    }

    public function test_service_entitlements_use_normal_and_insured_rules(): void
    {
        $this->actingAsRole('hospital_admin');

        $created = $this->postJson('/api/v1/services', [
            'code' => 'DUE-SVC',
            'name_ar' => 'خدمة الاستحقاق',
            'name_en' => 'Due Service',
            'price' => 200,
            'entitlements' => [
                [
                    'staff_type' => 'doctor',
                    'due_mode' => 'fixed',
                    'due_value' => 40,
                    'insured_due_mode' => 'percent',
                    'insured_due_value' => 25,
                ],
                [
                    'staff_type' => 'nurse',
                    'due_mode' => 'percent',
                    'due_value' => 50,
                    'insured_due_mode' => 'fixed',
                    'insured_due_value' => 30,
                ],
            ],
        ])->assertCreated();

        $serviceId = (int) $created->json('data.id');
        $this->assertEquals('doctor', $created->json('data.entitlements.0.staff_type'));
        $this->assertEquals('fixed', $created->json('data.entitlements.0.due_mode'));
        $this->assertEquals(30, (float) $created->json('data.entitlements.1.insured_due_value'));

        $cash = PaymentMethod::query()->where('code', 'cash')->firstOrFail();

        $this->postJson('/api/v1/reception/shifts/open', ['opening_balance' => 0])->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')->assertCreated();

        $visitData = [
            'gender' => 'male',
            'age' => 30,
            'address' => 'Due test',
            'department_id' => $this->department->id,
            'service_id' => $serviceId,
            'doctor_id' => $this->doctor->id,
            'nurse_id' => $this->nurse->id,
            'payment_method_id' => $cash->id,
        ];

        $this->postJson('/api/v1/reception/visits', $visitData + [
            'name' => 'Insured Due Patient',
            'phone' => '0500000301',
            'insurance_provider_id' => $this->provider->id,
        ])->assertCreated();

        $this->postJson('/api/v1/reception/visits', $visitData + [
            'name' => 'Cash Due Patient',
            'phone' => '0500000302',
        ])->assertCreated();

        $summary = $this->getJson('/api/v1/reception/shifts/current')->assertOk();
        $staff = collect($summary->json('data.totals.by_staff'));

        $doctor = $staff->firstWhere('id', $this->doctor->id);
        $nurse = $staff->firstWhere('id', $this->nurse->id);

        $this->assertNotNull($doctor);
        $this->assertNotNull($nurse);
        $this->assertEquals(2, $doctor['count']);
        $this->assertEquals(2, $nurse['count']);
        // Insured: 25% of 200 = 50; cash: fixed 40.
        $this->assertEqualsWithDelta(90, (float) $doctor['amount'], 0.01);
        // Insured: fixed 30; cash: 50% of 200 = 100.
        $this->assertEqualsWithDelta(130, (float) $nurse['amount'], 0.01);
    }

    public function test_staff_entitlement_can_be_sent_for_a_shift(): void
    {
        $admin = $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/reception/shifts/open', ['opening_balance' => 0])->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')->assertCreated();

        Sanctum::actingAs($admin, ['*']);

        $cash = PaymentMethod::query()->where('code', 'cash')->firstOrFail();
        $service = Service::query()->where('code', 'CONSULT')->firstOrFail();

        $register = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Entitlement Patient',
            'phone' => '0500000042',
            'gender' => 'male',
            'age' => 41,
            'address' => 'Entitlement address',
            'department_id' => $this->department->id,
            'service_id' => $service->id,
            'doctor_id' => $this->doctor->id,
            'nurse_id' => $this->nurse->id,
            'payment_method_id' => $cash->id,
        ])->assertCreated();

        $summary = $this->getJson('/api/v1/reception/shifts/current')->assertOk()->json('data');
        $doctorEntry = collect($summary['totals']['by_staff'])->firstWhere('id', $this->doctor->id);
        $this->assertNotNull($doctorEntry);
        $due = (float) $doctorEntry['amount'];
        $this->assertGreaterThan(0, $due);

        $shiftId = (int) ReceptionShift::query()->where('status', 'open')->value('id');

        $this->postJson('/api/v1/reception/shifts/'.$shiftId.'/entitlements/send', [
            'staff_id' => $this->doctor->id,
            'methods' => [
                ['method' => 'cash', 'amount' => $due],
            ],
        ])->assertOk()->assertJsonPath('data.staff_id', $this->doctor->id);

        $this->assertDatabaseCount('staff_entitlement_payments', 1);
        $this->assertDatabaseHas('staff_entitlement_payments', [
            'shift_id' => $shiftId,
            'staff_id' => $this->doctor->id,
            'amount' => $due,
            'method' => 'cash',
        ]);
    }

    public function test_all_assigned_receipts_can_be_paid_together(): void
    {
        $admin = $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/reception/shifts/open')->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')->assertCreated();
        Sanctum::actingAs($admin, ['*']);

        $cash = PaymentMethod::query()->where('code', 'cash')->firstOrFail();
        $consult = Service::query()->where('code', 'CONSULT')->firstOrFail();
        $follow = Service::query()->where('code', 'FOLLOW')->firstOrFail();

        $register = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Pay All Patient',
            'phone' => '0500000010',
            'gender' => 'female',
            'age' => 28,
            'address' => 'Pay all address',
            'department_id' => $this->department->id,
        ])->assertCreated();
        $patientVisitId = (int) $register->json('data.id');

        $first = $this->postJson('/api/v1/reception/visits/'.$patientVisitId.'/items', [
            'service_ids' => [$consult->id],
            'assign_only' => true,
        ])->assertCreated();
        $second = $this->postJson('/api/v1/reception/visits/'.$patientVisitId.'/items', [
            'service_ids' => [$follow->id],
            'assign_only' => true,
        ])->assertCreated();

        $visitIds = [(int) $first->json('data.id'), (int) $second->json('data.id')];
        foreach ($visitIds as $visitId) {
            $before = $this->getJson('/api/v1/reception/visits/'.$visitId)->assertOk()->json('data');
            $this->assertCount(0, $before['payments']);
            $this->assertJournalBalanced($visitId);
        }

        $paid = $this->postJson('/api/v1/reception/visits/pay-all', [
            'visit_ids' => $visitIds,
            'payments' => [
                ['payment_method_id' => $cash->id, 'amount' => 500],
            ],
        ])->assertOk();

        $this->assertCount(2, $paid->json('data'));
        foreach ($visitIds as $visitId) {
            $after = $this->getJson('/api/v1/reception/visits/'.$visitId)->assertOk()->json('data');
            $this->assertCount(1, $after['payments']);
            $this->assertJournalBalanced($visitId);
        }
    }

    public function test_shift_totals_do_not_count_zero_due_or_collected_receipts_as_unpaid(): void
    {
        $admin = $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/reception/shifts/open')->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')->assertCreated();
        Sanctum::actingAs($admin, ['*']);

        $cash = PaymentMethod::query()->where('code', 'cash')->firstOrFail();
        $service = Service::query()->where('code', 'CONSULT')->firstOrFail();

        $register = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Collection Count Patient',
            'phone' => '0500000011',
            'gender' => 'male',
            'age' => 40,
            'address' => 'Count address',
            'department_id' => $this->department->id,
        ])->assertCreated();
        $registrationVisitId = (int) $register->json('data.id');

        $assigned = $this->postJson('/api/v1/reception/visits/'.$registrationVisitId.'/items', [
            'service_ids' => [$service->id],
            'assign_only' => true,
        ])->assertCreated();
        $payableVisitId = (int) $assigned->json('data.id');
        $patientAmount = round((float) $assigned->json('data.patient_amount'), 2);

        $before = $this->getJson('/api/v1/reception/shifts/current')->assertOk()->json('data.totals');
        $this->assertEquals(1, $before['unpaid_receipts_count']);
        $this->assertEquals(0, $before['paid_receipts_count']);
        $none = collect($before['by_payment_method'])->firstWhere('code', 'none');
        $this->assertNotNull($none);
        $this->assertEqualsWithDelta($patientAmount, (float) $none['amount'], 0.01);

        $this->postJson('/api/v1/reception/visits/'.$payableVisitId.'/payments', [
            'payments' => [
                ['payment_method_id' => $cash->id, 'amount' => $patientAmount],
            ],
        ])->assertOk();

        $after = $this->getJson('/api/v1/reception/shifts/current')->assertOk()->json('data.totals');
        $this->assertEquals(0, $after['unpaid_receipts_count']);
        $this->assertEquals(1, $after['paid_receipts_count']);
        $this->assertEqualsWithDelta(0, (float) $after['outstanding'], 0.01);
        $this->assertEqualsWithDelta($patientAmount, (float) $after['collected'], 0.01);
        $this->assertNull(collect($after['by_payment_method'])->firstWhere('code', 'none'));
    }

    public function test_reception_can_call_a_patient_and_the_public_board_announces_the_name(): void
    {
        $admin = $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/reception/shifts/open')->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')->assertCreated();
        Sanctum::actingAs($admin, ['*']);

        $visitResponse = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Queue Call Patient',
            'phone' => '0500000012',
            'gender' => 'female',
            'age' => 29,
            'address' => 'Queue address',
            'department_id' => $this->department->id,
        ])->assertCreated();

        $visitId = (int) $visitResponse->json('data.id');
        $queueLabel = (string) $visitResponse->json('data.queue_label');
        $ticket = ReceptionVisit::query()->findOrFail($visitId)->queueTicket;
        $this->assertNotNull($ticket);
        $this->assertEquals(QueueTicket::STATUS_WAITING, $ticket->status);

        $this->postJson('/api/v1/reception/visits/'.$visitId.'/queue/call')->assertOk()
            ->assertJsonPath('data.status', QueueTicket::STATUS_CALLED)
            ->assertJsonPath('data.display_number', $queueLabel);

        $board = $this->getJson('/api/v1/public/queues/'.$this->branch->id.'?department_id='.$this->department->id)
            ->assertOk()
            ->assertJsonPath('data.current.number', $queueLabel)
            ->assertJsonPath('data.current.status', QueueTicket::STATUS_CALLED);
        $this->assertNotNull($board->json('data.current.called_at'));
        // The display screen now announces the patient by name in Arabic, with
        // the department and doctor, instead of hiding all identifiers.
        $this->assertSame('Queue Call Patient', $board->json('data.current.patient_name_ar'));
    }

    public function test_reception_reuses_the_same_patient_file_number_for_same_name_and_phone(): void
    {
        $admin = $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/reception/shifts/open')->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')->assertCreated();
        Sanctum::actingAs($admin, ['*']);

        $payload = [
            'name' => 'File Number Patient',
            'phone' => '0500000099',
            'gender' => 'male',
            'age' => 33,
            'address' => 'File street',
            'department_id' => $this->department->id,
        ];

        $first = $this->postJson('/api/v1/reception/visits', $payload)->assertCreated();
        $second = $this->postJson('/api/v1/reception/visits', $payload)->assertCreated();

        $this->assertSame((int) $first->json('data.patient.id'), (int) $second->json('data.patient.id'));
        $this->assertSame($first->json('data.patient.mrn'), $second->json('data.patient.mrn'));
        $this->assertSame(1, Patient::query()->where('phone', '0500000099')->count());
    }

    public function test_global_visit_search_lists_each_visit_across_shifts_separately(): void
    {
        $admin = $this->actingAsRole('hospital_admin');
        $payload = [
            'name' => 'Global Search Patient',
            'phone' => '0500000088',
            'gender' => 'female',
            'age' => 27,
            'address' => 'Search street',
            'department_id' => $this->department->id,
        ];

        $this->postJson('/api/v1/reception/shifts/open')->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')->assertCreated();
        Sanctum::actingAs($admin, ['*']);
        $first = $this->postJson('/api/v1/reception/visits', $payload)->assertCreated();

        $firstShiftId = ReceptionShift::query()->latest('id')->value('id');
        Sanctum::actingAs($admin, ['*']);
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/close')->assertOk();
        $this->postJson('/api/v1/reception/shifts/'.$firstShiftId.'/close')->assertOk();

        Sanctum::actingAs($admin, ['*']);
        $this->postJson('/api/v1/reception/shifts/open')->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')->assertCreated();
        Sanctum::actingAs($admin, ['*']);
        $second = $this->postJson('/api/v1/reception/visits', $payload)->assertCreated();

        $results = $this->getJson('/api/v1/reception/visits?search=0500000088&per_page=100')
            ->assertOk()
            ->json('data');
        $ids = collect($results)->pluck('id');

        $this->assertTrue($ids->contains((int) $first->json('data.id')));
        $this->assertTrue($ids->contains((int) $second->json('data.id')));
        $this->assertSame((int) $first->json('data.patient.id'), (int) $second->json('data.patient.id'));
        $this->assertSame($first->json('data.patient.mrn'), $second->json('data.patient.mrn'));
    }

    public function test_queue_numbers_restart_at_one_for_each_department_in_a_shift(): void
    {
        $admin = $this->actingAsRole('hospital_admin');
        $emergency = Department::query()->where('code', 'EMR')->firstOrFail();

        $this->postJson('/api/v1/reception/shifts/open')->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$emergency->id.'/open')->assertCreated();
        Sanctum::actingAs($admin, ['*']);

        $first = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Internal One',
            'phone' => '0500000021',
            'gender' => 'male',
            'age' => 35,
            'address' => 'Internal address',
            'department_id' => $this->department->id,
        ])->assertCreated();

        $second = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Emergency One',
            'phone' => '0500000022',
            'gender' => 'female',
            'age' => 36,
            'address' => 'Emergency address',
            'department_id' => $emergency->id,
        ])->assertCreated();

        $third = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Internal Two',
            'phone' => '0500000023',
            'gender' => 'male',
            'age' => 37,
            'address' => 'Internal address 2',
            'department_id' => $this->department->id,
        ])->assertCreated();

        $this->assertSame('1', $first->json('data.queue_label'));
        $this->assertSame('1', $second->json('data.queue_label'));
        $this->assertSame('2', $third->json('data.queue_label'));
        $this->assertSame('1', (string) $first->json('data.queue_number'));
        $this->assertSame('', (string) $first->json('data.queue_prefix'));
        $this->assertNotSame($first->json('data.receipt_number'), $second->json('data.receipt_number'));
        $this->assertStringStartsWith('RC-', (string) $first->json('data.receipt_number'));
    }

    public function test_catalog_uses_ug_code_for_urine_general(): void
    {
        $this->assertNotNull(LabTest::query()->where('code', 'UG')->where('name_en', 'Urine General')->first());
        $this->assertNull(LabTest::query()->where('code', 'URINALYSIS')->first());
    }

    public function test_open_departments_are_listed_on_the_shift_date(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/reception/shifts/open')->assertCreated();

        $shift = ReceptionShift::query()->where('status', 'open')->firstOrFail();
        $shift->update(['shift_date' => today()->subDay()->toDateString()]);

        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')
            ->assertCreated();

        $response = $this->getJson('/api/v1/reception/departments?date='.$shift->fresh()->shift_date->toDateString())
            ->assertOk();

        $departments = collect($response->json('data'))->keyBy('id');
        $this->assertTrue((bool) $departments->get($this->department->id)['is_open']);
    }

    public function test_registration_number_is_global_and_shared_by_all_lab_tests_of_the_registration(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/reception/shifts/open', ['opening_balance' => 0])
            ->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')
            ->assertCreated();

        $first = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Registration One',
            'phone' => '0511111111',
            'gender' => 'male',
            'age' => 30,
            'address' => 'First address',
            'department_id' => $this->department->id,
        ])->assertCreated();

        $second = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Registration Two',
            'phone' => '0522222222',
            'gender' => 'female',
            'age' => 28,
            'address' => 'Second address',
            'department_id' => $this->department->id,
        ])->assertCreated();

        $this->assertSame(1, (int) $first->json('data.registration_number'));
        $this->assertSame(2, (int) $second->json('data.registration_number'));

        $cbc = LabTest::query()->where('code', 'CBC')->firstOrFail();
        $bffm = LabTest::query()->where('code', 'BFFM')->firstOrFail();

        $extra = $this->postJson('/api/v1/reception/visits/'.$first->json('data.id').'/items', [
            'lab_test_ids' => [$cbc->id, $bffm->id],
            'assign_only' => true,
        ])->assertCreated();

        foreach ($extra->json('data.items') as $item) {
            $this->assertSame('1', (string) $item['reference_number']);
        }

        $labOrderIds = collect($extra->json('data.items'))->pluck('reference_id')->all();
        $this->assertCount(2, $labOrderIds);
        $this->assertSame(
            [1, 1],
            LabOrder::query()->whereIn('id', $labOrderIds)->orderBy('id')->pluck('registration_number')->map('intval')->all(),
        );
    }

    public function test_lab_worklist_exposes_patient_visit_number(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/reception/shifts/open', ['opening_balance' => 0])
            ->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')
            ->assertCreated();

        $first = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Visit Number Patient',
            'phone' => '0533333333',
            'gender' => 'male',
            'age' => 40,
            'address' => 'Visit address',
            'department_id' => $this->department->id,
        ])->assertCreated();

        $second = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Visit Number Patient',
            'phone' => '0533333333',
            'gender' => 'male',
            'age' => 40,
            'address' => 'Visit address',
            'department_id' => $this->department->id,
        ])->assertCreated();

        $cbc = LabTest::query()->where('code', 'CBC')->firstOrFail();
        $bffm = LabTest::query()->where('code', 'BFFM')->firstOrFail();

        $firstItems = $this->postJson('/api/v1/reception/visits/'.$first->json('data.id').'/items', [
            'lab_test_ids' => [$cbc->id, $bffm->id],
            'assign_only' => true,
        ])->assertCreated();

        $secondItems = $this->postJson('/api/v1/reception/visits/'.$second->json('data.id').'/items', [
            'lab_test_ids' => [$cbc->id],
            'assign_only' => true,
        ])->assertCreated();

        $this->actingAsRole('sample_collector');
        foreach ([...$firstItems->json('data.items'), ...$secondItems->json('data.items')] as $item) {
            $this->postJson('/api/v1/lab-orders/'.$item['reference_id'].'/collect')->assertOk();
        }

        $this->actingAsRole('laboratory_technician');

        $rows = collect($this->getJson('/api/v1/lab-worklist')->assertOk()->json('data'))
            ->keyBy('id');

        foreach ($firstItems->json('data.items') as $item) {
            $this->assertSame(1, (int) $rows->get($item['reference_id'])['visit_number']);
        }

        foreach ($secondItems->json('data.items') as $item) {
            $this->assertSame(2, (int) $rows->get($item['reference_id'])['visit_number']);
        }
    }

    public function test_category_specific_coverages_drive_the_insurance_split(): void
    {
        $this->actingAsRole('hospital_admin');

        $provider = InsuranceProvider::create([
            'code' => 'COVINS',
            'name' => 'Coverage Insurer',
            'coverage_percent' => 0,
            'company_share_percent' => 100,
            'is_active' => true,
        ]);

        $provider->coverages()->createMany([
            ['category' => 'service', 'patient_share_percent' => 0, 'company_share_percent' => 100],
            ['category' => 'lab', 'patient_share_percent' => 40, 'company_share_percent' => 60],
            ['category' => 'radiology', 'patient_share_percent' => 100, 'company_share_percent' => 0],
        ]);

        $this->postJson('/api/v1/reception/shifts/open', ['opening_balance' => 0])->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')->assertCreated();

        $cash = PaymentMethod::query()->where('code', 'cash')->firstOrFail();
        $service = Service::query()->where('code', 'CONSULT')->firstOrFail();
        $lab = LabTest::query()->where('code', 'CBC')->firstOrFail();
        $study = RadiologyStudy::query()->where('code', 'MRI-BRAIN')->firstOrFail();

        $register = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Coverage Patient',
            'phone' => '0500000099',
            'gender' => 'male',
            'age' => 40,
            'address' => 'Coverage address',
            'department_id' => $this->department->id,
            'service_id' => $service->id,
            'insurance_provider_id' => $provider->id,
            'payment_method_id' => $cash->id,
        ])->assertCreated();

        $visitId = (int) $register->json('data.id');
        $servicePrice = round((float) $service->price, 2);
        $this->assertEqualsWithDelta(0, (float) $register->json('data.patient_amount'), 0.01);
        $this->assertEqualsWithDelta($servicePrice, (float) $register->json('data.insurance_company_amount'), 0.01);

        $labPrice = round((float) $lab->price, 2);
        $studyPrice = round((float) $study->price, 2);
        $expectedPatient = round($labPrice * 0.4 + $studyPrice, 2);
        $expectedCompany = round($labPrice * 0.6, 2);

        $extra = $this->postJson('/api/v1/reception/visits/'.$visitId.'/items', [
            'lab_test_ids' => [$lab->id],
            'radiology_study_ids' => [$study->id],
            'insurance_provider_id' => $provider->id,
            'payment_method_id' => $cash->id,
        ])->assertCreated();

        $this->assertEqualsWithDelta($expectedPatient, (float) $extra->json('data.patient_amount'), 0.01);
        $this->assertEqualsWithDelta($expectedCompany, (float) $extra->json('data.insurance_company_amount'), 0.01);

        $this->assertJournalBalanced((int) $extra->json('data.id'));
    }

    public function test_register_with_relation_and_subsidiary_persists_insurance_and_overrides_split(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->provider->update(['company_share_percent' => 50]);

        $this->provider->relations()->create([
            'relation_type' => 'mother',
            'label' => 'أم-أب',
            'patient_share_percent' => 10,
            'company_share_percent' => 90,
        ]);
        $subsidiary = $this->provider->subsidiaries()->create([
            'name' => 'فرع تجريبي',
            'code' => 'SUB1',
        ]);

        $this->postJson('/api/v1/reception/shifts/open', ['opening_balance' => 0])->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')->assertCreated();

        $cash = PaymentMethod::query()->where('code', 'cash')->firstOrFail();
        $service = Service::query()->where('code', 'CONSULT')->firstOrFail();
        $gross = round((float) $service->price, 2);

        $response = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Relation Patient',
            'phone' => '0500000199',
            'gender' => 'female',
            'age' => 30,
            'address' => 'Relation address',
            'department_id' => $this->department->id,
            'service_id' => $service->id,
            'insurance_provider_id' => $this->provider->id,
            'insurance_relation_type' => 'أم-أب',
            'insurance_subsidiary_id' => $subsidiary->id,
            'guarantor_name' => 'Guarantor Name',
            'policy_number' => 'POL-REL-1',
            'payment_method_id' => $cash->id,
        ])->assertCreated();

        $this->assertEqualsWithDelta(round($gross * 0.1, 2), (float) $response->json('data.patient_amount'), 0.01);
        $this->assertEqualsWithDelta(round($gross * 0.9, 2), (float) $response->json('data.insurance_company_amount'), 0.01);

        $patient = Patient::query()->findOrFail((int) $response->json('data.patient.id'));
        $insurance = $patient->insurances()->where('status', 'active')->firstOrFail();

        $this->assertSame('أم-أب', $insurance->insurance_relation_type);
        $this->assertSame($subsidiary->id, $insurance->insurance_subsidiary_id);
        $this->assertSame('Guarantor Name', $insurance->guarantor_name);
        $this->assertSame('POL-REL-1', $insurance->policy_number);
        $this->assertSame($this->provider->id, $insurance->insurance_provider_id);

        $this->patchJson('/api/v1/patients/'.$patient->id, [
            'insurance_provider_id' => $this->provider->id,
            'insurance_relation_type' => null,
            'insurance_subsidiary_id' => null,
            'guarantor_name' => null,
        ])->assertOk();

        $cleared = $patient->insurances()->where('status', 'active')->firstOrFail();
        $this->assertNull($cleared->insurance_relation_type);
        $this->assertNull($cleared->insurance_subsidiary_id);
        $this->assertNull($cleared->guarantor_name);
    }

    private function assertJournalBalanced(int $visitId): void
    {
        $entry = JournalEntry::query()
            ->where('reference_type', 'RECEPTION_VISIT')
            ->where('reference_id', $visitId)
            ->firstOrFail();

        $debit = (float) $entry->lines()->sum('debit');
        $credit = (float) $entry->lines()->sum('credit');

        $this->assertEqualsWithDelta($debit, $credit, 0.01, 'Reception journal entry is not balanced');
        $this->assertGreaterThan(0, $debit, 'Reception journal entry has no postings');
    }
}
