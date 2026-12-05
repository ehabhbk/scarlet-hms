<?php

namespace Tests\Feature\Api;

use App\Domains\Patients\Models\Patient;
use App\Domains\Scheduling\Models\Appointment;
use App\Domains\Scheduling\Models\QueueTicket;

class AppointmentQueueTest extends ApiTestCase
{
    public function test_booking_check_in_and_queue_lifecycle(): void
    {
        $patient = Patient::factory()->create();
        $this->actingAsRole('receptionist');

        $booking = $this->postJson('/api/v1/appointments', [
            'patient_id' => $patient->id,
            'branch_id' => $this->branch->id,
            'department_id' => $this->department->id,
            'scheduled_at' => now()->addHour()->toDateTimeString(),
            'type' => 'new',
            'reason' => 'صداع',
        ])->assertCreated()
            ->assertJsonPath('data.status', Appointment::STATUS_BOOKED);

        $appointmentId = $booking->json('data.id');

        $checkIn = $this->postJson('/api/v1/appointments/'.$appointmentId.'/check-in')
            ->assertOk()
            ->assertJsonPath('data.status', Appointment::STATUS_CHECKED_IN)
            ->assertJsonPath('data.queue_ticket.status', QueueTicket::STATUS_WAITING);

        $ticketId = $checkIn->json('data.queue_ticket.id');
        $displayNumber = $checkIn->json('data.queue_ticket.display_number');

        $this->assertMatchesRegularExpression('/^Q\d{3}$/', $displayNumber);

        $this->postJson('/api/v1/appointments/'.$appointmentId.'/check-in')
            ->assertOk()
            ->assertJsonPath('data.queue_ticket.id', $ticketId);

        $this->assertSame(1, QueueTicket::query()->count());

        $called = $this->postJson('/api/v1/queues/next', [
            'branch_id' => $this->branch->id,
            'department_id' => $this->department->id,
        ])->assertOk()
            ->assertJsonPath('data.status', QueueTicket::STATUS_CALLED);

        $this->assertSame($ticketId, $called->json('data.id'));

        $started = $this->postJson('/api/v1/queues/'.$ticketId.'/start')
            ->assertOk()
            ->assertJsonPath('data.status', QueueTicket::STATUS_IN_PROGRESS)
            ->assertJsonPath('data.encounter.status', 'in_progress');

        $this->assertNotNull($started->json('data.encounter_id'));

        $this->postJson('/api/v1/queues/'.$ticketId.'/complete')
            ->assertOk()
            ->assertJsonPath('data.status', QueueTicket::STATUS_COMPLETED);

        $this->assertDatabaseHas('appointments', [
            'id' => $appointmentId,
            'status' => Appointment::STATUS_COMPLETED,
        ]);
    }

    public function test_cancelled_appointment_cannot_check_in(): void
    {
        $patient = Patient::factory()->create();
        $this->actingAsRole('receptionist');

        $booking = $this->postJson('/api/v1/appointments', [
            'patient_id' => $patient->id,
            'branch_id' => $this->branch->id,
            'department_id' => $this->department->id,
            'scheduled_at' => now()->addHours(2)->toDateTimeString(),
        ])->assertCreated();

        $appointmentId = $booking->json('data.id');

        $this->postJson('/api/v1/appointments/'.$appointmentId.'/cancel', [
            'reason' => 'ظرف طارئ',
        ])->assertOk()->assertJsonPath('data.status', Appointment::STATUS_CANCELLED);

        $this->postJson('/api/v1/appointments/'.$appointmentId.'/check-in')
            ->assertStatus(422);
    }

    public function test_walk_in_queue_ticket_can_be_issued(): void
    {
        $patient = Patient::factory()->create();
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/queues', [
            'patient_id' => $patient->id,
            'branch_id' => $this->branch->id,
            'department_id' => $this->department->id,
            'priority' => 'urgent',
        ])->assertCreated()
            ->assertJsonPath('data.status', QueueTicket::STATUS_WAITING)
            ->assertJsonPath('data.priority', 'urgent');
    }

    public function test_public_queue_board_announces_the_patient_name(): void
    {
        $patient = Patient::factory()->create(['first_name_ar' => 'سرية', 'last_name_ar' => 'تامة']);
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/queues', [
            'patient_id' => $patient->id,
            'branch_id' => $this->branch->id,
            'department_id' => $this->department->id,
        ])->assertCreated();

        $response = $this->getJson('/api/v1/public/queues/'.$this->branch->id)->assertOk();

        // The waiting screen calls the patient by name in Arabic, alongside the
        // ticket number, department and doctor so people can identify themselves.
        $this->assertSame('سرية تامة', $response->json('data.current.patient_name_ar'));
        $this->assertNotNull($response->json('data.current.number'));
        $this->assertNotNull($response->json('data.current.department_ar'));
    }

    public function test_public_queue_board_promotes_started_patient_into_the_call_card(): void
    {
        $first = Patient::factory()->create(['first_name_ar' => 'أحمد', 'last_name_ar' => 'الأول']);
        $second = Patient::factory()->create(['first_name_ar' => 'محمد', 'last_name_ar' => 'الثاني']);
        $this->actingAsRole('receptionist');

        $firstTicket = $this->postJson('/api/v1/queues', [
            'patient_id' => $first->id,
            'branch_id' => $this->branch->id,
            'department_id' => $this->department->id,
        ])->assertCreated()->json('data.id');

        $secondTicket = $this->postJson('/api/v1/queues', [
            'patient_id' => $second->id,
            'branch_id' => $this->branch->id,
            'department_id' => $this->department->id,
        ])->assertCreated()->json('data.id');

        // The first patient in line is announced even before being called, and
        // the second patient waits in the "next" list.
        $board = $this->getJson('/api/v1/public/queues/'.$this->branch->id)->assertOk();
        $this->assertSame($firstTicket, $board->json('data.current.id'));
        $this->assertContains($secondTicket, collect($board->json('data.next'))->pluck('id')->all());

        // Starting the second patient's visit moves them to the call card so the
        // waiting display announces them by name, department and doctor.
        $this->postJson('/api/v1/queues/'.$secondTicket.'/start')->assertOk();

        $board = $this->getJson('/api/v1/public/queues/'.$this->branch->id)->assertOk();
        $this->assertSame($secondTicket, $board->json('data.current.id'));
        $this->assertSame(QueueTicket::STATUS_IN_PROGRESS, $board->json('data.current.status'));
        $this->assertSame('محمد الثاني', $board->json('data.current.patient_name_ar'));
    }
}
