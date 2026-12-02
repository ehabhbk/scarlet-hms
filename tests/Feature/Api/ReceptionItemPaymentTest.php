<?php

namespace Tests\Feature\Api;

use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Models\PaymentMethod;
use App\Domains\Services\Models\Service;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\UserSeeder;
use Laravel\Sanctum\Sanctum;

class ReceptionItemPaymentTest extends ApiTestCase
{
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
    }

    public function test_item_payment_pays_one_item_and_can_be_cancelled_then_paid_all(): void
    {
        $admin = $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/reception/shifts/open')->assertCreated();
        $this->postJson('/api/v1/reception/departments/'.$this->department->id.'/open')->assertCreated();
        Sanctum::actingAs($admin, ['*']);

        $cash = PaymentMethod::query()->where('code', 'cash')->firstOrFail();
        $consult = Service::query()->where('code', 'CONSULT')->firstOrFail();
        $follow = Service::query()->where('code', 'FOLLOW')->firstOrFail();

        $register = $this->postJson('/api/v1/reception/visits', [
            'name' => 'Item Payment Patient',
            'phone' => '0500000011',
            'gender' => 'male',
            'age' => 30,
            'address' => 'Item payment address',
            'department_id' => $this->department->id,
        ])->assertCreated();

        $visit = $this->postJson('/api/v1/reception/visits/'.$register->json('data.id').'/items', [
            'service_ids' => [$consult->id, $follow->id],
            'assign_only' => true,
        ])->assertCreated()->json('data');

        $visitId = (int) $visit['id'];
        $items = collect($visit['items'])->keyBy('reference_id');
        $consultItem = $items->get($consult->id);
        $followItem = $items->get($follow->id);

        $this->assertNotNull($consultItem);
        $this->assertNotNull($followItem);

        $this->postJson('/api/v1/reception/visits/'.$visitId.'/payments', [
            'item_id' => $consultItem['id'],
            'payments' => [[
                'payment_method_id' => $cash->id,
                'amount' => (float) $consultItem['patient_amount'],
            ]],
        ])->assertOk();

        $afterItem = $this->getJson('/api/v1/reception/visits/'.$visitId)->assertOk()->json('data');
        $afterItems = collect($afterItem['items'])->keyBy('id');

        $this->assertEqualsWithDelta(
            (float) $consultItem['patient_amount'],
            (float) $afterItems->get($consultItem['id'])['paid_amount'],
            0.01,
        );
        $this->assertEqualsWithDelta(0, (float) $afterItems->get($followItem['id'])['paid_amount'], 0.01);
        $this->assertCount(1, $afterItem['payments']);
        $this->assertJournalBalanced($visitId);

        $this->deleteJson('/api/v1/reception/visits/'.$visitId.'/payment?item_id='.$consultItem['id'])
            ->assertOk();

        $cancelled = $this->getJson('/api/v1/reception/visits/'.$visitId)->assertOk()->json('data');
        $cancelledItems = collect($cancelled['items'])->keyBy('id');

        $this->assertEqualsWithDelta(0, (float) $cancelledItems->get($consultItem['id'])['paid_amount'], 0.01);
        $this->assertEqualsWithDelta(0, (float) $cancelledItems->get($followItem['id'])['paid_amount'], 0.01);
        $this->assertCount(0, $cancelled['payments']);
        $this->assertJournalBalanced($visitId);

        $this->postJson('/api/v1/reception/visits/pay-all', [
            'visit_ids' => [$visitId],
            'payments' => [[
                'payment_method_id' => $cash->id,
                'amount' => (float) $cancelled['patient_amount'],
            ]],
        ])->assertOk();

        $paid = $this->getJson('/api/v1/reception/visits/'.$visitId)->assertOk()->json('data');
        $paidSum = collect($paid['payments'])->sum(fn (array $payment) => (float) $payment['amount']);

        $this->assertEqualsWithDelta((float) $paid['patient_amount'], $paidSum, 0.01);
        $this->assertCount(2, $paid['payments']);

        foreach ($paid['items'] as $item) {
            $this->assertEqualsWithDelta(
                (float) $item['patient_amount'],
                (float) $item['paid_amount'],
                0.01,
            );
        }

        $this->assertJournalBalanced($visitId);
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
