<?php

namespace Tests\Feature\Api;

use App\Domains\Services\Models\Service;
use Database\Seeders\CatalogSeeder;

class InsuranceManagementTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([CatalogSeeder::class]);
    }

    public function test_company_can_hold_contract_items_subsidiaries_and_relations(): void
    {
        $this->actingAsRole('insurance_officer');

        $created = $this->postJson('/api/v1/insurance-providers', [
            'name' => 'شركة تأمين الاختبار',
            'contact_phone' => '0912345678',
            'patient_share_percent' => 20,
            'company_share_percent' => 80,
        ])->assertCreated()
            ->assertJsonPath('data.patient_share_percent', '20.00')
            ->assertJsonPath('data.company_share_percent', '80.00');

        $providerId = (int) $created->json('data.id');
        $service = Service::query()->where('code', 'CONSULT')->firstOrFail();

        $this->postJson('/api/v1/insurance-providers/'.$providerId.'/contract-items', [
            'category' => 'service',
            'item_id' => $service->id,
        ])->assertCreated()
            ->assertJsonPath('data.category', 'service')
            ->assertJsonPath('data.item_id', $service->id)
            ->assertJsonPath('data.company_share_percent', '80.00');

        $this->postJson('/api/v1/insurance-providers/'.$providerId.'/subsidiaries', [
            'name' => 'فرع الاختبار',
            'contact_phone' => '0922222222',
        ])->assertCreated();

        $other = $this->postJson('/api/v1/insurance-providers', [
            'name' => 'شركة تأمين أخرى',
            'company_share_percent' => 100,
        ])->assertCreated();
        $otherId = (int) $other->json('data.id');

        $this->postJson('/api/v1/insurance-providers/'.$providerId.'/relations', [
            'related_provider_id' => $otherId,
            'relation_type' => 'sister',
        ])->assertCreated();

        $show = $this->getJson('/api/v1/insurance-providers/'.$providerId)
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $show['contract_items']);
        $this->assertCount(1, $show['subsidiaries']);
        $this->assertCount(1, $show['relations']);
        $this->assertSame($service->id, $show['contract_items'][0]['item_id']);
    }

    public function test_provider_shares_must_add_up_to_one_hundred(): void
    {
        $this->actingAsRole('insurance_officer');

        $this->postJson('/api/v1/insurance-providers', [
            'name' => 'شركة نسب خاطئة',
            'patient_share_percent' => 30,
            'company_share_percent' => 80,
        ])->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_relation_cannot_point_to_the_same_provider(): void
    {
        $this->actingAsRole('insurance_officer');

        $provider = $this->postJson('/api/v1/insurance-providers', [
            'name' => 'شركة علاقات',
            'company_share_percent' => 100,
        ])->assertCreated()->json('data');

        $this->postJson('/api/v1/insurance-providers/'.$provider['id'].'/relations', [
            'related_provider_id' => $provider['id'],
        ])->assertStatus(422);
    }

    public function test_covers_coverages_relation_shares_copy_export_and_pdf(): void
    {
        $this->actingAsRole('insurance_officer');

        $provider = $this->postJson('/api/v1/insurance-providers', [
            'name' => 'شركة تغطيات',
            'patient_share_percent' => 20,
            'company_share_percent' => 80,
            'coverages' => [
                ['category' => 'service', 'patient_share_percent' => 10, 'company_share_percent' => 90],
                ['category' => 'lab', 'patient_share_percent' => 40, 'company_share_percent' => 60],
            ],
        ])->assertCreated()->json('data');

        $providerId = (int) $provider['id'];

        $coverages = $this->getJson('/api/v1/insurance-providers/'.$providerId.'/coverages')
            ->assertOk()
            ->json('data');
        $this->assertCount(2, $coverages);
        $this->assertSame('90.00', collect($coverages)->firstWhere('category', 'service')['company_share_percent']);

        $coverageId = (int) collect($coverages)->firstWhere('category', 'lab')['id'];
        $this->patchJson('/api/v1/insurance-providers/'.$providerId.'/coverages/'.$coverageId, [
            'patient_share_percent' => 45,
            'company_share_percent' => 55,
        ])->assertOk()
            ->assertJsonPath('data.company_share_percent', '55.00');

        $other = $this->postJson('/api/v1/insurance-providers', [
            'name' => 'شركة مصدر العقد',
            'company_share_percent' => 100,
        ])->assertCreated()->json('data');

        $relation = $this->postJson('/api/v1/insurance-providers/'.$providerId.'/relations', [
            'related_provider_id' => $other['id'],
            'relation_type' => 'parent',
            'patient_share_percent' => 25,
            'company_share_percent' => 75,
        ])->assertCreated();

        $this->assertEqualsWithDelta(75, (float) $relation->json('data.company_share_percent'), 0.01);

        $service = Service::query()->where('code', 'CONSULT')->firstOrFail();
        $item = $this->postJson('/api/v1/insurance-providers/'.$other['id'].'/contract-items', [
            'category' => 'service',
            'item_id' => $service->id,
            'price' => 500,
        ])->assertCreated();

        $contractId = (int) $item->json('data.insurance_contract_id');

        $copy = $this->postJson('/api/v1/insurance-providers/'.$providerId.'/contracts/copy', [
            'contract_id' => $contractId,
        ])->assertCreated();

        $this->assertNotEquals($contractId, (int) $copy->json('data.id'));
        $this->assertCount(1, $copy->json('data.services'));

        $this->get('/api/v1/insurance-contracts/'.$contractId.'/export')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $this->get('/api/v1/insurance-contracts/'.$contractId.'/pdf')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_claims_can_be_exported_for_a_period(): void
    {
        $this->actingAsRole('insurance_officer');

        $response = $this->get('/api/v1/insurance-claims/export?start=2026-01-01&end=2026-12-31')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $this->assertStringContainsString('claim_number', $response->getContent());
    }
}
