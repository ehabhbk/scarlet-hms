<?php

namespace Tests\Feature\Api;

use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\PaymentMethod;
use App\Domains\Encounters\Models\Encounter;
use App\Domains\Identity\Models\User;
use App\Domains\Insurance\Models\InsuranceProvider;
use App\Domains\Laboratory\Models\LabTest;
use App\Domains\Radiology\Models\RadiologyStudy;
use App\Domains\Reception\Models\ReceptionShift;
use App\Domains\Reception\Models\ReceptionVisit;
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
            'service_ids' => [$service->id],
            'lab_test_ids' => [$lab->id],
            'radiology_study_ids' => [$study->id],
            'assignments' => [[
                'type' => 'service',
                'id' => $service->id,
                'doctor_id' => $this->doctor->id,
                'nurse_id' => $this->nurse->id,
            ]],
            'discounts' => [[
                'type' => 'service',
                'id' => $service->id,
                'discount_type' => 'percent',
                'discount_value' => 10,
            ]],
            'payment_method_id' => $cash->id,
            'insurance_provider_id' => $this->provider->id,
        ])->assertCreated();

        $secondVisitId = (int) $extra->json('data.id');
        $this->assertNotEquals($firstVisitId, $secondVisitId);
        $this->assertCount(3, $extra->json('data.items'));
        $this->assertEqualsWithDelta(30, (float) $extra->json('data.discount_amount'), 0.01);
        $this->assertEqualsWithDelta(1210, (float) $extra->json('data.patient_amount'), 0.01);
        $this->assertEqualsWithDelta(1210, (float) $extra->json('data.insurance_company_amount'), 0.01);
        $this->assertNotNull($extra->json('data.insurance_claim_number'));

        $this->assertJournalBalanced($secondVisitId);

        $serviceAssignment = collect($extra->json('data.items'))
            ->firstWhere('type', 'service');
        $this->assertEquals($this->doctor->id, $serviceAssignment['doctor_id']);
        $this->assertEquals($this->nurse->id, $serviceAssignment['nurse_id']);

        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/close')
            ->assertOk();
        Sanctum::actingAs($admin, ['*']);
        $this->postJson('/api/v1/reception/shifts/'.ReceptionVisit::query()->findOrFail($firstVisitId)->reception_shift_id.'/close')
            ->assertOk();

        $itemId = (int) $serviceAssignment['id'];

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
        $this->assertCount(2, $afterDelete['items']);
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

        $remainingItemId = (int) collect($afterPaymentDelete['items'])->firstWhere('type', 'lab')['id'];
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
