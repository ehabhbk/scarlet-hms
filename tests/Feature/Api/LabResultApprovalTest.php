<?php

namespace Tests\Feature\Api;

use App\Domains\Accounting\Models\PaymentMethod;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Laboratory\Models\LabOrder;
use App\Domains\Laboratory\Models\LabOrderItem;
use App\Domains\Laboratory\Models\LabTest;
use App\Domains\Laboratory\Models\LabTestParameter;
use App\Domains\Patients\Models\Patient;
use App\Domains\Reception\Models\ReceptionVisit;
use App\Domains\Reception\Models\ReceptionVisitItem;
use App\Domains\Services\Models\Service;
use App\Domains\Settings\Models\Setting;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\PaymentMethodSeeder;

class LabResultApprovalTest extends ApiTestCase
{
    private function makeOrder(): array
    {
        $test = LabTest::query()->create([
            'code' => 'CBC-PRINT',
            'name_ar' => 'صورة دم كاملة',
            'price' => 100,
            'is_active' => true,
        ]);

        $parameter = LabTestParameter::query()->create([
            'lab_test_id' => $test->id,
            'code' => 'HB',
            'name_ar' => 'الهيموجلوبين',
            'sort_order' => 1,
        ]);

        $simple = LabTest::query()->create([
            'code' => 'URINE-PRINT',
            'name_ar' => 'تحليل بول',
            'price' => 50,
            'is_active' => true,
        ]);

        $patient = Patient::factory()->create();
        $order = LabOrder::query()->create([
            'order_number' => '300',
            'patient_id' => $patient->id,
            'branch_id' => $this->branch->id,
            'status' => LabOrder::STATUS_ORDERED,
            'ordered_at' => now(),
        ]);

        $first = $order->items()->create([
            'lab_test_id' => $test->id,
            'status' => LabOrderItem::STATUS_PENDING,
            'sample_collected_at' => now(),
        ]);
        $second = $order->items()->create([
            'lab_test_id' => $simple->id,
            'status' => LabOrderItem::STATUS_PENDING,
            'sample_collected_at' => now(),
        ]);

        return [$order, $first, $second, $parameter];
    }

    private function attachUnpaidInvoice(LabOrder $order, $actor, string $suffix): Invoice
    {
        $this->seed([ChartOfAccountsSeeder::class, PaymentMethodSeeder::class]);

        $service = Service::query()->create([
            'code' => 'LAB-UNPAID-'.$suffix,
            'name_ar' => 'فحص مختبر',
            'name_en' => 'Lab test',
            'price' => 100,
            'is_active' => true,
        ]);
        $method = PaymentMethod::query()->where('code', 'cash')->firstOrFail();

        $invoice = Invoice::query()->create([
            'invoice_number' => 'INV-UNPAID-'.$suffix,
            'patient_id' => $order->patient_id,
            'branch_id' => $this->branch->id,
            'status' => Invoice::STATUS_ISSUED,
            'subtotal' => 100,
            'discount' => 0,
            'tax' => 0,
            'total' => 100,
            'paid' => 0,
            'balance' => 100,
            'currency' => 'SDG',
            'issued_at' => now(),
            'created_by' => $actor->id,
        ]);

        $visit = ReceptionVisit::query()->create([
            'receipt_number' => 'RCP-UNPAID-'.$suffix,
            'registration_number' => 7000 + random_int(1, 999),
            'kind' => ReceptionVisit::KIND_EXTRA,
            'patient_id' => $order->patient_id,
            'branch_id' => $this->branch->id,
            'department_id' => $this->department->id,
            'service_id' => $service->id,
            'service_name_ar' => 'فحص مختبر',
            'service_price' => 100,
            'amount' => 0,
            'payment_method_id' => $method->id,
            'payment_method_code' => $method->code,
            'payment_method_name_ar' => $method->name_ar,
            'invoice_id' => $invoice->id,
            'queue_number' => 1,
            'queue_date' => today(),
            'collected_by' => $actor->id,
        ]);

        ReceptionVisitItem::query()->create([
            'reception_visit_id' => $visit->id,
            'type' => ReceptionVisitItem::TYPE_LAB,
            'reference_id' => $order->id,
            'code' => 'CBC-PRINT',
            'name_ar' => 'صورة دم كاملة',
            'name_en' => 'CBC',
            'price' => 100,
            'net_price' => 100,
            'quantity' => 1,
            'patient_amount' => 0,
            'insurance_amount' => 0,
        ]);

        return $invoice;
    }

    public function test_print_requires_every_result_to_be_approved_and_marks_the_whole_sample(): void
    {
        [$order, $first, $second, $parameter] = $this->makeOrder();
        $this->actingAsRole('super_admin');

        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/values', [
            'values' => [['parameter_id' => $parameter->id, 'value' => '13.5', 'flag' => 'N']],
        ])->assertOk();
        $this->postJson('/api/v1/lab-order-items/'.$second->id.'/result', [
            'result_value' => 'Negative',
        ])->assertOk();

        $this->postJson('/api/v1/lab-orders/'.$order->id.'/print')
            ->assertStatus(422)
            ->assertJsonPath('message', 'لا يمكن طباعة النتيجة إلا بعد إدخال جميع الفحوصات واعتمادها.');

        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/approve')->assertOk();
        $this->postJson('/api/v1/lab-order-items/'.$second->id.'/approve')->assertOk();

        $this->getJson('/api/v1/lab-worklist')
            ->assertOk()
            ->assertJsonPath('data.0.result_status', 'approved')
            ->assertJsonPath('data.0.all_approved', true)
            ->assertJsonPath('data.0.items.0.is_paid', true);

        $this->postJson('/api/v1/lab-orders/'.$order->id.'/print')->assertOk();

        $this->assertNotNull($first->fresh()->printed_at);
        $this->assertNotNull($second->fresh()->printed_at);
        $this->assertNotNull($second->fresh()->printed_by);

        $this->getJson('/api/v1/lab-worklist')
            ->assertOk()
            ->assertJsonPath('data.0.result_status', 'printed')
            ->assertJsonPath('data.0.items.0.printed_at', $first->fresh()->printed_at?->toJSON());
    }

    public function test_supervisor_can_withdraw_approval_and_then_edit_the_result(): void
    {
        [$order, $first, $second, $parameter] = $this->makeOrder();
        $this->actingAsRole('super_admin');

        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/values', [
            'values' => [['parameter_id' => $parameter->id, 'value' => '13.5']],
        ])->assertOk();
        $this->postJson('/api/v1/lab-order-items/'.$second->id.'/result', [
            'result_value' => 'Negative',
        ])->assertOk();
        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/approve')->assertOk();
        $this->postJson('/api/v1/lab-order-items/'.$second->id.'/approve')->assertOk();
        $this->postJson('/api/v1/lab-orders/'.$order->id.'/print')->assertOk();

        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/unapprove')
            ->assertOk()
            ->assertJsonPath('data.status', LabOrderItem::STATUS_ENTERED);

        $fresh = $first->fresh();
        $this->assertNull($fresh->approved_by);
        $this->assertNull($fresh->approved_at);
        $this->assertNull($fresh->printed_at);
        $this->assertSame(LabOrder::STATUS_IN_PROGRESS, $order->fresh()->status);

        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/values', [
            'values' => [['parameter_id' => $parameter->id, 'value' => '14.2']],
        ])->assertOk();

        $this->assertSame('14.2', $fresh->values()->first()->value);
    }

    public function test_empty_results_need_a_setting_to_be_approved(): void
    {
        [$order, $first, , $parameter] = $this->makeOrder();
        $this->actingAsRole('super_admin');

        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/values', [
            'values' => [['parameter_id' => $parameter->id, 'value' => '']],
        ])->assertOk();

        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/approve')
            ->assertStatus(422)
            ->assertJsonPath('message', 'لا يمكن اعتماد نتيجة تحتوي حقولاً فارغة.');

        Setting::put('lab_allow_empty_results', true, 'laboratory', false);

        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/approve')
            ->assertOk()
            ->assertJsonPath('data.status', LabOrderItem::STATUS_APPROVED);

        $this->assertNotNull($first->fresh()->approved_at);
    }

    public function test_unpaid_results_need_a_setting_to_be_approved(): void
    {
        [$order, $first, , $parameter] = $this->makeOrder();
        $actor = $this->actingAsRole('super_admin');

        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/values', [
            'values' => [['parameter_id' => $parameter->id, 'value' => '13.5']],
        ])->assertOk();

        $invoice = $this->attachUnpaidInvoice($order, $actor, 'APPROVAL-1');

        $this->getJson('/api/v1/lab-worklist')
            ->assertOk()
            ->assertJsonPath('data.0.items.0.is_paid', false);

        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/approve')
            ->assertStatus(422)
            ->assertJsonPath('message', 'لا يمكن اعتماد نتيجة فحص غير مدفوع.');

        Setting::put('lab_allow_unpaid_approval', true, 'laboratory', false);

        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/approve')
            ->assertOk()
            ->assertJsonPath('data.status', LabOrderItem::STATUS_APPROVED);

        Setting::put('lab_allow_unpaid_approval', false, 'laboratory', false);
        $invoice->update([
            'status' => Invoice::STATUS_PAID,
            'paid' => 100,
            'balance' => 0,
        ]);

        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/unapprove')->assertOk();
        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/approve')->assertOk();
    }

    public function test_bulk_approval_approves_every_result_in_a_sample(): void
    {
        [$order, $first, $second, $parameter] = $this->makeOrder();
        $this->actingAsRole('super_admin');

        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/values', [
            'values' => [['parameter_id' => $parameter->id, 'value' => '13.5']],
        ])->assertOk();

        $this->postJson('/api/v1/lab-orders/'.$order->id.'/approve-all')
            ->assertStatus(422)
            ->assertJsonPath('message', 'لا يمكن اعتماد نتيجة تحتوي حقولاً فارغة.');

        $this->postJson('/api/v1/lab-order-items/'.$second->id.'/result', [
            'result_value' => 'Negative',
        ])->assertOk();

        $this->postJson('/api/v1/lab-orders/'.$order->id.'/approve-all')
            ->assertOk()
            ->assertJsonPath('data.status', LabOrder::STATUS_COMPLETED)
            ->assertJsonCount(2, 'data.items');

        $this->assertNotNull($first->fresh()->approved_at);
        $this->assertNotNull($second->fresh()->approved_at);

        $this->getJson('/api/v1/lab-worklist')
            ->assertOk()
            ->assertJsonPath('data.0.all_approved', true);
    }

    public function test_bulk_approval_respects_unpaid_setting(): void
    {
        [$order, $first, $second, $parameter] = $this->makeOrder();
        $actor = $this->actingAsRole('super_admin');

        $this->postJson('/api/v1/lab-order-items/'.$first->id.'/values', [
            'values' => [['parameter_id' => $parameter->id, 'value' => '13.5']],
        ])->assertOk();
        $this->postJson('/api/v1/lab-order-items/'.$second->id.'/result', [
            'result_value' => 'Negative',
        ])->assertOk();

        $invoice = $this->attachUnpaidInvoice($order, $actor, 'BULK-UNPAID-1');

        $this->postJson('/api/v1/lab-orders/'.$order->id.'/approve-all')
            ->assertStatus(422)
            ->assertJsonPath('message', 'لا يمكن اعتماد نتيجة عينة غير مدفوعة.');

        Setting::put('lab_allow_unpaid_approval', true, 'laboratory', false);

        $this->postJson('/api/v1/lab-orders/'.$order->id.'/approve-all')
            ->assertOk()
            ->assertJsonPath('data.status', LabOrder::STATUS_COMPLETED);

        $this->assertNotNull($first->fresh()->approved_at);
        $this->assertNotNull($second->fresh()->approved_at);

        // Approval must never settle an unpaid visit; it only releases the report.
        $this->assertSame(Invoice::STATUS_ISSUED, $invoice->fresh()->status);
        $this->assertEquals(100, $invoice->fresh()->balance);

        $this->getJson('/api/v1/lab-worklist')
            ->assertOk()
            ->assertJsonPath('data.0.payment.status', Invoice::STATUS_ISSUED)
            ->assertJsonPath('data.0.items.0.is_paid', false);
    }
}
